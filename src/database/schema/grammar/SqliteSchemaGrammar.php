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

    protected function change_column(TableBlueprint $table, ColumnDefinition $column, string $stored_name): array
    {
        throw new \LogicException('SQLite change() henüz desteklenmiyor.');
    }
}
