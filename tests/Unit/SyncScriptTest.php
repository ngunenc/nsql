<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class SyncScriptTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nsql_sync_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/source/src', 0755, true);
        mkdir($this->root . '/target', 0755, true);
        file_put_contents($this->root . '/source/src/A.php', '<?php // a');
        file_put_contents($this->root . '/source/src/B.php', '<?php // b');
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function test_successful_sync_exits_zero(): void
    {
        [$code, $output] = $this->run_sync();

        $this->assertSame(0, $code, $output);
        $this->assertFileExists($this->root . '/target/src/B.php');
    }

    public function test_file_copy_failure_inside_directory_is_reported(): void
    {
        // Hedefte aynı adlı bir dizin var: kopyalama başarısız olur.
        mkdir($this->root . '/target/src/A.php', 0755, true);

        [$code, $output] = $this->run_sync();

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('A.php', $output);
        $this->assertStringContainsString('✗ src/', $output);
        // Diğer dosyalar yine de kopyalanır.
        $this->assertFileExists($this->root . '/target/src/B.php');
    }

    public function test_subdirectory_creation_failure_is_reported(): void
    {
        mkdir($this->root . '/source/src/empty');
        mkdir($this->root . '/target/src');
        file_put_contents($this->root . '/target/src/empty', 'x');

        [$code, $output] = $this->run_sync();

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('empty', $output);
    }

    public function test_changed_file_with_same_size_and_newer_target_is_copied(): void
    {
        mkdir($this->root . '/target/src');
        file_put_contents($this->root . '/target/src/A.php', '<?php // x');
        touch($this->root . '/target/src/A.php', time() + 3600);

        [$code, $output] = $this->run_sync();

        $this->assertSame(0, $code, $output);
        $this->assertSame('<?php // a', file_get_contents($this->root . '/target/src/A.php'));
    }

    public function test_stale_files_are_kept_without_clean(): void
    {
        $this->stale_target();

        [$code, $output] = $this->run_sync();

        $this->assertSame(0, $code, $output);
        $this->assertFileExists($this->root . '/target/src/old/Stale.php');
    }

    public function test_clean_removes_only_stale_files_under_src(): void
    {
        $this->stale_target();

        [$code, $output] = $this->run_sync(['--clean']);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Stale.php', $output);
        $this->assertStringContainsString('composer dump-autoload', $output);
        $this->assertDirectoryDoesNotExist($this->root . '/target/src/old');
        $this->assertFileExists($this->root . '/target/src/A.php');
        $this->assertFileExists($this->root . '/target/src/debug.log');
        $this->assertFileExists($this->root . '/target/app.php');
    }

    public function test_clean_dry_run_lists_without_deleting(): void
    {
        $this->stale_target();

        [$code, $output] = $this->run_sync(['--clean', '--dry-run']);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Stale.php', $output);
        $this->assertFileExists($this->root . '/target/src/old/Stale.php');
    }

    public function test_clean_is_skipped_when_copy_fails(): void
    {
        $this->stale_target();
        mkdir($this->root . '/target/src/A.php');

        [$code, $output] = $this->run_sync(['--clean']);

        $this->assertSame(1, $code, $output);
        $this->assertFileExists($this->root . '/target/src/old/Stale.php');
    }

    public function test_clean_is_refused_for_empty_source_src(): void
    {
        $this->stale_target();
        unlink($this->root . '/source/src/A.php');
        unlink($this->root . '/source/src/B.php');

        [$code, $output] = $this->run_sync(['--clean']);

        $this->assertSame(1, $code, $output);
        $this->assertFileExists($this->root . '/target/src/old/Stale.php');
    }

    public function test_clean_is_refused_for_nested_directories(): void
    {
        mkdir($this->root . '/source/copy/src', 0755, true);
        file_put_contents($this->root . '/source/copy/src/Stale.php', 'x');

        [$code, $output] = $this->run_sync(['--clean', '--target=' . $this->root . '/source/copy']);

        $this->assertSame(1, $code, $output);
        $this->assertFileExists($this->root . '/source/copy/src/Stale.php');
    }

    public function test_clean_is_refused_towards_development(): void
    {
        $this->stale_target();

        [$code, $output] = $this->run_sync(['--clean', '--direction=to-development']);

        $this->assertSame(1, $code, $output);
        $this->assertFileExists($this->root . '/target/src/old/Stale.php');
    }

    public function test_clean_is_refused_when_target_src_is_not_nsql(): void
    {
        $this->stale_target();
        unlink($this->root . '/target/src/database/Nsql.php');

        [$code, $output] = $this->run_sync(['--clean']);

        $this->assertSame(1, $code, $output);
        $this->assertFileExists($this->root . '/target/src/old/Stale.php');
    }

    private function stale_target(): void
    {
        mkdir($this->root . '/target/src/old', 0755, true);
        mkdir($this->root . '/target/src/database');
        file_put_contents($this->root . '/target/src/database/Nsql.php', '<?php // nsql');
        file_put_contents($this->root . '/target/src/old/Stale.php', '<?php // eski');
        file_put_contents($this->root . '/target/src/debug.log', 'log');
        file_put_contents($this->root . '/target/app.php', '<?php // uygulama');
    }

    /**
     * @param list<string> $extra --target verilirse varsayılan hedef eklenmez
     * @return array{0: int, 1: string}
     */
    private function run_sync(array $extra = []): array
    {
        if (preg_grep('/^--target=/', $extra) === []) {
            $extra[] = '--target=' . $this->root . '/target';
        }
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            dirname(__DIR__, 2) . '/scripts/sync_production.php',
            '--source=' . $this->root . '/source',
            ...$extra,
        ])) . ' 2>&1';
        exec($command, $lines, $code);

        return [$code, implode("\n", $lines)];
    }

    private function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
                $this->remove($path . DIRECTORY_SEPARATOR . $entry);
            }
            rmdir($path);
        } elseif (file_exists($path)) {
            unlink($path);
        }
    }
}
