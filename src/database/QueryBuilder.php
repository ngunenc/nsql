<?php

namespace nsql\database;

/**
 * Akıcı SELECT sorgu oluşturucu.
 *
 * Kolon/tablo argümanları yalnızca şu biçimleri kabul eder ve driver'a göre quote edilir:
 * `kolon`, `tablo.kolon`, `tablo.*`, `*`, tamsayı (yalnızca select), izinli aggregate
 * (`COUNT(*)`, `SUM(kolon)`, `COUNT(DISTINCT kolon)` …) ve select'te `ifade AS takma_ad`.
 *
 * Serbest SQL ifadeleri için *_raw() metodlarını kullanın; raw içerik doğrulanmaz ve
 * kullanıcı girdisi içermemelidir. JOIN closure'ının döndürdüğü koşul da raw kabul edilir.
 *
 * Sorgu parçaları eklendikleri anda doğrulanır ama placeholder'lar yalnızca compile()
 * sırasında, SQL'deki sırayla konumsal `?` olarak üretilir (v2.6.0; önceden `:__p0` …);
 * subquery, UNION ve raw binding'ler (`:ad`) de `?`'e çevrilir. PDO isimli placeholder'ları
 * ifade başına karesel maliyetle eşlediğinden büyük IN listeleri ve toplu yazmalar böyle doğrusal kalır.
 * compile() yan etkisizdir.
 */
class QueryBuilder
{
    private const AGGREGATES = 'COUNT|SUM|AVG|MIN|MAX|GROUP_CONCAT';

    private Nsql $db;

    /** @var list<string|array> Sorgu parçası: SQL metni, değer, subquery veya raw */
    private array $table = [];
    /** @var list<list<string|array>> */
    private array $columns = [['*']];
    /** @var list<list<string|array>> */
    private array $where = [];
    /** @var list<'AND'|'OR'> where[] ile aynı indeks; ilk eleman yok sayılır */
    private array $where_bools = [];
    /** @var 'AND'|'OR' */
    private string $next_where_bool = 'AND';
    /**
     * Kullanıcı koşullarından bağımsız, her zaman AND ile bağlanan koşullar (soft delete, chunk
     * imleci, ilişki anahtarı). Kullanıcının OR koşulları bunları devre dışı bırakamaz.
     *
     * @var list<list<string|array>>
     */
    private array $constraints = [];
    /** table() ile verilen düz tablo adı (yazma işlemleri için); subquery FROM'da null */
    private ?string $table_name = null;
    /** @var list<string> */
    private array $group_by = [];
    /** @var list<list<string|array>> */
    private array $having = [];
    /** @var list<string> */
    private array $order_by = [];
    private ?int $limit = null;
    private int $offset = 0;
    /** @var list<array{type: string, table: list<string|array>, condition: ?string}> */
    private array $joins = [];
    /** @var list<array{builder: QueryBuilder, all: bool}> */
    private array $unions = [];
    private bool $allow_empty_string;
    /** table() ile verilen tablo takma adı (`users AS u`) */
    private ?string $table_alias = null;
    private bool $distinct = false;
    /** @var 'update'|'share'|null Satır kilidi */
    private ?string $lock = null;

    public function __construct(Nsql $db)
    {
        $this->db = $db;
        $this->allow_empty_string = (bool) Config::get('query_builder_allow_empty_string', true);
    }

    /**
     * Boş string ('') değerlerin koşullarda kullanılmasına izin verir veya engeller.
     * Varsayılan: QUERY_BUILDER_ALLOW_EMPTY_STRING (true).
     */
    public function allow_empty_strings(bool $allow = true): self
    {
        $this->allow_empty_string = $allow;

        return $this;
    }

    /**
     * Tabloyu belirler
     *
     * @param string $table Tablo adı (`tablo`, `şema.tablo`), takma adla `tablo AS t` veya `tablo t`
     */
    public function table(string $table): self
    {
        [$name, $alias] = $this->split_alias($table);
        $this->table = [$this->compile_table_reference($table)];
        $this->table_name = $name;
        $this->table_alias = $alias;

        return $this;
    }

    /**
     * `ad`, `ad AS takma_ad` veya `ad takma_ad` → [ad, takma_ad|null].
     *
     * @return array{0: string, 1: string|null}
     */
    private function split_alias(string $reference): array
    {
        if (preg_match('/^\s*(\S+)\s+(?:AS\s+)?(\S+)\s*$/i', $reference, $m)) {
            return [$m[1], $this->unquote($m[2])];
        }

        return [trim($reference), null];
    }

    /**
     * Tablo referansını (isteğe bağlı takma adla) doğrular ve quote eder.
     */
    private function compile_table_reference(string $reference): string
    {
        [$name, $alias] = $this->split_alias($reference);
        $compiled = $this->compile_reference($name);
        if ($alias === null) {
            return $compiled;
        }

        try {
            return $compiled . ' AS ' . $this->db->quote_identifier($alias);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException('Geçersiz tablo takma adı: ' . $this->excerpt($reference), 0, $e);
        }
    }

    /**
     * FROM clause
     *
     * @param string|QueryBuilder $table Tablo adı veya subquery builder
     * @param string|null $alias Alias adı (subquery kullanılıyorsa zorunlu)
     */
    public function from($table, ?string $alias = null): self
    {
        if ($table instanceof QueryBuilder) {
            if ($alias === null) {
                throw new \InvalidArgumentException('FROM subquery için alias zorunludur.');
            }

            $this->table = $this->subquery_part($table, $alias);
            $this->table_name = null;
            $this->table_alias = null;

            return $this;
        }

        return $this->table($table);
    }

    /**
     * Seçilecek sütunları belirler
     *
     * @param string|QueryBuilder ...$columns Sütunlar (`ifade AS takma_ad` desteklenir) veya subquery builder
     */
    public function select(...$columns): self
    {
        $this->columns = [];
        foreach ($columns as $column) {
            $this->columns[] = match (true) {
                $column instanceof QueryBuilder => $this->subquery_part($column),
                $column instanceof RawExpression => [$this->raw_part($column->sql, $column->bindings)],
                default => [$this->compile_column((string) $column, true)],
            };
        }

        return $this;
    }

    /**
     * Doğrulanmadan SELECT listesine eklenen ifade. Kullanıcı girdisi içermemelidir.
     */
    public function select_raw(string $expression): self
    {
        if ($this->columns === [['*']]) {
            $this->columns = [];
        }
        $this->columns[] = [$expression];

        return $this;
    }

    /**
     * WHERE koşulu ekler. Callable verilirse parantezli koşul grubu oluşturur.
     *
     * @param string|callable(self): mixed $column Sütun adı veya grup callable'ı
     * @param string|null $operator Operatör (=, >, <, etc.)
     * @param mixed $value Değer veya subquery builder
     */
    public function where(string|callable $column, ?string $operator = null, $value = null): self
    {
        if (! is_string($column)) {
            return $this->where_group($column);
        }
        if ($operator === null) {
            throw new \InvalidArgumentException('where() için operatör gerekli.');
        }

        $this->add_where($this->condition_part($column, $operator, $value));

        return $this;
    }

    /**
     * OR ile bağlanan WHERE koşulu. Callable verilirse parantezli grup oluşturur.
     */
    public function or_where(string|callable $column, ?string $operator = null, mixed $value = null): self
    {
        return $this->with_or(fn () => $this->where($column, $operator, $value));
    }

    public function or_where_in(string $column, array $values): self
    {
        return $this->with_or(fn () => $this->where_in($column, $values));
    }

    public function or_where_null(string $column): self
    {
        return $this->with_or(fn () => $this->where_null($column));
    }

    /**
     * Kullanıcı girdisiyle güvenli LIKE araması: `%`, `_` ve kaçış karakteri kaçırılır, yani girdi
     * joker karakter olarak yorumlanmaz (`where('ad', 'LIKE', "%$q%")` ile `%`/`_` gönderen kullanıcı
     * her şeyle eşleşir veya pahalı tarama yaptırır). Büyük/küçük harf duyarlılığı kolonun
     * collation'ına bağlıdır (PostgreSQL'de duyarlı).
     *
     * @param 'contains'|'starts'|'ends'|'exact' $mode
     */
    public function where_like(string $column, string|int|float $value, string $mode = 'contains'): self
    {
        $this->add_where($this->like_part($column, (string) $value, $mode, false));

        return $this;
    }

    /**
     * @param 'contains'|'starts'|'ends'|'exact' $mode
     */
    public function or_where_like(string $column, string|int|float $value, string $mode = 'contains'): self
    {
        return $this->with_or(fn () => $this->where_like($column, $value, $mode));
    }

    /**
     * @param 'contains'|'starts'|'ends'|'exact' $mode
     */
    public function where_not_like(string $column, string|int|float $value, string $mode = 'contains'): self
    {
        $this->add_where($this->like_part($column, (string) $value, $mode, true));

        return $this;
    }

    /**
     * @return list<string|array>
     */
    private function like_part(string $column, string $value, string $mode, bool $not): array
    {
        // `!` kaçış karakteri: `\` MySQL string literal'inde kendisi kaçış karakteridir, PostgreSQL'de
        // değildir; `ESCAPE '!'` üç sürücüde de aynı anlamdadır
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
        $pattern = match ($mode) {
            'contains' => '%' . $escaped . '%',
            'starts' => $escaped . '%',
            'ends' => '%' . $escaped,
            'exact' => $escaped,
            default => throw new \InvalidArgumentException("Geçersiz LIKE modu: {$mode} (contains, starts, ends, exact)"),
        };

        return [
            $this->compile_column($column) . ($not ? ' NOT LIKE ' : ' LIKE '),
            ['kind' => 'value', 'value' => $pattern, 'type' => \PDO::PARAM_STR],
            " ESCAPE '!'",
        ];
    }

    /**
     * WHERE kolon BETWEEN min AND max
     */
    public function where_between(string $column, mixed $min, mixed $max): self
    {
        return $this->between($column, $min, $max, false);
    }

    public function where_not_between(string $column, mixed $min, mixed $max): self
    {
        return $this->between($column, $min, $max, true);
    }

    public function or_where_between(string $column, mixed $min, mixed $max): self
    {
        return $this->with_or(fn () => $this->between($column, $min, $max, false));
    }

    /**
     * Koşul doğruysa $callback, değilse (varsa) $default çalıştırılır. Callable builder'ı ve koşulu alır.
     *
     * @param callable(self, mixed): mixed $callback
     * @param (callable(self, mixed): mixed)|null $default
     */
    public function when(mixed $condition, callable $callback, ?callable $default = null): self
    {
        if ($condition) {
            $callback($this, $condition);
        } elseif ($default !== null) {
            $default($this, $condition);
        }

        return $this;
    }

    /**
     * Doğrulanmadan SQL'e eklenen ifade: where() değeri, insert/update/upsert değeri veya select()
     * kolonu olarak kullanılabilir. Değerler için `:ad` placeholder'ı ve $bindings kullanın;
     * kullanıcı girdisini SQL metnine eklemeyin.
     *
     * @param array<string, mixed> $bindings
     */
    public static function raw(string $sql, array $bindings = []): RawExpression
    {
        return new RawExpression($sql, $bindings);
    }

    /**
     * $fn'in eklediği koşulları kısıt olarak ekler: derlenen sorguda `kısıtlar AND (kullanıcı
     * koşulları)` biçiminde, kullanıcının or_where() koşullarından etkilenmeden uygulanır.
     *
     * @internal ORM (soft delete, ilişki anahtarı) ve chunk() kullanır
     * @param callable(self): mixed $fn
     */
    public function constrain(callable $fn): self
    {
        $part = $this->group_part($fn);
        if ($part !== null) {
            $this->constraints[] = $part;
        }

        return $this;
    }

    /**
     * Parantezli WHERE grubu: $fn koşulları geçici bir builder'a ekler.
     */
    private function where_group(callable $fn): self
    {
        $part = $this->group_part($fn);
        if ($part !== null) {
            $this->add_where($part);
        }

        return $this;
    }

    /**
     * $fn'in geçici builder'a eklediği koşulları parantezli tek parçaya çevirir (koşul yoksa null).
     *
     * @return list<string|array>|null
     */
    private function group_part(callable $fn): ?array
    {
        $group = new self($this->db);
        $group->allow_empty_string = $this->allow_empty_string;
        $fn($group);

        $conditions = $group->where_conditions();
        if ($conditions === []) {
            return null;
        }

        $part = ['('];
        foreach ($conditions as $i => [$bool, $condition]) {
            if ($i > 0) {
                $part[] = ' ' . $bool . ' ';
            }
            array_push($part, ...$condition);
        }
        $part[] = ')';

        return $part;
    }

    /**
     * Derlenecek WHERE koşulları: kısıtlar AND ile, ardından kullanıcı koşulları. Kısıt varken
     * OR içeren kullanıcı koşulları parantezlenir; böylece `a OR b` kısıtı atlatamaz.
     *
     * @return list<array{0: 'AND'|'OR', 1: list<string|array>}>
     */
    private function where_conditions(): array
    {
        $conditions = [];
        foreach ($this->constraints as $constraint) {
            $conditions[] = ['AND', $constraint];
        }

        $user = $this->where;
        if ($conditions !== [] && in_array('OR', array_slice($this->where_bools, 1), true)) {
            $grouped = ['('];
            foreach ($user as $i => $condition) {
                if ($i > 0) {
                    $grouped[] = ' ' . $this->where_bools[$i] . ' ';
                }
                array_push($grouped, ...$condition);
            }
            $grouped[] = ')';
            $conditions[] = ['AND', $grouped];

            return $conditions;
        }

        foreach ($user as $i => $condition) {
            $conditions[] = [$i === 0 ? 'AND' : $this->where_bools[$i], $condition];
        }

        return $conditions;
    }

    private function between(string $column, mixed $min, mixed $max, bool $not): self
    {
        $this->add_where([
            $this->compile_column($column) . ($not ? ' NOT BETWEEN ' : ' BETWEEN '),
            $this->value_part($column, $min),
            ' AND ',
            $this->value_part($column, $max),
        ]);

        return $this;
    }

    private function with_or(callable $fn): self
    {
        $this->next_where_bool = 'OR';
        try {
            $fn();
        } finally {
            $this->next_where_bool = 'AND';
        }

        return $this;
    }

    /**
     * @param list<string|array> $part
     */
    private function add_where(array $part): void
    {
        $this->where[] = $part;
        $this->where_bools[] = $this->next_where_bool;
    }

    /**
     * Doğrulanmadan eklenen WHERE koşulu. Değerler için `:ad` placeholder'ı ve $bindings kullanın.
     *
     * @param array<string, mixed> $bindings ['ad' => değer]
     */
    public function where_raw(string $condition, array $bindings = []): self
    {
        $this->add_where(['(', $this->raw_part($condition, $bindings), ')']);

        return $this;
    }

    /**
     * WHERE kolon IN (...) ekler. Boş dizi hiçbir satırla eşleşmez (`1 = 0`).
     *
     * @param array<int|string, mixed> $values
     */
    public function where_in(string $column, array $values): self
    {
        $this->add_where($this->in_part($this->compile_column($column), $values, false));

        return $this;
    }

    /**
     * WHERE kolon NOT IN (...) ekler. Boş dizi tüm satırlarla eşleşir (`1 = 1`).
     *
     * @param array<int|string, mixed> $values
     */
    public function where_not_in(string $column, array $values): self
    {
        $this->add_where($this->in_part($this->compile_column($column), $values, true));

        return $this;
    }

    public function where_null(string $column): self
    {
        $this->add_where([$this->compile_column($column) . ' IS NULL']);

        return $this;
    }

    public function where_not_null(string $column): self
    {
        $this->add_where([$this->compile_column($column) . ' IS NOT NULL']);

        return $this;
    }

    public function or_where_not_in(string $column, array $values): self
    {
        return $this->with_or(fn () => $this->where_not_in($column, $values));
    }

    public function or_where_not_null(string $column): self
    {
        return $this->with_or(fn () => $this->where_not_null($column));
    }

    /**
     * İki kolonu karşılaştırır: `where_column('orders.total', '>', 'orders.paid')`.
     * Operatör verilmezse `=`; ikinci argüman kolon adı olarak doğrulanır (değer bağlanmaz).
     */
    public function where_column(string $first, string $operator, ?string $second = null): self
    {
        if ($second === null) {
            [$operator, $second] = ['=', $operator];
        }

        $this->validate_operator($operator);
        $op = strtoupper(trim($operator));
        if (in_array($op, ['IN', 'NOT IN', 'IS', 'IS NOT', 'LIKE', 'NOT LIKE'], true)) {
            throw new \InvalidArgumentException("where_column() için karşılaştırma operatörü gerekli: {$operator}");
        }

        $this->add_where([$this->compile_column($first) . " {$op} " . $this->compile_column($second)]);

        return $this;
    }

    public function or_where_column(string $first, string $operator, ?string $second = null): self
    {
        return $this->with_or(fn () => $this->where_column($first, $operator, $second));
    }

    /**
     * SELECT DISTINCT
     */
    public function distinct(bool $distinct = true): self
    {
        $this->distinct = $distinct;

        return $this;
    }

    /**
     * Seçilen satırları güncelleme için kilitler (`FOR UPDATE`). Transaction içinde kullanın.
     * SQLite satır kilidi desteklemez; orada yok sayılır (yazma kilidi tüm veritabanı içindir).
     */
    public function lock_for_update(): self
    {
        $this->lock = 'update';

        return $this;
    }

    /**
     * Paylaşımlı okuma kilidi: MySQL/MariaDB `LOCK IN SHARE MODE`, PostgreSQL `FOR SHARE`, SQLite yok sayılır.
     */
    public function shared_lock(): self
    {
        $this->lock = 'share';

        return $this;
    }

    private function compile_lock(): string
    {
        if ($this->lock === null) {
            return '';
        }

        return match ($this->db->get_driver_name()) {
            'sqlite' => '',
            'mysql' => $this->lock === 'update' ? ' FOR UPDATE' : ' LOCK IN SHARE MODE',
            default => $this->lock === 'update' ? ' FOR UPDATE' : ' FOR SHARE',
        };
    }

    /**
     * WHERE IN subquery ekler
     */
    public function where_in_subquery(string $column, QueryBuilder $subquery, bool $not = false): self
    {
        $operator = $not ? 'NOT IN' : 'IN';
        $this->add_where([$this->compile_column($column) . " $operator ", ...$this->subquery_part($subquery)]);

        return $this;
    }

    /**
     * WHERE EXISTS subquery ekler
     */
    public function where_exists(QueryBuilder $subquery, bool $not = false): self
    {
        $operator = $not ? 'NOT EXISTS' : 'EXISTS';
        $this->add_where(["$operator ", ...$this->subquery_part($subquery)]);

        return $this;
    }

    /**
     * WHERE NOT EXISTS subquery ekler (convenience method)
     */
    public function where_not_exists(QueryBuilder $subquery): self
    {
        return $this->where_exists($subquery, true);
    }

    /**
     * Sıralama ekler
     *
     * @param string $column Sütun adı, select takma adı veya aggregate
     * @param string $direction Sıralama yönü (ASC/DESC)
     */
    public function order_by(string $column, string $direction = 'ASC'): self
    {
        $this->order_by[] = $this->compile_column($column) . ' ' . $this->normalize_direction($direction);

        return $this;
    }

    /**
     * Doğrulanmadan eklenen ORDER BY ifadesi (ör. `FIELD(status, 'a', 'b')`). Kullanıcı girdisi içermemelidir.
     */
    public function order_by_raw(string $expression): self
    {
        $this->order_by[] = $expression;

        return $this;
    }

    /**
     * GROUP BY ekler
     */
    public function group_by(string ...$columns): self
    {
        foreach ($columns as $column) {
            $this->group_by[] = $this->compile_column($column);
        }

        return $this;
    }

    /**
     * Doğrulanmadan eklenen GROUP BY ifadesi. Kullanıcı girdisi içermemelidir.
     */
    public function group_by_raw(string $expression): self
    {
        $this->group_by[] = $expression;

        return $this;
    }

    /**
     * HAVING koşulu ekler (GROUP BY ile birlikte kullanılır)
     *
     * @param string $column Sütun adı veya aggregate (örn: COUNT(*))
     * @param mixed $value Değer veya subquery builder
     */
    public function having(string $column, string $operator, $value): self
    {
        $this->having[] = $this->condition_part($column, $operator, $value);

        return $this;
    }

    /**
     * Doğrulanmadan eklenen HAVING koşulu. Değerler için `:ad` placeholder'ı ve $bindings kullanın.
     *
     * @param array<string, mixed> $bindings ['ad' => değer]
     */
    public function having_raw(string $condition, array $bindings = []): self
    {
        $this->having[] = ['(', $this->raw_part($condition, $bindings), ')'];

        return $this;
    }

    /**
     * Limit belirler
     */
    public function limit(int $limit): self
    {
        if ($limit < 0) {
            throw new \InvalidArgumentException('Limit değeri negatif olamaz.');
        }
        $this->limit = $limit;

        return $this;
    }

    /**
     * Offset belirler (LIMIT ile birlikte kullanılır)
     */
    public function offset(int $offset): self
    {
        if ($offset < 0) {
            throw new \InvalidArgumentException('Offset değeri negatif olamaz.');
        }
        $this->offset = $offset;

        return $this;
    }

    /**
     * JOIN ekler
     *
     * @param string|QueryBuilder $table Katılım yapılacak tablo veya subquery builder
     * @param string|callable $first Birinci sütun veya closure (raw ON koşulu döndürür). Closure'ın
     *        döndürdüğü metin SQL'e olduğu gibi eklenir, bağlanmaz ve kaçışlanmaz: kullanıcı girdisi
     *        içermemelidir (değer karşılaştırması için join() sonrasında where() kullanın).
     * @param string|null $operator Operatör (closure kullanılıyorsa null)
     * @param string|null $second İkinci sütun (closure kullanılıyorsa null)
     * @param string $type Join tipi (INNER, LEFT, RIGHT, FULL, CROSS, LEFT OUTER, RIGHT OUTER, FULL OUTER)
     * @param string|null $alias Alias adı (subquery kullanılıyorsa zorunlu)
     */
    public function join($table, $first, ?string $operator = null, ?string $second = null, string $type = 'INNER', ?string $alias = null): self
    {
        if ($table instanceof QueryBuilder) {
            if ($alias === null) {
                throw new \InvalidArgumentException('JOIN subquery için alias zorunludur.');
            }

            $table_part = $this->subquery_part($table, $alias);
        } else {
            $table_part = [$this->compile_table_reference($table)];
        }

        $this->validate_join_type($type);
        $this->assert_join_supported($type);

        if (! is_string($first) && is_callable($first)) {
            $condition = call_user_func($first, $this);
            if (! is_string($condition)) {
                throw new \InvalidArgumentException('JOIN closure bir string döndürmelidir.');
            }
            $this->joins[] = ['type' => $type, 'table' => $table_part, 'condition' => $condition];

            return $this;
        }

        if ($operator === null || $second === null) {
            throw new \InvalidArgumentException('JOIN için operator ve second parametreleri gereklidir (closure kullanmıyorsanız).');
        }

        $this->validate_operator($operator);
        // İki kolon karşılaştırılır: where_column() ile aynı operatör kümesi
        if (in_array(strtoupper(trim($operator)), ['IN', 'NOT IN', 'IS', 'IS NOT', 'LIKE', 'NOT LIKE'], true)) {
            throw new \InvalidArgumentException("join() için karşılaştırma operatörü gerekli: {$operator}");
        }

        $this->joins[] = [
            'type' => $type,
            'table' => $table_part,
            'condition' => $this->compile_reference($first) . " $operator " . $this->compile_reference($second),
        ];

        return $this;
    }

    public function left_join(string $table, string|callable $first, ?string $operator = null, ?string $second = null): self
    {
        return $this->join($table, $first, $operator, $second, 'LEFT');
    }

    public function right_join(string $table, string|callable $first, ?string $operator = null, ?string $second = null): self
    {
        return $this->join($table, $first, $operator, $second, 'RIGHT');
    }

    public function full_join(string $table, string|callable $first, ?string $operator = null, ?string $second = null): self
    {
        return $this->join($table, $first, $operator, $second, 'FULL');
    }

    public function inner_join(string $table, string|callable $first, ?string $operator = null, ?string $second = null): self
    {
        return $this->join($table, $first, $operator, $second, 'INNER');
    }

    /**
     * CROSS JOIN ekler
     */
    public function cross_join(string $table): self
    {
        $this->joins[] = [
            'type' => 'CROSS',
            'table' => [$this->compile_table_reference($table)],
            'condition' => null,
        ];

        return $this;
    }

    /**
     * UNION ekler (iki sorguyu birleştirir)
     *
     * @param bool $all UNION ALL kullanılacak mı?
     */
    public function union(QueryBuilder $builder, bool $all = false): self
    {
        $this->unions[] = [
            'builder' => $builder,
            'all' => $all,
        ];

        return $this;
    }

    /**
     * Sorguyu çalıştırır ve tüm sonuçları döndürür
     */
    public function get(): array
    {
        [$sql, $params] = $this->compile();

        return $this->db->get_results($sql, $params);
    }

    /**
     * Sorguyu çalıştırır ve ilk sonucu döndürür (builder'ın kendi LIMIT'ini değiştirmez)
     */
    public function first(): ?object
    {
        $single = clone $this;
        $single->limit = 1;
        [$sql, $params] = $single->compile();

        return $this->db->get_row($sql, $params);
    }

    /**
     * Satır sayısını döndürür. GROUP BY, UNION veya LIMIT/OFFSET varsa sorgu alt sorgu olarak sayılır.
     */
    public function count(string $column = '*'): int
    {
        return (int) ($this->aggregate('COUNT', $column) ?? 0);
    }

    /**
     * Kolonun toplamı; satır yoksa 0. group_by / union / limit / distinct kullanan sorguda
     * toplam, sorgunun sonuç kümesi üzerinden alınır (kolon select() listesinde olmalı).
     */
    public function sum(string $column): int|float
    {
        $value = $this->aggregate('SUM', $column) ?? 0;

        // MySQL SUM sonucunu metin (DECIMAL) döndürür
        if (! is_numeric($value)) {
            throw new \UnexpectedValueException('SUM sayısal olmayan bir değer döndürdü');
        }

        return $value + 0;
    }

    /**
     * Kolonun ortalaması; satır yoksa null.
     */
    public function avg(string $column): ?float
    {
        $value = $this->aggregate('AVG', $column);

        return $value === null ? null : (float) $value;
    }

    /**
     * Kolonun en küçük değeri (sürücünün döndürdüğü türde); satır yoksa null.
     */
    public function min(string $column): mixed
    {
        return $this->aggregate('MIN', $column);
    }

    /**
     * Kolonun en büyük değeri (sürücünün döndürdüğü türde); satır yoksa null.
     */
    public function max(string $column): mixed
    {
        return $this->aggregate('MAX', $column);
    }

    private function aggregate(string $function, string $column): mixed
    {
        $wrap = $this->group_by !== [] || $this->unions !== [] || $this->limit !== null || $this->offset > 0
            || $this->distinct;

        // Dış sorguda iç sorgunun tablo adı görünmez: yalnızca kolon adı kalır
        if ($wrap && $column !== '*') {
            $parts = explode('.', $column);
            $this->compile_reference($column);
            $column = end($parts);
        }

        $select = $function . '(' . ($column === '*' && $function === 'COUNT' ? '*' : $this->compile_reference($column))
            . ') AS ' . $this->db->quote_identifier('aggregate');

        if ($wrap) {
            $query = new self($this->db);
            $query->from(clone $this, 'nsql_aggregate');
        } else {
            $query = clone $this;
            $query->order_by = [];
        }
        $query->columns = [[$select]];
        $row = $query->first();

        return $row->aggregate ?? null;
    }

    /**
     * Koşullara uyan en az bir satır var mı?
     */
    public function exists(): bool
    {
        $one = [['1 AS ' . $this->db->quote_identifier('nsql_exists')]];

        if ($this->select_list_is_significant()) {
            $query = new self($this->db);
            $query->from(clone $this, 'nsql_exists_query');
        } else {
            $query = clone $this;
            $query->order_by = [];
        }
        $query->columns = $one;

        return $query->first() !== null;
    }

    /**
     * SELECT listesi değiştirilirse sorgunun anlamı bozulur mu? UNION dallarının kolon sayısı eşit kalmalı,
     * HAVING ise SELECT'teki takma adlara başvurabilir.
     */
    private function select_list_is_significant(): bool
    {
        return $this->unions !== []
            || ($this->having !== [] && ($this->columns !== [['*']] || $this->group_by === []));
    }

    /**
     * Tek kolonun değerlerini liste olarak döndürür; $key verilirse o kolon dizi anahtarı olur.
     *
     * @return array<int|string, mixed>
     */
    public function pluck(string $column, ?string $key = null): array
    {
        $query = clone $this;
        $keep_columns = $this->select_list_is_significant();
        if (! $keep_columns) {
            $key === null ? $query->select($column) : $query->select($column, $key);
        }

        $value_property = $this->result_property($column);
        $key_property = $key === null ? null : $this->result_property($key);

        $result = [];
        foreach ($query->get() as $row) {
            if ($keep_columns) {
                $this->require_result_property($row, $value_property);
                if ($key_property !== null) {
                    $this->require_result_property($row, $key_property);
                }
            }
            if ($key_property === null) {
                $result[] = $row->{$value_property} ?? null;
            } else {
                $result[(string) ($row->{$key_property} ?? '')] = $row->{$value_property} ?? null;
            }
        }

        return $result;
    }

    /**
     * İlk satırın tek kolon değerini döndürür (satır yoksa null).
     */
    public function value(string $column): mixed
    {
        $query = clone $this;
        $property = $this->result_property($column);

        if (! $this->select_list_is_significant()) {
            return $query->select($column)->first()->{$property} ?? null;
        }

        $row = $query->first();
        if ($row === null) {
            return null;
        }
        $this->require_result_property($row, $property);

        return $row->{$property};
    }

    private function require_result_property(object $row, string $property): void
    {
        if (! property_exists($row, $property)) {
            throw new \InvalidArgumentException(
                "UNION veya HAVING'li sorguda '{$property}' kolonu select() listesinde olmalıdır."
            );
        }
    }

    /**
     * Sayfalı sonuç.
     *
     * Kullanıcı girdisine karşı dayanıklıdır: per_page PAGINATE_MAX_PER_PAGE ile sınırlanır (0 = sınırsız),
     * son sayfadan sonraki (taşan dahil) sayfa numarası boş data döndürür.
     *
     * @return array{data: array<int, object>, total: int, per_page: int, current_page: int, last_page: int}
     */
    public function paginate(int $per_page = 15, int $page = 1): array
    {
        if ($per_page < 1 || $page < 1) {
            throw new \InvalidArgumentException('per_page ve page en az 1 olmalıdır.');
        }
        $max_per_page = (int) \nsql\database\Config::get('paginate_max_per_page', \nsql\database\Config::paginate_max_per_page);
        if ($max_per_page > 0) {
            $per_page = min($per_page, $max_per_page);
        }

        $total = $this->count();
        $last_page = max(1, (int) ceil($total / $per_page));
        // $page <= $last_page iken ($page - 1) * $per_page < $total: offset taşamaz
        $data = $total === 0 || $page > $last_page
            ? []
            : (clone $this)->limit($per_page)->offset(($page - 1) * $per_page)->get();

        return [
            'data' => $data,
            'total' => $total,
            'per_page' => $per_page,
            'current_page' => $page,
            'last_page' => $last_page,
        ];
    }

    /**
     * Sonuçları $column'a göre artan sırada (keyset) $size'lık parçalar halinde $callback'e verir.
     * Callback false döndürürse durur. OFFSET kullanılmadığından büyük tablolarda da sabit maliyetlidir
     * ve parçalar arasında eklenen/silinen satırlar kaymaya yol açmaz.
     *
     * @param callable(list<object>, int): mixed $callback Satırlar ve 1 tabanlı parça numarası
     * @param string $column Benzersiz ve sıralanabilir kolon (genellikle birincil anahtar)
     * @param string|null $alias Sonuç nesnesindeki kolon adı (varsayılan: $column'ın son parçası)
     * @return bool Tüm parçalar işlendiyse true, callback durdurduysa false
     */
    public function chunk(int $size, callable $callback, string $column = 'id', ?string $alias = null): bool
    {
        if ($size < 1) {
            throw new \InvalidArgumentException('chunk(): parça boyutu en az 1 olmalıdır.');
        }
        if ($this->order_by !== [] || $this->limit !== null || $this->offset > 0 || $this->unions !== []) {
            throw new \LogicException('chunk(): sıralama ve sayfalama kolon üzerinden yapılır; order_by, limit, offset ve union kullanmayın.');
        }

        $property = $alias ?? $this->result_property($column);
        $last = null;
        // Ayrı bayrak: imleç değeri "henüz yok" ile karıştırılmaz
        $has_cursor = false;
        for ($page = 1;; $page++) {
            $query = clone $this;
            if ($has_cursor) {
                // Kısıt: kullanıcının or_where() koşulları imleci atlatıp sonsuz döngü üretmez
                $query->constrain(fn (self $q) => $q->where($column, '>', $last));
            }
            $rows = array_values($query->order_by($column)->limit($size)->get());
            if ($rows === []) {
                return true;
            }

            $tail = $rows[count($rows) - 1];
            if (! property_exists($tail, $property)) {
                throw new \InvalidArgumentException("chunk(): sonuçta '{$property}' kolonu yok; select() listesine ekleyin.");
            }
            $more = count($rows) >= $size;
            if ($more && $tail->{$property} === null) {
                // NULL anahtarla imleç ilerlemez: aynı parça sonsuza dek dönerdi
                throw new \InvalidArgumentException("chunk(): '{$property}' kolonu NULL değer içeriyor; NULL olmayan benzersiz bir kolon kullanın.");
            }

            if ($callback($rows, $page) === false) {
                return false;
            }
            if (! $more) {
                return true;
            }
            $last = $tail->{$property};
            $has_cursor = true;
        }
    }

    /**
     * Tek satır ekler, eklenen kaydın ID'sini döndürür. Hata → QueryException.
     *
     * PostgreSQL'de id `INSERT ... RETURNING *` ile `$primary_key` kolonundan okunur (trigger'ların
     * ilerlettiği başka sequence'ler sonucu etkilemez); kolon yoksa lastval()'e düşülür.
     *
     * @param array<string, mixed> $data kolon => değer (değer QueryBuilder::raw() olabilir)
     */
    public function insert(array $data, string $primary_key = 'id'): int|string
    {
        $this->assert_writable('insert');
        [$sql, $params] = $this->compile_insert([$data]);

        if ($this->db->get_driver_name() === 'pgsql') {
            return $this->db->insert_returning($sql . ' RETURNING *', $params, $primary_key);
        }

        $this->db->statement($sql, $params);

        return $this->db->insert_id();
    }

    /**
     * Çok satır ekler, eklenen satır sayısını döndürür. Placeholder sınırını aşan veri parçalara
     * bölünür ve tek transaction içinde eklenir.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function insert_many(array $rows): int
    {
        $this->assert_writable('insert_many');
        if ($rows === []) {
            return 0;
        }

        $chunks = $this->chunk_rows($rows);

        $run = function () use ($chunks): int {
            $total = 0;
            foreach ($chunks as $chunk) {
                [$sql, $params] = $this->compile_insert($chunk);
                $total += $this->db->statement($sql, $params);
            }

            return $total;
        };

        $total = count($chunks) > 1 ? (int) $this->db->transaction($run) : $run();
        // Her parça statement() ile son değeri yazar; rows_affected() toplamı göstermeli
        $this->db->set_rows_affected($total);

        return $total;
    }

    /**
     * WHERE koşullarına uyan satırları günceller, etkilenen satır sayısını döndürür.
     * Koşulsuz güncelleme yalnızca $allow_without_where=true ile yapılır.
     *
     * @param array<string, mixed> $data kolon => değer (değer QueryBuilder::raw() olabilir)
     */
    public function update(array $data, bool $allow_without_where = false): int
    {
        $this->assert_writable('update', $allow_without_where);
        if ($data === [] || array_is_list($data)) {
            throw new \InvalidArgumentException('update() kolon => değer dizisi bekler.');
        }

        $counter = 0;
        $params = [];
        $sets = [];
        foreach ($data as $column => $value) {
            $sets[] = $this->compile_reference((string) $column) . ' = '
                . $this->render([$this->value_part((string) $column, $value)], $counter, $params);
        }

        $sql = 'UPDATE ' . $this->write_table() . ' SET ' . implode(', ', $sets) . $this->compile_where($counter, $params);

        return $this->db->statement($sql, $params);
    }

    /**
     * WHERE koşullarına uyan satırları siler, silinen satır sayısını döndürür.
     * Koşulsuz silme yalnızca $allow_without_where=true ile yapılır.
     */
    public function delete(bool $allow_without_where = false): int
    {
        $this->assert_writable('delete', $allow_without_where);

        $counter = 0;
        $params = [];
        $sql = 'DELETE FROM ' . $this->write_table() . $this->compile_where($counter, $params);

        return $this->db->statement($sql, $params);
    }

    /**
     * Kolonu artırır: `UPDATE t SET kolon = kolon + :n [, $extra…] WHERE …`. Etkilenen satır sayısını döndürür.
     * Koşulsuz artırma yalnızca $allow_without_where=true ile yapılır.
     *
     * @param array<string, mixed> $extra Aynı sorguda güncellenecek diğer kolonlar
     */
    public function increment(string $column, int|float $amount = 1, array $extra = [], bool $allow_without_where = false): int
    {
        return $this->step($column, $amount, $extra, $allow_without_where, 'increment');
    }

    /**
     * Kolonu azaltır. Bkz. increment().
     *
     * @param array<string, mixed> $extra
     */
    public function decrement(string $column, int|float $amount = 1, array $extra = [], bool $allow_without_where = false): int
    {
        return $this->step($column, -$amount, $extra, $allow_without_where, 'decrement');
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function step(string $column, int|float $amount, array $extra, bool $allow_without_where, string $operation): int
    {
        // WHERE zorunluluğu update() ile aynı
        $this->assert_writable('update', $allow_without_where);
        if ($extra !== [] && array_is_list($extra)) {
            throw new \InvalidArgumentException("{$operation}(): \$extra kolon => değer dizisi bekler.");
        }

        $counter = 0;
        $params = [];
        $quoted = $this->compile_reference($column);
        $sets = [
            "{$quoted} = {$quoted} " . ($amount < 0 ? '- ' : '+ ')
                . $this->bind(abs($amount), is_int($amount) ? \PDO::PARAM_INT : \PDO::PARAM_STR, $counter, $params),
        ];
        foreach ($extra as $key => $value) {
            $sets[] = $this->compile_reference((string) $key) . ' = '
                . $this->render([$this->value_part((string) $key, $value)], $counter, $params);
        }

        $sql = 'UPDATE ' . $this->write_table() . ' SET ' . implode(', ', $sets) . $this->compile_where($counter, $params);

        return $this->db->statement($sql, $params);
    }

    /**
     * Ekle; benzersiz anahtar çakışırsa $update_columns kolonlarını güncelle.
     * MySQL: ON DUPLICATE KEY UPDATE; PostgreSQL/SQLite: ON CONFLICT ($unique_by) DO UPDATE ($unique_by zorunlu).
     *
     * @param array<string, mixed>|list<array<string, mixed>> $rows Tek satır veya satır listesi
     * @param array<int|string, mixed> $update_columns ['kolon', …] (yeni değerle) veya ['kolon' => değer]
     * @param list<string> $unique_by Çakışma hedefi kolonları
     * @return int Sürücünün bildirdiği etkilenen satır sayısı (MySQL: ekleme 1, güncelleme 2)
     */
    public function upsert(array $rows, array $update_columns, array $unique_by = []): int
    {
        $this->assert_writable('upsert');
        $rows = array_is_list($rows) ? $rows : [$rows];
        if ($update_columns === []) {
            throw new \InvalidArgumentException('upsert() için en az bir güncellenecek kolon gerekli.');
        }

        $driver = $this->db->get_driver_name();
        if ($driver !== 'mysql' && $unique_by === []) {
            throw new \InvalidArgumentException("upsert(): {$driver} için \$unique_by (çakışma kolonları) zorunludur.");
        }

        $chunks = $this->chunk_rows($rows, count($update_columns));
        if (count($chunks) > 1) {
            // Placeholder sınırını aşan veri: tek transaction içinde parça parça (önceden tek ifadeydi ve hata veriyordu)
            $total = (int) $this->db->transaction(function () use ($chunks, $update_columns, $unique_by): int {
                $total = 0;
                foreach ($chunks as $chunk) {
                    $total += $this->upsert($chunk, $update_columns, $unique_by);
                }

                return $total;
            });
            // Her parça statement() ile son değeri yazar; rows_affected() toplamı göstermeli
            $this->db->set_rows_affected($total);

            return $total;
        }

        $counter = 0;
        $params = [];
        [$sql] = $this->compile_insert($rows, $counter, $params);

        // MySQL 8.0.20+ `VALUES(kolon)`'u deprecated sayar; 8.0.19+ satır takma adını destekler.
        // Kolonlar da benzersiz adlarla takma adlandırılır: aksi halde raw ifadelerdeki çıplak kolon
        // adı (`qty + 1`) tablo ile yeni satır arasında belirsiz olur (1052). MariaDB takma ad
        // sözdizimini desteklemez, VALUES() ile devam eder (#91).
        $new_columns = [];
        if ($driver === 'mysql' && self::mysql_supports_insert_alias($this->db->get_server_version())) {
            $first = reset($rows);
            foreach (array_keys(is_array($first) ? $first : []) as $index => $name) {
                $new_columns[(string) $name] = $this->db->quote_identifier('nsql_c' . $index);
            }
            $sql .= ' AS ' . $this->db->quote_identifier('nsql_new') . '(' . implode(', ', $new_columns) . ')';
        }

        $sets = [];
        foreach ($update_columns as $key => $value) {
            if (is_int($key)) {
                $name = (string) $value;
                $column = $this->compile_reference($name);
                $sets[] = $column . ' = ' . match (true) {
                    $driver !== 'mysql' => "EXCLUDED.{$column}",
                    $new_columns !== [] => $new_columns[$this->unquote($name)]
                        ?? throw new \InvalidArgumentException("upsert(): '{$name}' eklenen kolonlar arasında yok."),
                    default => "VALUES({$column})",
                };
            } else {
                $sets[] = $this->compile_reference($key) . ' = '
                    . $this->render([$this->value_part($key, $value)], $counter, $params);
            }
        }

        if ($driver === 'mysql') {
            $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(', ', $sets);
        } else {
            $targets = implode(', ', array_map(fn ($c) => $this->compile_reference($c), $unique_by));
            $sql .= " ON CONFLICT ({$targets}) DO UPDATE SET " . implode(', ', $sets);
        }

        return $this->db->statement($sql, $params);
    }

    /**
     * Satırları ifade başına sürücü placeholder sınırına göre böler.
     *
     * @param list<array<string, mixed>> $rows
     * @param int $extra_params Satır dışında ifade başına bağlanan en fazla parametre (upsert SET değerleri)
     * @return list<list<array<string, mixed>>>
     */
    private function chunk_rows(array $rows, int $extra_params = 0): array
    {
        $limit = $this->db->max_bound_params();
        $first = reset($rows);
        $per_row = max(1, is_array($first) ? count($first) : 1);

        return array_chunk($rows, max(1, intdiv(max(1, $limit - $extra_params), $per_row)));
    }

    /**
     * `INSERT ... VALUES (...) AS takma_ad ON DUPLICATE KEY UPDATE` desteği: MySQL 8.0.19+ (MariaDB hariç).
     *
     * @internal
     */
    public static function mysql_supports_insert_alias(string $server_version): bool
    {
        if ($server_version === '' || stripos($server_version, 'mariadb') !== false) {
            return false;
        }

        return preg_match('/^(\d+\.\d+\.\d+)/', $server_version, $m) === 1 && version_compare($m[1], '8.0.19', '>=');
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<array{value: mixed, type: int}> $params
     * @return array{0: string, 1: list<array{value: mixed, type: int}>}
     */
    private function compile_insert(array $rows, int &$counter = 0, array &$params = []): array
    {

        $first = reset($rows);
        if (! is_array($first) || $first === [] || array_is_list($first)) {
            throw new \InvalidArgumentException('insert: her satır kolon => değer dizisi olmalıdır.');
        }

        $columns = array_map('strval', array_keys($first));
        $quoted = array_map(fn ($c) => $this->compile_reference($c), $columns);

        $values = [];
        foreach ($rows as $index => $row) {
            if (! is_array($row) || count($row) !== count($columns)) {
                throw new \InvalidArgumentException("insert: {$index}. satırın kolonları ilk satırla aynı olmalıdır.");
            }

            $placeholders = [];
            foreach ($columns as $column) {
                if (! array_key_exists($column, $row)) {
                    throw new \InvalidArgumentException("insert: {$index}. satırda '{$column}' kolonu yok.");
                }
                $placeholders[] = $this->render([$this->value_part($column, $row[$column])], $counter, $params);
            }
            $values[] = '(' . implode(', ', $placeholders) . ')';
        }

        $sql = 'INSERT INTO ' . $this->write_table() . ' (' . implode(', ', $quoted) . ') VALUES ' . implode(', ', $values);

        return [$sql, $params];
    }

    /**
     * Yazma işlemleri yalnızca düz tablo ve WHERE ile çalışır.
     */
    private function assert_writable(string $operation, bool $allow_without_where = true): void
    {
        if ($this->table_name === null) {
            throw new \LogicException("{$operation}(): table() ile düz bir tablo adı belirtilmeli.");
        }

        if ($this->table_alias !== null) {
            // UPDATE/DELETE'te takma ad sözdizimi sürücüler arasında farklı; koşullar takma ada başvurabilir
            throw new \LogicException("{$operation}(): takma adlı tabloda (`{$this->table_name} AS {$this->table_alias}`) yazma desteklenmez.");
        }

        if ($this->lock !== null) {
            throw new \LogicException("{$operation}(): lock_for_update() / shared_lock() yalnızca okuma sorgularında kullanılır.");
        }

        if (
            $this->joins !== [] || $this->unions !== [] || $this->group_by !== [] || $this->having !== []
            || $this->order_by !== [] || $this->limit !== null || $this->offset > 0 || $this->distinct
        ) {
            throw new \LogicException("{$operation}(): JOIN, UNION, GROUP BY, HAVING, ORDER BY, LIMIT ve OFFSET desteklenmez.");
        }

        if (in_array($operation, ['update', 'delete'], true) && ! $allow_without_where && $this->where === [] && $this->constraints === []) {
            throw new \LogicException(
                "{$operation}(): WHERE koşulu yok; tüm tabloyu etkilemek için {$operation}(…, true) kullanın."
            );
        }
    }

    private function write_table(): string
    {
        $table = $this->table[0] ?? null;
        if ($this->table_name === null || ! is_string($table)) {
            throw new \LogicException('Yazma işlemleri için table() ile düz bir tablo adı belirtilmeli.');
        }

        return $table;
    }

    /**
     * Sonuç nesnesindeki özellik adı: `x AS takma_ad` → takma_ad, `tablo.kolon` → kolon.
     */
    private function result_property(string $column): string
    {
        if (preg_match('/\s+AS\s+(\S+)$/i', trim($column), $m)) {
            return $this->unquote($m[1]);
        }

        $parts = explode('.', trim($column));

        return $this->unquote((string) end($parts));
    }

    /**
     * SQL sorgusunu döndürür
     */
    public function get_query(): string
    {
        return $this->compile()[0];
    }

    /**
     * get_query()'deki `?` placeholder'larının sırasıyla parametreleri (v2.6.0: liste; önceden `:__pN` anahtarlı)
     *
     * @return list<array{value: mixed, type: int}>
     */
    public function get_params(): array
    {
        return $this->compile()[1];
    }

    /**
     * SQL ve parametreleri birlikte üretir. Yan etkisizdir; art arda çağrılabilir.
     *
     * @return array{0: string, 1: list<array{value: mixed, type: int}>}
     */
    public function compile(): array
    {
        $counter = 0;
        $params = [];
        $sql = $this->compile_into($counter, $params);

        // Raw ifadelerde (where_raw, select_raw, order_by_raw, join closure) kalan çıplak `?` konumsal
        // parametre sırasını kaydırır: anlaşılır hata ver. `??` (PostgreSQL jsonb operatörü için PDO kaçışı)
        // ve literal / yorum içindeki `?` sayılmaz.
        $placeholders = preg_match_all('/(?<!\?)\?(?!\?)/', \nsql\database\security\SqlText::strip($sql, false));
        if ($placeholders !== count($params)) {
            throw new \InvalidArgumentException(
                'Raw SQL içinde `?` kullanılamaz; değerleri isimli binding (`:ad`) ile verin '
                . '(PostgreSQL `?` operatörü için `??` yazın).'
            );
        }

        return [$sql, $params];
    }

    /**
     * @param list<array{value: mixed, type: int}> $params
     */
    private function compile_into(int &$counter, array &$params): string
    {
        if ($this->table === []) {
            throw new \LogicException('Sorgu için tablo belirtilmedi (table() veya from()).');
        }

        $query = 'SELECT ' . ($this->distinct ? 'DISTINCT ' : '') . $this->render_list($this->columns, ', ', $counter, $params)
            . ' FROM ' . $this->render($this->table, $counter, $params);

        foreach ($this->joins as $join) {
            $join_type = strtoupper($join['type']);
            $table = $this->render($join['table'], $counter, $params);
            $query .= $join_type === 'CROSS'
                ? " CROSS JOIN {$table}"
                : " {$join_type} JOIN {$table} ON {$join['condition']}";
        }

        $query .= $this->compile_where($counter, $params);

        if ($this->group_by !== []) {
            $query .= ' GROUP BY ' . implode(', ', $this->group_by);
        }

        if ($this->having !== []) {
            $query .= ' HAVING ' . $this->render_list($this->having, ' AND ', $counter, $params);
        }

        // UNION'lar ORDER BY ve LIMIT'ten önce. SQLite bileşik SELECT'te parantezli alt sorguyu
        // kabul etmez; alt sorgu türetilmiş tabloya sarılır, kendi ORDER BY / LIMIT'i korunur (#97).
        $sqlite = $this->unions !== [] && $this->db->get_driver_name() === 'sqlite';
        foreach ($this->unions as $index => $union) {
            $union_type = $union['all'] ? 'UNION ALL' : 'UNION';
            $compiled = $union['builder']->compile_into($counter, $params);
            $query .= $sqlite
                ? " {$union_type} SELECT * FROM ({$compiled}) AS " . $this->db->quote_identifier('nsql_union_' . $index)
                : " {$union_type} ({$compiled})";
        }

        if ($this->order_by !== []) {
            $query .= ' ORDER BY ' . implode(', ', $this->order_by);
        }

        if ($this->limit !== null) {
            $query .= ' LIMIT ' . $this->bind($this->limit, \PDO::PARAM_INT, $counter, $params);
        } elseif ($this->offset > 0) {
            // MySQL ve SQLite OFFSET için LIMIT ister; "sınırsız" değeri sürücüye göre.
            $query .= match ($this->db->get_driver_name()) {
                'mysql' => ' LIMIT 18446744073709551615',
                'sqlite' => ' LIMIT -1',
                default => '',
            };
        }

        if ($this->offset > 0) {
            $query .= ' OFFSET ' . $this->bind($this->offset, \PDO::PARAM_INT, $counter, $params);
        }

        return $query . $this->compile_lock();
    }

    /**
     * @param list<array{value: mixed, type: int}> $params
     */
    private function compile_where(int &$counter, array &$params): string
    {
        $conditions = $this->where_conditions();
        if ($conditions === []) {
            return '';
        }

        $sql = '';
        foreach ($conditions as $i => [$bool, $part]) {
            if ($i > 0) {
                $sql .= ' ' . $bool . ' ';
            }
            $sql .= $this->render($part, $counter, $params);
        }

        return ' WHERE ' . $sql;
    }

    /**
     * @param list<list<string|array>> $parts
     * @param list<array{value: mixed, type: int}> $params
     */
    private function render_list(array $parts, string $glue, int &$counter, array &$params): string
    {
        $rendered = [];
        foreach ($parts as $part) {
            $rendered[] = $this->render($part, $counter, $params);
        }

        return implode($glue, $rendered);
    }

    /**
     * Sorgu parçasını SQL'e çevirir; değer, subquery ve raw binding'lere placeholder atar.
     *
     * @param list<string|array> $part
     * @param list<array{value: mixed, type: int}> $params
     */
    private function render(array $part, int &$counter, array &$params): string
    {
        $sql = '';

        foreach ($part as $piece) {
            if (is_string($piece)) {
                $sql .= $piece;
                continue;
            }

            $sql .= match ($piece['kind']) {
                'value' => $this->bind($piece['value'], $piece['type'], $counter, $params),
                'subquery' => '(' . $piece['builder']->compile_into($counter, $params) . ')',
                'raw' => $this->render_raw($piece['sql'], $piece['bindings'], $counter, $params),
                default => throw new \LogicException('Bilinmeyen sorgu parçası'),
            };
        }

        return $sql;
    }

    /**
     * @param array<string, mixed> $bindings
     * @param list<array{value: mixed, type: int}> $params
     */
    private function render_raw(string $sql, array $bindings, int &$counter, array &$params): string
    {
        if ($bindings === []) {
            return $sql;
        }

        // Tek geçiş, soldan sağa: her `:ad` geçişi sırasıyla bir `?` olur; aynı ad birden çok geçiyorsa
        // değeri her geçiş için ayrıca bağlanır.
        // `::tip` (PostgreSQL cast) eşleşmez.
        $names = array_map(static fn ($name) => preg_quote((string) $name, '/'), array_keys($bindings));
        usort($names, static fn (string $a, string $b) => strlen($b) <=> strlen($a));
        $used = [];
        $sql = (string) preg_replace_callback(
            // İlk seçenek string literal'i olduğu gibi geçirir: içindeki `:ad` binding değildir
            '/\'(?:[^\'\\\\]|\\\\.|\'\')*\'|(?<!:):(' . implode('|', $names) . ')\b/s',
            function (array $m) use ($bindings, &$counter, &$params, &$used): string {
                if (! isset($m[1])) {
                    return $m[0];
                }
                $value = $bindings[$m[1]];
                $used[$m[1]] = true;

                return $this->bind($value, $this->get_param_type($value), $counter, $params);
            },
            $sql
        );

        $unused = array_diff(array_map('strval', array_keys($bindings)), array_keys($used));
        if ($unused !== []) {
            throw new \InvalidArgumentException('Raw SQL içinde kullanılmayan binding: :' . implode(', :', $unused));
        }

        return $sql;
    }

    /**
     * @param list<array{value: mixed, type: int}> $params
     */
    private function bind(mixed $value, int $type, int &$counter, array &$params): string
    {
        // Parametre sırası SQL'deki sıradır: parçalar metin sırasıyla render edilir
        $counter++;
        $params[] = ['value' => $value, 'type' => $type];

        return '?';
    }

    /**
     * @return list<string|array>
     */
    private function condition_part(string $column, string $operator, mixed $value): array
    {
        $quoted_column = $this->compile_column($column);
        $this->validate_operator($operator);
        $op = strtoupper(trim($operator));

        if ($value instanceof QueryBuilder) {
            return ["$quoted_column $operator ", ...$this->subquery_part($value)];
        }

        if ($value instanceof RawExpression) {
            return ["$quoted_column $operator ", $this->raw_part($value->sql, $value->bindings)];
        }

        if ($op === 'IN' || $op === 'NOT IN') {
            if (! is_array($value)) {
                throw new \InvalidArgumentException("$op operatörü dizi veya subquery bekler: {$column}");
            }

            return $this->in_part($quoted_column, $value, $op === 'NOT IN');
        }

        if ($value === null) {
            return match ($op) {
                '=', 'IS' => ["$quoted_column IS NULL"],
                '!=', '<>', 'IS NOT' => ["$quoted_column IS NOT NULL"],
                default => throw new \InvalidArgumentException("NULL değeri '$operator' operatörüyle kullanılamaz: {$column}"),
            };
        }

        if ($op === 'IS' || $op === 'IS NOT') {
            throw new \InvalidArgumentException("$op operatörü yalnızca NULL ile kullanılabilir: {$column}");
        }

        if (is_array($value) || is_object($value)) {
            throw new \InvalidArgumentException("'$operator' operatörü için skaler değer gerekli: {$column}");
        }

        return ["$quoted_column $operator ", $this->value_part($column, $value)];
    }

    /**
     * @param array<int|string, mixed> $values
     * @return list<string|array>
     */
    private function in_part(string $quoted_column, array $values, bool $not): array
    {
        if ($values === []) {
            return [$not ? '1 = 1' : '1 = 0'];
        }

        $part = [$quoted_column . ($not ? ' NOT IN (' : ' IN (')];
        $first = true;
        foreach ($values as $value) {
            if (is_array($value) || is_object($value)) {
                throw new \InvalidArgumentException('IN listesi yalnızca skaler değer içerebilir.');
            }
            if (! $first) {
                $part[] = ', ';
            }
            $part[] = ['kind' => 'value', 'value' => $value, 'type' => $this->get_param_type($value)];
            $first = false;
        }
        $part[] = ')';

        return $part;
    }

    /**
     * @return list<string|array>
     */
    private function subquery_part(QueryBuilder $builder, ?string $alias = null): array
    {
        $part = [['kind' => 'subquery', 'builder' => $builder]];

        if ($alias !== null) {
            $part[] = ' AS ' . $this->db->quote_identifier($alias);
        }

        return $part;
    }

    /**
     * @param array<string, mixed> $bindings
     */
    private function raw_part(string $sql, array $bindings): array
    {
        $normalized = [];
        foreach ($bindings as $name => $value) {
            if (! is_string($name) || ! preg_match('/^:?([A-Za-z_][A-Za-z0-9_]*)$/D', $name, $m)) {
                throw new \InvalidArgumentException('Raw binding adları isimli olmalıdır (ör. [\'status\' => 1]).');
            }
            $normalized[$m[1]] = $value;
        }

        return ['kind' => 'raw', 'sql' => $sql, 'bindings' => $normalized];
    }

    private function value_part(string $column, mixed $value): array
    {
        if ($value instanceof RawExpression) {
            return $this->raw_part($value->sql, $value->bindings);
        }

        $type = $this->get_param_type($value);

        if ($type === \PDO::PARAM_STR && ! $this->allow_empty_string && trim((string) $value) === '') {
            throw new \InvalidArgumentException("Boş string değeri kullanılamaz: {$column}");
        }

        return ['kind' => 'value', 'value' => $value, 'type' => $type];
    }

    /**
     * Kolon ifadesini doğrular ve quote edilmiş SQL'e çevirir.
     *
     * @param bool $allow_alias `ifade AS takma_ad` (yalnızca select)
     * @throws \InvalidArgumentException
     */
    private function compile_column(string $column, bool $allow_alias = false): string
    {
        $column = trim($column);

        if ($column === '') {
            throw new \InvalidArgumentException('Sütun adı boş olamaz');
        }

        if (preg_match('/^(.+?)\s+AS\s+(\S+)$/is', $column, $m)) {
            if (! $allow_alias) {
                throw new \InvalidArgumentException('Geçersiz sütun ifadesi: ' . $this->excerpt($column));
            }

            return $this->compile_expression(trim($m[1]), true)
                . ' AS ' . $this->db->quote_identifier($this->unquote($m[2]));
        }

        return $this->compile_expression($column, $allow_alias);
    }

    /**
     * @param bool $allow_literal Tamsayı literal (ör. `SELECT 1`)
     */
    private function compile_expression(string $expression, bool $allow_literal): string
    {
        if ($expression === '*') {
            return '*';
        }

        if ($allow_literal && preg_match('/^\d+$/D', $expression)) {
            return $expression;
        }

        if (preg_match('/^([`"]?)([A-Za-z0-9_]+)\1\.\*$/D', $expression, $m)) {
            return $this->db->quote_identifier($m[2]) . '.*';
        }

        if (preg_match('/^(' . self::AGGREGATES . ')\s*\(\s*(DISTINCT\s+)?(.+?)\s*\)$/is', $expression, $m)) {
            $function = strtoupper($m[1]);
            $distinct = $m[2] !== '' ? 'DISTINCT ' : '';

            if ($m[3] === '*') {
                if ($function !== 'COUNT' || $distinct !== '') {
                    throw new \InvalidArgumentException('Geçersiz sütun ifadesi: ' . $this->excerpt($expression));
                }

                return 'COUNT(*)';
            }

            return $function . '(' . $distinct . $this->compile_reference($m[3]) . ')';
        }

        return $this->compile_reference($expression);
    }

    /**
     * `ad`, `tablo.ad` (isteğe bağlı backtick/çift tırnaklı parçalarla) doğrular ve quote eder.
     */
    private function compile_reference(string $reference): string
    {
        $parts = explode('.', trim($reference));

        if (count($parts) > 2) {
            throw new \InvalidArgumentException('Geçersiz tanımlayıcı: ' . $this->excerpt($reference));
        }

        try {
            return $this->db->quote_identifier(implode('.', array_map(fn ($part) => $this->unquote($part), $parts)));
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException('Geçersiz tanımlayıcı: ' . $this->excerpt($reference), 0, $e);
        }
    }

    /**
     * Tek parça tanımlayıcıdan çevreleyen backtick/çift tırnağı kaldırır.
     */
    private function unquote(string $part): string
    {
        if (preg_match('/^([`"])(.*)\1$/s', $part, $m)) {
            return $m[2];
        }

        return $part;
    }

    private function excerpt(string $value): string
    {
        return substr($value, 0, 64);
    }

    private function normalize_direction(string $direction): string
    {
        $direction = strtoupper(trim($direction));

        if (! in_array($direction, ['ASC', 'DESC'], true)) {
            throw new \InvalidArgumentException('Geçersiz sıralama yönü. Sadece ASC veya DESC kullanılabilir.');
        }

        return $direction;
    }

    /**
     * Operatörü doğrular
     */
    private function validate_operator(string $operator): void
    {
        $valid_operators = ['=', '>', '<', '>=', '<=', '<>', '!=', 'LIKE', 'NOT LIKE', 'IN', 'NOT IN', 'IS', 'IS NOT'];
        if (! in_array(strtoupper($operator), $valid_operators, true)) {
            throw new \InvalidArgumentException("Geçersiz operatör: $operator");
        }
    }

    /**
     * Join tipini doğrular
     */
    private function validate_join_type(string $type): void
    {
        $valid_types = ['INNER', 'LEFT', 'RIGHT', 'FULL', 'CROSS', 'LEFT OUTER', 'RIGHT OUTER', 'FULL OUTER'];
        if (! in_array(strtoupper($type), $valid_types, true)) {
            throw new \InvalidArgumentException("Geçersiz JOIN tipi: $type. Geçerli tipler: " . implode(', ', $valid_types));
        }
    }

    /**
     * FULL JOIN'i desteklemeyen sürücülerde anlaşılmaz SQL hatası yerine açıklayıcı hata (#101).
     * MySQL/MariaDB hiç desteklemez; SQLite 3.39.0 ile destekler.
     */
    private function assert_join_supported(string $type): void
    {
        if (! str_starts_with(strtoupper(trim($type)), 'FULL')) {
            return;
        }

        $driver = $this->db->get_driver_name();
        $supported = match ($driver) {
            'mysql' => false,
            'sqlite' => version_compare((string) $this->db->get_pdo()?->getAttribute(\PDO::ATTR_SERVER_VERSION), '3.39.0', '>='),
            default => true,
        };

        if (! $supported) {
            throw new \LogicException(
                "FULL JOIN {$driver} sürücüsünde desteklenmiyor. LEFT JOIN ve RIGHT JOIN sonuçlarını union() ile birleştirin."
            );
        }
    }

    /**
     * Parametre değerine uygun PDO tipini belirler
     */
    private function get_param_type(mixed $value): int
    {
        if (is_int($value)) {
            return \PDO::PARAM_INT;
        }
        if (is_bool($value)) {
            return \PDO::PARAM_BOOL;
        }
        if (is_null($value)) {
            return \PDO::PARAM_NULL;
        }

        return \PDO::PARAM_STR;
    }
}
