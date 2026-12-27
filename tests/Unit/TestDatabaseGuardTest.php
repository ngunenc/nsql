<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabaseGuard;

class TestDatabaseGuardTest extends TestCase
{
    /** @return list<array{string}> */
    public static function safe_names(): array
    {
        return [['nsql_test_db'], ['nsql_test'], ['app_test_db_alt']];
    }

    /** @return list<array{string}> */
    public static function unsafe_names(): array
    {
        return [['nsql'], [''], ['production'], ['latest'], ['test_data'], ['nsql_testing'], ["nsql_test\n"], ['a`;_test']];
    }

    #[DataProvider('safe_names')]
    public function test_test_database_names_are_accepted(string $name): void
    {
        $this->assertSame($name, TestDatabaseGuard::require_test_database($name));
    }

    #[DataProvider('unsafe_names')]
    public function test_other_database_names_are_refused(string $name): void
    {
        $this->expectException(\RuntimeException::class);

        TestDatabaseGuard::require_test_database($name);
    }
}
