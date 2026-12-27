<?php

namespace Tests\Unit;

use nsql\database\cache\AdapterSimpleCache;
use nsql\database\cache\InMemoryAdapter;
use nsql\database\Config;
use nsql\database\Nsql;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Nsql'in bileşenleri (cache vb.) örneğe geri referans tutmamalı: unset() sonrası nesne hemen serbest kalır.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class NsqlLifetimeTest extends TestCase
{
    private mixed $previous_cache;

    protected function setUp(): void
    {
        Config::set_environment('testing');
        $this->previous_cache = Config::get('query_cache_enabled');
        Config::set('query_cache_enabled', true);
    }

    protected function tearDown(): void
    {
        Config::set('query_cache_enabled', $this->previous_cache);
    }

    public function test_instance_is_released_after_queries_cache_and_transaction(): void
    {
        gc_disable();
        try {
            $db = new Nsql(db: ':memory:', driver: 'sqlite');
            $db->query('CREATE TABLE IF NOT EXISTS life_items (id INTEGER PRIMARY KEY, ad TEXT)');
            $db->get_results('SELECT * FROM life_items');
            $db->get_results('SELECT * FROM life_items');
            $db->set_query_cache_store(new AdapterSimpleCache(new InMemoryAdapter()));
            $db->get_results('SELECT ad FROM life_items');
            $db->begin();
            $db->insert('INSERT INTO life_items (ad) VALUES (:ad)', ['ad' => 'a']);
            $db->commit();

            $reference = \WeakReference::create($db);
            unset($db);

            $this->assertNull($reference->get(), 'Nsql örneğine döngüsel referans kaldı');
        } finally {
            gc_enable();
        }
    }
}
