<?php

// Benchmark bootstrap

require_once __DIR__ . '/../vendor/autoload.php';

use nsql\database\Config;
use nsql\database\Nsql;

Config::set_project_root(dirname(__DIR__));

/**
 * Ortak bağlantıları hazırlar ve yardımcı fonksiyonlar sağlar
 */

// Ortam
Config::set_environment(getenv('ENV') ?: 'development');

// Bağlantı bilgileri (.env / ortam değişkeni; yerleşik varsayılan yoktur)
foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $key) {
    if (! Config::has($key)) {
        fwrite(STDERR, "Hata: {$key} tanımlı değil (.env veya ortam değişkeni).\n");
        exit(1);
    }
}
$db_host = Config::get('db_host');
$db_name = Config::get('db_name');
$db_user = Config::get('db_user');
$db_pass = Config::get('db_pass');
$db_charset = Config::get('db_charset', 'utf8mb4');

// DSN
$dsn = "mysql:host={$db_host};dbname={$db_name};charset={$db_charset}";

// Benchmark için cache'i etkinleştir (nsql constructor öncesi)
Config::set('query_cache_enabled', true);
Config::set('query_cache_timeout', 1800);
Config::set('query_cache_size_limit', 200);

// nsql bağlantısı
$nsql = new Nsql();

// PDO bağlantısı (karşılaştırma için)
$pdo = new PDO($dsn, (string)$db_user, (string)$db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

// ezSQL (opsiyonel) - mevcutsa dahil et
$ezsql = null;
if (class_exists('ezSQL_mysqli') || class_exists('ezSQL_pdo')) {
    // Projede ezSQL yoksa bu bölüm atlanır; kullanıcı eklerse otomatik devreye girer
    // Burada ezSQL örneği oluşturmayı kullanıcıya bırakıyoruz
}

/**
 * Basit süre ölçer
 */
function timer_start(): float { return microtime(true); }
function timer_end(float $start): float { return (microtime(true) - $start) * 1000.0; }

/**
 * Bellek yardımcıları
 */
function memory_snapshot(): array {
    return [
        'current' => memory_get_usage(true),
        'peak' => memory_get_peak_usage(true),
    ];
}

function format_bytes(int $bytes): string {
    $units = ['B','KB','MB','GB','TB'];
    $pow = $bytes > 0 ? floor(log($bytes, 1024)) : 0;
    $pow = min($pow, count($units) - 1);
    $bytes = $bytes / (1 << (10 * $pow));
    return round($bytes, 2) . ' ' . $units[$pow];
}

/**
 * users tablosunu ve test verisini hazırlar
 */
function ensure_bench_users_seed(PDO $pdo, int $min_rows = 20000): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS bench_users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            email VARCHAR(255) NOT NULL,
            active TINYINT(1) DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_active (active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $count = (int)$pdo->query('SELECT COUNT(*) FROM bench_users')->fetchColumn();
    if ($count >= $min_rows) {
        return;
    }

    $target = $min_rows - $count;
    $chunk = 1000;
    $stmt = $pdo->prepare('INSERT INTO bench_users (name, email, active) VALUES (:name, :email, :active)');
    $pdo->beginTransaction();
    try {
        for ($i = 1; $i <= $target; $i++) {
            $name = 'User ' . ($count + $i);
            $email = 'user' . ($count + $i) . '@example.com';
            $active = (($count + $i) % 2) ? 1 : 0;
            $stmt->execute([
                'name' => $name,
                'email' => $email,
                'active' => $active,
            ]);
            if ($i % $chunk === 0) {
                $pdo->commit();
                $pdo->beginTransaction();
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

// Seed verisi hazırla (bench_users tablosu ve en az 20k satır)
ensure_bench_users_seed($pdo, 20000);

/**
 * Sonuçları tablo biçiminde yazdırma
 */
function print_results(array $rows): void {
    $headers = array_keys(reset($rows));
    $widths = [];
    foreach ($headers as $h) { $widths[$h] = strlen($h); }
    foreach ($rows as $row) {
        foreach ($row as $k => $v) {
            $widths[$k] = max($widths[$k], strlen((string)$v));
        }
    }
    $line = function() use ($widths) {
        echo '+';
        foreach ($widths as $w) echo str_repeat('-', $w + 2) . '+';
        echo PHP_EOL;
    };
    $line();
    echo '| ';
    foreach ($headers as $h) echo str_pad($h, $widths[$h]) . ' | ';
    echo PHP_EOL;
    $line();
    foreach ($rows as $row) {
        echo '| ';
        foreach ($headers as $h) echo str_pad((string)$row[$h], $widths[$h]) . ' | ';
        echo PHP_EOL;
    }
    $line();
}

return [
    'nsql' => $nsql,
    'pdo' => $pdo,
    'ezsql' => $ezsql,
    'dsn' => $dsn,
];


