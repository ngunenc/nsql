<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * bin/nsql ayrı süreçte, geçici bir SQLite veritabanına karşı çalıştırılır (.env ezilir).
 */
final class CliTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nsql_cli_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/migrations', 0755, true);
        $this->write_migration('2026_01_01_000000_create_cli_a', 'cli_a');
        $this->write_migration('2026_01_02_000000_create_cli_b', 'cli_b');
    }

    protected function tearDown(): void
    {
        array_map('unlink', (array) glob($this->root . '/migrations/*'));
        rmdir($this->root . '/migrations');
        array_map('unlink', (array) glob($this->root . '/*'));
        rmdir($this->root);
    }

    public function test_migrate_dry_run_does_not_apply(): void
    {
        [$code, $output] = $this->cli(['migrate', '--dry-run']);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('create_cli_a', $output);
        $this->assertSame([], $this->tables());
    }

    public function test_rollback_step_reverts_only_requested_count(): void
    {
        $this->cli(['migrate']);
        $this->assertSame(['cli_a', 'cli_b'], $this->tables());

        [$code, $output] = $this->cli(['migrate:rollback', '--step=1']);

        $this->assertSame(0, $code, $output);
        $this->assertSame(['cli_a'], $this->tables());
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function rejected_arguments(): array
    {
        return [
            'misspelled option' => [['migrate', '--dryrun']],
            'option of another command' => [['migrate:rollback', '--dry-run']],
            'zero step' => [['migrate:rollback', '--step=0']],
            'non numeric step' => [['migrate:rollback', '--step=all']],
        ];
    }

    /**
     * @param list<string> $arguments
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('rejected_arguments')]
    public function test_invalid_arguments_stop_before_touching_database(array $arguments): void
    {
        $this->cli(['migrate']);

        [$code, $output] = $this->cli($arguments);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('HATA:', $output);
        $this->assertSame(['cli_a', 'cli_b'], $this->tables());
    }

    public function test_errors_thrown_by_migrations_are_reported(): void
    {
        file_put_contents(
            $this->root . '/migrations/2026_01_03_000000_broken.php',
            "<?php\nreturn new class extends \\nsql\\database\\BaseMigration {\n"
            . "public function up(): void { throw new \\Error('boom'); }\n"
            . "public function down(): void {}\n"
            . "public function get_description(): string { return 'broken'; }\n};\n"
        );

        [$code, $output] = $this->cli(['migrate']);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('HATA: ', $output);
        $this->assertStringContainsString('boom', $output);
        $this->assertStringNotContainsString('Stack trace', $output);
    }

    /** Anahtar üretimi ngunenc/nsql-security paketindedir; çekirdek tek başınayken komut bunu söyler. */
    public function test_key_generate_asks_for_the_security_package(): void
    {
        [$code, $output] = $this->cli(['key:generate']);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('composer require ngunenc/nsql-security', $output);
        $this->assertStringNotContainsString('Stack trace', $output);
    }

    public function test_cache_clear_explains_when_there_is_no_shared_store(): void
    {
        [$code, $output] = $this->cli(['cache:clear'], ['QUERY_CACHE_DRIVER' => 'memory']);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('memory', $output);
    }

    public function test_cache_clear_fails_when_shared_store_is_unreachable(): void
    {
        [$code, $output] = $this->cli(['cache:clear'], ['QUERY_CACHE_DRIVER' => 'redis', 'REDIS_PORT' => '1']);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('HATA:', $output);
    }

    private function write_migration(string $name, string $table): void
    {
        file_put_contents(
            $this->root . "/migrations/{$name}.php",
            "<?php\nreturn new class extends \\nsql\\database\\BaseMigration {\n"
            . "public function up(): void { \$this->db->query('CREATE TABLE {$table} (id INTEGER)'); }\n"
            . "public function down(): void { \$this->db->query('DROP TABLE {$table}'); }\n"
            . "public function get_description(): string { return '{$table}'; }\n};\n"
        );
    }

    /**
     * @return list<string>
     */
    private function tables(): array
    {
        $pdo = new \PDO('sqlite:' . $this->root . '/db.sqlite');
        $statement = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'cli\\_%' ESCAPE '\\' ORDER BY name");

        return $statement === false ? [] : $statement->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @return array{0: int, 1: string}
     */
    private function cli(array $arguments, array $env = []): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/nsql', ...$arguments, '--path=' . $this->root . '/migrations'],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            null,
            $env + [
                'ENV_OVERRIDES_DOTENV' => 'true',
                'ENV' => 'testing',
                'DB_DRIVER' => 'sqlite',
                'DB_NAME' => $this->root . '/db.sqlite',
            ] + getenv()
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }
}
