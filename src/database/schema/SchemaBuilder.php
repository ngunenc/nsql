<?php

namespace nsql\database\schema;

use nsql\database\Nsql;
use nsql\database\schema\grammar\MysqlSchemaGrammar;
use nsql\database\schema\grammar\PgsqlSchemaGrammar;
use nsql\database\schema\grammar\SchemaGrammar;
use nsql\database\schema\grammar\SqliteSchemaGrammar;

/**
 * Tablo oluşturma ve değiştirme (MySQL/MariaDB, PostgreSQL, SQLite).
 *
 *     $schema->create('posts', function (TableBlueprint $t) {
 *         $t->id();
 *         $t->foreign_id('author_id');
 *         $t->string('title', 200);
 *         $t->foreign('author_id', 'authors', on_delete: 'cascade');
 *     });
 *     $schema->table('posts', fn (TableBlueprint $t) => $t->string('slug')->nullable());
 *
 * Tarifin tamamı önce derlenir; geçersizse hiçbir ifade çalışmaz. PostgreSQL ve SQLite'ta ifadeler tek
 * transaction içindedir; SQLite'ta change() tabloyu yeniden kurar (bkz. SqliteTableRebuilder). MySQL DDL'de
 * örtük commit yaptığından yarıda kalan bir table() çağrısı geri alınmaz.
 */
final class SchemaBuilder
{
    private SchemaGrammar $grammar;

    public function __construct(private Nsql $db)
    {
        $driver = $db->get_driver_name();
        $this->grammar = match ($driver) {
            'mysql' => new MysqlSchemaGrammar($db),
            'pgsql' => new PgsqlSchemaGrammar($db),
            'sqlite' => new SqliteSchemaGrammar($db),
            default => throw new \InvalidArgumentException("Şema oluşturucu bu sürücüyü desteklemiyor: {$driver}"),
        };
    }

    /** @param callable(TableBlueprint): mixed $define */
    public function create(string $table, callable $define): void
    {
        $blueprint = new TableBlueprint($table);
        $define($blueprint);
        $this->run($this->grammar->create($blueprint));
    }

    /** @param callable(TableBlueprint): mixed $define */
    public function table(string $table, callable $define): void
    {
        $blueprint = new TableBlueprint($table);
        $define($blueprint);
        $statements = $this->grammar->alter($blueprint);
        $this->grammar->guard($blueprint, fn () => $this->run($statements));
    }

    public function drop(string $table): void
    {
        $this->run(['DROP TABLE ' . $this->quoted($table)]);
    }

    public function drop_if_exists(string $table): void
    {
        $this->run(['DROP TABLE IF EXISTS ' . $this->quoted($table)]);
    }

    /** İndeks ve kısıt adları değişmez */
    public function rename(string $from, string $to): void
    {
        $this->run(['ALTER TABLE ' . $this->quoted($from) . ' RENAME TO ' . $this->quoted($to)]);
    }

    private function quoted(string $table): string
    {
        TableBlueprint::assert_name($table);

        return $this->db->quote_identifier($table);
    }

    /** @param list<string|\Closure(): void> $statements */
    private function run(array $statements): void
    {
        $apply = function () use ($statements): void {
            foreach ($statements as $statement) {
                $statement instanceof \Closure ? $statement() : $this->db->query($statement);
            }
        };

        $atomic = count($statements) > 1 || ($statements[0] ?? null) instanceof \Closure;
        if ($atomic && $this->db->get_driver_name() !== 'mysql') {
            $this->db->transaction($apply);

            return;
        }
        $apply();
    }
}
