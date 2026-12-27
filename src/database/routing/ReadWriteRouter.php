<?php

namespace nsql\database\routing;

use nsql\database\Config;
use nsql\database\sql\SensitiveDataFilter;

/**
 * Okuma/yazma ayrımının durumu ve kararları: replica ayarı, yazma sonrası sticky mod ve
 * sorgunun replica'ya gidip gidemeyeceği. Bağlantı açmaz; o iş Nsql'dedir.
 *
 * @internal
 */
final class ReadWriteRouter
{
    /** Okuma gibi görünen ama primary'de çalışması gereken SELECT fonksiyonları */
    private const PRIMARY_ONLY_FUNCTIONS = '/\b(?:GET_LOCK|RELEASE_LOCK|RELEASE_ALL_LOCKS|IS_FREE_LOCK|IS_USED_LOCK'
        . '|NEXTVAL|SETVAL|LASTVAL|CURRVAL|LAST_INSERT_ID|PG_(?:TRY_)?ADVISORY_\w+|SLEEP|PG_SLEEP)\s*\(/i';

    /** @var array<string, mixed>|null */
    private ?array $config = null;
    private bool $resolved = false;
    private bool $sticky = false;
    /** Yazma sonrası sticky modun başladığı an (microtime); null = elle sabitlendi, süresiz */
    private ?float $sticky_since = null;

    public static function is_read_query(string $sql): bool
    {
        if (! preg_match('/^\s*(SELECT|WITH|SHOW|DESCRIBE|DESC|EXPLAIN)\b/i', $sql, $m)) {
            return false;
        }
        // SELECT ... INTO (OUTFILE, @var, PostgreSQL'de yeni tablo) yan etkilidir; literal'de geçen
        // "into" da primary'ye gider (güvenli yön)
        if (preg_match('/\bFOR\s+(UPDATE|SHARE)\b|\bLOCK\s+IN\s+SHARE\s+MODE\b|\bINTO\b/i', $sql)) {
            return false;
        }

        // Yan etkili / oturuma bağlı fonksiyonlar: kilit (GET_LOCK, advisory lock), sequence (nextval) ve
        // bağlantıya özgü değerler (LAST_INSERT_ID, lastval) replica'da yanlış sunucuda çalışır
        if (preg_match(self::PRIMARY_ONLY_FUNCTIONS, $sql)) {
            return false;
        }

        // EXPLAIN ANALYZE yazmayı gerçekten çalıştırır
        return ! in_array(strtoupper($m[1]), ['WITH', 'EXPLAIN'], true)
            || ! preg_match('/\b(INSERT|UPDATE|DELETE|MERGE)\b/i', $sql);
    }

    /**
     * @param array<string, mixed>|null $config
     */
    public function configure(?array $config): void
    {
        $this->config = $config;
        $this->resolved = true;
    }

    /** Replica kullanılamıyor: configure() çağrılana kadar ayrım kapalı */
    public function disable(): void
    {
        $this->configure(null);
    }

    /**
     * Elle verilen ayar; verilmediyse READ_WRITE_SPLIT ve DB_READ_* değerlerinden bir kez çözülür.
     *
     * @param callable(string): void $warn
     * @return array<string, mixed>|null
     */
    public function config(callable $warn): ?array
    {
        if ($this->resolved) {
            return $this->config;
        }
        $this->resolved = true;

        if (! (bool) Config::get('read_write_split', false)) {
            return null;
        }

        $hosts = array_values(array_filter(array_map('trim', explode(',', (string) Config::get('db_read_host', '')))));
        if ($hosts === []) {
            $warn('READ_WRITE_SPLIT=true ama DB_READ_HOST tanımlı değil; okuma/yazma ayrımı kapalı.');

            return null;
        }

        $config = ['host' => $hosts];
        foreach (['port' => 'db_read_port', 'user' => 'db_read_user', 'pass' => 'db_read_pass', 'db' => 'db_read_name'] as $key => $config_key) {
            if (Config::has($config_key)) {
                $config[$key] = Config::get($config_key);
            }
        }

        return $this->config = $config;
    }

    /** true: sonraki okumalar süresiz primary'de; false: replica yönlendirmesi yeniden açılır */
    public function pin(bool $enabled): void
    {
        $this->sticky = $enabled;
        $this->sticky_since = null;
    }

    /** Primary'de yazma yapıldı: sticky moda geç */
    public function wrote(): void
    {
        $this->sticky = true;
        $this->sticky_since = microtime(true);
    }

    /**
     * Sticky mod sürüyor mu? READ_WRITE_STICKY_SECONDS > 0 ise son yazmadan bu süre sonra biter (#90);
     * 0: örnek ömrü boyunca. pin(true) ile elle sabitleme süresizdir.
     *
     * @param callable(): float $seconds
     */
    public function prefers_primary(callable $seconds): bool
    {
        if ($this->sticky && $this->sticky_since !== null) {
            $limit = $seconds();
            if ($limit > 0 && microtime(true) - $this->sticky_since >= $limit) {
                $this->pin(false);
            }
        }

        return $this->sticky;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $info = get_object_vars($this);
        if ($info['config'] !== null) {
            $info['config'] = SensitiveDataFilter::mask_credentials($info['config']);
        }

        return $info;
    }
}
