<?php

namespace nsql\database\traits;

use nsql\database\cache\AdapterSimpleCache;
use nsql\database\cache\QueryCacheStore;
use nsql\database\cache\QueryCacheStoreFactory;
use Psr\SimpleCache\CacheInterface;

/**
 * Query cache: process içi LRU (birinci seviye) + opsiyonel paylaşılan PSR-16 store
 * (QUERY_CACHE_DRIVER=redis|memcached veya set_query_cache_store()).
 *
 * $query_cache dizisinin ekleme sırası LRU sırasıdır: erişilen kayıt unset edilip
 * sona yeniden eklenir, en eski kayıt array_key_first() ile bulunur (O(1)).
 * Tablo/tag eşlemeleri key => true kümeleridir; tüm silmeler remove_cache_entry()
 * üzerinden yapılır, böylece eviction ve expiry sonrası eşlemeler büyümez.
 */
trait CacheTrait
{
    /** @var array<string, array{data: mixed, time: int, tags: list<string>, tables: list<string>, versions?: array<string, mixed>|null}> */
    private array $query_cache = [];
    /** @var array<string, array<string, true>> tablo => [ona bağımlı tablo/view => true] */
    private array $cache_dependents = [];
    private bool $query_cache_enabled = false;
    private int $query_cache_timeout = 3600;
    private int $query_cache_size_limit = 100;
    private int $query_cache_hits = 0;
    private int $query_cache_misses = 0;
    private ?QueryCacheStore $query_cache_store = null;
    /** @var array<string, true> */
    private array $deferred_store_tables = [];
    private bool $deferred_store_all = false;

    /** Son süresi dolmuş kayıt taramasının zamanı (tarama tüm cache'i gezer; sık çalışmamalı) */
    private int $last_cache_purge = 0;
    /** @var array<string, list<string>> SQL => tablolar (extract_tables_from_query sonucu) */
    private array $query_tables_memo = [];

    /** @var array<string, true> Store'a yazılamamış (tekrar denenecek) tablo geçersiz kılmaları */
    private array $pending_store_tables = [];
    /** @var array<string, true> */
    private array $pending_store_tags = [];
    private bool $pending_store_all = false;

    /** @var array<string, array<string, true>> tag => [key => true] */
    private array $tag_to_keys = [];
    /** @var array<string, array<string, true>> table => [key => true] */
    private array $table_to_keys = [];

    /** @var list<array{query: string, params: array, tags: array, tables: array}> */
    private array $warm_queries = [];

    /** @var array<string, int> table_name => ttl_seconds */
    private array $table_ttl_overrides = [];
    private array $cache_warming_strategies = []; // table_name => strategy_config

    /** Transaction içinde cache bypass edilir; host sınıf (TransactionTrait) sağlar */
    abstract public function get_transaction_level(): int;

    /**
     * Sorgudan benzersiz önbellek anahtarı oluşturur
     */
    private function generate_query_cache_key(mixed $query, array $params = []): string
    {
        return md5((string)$query . serialize($params));
    }

    /**
     * SQL sorgusundan tablo adlarını çıkarır.
     *
     * Quote'lu (`tablo`, "tablo"), şema önekli (db.tablo), JOIN, virgüllü FROM listesi,
     * subquery ve türetilmiş tablo (`FROM (SELECT ...) t`) içindeki tabloları yakalar.
     * Boş dizi = tablo tespit edilemedi (sonuç cache'lenmez, yazmada tüm cache temizlenir).
     *
     * @param string $query SQL sorgusu
     * @return list<string> Küçük harfli tablo adları
     */
    private function extract_tables_from_query(string $query): array
    {
        if (isset($this->query_tables_memo[$query])) {
            return $this->query_tables_memo[$query];
        }
        // Toplu yazmaların uzun SQL'i (binlerce placeholder) saklanmaz: bellek yerine yeniden ayrıştırma
        if (strlen($query) > 4096) {
            return $this->parse_tables_from_query($query);
        }
        if (count($this->query_tables_memo) >= 256) {
            unset($this->query_tables_memo[array_key_first($this->query_tables_memo)]);
        }

        return $this->query_tables_memo[$query] = $this->parse_tables_from_query($query);
    }

    /**
     * @return list<string>
     */
    private function parse_tables_from_query(string $query): array
    {
        $tables = [];

        // PostgreSQL `UPDATE ONLY t` / `DELETE FROM ONLY t`: ONLY tablo adı değil
        $query = (string) preg_replace(
            '/\b(FROM|UPDATE|JOIN|TABLE)\s+ONLY\s+(?=[`"\w])(?!(?:WHERE|SET|AS|ON|ORDER|GROUP|LIMIT|FOR|USING)\b)/i',
            '$1 ',
            $query
        );

        // Alt sorgular ayrı ayrıştırılır, dış sorguda yer tutucuyla değiştirilir
        $marker = 'nsql_subquery_marker';
        $unresolved = false;
        $query = (string) preg_replace_callback(
            '/\(\s*((?:SELECT|WITH)\b(?:[^()]++|(\((?:[^()]++|(?2))*\)))*)\)/is',
            function (array $m) use (&$tables, &$unresolved, $marker): string {
                $inner = $this->extract_tables_from_query($m[1]);
                if ($inner === []) {
                    $unresolved = true;
                }
                array_push($tables, ...$inner);

                return ' ' . $marker . ' ';
            },
            $query
        );
        if ($unresolved) {
            return [];
        }

        $ident = '[`"]?(?:\w+[`"]?\.[`"]?)?(\w+)[`"]?';
        // STRAIGHT_JOIN: `_` kelime karakteri olduğundan \bJOIN ile yakalanmaz. `JOIN (b JOIN c)`: parantezli ilk tablo
        $join = '(?:\bSTRAIGHT_|\b)JOIN\b';
        $join_target = '/' . $join . '\s*(?:\(\s*)*' . $ident . '/i';
        if (preg_match_all('/' . $join . '/i', $query) !== preg_match_all($join_target, $query)) {
            // Hedefi tanınmayan JOIN: eksik tablo listesi stale cache üretir
            return [];
        }
        $patterns = [
            $join_target,
            '/\bUPDATE\s+(?:(?:LOW_PRIORITY|IGNORE)\s+)*(?!SET\b)' . $ident . '/i',
            '/\bINTO\s+' . $ident . '/i',
            '/\bTABLE\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?' . $ident . '/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $query, $matches)) {
                foreach ($matches[1] as $table) {
                    $tables[] = strtolower($table);
                }
            }
        }

        $from_end = '(?=\b(?:WHERE|GROUP|ORDER|LIMIT|HAVING|UNION|JOIN|INNER|LEFT|RIGHT|CROSS|FULL|NATURAL|STRAIGHT_JOIN|FOR|LOCK|WINDOW)\b|\)|;|$)';
        if (preg_match_all('/\bFROM\s+(.+?)' . $from_end . '/is', $query, $matches)) {
            foreach ($matches[1] as $segment) {
                foreach (explode(',', $segment) as $part) {
                    if (! preg_match('/^\s*' . $ident . '/', $part, $part_match)) {
                        // Tanınmayan FROM öğesi (ör. parantezli ifade): eksik tablo listesi stale cache üretir
                        return [];
                    }
                    $tables[] = strtolower($part_match[1]);
                }
            }
        }

        // Çok tablolu UPDATE (`UPDATE a, b SET ...`): SET'e kadarki her hedef
        if (preg_match_all('/\bUPDATE\s+(?:(?:LOW_PRIORITY|IGNORE)\s+)*((?!SET\b)[^\s;](?:(?!\bSET\b)[^;])*?)\bSET\b/is', $query, $matches)) {
            foreach ($matches[1] as $segment) {
                // Parantez içindeki virgüller (ON koşulundaki fonksiyon çağrıları) hedef ayırıcı değildir
                do {
                    $segment = (string) preg_replace('/\([^()]*\)/', ' ', $segment, -1, $stripped);
                } while ($stripped > 0);

                foreach (explode(',', $segment) as $part) {
                    if (! preg_match('/^\s*' . $ident . '/', $part, $part_match)) {
                        return [];
                    }
                    $tables[] = strtolower($part_match[1]);
                }
            }
        }

        // `ONLY (t)` gibi ayrıştırılamayan biçim: emin olunamıyorsa tüm cache temizlenir
        if (in_array('only', $tables, true)) {
            return [];
        }

        return array_values(array_diff(array_unique($tables), [$marker]));
    }

    /**
     * Query cache okunabilir/yazılabilir mi? Transaction içinde cache bypass edilir;
     * commit edilmemiş veri cache'e girmez, rollback sonrası eski kayıt dönmez.
     */
    private function query_cache_usable(): bool
    {
        if (! $this->query_cache_enabled) {
            return false;
        }

        return $this->get_transaction_level() === 0;
    }

    /**
     * Yazma sorgusundan etkilenen tabloların cache'ini temizler.
     * Tablo tespit edilemezse tüm cache temizlenir.
     */
    private function invalidate_cache_for_write(string $sql): void
    {
        if (! $this->query_cache_enabled) {
            return;
        }

        $tables = $this->extract_tables_from_query($sql);
        if ($tables === []) {
            $this->invalidate_all_cache();

            return;
        }

        $this->invalidate_cache_by_table($tables);
    }

    /**
     * Sorgu sonucunu önbelleğe ekler
     *
     * @param string $key Cache key
     * @param mixed $data Cache data
     * @param array $tags Cache tags (opsiyonel)
     * @param array $tables İlgili tablolar (event-based invalidation için; boşsa cache'lenmez)
     * @return bool Cache'e yazıldıysa true
     */
    private function add_to_query_cache(string $key, mixed $data, array $tags = [], array $tables = []): bool
    {
        // Tablosu bilinmeyen sonuç yazma sonrası geçersiz kılınamaz → cache'leme
        if (! $this->query_cache_usable() || $tables === []) {
            return false;
        }

        // Tarama O(n): olasılık ve en az CACHE_CLEANUP_INTERVAL saniye arayla (süresi dolan kayıt okumada
        // zaten reddedilir; tarama yalnızca okunmayan kayıtların belleğini erken geri alır)
        $cleanup_probability = \nsql\database\Config::get('cache_cleanup_probability', 10);
        $cleanup_interval = (int) \nsql\database\Config::get('cache_cleanup_interval', \nsql\database\Config::cache_cleanup_interval);
        $now = time();
        if ($now - $this->last_cache_purge >= $cleanup_interval && rand(1, 100) <= $cleanup_probability) {
            $this->last_cache_purge = $now;
            $this->purge_expired_cache();
        }

        $entry = [
            'data' => self::copy_cached_rows($data),
            'time' => time(),
            'tags' => array_values(array_unique(array_map('strval', $tags))),
            'tables' => array_values(array_unique(array_map(fn ($t) => strtolower(trim((string)$t)), $tables))),
        ];
        if ($this->query_cache_store !== null) {
            // Store'a yazılamayan kaydın sürüm görüntüsü yoktur; süreç içinde de tutulmaz, yoksa diğer
            // süreçlerin geçersiz kılması bu kayıtta hiç doğrulanamazdı
            $versions = $this->shared_store_ready()
                ? $this->query_cache_store->put($key, $entry, $this->cache_ttl_for($entry['tables']))
                : null;
            if ($versions === null) {
                return false;
            }
            $entry['versions'] = $versions;
        }
        $this->remember_locally($key, $entry);

        return true;
    }

    /**
     * get_results() sonucunun cache'lenebileceği en fazla satır sayısı (#107).
     * QUERY_CACHE_MAX_ROWS tanımlı değilse QUERY_CACHE_SIZE_LIMIT (2.2 davranışı).
     */
    private function query_cache_max_rows(): int
    {
        $max_rows = $this->setting('query_cache_max_rows');

        return $max_rows === null || $max_rows === '' ? $this->query_cache_size_limit : (int) $max_rows;
    }

    /**
     * Paylaşılan store varken süreç içi kayıt başka bir sürecin geçersiz kılmasından sonra
     * kullanılmamalı (#103). Store'a yazılamamış (sürüm görüntüsü olmayan) kayıt doğrulanamaz.
     *
     * @param array{data: mixed, time: int, tags: list<string>, tables: list<string>, versions?: array<string, mixed>|null} $entry
     */
    private function local_entry_is_current(array $entry): bool
    {
        if ($this->query_cache_store === null || ! isset($entry['versions'])) {
            return true;
        }
        $verify = $this->setting('query_cache_local_verify');
        if ($verify !== null && ! (bool) $verify) {
            return true;
        }

        return $this->query_cache_store->is_current($entry['tables'], $entry['tags'], $entry['versions']);
    }

    /**
     * Kaydı process içi LRU cache'e ve tablo/tag eşlemelerine ekler.
     *
     * @param array{data: mixed, time: int, tags: list<string>, tables: list<string>, versions?: array<string, mixed>|null} $entry
     */
    private function remember_locally(string $key, array $entry): void
    {
        $this->remove_cache_entry($key);

        $limit = max(1, $this->query_cache_size_limit);
        while (count($this->query_cache) >= $limit) {
            $this->evict_least_recently_used();
        }

        $this->query_cache[$key] = $entry;
        foreach ($entry['tags'] as $tag) {
            $this->tag_to_keys[$tag][$key] = true;
        }
        foreach ($entry['tables'] as $table) {
            $this->table_to_keys[$table][$key] = true;
        }
    }

    /**
     * Paylaşılan store adı: adaptör köprüsünde sürücü adı (redis, memcached), aksi halde sınıf adı.
     */
    private function query_cache_store_name(): ?string
    {
        if ($this->query_cache_store === null) {
            return null;
        }

        $cache = $this->query_cache_store->cache();

        return $cache instanceof AdapterSimpleCache ? $cache->adapter()->get_name() : get_class($cache);
    }

    /**
     * Query cache için paylaşılan PSR-16 arka ucu (Redis, Memcached, framework cache'i).
     * Process içi LRU birinci seviye olarak kalır; null = yalnızca process içi cache.
     */
    public function set_query_cache_store(?CacheInterface $cache, string $prefix = 'nsql_qc_'): static
    {
        $this->query_cache_store = $cache !== null
            ? new QueryCacheStore($cache, $prefix . $this->query_cache_scope() . '_')
            : null;

        return $this;
    }

    /**
     * Paylaşılan store'da kayıtları ve sürüm token'larını bağlantıya göre ayıran kısa kimlik
     * (DSN + kullanıcı); farklı veritabanları aynı SQL için birbirinin sonucunu okumaz.
     */
    private function query_cache_scope(): string
    {
        return substr(hash('sha256', $this->dsn . "\0" . (string) $this->user), 0, 12);
    }

    /**
     * Önbellekten sorgu sonucunu getirir
     */
    private function get_from_query_cache(string $key): mixed
    {
        if (! $this->query_cache_usable()) {
            return null;
        }
        // Bekleyen geçersiz kılmalar yazılamadıysa ne paylaşılan ne süreç içi kayıt güvenilirdir
        if ($this->query_cache_store !== null && ! $this->shared_store_ready()) {
            $this->query_cache_misses++;

            return null;
        }

        if (! isset($this->query_cache[$key])) {
            $shared = $this->query_cache_store?->get($key);
            if ($shared !== null && $this->is_valid_cache($shared['time'], $shared['tables'])) {
                $this->remember_locally($key, $shared);
                $this->query_cache_hits++;

                return self::copy_cached_rows($shared['data']);
            }

            $this->query_cache_misses++;

            return null;
        }

        $cached = $this->query_cache[$key];

        if (! $this->is_valid_cache($cached['time'], $cached['tables']) || ! $this->local_entry_is_current($cached)) {
            $this->remove_cache_entry($key);
            $this->query_cache_misses++;

            return null;
        }

        // LRU: sona taşı
        unset($this->query_cache[$key]);
        $this->query_cache[$key] = $cached;
        $this->query_cache_hits++;

        return self::copy_cached_rows($cached['data']);
    }

    /**
     * Satır nesnelerinin kopyası: çağıranın sonuç üzerinde yaptığı değişiklik cache'teki kaydı bozmaz.
     */
    private static function copy_cached_rows(mixed $data): mixed
    {
        if (is_object($data)) {
            return clone $data;
        }
        if (is_array($data)) {
            return array_map(static fn (mixed $row) => is_object($row) ? clone $row : $row, $data);
        }

        return $data;
    }

    /**
     * Önbellek süre kontrolü (per-table TTL desteği ile)
     */
    private function is_valid_cache(int $cache_time, array $tables = []): bool
    {
        return (time() - $cache_time) <= $this->cache_ttl_for($tables);
    }

    /**
     * Kayıt TTL'i: tabloların en kısa TTL'i (override'ı olmayan tablo için QUERY_CACHE_TIMEOUT).
     */
    private function cache_ttl_for(array $tables): int
    {
        $ttls = [];
        foreach ($tables as $table) {
            $ttls[] = $this->table_ttl_overrides[strtolower(trim($table))] ?? $this->query_cache_timeout;
        }

        return $ttls === [] ? $this->query_cache_timeout : min($ttls);
    }

    private function load_cache_config(): void
    {
        $this->query_cache_enabled = (bool)\nsql\database\Config::get('query_cache_enabled', false);
        $this->query_cache_timeout = (int)\nsql\database\Config::get('query_cache_timeout', 3600);
        $this->query_cache_size_limit = (int)\nsql\database\Config::get('query_cache_size_limit', 100);

        if ($this->query_cache_enabled) {
            $store = QueryCacheStoreFactory::from_config(
                fn (string $message) => $this->log_error($message, [], \nsql\database\logging\Logger::WARNING)
            );
            if ($store !== null) {
                $this->set_query_cache_store($store, (string)\nsql\database\Config::get('query_cache_prefix', 'nsql_qc_'));
            }
        }
    }

    /**
     * Süresi dolmuş cache girişlerini temizler
     */
    private function purge_expired_cache(): void
    {
        foreach ($this->query_cache as $key => $entry) {
            if (! $this->is_valid_cache($entry['time'], $entry['tables'])) {
                $this->remove_cache_entry($key);
            }
        }
    }

    /**
     * Önbelleği temizler
     */
    private function clear_query_cache(): void
    {
        $this->query_cache = [];
        $this->query_cache_hits = 0;
        $this->query_cache_misses = 0;
        $this->tag_to_keys = [];
        $this->table_to_keys = [];
    }

    /**
     * Event-based invalidation: Belirli bir tabloyu etkileyen tüm cache'leri temizler
     *
     * @param string|array $tables Tablo adı veya tablo adları dizisi
     */
    public function invalidate_cache_by_table(string|array $tables): void
    {
        if (! $this->query_cache_enabled) {
            return;
        }

        $normalized = [];
        foreach ($this->with_cache_dependents((array) $tables) as $table) {
            $normalized[] = $table;
            foreach (array_keys($this->table_to_keys[$table] ?? []) as $key) {
                $this->remove_cache_entry((string)$key);
            }
            unset($this->table_to_keys[$table]);
        }
        $this->store_invalidate('tables', $normalized);
        if ($this->query_cache_store !== null && $this->in_cache_transaction()) {
            $this->deferred_store_tables += array_fill_keys($normalized, true);
        }
    }

    /**
     * Tablo bağımlılığı tanımlar: $depends_on tablolarından biri geçersiz kılınınca $table'ın
     * cache'i de temizlenir (#104). SQL metninden görülemeyen ilişkiler için kullanılır:
     * view (`v_users` → `users`), FK CASCADE (`order_items` → `orders`) ve trigger'ların yazdığı tablolar.
     *
     * @param list<string> $depends_on
     */
    public function set_cache_dependency(string $table, array $depends_on): static
    {
        $table = strtolower(trim($table));
        foreach ($depends_on as $source) {
            $source = strtolower(trim((string) $source));
            if ($source !== '' && $source !== $table) {
                $this->cache_dependents[$source][$table] = true;
            }
        }

        return $this;
    }

    /**
     * @return array<string, list<string>> tablo => ona bağımlı tablolar
     */
    public function get_cache_dependencies(): array
    {
        return array_map(static fn (array $dependents) => array_map('strval', array_keys($dependents)), $this->cache_dependents);
    }

    /**
     * Tabloları ve onlara (dolaylı olarak da) bağımlı tabloları küçük harfli liste olarak döndürür.
     *
     * @param array<int|string, mixed> $tables
     * @return list<string>
     */
    private function with_cache_dependents(array $tables): array
    {
        $result = [];
        $queue = array_map(static fn ($t) => strtolower(trim((string) $t)), array_values($tables));
        while ($queue !== []) {
            $table = array_shift($queue);
            if (isset($result[$table])) {
                continue;
            }
            $result[$table] = true;
            foreach (array_keys($this->cache_dependents[$table] ?? []) as $dependent) {
                $queue[] = (string) $dependent;
            }
        }

        return array_map('strval', array_keys($result));
    }

    /**
     * Tag-based invalidation: Belirli bir tag'e sahip tüm cache'leri temizler
     *
     * @param string|array $tags Tag veya tag'ler dizisi
     */
    public function invalidate_cache_by_tag(string|array $tags): void
    {
        if (! $this->query_cache_enabled) {
            return;
        }

        $normalized = [];
        foreach ((array)$tags as $tag) {
            $tag = (string)$tag;
            $normalized[] = $tag;
            foreach (array_keys($this->tag_to_keys[$tag] ?? []) as $key) {
                $this->remove_cache_entry((string)$key);
            }
            unset($this->tag_to_keys[$tag]);
        }
        $this->store_invalidate('tags', $normalized);
    }

    /**
     * Cache entry'sini ve tüm tablo/tag eşlemelerini kaldırır.
     */
    private function remove_cache_entry(string $key): void
    {
        if (! isset($this->query_cache[$key])) {
            return;
        }

        $entry = $this->query_cache[$key];
        foreach ($entry['tags'] as $tag) {
            unset($this->tag_to_keys[$tag][$key]);
            if (empty($this->tag_to_keys[$tag])) {
                unset($this->tag_to_keys[$tag]);
            }
        }
        foreach ($entry['tables'] as $table) {
            unset($this->table_to_keys[$table][$key]);
            if (empty($this->table_to_keys[$table])) {
                unset($this->table_to_keys[$table]);
            }
        }

        unset($this->query_cache[$key]);
    }

    /**
     * Tüm cache'i temizler; paylaşılan store varsa oradaki kayıtlar da geçersiz olur.
     */
    public function invalidate_all_cache(): void
    {
        $this->clear_query_cache();
        $this->store_invalidate('all', []);
        if ($this->query_cache_store !== null && $this->in_cache_transaction()) {
            $this->deferred_store_all = true;
        }
    }

    /**
     * Paylaşılan store'a yazılamamış (yeniden denenecek) geçersiz kılma var mı?
     */
    public function has_pending_cache_invalidation(): bool
    {
        return $this->pending_store_all || $this->pending_store_tables !== [] || $this->pending_store_tags !== [];
    }

    private function in_cache_transaction(): bool
    {
        return $this->get_transaction_level() > 0;
    }

    /**
     * Transaction içindeki yazmalar store'u hemen geçersiz kılar; ancak commit'e kadar başka
     * süreçler eski veriyi yeniden cache'leyebilir. Commit sonrası aynı kapsamlar tekrar
     * geçersiz kılınır; rollback'te yalnızca kayıt silinir.
     */
    private function flush_deferred_cache_invalidations(bool $committed): void
    {
        $tables = array_keys($this->deferred_store_tables);
        $all = $this->deferred_store_all;
        $this->deferred_store_tables = [];
        $this->deferred_store_all = false;

        if (! $committed || $this->query_cache_store === null) {
            return;
        }

        if ($all) {
            $this->store_invalidate('all', []);
        } elseif ($tables !== []) {
            $this->store_invalidate('tables', array_map('strval', $tables));
        }
    }

    /**
     * Paylaşılan store'da geçersiz kılar; yazılamazsa (Redis kesintisi) kapsam bekleyen listeye
     * alınır ve shared_store_ready() ile tekrar denenir. Önceden hata yutuluyordu: store geri gelince
     * eski kayıtlar TTL dolana kadar tüm süreçlere bayat veri olarak dönüyordu.
     *
     * @param 'tables'|'tags'|'all' $kind
     * @param list<string> $names
     */
    private function store_invalidate(string $kind, array $names): void
    {
        $store = $this->query_cache_store;
        if ($store === null) {
            return;
        }

        $ok = match ($kind) {
            'tables' => $store->invalidate_tables($names),
            'tags' => $store->invalidate_tags($names),
            default => $store->invalidate_all(),
        };
        if ($ok) {
            return;
        }

        match ($kind) {
            'tables' => $this->pending_store_tables += array_fill_keys($names, true),
            'tags' => $this->pending_store_tags += array_fill_keys($names, true),
            default => $this->pending_store_all = true,
        };
        $this->log_error(
            'Paylaşılan query cache geçersiz kılınamadı (' . $kind . '); bu süreç store\'u tekrar deneyene kadar kullanmıyor, '
            . 'diğer süreçler bu sürede bayat veri okuyabilir.',
            ['tables' => $names],
            \nsql\database\logging\Logger::WARNING
        );
    }

    /**
     * Paylaşılan store kullanılabilir mi? Bekleyen geçersiz kılmalar varsa önce onlar yazılır;
     * yazılamazsa store bu çağrıda kullanılmaz (bayat kayıt okunmaz, yeni kayıt yazılmaz).
     */
    private function shared_store_ready(): bool
    {
        $store = $this->query_cache_store;
        if ($store === null) {
            return false;
        }
        if (! $this->pending_store_all && $this->pending_store_tables === [] && $this->pending_store_tags === []) {
            return true;
        }

        if ($this->pending_store_all && ! $store->invalidate_all()) {
            return false;
        }
        $this->pending_store_all = false;
        if ($this->pending_store_tables !== [] && ! $store->invalidate_tables(array_map('strval', array_keys($this->pending_store_tables)))) {
            return false;
        }
        $this->pending_store_tables = [];
        if ($this->pending_store_tags !== [] && ! $store->invalidate_tags(array_map('strval', array_keys($this->pending_store_tags)))) {
            return false;
        }
        $this->pending_store_tags = [];

        return true;
    }

    /**
     * En az kullanılan cache girişini çıkarır (O(1))
     */
    private function evict_least_recently_used(): void
    {
        $oldest_key = array_key_first($this->query_cache);
        if ($oldest_key !== null) {
            $this->remove_cache_entry((string)$oldest_key);
        }
    }

    /**
     * Cache istatistiklerini döndürür
     */
    public function get_cache_stats(): array
    {
        $total_requests = $this->query_cache_hits + $this->query_cache_misses;
        $hit_rate = $total_requests > 0 ? ($this->query_cache_hits / $total_requests) * 100 : 0;

        return [
            'enabled' => $this->query_cache_enabled,
            'size' => count($this->query_cache),
            'limit' => $this->query_cache_size_limit,
            'hits' => $this->query_cache_hits,
            'misses' => $this->query_cache_misses,
            'hit_rate' => round($hit_rate, 2),
            'timeout' => $this->query_cache_timeout,
            'warm_queries_count' => count($this->warm_queries),
            'tracked_tables' => count($this->table_to_keys),
            'tracked_tags' => count($this->tag_to_keys),
            'store' => $this->query_cache_store_name(),
        ];
    }

    /**
     * Cache warming için sorgu kaydeder. Yükleme Nsql::warm_cache() / preload_query() ile yapılır.
     *
     * @param string $query SQL sorgusu
     * @param array $params Sorgu parametreleri
     * @param array $tags Cache tags (opsiyonel)
     * @param array $tables İlgili tablolar (opsiyonel)
     */
    public function register_warm_query(string $query, array $params = [], array $tags = [], array $tables = []): void
    {
        $this->warm_queries[] = [
            'query' => $query,
            'params' => $params,
            'tags' => $tags,
            'tables' => $tables,
        ];
    }

    /**
     * Kayıtlı warm query'leri döndürür
     *
     * @return array Warm query'ler
     */
    public function get_warm_queries(): array
    {
        return $this->warm_queries;
    }

    /**
     * Kayıtlı warm query'leri temizler
     */
    public function clear_warm_queries(): void
    {
        $this->warm_queries = [];
    }

    /**
     * Belirli bir tablo için TTL ayarlar (per-table TTL)
     *
     * @param string $table Tablo adı
     * @param int $ttl_seconds TTL süresi (saniye, negatif değer 0'a çekilir)
     */
    public function set_table_ttl(string $table, int $ttl_seconds): void
    {
        $table = strtolower(trim($table));
        $this->table_ttl_overrides[$table] = max(0, $ttl_seconds);
    }

    /**
     * Tablo TTL ayarını kaldırır (default TTL kullanılır)
     *
     * @param string $table Tablo adı
     */
    public function remove_table_ttl(string $table): void
    {
        $table = strtolower(trim($table));
        unset($this->table_ttl_overrides[$table]);
    }

    /**
     * Tüm tablo TTL ayarlarını döndürür
     *
     * @return array Tablo adı => TTL (saniye)
     */
    public function get_table_ttls(): array
    {
        return $this->table_ttl_overrides;
    }

    /**
     * Cache warming stratejisi ayarlar
     *
     * @param string $table Tablo adı
     * @param array{
     *     enabled?: bool,
     *     queries?: array<int, array{query: string, params?: array, tags?: array, tables?: array}>,
     *     priority?: int
     * } $strategy Strateji konfigürasyonu
     */
    public function set_cache_warming_strategy(string $table, array $strategy): void
    {
        $table = strtolower(trim($table));
        $this->cache_warming_strategies[$table] = [
            'enabled' => $strategy['enabled'] ?? true,
            'queries' => $strategy['queries'] ?? [],
            'priority' => $strategy['priority'] ?? 0,
        ];
    }

    /**
     * Cache warming stratejisini çalıştırır (belirli bir tablo için)
     *
     * @param string $table Tablo adı
     * @return array{
     *     success: bool,
     *     message?: string,
     *     loaded: int,
     *     errors: array<int, array{table: string, query: string, error: string}>
     * }
     *
     * @deprecated 2.9.0 `register_warm_query()` + `warm_cache()` kullanın; 3.0'da kaldırılacak.
     */
    public function warm_cache_for_table(string $table): array
    {
        $table = strtolower(trim($table));

        if (
            ! isset($this->cache_warming_strategies[$table]) ||
            ! $this->cache_warming_strategies[$table]['enabled']
        ) {
            return [
                'success' => false,
                'message' => "Tablo için warming stratejisi bulunamadı veya devre dışı: {$table}",
                'loaded' => 0,
                'errors' => [],
            ];
        }

        $strategy = $this->cache_warming_strategies[$table];
        $errors = [];
        $loaded = 0;

        foreach ($strategy['queries'] as $query_config) {
            $query = $query_config['query'] ?? '';
            $params = $query_config['params'] ?? [];
            $tags = $query_config['tags'] ?? [];
            $tables = $query_config['tables'] ?? [$table];

            try {
                if ($this->load_into_query_cache($query, $params, $tags, $tables, false)) {
                    $loaded++;
                }
            } catch (\Throwable $e) {
                $errors[] = [
                    'table' => $table,
                    'query' => $query !== '' ? $query : 'unknown',
                    'error' => $e->getMessage(),
                ];
            }
        }

        return [
            'success' => $errors === [],
            'loaded' => $loaded,
            'errors' => $errors,
        ];
    }

    /**
     * Tüm tablolar için cache warming stratejilerini öncelik sırasına göre çalıştırır
     *
     * @return array{
     *     success: bool,
     *     loaded: int,
     *     errors: array<int, array{table: string, query: string, error: string}>
     * }
     *
     * @deprecated 2.9.0 `register_warm_query()` + `warm_cache()` kullanın; 3.0'da kaldırılacak.
     */
    public function warm_cache_all_tables(): array
    {
        $strategies = $this->cache_warming_strategies;
        uasort($strategies, fn ($a, $b) => ($b['priority'] ?? 0) <=> ($a['priority'] ?? 0));

        $total_loaded = 0;
        $all_errors = [];

        foreach ($strategies as $table => $strategy) {
            if (! $strategy['enabled']) {
                continue;
            }

            $result = $this->warm_cache_for_table($table);
            $total_loaded += $result['loaded'];
            $all_errors = array_merge($all_errors, $result['errors']);
        }

        return [
            'success' => $all_errors === [],
            'loaded' => $total_loaded,
            'errors' => $all_errors,
        ];
    }
}
