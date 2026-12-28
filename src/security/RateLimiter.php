<?php

namespace nsql\security;

use nsql\database\Config;
use nsql\database\Nsql;

/**
 * Veritabanı destekli token bucket.
 *
 * - Kova kapasitesi RATE_LIMIT_MAX_REQUESTS; kova RATE_LIMIT_WINDOW saniyede tamamen dolar
 *   (saniyede max_requests / window token).
 * - RATE_LIMIT_BURST aynı saniye içinde izin verilen en fazla istek sayısıdır.
 * - Satır `SELECT ... FOR UPDATE` ile kilitlenir; eşzamanlı istekler aynı token'ı harcayamaz.
 */
class RateLimiter implements RateLimiterInterface
{
    /** Eski şemalardaki FLOAT kolonun yuvarlama hatası */
    private const TOKEN_EPSILON = 1e-6;

    /** @var array<string, bool> Süreç içinde kurulmuş tablolar */
    private static array $installed_tables = [];

    private ?Nsql $db;
    private string $table;
    private int $capacity;
    private int $window;
    private int $burst_limit;
    private int $purge_probability;
    /** @var callable(): int */
    private $clock;

    /**
     * @param callable(): int|null $clock Unix zamanı (saniye) döndüren saat; testlerde enjekte edilir
     * @param array{table?: string, max_requests?: int, window?: int, burst?: int, purge_probability?: int} $options
     *        Config değerlerini ezer
     */
    public function __construct(?Nsql $db = null, ?callable $clock = null, array $options = [])
    {
        $this->db = $db;
        $this->clock = $clock ?? static fn (): int => time();

        $this->table = self::assert_table_name((string) ($options['table'] ?? 'rate_limits'));

        $this->capacity = max(1, (int) ($options['max_requests'] ?? Config::get('RATE_LIMIT_MAX_REQUESTS', Config::rate_limit_max_requests)));
        $this->window = max(1, (int) ($options['window'] ?? Config::get('RATE_LIMIT_WINDOW', Config::rate_limit_window)));
        $this->burst_limit = max(1, (int) ($options['burst'] ?? Config::get('RATE_LIMIT_BURST', Config::rate_limit_burst)));
        $this->purge_probability = min(100, max(0, (int) ($options['purge_probability']
            ?? Config::get('RATE_LIMIT_PURGE_PROBABILITY', Config::rate_limit_purge_probability))));
    }

    /**
     * Son isteği $older_than_seconds'tan eski kayıtları siler; silinen satır sayısını döndürür (#92).
     *
     * Kova RATE_LIMIT_WINDOW saniyede tamamen dolduğundan bu süreden uzun boşta kalan kayıt yeni
     * kayıtla aynı durumdadır; silmek sınırlamayı değiştirmez. Cron'dan çağrılması önerilir:
     * `(new RateLimiter($db))->purge(3600)`. Varsayılan süre: pencerenin iki katı.
     */
    public function purge(?int $older_than_seconds = null): int
    {
        $db = $this->require_db();
        if (! isset(self::$installed_tables[$this->installed_key($db)])) {
            $this->install();
        }

        $age = max($this->window, $older_than_seconds ?? $this->window * 2);
        $cutoff = (int) ($this->clock)() - $age;

        return $db->statement("DELETE FROM {$this->table} WHERE last_update < ?", [$cutoff]);
    }

    /**
     * RATE_LIMIT_DRIVER ayarına göre sınırlayıcı: `database` (varsayılan, bu sınıf) veya `redis` (RedisRateLimiter).
     *
     * @param array<string, mixed> $options Seçilen sınıfın constructor seçenekleri
     */
    public static function create(?Nsql $db = null, array $options = []): RateLimiterInterface
    {
        $driver = strtolower(trim((string) Config::get('RATE_LIMIT_DRIVER', Config::rate_limit_driver)));

        return match ($driver) {
            'redis' => new RedisRateLimiter(null, null, $options),
            'database', 'db', '' => new self($db, null, $options),
            default => throw new \InvalidArgumentException("Geçersiz RATE_LIMIT_DRIVER '{$driver}' (database, redis)"),
        };
    }

    /**
     * Kolona sığmayan değer (ör. tam User-Agent) özetlenir: aksi halde MySQL keser ve farklı
     * kimlikler aynı kovayı paylaşır, PostgreSQL ise hata verir. Kısa değerler okunabilir kalır.
     */
    private static function column_value(string $value, int $max): string
    {
        return strlen($value) <= $max ? $value : 'h_' . substr(hash('sha256', $value), 0, min(64, $max - 2));
    }

    private static function assert_table_name(string $table): string
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table)) {
            throw new \InvalidArgumentException('Geçersiz rate limit tablo adı: ' . substr($table, 0, 64));
        }

        return $table;
    }

    /**
     * Tabloyu oluşturan DDL (migration'da kullanmak için). MySQL dışındaki sürücülerde birden
     * fazla ifade `;` ile ayrılır; tek tek çalıştırmak için schema_statements() kullanın.
     */
    public static function schema_sql(string $table = 'rate_limits', string $driver = 'mysql'): string
    {
        return implode(";\n", self::schema_statements($table, $driver));
    }

    /**
     * @return list<string>
     */
    public static function schema_statements(string $table = 'rate_limits', string $driver = 'mysql'): array
    {
        self::assert_table_name($table);
        $columns = "identifier VARCHAR(255) NOT NULL,
            request_type VARCHAR(50) NOT NULL DEFAULT 'default',
            tokens %s NOT NULL DEFAULT 0,
            last_update INT NOT NULL,
            burst_count INT NOT NULL DEFAULT 0,
            burst_start INT NOT NULL DEFAULT 0,
            window_start INT NOT NULL,
            total_requests INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP";

        if ($driver === 'mysql') {
            // utf8mb4_bin: tablo varsayılanı (unicode_ci) `ABC` ile `abc`'yi ve sondaki boşluğu aynı sayar
            $binary = str_replace(
                ['identifier VARCHAR(255)', 'request_type VARCHAR(50)'],
                ['identifier VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin', 'request_type VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'],
                $columns
            );

            return ["CREATE TABLE IF NOT EXISTS {$table} (
            id INT AUTO_INCREMENT PRIMARY KEY,
            " . sprintf($binary, 'DOUBLE') . ",
            INDEX idx_identifier (identifier),
            INDEX idx_type (request_type),
            INDEX idx_window (window_start),
            UNIQUE KEY uk_identifier_type (identifier, request_type)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"];
        }

        [$id, $float] = $driver === 'pgsql'
            ? ['id SERIAL PRIMARY KEY', 'DOUBLE PRECISION']
            : ['id INTEGER PRIMARY KEY AUTOINCREMENT', 'REAL'];

        return [
            "CREATE TABLE IF NOT EXISTS {$table} (
            {$id},
            " . sprintf($columns, $float) . ",
            UNIQUE (identifier, request_type)
        )",
            "CREATE INDEX IF NOT EXISTS {$table}_idx_type ON {$table} (request_type)",
            "CREATE INDEX IF NOT EXISTS {$table}_idx_window ON {$table} (window_start)",
        ];
    }

    /**
     * Tabloyu oluşturur. check_rate_limit() ilk çağrıda bunu kendisi yapar; ancak MySQL'de DDL
     * açık transaction'ı örtük olarak commit eder, bu yüzden transaction içinde kullanılacaksa önceden çağırın.
     *
     * check_rate_limit() açık bir transaction içinde çağrılırsa harcanan hak o transaction'a bağlıdır:
     * rollback sayacı da geri alır. Limiti transaction'dan önce denetleyin.
     */
    public function install(): void
    {
        $db = $this->require_db();
        foreach (self::schema_statements($this->table, $db->get_driver_name()) as $sql) {
            $db->query($sql);
        }
        self::$installed_tables[$this->installed_key($db)] = true;
    }

    private function installed_key(Nsql $db): string
    {
        return $db->get_driver_name() . ':' . $this->table;
    }

    /**
     * İsteğe izin verilip verilmediğini döndürür ve izin verildiyse bir token harcar.
     */
    public function check_rate_limit(string $identifier, string $request_type = 'default'): bool
    {
        $db = $this->require_db();
        if (! isset(self::$installed_tables[$this->installed_key($db)])) {
            $this->install();
        }

        $now = (int) ($this->clock)();
        $key = [
            'identifier' => self::column_value($identifier, 128),
            'type' => self::column_value($request_type, 50),
        ];
        $driver = $db->get_driver_name();
        $on_conflict = $driver === 'mysql'
            ? 'ON DUPLICATE KEY UPDATE identifier = identifier'
            : 'ON CONFLICT (identifier, request_type) DO NOTHING';
        // SQLite satır kilidi desteklemez; yazma kilidi tüm veritabanı için zaten tektir
        $lock = $driver === 'sqlite' ? '' : 'FOR UPDATE';

        $db->begin();

        try {
            // THROW_ON_ERROR=false iken Nsql::get_row() hataları yutar; kilit zaman aşımı gibi hatalar burada yayılmalı.
            $pdo = $db->get_pdo() ?? throw new \RuntimeException('PDO bağlantısı yok');

            $pdo->prepare(
                "INSERT INTO {$this->table} (identifier, request_type, tokens, last_update, burst_count, burst_start, window_start, total_requests)
                 VALUES (:identifier, :type, :tokens, :now, 0, 0, :now2, 0)
                 {$on_conflict}"
            )->execute($key + ['tokens' => $this->capacity, 'now' => $now, 'now2' => $now]);

            $select = $pdo->prepare(
                "SELECT tokens, last_update, burst_count, burst_start, total_requests
                 FROM {$this->table}
                 WHERE identifier = :identifier AND request_type = :type
                 {$lock}"
            );
            $select->execute($key);
            $row = $select->fetch(\PDO::FETCH_ASSOC);
            $select->closeCursor();
            if (! is_array($row)) {
                throw new \RuntimeException('Rate limit kaydı okunamadı');
            }

            // Kilit beklerken $now eskimiş olabilir; zaman satır için geriye gitmez
            $now = max($now, (int) $row['last_update']);
            $elapsed = $now - (int) $row['last_update'];
            $tokens = min((float) $this->capacity, (float) $row['tokens'] + $elapsed * $this->refill_rate());
            $burst_count = (int) $row['burst_start'] === $now ? (int) $row['burst_count'] : 0;
            $total = (int) $row['total_requests'];

            $allowed = $tokens >= 1.0 - self::TOKEN_EPSILON && $burst_count < $this->burst_limit;
            if ($allowed) {
                $tokens = max(0.0, $tokens - 1.0);
                $burst_count++;
                $total++;
            }

            $pdo->prepare(
                "UPDATE {$this->table}
                 SET tokens = :tokens, last_update = :now, burst_count = :burst_count, burst_start = :now2, total_requests = :total
                 WHERE identifier = :identifier AND request_type = :type"
            )->execute($key + ['tokens' => $tokens, 'now' => $now, 'now2' => $now, 'burst_count' => $burst_count, 'total' => $total]);

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();

            throw $e;
        }

        // Olasılıksal temizlik (RATE_LIMIT_PURGE_PROBABILITY, varsayılan 0 = kapalı); transaction dışında
        if ($this->purge_probability > 0 && random_int(1, 100) <= $this->purge_probability) {
            $this->purge();
        }

        return $allowed;
    }

    /**
     * Saniyede eklenen token sayısı.
     */
    public function refill_rate(): float
    {
        return $this->capacity / $this->window;
    }

    private function require_db(): Nsql
    {
        if ($this->db === null) {
            throw new \RuntimeException('Database connection is required for rate limiting');
        }

        return $this->db;
    }
}
