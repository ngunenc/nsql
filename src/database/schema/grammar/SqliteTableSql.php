<?php

namespace nsql\database\schema\grammar;

/**
 * sqlite_master'daki CREATE TABLE metnini yalnızca istenen kolon tanımlarını değiştirecek kadar ayrıştırır.
 * Geri kalan her şey (kısıtlar, yorumlar, tablo seçenekleri) metin olarak aynen korunur.
 *
 * @internal
 */
final class SqliteTableSql
{
    private const TOKEN = '/(?<skip>\s++|--[^\n]*+|\/\*.*?(?:\*\/|$))'
        . '|(?<quoted>\'[^\']*+(?:\'\'[^\']*+)*+\'|"[^"]*+(?:""[^"]*+)*+"|`[^`]*+(?:``[^`]*+)*+`|\[[^\]]*+\])'
        . '|(?<word>[A-Za-z0-9_$\x80-\xff]++)'
        . '|(?<punct>.)/s';

    private const TABLE_CONSTRAINTS = ['CONSTRAINT', 'PRIMARY', 'UNIQUE', 'CHECK', 'FOREIGN'];

    /** Yeni tanım bunları ifade edemez; sessizce düşmesin diye değişiklik reddedilir */
    private const UNPRESERVABLE = ['PRIMARY', 'UNIQUE', 'CHECK', 'REFERENCES', 'COLLATE', 'GENERATED', 'AS', 'CONFLICT'];

    /** @var array<int, array{int, string}> başlangıç => [uzunluk, yeni metin] */
    private array $replacements = [];

    /**
     * @param list<list<array{string, int, string}>> $segments gövdenin üst düzey virgülle ayrılmış parçaları
     * @param list<string> $options kapanış parantezinden sonraki sözcükler
     */
    private function __construct(
        private string $sql,
        private int $body_start,
        private array $segments,
        private array $options
    ) {
    }

    public static function parse(string $sql): self
    {
        if (preg_match_all(self::TOKEN, $sql, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            throw new \LogicException('Tablo tanımı ayrıştırılamadı: ' . preg_last_error_msg());
        }

        $depth = 0;
        $start = null;
        $closed = false;
        $segments = [[]];
        $options = [];
        foreach ($matches as $match) {
            [$text, $offset] = $match[0];
            if (($match['skip'][1] ?? -1) >= 0) {
                continue;
            }
            $kind = ($match['quoted'][1] ?? -1) >= 0 ? 'quoted' : (($match['word'][1] ?? -1) >= 0 ? 'word' : 'punct');

            if ($closed) {
                $options[] = strtoupper($text);

                continue;
            }
            if ($start === null) {
                if ($text === '(') {
                    $start = $offset;
                    $depth = 1;
                }

                continue;
            }
            if ($text === '(') {
                $depth++;
            } elseif ($text === ')' && --$depth === 0) {
                $closed = true;

                continue;
            } elseif ($text === ',' && $depth === 1) {
                $segments[] = [];

                continue;
            }
            $segments[array_key_last($segments)][] = [$text, $offset, $kind];
        }

        if ($start === null || ! $closed) {
            throw new \LogicException('Tablo tanımı ayrıştırılamadı.');
        }

        return new self($sql, $start, $segments, $options);
    }

    public function without_rowid(): bool
    {
        return str_contains(implode(' ', $this->options), 'WITHOUT ROWID');
    }

    public function replace_column(string $name, string $definition): void
    {
        foreach ($this->segments as $tokens) {
            if ($tokens === [] || ! self::names_column($tokens[0], $name)) {
                continue;
            }
            foreach (array_slice($tokens, 1) as [$text, , $kind]) {
                if ($kind === 'word' && in_array(strtoupper($text), self::UNPRESERVABLE, true)) {
                    throw new \LogicException(
                        "SQLite change(): {$name} kolonundaki " . strtoupper($text) . ' korunamaz; tabloyu elle taşıyın.'
                    );
                }
            }
            $from = $tokens[0][1];
            $last = $tokens[array_key_last($tokens)];
            $this->replacements[$from] = [$last[1] + strlen($last[0]) - $from, $definition];

            return;
        }

        throw new \LogicException("SQLite change(): kolon tanımı bulunamadı: {$name}");
    }

    public function create_sql(string $quoted_table): string
    {
        $sql = $this->sql;
        // Sondan başa: önceki konumlar kaymaz
        krsort($this->replacements);
        foreach ($this->replacements as $from => [$length, $definition]) {
            $sql = substr_replace($sql, $definition, $from, $length);
        }

        return "CREATE TABLE {$quoted_table} " . substr($sql, $this->body_start);
    }

    /** @param array{string, int, string} $token */
    private static function names_column(array $token, string $name): bool
    {
        [$text, , $kind] = $token;
        if ($kind === 'word') {
            return ! in_array(strtoupper($text), self::TABLE_CONSTRAINTS, true) && strcasecmp($text, $name) === 0;
        }

        return $kind === 'quoted' && strcasecmp(substr($text, 1, -1), $name) === 0;
    }
}
