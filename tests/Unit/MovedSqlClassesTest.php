<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 3.x'te takma ad olarak kalan taşınmış sınıf adları 4.0 ile kaldırıldı.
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

    #[DataProvider('moved_classes')]
    public function test_only_the_new_name_resolves(string $old, string $new): void
    {
        $this->assertTrue(class_exists($new), "{$new} yüklenemedi");
        $this->assertFalse(class_exists($old), "{$old} hâlâ çözülüyor");
    }

    /** `src/security` ayrı pakettir: çekirdek ona bağlanmamalı. */
    public function test_core_does_not_reference_the_security_package(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertDirectoryDoesNotExist($root . '/src/security');

        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src'));
        foreach ($files as $file) {
            if ($file->isFile() && preg_match('/nsql\\\\security\\\\/', (string) file_get_contents($file->getPathname())) === 1) {
                $offenders[] = $file->getFilename();
            }
        }

        $this->assertSame([], $offenders);
    }

    /**
     * Kaynakta ham kontrol baytı (NUL) dosyayı araçlar için "binary" yapar: grep, diff ve
     * kod incelemesi içeriği göstermez.
     */
    public function test_source_files_contain_no_raw_nul_bytes(): void
    {
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src'));
        foreach ($files as $file) {
            if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), "\0")) {
                $offenders[] = $file->getFilename();
            }
        }

        $this->assertSame([], $offenders);
    }
}
