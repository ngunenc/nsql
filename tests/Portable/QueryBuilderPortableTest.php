<?php

namespace Tests\Portable;

use nsql\database\Config;
use Tests\Support\PortableTestCase;

class QueryBuilderPortableTest extends PortableTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->create_table('p_products', [
            'sku VARCHAR(20) NOT NULL UNIQUE',
            'name VARCHAR(50) NOT NULL',
            'category VARCHAR(20) NULL',
            'price INT NOT NULL',
        ]);
        $this->create_table('p_orders', ['product_id INT NOT NULL', 'qty INT NOT NULL']);

        $this->db->table('p_products')->insert_many([
            ['sku' => 'A1', 'name' => 'Kalem', 'category' => 'kirtasiye', 'price' => 10],
            ['sku' => 'A2', 'name' => 'Defter', 'category' => 'kirtasiye', 'price' => 25],
            ['sku' => 'B1', 'name' => 'Kupa', 'category' => 'mutfak', 'price' => 40],
            ['sku' => 'C1', 'name' => 'Lamba', 'category' => null, 'price' => 120],
        ]);
        $this->db->table('p_orders')->insert_many([
            ['product_id' => 1, 'qty' => 3],
            ['product_id' => 1, 'qty' => 2],
            ['product_id' => 3, 'qty' => 1],
        ]);
    }

    public function test_named_raw_binding_after_long_literal(): void
    {
        $rows = $this->db->table('p_products')
            ->where_raw("name <> '" . str_repeat('g', 100000) . "' AND price > :min", ['min' => 30])
            ->get();

        $this->assertCount(2, $rows);
    }

    public function test_statement_is_reusable_after_a_failed_execution(): void
    {
        $insert = fn (string $sku) => $this->db->table('p_products')->insert_many([
            ['sku' => $sku, 'name' => 'x', 'category' => null, 'price' => 1],
        ]);
        try {
            $insert('A1');
            $this->fail('Yinelenen sku kabul edildi');
        } catch (\nsql\database\exceptions\QueryException) {
        }

        $this->assertSame(1, $insert('Z9'));
    }

    public function test_insert_get_id_returns_id_and_throws_even_when_errors_return_false(): void
    {
        $sql = 'INSERT INTO p_orders (product_id, qty) VALUES (?, ?)';
        $this->db->set_throw_on_error(false);

        $this->assertSame(4, $this->db->insert_get_id($sql, [2, 7]));
        $this->assertFalse($this->db->insert($sql, [null, 1]));
        $this->expectException(\nsql\database\exceptions\QueryException::class);
        $this->db->insert_get_id($sql, [null, 1]);
    }

    public function test_aggregates(): void
    {
        $products = fn () => $this->db->table('p_products');

        $this->assertSame(195, $products()->sum('price'));
        $this->assertSame(48.75, $products()->avg('price'));
        $this->assertSame(10, (int) $products()->min('price'));
        $this->assertSame(120, (int) $products()->max('p_products.price'));
        $this->assertSame('Defter', $products()->min('name'));

        $none = fn () => $this->db->table('p_products')->where('price', '>', 10_000);
        $this->assertSame(0, $none()->sum('price'));
        $this->assertNull($none()->avg('price'));
        $this->assertNull($none()->max('price'));
    }

    public function test_aggregates_respect_limit_and_keep_builder_unchanged(): void
    {
        $query = $this->db->table('p_products')->order_by('price', 'DESC')->limit(2);

        $this->assertSame(160, $query->sum('p_products.price'));
        $this->assertCount(2, $query->get());
    }

    public function test_aggregates_reject_invalid_column(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->db->table('p_products')->sum('price) FROM p_orders --');
    }

    public function test_where_variants(): void
    {
        $names = fn ($builder) => $builder->order_by('id')->pluck('name');

        $this->assertSame(['Defter', 'Kupa'], $names($this->db->table('p_products')->where_between('price', 20, 50)));
        $this->assertSame(['Kalem', 'Kupa'], $names($this->db->table('p_products')->where_in('sku', ['A1', 'B1'])));
        $this->assertSame(['Lamba'], $names($this->db->table('p_products')->where_null('category')));
        $this->assertSame(
            ['Kalem', 'Lamba'],
            $names($this->db->table('p_products')->where('price', '<', 15)->or_where('price', '>', 100))
        );
        $this->assertSame(
            ['Defter'],
            $names($this->db->table('p_products')->where('category', '=', 'kirtasiye')->where(fn ($q) => $q->where('price', '>', 20)))
        );
    }

    public function test_aggregates_and_helpers(): void
    {
        $products = fn () => $this->db->table('p_products');

        $this->assertSame(4, $products()->count());
        $this->assertSame(2, $products()->where('category', '=', 'kirtasiye')->count());
        $this->assertTrue($products()->where('sku', '=', 'B1')->exists());
        $this->assertFalse($products()->where('sku', '=', 'ZZ')->exists());
        $this->assertSame('Kupa', $products()->where('sku', '=', 'B1')->value('name'));
        $this->assertSame(['A1' => 'Kalem', 'A2' => 'Defter'], $products()->where('category', '=', 'kirtasiye')->order_by('id')->pluck('name', 'sku'));
        $this->assertSame('Lamba', $products()->order_by('price', 'DESC')->first()->name);
    }

    /**
     * Sayfa numarası kullanıcı girdisiyse (`(int) $_GET['page']`) taşan değer TypeError veriyordu;
     * per_page sınırsızdı (tüm tabloyu belleğe çekme).
     */
    public function test_paginate_tolerates_hostile_page_and_per_page(): void
    {
        foreach ([PHP_INT_MAX, intdiv(PHP_INT_MAX, 3) + 2, 3] as $page) {
            $result = $this->db->table('p_products')->order_by('id')->paginate(3, $page);
            $this->assertSame([], $result['data']);
            $this->assertSame(4, $result['total']);
            $this->assertSame(2, $result['last_page']);
        }

        Config::set('paginate_max_per_page', 2);
        try {
            $capped = $this->db->table('p_products')->order_by('id')->paginate(1000000);
        } finally {
            Config::set('paginate_max_per_page', null);
        }
        $this->assertSame(2, $capped['per_page']);
        $this->assertCount(2, $capped['data']);
        $this->assertSame(2, $capped['last_page']);
    }

    public function test_limit_offset_and_paginate(): void
    {
        $page = $this->db->table('p_products')->order_by('id')->paginate(3, 2);

        $this->assertSame(4, $page['total']);
        $this->assertCount(1, $page['data']);
        $this->assertSame('Lamba', $page['data'][0]->name);

        $rows = $this->db->table('p_products')->order_by('id')->limit(2)->offset(1)->get();
        $this->assertSame(['Defter', 'Kupa'], array_map(fn ($r) => $r->name, $rows));
    }

    public function test_join_group_by_having(): void
    {
        $rows = $this->db->table('p_products')
            ->select('p_products.name')
            ->select_raw('SUM(p_orders.qty) AS total_qty')
            ->join('p_orders', 'p_orders.product_id', '=', 'p_products.id')
            ->group_by('p_products.id', 'p_products.name')
            ->having_raw('SUM(p_orders.qty) > :min_qty', ['min_qty' => 1])
            ->order_by('p_products.id')
            ->get();

        $this->assertCount(1, $rows);
        $this->assertSame('Kalem', $rows[0]->name);
        $this->assertSame(5, (int) $rows[0]->total_qty);

        $left = $this->db->table('p_products')
            ->select('p_products.sku')
            ->left_join('p_orders', 'p_orders.product_id', '=', 'p_products.id')
            ->where_null('p_orders.id')
            ->order_by('p_products.id')
            ->pluck('sku');
        $this->assertSame(['A2', 'C1'], $left);
    }

    public function test_subqueries(): void
    {
        $ordered = $this->db->table('p_orders')->select('product_id');

        $this->assertSame(
            ['A1', 'B1'],
            $this->db->table('p_products')->where_in_subquery('id', $ordered)->order_by('id')->pluck('sku')
        );
    }

    public function test_union(): void
    {
        $category = fn (string $c) => $this->db->table('p_products')->select('name')->where('category', '=', $c);

        $union = $category('kirtasiye')->union($category('mutfak'))->order_by('name');
        $this->assertSame(['Defter', 'Kalem', 'Kupa'], array_column($union->get(), 'name'));
        $this->assertSame(3, $category('kirtasiye')->union($category('mutfak'))->count());

        $sku = fn (string $s) => $this->db->table('p_products')->select('name')->where('sku', '=', $s);
        $this->assertCount(1, $sku('A1')->union($sku('A1'))->get());
        $this->assertCount(2, $sku('A1')->union($sku('A1'), true)->get());

        // Alt sorgunun kendi ORDER BY / LIMIT'i korunur
        $most_expensive = $this->db->table('p_products')->select('name')->order_by('price', 'DESC')->limit(1);
        $names = array_column($sku('A1')->union($most_expensive)->get(), 'name');
        sort($names);
        $this->assertSame(['Kalem', 'Lamba'], $names);
    }

    public function test_exists_respects_having_on_select_alias(): void
    {
        if (self::driver() === 'pgsql') {
            $this->markTestSkipped('PostgreSQL HAVING içinde select takma adını desteklemez');
        }

        $grouped = fn (int $min) => $this->db->table('p_orders')
            ->select('product_id', 'SUM(qty) AS total')
            ->group_by('product_id')
            ->having('total', '>', $min);

        $this->assertTrue($grouped(4)->exists());
        $this->assertFalse($grouped(100)->exists());
        $this->assertSame([1], array_map('intval', $grouped(4)->pluck('product_id')));
        $this->assertSame(5, (int) $grouped(4)->value('total'));
    }

    public function test_exists_pluck_and_value_work_with_multi_column_union(): void
    {
        $category = fn (string $c) => $this->db->table('p_products')->select('sku', 'name')->where('category', '=', $c);
        $union = fn () => $category('kirtasiye')->union($category('mutfak'))->order_by('name');

        $this->assertTrue($union()->exists());
        $this->assertFalse($category('yok')->union($category('yok'))->exists());
        $this->assertSame(['Defter', 'Kalem', 'Kupa'], $union()->pluck('name'));
        $this->assertSame(['A2' => 'Defter', 'A1' => 'Kalem', 'B1' => 'Kupa'], $union()->pluck('name', 'sku'));
        $this->assertSame('A2', $union()->value('sku'));
        $this->assertNull($category('yok')->union($category('yok'))->value('sku'));
    }

    public function test_pluck_rejects_a_column_the_union_does_not_select(): void
    {
        $names = fn () => $this->db->table('p_products')->select('name');

        $this->expectException(\InvalidArgumentException::class);

        $names()->union($names())->pluck('price');
    }

    public function test_full_join_support_matches_driver(): void
    {
        $build = fn () => $this->db->table('p_products')->full_join('p_orders', 'p_products.id', '=', 'p_orders.product_id');
        $sqlite_version = (string) $this->db->get_pdo()?->getAttribute(\PDO::ATTR_SERVER_VERSION);
        $supported = match (self::driver()) {
            'mysql' => false,
            'sqlite' => version_compare($sqlite_version, '3.39.0', '>='),
            default => true,
        };

        if (! $supported) {
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('FULL JOIN');
            $build();

            return;
        }

        // A1 iki sipariş, B1 bir sipariş, A2 ve C1 siparişsiz → 5 satır
        $this->assertCount(5, $build()->select('p_products.sku', 'p_orders.qty')->get());
    }

    public function test_nested_subqueries_raw_bindings_and_groups(): void
    {
        // Alt sorgu, raw ve dış sorgu aynı isimli binding kullanır; compile() hepsini SQL sırasıyla `?` yapar
        $ordered = $this->db->table('p_orders')->select('product_id')->where_raw('qty >= :min', ['min' => 2]);
        $query = $this->db->table('p_products')
            ->where_in_subquery('id', $ordered)
            ->where(fn ($q) => $q->where('price', '>', 5)->or_where(fn ($q2) => $q2->where_null('category')->where_raw('price > :min', ['min' => 100])))
            ->when(true, fn ($q) => $q->where_raw('price < :min', ['min' => 1000]))
            ->when(false, fn ($q) => $q->where('id', '=', -1), fn ($q) => $q->where('id', '>', 0));

        [$sql, $params] = $query->compile();
        $this->assertCount(5, $params);
        $this->assertSame(count($params), substr_count($sql, '?'));
        $this->assertTrue(array_is_list($params));
        $this->assertStringNotContainsString(':min', $sql);
        $this->assertSame(['Kalem'], $query->pluck('name'));

        // compile() yan etkisiz: tekrar çağrı aynı sonucu verir
        $this->assertSame([$sql, $params], $query->compile());
    }

    /**
     * Konumsal placeholder sırası SQL metnindeki sırayla aynı olmalı: SELECT alt sorgusu, JOIN alt sorgusu,
     * WHERE, HAVING, UNION ve LIMIT/OFFSET bir arada.
     */
    public function test_positional_parameters_follow_sql_order(): void
    {
        $priced = $this->db->table('p_products')->select('id')->where('price', '>', 1);
        $query = $this->db->table('p_products')
            ->select('category', 'COUNT(*) AS n')
            ->where_in_subquery('id', $priced)
            ->where('name', '<>', 'yok')
            ->group_by('category')
            ->having('COUNT(*)', '>=', 1)
            ->order_by('category')
            ->limit(10)
            ->offset(0);
        [$sql, $params] = $query->compile();

        $this->assertSame([1, 'yok', 1, 10], array_column($params, 'value'), $sql);
        $this->assertNotEmpty($query->get());

        $union = $this->db->table('p_products')->select('name')->where('price', '<', 15)
            ->union($this->db->table('p_products')->select('name')->where('price', '>', 900));
        [, $union_params] = $union->compile();
        $this->assertSame([15, 900], array_column($union_params, 'value'));
        $this->assertSame(['Kalem'], array_map(static fn ($r) => $r->name, $union->get()));
    }

    public function test_bare_question_mark_in_raw_sql_is_rejected(): void
    {
        // Literal içindeki `?` placeholder değildir
        $rows = $this->db->table('p_products')->select_raw("'?' AS q")->where('id', '=', 1)->get();
        $this->assertSame('?', $rows[0]->q);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('isimli binding');
        $this->db->table('p_products')->where_raw('price > ?')->where('id', '=', 1)->compile();
    }

    /**
     * IN listesinde isimli placeholder karesel maliyetliydi (SQLite'ta 8.000 değer ~0,4 sn, 40.000 değer ~10 sn).
     */
    public function test_large_in_list_uses_positional_placeholders(): void
    {
        $ids = range(1, 30000);
        $started = hrtime(true);
        $this->assertSame(4, $this->db->table('p_products')->where_in('id', $ids)->count());
        $elapsed_ms = (hrtime(true) - $started) / 1e6;

        [$sql] = $this->db->table('p_products')->where_in('id', [1, 2])->compile();
        $this->assertStringContainsString('IN (?, ?)', $sql);
        if (function_exists('xdebug_info') && xdebug_info('mode') !== []) {
            return; // Xdebug süreyi katlar; sınır yalnızca onsuz anlamlı
        }
        $this->assertLessThan(2000, $elapsed_ms, 'Geniş sınır: yalnızca karesel davranışı yakalar');
    }

    public function test_paginate_edges(): void
    {
        $page = $this->db->table('p_products')->order_by('id')->paginate(3, 2);
        $this->assertSame(['total' => 4, 'per_page' => 3, 'current_page' => 2, 'last_page' => 2], array_diff_key($page, ['data' => 1]));
        $this->assertSame(['Lamba'], array_column($page['data'], 'name'));

        $empty = $this->db->table('p_products')->where('price', '>', 10_000)->paginate(10);
        $this->assertSame([], $empty['data']);
        $this->assertSame(1, $empty['last_page']);

        $this->expectException(\InvalidArgumentException::class);
        $this->db->table('p_products')->paginate(0);
    }

    public function test_table_alias_and_self_join(): void
    {
        $this->assertSame(
            ['Kalem'],
            $this->db->table('p_products AS p')->where('p.sku', '=', 'A1')->pluck('p.name')
        );

        // Self-join: aynı kategorideki daha pahalı ürünler
        $pairs = $this->db->table('p_products a')
            ->join('p_products b', 'a.category', '=', 'b.category')
            ->where_column('a.price', '<', 'b.price')
            ->select('a.name AS cheaper', 'b.name AS pricier')
            ->get();
        $this->assertSame([['Kalem', 'Defter']], array_map(fn ($r) => [$r->cheaper, $r->pricier], $pairs));

        $this->expectException(\LogicException::class);
        $this->db->table('p_products AS p')->where('p.id', '=', 1)->update(['price' => 1]);
    }

    public function test_distinct_and_count(): void
    {
        $categories = $this->db->table('p_products')->distinct()->select('category')->where_not_null('category')->order_by('category');

        $this->assertSame(['kirtasiye', 'mutfak'], $categories->pluck('category'));
        $this->assertSame(2, $categories->count());
        $this->assertSame(3, $this->db->table('p_orders')->count());
        $this->assertSame(2, $this->db->table('p_orders')->distinct()->select('product_id')->count());
    }

    public function test_where_column_and_or_variants(): void
    {
        $names = fn ($builder) => $builder->order_by('id')->pluck('name');

        $this->assertSame(
            ['Kalem', 'Lamba'],
            $names($this->db->table('p_products')->where('price', '<', 20)->or_where_not_in('sku', ['A1', 'A2', 'B1']))
        );
        $this->assertSame(
            ['Kalem', 'Defter', 'Kupa'],
            $names($this->db->table('p_products')->where('price', '<', 0)->or_where_not_null('category'))
        );
        $this->assertSame(
            ['Kalem', 'Defter', 'Kupa', 'Lamba'],
            $names($this->db->table('p_products')->where_column('id', '<=', 'price'))
        );
        $this->assertSame([], $names($this->db->table('p_products')->where_column('id', 'price')));

        $this->expectException(\InvalidArgumentException::class);
        $this->db->table('p_products')->where_column('id', 'IN', 'price');
    }

    public function test_increment_and_decrement(): void
    {
        $products = fn () => $this->db->table('p_products')->where('sku', '=', 'A1');

        $this->assertSame(1, $products()->increment('price'));
        $this->assertSame(1, $products()->increment('price', 5, ['name' => 'Kalem+']));
        $this->assertSame(16, (int) $products()->value('price'));
        $this->assertSame('Kalem+', $products()->value('name'));

        $this->assertSame(1, $products()->decrement('price', 6));
        $this->assertSame(10, (int) $products()->value('price'));

        $this->expectException(\LogicException::class);
        $this->db->table('p_products')->increment('price');
    }

    public function test_locks_compile_per_driver_and_run_in_transaction(): void
    {
        $sql = $this->db->table('p_products')->where('id', '=', 1)->lock_for_update()->get_query();
        $shared = $this->db->table('p_products')->where('id', '=', 1)->shared_lock()->get_query();

        match (self::driver()) {
            'sqlite' => [$this->assertStringNotContainsString('FOR UPDATE', $sql), $this->assertStringNotContainsString('SHARE', $shared)],
            'mysql' => [$this->assertStringEndsWith('FOR UPDATE', $sql), $this->assertStringEndsWith('LOCK IN SHARE MODE', $shared)],
            default => [$this->assertStringEndsWith('FOR UPDATE', $sql), $this->assertStringEndsWith('FOR SHARE', $shared)],
        };

        $name = $this->db->transaction(
            fn () => $this->db->table('p_products')->where('id', '=', 1)->lock_for_update()->value('name')
        );
        $this->assertSame('Kalem', $name);
    }

    public function test_chunk_walks_all_rows_by_key(): void
    {
        $seen = [];
        $pages = [];
        $done = $this->db->table('p_products')->select('id', 'name')->chunk(3, function (array $rows, int $page) use (&$seen, &$pages) {
            $pages[] = $page;
            foreach ($rows as $row) {
                $seen[] = $row->name;
            }
        });

        $this->assertTrue($done);
        $this->assertSame([1, 2], $pages);
        $this->assertSame(['Kalem', 'Defter', 'Kupa', 'Lamba'], $seen);

        $stopped = $this->db->table('p_products')->where('price', '>', 0)->chunk(1, fn () => false);
        $this->assertFalse($stopped);
    }

    /**
     * Anahtar NULL ise imleç ilerlemez: aynı parça sonsuza dek dönüyordu.
     */
    public function test_chunk_rejects_null_key_instead_of_looping(): void
    {
        $this->create_table('p_null_keys', ['sort_key INT NULL']);
        $this->db->batch_insert('p_null_keys', array_fill(0, 4, ['sort_key' => null]));

        $pages = 0;

        try {
            $this->db->table('p_null_keys')->chunk(2, function () use (&$pages) {
                // Hata durumunda aynı sayfa sonsuza dek dönerdi
                return ++$pages < 6;
            }, 'sort_key');
            $this->fail('InvalidArgumentException bekleniyordu');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('NULL', $e->getMessage());
        }

        $this->assertLessThanOrEqual(1, $pages);
    }

    public function test_chunk_allows_null_key_on_last_partial_page(): void
    {
        $this->create_table('p_null_keys', ['sort_key INT NULL']);
        $this->db->batch_insert('p_null_keys', array_fill(0, 2, ['sort_key' => null]));

        $rows = 0;
        $done = $this->db->table('p_null_keys')->chunk(5, function (array $page) use (&$rows) {
            $rows += count($page);
        }, 'sort_key');

        $this->assertTrue($done);
        $this->assertSame(2, $rows);
    }

    public function test_chunk_cursor_is_not_bypassed_by_or_where(): void
    {
        $seen = [];
        $pages = 0;
        $this->db->table('p_products')
            ->where('category', '=', 'kirtasiye')
            ->or_where('category', '=', 'mutfak')
            ->chunk(1, function (array $rows) use (&$seen, &$pages) {
                foreach ($rows as $row) {
                    $seen[] = $row->name;
                }

                // Hata durumunda imleç OR'un bir koluna bağlanıp aynı satırları sonsuza dek döndürürdü
                return ++$pages < 10;
            });

        $this->assertSame(['Kalem', 'Defter', 'Kupa'], $seen);
    }

    public function test_constraint_is_and_ed_with_or_conditions(): void
    {
        // Kısıt olmadan `price < 100 AND category = 'kirtasiye' OR category IS NULL` Lamba'yı (120) da getirirdi
        $builder = $this->db->table('p_products')
            ->constrain(fn ($q) => $q->where('price', '<', 100))
            ->where('category', '=', 'kirtasiye')
            ->or_where_null('category');

        $this->assertSame(['Kalem', 'Defter'], (clone $builder)->order_by('id')->pluck('name'));
        $this->assertSame(2, $builder->count());
        $this->assertTrue($builder->exists());
    }

    public function test_where_like_escapes_wildcards(): void
    {
        $this->db->table('p_products')->insert_many([
            ['sku' => 'L1', 'name' => '100% pamuk', 'category' => 'tekstil', 'price' => 50],
            ['sku' => 'L2', 'name' => '100 pamuk', 'category' => 'tekstil', 'price' => 60],
            ['sku' => 'L3', 'name' => 'a_b!c', 'category' => 'tekstil', 'price' => 70],
            ['sku' => 'L4', 'name' => 'axb', 'category' => 'tekstil', 'price' => 80],
        ]);
        $names = fn ($builder) => $builder->order_by('id')->pluck('name');

        // Kullanıcının `%` / `_` / `!` girdisi joker değil, düz karakter
        $this->assertSame(['100% pamuk'], $names($this->db->table('p_products')->where_like('name', '0% p')));
        $this->assertSame(['a_b!c'], $names($this->db->table('p_products')->where_like('name', '_b!', 'contains')));
        $this->assertSame([], $names($this->db->table('p_products')->where_like('name', '%')->where('category', '=', 'mutfak')));
        $this->assertSame(['a_b!c'], $names($this->db->table('p_products')->where_like('name', 'a_', 'starts')));
        $this->assertSame(['100% pamuk', '100 pamuk'], $names($this->db->table('p_products')->where_like('name', 'pamuk', 'ends')));
        $this->assertSame(['axb'], $names($this->db->table('p_products')->where_like('name', 'axb', 'exact')));
        $this->assertSame(
            ['Kupa', 'axb'],
            $names($this->db->table('p_products')->where_like('name', 'Kup', 'starts')->or_where_like('name', 'xb', 'ends'))
        );
        $this->assertSame(4, $this->db->table('p_products')->where('category', '=', 'tekstil')->where_not_like('name', '%', 'exact')->count());

        $this->expectException(\InvalidArgumentException::class);
        $this->db->table('p_products')->where_like('name', 'x', 'regex');
    }

    /**
     * String literal içindeki `:ad` bir binding değildir: `?`'e çevrilmemeli, parametre sayısını kaydırmamalı.
     */
    public function test_raw_binding_name_inside_string_literal_is_not_bound(): void
    {
        $builder = $this->db->table('p_products')->where_raw("name <> ':min' AND price > :min", ['min' => 100]);
        [$sql, $params] = $builder->compile();

        $this->assertStringContainsString("':min'", $sql);
        $this->assertCount(1, $params, $sql);
        $this->assertSame(['Lamba'], $builder->order_by('id')->pluck('name'));

        // Yalnızca literal içinde geçen ad "kullanılmış" sayılmaz
        $this->expectException(\InvalidArgumentException::class);
        $this->db->table('p_products')->where_raw("name <> ':min'", ['min' => 1])->compile();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function non_comparison_operators(): array
    {
        return ['IN' => ['IN'], 'not in' => ['not in'], 'IS' => ['IS'], 'IS NOT' => ['IS NOT'], 'LIKE' => ['LIKE'], 'NOT LIKE' => ['NOT LIKE']];
    }

    /**
     * join() iki kolonu karşılaştırır: where_column() ile aynı operatör kümesi geçerlidir.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('non_comparison_operators')]
    public function test_join_rejects_non_comparison_operators(string $operator): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('join()');
        $this->db->table('p_products')->join('p_orders', 'p_orders.product_id', $operator, 'p_products.id');
    }

    public function test_join_still_accepts_comparison_operators(): void
    {
        foreach (['=', '<>', '!=', '<', '>', '<=', '>='] as $operator) {
            [$sql] = $this->db->table('p_products')->join('p_orders', 'p_orders.product_id', $operator, 'p_products.id')->compile();
            $this->assertStringContainsString(" {$operator} ", $sql);
        }
    }

    public function test_raw_binding_repeated_and_prefixed_names(): void
    {
        $builder = $this->db->table('p_products')->where_raw('price = :p OR price = :p * 4', ['p' => 10]);
        [$sql, $params] = $builder->compile();
        $this->assertCount(2, $params, $sql);
        $this->assertSame(['Kalem', 'Kupa'], $builder->order_by('id')->pluck('name'));

        // `__p0` gibi eski üretilen adlara benzeyen kullanıcı binding'i de sorunsuz
        $names = $this->db->table('p_products')
            ->where_raw('price > :min AND price < :__p0', ['min' => 10, '__p0' => 50])
            ->order_by('id')
            ->pluck('name');
        $this->assertSame(['Defter', 'Kupa'], $names);

        $this->expectException(\InvalidArgumentException::class);
        $this->db->table('p_products')->where_raw('price > 0', ['unused' => 1])->compile();
    }

    public function test_write_operations(): void
    {
        $id = $this->db->table('p_products')->insert(['sku' => 'D1', 'name' => 'Masa', 'category' => 'mobilya', 'price' => 900]);
        $this->assertSame(5, (int) $id);

        $this->assertSame(2, $this->db->table('p_products')->where('category', '=', 'kirtasiye')->update(['price' => 30]));
        $this->assertSame(1, $this->db->table('p_products')->where('sku', '=', 'D1')->delete());
        $this->assertSame(
            [30, 30],
            array_map('intval', $this->db->table('p_products')->where('category', '=', 'kirtasiye')->pluck('price'))
        );
    }

    public function test_upsert_inserts_and_updates(): void
    {
        $this->db->table('p_products')->upsert(
            [
                ['sku' => 'A1', 'name' => 'Kalem v2', 'category' => 'kirtasiye', 'price' => 12],
                ['sku' => 'E1', 'name' => 'Silgi', 'category' => 'kirtasiye', 'price' => 5],
            ],
            ['name', 'price'],
            ['sku']
        );

        $this->assertSame(5, $this->db->table('p_products')->count());
        $this->assertSame('Kalem v2', $this->db->table('p_products')->where('sku', '=', 'A1')->value('name'));
        $this->assertSame(5, (int) $this->db->table('p_products')->where('sku', '=', 'E1')->value('price'));
    }

    /** @return list<string> Tüm sayfalar imleçle yürünür */
    private function walk_cursor(callable $query, int $per_page, string ...$args): array
    {
        $names = [];
        $cursor = null;
        for ($i = 0; $i < 10; $i++) {
            $page = $query()->cursor_paginate($per_page, $cursor, ...$args);
            array_push($names, ...array_map(fn (object $row) => $row->name, $page['data']));
            $this->assertSame($page['has_more'], $page['next_cursor'] !== null);
            if (! $page['has_more']) {
                return $names;
            }
            $cursor = $page['next_cursor'];
        }
        $this->fail('İmleç ilerlemiyor');
    }

    public function test_cursor_paginate_walks_forward_in_both_directions(): void
    {
        $query = fn () => $this->db->table('p_products');

        $first = $query()->cursor_paginate(3);
        $this->assertSame(3, $first['per_page']);
        $this->assertCount(3, $first['data']);
        $this->assertTrue($first['has_more']);
        $this->assertSame(['Kalem', 'Defter', 'Kupa', 'Lamba'], $this->walk_cursor($query, 3));
        $this->assertSame(['Lamba', 'Kupa', 'Defter', 'Kalem'], $this->walk_cursor($query, 1, 'id', 'DESC'));
        $this->assertFalse($query()->cursor_paginate(4)['has_more']);
    }

    public function test_cursor_paginate_walks_back_with_prev_cursor(): void
    {
        $this->db->table('p_products')->where('sku', '=', 'B1')->update(['price' => 25]);
        $names = static fn (array $page) => array_map(static fn (object $row) => $row->name, $page['data']);

        foreach ([['id', 'ASC', null], ['price', 'ASC', 'id'], ['price', 'DESC', 'id']] as $args) {
            $query = fn (?string $cursor) => $this->db->table('p_products')->cursor_paginate(1, $cursor, ...$args);

            $page = $query(null);
            $this->assertNull($page['prev_cursor']);
            $forward = [$names($page)];
            while ($page['next_cursor'] !== null) {
                $page = $query($page['next_cursor']);
                $forward[] = $names($page);
            }

            $backward = [$names($page)];
            while ($page['prev_cursor'] !== null) {
                $page = $query($page['prev_cursor']);
                $this->assertTrue($page['has_more']);
                $this->assertNotNull($page['next_cursor']);
                $backward[] = $names($page);
            }
            $this->assertSame($forward, array_reverse($backward), $args[0] . ' ' . $args[1]);
        }
    }

    public function test_cursor_paginate_prev_page_keeps_order_and_conditions(): void
    {
        $query = fn (?string $cursor) => $this->db->table('p_products')
            ->where('price', '<', 20)->or_where('price', '>', 30)
            ->cursor_paginate(2, $cursor);
        $first = $query(null);
        $second = $query($first['next_cursor']);
        $back = $query($second['prev_cursor']);

        $this->assertEquals($first['data'], $back['data']);
        $this->assertNull($back['prev_cursor']);
        $this->assertSame($first['next_cursor'], $back['next_cursor']);
    }

    public function test_cursor_paginate_rejects_tampered_prev_cursor(): void
    {
        $encode = fn (string $json) => rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        foreach (['{"b":1}', '{"b":[]}', '{"b":[1,2]}', '{"b":[[1]]}', '{"b":[null]}', '{"x":[1]}', '{"b":[1],"x":1}'] as $json) {
            try {
                $this->db->table('p_products')->cursor_paginate(2, $encode($json));
                $this->fail('Geçersiz imleç kabul edildi: ' . $json);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('imleç', $e->getMessage());
            }
        }
    }

    public function test_cursor_paginate_uses_tiebreaker_for_duplicate_values(): void
    {
        $this->db->table('p_products')->where('sku', '=', 'B1')->update(['price' => 25]);
        $query = fn () => $this->db->table('p_products');

        $this->assertSame(['Kalem', 'Defter', 'Kupa', 'Lamba'], $this->walk_cursor($query, 1, 'price', 'ASC', 'id'));
        $this->assertSame(['Lamba', 'Kupa', 'Defter', 'Kalem'], $this->walk_cursor($query, 1, 'price', 'DESC', 'id'));
    }

    public function test_cursor_paginate_keeps_user_conditions(): void
    {
        $query = fn () => $this->db->table('p_products')->where('price', '<', 20)->or_where('price', '>', 30);

        $this->assertSame(['Kalem', 'Kupa', 'Lamba'], $this->walk_cursor($query, 1));
    }

    public function test_cursor_paginate_caps_per_page(): void
    {
        Config::set('paginate_max_per_page', 2);

        $page = $this->db->table('p_products')->cursor_paginate(100);
        $this->assertSame(2, $page['per_page']);
        $this->assertCount(2, $page['data']);
    }

    public function test_cursor_paginate_rejects_tampered_cursor(): void
    {
        $encode = fn (string $json) => rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        $bad = ['%%%', $encode('not json'), $encode('"1"'), $encode('[]'), $encode('[1,2]'), $encode('[[1]]'),
            $encode('[null]'), $encode('[true]'), $encode('{"id":1}'), str_repeat('A', 5000), ''];

        foreach ($bad as $cursor) {
            try {
                $this->db->table('p_products')->cursor_paginate(2, $cursor);
                $this->fail('Geçersiz imleç kabul edildi: ' . substr($cursor, 0, 30));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('imleç', $e->getMessage());
            }
        }
    }

    public function test_cursor_paginate_rejects_conflicting_clauses_and_bad_arguments(): void
    {
        $table = fn () => $this->db->table('p_products');
        $calls = [
            [\LogicException::class, fn () => $table()->order_by('id')->cursor_paginate()],
            [\LogicException::class, fn () => $table()->limit(1)->cursor_paginate()],
            [\LogicException::class, fn () => $table()->offset(1)->cursor_paginate()],
            [\LogicException::class, fn () => $table()->union($table())->cursor_paginate()],
            [\InvalidArgumentException::class, fn () => $table()->cursor_paginate(0)],
            [\InvalidArgumentException::class, fn () => $table()->cursor_paginate(2, null, 'id', 'SIDEWAYS')],
            [\InvalidArgumentException::class, fn () => $table()->select('name')->cursor_paginate(2)],
        ];

        foreach ($calls as $i => [$exception, $call]) {
            try {
                $call();
                $this->fail("Çağrı {$i} hata vermedi");
            } catch (\LogicException | \InvalidArgumentException $e) {
                $this->assertInstanceOf($exception, $e, "Çağrı {$i}: " . $e->getMessage());
            }
        }
    }

    public function test_cursor_paginate_rejects_null_sort_value(): void
    {
        // Lamba'nın category değeri NULL; ilk sorgu dört satırı da okur
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('NULL');
        $this->db->table('p_products')->cursor_paginate(3, null, 'category', 'ASC', 'id');
    }

    public function test_cursor_paginate_gives_index_range_bound_with_tiebreaker(): void
    {
        $sql = [];
        $this->db->on_query(function ($event) use (&$sql): void {
            $sql[] = $event->sql;
        });
        foreach (['ASC' => '>=', 'DESC' => '<='] as $direction => $bound) {
            $first = $this->db->table('p_products')->cursor_paginate(1, null, 'price', $direction, 'id');
            $this->db->table('p_products')->cursor_paginate(1, $first['next_cursor'], 'price', $direction, 'id');
            // En dıştaki koşul OR olursa indeks aralığı kullanılamaz, derin sayfalar tarama yapar
            $this->assertMatchesRegularExpression('/price\W*\s' . $bound . '\s/', (string) end($sql));
        }
    }

    public function test_cursor_paginate_never_returns_a_cursor_it_would_reject(): void
    {
        $long = str_repeat('ş', 40);
        $this->db->table('p_products')->where('sku', '=', 'A1')->update(['name' => $long]);
        $first = $this->db->table('p_products')->cursor_paginate(3, null, 'name', 'ASC', 'id');
        $this->assertNotNull($first['next_cursor']);
        $this->assertCount(1, $this->db->table('p_products')->cursor_paginate(3, $first['next_cursor'], 'name', 'ASC', 'id')['data']);

        $this->create_table('p_long_keys', ['code TEXT NOT NULL']);
        $this->db->table('p_long_keys')->insert_many([['code' => str_repeat('a', 4000)], ['code' => str_repeat('b', 4000)]]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('uzun');
        $this->db->table('p_long_keys')->cursor_paginate(1, null, 'code');
    }
}
