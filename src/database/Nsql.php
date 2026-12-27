<?php

namespace nsql\database;

use nsql\database\exceptions\ConnectionException;
use InvalidArgumentException;
use nsql\database\drivers\DriverFactory;
use nsql\database\drivers\DriverInterface;
use nsql\database\traits\{
    CacheTrait,
    ConnectionTrait,
    DebugTrait,
    ErrorModelTrait,
    HotSettingsTrait,
    LogPathTrait,
    QueryAnalyzerTrait,
    QueryEventsTrait,
    QueryExecutionTrait,
    QueryParameterTrait,
    ResultFetchTrait,
    ReadWriteSplitTrait,
    StatementCacheTrait,
    StreamingTrait,
    TransactionTrait,
    WriteOperationsTrait
};
use PDO;
use PDOStatement;

/**
 * PDO tabanlı veritabanı sarmalayıcı (public facade).
 *
 * Composition kullanır: fiziksel bağlantı yalnızca connection_pool üzerinden gelir.
 * `nsql` artık PDO'yu extend etmez (v1.5.5+); ham PDO için get_pdo() kullanın.
 *
 * Sorumluluklar trait'lere ayrılmıştır:
 * - connection_trait / transaction_trait: bağlantı, reconnect, transaction
 * - query_execution_trait: prepare/bind/execute, reconnect retry
 * - query_events_trait: on_query() dinleyicileri, yavaş sorgu logu
 * - write_operations_trait: insert/update/delete/statement/batch_*
 * - streaming_trait: get_yield, chunk_by_id, get_chunk (bellek: optimization\memory_monitor)
 * - cache_trait / statement_cache_trait: sorgu ve statement cache
 * - error_model_trait: loglama, safe_execute, THROW_ON_ERROR
 *
 * Alt sınıflar connect() içindeki `new static(...)` için constructor imzasını korumalıdır.
 *
 * @phpstan-consistent-constructor
 */
class Nsql
{
    use QueryParameterTrait;
    use ResultFetchTrait;
    use CacheTrait;
    use DebugTrait;
    use StatementCacheTrait;
    use ConnectionTrait;
    use TransactionTrait;
    use QueryAnalyzerTrait;
    use ErrorModelTrait;
    use LogPathTrait;
    use QueryExecutionTrait;
    use QueryEventsTrait;
    use WriteOperationsTrait;
    use StreamingTrait;
    use ReadWriteSplitTrait;
    use HotSettingsTrait;

    /** get_row() / get_results() çıktı biçimleri */
    public const OBJECT = 'OBJECT';
    public const ARRAY_A = 'ARRAY_A';
    public const ARRAY_N = 'ARRAY_N';

    // Debug özellikleri
    protected ?string $last_error = null;
    protected string $last_query = '';
    protected array $last_params = [];
    protected string $last_called_method = 'unknown';
    protected bool $debug_mode = false;
    protected string $log_file = 'error_log.txt';
    /** Son yazma sorgusunun etkilenen satır sayısı (rows_affected()) */
    protected int $last_rows_affected = 0;

    // Bağlantı ayarları ($pdo, $pool_key, $retry_limit: connection_trait)
    private array $options = [];
    private string $dsn = '';
    private ?string $user = null;
    private ?string $pass = null;
    private ?DriverInterface $driver = null;
    /** @var array<string, mixed> Ek DSN parametreleri (replica bağlantısına da aktarılır) */
    private array $dsn_params = [];
    /** @var array{host: string, db: string, user: string, pass: string, charset: string, driver: string, port: int} */
    private array $connection_args;

    // Sorgu sonuçları
    private array $last_results = [];

    /**
     * Query Builder oluşturur
     *
     * @param string|null $table Tablo adı (opsiyonel)
     * @return QueryBuilder
     */
    public function table(?string $table = null): QueryBuilder
    {
        $builder = new QueryBuilder($this);

        return $table ? $builder->table($table) : $builder;
    }

    public function __construct(
        ?string $host = null,
        ?string $db = null,
        ?string $user = null,
        #[\SensitiveParameter]
        ?string $pass = null,
        ?string $charset = null,
        ?bool $debug = null,
        ?string $driver = null,
        ?int $port = null,
        ?array $options = null,
        ?array $dsn_params = null
    ) {
        // Driver belirle (varsayılan: mysql)
        $this->driver = DriverFactory::create((string) ($driver ?? Config::get('db_driver', 'mysql')));
        // Takma adlar (postgres, PGSQL, mariadb) aşağıda tek adla karşılaştırılır
        $driver_name = $this->driver->get_driver_name();

        // Verilmeyen değerler Config'ten (.env / ortam değişkeni) gelir; yerleşik varsayılan yoktur
        $is_sqlite = $driver_name === 'sqlite';
        // Parola yalnızca kullanıcı da Config'ten geliyorsa zorunlu (boş değer tanımlıysa geçerli)
        $pass_missing = $user === null && $pass === null && ! Config::has('db_pass');
        $user_missing = $user === null && ! Config::has('db_user');
        $host = $host ?? Config::get('db_host');
        $db = $db ?? Config::get('db_name');
        $user = $user ?? Config::get('db_user');
        $pass = $pass ?? Config::get('db_pass');
        if ((string) $host === '' && isset($dsn_params['unix_socket'])) {
            $host = 'localhost';
        }
        self::assert_database_settings([
            'DB_HOST' => ! $is_sqlite && (string) $host === '',
            'DB_NAME' => (string) $db === '',
            'DB_USER' => ! $is_sqlite && $user_missing,
            'DB_PASS' => ! $is_sqlite && $pass_missing,
        ]);
        $charset = $charset ?? Config::get('db_charset', $this->get_default_charset($driver_name));
        $port = $port ?? (int) Config::get('db_port', $this->get_default_port($driver_name));
        if ($this->driver->get_driver_name() !== 'sqlite') {
            // Açıkça production ilan edilmiş ortamda boş kullanıcı / root + boş parola ile bağlanılmaz
            Config::assert_production_credentials((string) $user, (string) $pass);
        }
        $this->connection_args = [
            'host' => (string) $host,
            'db' => (string) $db,
            'user' => (string) $user,
            'pass' => (string) $pass,
            'charset' => (string) $charset,
            'driver' => $driver_name,
            'port' => $port,
        ];

        // Driver'a göre DSN oluştur
        $config = [
            'host' => $host,
            'dbname' => $db,
            'charset' => $charset,
        ];

        // SQLite için path kullan
        if ($driver_name === 'sqlite') {
            $config['path'] = $db;
            unset($config['host'], $config['charset']);
        } else {
            $config['port'] = $port;
            $this->dsn_params = ($dsn_params ?? []) + $this->configured_dsn_params($this->driver->get_driver_name());
            $config['params'] = $this->dsn_params;
        }

        $this->dsn = $this->driver->build_dsn($config);
        $this->user = (string)$user;
        $this->pass = (string)$pass;

        // PDO bağlantı seçenekleri: driver + genel + çağıranın verdikleri. Anahtarlar PDO::ATTR_*
        // tamsayıları olduğundan array_merge kullanılmaz (anahtarları yeniden numaralar) (#98).
        $this->options = [
            \PDO::ATTR_PERSISTENT => (int)(bool)Config::get('persistent_connection', Config::persistent_connection),
        ] + $this->driver->get_pdo_options();
        $this->options = self::configured_ssl_options($this->driver->get_driver_name()) + $this->options;
        foreach ($options ?? [] as $attribute => $value) {
            $this->options[$attribute] = $value;
        }

        // MySQL için timeout DSN'e eklenir (PDO attribute olarak desteklenmez)
        if ($driver_name === 'mysql' && Config::has('connection_timeout')) {
            $timeout = (int)Config::get('connection_timeout', Config::connection_timeout);
            if (strpos($this->dsn, 'timeout=') === false) {
                $this->dsn .= ";timeout={$timeout}";
            }
        }

        $this->debug_mode = (bool)($debug ?? Config::get('debug_mode', false));
        $this->log_file = (string)Config::get('log_file', 'error_log.txt');
        if (
            $driver_name === 'pgsql'
            && ! empty($this->options[\PDO::ATTR_EMULATE_PREPARES])
            && ! \nsql\database\support\PhpSecurityAdvisories::pdo_pgsql_quote_fixed()
        ) {
            // CVE-2025-14180: geçersiz bayt dizisi içeren parametre süreci çökertir (DoS)
            $this->log_error(
                'PDO::ATTR_EMULATE_PREPARES bu PHP sürümünde PostgreSQL için güvensiz (CVE-2025-14180); '
                . 'emülasyonu kapatın (nsql varsayılanı) veya PHP\'yi güncelleyin.',
                [],
                \nsql\database\logging\Logger::WARNING
            );
        }
        $this->statements()->limit = (int)Config::get('statement_cache_limit', 100);

        // Tek bağlantı: yalnızca pool (parent PDO açılmaz — çift bağlantı önlenir)
        $this->initialize_pool();
        $this->initialize_connection();
        $this->load_cache_config();
    }

    /**
     * Kopya, statement ve query cache durumunu özgün örnekle paylaşmaz (paylaşılan store ortaktır).
     */
    public function __clone()
    {
        if ($this->router !== null) {
            $this->router = clone $this->router;
        }
        if ($this->statements !== null) {
            $this->statements = clone $this->statements;
        }
        if ($this->query_cache !== null) {
            $this->query_cache = clone $this->query_cache;
        }
    }

    /**
     * @param array<string, bool> $settings anahtar => eksik mi
     * @throws ConnectionException Zorunlu bir veritabanı ayarı eksikse
     */
    private static function assert_database_settings(array $settings): void
    {
        $missing = array_keys(array_filter($settings));
        if ($missing !== []) {
            throw new ConnectionException(
                'Veritabanı ayarı eksik: ' . implode(', ', $missing)
                . '. .env dosyasında veya ortam değişkeni olarak tanımlayın (bkz. .env.example).'
            );
        }
    }

    /**
     * PostgreSQL TLS ayarları (DB_SSLMODE, DB_SSLROOTCERT, DB_SSLCERT, DB_SSLKEY) → DSN parametreleri.
     * Çağıranın veya DSN'in verdiği parametre önceliklidir.
     *
     * @return array<string, string>
     */
    private function configured_dsn_params(string $driver): array
    {
        if ($driver !== 'pgsql') {
            return [];
        }

        $params = [];
        foreach (['sslmode' => 'db_sslmode', 'sslrootcert' => 'db_sslrootcert', 'sslcert' => 'db_sslcert', 'sslkey' => 'db_sslkey'] as $param => $key) {
            $value = Config::get($key);
            if (is_string($value) && trim($value) !== '') {
                $params[$param] = trim($value);
            }
        }

        return $params;
    }

    /**
     * MySQL TLS ayarları (DB_SSL_CA, DB_SSL_CERT, DB_SSL_KEY, DB_SSL_VERIFY) → PDO seçenekleri.
     *
     * @return array<int, mixed>
     */
    private static function configured_ssl_options(string $driver): array
    {
        if ($driver !== 'mysql') {
            return [];
        }

        $options = [];
        foreach (['ssl_ca' => 'SSL_CA', 'ssl_cert' => 'SSL_CERT', 'ssl_key' => 'SSL_KEY'] as $key => $attribute) {
            $value = Config::get('db_' . $key);
            $constant = self::mysql_attribute($attribute);
            if ($constant !== null && is_string($value) && trim($value) !== '') {
                $options[$constant] = trim($value);
            }
        }

        $verify = Config::get('db_ssl_verify');
        $constant = self::mysql_attribute('SSL_VERIFY_SERVER_CERT');
        if ($constant !== null && $verify !== null && $verify !== '') {
            $options[$constant] = filter_var($verify, FILTER_VALIDATE_BOOLEAN);
        }

        return $options;
    }

    /**
     * `Pdo\Mysql::ATTR_*` (PHP 8.4+) veya `PDO::MYSQL_ATTR_*`; pdo_mysql yüklü değilse null.
     */
    private static function mysql_attribute(string $name): ?int
    {
        foreach (['Pdo\\Mysql::ATTR_' . $name, 'PDO::MYSQL_ATTR_' . $name] as $constant) {
            if (defined($constant)) {
                return (int) constant($constant);
            }
        }

        return null;
    }

    /**
     * Pool'dan alınan ham PDO bağlantısını döndürür.
     */
    public function get_pdo(): ?PDO
    {
        return $this->pdo;
    }

    /**
     * Driver'a göre varsayılan charset döndürür
     */
    private function get_default_charset(string $driver): string
    {
        return match ($driver) {
            'mysql', 'mariadb' => 'utf8mb4',
            'pgsql', 'postgresql' => 'UTF8',
            'sqlite' => 'UTF-8',
            default => 'utf8mb4',
        };
    }

    /**
     * Driver'a göre varsayılan port döndürür
     */
    private function get_default_port(string $driver): int
    {
        return match ($driver) {
            'mysql', 'mariadb' => 3306,
            'pgsql', 'postgresql' => 5432,
            default => 3306,
        };
    }

    /**
     * İsimlendirilmiş bağlantıyı döndürür (aynı süreçte tekil, ilk kullanımda açılır).
     *
     * @see ConnectionManager
     */
    public static function connection(string $name = ConnectionManager::DEFAULT): self
    {
        return ConnectionManager::get($name);
    }

    public static function connect(
        #[\SensitiveParameter]
        string $dsn,
        ?string $username = null,
        #[\SensitiveParameter]
        ?string $password = null,
        ?array $options = null
    ): static {
        // DSN'den driver oluştur
        $driver = DriverFactory::create_from_dsn($dsn);
        $parsed = $driver->parse_dsn($dsn);

        // Driver'a göre instance oluştur
        $instance = new static(
            host: $parsed['host'] ?? null,
            // SQLite'ta dbname yalnızca dosya adıdır (basename); tam yol kullanılmalı (#98)
            db: $parsed['driver'] === 'sqlite' ? ($parsed['path'] ?? null) : ($parsed['dbname'] ?? null),
            // Argüman verilmezse DSN'deki user/password; ikisi de yoksa Config (DB_USER/DB_PASS)
            user: $username ?? $parsed['user'] ?? null,
            pass: $password ?? $parsed['password'] ?? null,
            charset: $parsed['charset'] ?? null,
            driver: $parsed['driver'],
            port: isset($parsed['port']) ? (int) $parsed['port'] : null,
            // Bağlantı kurulmadan uygulanır: ATTR_PERSISTENT, ATTR_TIMEOUT, SSL vb. ancak böyle etkilidir (#98)
            options: $options,
            // sslmode, sslrootcert, unix_socket … atılmaz (önceden TLS'siz bağlanılıyordu)
            dsn_params: $parsed['params'] ?? null
        );

        return $instance;
    }

    /**
     * var_dump() / print_r() çıktısı: parola ve DSN'deki `password=` değeri maskelenir.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $mask = \nsql\database\sql\SensitiveDataFilter::MASK;
        $info = get_object_vars($this);

        if (($info['pass'] ?? null) !== null) {
            $info['pass'] = $mask;
        }
        if (is_string($info['dsn'] ?? null)) {
            $info['dsn'] = preg_replace('/\b(password|pwd)=[^;]*/i', '$1=' . $mask, $info['dsn']);
        }
        foreach (['connection_args', 'dsn_params'] as $property) {
            if (is_array($info[$property] ?? null)) {
                $info[$property] = \nsql\database\sql\SensitiveDataFilter::mask_credentials($info[$property]);
            }
        }

        return $info;
    }

    public function __destruct()
    {
        $this->disconnect();
    }

    /**
     * Süreçteki tüm bağlantı havuzlarının toplam istatistikleri.
     */
    public static function get_pool_stats(): array
    {
        return ConnectionPool::get_stats();
    }

    /**
     * Yalnızca bu örneğin DSN/kullanıcı havuzuna ait istatistikler.
     */
    public function get_instance_pool_stats(): array
    {
        return ConnectionPool::get_stats($this->pool_key);
    }

    public function query(string $query, ?int $fetch_mode = null, mixed ...$fetch_mode_args): PDOStatement|false
    {
        $this->set_last_called_method();

        // Statement çağırana verilir: cache'teki statement'ı paylaşmaz (#96)
        $result = $this->execute_query_uncached($query, [], $fetch_mode, ...$fetch_mode_args);

        // query() her iki modda da fırlatır (geriye uyumluluk)
        if ($result === false) {
            throw $this->make_query_exception($query, []);
        }

        $is_read = preg_match('/^\s*(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|WITH)\b/i', $query, $verb) === 1;
        // WITH ... DELETE/UPDATE/INSERT yazmadır (read/write ayrımıyla aynı kural)
        if ($is_read && strtoupper($verb[1]) === 'WITH' && ! self::is_read_query($query)) {
            $is_read = false;
        }
        if (! $is_read) {
            $this->invalidate_cache_for_write($query);
            // ezSQL'den gelen kodlar yazmaları query() ile yapar; rows_affected() bunları da kapsar
            $this->last_rows_affected = $result->rowCount();
        }

        return $result;
    }

    /**
     * Aktif sürücü adı: `mysql`, `pgsql` veya `sqlite`.
     */
    public function get_driver_name(): string
    {
        return $this->driver?->get_driver_name() ?? 'mysql';
    }

    private ?string $server_version = null;

    /**
     * Veritabanı sunucusu sürümü (`PDO::ATTR_SERVER_VERSION`, ör. `8.0.36`, `10.11.6-MariaDB`).
     * Bağlantı başına bir kez okunur.
     */
    public function get_server_version(): string
    {
        return $this->server_version ??= (string) ($this->pdo?->getAttribute(PDO::ATTR_SERVER_VERSION) ?? '');
    }

    /**
     * Tek sorguda bağlanabilecek en fazla parametre sayısı (SQLite 32766, MySQL/PostgreSQL 65535).
     *
     * @internal Toplu ekleme parça boyutu için
     */
    public function max_bound_params(): int
    {
        return $this->get_driver_name() === 'sqlite' ? 32766 : 65535;
    }

    /**
     * Tablo/kolon adını doğrular ve driver'a göre quote eder (`tablo` veya `şema.tablo`).
     *
     * @throws InvalidArgumentException Ad yalnızca harf, rakam ve alt çizgiden oluşmuyorsa
     */
    public function quote_identifier(string $identifier): string
    {
        $parts = explode('.', $identifier);

        if (count($parts) > 2) {
            throw new InvalidArgumentException('Geçersiz tanımlayıcı: ' . substr($identifier, 0, 64));
        }

        foreach ($parts as $part) {
            // D bayrağı: `$` sondaki "\n"den önce eşleşmez ("users\n" geçerli sayılmaz)
            if (! preg_match('/^(?!\d+$)[A-Za-z0-9_]+$/D', $part)) {
                throw new InvalidArgumentException('Geçersiz tanımlayıcı: ' . substr($identifier, 0, 64));
            }
        }

        $quote = $this->driver?->get_identifier_quote() ?? '`';

        return implode('.', array_map(fn (string $part) => $quote . $part . $quote, $parts));
    }

    /**
     * get_row() için sorguya güvenli olduğunda `LIMIT 1` ekler.
     *
     * Yalnızca SELECT/WITH sorgularında, sorgu herhangi bir LIMIT (`LIMIT 5`, `LIMIT ?`, `LIMIT :p`,
     * subquery içi dahil) veya kilit ifadesi (`FOR UPDATE`, `FOR SHARE`, `LOCK IN SHARE MODE`)
     * içermiyorsa eklenir. Aksi halde sorgu değiştirilmez ve yalnızca ilk satır okunur.
     */
    private function with_single_row_limit(string $query): string
    {
        $query = rtrim($query, " \t\n\r\0\x0B;");

        if (! preg_match('/^\s*(SELECT|WITH)\b/i', $query)) {
            return $query;
        }

        if (preg_match('/\bLIMIT\b|\bFETCH\s+(FIRST|NEXT)\b|\bFOR\s+(UPDATE|SHARE)\b|\bLOCK\s+IN\s+SHARE\s+MODE\b/i', $query)) {
            return $query;
        }

        // Satır sonu: sorgu `-- yorum` ile bitiyorsa LIMIT yorumun içinde kalmasın
        return $query . "\nLIMIT 1";
    }

    /**
     * Tek satır döndürür. $output: self::OBJECT (varsayılan), self::ARRAY_A veya self::ARRAY_N.
     *
     * @return ($output is 'OBJECT' ? object|null : array|null)
     */
    public function get_row(string $query, array $params = [], string|int $output = self::OBJECT): object|array|null
    {
        $this->set_last_called_method();
        $fetch_mode = $this->resolve_fetch_mode($output);
        $query = $this->with_single_row_limit($query);

        // Cache anahtarı yalnızca cache kullanılabilirken hesaplanır. Tek satır sonucu ayrı anahtarla
        // saklanır: LIMIT içeren aynı sorgu get_results() ile çağrıldığında satır listesi beklenir.
        $cache_key = $this->query_cache_usable()
            ? $this->generate_query_cache_key('row:' . $this->output_key_prefix($output) . $query, $params)
            : null;
        if ($cache_key !== null) {
            $cached = $this->get_from_query_cache($cache_key);
            if ($cached !== null) {
                return $cached;
            }
        }

        // Sorguyu çalıştır
        $stmt = $this->execute_query($query, $params);
        if ($stmt === false) {
            return null;
        }

        // Sonucu al, last_results ve cache'i guncelle
        $result = $stmt->fetch($fetch_mode);
        $debug_names = $this->debug_mode && $fetch_mode === PDO::FETCH_NUM && $result !== false
            ? $this->debug_column_names($stmt)
            : null;
        $stmt->closeCursor();
        if ($result === false) {
            $result = null;
        }
        // Yalnızca debug() okur; debug kapalıyken sonucu tutmak bellek ve süre harcar.
        // ARRAY_N satırı maskeleme için adlı anahtarlara çevrilir (dönen değer değişmez).
        $this->last_results = [];
        if ($this->debug_mode && $result !== null) {
            $this->last_results = $fetch_mode === PDO::FETCH_NUM
                ? $this->name_debug_rows([$result], $debug_names)
                : [$result];
        }
        if ($result !== null && $cache_key !== null) {
            $this->add_to_query_cache($cache_key, $result, [], $this->extract_tables_from_query($query));
        }

        return $result;
    }

    /**
     * Tüm satırları döndürür. $output: self::OBJECT (varsayılan), self::ARRAY_A veya self::ARRAY_N.
     *
     * @return array<int, mixed>
     */
    public function get_results(string $query, array $params = [], string|int $output = self::OBJECT): array
    {
        $this->set_last_called_method();
        $fetch_mode = $this->resolve_fetch_mode($output);

        // Memory kontrolü
        $this->check_memory_status();

        $cache_key = $this->query_cache_usable()
            ? $this->generate_query_cache_key($this->output_key_prefix($output) . $query, $params)
            : null;
        if ($cache_key !== null) {
            $cached = $this->get_from_query_cache($cache_key);
            if (is_array($cached)) {
                return $cached;
            }
        }

        // Sorguyu çalıştır
        $stmt = $this->execute_query($query, $params);
        if ($stmt === false) {
            return [];
        }

        $results = $stmt->fetchAll($fetch_mode);
        $debug_names = $this->debug_mode && $fetch_mode === PDO::FETCH_NUM ? $this->debug_column_names($stmt) : null;
        $stmt->closeCursor();

        // rowCount() SELECT için sürücüler arası güvenilir değil; gerçek satır sayısı kullanılır
        $result_count = count($results);
        $this->warn_large_result_set($result_count);

        // Yalnızca debug() okur: debug kapalıyken tüm sonuç seti çağıran bıraktıktan sonra da bellekte kalıyordu.
        // ARRAY_N satırları maskeleme için adlı anahtarlara çevrilir.
        $this->last_results = [];
        if ($this->debug_mode) {
            $this->last_results = $fetch_mode === PDO::FETCH_NUM ? $this->name_debug_rows($results, $debug_names) : $results;
        }
        if ($cache_key !== null && $result_count <= $this->query_cache_max_rows()) {
            $this->add_to_query_cache($cache_key, $results, [], $this->extract_tables_from_query($query));
        }

        return $results;
    }

    /**
     * Tüm cache istatistiklerini döndürür
     */
    public function get_all_cache_stats(): array
    {
        return [
            'query_cache' => $this->get_cache_stats(),
            'statement_cache' => $this->get_statement_cache_stats(),
        ];
    }

    /**
     * Tüm istatistikleri döndürür
     */
    public function get_all_stats(): array
    {
        return [
            'memory' => $this->get_memory_stats(),
            'cache' => $this->get_all_cache_stats(),
            'query_analyzer' => $this->get_query_analyzer_stats(),
            'connection_pool' => $this->get_pool_stats(),
        ];
    }

    /**
     * Sorguyu çalıştırıp sonucunu sorgu cache'ine yazar.
     *
     * @throws \Exception Sorgu çalıştırılamazsa
     */
    private function load_into_query_cache(string $query, array $params, array $tags, array $tables, bool $force): bool
    {
        $cache_key = $this->generate_query_cache_key($query, $params);

        // Zaten cache'de geçerli bir kayıt varsa true döndür (süresi dolmuş kayıt yeniden yüklenir)
        if (! $force && $this->get_from_query_cache($cache_key) !== null) {
            return true;
        }

        $stmt = $this->execute_query($query, $params);
        if ($stmt === false) {
            throw new \RuntimeException($this->get_last_error() ?? 'Sorgu çalıştırılamadı.');
        }

        $results = $stmt->fetchAll(\PDO::FETCH_OBJ);
        $stmt->closeCursor();

        // Tabloları otomatik çıkar (eğer belirtilmemişse)
        if (empty($tables)) {
            $tables = $this->extract_tables_from_query($query);
        }

        return $this->add_to_query_cache($cache_key, $results, $tags, $tables);
    }

    /**
     * Kayıtlı tüm warm query'leri cache'e yükler (nsql sınıfında override edilmiş versiyon)
     *
     * @param bool $force Yeniden yükle (zaten cache'de olsa bile)
     * @return array Yüklenen cache entry sayısı ve hata bilgileri
     */
    public function warm_cache(bool $force = false): array
    {
        if (! $this->query_cache()->enabled) {
            return [
                'success' => false,
                'message' => 'Cache devre dışı',
                'loaded' => 0,
                'errors' => [],
            ];
        }

        $loaded = 0;
        $errors = [];

        foreach ($this->warm_queries as $warm_query) {
            try {
                $success = $this->load_into_query_cache(
                    $warm_query['query'],
                    $warm_query['params'] ?? [],
                    $warm_query['tags'] ?? [],
                    $warm_query['tables'] ?? [],
                    $force
                );

                if ($success) {
                    $loaded++;
                }
            } catch (\Exception $e) {
                $errors[] = [
                    'query' => $warm_query['query'],
                    'error' => $e->getMessage(),
                ];
            }
        }

        return [
            'success' => $errors === [],
            'loaded' => $loaded,
            'errors' => $errors,
        ];
    }
}
