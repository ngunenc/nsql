<?php

namespace Tests\Unit;

use nsql\database\security\SensitiveDataFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AuditSqlMaskingTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function statements(): array
    {
        return [
            'double quoted' => ['WHERE p = "hunter2"', "WHERE p = '***'"],
            'numbers' => ['WHERE card = 4111111111111111 AND r = 1.5e3', "WHERE card = '***' AND r = '***'"],
            'hex' => ['WHERE k = 0xDEADBEEF', "WHERE k = '***'"],
            'identifiers and placeholders kept' => [
                'SELECT `a1` FROM t2 WHERE b3 = ? AND c = :p4 AND d = $1',
                'SELECT `a1` FROM t2 WHERE b3 = ? AND c = :p4 AND d = $1',
            ],
            'doubled quote' => ["WHERE a = 'it''s' AND b = c", "WHERE a = '***' AND b = c"],
            'unterminated quote' => ["WHERE p = 'hunter2 AND x = y", "WHERE p = '***'"],
            'backslash is dialect dependent' => ["WHERE a = 'x\\' AND p = 'hunter2'", "WHERE a = '***'"],
            'dollar quoted' => ['SELECT $tag$hunter2$tag$, $$s3cret$$', "SELECT '***', '***'"],
            'hash comment' => ["WHERE n = '' OR 1=1 # ' AND p = 'hunter2'", "WHERE n = '***' OR '***'='***' '***'"],
            'dash without space' => ["SELECT 1--' x\nAND p = 'hunter2'", "SELECT '***''***'"],
            'digit separators and bits' => ['a = 4111_1111 AND b = 0b1010', "a = '***' AND b = '***'"],
            'comments' => ["SELECT a -- it's hunter2\nFROM t /* pw hunter2 */", "SELECT a -- ***\nFROM t /* *** */"],
        ];
    }

    #[DataProvider('statements')]
    public function test_statement_values_are_masked(string $sql, string $expected): void
    {
        $this->assertSame($expected, SensitiveDataFilter::mask_sql_for_audit($sql));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function messages(): array
    {
        return [
            'pgsql key' => ['DETAIL:  Key (email)=(hunter2) already exists.'],
            'pgsql failing row' => ['DETAIL:  Failing row contains (1, hunter2, null).'],
            'pgsql line excerpt' => ["ERROR:  syntax error\nLINE 1: ...nter' AND p = hunter2"],
            'mysql unescaped apostrophe' => ["1062 Duplicate entry 'O'Brien hunter2' for key 'users.name'"],
            'mysql unescaped column value' => ["1366 Incorrect string value: 'O'Brien hunter2' for column 'name' at row 1"],
            'mysql near' => ["1064 syntax error near 'p = 'hunter2'' at line 1"],
        ];
    }

    #[DataProvider('messages')]
    public function test_driver_message_values_are_masked(string $message): void
    {
        $this->assertStringNotContainsString('hunter2', SensitiveDataFilter::mask_error_for_audit($message));
    }
}
