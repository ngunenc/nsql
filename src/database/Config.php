<?php

namespace nsql\database;

/**
 * config
 *
 * Basit bir yapılandırma yöneticisi.
 * - .env dosyasını otomatik yükler (harici paket gerekmez)
 * - Proje kökü: NSQL_PROJECT_ROOT, ardından getcwd()/.env, sonra config.php üzerinden yukarı yürüyerek .env aranır
 * - Ortam (environment) yönetimi: production/development/testing
 * - Tip güvenli get/set (bool/int/float otomatik dönüştürme)
 * - Varsayılanlar ve önbellekleme
 */
class Config
{
    /** @var array<string, mixed> */
    private static array $config = [];
    private static bool $env_loaded = false;
    private static string $environment = 'production';
    /** Ortam açıkça verildi mi (ENV / set_environment)? false: 'production' yalnızca varsayılan */
    private static bool $environment_explicit = false;
    private static ?string $project_root = null;
    /** @var string|null Uygulama kökü (set_project_root veya tespit) */
    private static ?string $project_root_override = null;
    /** @var array<string, list<string>> istenen anahtar => denenecek anahtarlar (alias'lar sabit) */
    private static array $resolved_keys = [];
    /** set() / refresh() / set_project_root() ile artar; örnek bazlı ayar önbellekleri buna bakar */
    private static int $revision = 0;

    // Sık kullanılan varsayılan sabitler
    public const default_chunk_size = 1000;

    // PDO / bağlantı
    public const connection_timeout = 5;
    public const persistent_connection = false;

    // Connection Pool sabitleri (optimize edilmiş)
    public const health_check_interval = 60; // 30s → 60s (performans artışı)
    public const connection_idle_timeout = 600; // 300s → 600s (daha uzun idle timeout)
    public const connection_ping_idle_seconds = 30; // Bu süreden uzun boşta kalan bağlantı sorgudan önce ping'lenir (<0: hiç)
    public const min_connections = 2; // 1 → 2 (daha iyi başlangıç)
    public const max_connections = 15; // 10 → 15 (daha yüksek kapasite)
    public const max_retry_attempts = 2; // 3 → 2 (daha hızlı hata yönetimi)
    public const cleanup_probability = 5; // 10 → 5 (daha az agresif temizlik)
    public const max_failed_connections = 3; // 5 → 3 (daha hızlı recovery)

    // Performans sabitleri (optimize edilmiş)
    public const large_result_warning = 15000; // 10000 → 15000 (daha yüksek threshold)
    public const max_result_set_size = 2000000; // 1000000 → 2000000 (daha yüksek limit)
    public const memory_check_interval = 60; // 30s → 60s (performans artışı)
    public const memory_limit_warning = 201326592; // 128MB → 192MB (daha yüksek warning)
    public const memory_limit_critical = 402653184; // 256MB → 384MB (daha yüksek critical)
    public const memory_warning_ratio = 0.75; // memory_limit'in oranı (MEMORY_LIMIT_WARNING ayarlı değilse)
    public const memory_critical_ratio = 0.9;
    public const yield_unbuffered = true; // false: get_yield() tüm sonucu istemci belleğine alır (1.x davranışı)
    public const throw_on_error = true; // false: hatalarda null/[]/false döner (1.x davranışı, bkz. UPGRADE.md)
    public const transaction_retry_attempts = 1; // transaction(): deadlock/lock wait'te toplam deneme
    public const slow_query_threshold_ms = 0; // >0: bu süreyi aşan sorgular WARNING seviyesinde loglanır
    public const read_write_split = false; // true: okumalar DB_READ_HOST replica'sına gider
    public const read_write_sticky = true; // yazmadan sonra aynı örnekte okumalar primary'de kalır
    public const read_write_sticky_seconds = 0; // >0: son yazmadan bu kadar saniye sonra okumalar tekrar replica'ya
    public const orm_table_naming = 'inflector'; // 'legacy': BlogPost → blogposts (1.x davranışı)
    public const encryption_allow_v1 = true; // false: Encryption v1 (<= 1.5.22) biçimini çözmez
    public const migration_lock_timeout = 60; // migrate/rollback eşzamanlılık kilidi için bekleme (saniye)
    public const orm_track_exists = false; // true: save() INSERT/UPDATE kararını yüklenmiş olmaya göre verir
    public const orm_strict_assignment = false; // true: $model->alan = ... fillable dışı alanda InvalidArgumentException
    public const auto_adjust_chunk_size = true;
    public const min_chunk_size = 200; // 100 → 200 (daha büyük minimum chunk)
    public const max_chunk_size = 15000; // 10000 → 15000 (daha büyük maximum chunk)

    // Cache sabitleri (optimize edilmiş)
    public const query_cache_enabled = false; // opt-in: cache süreç (instance) belleğinde tutulur
    public const query_cache_timeout = 1800; // 30 dakika (3600 → 1800, daha kısa TTL)
    public const query_cache_size_limit = 200; // 100 → 200 (daha büyük cache)
    public const statement_cache_limit = 150; // 100 → 150 (daha büyük statement cache)
    public const cache_cleanup_probability = 10; // %10 olasılıkla temizlik
    public const cache_cleanup_interval = 60; // süresi dolmuş kayıt taraması en az bu kadar saniye arayla
    public const paginate_max_per_page = 1000; // paginate() per_page üst sınırı (0 = sınırsız)
    public const query_cache_driver = 'memory'; // memory | redis (production önerisi) | memcached
    public const query_cache_prefix = 'nsql_qc_';
    public const query_cache_local_verify = true; // paylaşılan store varken süreç içi isabette sürüm token'ları doğrulanır

    // Rate Limiting sabitleri
    public const rate_limit_decay = 1;
    public const rate_limit_burst = 10;
    public const rate_limit_window = 60;
    public const rate_limit_max_requests = 100;
    public const rate_limit_driver = 'database'; // database | redis (RedisRateLimiter)
    public const rate_limit_purge_probability = 0; // check_rate_limit() başına eski kayıt temizliği olasılığı (%)

    /**
     * Env / config anahtar eşlemeleri (canonical => alternatifler).
     * Örn. DB_MIN_CONNECTIONS ↔ MIN_CONNECTIONS
     *
     * @var array<string, list<string>>
     */
    private const KEY_ALIASES = [
        'MIN_CONNECTIONS' => ['DB_MIN_CONNECTIONS'],
        'MAX_CONNECTIONS' => ['DB_MAX_CONNECTIONS'],
        'HEALTH_CHECK_INTERVAL' => ['DB_HEALTH_CHECK_INTERVAL'],
        'CONNECTION_TIMEOUT' => ['DB_CONNECTION_TIMEOUT'],
        'CONNECTION_IDLE_TIMEOUT' => ['DB_CONNECTION_IDLE_TIMEOUT'],
        'CONNECTION_PING_IDLE_SECONDS' => ['DB_CONNECTION_PING_IDLE_SECONDS'],
        'POOL_LOG_FILE' => ['DB_POOL_LOG_FILE'],
        'READ_WRITE_SPLIT' => ['DB_READ_WRITE_SPLIT'],
        'MAX_RETRY_ATTEMPTS' => ['DB_MAX_RETRY_ATTEMPTS'],
        'CLEANUP_PROBABILITY' => ['DB_CLEANUP_PROBABILITY'],
        'MAX_FAILED_CONNECTIONS' => ['DB_MAX_FAILED_CONNECTIONS'],
        'QUERY_CACHE_DRIVER' => ['CACHE_DRIVER'],
        'REDIS_DATABASE' => ['REDIS_DB'],
    ];

    /**
     * Ortamı ayarla (production/development/testing gibi)
     */
    public static function set_environment(string $environment): void
    {
        self::$environment = trim($environment) !== '' ? $environment : 'production';
        self::$environment_explicit = trim($environment) !== '';
    }

    /**
     * Ortam açıkça production olarak ilan edildi mi? `ENV=production|prod` (ortam değişkeni, .env veya
     * set_environment()); ENV hiç verilmemişse `APP_ENV=production|prod`. ENV verilmediğinde geçerli olan
     * örtük 'production' varsayılanı sayılmaz.
     */
    private static function is_declared_production(): bool
    {
        self::ensure_bootstrapped();
        if (self::$environment_explicit) {
            return self::is_production();
        }

        $app_env = self::get('app_env');

        return is_string($app_env) && in_array(strtolower(trim($app_env)), ['production', 'prod'], true);
    }

    /**
     * Açıkça production ilan edilmiş ortamda güvensiz veritabanı kimlik bilgisini reddeder: boş kullanıcı
     * veya `root` + boş parola. Parolasız ama
     * adlandırılmış kullanıcı (PostgreSQL peer/trust, soket) kabul edilir.
     * Bilinçli kullanım için: `DB_ALLOW_INSECURE_CREDENTIALS=true`.
     *
     * @internal Nsql constructor'ı çağırır (SQLite hariç)
     * @throws \nsql\database\exceptions\ConnectionException Kod: ErrorCodes::CONFIGURATION_ERROR
     */
    public static function assert_production_credentials(string $user, #[\SensitiveParameter] string $pass): void
    {
        if (! self::is_declared_production() || (bool) self::get('db_allow_insecure_credentials', false)) {
            return;
        }

        $user = trim($user);
        $problem = match (true) {
            $user === '' => 'DB_USER boş',
            strtolower($user) === 'root' && $pass === '' => 'root kullanıcısı boş parolayla (DB_PASS) kullanılıyor',
            default => null,
        };
        if ($problem === null) {
            return;
        }

        throw new \nsql\database\exceptions\ConnectionException(
            'Production ortamında güvensiz veritabanı kimlik bilgisi: ' . $problem
            . '. DB_USER / DB_PASS ayarlayın; bilinçli kullanım için DB_ALLOW_INSECURE_CREDENTIALS=true.',
            code: \nsql\database\exceptions\ErrorCodes::CONFIGURATION_ERROR
        );
    }

    /**
     * Production ortamı mı? `production` ve `prod` (büyük/küçük harf duyarsız) kabul edilir;
     * `ENV=prod` yazımı anahtar üretimi gibi production korumalarını devre dışı bırakmaz.
     */
    public static function is_production(): bool
    {
        return in_array(strtolower(trim(self::$environment)), ['production', 'prod'], true);
    }

    /**
     * Geçerli ortamı döndürür
     */
    public static function get_environment(): string
    {
        return self::$environment;
    }

    /**
     * Yapılandırma değerini alır. .env > env var > dahili config > varsayılan
     * (ENV_OVERRIDES_DOTENV=true ortam değişkeniyle: env var > .env)
     * Tip dönüşümü yapar (true/false, int, float, null, JSON)
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        self::ensure_bootstrapped();

        foreach (self::resolve_keys($key) as $candidate) {
            if (array_key_exists($candidate, self::$config)) {
                return self::$config[$candidate];
            }

            $env_value = getenv($candidate);
            if ($env_value !== false) {
                $value = self::cast_value($env_value, $candidate);
                self::$config[$candidate] = $value;

                return $value;
            }
        }

        return $default;
    }

    /**
     * Yapılandırma değerini ayarlar (runtime override)
     */
    public static function set(string $key, mixed $value): void
    {
        self::ensure_bootstrapped();
        self::$revision++;
        $canonical = self::canonical_key($key);

        foreach (self::KEY_ALIASES as $canon => $aliases) {
            if ($canonical === $canon || in_array($canonical, $aliases, true)) {
                self::$config[$canon] = $value;
                foreach ($aliases as $alias) {
                    self::$config[$alias] = $value;
                }

                return;
            }
        }

        self::$config[$canonical] = $value;
    }

    /** Ortam değişkeni mevcut mu? */
    public static function has(string $key): bool
    {
        self::ensure_bootstrapped();

        foreach (self::resolve_keys($key) as $candidate) {
            if (array_key_exists($candidate, self::$config) || getenv($candidate) !== false) {
                return true;
            }
        }

        return false;
    }

    /** Tüm konfigürasyon değerlerini döndürür (kopya) */
    public static function all(): array
    {
        self::ensure_bootstrapped();

        return self::$config;
    }

    /** Proje kök dizinini döndürür */
    public static function get_project_root(): string
    {
        self::ensure_bootstrapped();

        return self::$project_root ?? (getcwd() ?: __DIR__);
    }

    /**
     * .env ve göreli yollar için proje kök dizinini sabitler (ör. index.php içinde `__DIR__`).
     * Çağrılmazsa NSQL_PROJECT_ROOT, getcwd() veya vendor üstünde .env aranır.
     */
    public static function set_project_root(?string $path): void
    {
        self::$revision++;
        self::$env_loaded = false;
        self::$config = [];
        self::$project_root = null;
        if ($path === null || trim($path) === '') {
            self::$project_root_override = null;

            return;
        }
        $trimmed = rtrim(trim($path), '/\\');
        $real = realpath($trimmed);
        self::$project_root_override = $real !== false ? $real : $trimmed;
    }

    /**
     * Yapılandırma sürümü: set(), refresh() ve set_project_root() sonrası değişir.
     *
     * @internal Nsql sıcak yol ayarlarını bununla yeniler
     */
    public static function revision(): int
    {
        return self::$revision;
    }

    /** Yüklenen .env ve config önbelleğini sıfırlar */
    public static function refresh(): void
    {
        self::$revision++;
        self::$env_loaded = false;
        self::$config = [];
        self::ensure_bootstrapped();
    }

    /**
     * Başlatma: proje kökünü belirle, .env dosyasını yükle, varsayılanları uygula
     */
    private static function ensure_bootstrapped(): void
    {
        if (self::$env_loaded) {
            return;
        }

        self::$project_root = self::detect_project_root();
        self::load_env_file(self::$project_root . DIRECTORY_SEPARATOR . '.env');
        self::normalize_aliases();
        self::apply_defaults();
        self::detect_and_set_environment();
        self::$env_loaded = true;
    }

    /** Proje kök dizinini bulur (.env dosyasının aranacağı dizin) */
    private static function detect_project_root(): string
    {
        if (self::$project_root_override !== null) {
            return self::prefer_application_root(self::$project_root_override);
        }

        $fromEnv = getenv('NSQL_PROJECT_ROOT');
        if (is_string($fromEnv) && trim($fromEnv) !== '') {
            $base = rtrim(trim($fromEnv), '/\\');
            if (is_dir($base)) {
                return self::prefer_application_root($base);
            }
        }

        // Giriş betiğinin konumu CWD'den önce gelir: `cd /tmp && php /var/www/app/cron.php` çalıştırılınca
        // /tmp/.env yüklenmez (.env gerçek ortam değişkenlerini ezdiğinden DB_HOST vb. ele geçirilebilirdi)
        $script = $_SERVER['SCRIPT_FILENAME'] ?? null;
        if (is_string($script) && $script !== '' && is_file($script)) {
            $script_dir = dirname((string) (realpath($script) ?: $script));
            $fromScript = self::find_application_root_upwards($script_dir);
            if ($fromScript !== null) {
                return $fromScript;
            }
        }

        $cwd = getcwd();
        if ($cwd !== false) {
            $fromCwd = self::find_application_root_upwards($cwd, skip_world_writable: true);
            if ($fromCwd !== null) {
                return $fromCwd;
            }
        }

        // Paket içinden yukarı yürü (src/database → …); vendor/ngunenc/nsql atlanır
        $fromPackage = self::find_application_root_upwards(__DIR__);
        if ($fromPackage !== null) {
            return $fromPackage;
        }

        $fallback = dirname(__DIR__, 2);
        if ($fallback === '') {
            return $cwd !== false ? $cwd : __DIR__;
        }

        return self::prefer_application_root($fallback);
    }

    /**
     * Log dosyası yolunu çözer: mutlak yol olduğu gibi döner; göreli yol
     * `LOG_DIR` (varsayılan `<proje kökü>/storage/logs`) altına yerleştirilir.
     */
    public static function resolve_log_path(string $file): string
    {
        if (preg_match('/^[A-Za-z]:[\\\\\/]|^[\\\\\/]/', $file)) {
            return $file;
        }

        $default_log_dir = self::get_project_root()
            . DIRECTORY_SEPARATOR . 'storage'
            . DIRECTORY_SEPARATOR . 'logs';
        $log_dir = self::get('log_dir', $default_log_dir);
        if (! is_string($log_dir) || $log_dir === '') {
            $log_dir = $default_log_dir;
        } elseif (! preg_match('/^[A-Za-z]:[\\\\\/]|^[\\\\\/]/', $log_dir)) {
            $log_dir = self::get_project_root() . DIRECTORY_SEPARATOR . $log_dir;
        }
        if (self::is_vendor_package_path($log_dir)) {
            $log_dir = self::resolve_away_from_vendor($log_dir)
                . DIRECTORY_SEPARATOR . 'storage'
                . DIRECTORY_SEPARATOR . 'logs';
        }

        return rtrim($log_dir, '/\\') . DIRECTORY_SEPARATOR . $file;
    }

    /**
     * Composer vendor paket yolu mu? (…/vendor/vendorName/packageName)
     */
    public static function is_vendor_package_path(string $path): bool
    {
        $normalized = str_replace('\\', '/', rtrim($path, '/\\'));

        return (bool) preg_match('#(?:^|/)vendor/[^/]+/[^/]+(?:/|$)#', $normalized);
    }

    /**
     * vendor/vendor/package altındaysa uygulama köküne (vendor'ın üstü) çıkar.
     */
    public static function resolve_away_from_vendor(string $path): string
    {
        $normalized = str_replace('\\', '/', rtrim($path, '/\\'));
        if (preg_match('#^(.*?)/vendor/[^/]+/[^/]+#', $normalized, $matches)) {
            $appRoot = $matches[1];
            if ($appRoot !== '') {
                return str_replace('/', DIRECTORY_SEPARATOR, $appRoot);
            }
        }

        return rtrim($path, '/\\');
    }

    /**
     * Vendor paket köküyse uygulama köküne taşı; aksi halde olduğu gibi bırak.
     */
    public static function prefer_application_root(string $path): string
    {
        $path = rtrim($path, '/\\');
        if (self::is_vendor_package_path($path)) {
            return self::resolve_away_from_vendor($path);
        }

        return $path;
    }

    /**
     * Yukarı doğru uygulama kökü ara (.env veya composer.json + vendor/autoload.php).
     * Composer paket dizinleri aday olarak reddedilir.
     */
    private static function find_application_root_upwards(string $start, bool $skip_world_writable = false): ?string
    {
        $dir = rtrim($start, '/\\');
        for ($i = 0; $i < 16; $i++) {
            if (! self::is_vendor_package_path($dir) && ! ($skip_world_writable && self::is_world_writable_dir($dir))) {
                $hasEnv = is_file($dir . DIRECTORY_SEPARATOR . '.env');
                $hasComposerApp = is_file($dir . DIRECTORY_SEPARATOR . 'composer.json')
                    && is_file($dir . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php');

                if ($hasEnv || $hasComposerApp) {
                    return $dir;
                }
            }

            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }

        return null;
    }

    /**
     * Herkesin yazabildiği dizin mi (`/tmp` gibi)? Böyle bir dizindeki `.env` başka bir kullanıcı
     * tarafından bırakılmış olabilir; kök adayı olarak kullanılmaz. Windows'ta izinler raporlanmaz.
     */
    private static function is_world_writable_dir(string $dir): bool
    {
        if (PHP_OS_FAMILY === 'Windows' || ! is_dir($dir)) {
            return false;
        }

        $perms = @fileperms($dir);

        return $perms !== false && ($perms & 0002) === 0002;
    }

    /** .env dosyasını okuyup self::$config içine yükler (stream-based okuma ile optimize edilmiş) */
    private static function load_env_file(string $env_path): void
    {
        if (! is_file($env_path) || ! is_readable($env_path)) {
            return;
        }

        // Stream-based okuma (büyük dosyalar için memory-friendly)
        $handle = @fopen($env_path, 'r');
        if ($handle === false) {
            return;
        }

        try {
            $line_number = 0;
            $max_lines = 10000; // Güvenlik: maksimum satır sayısı (dosya boyutu kontrolü)
            $env_wins = self::env_overrides_dotenv();
            $conflicts = [];

            while (($line = fgets($handle)) !== false && $line_number < $max_lines) {
                $line_number++;
                $parsed = self::parse_env_line($line);
                if ($parsed === null) {
                    continue;
                }

                [$key, $value, $quoted] = $parsed;

                $real = getenv($key);
                if ($real !== false && $real !== $value && str_starts_with($key, 'DB_')) {
                    $conflicts[] = $key;
                }

                // ENV_OVERRIDES_DOTENV=true: gerçek ortam değişkeni .env değerine üstün gelir (#93)
                if ($env_wins && $real !== false) {
                    continue;
                }

                // Tırnaklı değer olduğu gibi string kalır (ör. DB_PASS="0123")
                self::$config[$key] = $quoted ? $value : self::cast_value($value, $key);
            }

            // Hangi veritabanına bağlanıldığı sessizce değişmesin (yalnızca anahtar adları yazılır)
            // Öncelik açıkça seçilmişse (true / false) bilinçli tercihtir; her istekte log yazılmaz
            if ($conflicts !== [] && getenv('ENV_OVERRIDES_DOTENV') === false) {
                error_log(
                    'Config: ortam değişkeni ile .env farklı: ' . implode(', ', $conflicts) . '; '
                    . '.env değeri kullanılıyor. Uyarıyı kapatmak için ENV_OVERRIDES_DOTENV ortam değişkenini '
                    . 'true veya false olarak açıkça verin.'
                );
            }

            // Maksimum satır sayısı aşıldıysa uyar
            if ($line_number >= $max_lines) {
                error_log("Config: .env dosyası çok büyük (max {$max_lines} satır), kalan satırlar okunmadı");
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * `.env` satırını ayrıştırır (#93):
     * - Boş ve `#` ile başlayan satırlar atlanır; `export ` öneki yok sayılır.
     * - Tırnaklı değer (`"…"` / `'…'`) kapanış tırnağına kadar olduğu gibi alınır; sonrasındaki yorum atılır.
     * - Tırnaksız değerde boşluktan sonra gelen `#` satır sonu yorumudur (`A=1 # not` → `1`);
     *   boşluksuz `#` değerin parçasıdır (`PASS=ab#cd`).
     *
     * @internal
     * @return array{0: string, 1: string, 2: bool}|null [anahtar, değer, tırnaklı mı]
     */
    public static function parse_env_line(string $line): ?array
    {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            return null;
        }

        if (preg_match('/^export\s+/', $line, $m)) {
            $line = substr($line, strlen($m[0]));
        }

        $pos = strpos($line, '=');
        if ($pos === false) {
            return null;
        }

        $key = strtoupper(trim(substr($line, 0, $pos)));
        if ($key === '') {
            return null;
        }
        $after = substr($line, $pos + 1);
        $raw = ltrim($after);

        $quote = $raw[0] ?? '';
        if ($quote === '"' || $quote === "'") {
            $end = strpos($raw, $quote, 1);
            if ($end !== false) {
                return [$key, substr($raw, 1, $end - 1), true];
            }
        }

        // `=` sonrasındaki boşluk da sayılır: `A= # not` → ''
        $value = preg_replace('/\s+#.*$/s', '', $after) ?? $after;

        return [$key, trim($value), false];
    }

    /**
     * ENV_OVERRIDES_DOTENV yalnızca gerçek ortam değişkeninden okunur (.env kendi önceliğini belirleyemez).
     * Varsayılan false (.env üstün): sistemde kalmış bir DB_* değişkeni uygulamayı başka veritabanına
     * bağlamasın. Docker / K8s / CI için true yapın. Değişken hiç verilmemişse farklı olan DB_*
     * anahtarları loglanır.
     */
    private static function env_overrides_dotenv(): bool
    {
        $raw = getenv('ENV_OVERRIDES_DOTENV');

        return $raw !== false && in_array(strtolower(trim($raw)), ['1', 'true', 'on', 'yes'], true);
    }

    /** Ortamı ENV değişkenlerinden tahmin eder ve set eder */
    private static function detect_and_set_environment(): void
    {
        $env = getenv('ENV') ?: (self::$config['ENV'] ?? null);
        if (is_string($env) && $env !== '') {
            self::$environment = $env;
            self::$environment_explicit = true;
        }
    }

    /** Varsayılanları uygular (sadece set edilmemişse) — anahtarlar UPPER_SNAKE */
    private static function apply_defaults(): void
    {
        foreach (self::default_values() as $k => $v) {
            if (! self::has_any_key($k)) {
                self::$config[$k] = $v;
            }
        }
    }

    /**
     * Tek doğruluk kaynağı: env/config varsayılanları (class constant'larla hizalı).
     *
     * @return array<string, mixed>
     */
    public static function default_values(): array
    {
        return [
            // DB
            // DB_HOST / DB_NAME / DB_USER / DB_PASS burada yok: yerleşik veritabanı bilgisi kullanılmaz,
            // eksikse nsql bağlanmadan hata verir. DB_PORT / DB_CHARSET varsayılanını sürücü belirler.
            'DB_DRIVER' => 'mysql',

            // PDO/options
            'CONNECTION_TIMEOUT' => self::connection_timeout,
            'PERSISTENT_CONNECTION' => self::persistent_connection,

            // Connection pool
            'HEALTH_CHECK_INTERVAL' => self::health_check_interval,
            'CONNECTION_IDLE_TIMEOUT' => self::connection_idle_timeout,
            'CONNECTION_PING_IDLE_SECONDS' => self::connection_ping_idle_seconds,
            'MIN_CONNECTIONS' => self::min_connections,
            'MAX_CONNECTIONS' => self::max_connections,
            'MAX_RETRY_ATTEMPTS' => self::max_retry_attempts,
            'CLEANUP_PROBABILITY' => self::cleanup_probability,
            'MAX_FAILED_CONNECTIONS' => self::max_failed_connections,

            // Debug & Log
            'DEBUG_MODE' => false,
            'LOG_FILE' => 'error_log.txt',
            'AUDIT_LOG_FILE' => 'audit_log.txt',
            'LOG_DIR' => null,
            'LOG_MAX_SIZE' => 1048576,

            // Cache
            'STATEMENT_CACHE_LIMIT' => self::statement_cache_limit,
            'QUERY_CACHE_ENABLED' => self::query_cache_enabled,
            'QUERY_CACHE_TIMEOUT' => self::query_cache_timeout,
            'QUERY_CACHE_SIZE_LIMIT' => self::query_cache_size_limit,
            'CACHE_CLEANUP_PROBABILITY' => self::cache_cleanup_probability,
            'CACHE_CLEANUP_INTERVAL' => self::cache_cleanup_interval,
            'PAGINATE_MAX_PER_PAGE' => self::paginate_max_per_page,
            'QUERY_CACHE_DRIVER' => self::query_cache_driver,
            'QUERY_CACHE_PREFIX' => self::query_cache_prefix,
            'QUERY_CACHE_LOCAL_VERIFY' => self::query_cache_local_verify,
            'REDIS_HOST' => '127.0.0.1',
            'REDIS_PORT' => 6379,
            'REDIS_PASSWORD' => null,
            'REDIS_DATABASE' => 0,
            'REDIS_TIMEOUT' => 2,
            'MEMCACHED_HOST' => '127.0.0.1',
            'MEMCACHED_PORT' => 11211,

            // Performans
            'LARGE_RESULT_WARNING' => self::large_result_warning,
            'MAX_RESULT_SET_SIZE' => self::max_result_set_size,
            'MEMORY_CHECK_INTERVAL' => self::memory_check_interval,
            // MEMORY_LIMIT_WARNING / MEMORY_LIMIT_CRITICAL bilerek varsayılansız: ayarlanmadıklarında
            // eşikler ini memory_limit'e oranla hesaplanır (optimization\memory_monitor::thresholds).
            'MEMORY_WARNING_RATIO' => self::memory_warning_ratio,
            'MEMORY_CRITICAL_RATIO' => self::memory_critical_ratio,
            'YIELD_UNBUFFERED' => self::yield_unbuffered,
            'THROW_ON_ERROR' => self::throw_on_error,
            'TRANSACTION_RETRY_ATTEMPTS' => self::transaction_retry_attempts,
            'SLOW_QUERY_THRESHOLD_MS' => self::slow_query_threshold_ms,
            'READ_WRITE_SPLIT' => self::read_write_split,
            'READ_WRITE_STICKY' => self::read_write_sticky,
            'READ_WRITE_STICKY_SECONDS' => self::read_write_sticky_seconds,
            'ORM_TABLE_NAMING' => self::orm_table_naming,
            'ORM_TRACK_EXISTS' => self::orm_track_exists,
            'ORM_STRICT_ASSIGNMENT' => self::orm_strict_assignment,
            'MIGRATION_LOCK_TIMEOUT' => self::migration_lock_timeout,
            'ENCRYPTION_ALLOW_V1' => self::encryption_allow_v1,
            'AUTO_ADJUST_CHUNK_SIZE' => self::auto_adjust_chunk_size,
            'MIN_CHUNK_SIZE' => self::min_chunk_size,
            'MAX_CHUNK_SIZE' => self::max_chunk_size,

            // Rate limiting
            'RATE_LIMIT_DECAY' => self::rate_limit_decay,
            'RATE_LIMIT_BURST' => self::rate_limit_burst,
            'RATE_LIMIT_WINDOW' => self::rate_limit_window,
            'RATE_LIMIT_MAX_REQUESTS' => self::rate_limit_max_requests,
            'RATE_LIMIT_PURGE_PROBABILITY' => self::rate_limit_purge_probability,
            'RATE_LIMIT_DRIVER' => self::rate_limit_driver,

            // Güvenlik
            'SECURITY_STRICT_MODE' => false,
            'TRUSTED_PROXIES' => '',

            // Migration (göreli yollar proje köküne göre çözülür)
            'MIGRATIONS_PATH' => 'database/migrations',
            'SEEDS_PATH' => 'database/seeds',
            'SCHEMA_PATH' => 'database/schema.php',
        ];
    }

    /**
     * DB_* pool anahtarlarını canonical anahtarlara kopyalar.
     */
    private static function normalize_aliases(): void
    {
        foreach (self::KEY_ALIASES as $canonical => $aliases) {
            if (array_key_exists($canonical, self::$config)) {
                continue;
            }
            foreach ($aliases as $alias) {
                if (array_key_exists($alias, self::$config)) {
                    self::$config[$canonical] = self::$config[$alias];
                    break;
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function resolve_keys(string $key): array
    {
        return self::$resolved_keys[$key] ??= self::build_resolved_keys($key);
    }

    /**
     * @return list<string>
     */
    private static function build_resolved_keys(string $key): array
    {
        $canonical = self::canonical_key($key);
        $keys = [$canonical];

        if (isset(self::KEY_ALIASES[$canonical])) {
            foreach (self::KEY_ALIASES[$canonical] as $alias) {
                $keys[] = $alias;
            }
        }

        // Ters yön: DB_MIN_CONNECTIONS istendiğinde MIN_CONNECTIONS de dene
        foreach (self::KEY_ALIASES as $canon => $aliases) {
            if (in_array($canonical, $aliases, true) && ! in_array($canon, $keys, true)) {
                $keys[] = $canon;
            }
        }

        return $keys;
    }

    private static function canonical_key(string $key): string
    {
        return strtoupper(trim($key));
    }

    private static function has_any_key(string $canonical): bool
    {
        foreach (self::resolve_keys($canonical) as $candidate) {
            if (array_key_exists($candidate, self::$config) || getenv($candidate) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Kimlik bilgisi taşıyan anahtar mı? Bu değerler tip dönüşümüne uğramaz
     * (`DB_PASS=0123` → `"0123"`, `DB_PASS=yes` → `"yes"`).
     */
    public static function is_credential_key(string $key): bool
    {
        return preg_match('/(?:^|_)(?:PASS|PASSWORD|USER|USERNAME|NAME|TOKEN|SECRET|KEY)$/', self::canonical_key($key)) === 1;
    }

    /**
     * Dizge tabanlı değerleri uygun tipe dönüştürür
     */
    private static function cast_value(mixed $value, string $key = ''): mixed
    {
        if (! is_string($value) || ($key !== '' && self::is_credential_key($key))) {
            return $value;
        }

        $lower = strtolower(trim($value));
        if ($lower === 'true' || $lower === 'yes' || $lower === 'on') {
            return true;
        }
        if ($lower === 'false' || $lower === 'no' || $lower === 'off') {
            return false;
        }
        if ($lower === 'null' || $lower === '(null)') {
            return null;
        }
        if (is_numeric($value)) {
            // 1.0 -> float, 1 -> int
            return str_contains($value, '.') ? (float)$value : (int)$value;
        }
        // JSON heuri: {, [, "
        $first = $value[0] ?? '';
        if ($first === '{' || $first === '[') {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
        }

        return $value;
    }
}
