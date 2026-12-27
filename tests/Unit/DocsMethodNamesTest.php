<?php

declare(strict_types=1);

namespace Tests\Unit;

use nsql\database\Nsql;
use PHPUnit\Framework\TestCase;

/**
 * Dokümanlardaki PHP örnekleri var olan metot ve sınıf adlarını kullanmalı.
 * CHANGELOG.md ve UPGRADE.md eski adları bilerek anar, denetlenmez.
 */
final class DocsMethodNamesTest extends TestCase
{
    /** Başka kütüphaneden / eski sürümden geçiş örneklerinde bilerek yazılan adlar */
    private const INTENTIONAL_OLD_NAMES = [
        'kullanim-klavuzu.md: escape()',
        'migration-guide.md: beginTransaction()',
        'migration-guide.md: commitTransaction()',
        'migration-guide.md: rollbackTransaction()',
    ];

    /** ngunenc/nsql-security paketinin sınıfları; çekirdek testlerinde yüklü değildir */
    private const SECURITY_PACKAGE_CLASSES = [
        'AuditLogger', 'Encryption', 'KeyManager', 'RateLimiter', 'RateLimiterInterface',
        'RedisRateLimiter', 'SecurityManager', 'Session', 'SessionManager',
    ];

    public function test_static_calls_on_library_classes_exist(): void
    {
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $class = 'nsql\\' . str_replace(['/', '\\', '.php'], ['\\', '\\', ''], substr($file->getPathname(), strlen(dirname(__DIR__, 2) . '/src/')));
            if (class_exists($class)) {
                $classes[(new \ReflectionClass($class))->getShortName()] = $class;
            }
        }

        $missing = [];
        foreach (self::php_blocks() as [$file, $code]) {
            preg_match_all('/\b([A-Z]\w*)::([a-z_]\w*)\(/', $code, $matches, PREG_SET_ORDER);
            foreach ($matches as [, $short, $method]) {
                // ORM modellerindeki örnek sınıflar (User::find vb.) kütüphane sınıfı değildir
                if (isset($classes[$short]) && ! method_exists($classes[$short], $method)) {
                    $missing["{$file}: {$short}::{$method}()"] = true;
                }
            }
        }

        $this->assertSame([], array_keys($missing));
    }

    public function test_nsql_methods_used_in_examples_exist(): void
    {
        $missing = [];
        foreach (self::php_blocks() as [$file, $code]) {
            preg_match_all('/(?:\$db->|\bNsql::|\bnsql::)([A-Za-z_]\w*)\(/', $code, $matches);
            foreach ($matches[1] as $method) {
                // PHP metot adları büyük/küçük harfe duyarsızdır
                if (! method_exists(Nsql::class, $method)) {
                    $missing["{$file}: {$method}()"] = true;
                }
            }
        }

        $this->assertSame([], array_values(array_diff(array_keys($missing), self::INTENTIONAL_OLD_NAMES)));
    }

    /**
     * PSR-4 yüklemesi Linux'ta büyük/küçük harfe duyarlıdır: `use nsql\database\nsql;` orada çalışmaz.
     */
    public function test_imported_classes_exist_with_exact_case(): void
    {
        $wrong = [];
        foreach (self::php_blocks() as [$file, $code]) {
            preg_match_all('/^\s*use\s+(nsql\\\\[\w\\\\]+?)(?:\s+as\s+\w+)?;/m', $code, $matches);
            foreach ($matches[1] as $name) {
                if (in_array(str_replace('nsql\\security\\', '', $name), self::SECURITY_PACKAGE_CLASSES, true)) {
                    continue;
                }
                $exists = class_exists($name) || interface_exists($name) || trait_exists($name);
                if (! $exists || (new \ReflectionClass($name))->getName() !== $name) {
                    $wrong["{$file}: {$name}"] = true;
                }
            }
        }

        $this->assertSame([], array_keys($wrong));
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private static function php_blocks(): array
    {
        $root = dirname(__DIR__, 2);
        $blocks = [];
        foreach (array_merge([$root . '/README.md'], (array) glob($root . '/docs/*.md')) as $path) {
            preg_match_all('/^```php\s*$(.*?)^```/ms', str_replace("\r\n", "\n", (string) file_get_contents((string) $path)), $matches);
            foreach ($matches[1] as $code) {
                $blocks[] = [basename((string) $path), $code];
            }
        }

        return $blocks;
    }
}
