<?php

namespace nsql\database\schema\grammar;

use nsql\database\schema\ColumnDefinition;
use nsql\database\schema\TableBlueprint;

/**
 * MySQL 8 / MariaDB.
 *
 * @internal
 */
final class MysqlSchemaGrammar extends SchemaGrammar
{
    protected function type(TableBlueprint $table, ColumnDefinition $column): string
    {
        return match ($column->type) {
            'integer' => $table->is_big($column->name) ? 'BIGINT' : 'INT',
            'string' => 'VARCHAR(' . ($column->length ?? 255) . ')',
            'text' => 'TEXT',
            'boolean' => 'TINYINT(1)',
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
        return "{$quoted_name} BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY";
    }

    protected function default_clause(ColumnDefinition $column): ?string
    {
        if ($column->has_default() && $column->get_default() !== null && in_array($column->type, ['text', 'json', 'binary'], true)) {
            throw new \InvalidArgumentException("MySQL text/json/binary kolonunda varsayılan değer desteklemez: {$column->name}");
        }

        return parent::default_clause($column);
    }

    protected function expression_default(string $type, string $expression): string
    {
        // DATETIME DEFAULT CURRENT_TIMESTAMP dışındaki ifadeler parantez ister (MySQL 8.0.13+)
        return $type === 'datetime' && $expression === 'CURRENT_TIMESTAMP' ? $expression : "({$expression})";
    }

    protected function table_options(): string
    {
        return ' ENGINE=InnoDB';
    }

    protected function drop_index(string $quoted_table, string $index): string
    {
        return 'DROP INDEX ' . $this->quote($index) . " ON {$quoted_table}";
    }

    /** MySQL'in anahtar için kendi açtığı indeks kalır */
    protected function drop_foreign_keys(TableBlueprint $table, array $names): array
    {
        return array_map(
            fn (string $name): string => 'ALTER TABLE ' . $this->quote($table->table) . ' DROP FOREIGN KEY ' . $this->quote($name),
            $names
        );
    }

    /** MariaDB'nin bazı sürümleri (ör. 11.5.2) yetim satır varken de anahtarı ekler: önce nsql denetler */
    protected function add_foreign_keys(TableBlueprint $table, array $keys): array
    {
        $statements = [];
        foreach ($keys as $key) {
            $statements[] = fn () => $this->assert_no_orphans($table->table, $key);
        }

        return [...$statements, ...parent::add_foreign_keys($table, $keys)];
    }

    /** @param array{columns: list<string>, on: string, references: list<string>, name: string} $key */
    private function assert_no_orphans(string $table, array $key): void
    {
        $matches = [];
        $filled = [];
        foreach ($key['columns'] as $i => $column) {
            $matches[] = 'p.' . $this->quote($key['references'][$i]) . ' = c.' . $this->quote($column);
            $filled[] = 'c.' . $this->quote($column) . ' IS NOT NULL';
        }
        $statement = $this->pdo()->query(
            'SELECT 1 FROM ' . $this->quote($table) . ' c WHERE ' . implode(' AND ', $filled)
            . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->quote($key['on']) . ' p WHERE ' . implode(' AND ', $matches) . ') LIMIT 1'
        );
        $orphan = $statement !== false && $statement->fetchColumn() !== false;
        $statement && $statement->closeCursor();
        if ($orphan) {
            throw new \LogicException("Yabancı anahtar eklenemez: {$table} tablosunda {$key['on']} karşılığı olmayan satır var.");
        }
    }

    /** MODIFY kolonun tamamını yeniden yazar: yorum ve kolona özel collation korunmaz */
    protected function change_column(TableBlueprint $table, ColumnDefinition $column, string $stored_name): array
    {
        $statement = $this->pdo()->prepare(
            'SELECT EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $statement->execute([$table->table, $stored_name]);
        $extra = $statement->fetchColumn();
        $statement->closeCursor();
        if (is_string($extra) && stripos($extra, 'auto_increment') !== false) {
            throw new \LogicException("Otomatik artan kolon change() ile değiştirilemez: {$column->name}");
        }

        return ['ALTER TABLE ' . $this->quote($table->table) . ' MODIFY COLUMN ' . $this->column_sql($table, $column)];
    }
}
