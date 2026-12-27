<?php

declare(strict_types=1);

namespace Tests\Unit;

use nsql\database\cache\AdapterSimpleCache;
use nsql\database\cache\RedisAdapter;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeRedis;

final class RedisAdapterTest extends TestCase
{
    public function test_get_multiple_uses_single_round_trip(): void
    {
        $redis = new FakeRedis();
        $cache = new AdapterSimpleCache(new RedisAdapter(client: $redis));
        $cache->set('a', 1);
        $cache->set('b', [2]);

        $values = $cache->getMultiple(['a', 'b', 'c'], 'yok');

        $this->assertSame(['a' => 1, 'b' => [2], 'c' => 'yok'], $values);
        $this->assertSame(0, $redis->get_calls);
        $this->assertSame(1, $redis->mget_calls);
    }

    public function test_get_multiple_with_no_keys_does_not_call_server(): void
    {
        $redis = new FakeRedis();
        $cache = new AdapterSimpleCache(new RedisAdapter(client: $redis));

        $this->assertSame([], $cache->getMultiple([]));
        $this->assertSame(0, $redis->mget_calls);
    }

    public function test_failed_connection_is_not_retried_during_cooldown(): void
    {
        $adapter = $this->unreachable_adapter();

        $adapter->get('a');
        $adapter->set('a', 1);
        $adapter->time += RedisAdapter::RETRY_COOLDOWN_SECONDS - 0.1;
        $this->assertFalse($adapter->has('a'));

        $this->assertSame(1, $adapter->attempts);

        $adapter->time += 0.2;
        $adapter->get('a');

        $this->assertSame(2, $adapter->attempts);
    }

    private function unreachable_adapter(): RedisAdapter
    {
        return new class () extends RedisAdapter {
            public int $attempts = 0;
            public float $time = 1000.0;

            protected function create_client(): ?object
            {
                $this->attempts++;

                return null;
            }

            protected function now(): float
            {
                return $this->time;
            }
        };
    }
}
