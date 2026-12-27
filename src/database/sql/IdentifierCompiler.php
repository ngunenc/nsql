<?php

namespace nsql\database\sql;

use nsql\database\Nsql;

/**
 * Tablo ve kolon argümanlarını doğrular, sürücüye göre quote eder.
 *
 * @internal
 */
final class IdentifierCompiler
{
    private const AGGREGATES = 'COUNT|SUM|AVG|MIN|MAX|GROUP_CONCAT';

    public function __construct(private readonly Nsql $db)
    {
    }

    /**
     * `ad`, `ad AS takma_ad` veya `ad takma_ad` → [ad, takma_ad|null].
     *
     * @return array{0: string, 1: string|null}
     */
    public function split_alias(string $reference): array
    {
        if (preg_match('/^\s*(\S+)\s+(?:AS\s+)?(\S+)\s*$/i', $reference, $m)) {
            return [$m[1], $this->unquote($m[2])];
        }

        return [trim($reference), null];
    }

    /**
     * Tablo referansını (isteğe bağlı takma adla) doğrular ve quote eder.
     */
    public function table_reference(string $reference): string
    {
        [$name, $alias] = $this->split_alias($reference);
        $compiled = $this->reference($name);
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
     * Kolon ifadesini doğrular ve quote edilmiş SQL'e çevirir.
     *
     * @param bool $allow_alias `ifade AS takma_ad` (yalnızca select)
     * @throws \InvalidArgumentException
     */
    public function column(string $column, bool $allow_alias = false): string
    {
        $column = trim($column);

        if ($column === '') {
            throw new \InvalidArgumentException('Sütun adı boş olamaz');
        }

        if (preg_match('/^(.+?)\s+AS\s+(\S+)$/is', $column, $m)) {
            if (! $allow_alias) {
                throw new \InvalidArgumentException('Geçersiz sütun ifadesi: ' . $this->excerpt($column));
            }

            return $this->expression(trim($m[1]), true)
                . ' AS ' . $this->db->quote_identifier($this->unquote($m[2]));
        }

        return $this->expression($column, $allow_alias);
    }

    /**
     * @param bool $allow_literal Tamsayı literal (ör. `SELECT 1`)
     */
    public function expression(string $expression, bool $allow_literal): string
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

            return $function . '(' . $distinct . $this->reference($m[3]) . ')';
        }

        return $this->reference($expression);
    }

    /**
     * `ad`, `tablo.ad` (isteğe bağlı backtick/çift tırnaklı parçalarla) doğrular ve quote eder.
     */
    public function reference(string $reference): string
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
    public function unquote(string $part): string
    {
        if (preg_match('/^([`"])(.*)\1$/s', $part, $m)) {
            return $m[2];
        }

        return $part;
    }

    public function excerpt(string $value): string
    {
        return substr($value, 0, 64);
    }
}
