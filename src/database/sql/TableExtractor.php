<?php

namespace nsql\database\sql;

/**
 * SQL metninden okunan / yazılan tablo adlarını çıkarır (query cache geçersiz kılma ve TTL için).
 */
final class TableExtractor
{
    /** @var array<string, list<string>> SQL => tablolar */
    private array $memo = [];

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
    public function extract(string $query): array
    {
        if (isset($this->memo[$query])) {
            return $this->memo[$query];
        }
        // Toplu yazmaların uzun SQL'i (binlerce placeholder) saklanmaz: bellek yerine yeniden ayrıştırma
        if (strlen($query) > 4096) {
            return $this->parse($query);
        }
        if (count($this->memo) >= 256) {
            unset($this->memo[array_key_first($this->memo)]);
        }

        return $this->memo[$query] = $this->parse($query);
    }

    /**
     * @return list<string>
     */
    private function parse(string $query): array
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
                $inner = $this->extract($m[1]);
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
}
