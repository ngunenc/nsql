<?php

namespace Tests\Unit;

use nsql\database\Nsql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * get_row() tek satır sınırını yalnızca sorguda zaten bir satır sınırı yoksa ekler.
 */
class SingleRowLimitTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function queries(): array
    {
        return [
            'plain' => ['SELECT * FROM users', true],
            'limit' => ['SELECT * FROM users LIMIT 5', false],
            'fetch first' => ['SELECT * FROM users ORDER BY id FETCH FIRST 1 ROWS ONLY', false],
            'fetch next' => ['SELECT * FROM users ORDER BY id OFFSET 2 ROWS FETCH NEXT 1 ROW ONLY', false],
        ];
    }

    #[DataProvider('queries')]
    public function test_adds_limit_only_when_needed(string $sql, bool $added): void
    {
        $db = (new \ReflectionClass(Nsql::class))->newInstanceWithoutConstructor();
        $result = (new \ReflectionMethod(Nsql::class, 'with_single_row_limit'))->invoke($db, $sql);

        $this->assertSame($added ? $sql . "\nLIMIT 1" : $sql, $result);
    }
}
