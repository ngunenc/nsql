<?php

namespace nsql\database\schema\grammar;

use nsql\database\schema\ColumnDefinition;
use nsql\database\schema\TableBlueprint;

/**
 * SQLite. Kolon tipini değiştirmek tablonun yeniden kurulmasını gerektirir.
 *
 * @internal
 */
final class SqliteSchemaGrammar extends SchemaGrammar
{
    protected function type(TableBlueprint $table, ColumnDefinition $column): string
    {
        return match ($column->type) {
            'integer' => $table->is_big($column->name) ? 'BIGINT' : 'INTEGER',
            'string' => 'VARCHAR(' . ($column->length ?? 255) . ')',
            'text' => 'TEXT',
            'boolean' => 'BOOLEAN',
            'decimal' => 'DECIMAL(' . ($column->precision ?? 10) . ',' . ($column->scale ?? ($column->precision === null ? 2 : 0)) . ')',
            'float' => 'DOUBLE',
            'date' => 'DATE',
            'datetime' => 'DATETIME',
            'time' => 'TIME',
            'json' => 'JSON',
            default => 'BLOB',
        };
    }

    protected function auto_increment_column(string $quoted_name): string
    {
        return "{$quoted_name} INTEGER PRIMARY KEY AUTOINCREMENT";
    }

    protected function add_column(TableBlueprint $table, ColumnDefinition $column): string
    {
        if (self::is_expression($column, $column->get_default())) {
            throw new \InvalidArgumentException("SQLite CURRENT_* varsayılanlı kolonu ALTER ile ekleyemez: {$column->name}");
        }

        return parent::add_column($table, $column);
    }

    public function guard(TableBlueprint $table, \Closure $apply): void
    {
        $rebuilds = $table->foreign_keys() !== [] || $table->dropped_foreign_keys() !== [];
        foreach ($table->columns() as $column) {
            $rebuilds = $rebuilds || $column->is_change();
        }
        if (! $rebuilds) {
            $apply();

            return;
        }

        $self_referencing = false;
        foreach ($table->foreign_keys() as $key) {
            $self_referencing = $self_referencing || strcasecmp($key['on'], $table->table) === 0;
        }
        (new SqliteTableRebuilder($this->db))->guard($table->table, $apply, $self_referencing);
    }

    /** SQLite kısıtı ALTER ile silemez: tablo yeniden kurulur */
    protected function drop_foreign_keys(TableBlueprint $table, array $names): array
    {
        return [fn () => (new SqliteTableRebuilder($this->db))->rebuild($table->table, dropped: $names)];
    }

    protected function add_foreign_keys(TableBlueprint $table, array $keys): array
    {
        $added = array_map(fn (array $key): array => $key + ['clause' => $this->foreign_clause($key)], $keys);

        return [fn () => (new SqliteTableRebuilder($this->db))->rebuild($table->table, added: $added)];
    }

    /** Bütün değişiklikler tek yeniden kurmada uygulanır */
    protected function change_columns(TableBlueprint $table, array $changes): array
    {
        $definitions = [];
        foreach ($changes as [$column]) {
            // Yeniden kurma, rename_column uygulandıktan sonra çalışır: yeni ad geçerlidir
            $definitions[$column->name] = $this->column_sql($table, $column);
        }

        return [fn () => (new SqliteTableRebuilder($this->db))->rebuild($table->table, $definitions)];
    }

    protected function change_column(TableBlueprint $table, ColumnDefinition $column, string $stored_name): array
    {
        throw new \LogicException('SQLite kolonları change_columns() ile toplu değiştirir.');
    }
}
