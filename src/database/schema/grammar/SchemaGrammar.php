<?php

namespace nsql\database\schema\grammar;

use nsql\database\Nsql;
use nsql\database\schema\ColumnDefinition;
use nsql\database\schema\TableBlueprint;
use PDO;

/**
 * TableBlueprint'i sürücünün DDL ifadelerine derler.
 *
 * @internal SchemaBuilder kullanır
 */
abstract class SchemaGrammar
{
    public function __construct(protected Nsql $db)
    {
    }

    abstract protected function type(TableBlueprint $table, ColumnDefinition $column): string;

    abstract protected function auto_increment_column(string $quoted_name): string;

    /**
     * @param string $stored_name Kolonun derleme anında veritabanındaki adı (rename_column öncesi)
     * @return list<string> change() işaretli kolonun ifadeleri
     */
    abstract protected function change_column(TableBlueprint $table, ColumnDefinition $column, string $stored_name): array;

    /**
     * table() ifadelerinin tamamını (transaction dahil) çalıştırır
     *
     * @param \Closure(): void $apply
     */
    public function guard(TableBlueprint $table, \Closure $apply): void
    {
        $apply();
    }

    /**
     * @param list<array{ColumnDefinition, string}> $changes [kolon, rename_column öncesi adı]
     * @return list<string|\Closure(): void>
     */
    protected function change_columns(TableBlueprint $table, array $changes): array
    {
        return array_merge([], ...array_map(
            fn (array $change): array => $this->change_column($table, ...$change),
            $changes
        ));
    }

    /** @return list<string> */
    public function create(TableBlueprint $table): array
    {
        if ($table->columns() === []) {
            throw new \InvalidArgumentException("Tablo en az bir kolon içermelidir: {$table->table}");
        }
        if ($table->dropped_columns() !== [] || $table->dropped_indexes() !== [] || $table->dropped_foreign_keys() !== [] || $table->renamed_columns() !== []) {
            throw new \LogicException('create() içinde silme ve yeniden adlandırma kullanılamaz.');
        }

        $lines = [];
        $has_auto = false;
        foreach ($table->columns() as $column) {
            if ($column->is_change()) {
                throw new \LogicException('create() içinde change() kullanılamaz.');
            }
            if ($table->is_auto_increment($column->name)) {
                $has_auto = true;
                $lines[] = $this->auto_increment_column($this->quote($column->name));

                continue;
            }
            $lines[] = $this->column_sql($table, $column);
        }

        $primary = $table->primary_columns();
        if ($primary !== []) {
            if ($has_auto) {
                throw new \InvalidArgumentException('id() zaten birincil anahtardır; primary() ile birlikte kullanılamaz.');
            }
            $this->assert_known_columns($table, $primary);
            foreach ($table->columns() as $column) {
                if ($column->is_nullable() && in_array($column->name, $primary, true)) {
                    throw new \InvalidArgumentException("Birincil anahtar kolonu nullable olamaz: {$column->name}");
                }
            }
            $lines[] = 'PRIMARY KEY (' . $this->column_list($primary) . ')';
        }

        foreach ($table->foreign_keys() as $key) {
            $this->assert_known_columns($table, $key['columns']);
            $lines[] = $this->foreign_clause($key);
        }

        foreach ($table->indexes() as $index) {
            $this->assert_known_columns($table, $index['columns']);
        }

        return [
            'CREATE TABLE ' . $this->quote($table->table) . ' (' . implode(', ', $lines) . ')' . $this->table_options(),
            ...$this->create_indexes($table),
        ];
    }

    /**
     * Sıra: yabancı anahtar sil, indeks sil, yeniden adlandır, kolon sil, değiştir, ekle, indeks ekle,
     * yabancı anahtar ekle. Silinen anahtar kolon ve indeksini serbest bırakır; yenisi onları kullanabilir.
     *
     * @return list<string|\Closure(): void>
     */
    public function alter(TableBlueprint $table): array
    {
        if ($table->primary_columns() !== []) {
            throw new \LogicException('primary() yalnızca create() içinde kullanılabilir.');
        }

        $name = $this->quote($table->table);
        $statements = $table->dropped_foreign_keys() === []
            ? []
            : $this->drop_foreign_keys($table, $table->dropped_foreign_keys());
        foreach ($table->dropped_indexes() as $index) {
            $statements[] = $this->drop_index($name, $index);
        }
        foreach ($table->renamed_columns() as [$from, $to]) {
            $statements[] = "ALTER TABLE {$name} RENAME COLUMN " . $this->quote($from) . ' TO ' . $this->quote($to);
        }
        foreach ($table->dropped_columns() as $column) {
            $statements[] = "ALTER TABLE {$name} DROP COLUMN " . $this->quote($column);
        }

        $added = [];
        $changes = [];
        foreach ($table->columns() as $column) {
            if ($table->is_auto_increment($column->name)) {
                throw new \LogicException('Var olan tabloya id() eklenemez veya değiştirilemez.');
            }
            if ($column->is_change()) {
                $changes[] = [$column, self::stored_name($table, $column->name)];

                continue;
            }
            $added[] = $this->add_column($table, $column);
        }

        if ($changes !== []) {
            array_push($statements, ...$this->change_columns($table, $changes));
        }

        $keys = $table->foreign_keys() === [] ? [] : $this->add_foreign_keys($table, $table->foreign_keys());

        return [...$statements, ...$added, ...$this->create_indexes($table), ...$keys];
    }

    /**
     * @param list<string> $names
     * @return list<string|\Closure(): void>
     */
    protected function drop_foreign_keys(TableBlueprint $table, array $names): array
    {
        return array_map(
            fn (string $name): string => 'ALTER TABLE ' . $this->quote($table->table) . ' DROP CONSTRAINT ' . $this->quote($name),
            $names
        );
    }

    /**
     * @param list<array{columns: list<string>, on: string, references: list<string>, name: string, on_delete: ?string, on_update: ?string}> $keys
     * @return list<string|\Closure(): void>
     */
    protected function add_foreign_keys(TableBlueprint $table, array $keys): array
    {
        return array_map(
            fn (array $key): string => 'ALTER TABLE ' . $this->quote($table->table) . ' ADD ' . $this->foreign_clause($key),
            $keys
        );
    }

    /** @param array{columns: list<string>, on: string, references: list<string>, name: string, on_delete: ?string, on_update: ?string} $key */
    protected function foreign_clause(array $key): string
    {
        return 'CONSTRAINT ' . $this->quote($key['name'])
            . ' FOREIGN KEY (' . $this->column_list($key['columns']) . ')'
            . ' REFERENCES ' . $this->quote($key['on']) . ' (' . $this->column_list($key['references']) . ')'
            . ($key['on_delete'] === null ? '' : ' ON DELETE ' . $key['on_delete'])
            . ($key['on_update'] === null ? '' : ' ON UPDATE ' . $key['on_update']);
    }

    private static function stored_name(TableBlueprint $table, string $name): string
    {
        foreach (array_reverse($table->renamed_columns()) as [$from, $to]) {
            if (strcasecmp($to, $name) === 0) {
                $name = $from;
            }
        }

        return $name;
    }

    protected function add_column(TableBlueprint $table, ColumnDefinition $column): string
    {
        if (! $column->is_nullable() && (! $column->has_default() || $column->get_default() === null)) {
            throw new \InvalidArgumentException(
                "Eklenen NOT NULL kolon varsayılan değer ister (ya da nullable() kullanın): {$column->name}"
            );
        }

        return 'ALTER TABLE ' . $this->quote($table->table) . ' ADD COLUMN ' . $this->column_sql($table, $column);
    }

    protected function column_sql(TableBlueprint $table, ColumnDefinition $column): string
    {
        $default = $this->default_clause($column);

        return $this->quote($column->name) . ' ' . $this->type($table, $column)
            . ($column->is_nullable() ? ' NULL' : ' NOT NULL')
            . ($default === null ? '' : " DEFAULT {$default}");
    }

    /** @return string|null DEFAULT'tan sonraki ifade; varsayılan yoksa null */
    protected function default_clause(ColumnDefinition $column): ?string
    {
        if (! $column->has_default()) {
            return null;
        }
        $value = $column->get_default();
        if ($value === null) {
            if (! $column->is_nullable()) {
                throw new \InvalidArgumentException("NOT NULL kolonun varsayılanı null olamaz: {$column->name}");
            }

            return 'NULL';
        }
        if (self::is_expression($column, $value)) {
            return $this->expression_default($column->type, strtoupper((string) $value));
        }

        return match (true) {
            is_bool($value) => $this->boolean_literal($value),
            is_int($value), is_float($value) => (string) $value,
            default => $this->string_literal((string) $value),
        };
    }

    /** CURRENT_* yalnızca tarih/saat kolonlarında ifadedir; diğer kolonlarda sabit metindir */
    protected static function is_expression(ColumnDefinition $column, mixed $value): bool
    {
        return in_array($column->type, ['date', 'datetime', 'time'], true)
            && is_string($value)
            && preg_match('/^CURRENT_(TIMESTAMP|DATE|TIME)$/iD', $value) === 1;
    }

    protected function expression_default(string $type, string $expression): string
    {
        return $expression;
    }

    protected function boolean_literal(bool $value): string
    {
        return $value ? '1' : '0';
    }

    protected function string_literal(string $value): string
    {
        $quoted = $this->pdo()->quote($value);
        if ($quoted === false) {
            throw new \InvalidArgumentException('Varsayılan değer tırnaklanamadı.');
        }

        return $quoted;
    }

    protected function pdo(): PDO
    {
        $this->db->ensure_connection();

        return $this->db->get_pdo() ?? throw new \RuntimeException('Veritabanı bağlantısı yok.');
    }

    protected function table_options(): string
    {
        return '';
    }

    protected function drop_index(string $quoted_table, string $index): string
    {
        return 'DROP INDEX ' . $this->quote($index);
    }

    protected function quote(string $identifier): string
    {
        return $this->db->quote_identifier($identifier);
    }

    /** @param list<string> $columns */
    protected function column_list(array $columns): string
    {
        return implode(', ', array_map($this->quote(...), $columns));
    }

    /** @return list<string> */
    private function create_indexes(TableBlueprint $table): array
    {
        return array_map(
            fn (array $index): string => 'CREATE ' . ($index['unique'] ? 'UNIQUE ' : '') . 'INDEX ' . $this->quote($index['name'])
                . ' ON ' . $this->quote($table->table) . ' (' . $this->column_list($index['columns']) . ')',
            $table->indexes()
        );
    }

    /** @param list<string> $columns */
    private function assert_known_columns(TableBlueprint $table, array $columns): void
    {
        foreach ($columns as $column) {
            if (! isset($table->columns()[strtolower($column)])) {
                throw new \InvalidArgumentException("Tanımlanmamış kolon: {$table->table}.{$column}");
            }
        }
    }
}
