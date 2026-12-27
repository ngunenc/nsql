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

    /**
     * @return array{0: int, 1: string}
     */
    private function run_sync(): array
    {
        $command = implode(' ', [
            escapeshellarg(PHP_BINARY),
            escapeshellarg(dirname(__DIR__, 2) . '/scripts/sync_production.php'),
            escapeshellarg('--source=' . $this->root . '/source'),
            escapeshellarg('--target=' . $this->root . '/target'),
            '2>&1',
        ]);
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
