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

    /** `src/security` opsiyonel web katmanıdır: veritabanı katmanı ona bağlanmamalı. */
    public function test_database_layer_does_not_reference_the_security_layer(): void
    {
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src/database'));
        foreach ($files as $file) {
            if ($file->isFile() && preg_match('/nsql\\\\security\\\\/', (string) file_get_contents($file->getPathname())) === 1) {
                $offenders[] = $file->getFilename();
            }
        }

        $this->assertSame([], $offenders);
    }
}
