<?php

namespace Tests\Portable;

use nsql\database\Config;
use nsql\database\exceptions\QueryException;
use nsql\database\MigrationManager;
use nsql\database\Nsql;
use nsql\database\schema\SchemaBuilder;
use nsql\database\schema\TableBlueprint;
use PHPUnit\Framework\TestCase;

/**
 * SQLite'ta change() tabloyu yeniden kurar; ölçüt veri, kısıt, indeks ve yabancı anahtarların korunmasıdır.
 * Kendi SQLite dosyasını açtığı için DB_DRIVER ne olursa olsun koşar.
 */
class SqliteSchemaRebuildTest extends TestCase
{
    private Nsql $db;
    private SchemaBuilder $schema;
    private string $dir;

    protected function setUp(): void
    {
        Config::set_environment('testing');
        Config::set_project_root(dirname(__DIR__, 2));

        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nsql_rebuild_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/migrations', 0777, true);
        mkdir($this->dir . '/seeds', 0777, true);
        $this->db = new Nsql(db: $this->dir . '/db.sqlite', driver: 'sqlite');
        $this->schema = new SchemaBuilder($this->db);
    }

    protected function tearDown(): void
    {
        (fn () => $this->disconnect())->call($this->db);
        unset($this->db, $this->schema);
        gc_collect_cycles();
        foreach ([...glob($this->dir . '/*/*') ?: [], ...glob($this->dir . '/*.sqlite*') ?: []] as $file) {
            @unlink($file);
        }
        foreach (['/migrations', '/seeds', ''] as $sub) {
            @rmdir($this->dir . $sub);
        }
    }

    private function exec(string ...$statements): void
    {
        foreach ($statements as $sql) {
            $this->db->query($sql);
        }
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        return $this->db->get_pdo()->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function scalar(string $sql): mixed
    {
        return array_values($this->rows($sql)[0] ?? [null])[0];
    }

    private function table_sql(string $table): string
    {
        return (string) $this->scalar("SELECT sql FROM sqlite_master WHERE name = '{$table}'");
    }

    private function parent_and_child(): void
    {
        $this->exec(
            'CREATE TABLE p (id INTEGER PRIMARY KEY, name VARCHAR(20) NULL)',
            'CREATE TABLE c (id INTEGER PRIMARY KEY, p_id INTEGER NOT NULL REFERENCES P (id) ON DELETE CASCADE)',
            "INSERT INTO p VALUES (1, 'a')",
            'INSERT INTO c VALUES (1, 1)',
            'PRAGMA foreign_keys = ON'
        );
    }

    private function migrate(string $table, bool $within_transaction): void
    {
        $within = $within_transaction ? 'true' : 'false';
        file_put_contents($this->dir . '/migrations/2026_01_01_000001_change.php', <<<PHP
        <?php

        return new class extends \\nsql\\database\\BaseMigration {
            public function within_transaction(): bool { return {$within}; }
            public function up(): void
            {
                \$this->schema()->table('{$table}', fn (\$t) => \$t->string('name', 90)->nullable()->change());
            }
            public function down(): void {}
        };
        PHP);
        (new MigrationManager($this->db, $this->dir . '/migrations', $this->dir . '/seeds'))->migrate();
    }

    public function test_change_preserves_everything_else_on_the_table(): void
    {
        $this->exec(
            <<<'SQL'
            CREATE TABLE "t" (
                "id" INTEGER PRIMARY KEY AUTOINCREMENT,
                -- virgül, parantez: ) , (
                [code] TEXT NOT NULL DEFAULT 'x,)' CHECK (code <> '),(' ), /* , ) */
                `price` INTEGER NULL,
                qty INTEGER NOT NULL DEFAULT (1 + 1),
                total INTEGER GENERATED ALWAYS AS (price * qty) STORED,
                CONSTRAINT "t_price" CHECK (price IS NULL OR price >= 0)
            )
            SQL,
            'CREATE INDEX t_partial ON t (price) WHERE price > 0',
            'CREATE UNIQUE INDEX t_expr ON t (lower(code))',
            'CREATE TABLE log (msg TEXT)',
            "CREATE TRIGGER t_ai AFTER INSERT ON t BEGIN INSERT INTO log VALUES (new.code); END",
            "CREATE TRIGGER log_ai AFTER INSERT ON log BEGIN SELECT count(*) FROM t; END",
            'CREATE VIEW t_view AS SELECT id, price FROM t',
            "INSERT INTO t (code, price) VALUES ('bir', 3), ('iki', 4)",
            'DELETE FROM t WHERE id = 2'
        );
        $before = $this->table_sql('t');

        $this->schema->table('t', fn (TableBlueprint $t) => $t->decimal('price', 12, 2)->nullable()->default(7)->change());

        $after = $this->table_sql('t');
        $this->assertStringContainsString('DECIMAL(12,2) NULL DEFAULT 7', $after);
        foreach (["CHECK (code <> '),(' )", '/* , ) */', 'CONSTRAINT "t_price" CHECK', '-- virgül'] as $kept) {
            $this->assertStringContainsString($kept, $before);
            $this->assertStringContainsString($kept, $after);
        }
        $this->assertSame(
            [['id' => 1, 'code' => 'bir', 'qty' => 2, 'total' => 6]],
            $this->rows('SELECT id, code, qty, total FROM t')
        );
        $this->assertSame(
            ['t_ai', 't_expr', 't_partial'],
            array_column($this->rows("SELECT name FROM sqlite_master WHERE tbl_name = 't' AND type <> 'table' ORDER BY name"), 'name')
        );
        $this->assertCount(1, $this->rows('SELECT * FROM t_view'));
        $this->exec("INSERT INTO t (code) VALUES ('üç')");
        // AUTOINCREMENT sayacı silinen 2'yi yeniden vermez
        $this->assertSame(3, (int) $this->scalar("SELECT id FROM t WHERE code = 'üç'"));
        $this->assertSame(7.0, (float) $this->scalar('SELECT price FROM t WHERE id = 3'));
        $this->assertSame('üç', $this->scalar('SELECT msg FROM log ORDER BY rowid DESC LIMIT 1'));
        $this->assertSame(0, (int) $this->scalar('PRAGMA legacy_alter_table'));
    }

    public function test_rowids_survive_rebuild(): void
    {
        $this->exec('CREATE TABLE t (name VARCHAR(5))', "INSERT INTO t (rowid, name) VALUES (42, 'a')");

        $this->schema->table('t', fn (TableBlueprint $t) => $t->text('name')->nullable()->change());

        $this->assertSame([['rowid' => 42, 'name' => 'a']], $this->rows('SELECT rowid, name FROM t'));
    }

    public function test_rename_and_several_changes_in_one_call(): void
    {
        $this->exec('CREATE TABLE t (a INTEGER NULL, b INTEGER NULL)', 'INSERT INTO t VALUES (1, 2)');

        $this->schema->table('t', function (TableBlueprint $t): void {
            $t->rename_column('a', 'x');
            $t->string('x', 10)->nullable()->change();
            $t->string('b', 11)->nullable()->change();
            $t->integer('added')->default(4);
            $t->index('x');
        });

        $this->assertSame([['x' => '1', 'b' => '2', 'added' => 4]], $this->rows('SELECT * FROM t'));
        $this->assertStringContainsString('VARCHAR(10)', $this->table_sql('t'));
        $this->assertStringContainsString('VARCHAR(11)', $this->table_sql('t'));
    }

    public function test_default_migration_refuses_to_rebuild_a_referenced_table(): void
    {
        $this->parent_and_child();
        $before = $this->table_sql('p');

        try {
            $this->migrate('p', true);
            $this->fail('Referans verilen tablo transaction içinde yeniden kuruldu');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('within_transaction', $e->getMessage());
        }

        $this->assertSame($before, $this->table_sql('p'));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM c'));
        $this->assertSame(1, (int) $this->scalar('PRAGMA foreign_keys'));
    }

    public function test_referenced_table_is_rebuilt_without_transaction_and_children_survive(): void
    {
        $this->parent_and_child();

        $this->migrate('p', false);

        $this->assertStringContainsString('VARCHAR(90)', $this->table_sql('p'));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM c'));
        $this->assertSame([], $this->rows('PRAGMA foreign_key_check'));
        $this->assertSame(1, (int) $this->scalar('PRAGMA foreign_keys'));
    }

    public function test_self_referencing_table_keeps_rows(): void
    {
        $this->exec(
            'CREATE TABLE s (id INTEGER PRIMARY KEY, parent INTEGER REFERENCES s (id) ON DELETE CASCADE, name TEXT)',
            "INSERT INTO s VALUES (1, NULL, 'a'), (2, 1, 'b')",
            'PRAGMA foreign_keys = ON'
        );

        try {
            $this->db->transaction(
                fn () => $this->schema->table('s', fn (TableBlueprint $t) => $t->string('name')->nullable()->change())
            );
            $this->fail('Kendine referans veren tablo transaction içinde yeniden kuruldu');
        } catch (\LogicException) {
            $this->assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM s'));
        }

        $this->schema->table('s', fn (TableBlueprint $t) => $t->string('name', 90)->nullable()->change());

        $this->assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM s'));
        $this->assertStringContainsString('VARCHAR(90)', $this->table_sql('s'));
        $this->assertStringContainsString('REFERENCES s (id)', $this->table_sql('s'));
        $this->assertSame(1, (int) $this->scalar('PRAGMA foreign_keys'));
    }

    private function add_fk(string $table, string $column, string $on, ?string $on_delete = null): void
    {
        $this->schema->table($table, fn (TableBlueprint $t) => $t->foreign($column, $on, on_delete: $on_delete));
    }

    private function assert_refused(string $needle, callable $call): void
    {
        try {
            $call();
            $this->fail('İşlem reddedilmeliydi');
        } catch (\Exception $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function test_adding_a_self_referencing_cascade_key_keeps_rows(): void
    {
        $this->exec(
            'CREATE TABLE s (id INTEGER PRIMARY KEY, parent INTEGER)',
            'INSERT INTO s VALUES (1, NULL), (2, 1), (3, 2)',
            'PRAGMA foreign_keys = ON'
        );

        $this->add_fk('s', 'parent', 'S', 'cascade');

        $this->assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM s'));
        $this->assertCount(1, $this->rows('PRAGMA foreign_key_list(s)'));
        $this->assertSame(1, (int) $this->scalar('PRAGMA foreign_keys'));
    }

    public function test_orphans_refuse_a_new_key_with_checks_on_or_off(): void
    {
        $this->exec(
            'CREATE TABLE p (id INTEGER PRIMARY KEY)',
            'CREATE TABLE c (id INTEGER PRIMARY KEY, p_id INTEGER)',
            'INSERT INTO c VALUES (1, 404)'
        );
        $before = $this->table_sql('c');

        foreach (['OFF', 'ON'] as $mode) {
            $this->exec("PRAGMA foreign_keys = {$mode}");
            $refused = false;
            try {
                $this->add_fk('c', 'p_id', 'p');
            } catch (\Exception) {
                $refused = true;
            }
            $this->assertTrue($refused, "Yetim satır kabul edildi (foreign_keys {$mode})");
            $this->assertSame($before, $this->table_sql('c'));
            $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM c'));
        }
    }

    public function test_key_to_a_missing_table_is_refused(): void
    {
        $this->exec('CREATE TABLE c (id INTEGER PRIMARY KEY, p_id INTEGER)');

        $this->assert_refused('missing', fn () => $this->add_fk('c', 'p_id', 'missing'));
    }

    public function test_adding_and_dropping_keys_preserves_the_rest(): void
    {
        $this->exec(
            'PRAGMA foreign_keys = OFF',
            'CREATE TABLE p (id INTEGER PRIMARY KEY)',
            'CREATE TABLE c (id INTEGER PRIMARY KEY AUTOINCREMENT, a INTEGER, b INTEGER CHECK (b > 0), '
                . 'CONSTRAINT "c_a_old" FOREIGN KEY (a) REFERENCES p (id) ON UPDATE CASCADE -- son satır yorumu' . "\n)",
            'CREATE INDEX c_a_index ON c (a)',
            'CREATE TRIGGER c_noop AFTER INSERT ON c BEGIN SELECT 1; END',
            'INSERT INTO p VALUES (1)',
            'INSERT INTO c VALUES (10, 1, 1)',
            'DELETE FROM c',
            'INSERT INTO c (a, b) VALUES (999, 1)'
        );

        // a kolonundaki eski ihlal, başka bir anahtarı eklemeyi ve silmeyi engellemez
        $this->add_fk('c', 'b', 'p');
        $this->assertCount(2, $this->rows('PRAGMA foreign_key_list(c)'));
        $this->schema->table('c', fn (TableBlueprint $t) => $t->drop_foreign('b'));
        $this->assertCount(1, $this->rows('PRAGMA foreign_key_list(c)'));
        $this->schema->table('c', fn (TableBlueprint $t) => $t->drop_foreign_named('C_A_OLD'));

        $this->assertSame([], $this->rows('PRAGMA foreign_key_list(c)'));
        $this->assertStringContainsString('CHECK (b > 0)', $this->table_sql('c'));
        $this->assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM sqlite_master WHERE tbl_name = 'c' AND type IN ('index', 'trigger')"));
        $this->assertSame(11, (int) $this->scalar("SELECT seq FROM sqlite_sequence WHERE name = 'c'"));
    }

    public function test_keys_that_cannot_be_removed_safely_are_refused(): void
    {
        $this->exec(
            'CREATE TABLE p (id INTEGER PRIMARY KEY)',
            'CREATE TABLE inline_fk (id INTEGER PRIMARY KEY, a INTEGER REFERENCES p (id))',
            'CREATE TABLE glued (id INTEGER PRIMARY KEY, a INTEGER, CONSTRAINT glued_a_foreign FOREIGN KEY (a) REFERENCES p (id) CHECK (a > 0))'
        );
        $drop = fn (string $table) => fn () => $this->schema->table($table, fn (TableBlueprint $t) => $t->drop_foreign('a'));

        $this->assert_refused('inline_fk', $drop('inline_fk'));
        $this->assert_refused('CHECK', $drop('glued'));
        $this->assertStringContainsString('CHECK (a > 0)', $this->table_sql('glued'));
    }

    public function test_key_on_a_referenced_table_needs_no_transaction(): void
    {
        $this->parent_and_child();
        $this->exec('CREATE TABLE g (id INTEGER PRIMARY KEY)', 'ALTER TABLE p ADD COLUMN g_id INTEGER NULL');

        $this->assert_refused(
            'within_transaction',
            fn () => $this->db->transaction(fn () => $this->add_fk('p', 'g_id', 'g'))
        );
        $this->add_fk('p', 'g_id', 'g');

        $this->assertCount(1, $this->rows('PRAGMA foreign_key_list(p)'));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM c'));
        $this->assertSame(1, (int) $this->scalar('PRAGMA foreign_keys'));
    }

    public function test_failure_midway_leaves_data_schema_and_settings_untouched(): void
    {
        $this->parent_and_child();
        $this->exec('INSERT INTO p VALUES (2, NULL)', 'CREATE INDEX p_name ON p (name)');
        $before = $this->rows('SELECT type, name, sql FROM sqlite_master ORDER BY name');

        try {
            $this->schema->table('p', function (TableBlueprint $t): void {
                $t->integer('extra')->nullable();
                $t->string('name', 20)->change();
            });
            $this->fail('NULL veri NOT NULL kolona kopyalandı');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame($before, $this->rows('SELECT type, name, sql FROM sqlite_master ORDER BY name'));
        $this->assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM p'));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM c'));
        $this->assertSame(1, (int) $this->scalar('PRAGMA foreign_keys'));
    }

    public function test_rows_silently_dropped_by_conflict_clause_abort_the_rebuild(): void
    {
        $this->exec('CREATE TABLE u (a INTEGER, b TEXT, UNIQUE (a) ON CONFLICT IGNORE)');
        $this->exec("INSERT INTO u VALUES (NULL, 'x'), (NULL, 'y')");

        // a NOT NULL DEFAULT olunca iki NULL satır aynı değere düşmez: NULL kopyalanamaz
        try {
            $this->schema->table('u', fn (TableBlueprint $t) => $t->integer('a')->default(1)->change());
            $this->fail('NULL veri NOT NULL kolona kopyalandı');
        } catch (QueryException) {
            $this->assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM u'));
        }

        // Metinleri tamsayıya dönüştürünce tekrar eden anahtar ON CONFLICT IGNORE ile sessizce düşerdi
        $this->exec('CREATE TABLE v (a TEXT, UNIQUE (a) ON CONFLICT IGNORE)', "INSERT INTO v VALUES ('1'), ('01')");
        try {
            $this->schema->table('v', fn (TableBlueprint $t) => $t->integer('a')->nullable()->change());
            $this->fail('Satır kaybı fark edilmedi');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('satır', $e->getMessage());
        }
        $this->assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM v'));
    }

    public function test_unrelated_broken_foreign_key_does_not_block_change(): void
    {
        // Üst kolonda benzersiz indeks yok: foreign_key_check bu tabloda "foreign key mismatch" hatası verir
        $this->exec(
            'CREATE TABLE a (x INTEGER)',
            'CREATE TABLE b (x INTEGER REFERENCES a (x))',
            'INSERT INTO b VALUES (1)',
            'CREATE TABLE t (name INTEGER NULL)'
        );

        $this->schema->table('t', fn (TableBlueprint $t) => $t->text('name')->nullable()->change());

        $this->assertStringContainsString('TEXT', $this->table_sql('t'));
    }

    public function test_unpreservable_columns_are_refused(): void
    {
        $this->exec(
            'CREATE TABLE t (
                id INTEGER, u TEXT UNIQUE, c TEXT CHECK (c <> \'\'), r INTEGER REFERENCES t (id),
                n TEXT COLLATE NOCASE, g TEXT AS (c), o TEXT NOT NULL ON CONFLICT IGNORE, w TEXT, PRIMARY KEY (id))',
            'CREATE VIRTUAL TABLE f USING fts5(body)'
        );
        $before = $this->table_sql('t');

        foreach (['id', 'u', 'c', 'r', 'n', 'g', 'o'] as $column) {
            try {
                $this->schema->table('t', fn (TableBlueprint $t) => $t->text($column)->nullable()->change());
                $this->fail("{$column} değiştirildi");
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach ([['t', 'yok'], ['yok', 'w'], ['f', 'body']] as [$table, $column]) {
            try {
                $this->schema->table($table, fn (TableBlueprint $t) => $t->text($column)->nullable()->change());
                $this->fail("{$table}.{$column} değiştirildi");
            } catch (\LogicException | \InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame($before, $this->table_sql('t'));
    }
}
