<?php

namespace nsql\database\cache;

use PDOStatement;

/**
 * Bir bağlantının hazırlanmış statement'ları için LRU / LFU önbellek.
 *
 * Nsql'e geri referans tutmaz; ayara bağlı değerler çağrıda verilir.
 */
final class StatementCache
{
    /** Sabit kapasite (STATEMENT_CACHE_LIMIT) */
    public int $limit = 100;
    public bool $lfu = false;
    /** Dinamik boyutlandırma açıkken geçerli kapasite */
    private int $base_limit = 50;
    /** @var array<string, PDOStatement> */
    private array $statements = [];
    /** @var array<string, float> */
    private array $usage = [];
    /** @var array<string, int> LFU için kullanım sıklığı */
    private array $frequency = [];
    private int $hits = 0;
    private int $misses = 0;

    /**
     * @param int|null $memory_warning Verilirse kapasite bellek kullanımına göre ayarlanır (dinamik mod)
     */
    public function put(string $key, PDOStatement $stmt, ?int $memory_warning = null): void
    {
        if ($memory_warning !== null) {
            $this->adjust_base_limit($memory_warning);
        }

        // Ekleme sırası = LRU sırası
        unset($this->statements[$key]);
        $this->statements[$key] = $stmt;
        $this->usage[$key] = microtime(true);

        // LFU için frequency başlat
        if ($this->lfu && !isset($this->frequency[$key])) {
            $this->frequency[$key] = 0;
        }

        // Kapasite aşıldıysa en az kullanılanı çıkar
        $current_limit = max(1, $memory_warning !== null ? $this->base_limit : $this->limit);
        while (count($this->statements) > $current_limit) {
            if ($this->lfu) {
                $this->evict_least_frequently_used();
            } else {
                $this->evict_least_recently_used();
            }
        }
    }

    /** İstatistiği ve LRU sırasını değiştirmeden bakar */
    public function has(string $key): bool
    {
        return isset($this->statements[$key]);
    }

    public function get(string $key): ?PDOStatement
    {
        if (! isset($this->statements[$key])) {
            $this->misses++;

            return null;
        }

        $this->usage[$key] = microtime(true);

        if ($this->lfu) {
            $this->frequency[$key] = ($this->frequency[$key] ?? 0) + 1;
        }

        // LRU: sona taşı
        $stmt = $this->statements[$key];
        unset($this->statements[$key]);
        $this->statements[$key] = $stmt;
        $this->hits++;

        return $stmt;
    }

    public function clear(): void
    {
        $this->statements = [];
        $this->usage = [];
        $this->frequency = [];
        $this->hits = 0;
        $this->misses = 0;
    }

    /**
     * @return array{size: int, limit: int, base_limit: int, hits: int, misses: int, hit_rate: float, algorithm: 'LRU'|'LFU'}
     */
    public function stats(bool $dynamic): array
    {
        $total_requests = $this->hits + $this->misses;
        $hit_rate = $total_requests > 0 ? ($this->hits / $total_requests) * 100 : 0;

        return [
            'size' => count($this->statements),
            'limit' => $dynamic ? $this->base_limit : $this->limit,
            'base_limit' => $this->base_limit,
            'hits' => $this->hits,
            'misses' => $this->misses,
            'hit_rate' => round($hit_rate, 2),
            'algorithm' => $this->lfu ? 'LFU' : 'LRU',
        ];
    }

    /**
     * En az kullanılan statement cache girişini çıkarır (O(1) complexity)
     */
    private function evict_least_recently_used(): void
    {
        $oldest_key = array_key_first($this->statements);
        if ($oldest_key !== null) {
            unset(
                $this->statements[$oldest_key],
                $this->usage[$oldest_key],
                $this->frequency[$oldest_key]
            );
        }
    }

    /**
     * En az sıklıkla kullanılan statement'ı çıkarır (LFU algoritması)
     */
    private function evict_least_frequently_used(): void
    {
        if (empty($this->statements)) {
            return;
        }

        // En düşük frequency'ye sahip key'i bul
        $min_frequency = PHP_INT_MAX;
        $evict_key = null;

        foreach ($this->frequency as $key => $frequency) {
            if (!isset($this->statements[$key])) {
                continue;
            }

            // Aynı frequency'de ise en eski erişim zamanını kullan
            if (
                $frequency < $min_frequency ||
                ($frequency === $min_frequency && $evict_key !== null &&
                 ($this->usage[$key] ?? 0) < ($this->usage[$evict_key] ?? 0))
            ) {
                $min_frequency = $frequency;
                $evict_key = $key;
            }
        }

        if ($evict_key !== null) {
            unset(
                $this->statements[$evict_key],
                $this->usage[$evict_key],
                $this->frequency[$evict_key]
            );
        }
    }

    private function adjust_base_limit(int $memory_warning): void
    {
        $usage_ratio = memory_get_usage(true) / $memory_warning;

        // Memory kullanımı yüksekse cache limit'i azalt
        if ($usage_ratio > 0.75) {
            $this->base_limit = max(10, (int)($this->base_limit * 0.7));
        } elseif ($usage_ratio < 0.4) {
            // Memory kullanımı düşükse cache limit'i artır
            $this->base_limit = min(200, (int)($this->base_limit * 1.2));
        }
    }
}
