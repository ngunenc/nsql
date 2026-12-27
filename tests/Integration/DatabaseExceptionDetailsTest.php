<?php

namespace Tests\Integration;

use nsql\database\exceptions\DatabaseException;
use PHPUnit\Framework\TestCase;

class DatabaseExceptionDetailsTest extends TestCase
{
    public function test_base_exception_has_details(): void
    {
        $e = new DatabaseException('x', 7, null, ['k' => 'v'], 'SELECT 1', [1]);

        $details = $e->get_details();
        $this->assertSame('x', $details['message']);
        $this->assertSame(7, $details['code']);
        $this->assertSame('SELECT 1', $details['query']);
        $this->assertSame([1], $details['params']);
        $this->assertSame(['k' => 'v'], $details['context']);
    }
}
