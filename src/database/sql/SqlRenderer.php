<?php

namespace nsql\database\sql;

use nsql\database\QueryBuilder;
use nsql\database\traits\ParamTypeTrait;

/**
 * Sorgu parçalarını SQL metnine çevirir ve değerleri SQL'deki sırayla konumsal `?` olarak bağlar.
 * Her derleme için yeni örnek kullanılır.
 *
 * @internal
 */
final class SqlRenderer
{
    use ParamTypeTrait;

    /** @var list<array{value: mixed, type: int}> */
    private array $params = [];

    /**
     * @param \Closure(QueryBuilder, SqlRenderer): string $subquery alt sorguyu bu renderer ile derler
     */
    public function __construct(private readonly \Closure $subquery)
    {
    }

    /**
     * @return list<array{value: mixed, type: int}>
     */
    public function params(): array
    {
        return $this->params;
    }

    /**
     * @param list<list<string|array>> $parts
     */
    public function render_list(array $parts, string $glue): string
    {
        $rendered = [];
        foreach ($parts as $part) {
            $rendered[] = $this->render($part);
        }

        return implode($glue, $rendered);
    }

    /**
     * Sorgu parçasını SQL'e çevirir; değer, subquery ve raw binding'lere placeholder atar.
     *
     * @param list<string|array> $part
     */
    public function render(array $part): string
    {
        $sql = '';

        foreach ($part as $piece) {
            if (is_string($piece)) {
                $sql .= $piece;
                continue;
            }

            $sql .= match ($piece['kind']) {
                'value' => $this->bind($piece['value'], $piece['type']),
                'subquery' => '(' . ($this->subquery)($piece['builder'], $this) . ')',
                'raw' => $this->render_raw($piece['sql'], $piece['bindings']),
                default => throw new \LogicException('Bilinmeyen sorgu parçası'),
            };
        }

        return $sql;
    }

    /**
     * @param array<string, mixed> $bindings
     */
    private function render_raw(string $sql, array $bindings): string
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
        $rendered = preg_replace_callback(
            // İlk seçenek string literal'i olduğu gibi geçirir: içindeki `:ad` binding değildir
            '/\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|(?<!:):(' . implode('|', $names) . ')\b/s',
            function (array $m) use ($bindings, &$used): string {
                if (! isset($m[1])) {
                    return $m[0];
                }
                $value = $bindings[$m[1]];
                $used[$m[1]] = true;

                return $this->bind($value, $this->determine_param_type($value));
            },
            $sql
        );
        if ($rendered === null) {
            throw new \RuntimeException('Raw SQL işlenemedi: ' . preg_last_error_msg());
        }

        $unused = array_diff(array_map('strval', array_keys($bindings)), array_keys($used));
        if ($unused !== []) {
            throw new \InvalidArgumentException('Raw SQL içinde kullanılmayan binding: :' . implode(', :', $unused));
        }

        return $rendered;
    }

    public function bind(mixed $value, int $type): string
    {
        // Parametre sırası SQL'deki sıradır: parçalar metin sırasıyla render edilir
        $this->params[] = ['value' => $value, 'type' => $type];

        return '?';
    }
}
