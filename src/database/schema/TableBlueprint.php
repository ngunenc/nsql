<?php

namespace nsql\database\schema;

/**
 * SchemaBuilder::create() ve table() içinde doldurulan tablo tarifi.
 *
 * Kolon metodları TableDefinition ile aynıdır (SchemaValidator tanımlarıyla aynı yazım); indeks,
 * foreign key ve ALTER işlemleri buraya eklenir.
 */
final class TableBlueprint
{
    private const NAME = '/^[A-Za-z_][A-Za-z0-9_]{0,62}$/D';
    private const ACTIONS = ['cascade', 'restrict', 'set null', 'no action'];

    private TableDefinition $definition;

    /** @var list<string> otomatik artan birincil anahtar kolonları */
    private array $auto_increment = [];

    /** @var list<string> BIGINT olacak tam sayı kolonları */
    private array $big = [];

    /** @var list<string> */
    private array $primary = [];

    /** @var list<array{unique: bool, columns: list<string>, name: string}> */
    private array $indexes = [];

    /** @var list<array{columns: list<string>, on: string, references: list<string>, name: string, on_delete: ?string, on_update: ?string}> */
    private array $foreign_keys = [];

    /** @var list<string> silinecek indeks adları */
    private array $dropped_indexes = [];

    /** @var list<string> */
    private array $dropped_foreign_keys = [];

    /** @var list<string> */
    private array $dropped_columns = [];

    /** @var list<array{string, string}> */
    private array $renamed_columns = [];

    public function __construct(public readonly string $table)
    {
        self::assert_name($table);
        $this->definition = new TableDefinition($table);
    }

    /** Otomatik artan BIGINT birincil anahtar */
    public function id(string $name = 'id'): ColumnDefinition
    {
        $column = $this->definition->integer($name);
        $this->auto_increment[] = $name;
        $this->big[] = $name;

        return $column;
    }

    /** id() ile aynı tipte (BIGINT) yabancı anahtar kolonu; kısıt için ayrıca foreign() çağırın */
    public function foreign_id(string $name): ColumnDefinition
    {
        $column = $this->definition->integer($name);
        $this->big[] = $name;

        return $column;
    }

    public function integer(string $name): ColumnDefinition
    {
        return $this->definition->integer($name);
    }

    /** @param int|null $length null = 255 */
    public function string(string $name, ?int $length = null): ColumnDefinition
    {
        return $this->definition->string($name, $length);
    }

    public function text(string $name): ColumnDefinition
    {
        return $this->definition->text($name);
    }

    public function boolean(string $name): ColumnDefinition
    {
        return $this->definition->boolean($name);
    }

    /** @param int|null $precision null = (10,2) */
    public function decimal(string $name, ?int $precision = null, ?int $scale = null): ColumnDefinition
    {
        return $this->definition->decimal($name, $precision, $scale);
    }

    public function float(string $name): ColumnDefinition
    {
        return $this->definition->float($name);
    }

    public function date(string $name): ColumnDefinition
    {
        return $this->definition->date($name);
    }

    public function datetime(string $name): ColumnDefinition
    {
        return $this->definition->datetime($name);
    }

    public function time(string $name): ColumnDefinition
    {
        return $this->definition->time($name);
    }

    public function json(string $name): ColumnDefinition
    {
        return $this->definition->json($name);
    }

    public function binary(string $name): ColumnDefinition
    {
        return $this->definition->binary($name);
    }

    /** @param string|list<string> $columns Yalnızca create() içinde */
    public function primary(string|array $columns): void
    {
        $this->primary = self::names($columns);
    }

    /** @param string|list<string> $columns */
    public function unique(string|array $columns, ?string $name = null): void
    {
        $this->add_index(true, $columns, $name);
    }

    /** @param string|list<string> $columns */
    public function index(string|array $columns, ?string $name = null): void
    {
        $this->add_index(false, $columns, $name);
    }

    /**
     * table() içinde var olan tabloya eklenir; mevcut satırlar kurala uymuyorsa işlem hata verir.
     *
     * @param string|list<string> $columns
     * @param string|list<string> $references
     * @param string|null $on_delete cascade, restrict, set null, no action
     */
    public function foreign(
        string|array $columns,
        string $on,
        string|array $references = 'id',
        ?string $on_delete = null,
        ?string $on_update = null,
        ?string $name = null
    ): void {
        $columns = self::names($columns);
        $references = self::names($references);
        self::assert_name($on);
        if (count($columns) !== count($references)) {
            throw new \InvalidArgumentException('foreign(): kolon ve referans sayısı eşit olmalıdır.');
        }
        foreach ([$on_delete, $on_update] as $action) {
            if ($action !== null && ! in_array(strtolower($action), self::ACTIONS, true)) {
                throw new \InvalidArgumentException("foreign(): bilinmeyen eylem: {$action}");
            }
        }

        $this->foreign_keys[] = [
            'columns' => $columns,
            'on' => $on,
            'references' => $references,
            'name' => $this->constraint_name($columns, 'foreign', $name),
            'on_delete' => $on_delete === null ? null : strtoupper($on_delete),
            'on_update' => $on_update === null ? null : strtoupper($on_update),
        ];
    }

    /** @param string|list<string> $columns foreign() çağrısında verilen kolonlar */
    public function drop_foreign(string|array $columns): void
    {
        $this->drop_foreign_named($this->constraint_name(self::names($columns), 'foreign', null));
    }

    /** Elle adlandırılmış ya da tablo yeniden adlandırılmadan önce oluşturulmuş yabancı anahtarlar için */
    public function drop_foreign_named(string $name): void
    {
        self::assert_name($name);
        $this->dropped_foreign_keys[] = $name;
    }

    /** @return list<string> */
    public function dropped_foreign_keys(): array
    {
        return $this->dropped_foreign_keys;
    }

    /** @param string|list<string> $columns index() çağrısında verilen kolonlar */
    public function drop_index(string|array $columns): void
    {
        $this->drop_index_named($this->constraint_name(self::names($columns), 'index', null));
    }

    /** @param string|list<string> $columns unique() çağrısında verilen kolonlar */
    public function drop_unique(string|array $columns): void
    {
        $this->drop_index_named($this->constraint_name(self::names($columns), 'unique', null));
    }

    /** Elle adlandırılmış ya da tablo yeniden adlandırılmadan önce oluşturulmuş indeksler için */
    public function drop_index_named(string $name): void
    {
        self::assert_name($name);
        $this->dropped_indexes[] = $name;
    }

    public function drop_column(string ...$names): void
    {
        array_push($this->dropped_columns, ...self::names(array_values($names)));
    }

    public function rename_column(string $from, string $to): void
    {
        self::assert_name($from);
        self::assert_name($to);
        $this->renamed_columns[] = [$from, $to];
    }

    /** @return array<string, ColumnDefinition> */
    public function columns(): array
    {
        return $this->definition->columns();
    }

    public function is_auto_increment(string $column): bool
    {
        return in_array($column, $this->auto_increment, true);
    }

    public function is_big(string $column): bool
    {
        return in_array($column, $this->big, true);
    }

    /** @return list<string> */
    public function primary_columns(): array
    {
        return $this->primary;
    }

    /** @return list<array{unique: bool, columns: list<string>, name: string}> */
    public function indexes(): array
    {
        return $this->indexes;
    }

    /** @return list<array{columns: list<string>, on: string, references: list<string>, name: string, on_delete: ?string, on_update: ?string}> */
    public function foreign_keys(): array
    {
        return $this->foreign_keys;
    }

    /** @return list<string> */
    public function dropped_indexes(): array
    {
        return $this->dropped_indexes;
    }

    /** @return list<string> */
    public function dropped_columns(): array
    {
        return $this->dropped_columns;
    }

    /** @return list<array{string, string}> */
    public function renamed_columns(): array
    {
        return $this->renamed_columns;
    }

    public static function assert_name(string $name): void
    {
        if (! preg_match(self::NAME, $name)) {
            throw new \InvalidArgumentException('Geçersiz tanımlayıcı: ' . substr($name, 0, 64));
        }
    }

    /**
     * @param string|array<string> $columns
     * @return list<string>
     */
    private static function names(string|array $columns): array
    {
        $columns = array_values((array) $columns);
        if ($columns === []) {
            throw new \InvalidArgumentException('En az bir kolon adı gerekir.');
        }
        foreach ($columns as $column) {
            self::assert_name($column);
        }

        return $columns;
    }

    /** @param string|list<string> $columns */
    private function add_index(bool $unique, string|array $columns, ?string $name): void
    {
        $columns = self::names($columns);
        $this->indexes[] = [
            'unique' => $unique,
            'columns' => $columns,
            'name' => $this->constraint_name($columns, $unique ? 'unique' : 'index', $name),
        ];
    }

    /**
     * `tablo_kolonlar_tür`; 63 karakteri (PostgreSQL sınırı) aşarsa kısaltılıp hash eklenir.
     *
     * @param list<string> $columns
     */
    private function constraint_name(array $columns, string $suffix, ?string $name): string
    {
        if ($name !== null) {
            self::assert_name($name);

            return $name;
        }
        $name = $this->table . '_' . implode('_', $columns) . '_' . $suffix;

        return strlen($name) <= 63 ? $name : substr($name, 0, 54) . '_' . substr(sha1($name), 0, 8);
    }
}
