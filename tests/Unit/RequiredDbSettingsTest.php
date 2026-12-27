<?php

namespace Tests\Unit;

use nsql\database\Config;
use nsql\database\exceptions\ConnectionException;
use nsql\database\Nsql;
use PHPUnit\Framework\TestCase;

/**
 * Yerleşik veritabanı varsayılanı yoktur: eksik DB_* ayarı bağlanmadan bildirilir.
 */
class RequiredDbSettingsTest extends TestCase
{
    private const KEYS = ['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_DRIVER', 'DB_PORT'];

    private string $root;

    /** @var array<string, string|false> */
    private array $previous = [];

    protected function setUp(): void
    {
        foreach (self::KEYS as $key) {
            $this->previous[$key] = getenv($key);
            putenv($key);
        }
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nsql_required_' . uniqid('', true);
        mkdir($this->root, 0700, true);
        Config::set_project_root($this->root);
        Config::refresh();
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }
        Config::set_project_root(dirname(__DIR__, 2));
        Config::refresh();
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($this->root);
    }

    private function connection_error(callable $connect): string
    {
        try {
            $connect();
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
        $this->fail('Bağlantı hatası bekleniyordu');
    }

    public function test_no_builtin_database_defaults(): void
    {
        foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $key) {
            $this->assertArrayNotHasKey($key, Config::default_values());
        }
    }

    public function test_missing_settings_are_listed(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Veritabanı ayarı eksik: DB_HOST, DB_NAME, DB_USER, DB_PASS');

        new Nsql();
    }

    public function test_unset_password_is_missing(): void
    {
        putenv('DB_HOST=127.0.0.1');
        putenv('DB_NAME=app');
        putenv('DB_USER=app');

        $this->assertStringContainsString(
            'Veritabanı ayarı eksik: DB_PASS.',
            $this->connection_error(fn () => new Nsql())
        );
    }

    public function test_empty_password_is_allowed_when_set(): void
    {
        file_put_contents($this->root . '/.env', "DB_HOST=127.0.0.1\nDB_PORT=1\nDB_NAME=app\nDB_USER=app\nDB_PASS=\n");
        Config::refresh();

        $this->assertStringNotContainsString('eksik', $this->connection_error(fn () => new Nsql()));
    }

    public function test_explicit_arguments_need_no_environment(): void
    {
        $message = $this->connection_error(
            fn () => new Nsql(host: '127.0.0.1', db: 'app', user: 'app', port: 1)
        );

        $this->assertStringNotContainsString('eksik', $message);
    }

    public function test_unix_socket_needs_no_host(): void
    {
        $message = $this->connection_error(
            fn () => Nsql::connect('mysql:unix_socket=/yok.sock;dbname=app', 'app', 'x')
        );

        $this->assertStringNotContainsString('eksik', $message);
    }

    public function test_sqlite_needs_only_the_database_path(): void
    {
        $this->assertStringContainsString(
            'Veritabanı ayarı eksik: DB_NAME.',
            $this->connection_error(fn () => new Nsql(driver: 'sqlite'))
        );

        $db = new Nsql(driver: 'sqlite', db: ':memory:');
        $this->assertSame(1, (int) $db->get_var('SELECT 1'));
    }
}
