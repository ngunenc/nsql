<?php

namespace nsql\database\schema\grammar;

use nsql\database\schema\ColumnDefinition;
use nsql\database\schema\TableBlueprint;
use PDO;

/**
 * PostgreSQL.
 *
 * @internal
 */
final class PgsqlSchemaGrammar extends SchemaGrammar
{
    protected function type(TableBlueprint $table, ColumnDefinition $column): string
    {
        return match ($column->type) {
            'integer' => $table->is_big($column->name) ? 'BIGINT' : 'INTEGER',
            'string' => 'VARCHAR(' . ($column->length ?? 255) . ')',
            'text' => 'TEXT',
            'boolean' => 'BOOLEAN',
            'decimal' => 'DECIMAL(' . ($column->precision ?? 10) . ',' . ($column->scale ?? ($column->precision === null ? 2 : 0)) . ')',
            'float' => 'DOUBLE PRECISION',
            'date' => 'DATE',
            'datetime' => 'TIMESTAMP',
            'time' => 'TIME',
            'json' => 'JSONB',
            default => 'BYTEA',
        };
    }

    protected function auto_increment_column(string $quoted_name): string
    {
        return "{$quoted_name} BIGSERIAL PRIMARY KEY";
    }

    protected function boolean_literal(bool $value): string
    {
        return $value ? 'TRUE' : 'FALSE';
    }

    /** Tam tanım uygulanır: tanımda varsayılan yoksa eskisi kaldırılır */
    protected function change_column(TableBlueprint $table, ColumnDefinition $column, string $stored_name): array
    {
        $statement = $this->pdo()->prepare(
            'SELECT column_default, is_identity FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?'
        );
        $statement->execute([$table->table, $stored_name]);
        $current = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        if (is_array($current) && (str_starts_with((string) $current['column_default'], 'nextval(') || $current['is_identity'] === 'YES')) {
            throw new \LogicException("Otomatik artan kolon change() ile değiştirilemez: {$column->name}");
        }

        $alter = 'ALTER TABLE ' . $this->quote($table->table) . ' ALTER COLUMN ' . $this->quote($column->name);
        $default = $this->default_clause($column);
        $statements = [
            // Eski varsayılan yeni tipe dönüşemeyebilir: önce kaldırılır
            "{$alter} DROP DEFAULT",
            "{$alter} TYPE " . $this->type($table, $column),
            $alter . ($column->is_nullable() ? ' DROP NOT NULL' : ' SET NOT NULL'),
        ];
        if ($default !== null) {
            $statements[] = "{$alter} SET DEFAULT {$default}";
        }

        return $statements;
    }
}
