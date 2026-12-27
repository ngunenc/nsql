<?php

namespace nsql\database\traits;

use nsql\database\cache\AdapterSimpleCache;
use nsql\database\cache\QueryCache;
use nsql\database\cache\QueryCacheStore;
use nsql\database\cache\QueryCacheStoreFactory;
use nsql\database\sql\TableExtractor;
use Psr\SimpleCache\CacheInterface;

/**
 * Nsql'in query cache API'si. Durum QueryCache, tablo çıkarımı TableExtractor içindedir; burada
 * yalnızca Nsql'e ait bağlam (transaction, ayar, log, bağlantı kimliği) eklenir.
 */
trait CacheTrait
{
    private ?QueryCache $query_cache = null;
    private ?TableExtractor $table_extractor = null;

    /** @var list<array{query: string, params: array, tags: array, tables: array}> */
    private array $warm_queries = [];

    /** Transaction içinde cache bypass edilir; host sınıf (TransactionTrait) sağlar */
    abstract public function get_transaction_level(): int;

    /**
     * İlk kullanımda oluşturulur: constructor çalışmadan üretilen örneklerde de (test çiftleri) güvenli.
     */
    private function query_cache(): QueryCache
    {
        return $this->query_cache ??= new QueryCache();
    }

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
        return ($this->table_extractor ??= new TableExtractor())->extract($query);
    }

    /**
     * Query cache okunabilir/yazılabilir mi? Transaction içinde cache bypass edilir;
     * commit edilmemiş veri cache'e girmez, rollback sonrası eski kayıt dönmez.
     */
    private function query_cache_usable(): bool
    {
        return $this->query_cache()->enabled && $this->get_transaction_level() === 0;
    }

    /**
     * Yazma sorgusundan etkilenen tabloların cache'ini temizler.
     * Tablo tespit edilemezse tüm cache temizlenir.
     */
    private function invalidate_cache_for_write(string $sql): void
    {
        if (! $this->query_cache()->enabled) {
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

        $added = $this->query_cache()->add($key, $data, $tags, $tables);
        $this->report_store_failure();

        return $added;
    }

    /**
     * Önbellekten sorgu sonucunu getirir
     */
    private function get_from_query_cache(string $key): mixed
    {
        if (! $this->query_cache_usable()) {
            return null;
        }

        // Yerel kayıt doğrulaması yalnızca paylaşılan store varken anlamlı
        $verify = $this->query_cache()->store !== null ? $this->setting('query_cache_local_verify') : null;
        $cached = $this->query_cache()->get($key, $verify === null || (bool) $verify);
        $this->report_store_failure();

        return $cached;
    }

    /**
     * get_results() sonucunun cache'lenebileceği en fazla satır sayısı (#107).
     * QUERY_CACHE_MAX_ROWS tanımlı değilse QUERY_CACHE_SIZE_LIMIT (2.2 davranışı).
     */
    private function query_cache_max_rows(): int
    {
        $max_rows = $this->setting('query_cache_max_rows');

        return $max_rows === null || $max_rows === '' ? $this->query_cache()->size_limit : (int) $max_rows;
    }

    /**
     * Paylaşılan store adı: adaptör köprüsünde sürücü adı (redis, memcached), aksi halde sınıf adı.
     */
    private function query_cache_store_name(): ?string
    {
        $store = $this->query_cache()->store;
        if ($store === null) {
            return null;
        }

        $cache = $store->cache();

        return $cache instanceof AdapterSimpleCache ? $cache->adapter()->get_name() : get_class($cache);
    }

    /**
     * Query cache için paylaşılan PSR-16 arka ucu (Redis, Memcached, framework cache'i).
     * Process içi LRU birinci seviye olarak kalır; null = yalnızca process içi cache.
     */
    public function set_query_cache_store(?CacheInterface $cache, string $prefix = 'nsql_qc_'): static
    {
        $this->query_cache()->store = $cache !== null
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

    private function load_cache_config(): void
    {
        $this->query_cache()->enabled = (bool)\nsql\database\Config::get('query_cache_enabled', false);
        $this->query_cache()->timeout = (int)\nsql\database\Config::get('query_cache_timeout', 3600);
        $this->query_cache()->size_limit = (int)\nsql\database\Config::get('query_cache_size_limit', 100);

        if ($this->query_cache()->enabled) {
            $store = QueryCacheStoreFactory::from_config(
                fn (string $message) => $this->log_error($message, [], \nsql\database\logging\Logger::WARNING)
            );
            if ($store !== null) {
                $this->set_query_cache_store($store, (string)\nsql\database\Config::get('query_cache_prefix', 'nsql_qc_'));
            }
        }
    }

    /**
     * Önbelleği temizler
     */
    private function clear_query_cache(): void
    {
        $this->query_cache()->clear();
    }

    /**
     * Event-based invalidation: Belirli bir tabloyu etkileyen tüm cache'leri temizler
     *
     * @param string|array $tables Tablo adı veya tablo adları dizisi
     */
    public function invalidate_cache_by_table(string|array $tables): void
    {
        if (! $this->query_cache()->enabled) {
            return;
        }

        $this->query_cache()->invalidate_tables($tables, $this->get_transaction_level() > 0);
        $this->report_store_failure();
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
        $this->query_cache()->set_dependency($table, $depends_on);

        return $this;
    }

    /**
     * @return array<string, list<string>> tablo => ona bağımlı tablolar
     */
    public function get_cache_dependencies(): array
    {
        return $this->query_cache()->dependencies();
    }

    /**
     * Tabloları ve onlara (dolaylı olarak da) bağımlı tabloları küçük harfli liste olarak döndürür.
     *
     * @param array<int|string, mixed> $tables
     * @return list<string>
     */
    private function with_cache_dependents(array $tables): array
    {
        return $this->query_cache()->with_dependents($tables);
    }

    /**
     * Tag-based invalidation: Belirli bir tag'e sahip tüm cache'leri temizler
     *
     * @param string|array $tags Tag veya tag'ler dizisi
     */
    public function invalidate_cache_by_tag(string|array $tags): void
    {
        if (! $this->query_cache()->enabled) {
            return;
        }

        $this->query_cache()->invalidate_tags($tags);
        $this->report_store_failure();
    }

    /**
     * Tüm cache'i temizler; paylaşılan store varsa oradaki kayıtlar da geçersiz olur.
     */
    public function invalidate_all_cache(): void
    {
        $this->query_cache()->invalidate_all($this->get_transaction_level() > 0);
        $this->report_store_failure();
    }

    /**
     * Paylaşılan store'a yazılamamış (yeniden denenecek) geçersiz kılma var mı?
     */
    public function has_pending_cache_invalidation(): bool
    {
        return $this->query_cache()->has_pending_invalidation();
    }

    /**
     * Transaction içindeki yazmalar store'u hemen geçersiz kılar; ancak commit'e kadar başka
     * süreçler eski veriyi yeniden cache'leyebilir. Commit sonrası aynı kapsamlar tekrar
     * geçersiz kılınır; rollback'te yalnızca kayıt silinir.
     */
    private function flush_deferred_cache_invalidations(bool $committed): void
    {
        $this->query_cache()->flush_deferred($committed);
        $this->report_store_failure();
    }

    private function report_store_failure(): void
    {
        $failure = $this->query_cache()->take_failure();
        if ($failure === null) {
            return;
        }

        [$kind, $names] = $failure;
        $this->log_error(
            'Paylaşılan query cache geçersiz kılınamadı (' . $kind . '); bu süreç store\'u tekrar deneyene kadar kullanmıyor, '
            . 'diğer süreçler bu sürede bayat veri okuyabilir.',
            ['tables' => $names],
            \nsql\database\logging\Logger::WARNING
        );
    }

    /**
     * Cache istatistiklerini döndürür
     */
    public function get_cache_stats(): array
    {
        $stats = $this->query_cache()->stats();

        return [
            'enabled' => $stats['enabled'],
            'size' => $stats['size'],
            'limit' => $stats['limit'],
            'hits' => $stats['hits'],
            'misses' => $stats['misses'],
            'hit_rate' => $stats['hit_rate'],
            'timeout' => $stats['timeout'],
            'warm_queries_count' => count($this->warm_queries),
            'tracked_tables' => $stats['tracked_tables'],
            'tracked_tags' => $stats['tracked_tags'],
            'store' => $this->query_cache_store_name(),
        ];
    }

    /**
     * Cache warming için sorgu kaydeder. Yükleme Nsql::warm_cache() ile yapılır.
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
        $this->query_cache()->set_table_ttl($table, $ttl_seconds);
    }

    /**
     * Tablo TTL ayarını kaldırır (default TTL kullanılır)
     *
     * @param string $table Tablo adı
     */
    public function remove_table_ttl(string $table): void
    {
        $this->query_cache()->remove_table_ttl($table);
    }

    /**
     * Tüm tablo TTL ayarlarını döndürür
     *
     * @return array Tablo adı => TTL (saniye)
     */
    public function get_table_ttls(): array
    {
        return $this->query_cache()->table_ttls();
    }
}
