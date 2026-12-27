<?php

namespace Tests\Portable;

use nsql\database\BaseMigration;
use nsql\database\exceptions\QueryException;
use nsql\database\schema\Schema;
use nsql\database\schema\SchemaBuilder;
use nsql\database\schema\SchemaInspector;
use nsql\database\schema\SchemaValidator;
use nsql\database\schema\TableBlueprint;
use nsql\database\schema\TableDefinition;
use Tests\Support\PortableTestCase;

/**
 * 4.6: şema oluşturucu. Ana ölçüt: oluşturulan/değiştirilen tabloda SchemaValidator fark bulmaz.
 */
class SchemaBuilderPortableTest extends PortableTestCase
{
    private SchemaBuilder $schema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = new SchemaBuilder($this->db);
        foreach (['b_children', 'b_items', 'b_renamed', 'b_parents', 'b_a_table_with_a_really_long_name_for_index'] as $table) {
            $this->schema->drop_if_exists($table);
        }
    }

    private function assert_matches(string $table, callable $expected): void
    {
        $schema = new Schema();
        $schema->table($table, $expected);
        $report = (new SchemaValidator($this->db, true))->validate($schema);

        $this->assertSame([], array_map(fn ($d) => print_r($d, true), $report->differences()));
    }

    private function columns(string $table): ?array
    {
        $columns = (new SchemaInspector($this->db))->columns($table);

        return $columns === null ? null : array_keys($columns);
    }

    public function test_create_matches_validator_for_every_type_and_default(): void
    {
        $this->schema->create('b_items', function (TableBlueprint $t): void {
            $t->id();
            $t->integer('score')->default(-5);
            $t->string('email', 120);
            $t->string('nickname')->nullable();
            $t->string('status', 20)->default("it's a test");
            $t->string('path', 20)->default('a\\b');
            $t->text('bio')->nullable();
            $t->boolean('active')->default(true);
            $t->boolean('hidden')->default(false);
            $t->decimal('balance')->default(0);
            $t->decimal('rate', 12, 4)->nullable();
            $t->float('ratio')->default(1.5);
            $t->date('born_on')->default('CURRENT_DATE');
            $t->datetime('created_at')->default('CURRENT_TIMESTAMP');
            $t->time('opens_at')->default('CURRENT_TIME');
            $t->json('meta')->nullable();
            $t->binary('payload')->nullable();
            $t->string('literal', 30)->default('CURRENT_TIMESTAMP');
            $t->foreign_id('owner_id')->nullable()->default(null);
        });

        $this->assert_matches('b_items', function (TableDefinition $t): void {
            $t->integer('id');
            $t->integer('score')->default(-5);
            $t->string('email', 120);
            $t->string('nickname', 255)->nullable();
            $t->string('status', 20)->default("it's a test");
            // Ters bölü varsayılanını sürücüler farklı raporlar: değeri aşağıda satırdan doğrulanır
            $t->string('path', 20);
            $t->text('bio')->nullable();
            $t->boolean('active')->default(true);
            $t->boolean('hidden')->default(false);
            $t->decimal('balance', 10, 2)->default(0);
            $t->decimal('rate', 12, 4)->nullable();
            $t->float('ratio')->default(1.5);
            $t->date('born_on')->default('CURRENT_DATE');
            $t->datetime('created_at')->default('CURRENT_TIMESTAMP');
            $t->time('opens_at')->default('CURRENT_TIME');
            $t->json('meta')->nullable();
            $t->binary('payload')->nullable();
            $t->string('literal', 30)->default('CURRENT_TIMESTAMP');
            $t->integer('owner_id')->nullable()->default(null);
        });

        // Varsayılanlar gerçekten uygulanır; 'literal' kolonu ifade değil sabittir
        $this->db->table('b_items')->insert(['email' => 'a@b.c']);
        $row = $this->db->table('b_items')->first();
        $this->assertSame(1, (int) $row->id);
        $this->assertSame('CURRENT_TIMESTAMP', $row->literal);
        $this->assertSame("it's a test", $row->status);
        $this->assertSame('a\\b', $row->path);
        $this->assertNotEmpty($row->born_on);
    }

    public function test_primary_unique_and_index(): void
    {
        $this->schema->create('b_items', function (TableBlueprint $t): void {
            $t->integer('tenant');
            $t->integer('code');
            $t->string('email', 100);
            $t->string('name', 100);
            $t->primary(['tenant', 'code']);
            $t->unique('email');
            $t->index(['name', 'tenant']);
        });
        $insert = fn (int $code, string $email) => $this->db->table('b_items')->insert(
            ['tenant' => 1, 'code' => $code, 'email' => $email, 'name' => 'x'],
            'code'
        );
        $insert(1, 'a');

        foreach ([[1, 'b'], [2, 'a']] as [$code, $email]) {
            try {
                $insert($code, $email);
                $this->fail('Benzersizlik uygulanmadı');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        // Var olmayan indeksi silmek hata verir: silinebilmesi oluşturulduklarını gösterir
        $this->schema->table('b_items', function (TableBlueprint $t): void {
            $t->drop_index(['name', 'tenant']);
            $t->drop_unique('email');
        });
        $insert(2, 'a');
        $this->assertSame(2, $this->db->table('b_items')->count());
    }

    public function test_long_index_names_are_shortened_and_stay_distinct(): void
    {
        $table = 'b_a_table_with_a_really_long_name_for_index';
        $this->schema->create($table, function (TableBlueprint $t): void {
            $t->integer('first_very_long_column_name');
            $t->integer('second_very_long_column_name');
            $t->index(['first_very_long_column_name', 'second_very_long_column_name']);
            $t->index(['first_very_long_column_name']);
        });

        $this->schema->table($table, function (TableBlueprint $t): void {
            $t->drop_index(['first_very_long_column_name', 'second_very_long_column_name']);
            $t->drop_index(['first_very_long_column_name']);
        });
        $this->assertCount(2, $this->columns($table) ?? []);
    }

    public function test_foreign_key_cascades(): void
    {
        if (self::driver() === 'sqlite') {
            $this->db->query('PRAGMA foreign_keys = ON');
        }
        $this->schema->create('b_parents', fn (TableBlueprint $t) => $t->id());
        $this->schema->create('b_children', function (TableBlueprint $t): void {
            $t->id();
            $t->foreign_id('parent_id');
            $t->foreign('parent_id', 'b_parents', on_delete: 'cascade');
        });
        $parent = $this->db->table('b_parents')->insert_many([['id' => 7]]);
        $this->db->table('b_children')->insert(['parent_id' => 7]);
        $this->db->table('b_parents')->where('id', '=', 7)->delete();

        $this->assertSame(1, $parent);
        $this->assertSame(0, $this->db->table('b_children')->count());
    }

    private function fk_tables(): void
    {
        if (self::driver() === 'sqlite') {
            $this->db->query('PRAGMA foreign_keys = ON');
        }
        $this->schema->create('b_parents', fn (TableBlueprint $t) => $t->id());
        $this->schema->create('b_children', function (TableBlueprint $t): void {
            $t->id();
            $t->foreign_id('parent_id');
        });
        $this->db->table('b_parents')->insert_many([['id' => 7]]);
        $this->db->table('b_children')->insert(['parent_id' => 7]);
    }

    private function orphan_is_accepted(): bool
    {
        try {
            $this->db->table('b_children')->insert_many([['id' => 99, 'parent_id' => 404]]);
        } catch (QueryException) {
            return false;
        }
        $this->db->table('b_children')->where('id', '=', 99)->delete();

        return true;
    }

    public function test_foreign_key_is_added_to_and_dropped_from_an_existing_table(): void
    {
        $this->fk_tables();

        $this->schema->table('b_children', function (TableBlueprint $t): void {
            $t->foreign('parent_id', 'b_parents', on_delete: 'cascade');
        });
        $this->assertFalse($this->orphan_is_accepted());
        $this->assertSame(1, $this->db->table('b_children')->count());

        $this->schema->table('b_children', fn (TableBlueprint $t) => $t->drop_foreign('parent_id'));
        $this->assertTrue($this->orphan_is_accepted());
        $this->assertSame(1, $this->db->table('b_children')->count());
    }

    public function test_foreign_key_is_refused_when_rows_are_orphaned(): void
    {
        $this->fk_tables();
        $this->db->table('b_children')->insert(['parent_id' => 404]);

        $refused = false;
        try {
            $this->schema->table('b_children', fn (TableBlueprint $t) => $t->foreign('parent_id', 'b_parents'));
        } catch (\Exception) {
            $refused = true;
        }
        $this->assertTrue($refused, 'Yetim satır varken yabancı anahtar eklendi');
        $this->assertSame(2, $this->db->table('b_children')->count());
        $this->assertTrue($this->orphan_is_accepted());
    }

    public function test_column_and_its_foreign_key_are_added_and_dropped_together(): void
    {
        $this->fk_tables();

        $this->schema->table('b_children', function (TableBlueprint $t): void {
            $t->foreign_id('other_id')->nullable();
            $t->foreign('other_id', 'b_parents');
        });
        $this->assertContains('other_id', $this->columns('b_children') ?? []);

        $this->schema->table('b_children', function (TableBlueprint $t): void {
            $t->drop_foreign('other_id');
            $t->drop_column('other_id');
        });
        $this->assertSame(['id', 'parent_id'], $this->columns('b_children'));
        $this->assertSame(1, $this->db->table('b_children')->count());
    }

    public function test_a_foreign_key_name_cannot_be_used_twice(): void
    {
        $this->fk_tables();
        $add = fn (TableBlueprint $t) => $t->foreign('parent_id', 'b_parents');
        $refused = function (callable $call): bool {
            try {
                $call();
            } catch (\Exception) {
                return true;
            }

            return false;
        };

        $this->assertTrue($refused(fn () => $this->schema->table('b_children', function (TableBlueprint $t) use ($add): void {
            $add($t);
            $add($t);
        })), 'Tek çağrıda aynı ad iki kez kabul edildi');
        if (self::driver() === 'mysql') {
            // DDL atomik değil: ilk anahtar kalır
            $this->schema->table('b_children', fn (TableBlueprint $t) => $t->drop_foreign('parent_id'));
        }
        $this->assertTrue($this->orphan_is_accepted());

        $this->schema->table('b_children', $add);
        $this->assertTrue($refused(fn () => $this->schema->table('b_children', $add)), 'Aynı ad ikinci kez kabul edildi');
        $this->schema->table('b_children', fn (TableBlueprint $t) => $t->drop_foreign('parent_id'));
        $this->assertTrue($this->orphan_is_accepted());
    }

    public function test_dropping_an_unknown_foreign_key_fails(): void
    {
        $this->fk_tables();

        $this->expectException(\Exception::class);
        $this->schema->table('b_children', fn (TableBlueprint $t) => $t->drop_foreign('parent_id'));
    }

    public function test_rename_and_drop_table(): void
    {
        $this->schema->create('b_items', fn (TableBlueprint $t) => $t->id());
        $this->schema->rename('b_items', 'b_renamed');
        $this->assertNull($this->columns('b_items'));
        $this->assertSame(['id'], $this->columns('b_renamed'));

        $this->schema->drop('b_renamed');
        $this->assertNull($this->columns('b_renamed'));
        $this->schema->drop_if_exists('b_renamed');
        $this->expectException(QueryException::class);
        $this->schema->drop('b_renamed');
    }

    public function test_alter_add_rename_and_drop_columns(): void
    {
        $this->schema->create('b_items', function (TableBlueprint $t): void {
            $t->id();
            $t->string('old_name', 50);
            $t->string('gone', 50);
            $t->index('gone');
        });
        $this->db->table('b_items')->insert(['old_name' => 'kalır', 'gone' => 'x']);

        $this->schema->table('b_items', function (TableBlueprint $t): void {
            $t->drop_index('gone');
            $t->drop_column('gone');
            $t->rename_column('old_name', 'name');
            $t->integer('stock')->default(3);
            $t->string('note', 40)->nullable();
            $t->index(['name', 'stock']);
        });

        $this->assert_matches('b_items', function (TableDefinition $t): void {
            $t->integer('id');
            $t->string('name', 50);
            $t->integer('stock')->default(3);
            $t->string('note', 40)->nullable();
        });
        $row = $this->db->table('b_items')->first();
        $this->assertSame('kalır', $row->name);
        $this->assertSame(3, (int) $row->stock);
    }

    public function test_change_column_definition_keeps_data(): void
    {
        $this->schema->create('b_items', function (TableBlueprint $t): void {
            $t->id();
            $t->string('title', 20)->nullable()->default('a');
            $t->integer('price')->default(1);
        });
        $this->db->table('b_items')->insert(['title' => 'kitap', 'price' => 12]);

        $this->schema->table('b_items', function (TableBlueprint $t): void {
            $t->string('title', 80)->change();
            $t->decimal('price', 12, 2)->nullable()->default(5)->change();
        });

        $this->assert_matches('b_items', function (TableDefinition $t): void {
            $t->integer('id');
            $t->string('title', 80);
            $t->decimal('price', 12, 2)->nullable()->default(5);
        });
        $row = $this->db->table('b_items')->first();
        $this->assertSame('kitap', $row->title);
        $this->assertSame(12.0, (float) $row->price);
        // Tanımda olmayan varsayılan kaldırılır
        $this->assertNull((new SchemaInspector($this->db))->columns('b_items')['title']->default ?? null);
    }

    public function test_change_rejects_auto_increment_column(): void
    {
        $this->schema->create('b_items', fn (TableBlueprint $t) => $t->id());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Otomatik artan');
        $this->schema->table('b_items', fn (TableBlueprint $t) => $t->integer('id')->change());
    }

    public function test_change_rejects_renamed_auto_increment_column(): void
    {
        $this->schema->create('b_items', fn (TableBlueprint $t) => $t->id());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Otomatik artan');
        $this->schema->table('b_items', function (TableBlueprint $t): void {
            $t->rename_column('id', 'code');
            $t->integer('code')->change();
        });
    }

    public function test_invalid_definitions_are_rejected_before_any_statement(): void
    {
        $this->schema->create('b_items', fn (TableBlueprint $t) => $t->id());
        $bad = [
            fn () => $this->schema->create('b;drop', fn (TableBlueprint $t) => $t->id()),
            fn () => $this->schema->create('b_renamed', fn (TableBlueprint $t) => null),
            fn () => $this->schema->create('b_renamed', function (TableBlueprint $t): void {
                $t->id();
                $t->index('a) --');
            }),
            fn () => $this->schema->create('b_renamed', function (TableBlueprint $t): void {
                $t->id();
                $t->foreign_id('p');
                $t->foreign('p', 'b_items', on_delete: 'explode');
            }),
            fn () => $this->schema->table('b_items', fn (TableBlueprint $t) => $t->integer('must')),
            fn () => $this->schema->table('b_items', function (TableBlueprint $t): void {
                $t->integer('ok')->nullable();
                $t->primary('ok');
            }),
            fn () => $this->schema->create('b_renamed', function (TableBlueprint $t): void {
                $t->id();
                $t->drop_foreign('id');
            }),
            fn () => $this->schema->table('b_items', function (TableBlueprint $t): void {
                $t->integer('ok')->nullable();
                $t->datetime('bad')->default(null);
            }),
        ];

        foreach ($bad as $i => $call) {
            try {
                $call();
                $this->fail("Tanım {$i} kabul edildi");
            } catch (\InvalidArgumentException | \LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNull($this->columns('b_renamed'));
        $this->assertSame(['id'], $this->columns('b_items'));
    }

    public function test_base_migration_exposes_builder_on_its_connection(): void
    {
        $migration = new class () extends BaseMigration {
            public function up(): void
            {
                $this->schema()->create('b_items', fn (TableBlueprint $t) => $t->id());
            }

            public function down(): void
            {
                $this->schema()->drop('b_items');
            }
        };
        $migration->set_connection($this->db);

        $migration->up();
        $this->assertSame(['id'], $this->columns('b_items'));
        $migration->down();
        $this->assertNull($this->columns('b_items'));
    }
}
