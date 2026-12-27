<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 1.x snake_case sınıf adları 3.0 ile kaldırıldı.
 */
class LegacyClassNameTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function removed_names(): array
    {
        $names = [
            'nsql\\database\\query_builder',
            'nsql\\database\\migration_manager',
            'nsql\\database\\base_migration',
            'nsql\\security\\ip_resolver',
            'nsql\\security\\security_manager',
            'nsql\\security\\session_manager',
            'nsql\\database\\security\\sensitive_data_filter',
            'nsql\\database\\security\\query_analyzer',
        ];

        return array_combine($names, array_map(fn ($n) => [$n], $names));
    }

    #[DataProvider('removed_names')]
    public function test_snake_case_names_no_longer_resolve(string $name): void
    {
        $this->assertFalse(class_exists($name), "{$name} hâlâ çözülüyor");
    }
}
