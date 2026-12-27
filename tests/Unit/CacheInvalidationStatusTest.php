<?php

declare(strict_types=1);

namespace Tests\Unit;

use nsql\database\Nsql;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;

final class CacheInvalidationStatusTest extends TestCase
{
    public function test_failed_store_invalidation_is_reported_as_pending(): void
    {
        $store = $this->createStub(CacheInterface::class);
        $store->method('setMultiple')->willReturn(false);
        $db = new Nsql(db: ':memory:', driver: 'sqlite');
        $this->assertFalse($db->has_pending_cache_invalidation());

        $db->set_query_cache_store($store);
        $db->invalidate_all_cache();

        $this->assertTrue($db->has_pending_cache_invalidation());
    }
}
