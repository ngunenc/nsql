<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Taşınan sınıfların eski adları takma ad olarak kalır.
 * Her test ayrı süreçte çalışır; aksi halde daha önce yüklenen takma ad sonucu gizler.
 */
class MovedSqlClassesTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function moved_classes(): array
    {
        $cases = [];
        foreach (['QueryAnalyzer', 'SensitiveDataFilter', 'SqlText'] as $name) {
            $cases[$name] = ["nsql\\database\\security\\{$name}", "nsql\\database\\sql\\{$name}"];
        }

        foreach (['IpResolver', 'PhpSecurityAdvisories'] as $name) {
            $cases[$name] = ["nsql\\security\\{$name}", "nsql\\database\\support\\{$name}"];
        }

        return $cases;
    }

    /** `src/security` 4.0'da ayrı pakete çıkacak: çekirdek ona bağlanmamalı. */
    public function test_core_does_not_reference_the_security_package(): void
    {
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src/database'));
        foreach ($files as $file) {
            if ($file->isFile() && preg_match('/nsql\\\\security\\\\/', (string) preg_replace('/^class_alias\(.*$/m', '', (string) file_get_contents($file->getPathname()))) === 1) {
                $offenders[] = $file->getFilename();
            }
        }

        $this->assertSame([], $offenders);
    }

    #[DataProvider('moved_classes')]
    #[RunInSeparateProcess]
    public function test_loading_new_name_declares_old_alias(string $old, string $new): void
    {
        $this->assertTrue(class_exists($new), "{$new} yüklenemedi");

        // Tip bildirimi ve instanceof autoload tetiklemez: takma ad şimdiden tanımlı olmalı.
        $this->assertTrue(class_exists($old, false), "{$old} takma adı tanımlanmadı");
    }

    #[DataProvider('moved_classes')]
    #[RunInSeparateProcess]
    public function test_old_name_alone_resolves_to_new_class(string $old, string $new): void
    {
        $this->assertTrue(class_exists($old), "{$old} yüklenemedi");
        $this->assertSame($new, (new \ReflectionClass($old))->getName());
    }
}
