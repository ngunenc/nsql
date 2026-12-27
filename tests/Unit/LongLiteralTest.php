<?php

namespace Tests\Unit;

use nsql\database\sql\SensitiveDataFilter;
use nsql\database\sql\SqlText;
use PHPUnit\Framework\TestCase;

/**
 * Uzun string literal'i PCRE sınırına takılıp SQL metnini boşaltmaz.
 */
class LongLiteralTest extends TestCase
{
    private static function sql(string $literal): string
    {
        return "SELECT '{$literal}', \"{$literal}\" FROM t";
    }

    public function test_strip_keeps_the_statement(): void
    {
        $long = str_repeat('g', 100000);

        $this->assertSame("SELECT '', \"{$long}\" FROM t", SqlText::strip(self::sql($long)));
        $this->assertSame("SELECT '' FROM t", SqlText::strip_literals("SELECT '{$long}' FROM t"));
    }

    public function test_sensitive_params_stay_masked(): void
    {
        $sql = "UPDATE t SET note = '" . str_repeat('g', 100000) . "', password = ? WHERE id = ?";

        $this->assertSame(['********', 5], array_values(SensitiveDataFilter::mask_params($sql, ['gizli', 5])));
    }
}
