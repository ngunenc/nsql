<?php

namespace nsql\database\cache;

use nsql\database\Config;

/**
 * Query cache durumu: process içi LRU (birinci seviye) + opsiyonel paylaşılan store.
 *
 * $entries dizisinin ekleme sırası LRU sırasıdır: erişilen kayıt unset edilip sona yeniden eklenir,
 * en eski kayıt array_key_first() ile bulunur (O(1)). Tablo/tag eşlemeleri key => true kümeleridir;
 * tüm silmeler remove_entry() üzerinden yapılır, böylece eşlemeler büyümez.
 *
 * Nsql'e geri referans tutmaz: transaction durumu çağrıda verilir, store hataları take_failure() ile okunur.
 */
final class QueryCache
{
    public bool $enabled = false;
    public int $timeout = 3600;
    public int $size_limit = 100;
    public ?QueryCacheStore $store = null;

    /** @var array<string, array{data: mixed, time: int, tags: list<string>, tables: list<string>, versions?: array<string, mixed>|null}> */
    private array $entries = [];
    /** @var array<string, array<string, true>> tablo => [ona bağımlı tablo/view => true] */
    private array $dependents = [];
    private int $hits = 0;
    private int $misses = 0;
    /** @var array<string, true> */
    private array $deferred_store_tables = [];
    private bool $deferred_store_all = false;
    /** Son süresi dolmuş kayıt taramasının zamanı (tarama tüm cache'i gezer; sık çalışmamalı) */
    private int $last_cache_purge = 0;
    /** @var array<string, true> Store'a yazılamamış (tekrar denenecek) tablo geçersiz kılmaları */
    private array $pending_store_tables = [];
    /** @var array<string, true> */
    private array $pending_store_tags = [];
    private bool $pending_store_all = false;
    /** @var array{0: 'tables'|'tags'|'all', 1: list<string>}|null Henüz loglanmamış store hatası */
    private ?array $failure = null;
    /** @var array<string, array<string, true>> tag => [key => true] */
    private array $tag_to_keys = [];
    /** @var array<string, array<string, true>> table => [key => true] */
    private array $table_to_keys = [];
    /** @var array<string, int> table_name => ttl_seconds */
    private array $ttl_overrides = [];

    /**
     * Sonucu ekler; çağıran cache'in kullanılabilir olduğunu (açık, transaction dışı) denetlemiş olmalıdır.
     *
     * @param array<mixed> $tags
     * @param array<mixed> $tables
     */
    public function add(string $key, mixed $data, array $tags, array $tables): bool
    {
        // Tarama O(n): olasılık ve en az CACHE_CLEANUP_INTERVAL saniye arayla (süresi dolan kayıt okumada
        // zaten reddedilir; tarama yalnızca okunmayan kayıtların belleğini erken geri alır)
        $cleanup_probability = Config::get('cache_cleanup_probability', 10);
        $cleanup_interval = (int) Config::get('cache_cleanup_interval', Config::cache_cleanup_interval);
        $now = time();
        if ($now - $this->last_cache_purge >= $cleanup_interval && rand(1, 100) <= $cleanup_probability) {
            $this->last_cache_purge = $now;
            $this->purge_expired();
        }

        $entry = [
            'data' => self::copy_rows($data),
            'time' => time(),
            'tags' => array_values(array_unique(array_map('strval', $tags))),
            'tables' => array_values(array_unique(array_map(fn ($t) => strtolower(trim((string)$t)), $tables))),
        ];
        if ($this->store !== null) {
            // Store'a yazılamayan kaydın sürüm görüntüsü yoktur; süreç içinde de tutulmaz, yoksa diğer
            // süreçlerin geçersiz kılması bu kayıtta hiç doğrulanamazdı
            $versions = $this->shared_store_ready()
                ? $this->store->put($key, $entry, $this->ttl_for($entry['tables']))
                : null;
            if ($versions === null) {
                return false;
            }
            $entry['versions'] = $versions;
        }
        $this->remember_locally($key, $entry);

        return true;
    }

    public function get(string $key, bool $verify_local): mixed
    {
        // Bekleyen geçersiz kılmalar yazılamadıysa ne paylaşılan ne süreç içi kayıt güvenilirdir
        if ($this->store !== null && ! $this->shared_store_ready()) {
            $this->misses++;

            return null;
        }

        if (! isset($this->entries[$key])) {
            $shared = $this->store?->get($key);
            if ($shared !== null && $this->is_valid($shared['time'], $shared['tables'])) {
                $this->remember_locally($key, $shared);
                $this->hits++;

                return self::copy_rows($shared['data']);
            }

            $this->misses++;

            return null;
        }

        $cached = $this->entries[$key];

        if (! $this->is_valid($cached['time'], $cached['tables']) || ! $this->local_entry_is_current($cached, $verify_local)) {
            $this->remove_entry($key);
            $this->misses++;

            return null;
        }

        // LRU: sona taşı
        unset($this->entries[$key]);
        $this->entries[$key] = $cached;
        $this->hits++;

        return self::copy_rows($cached['data']);
    }

    /**
     * Satır nesnelerinin kopyası: çağıranın sonuç üzerinde yaptığı değişiklik cache'teki kaydı bozmaz.
     */
    private static function copy_rows(mixed $data): mixed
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
    private function is_valid(int $cache_time, array $tables = []): bool
    {
        return (time() - $cache_time) <= $this->ttl_for($tables);
    }

    /**
     * Kayıt TTL'i: tabloların en kısa TTL'i (override'ı olmayan tablo için QUERY_CACHE_TIMEOUT).
     */
    private function ttl_for(array $tables): int
    {
        $ttls = [];
        foreach ($tables as $table) {
            $ttls[] = $this->ttl_overrides[strtolower(trim($table))] ?? $this->timeout;
        }

        return $ttls === [] ? $this->timeout : min($ttls);
    }

    /**
     * Kaydı process içi LRU cache'e ve tablo/tag eşlemelerine ekler.
     *
     * @param array{data: mixed, time: int, tags: list<string>, tables: list<string>, versions?: array<string, mixed>|null} $entry
     */
    private function remember_locally(string $key, array $entry): void
    {
        $this->remove_entry($key);

        $limit = max(1, $this->size_limit);
        while (count($this->entries) >= $limit) {
            $this->evict_oldest();
        }

        $this->entries[$key] = $entry;
        foreach ($entry['tags'] as $tag) {
            $this->tag_to_keys[$tag][$key] = true;
        }
        foreach ($entry['tables'] as $table) {
            $this->table_to_keys[$table][$key] = true;
        }
    }

    /**
     * Paylaşılan store varken süreç içi kayıt başka bir sürecin geçersiz kılmasından sonra
     * kullanılmamalı (#103). Store'a yazılamamış (sürüm görüntüsü olmayan) kayıt doğrulanamaz.
     *
     * @param array{data: mixed, time: int, tags: list<string>, tables: list<string>, versions?: array<string, mixed>|null} $entry
     */
    private function local_entry_is_current(array $entry, bool $verify_local): bool
    {
        if ($this->store === null || ! isset($entry['versions'])) {
            return true;
        }
        if (! $verify_local) {
            return true;
        }

        return $this->store->is_current($entry['tables'], $entry['tags'], $entry['versions']);
    }

    /**
     * Süresi dolmuş cache girişlerini temizler
     */
    private function purge_expired(): void
    {
        foreach ($this->entries as $key => $entry) {
            if (! $this->is_valid($entry['time'], $entry['tables'])) {
                $this->remove_entry($key);
            }
        }
    }

    /**
     * Önbelleği temizler
     */
    public function clear(): void
    {
        $this->entries = [];
        $this->hits = 0;
        $this->misses = 0;
        $this->tag_to_keys = [];
        $this->table_to_keys = [];
    }

    /**
     * Event-based invalidation: Belirli bir tabloyu etkileyen tüm cache'leri temizler
     *
     * @param string|array $tables Tablo adı veya tablo adları dizisi
     */
    public function invalidate_tables(string|array $tables, bool $in_transaction): void
    {
        $normalized = [];
        foreach ($this->with_dependents((array) $tables) as $table) {
            $normalized[] = $table;
            foreach (array_keys($this->table_to_keys[$table] ?? []) as $key) {
                $this->remove_entry((string)$key);
            }
            unset($this->table_to_keys[$table]);
        }
        $this->store_invalidate('tables', $normalized);
        if ($this->store !== null && $in_transaction) {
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
    public function set_dependency(string $table, array $depends_on): void
    {
        $table = strtolower(trim($table));
        foreach ($depends_on as $source) {
            $source = strtolower(trim((string) $source));
            if ($source !== '' && $source !== $table) {
                $this->dependents[$source][$table] = true;
            }
        }
    }

    /**
     * @return array<string, list<string>> tablo => ona bağımlı tablolar
     */
    public function dependencies(): array
    {
        return array_map(static fn (array $dependents) => array_map('strval', array_keys($dependents)), $this->dependents);
    }

    /**
     * Tabloları ve onlara (dolaylı olarak da) bağımlı tabloları küçük harfli liste olarak döndürür.
     *
     * @param array<int|string, mixed> $tables
     * @return list<string>
     */
    public function with_dependents(array $tables): array
    {
        $result = [];
        $queue = array_map(static fn ($t) => strtolower(trim((string) $t)), array_values($tables));
        while ($queue !== []) {
            $table = array_shift($queue);
            if (isset($result[$table])) {
                continue;
            }
            $result[$table] = true;
            foreach (array_keys($this->dependents[$table] ?? []) as $dependent) {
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
    public function invalidate_tags(string|array $tags): void
    {
        $normalized = [];
        foreach ((array)$tags as $tag) {
            $tag = (string)$tag;
            $normalized[] = $tag;
            foreach (array_keys($this->tag_to_keys[$tag] ?? []) as $key) {
                $this->remove_entry((string)$key);
            }
            unset($this->tag_to_keys[$tag]);
        }
        $this->store_invalidate('tags', $normalized);
    }

    /**
     * Cache entry'sini ve tüm tablo/tag eşlemelerini kaldırır.
     */
    private function remove_entry(string $key): void
    {
        if (! isset($this->entries[$key])) {
            return;
        }

        $entry = $this->entries[$key];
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

        unset($this->entries[$key]);
    }

    /**
     * Tüm cache'i temizler; paylaşılan store varsa oradaki kayıtlar da geçersiz olur.
     */
    public function invalidate_all(bool $in_transaction): void
    {
        $this->clear();
        $this->store_invalidate('all', []);
        if ($this->store !== null && $in_transaction) {
            $this->deferred_store_all = true;
        }
    }

    /**
     * Paylaşılan store'a yazılamamış (yeniden denenecek) geçersiz kılma var mı?
     */
    public function has_pending_invalidation(): bool
    {
        return $this->pending_store_all || $this->pending_store_tables !== [] || $this->pending_store_tags !== [];
    }

    /**
     * @return array{0: 'tables'|'tags'|'all', 1: list<string>}|null
     */
    public function take_failure(): ?array
    {
        [$failure, $this->failure] = [$this->failure, null];

        return $failure;
    }

    /**
     * Transaction içindeki yazmalar store'u hemen geçersiz kılar; ancak commit'e kadar başka
     * süreçler eski veriyi yeniden cache'leyebilir. Commit sonrası aynı kapsamlar tekrar
     * geçersiz kılınır; rollback'te yalnızca kayıt silinir.
     */
    public function flush_deferred(bool $committed): void
    {
        $tables = array_keys($this->deferred_store_tables);
        $all = $this->deferred_store_all;
        $this->deferred_store_tables = [];
        $this->deferred_store_all = false;

        if (! $committed || $this->store === null) {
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
        $store = $this->store;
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
        $this->failure = [$kind, $names];
    }

    /**
     * Paylaşılan store kullanılabilir mi? Bekleyen geçersiz kılmalar varsa önce onlar yazılır;
     * yazılamazsa store bu çağrıda kullanılmaz (bayat kayıt okunmaz, yeni kayıt yazılmaz).
     */
    private function shared_store_ready(): bool
    {
        $store = $this->store;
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
    private function evict_oldest(): void
    {
        $oldest_key = array_key_first($this->entries);
        if ($oldest_key !== null) {
            $this->remove_entry((string)$oldest_key);
        }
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
        $this->ttl_overrides[$table] = max(0, $ttl_seconds);
    }

    /**
     * Tablo TTL ayarını kaldırır (default TTL kullanılır)
     *
     * @param string $table Tablo adı
     */
    public function remove_table_ttl(string $table): void
    {
        $table = strtolower(trim($table));
        unset($this->ttl_overrides[$table]);
    }

    /**
     * Tüm tablo TTL ayarlarını döndürür
     *
     * @return array Tablo adı => TTL (saniye)
     */
    public function table_ttls(): array
    {
        return $this->ttl_overrides;
    }

    /**
     * @return array{enabled: bool, size: int, limit: int, hits: int, misses: int, hit_rate: float, timeout: int, tracked_tables: int, tracked_tags: int}
     */
    public function stats(): array
    {
        $total_requests = $this->hits + $this->misses;
        $hit_rate = $total_requests > 0 ? ($this->hits / $total_requests) * 100 : 0;

        return [
            'enabled' => $this->enabled,
            'size' => count($this->entries),
            'limit' => $this->size_limit,
            'hits' => $this->hits,
            'misses' => $this->misses,
            'hit_rate' => round($hit_rate, 2),
            'timeout' => $this->timeout,
            'tracked_tables' => count($this->table_to_keys),
            'tracked_tags' => count($this->tag_to_keys),
        ];
    }
}
