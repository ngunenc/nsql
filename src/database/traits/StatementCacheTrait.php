<?php

namespace nsql\database\traits;

use nsql\database\cache\StatementCache;
use PDOStatement;

/**
 * Nsql'in statement önbelleği API'si; durum ve tahliye StatementCache içindedir.
 */
trait StatementCacheTrait
{
    private ?StatementCache $statements = null;

    /**
     * İlk kullanımda oluşturulur: constructor çalışmadan üretilen örneklerde de (test çiftleri) güvenli.
     */
    private function statements(): StatementCache
    {
        return $this->statements ??= new StatementCache();
    }

    /**
     * Kopyalanan Nsql kendi statement önbelleğiyle devam eder.
     */
    public function __clone()
    {
        if ($this->statements !== null) {
            $this->statements = clone $this->statements;
        }
    }

    /**
     * Statement cache anahtarı oluşturur
     */
    private function get_statement_cache_key(string $sql, array $params): string
    {
        return md5($sql . '|' . serialize(array_keys($params)) . '|' . serialize(array_map('gettype', $params)));
    }

    private function add_to_statement_cache(string $key, PDOStatement $stmt): void
    {
        $memory_warning = $this->setting('statement_cache_dynamic_size', false)
            ? $this->memory_thresholds()['warning']
            : null;

        $this->statements()->put($key, $stmt, $memory_warning);
    }

    private function get_from_statement_cache(string $key): ?PDOStatement
    {
        return $this->statements()->get($key);
    }

    /**
     * Statement önbelleğini temizler
     */
    public function clear_statement_cache(): void
    {
        $this->statements()->clear();
    }

    /**
     * LFU algoritmasını etkinleştir/devre dışı bırak
     *
     * @param bool $enabled LFU algoritması aktif edilsin mi?
     */
    public function set_lfu_algorithm(bool $enabled): void
    {
        $this->statements()->lfu = $enabled;
    }

    /**
     * Statement cache istatistiklerini döndürür
     *
     * @return array{
     *     size: int,
     *     limit: int,
     *     base_limit: int,
     *     hits: int,
     *     misses: int,
     *     hit_rate: float,
     *     algorithm: 'LRU'|'LFU'
     * }
     */
    public function get_statement_cache_stats(): array
    {
        return $this->statements()->stats((bool) $this->setting('statement_cache_dynamic_size', false));
    }
}
