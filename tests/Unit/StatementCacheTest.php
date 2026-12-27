<?php

namespace Tests\Unit;

use nsql\database\cache\StatementCache;
use nsql\database\Nsql;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pdo_sqlite')]
class StatementCacheTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
    }

    private function statement(): \PDOStatement
    {
        return $this->pdo->prepare('SELECT 1');
    }

    public function test_lru_evicts_least_recently_used(): void
    {
        $cache = new StatementCache();
        $cache->limit = 2;
        $cache->put('a', $this->statement());
        $cache->put('b', $this->statement());
        $this->assertNotNull($cache->get('a'));
        $cache->put('c', $this->statement());

        $this->assertNull($cache->get('b'));
        $this->assertNotNull($cache->get('a'));
        $this->assertSame(
            ['size' => 2, 'limit' => 2, 'base_limit' => 50, 'hits' => 2, 'misses' => 1, 'hit_rate' => 66.67, 'algorithm' => 'LRU'],
            $cache->stats(false)
        );
    }

    public function test_lfu_evicts_least_frequently_used(): void
    {
        $cache = new StatementCache();
        $cache->limit = 2;
        $cache->lfu = true;
        $cache->put('a', $this->statement());
        $cache->put('b', $this->statement());
        $cache->get('b');
        $cache->get('b');
        $cache->get('a');
        $cache->put('c', $this->statement());

        // Yeni eklenen ve hiç okunmamış 'c' en az kullanılandır
        $this->assertNull($cache->get('c'));
        $this->assertNotNull($cache->get('a'));
    }

    public function test_memory_pressure_shrinks_dynamic_limit(): void
    {
        $cache = new StatementCache();
        $cache->put('a', $this->statement(), memory_warning: 1);

        $this->assertSame(35, $cache->stats(true)['limit']);
    }

    public function test_cloned_instance_keeps_its_own_statement_cache(): void
    {
        $db = new Nsql(db: ':memory:', driver: 'sqlite');
        $db->get_results('SELECT 1 AS a');
        $copy = clone $db;
        $copy->clear_statement_cache();

        $this->assertSame(1, $db->get_statement_cache_stats()['size']);
    }

    public function test_cloned_instance_keeps_its_own_query_cache(): void
    {
        $db = new Nsql(db: ':memory:', driver: 'sqlite');
        $db->query('CREATE TABLE IF NOT EXISTS clone_items (id INTEGER)');
        (fn () => $this->query_cache()->enabled = true)->call($db);
        $db->get_results('SELECT * FROM clone_items');
        $copy = clone $db;
        $copy->invalidate_all_cache();

        $this->assertSame(1, $db->get_cache_stats()['size']);
        $this->assertSame(0, $copy->get_cache_stats()['size']);
    }
}
