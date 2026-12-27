<?php

namespace nsql\database\schema\grammar;

use nsql\database\Nsql;
use PDO;

/**
 * SQLite kolon tanımını ve yabancı anahtarları değiştiremez: yeni tablo kurulur, satırlar kopyalanır, eskisi silinip yenisi onun
 * adını alır. Adımlar çağıranın transaction'ı içinde çalışmalıdır.
 *
 * Yabancı anahtarlar açıkken referans verilen tabloyu silmek ON DELETE CASCADE ile çocuk satırları da siler.
 * Bu yüzden önce kapatılır; transaction içinde kapatılamadığından o durumda işlem reddedilir.
 *
 * @internal
 */
final class SqliteTableRebuilder
{
    public function __construct(private Nsql $db)
    {
    }

    /**
     * @param \Closure(): void $apply
     * @param bool $self_referencing Tabloya kendine referans eklenecek: şemada henüz görünmez, ama eski tabloyu
     *                               silmek yeni tablodaki satırları CASCADE ile yok ederdi
     */
    public function guard(string $table, \Closure $apply, bool $self_referencing = false): void
    {
        if (! $this->foreign_keys_enabled() || (! $self_referencing && $this->referencing_tables($table) === [])) {
            $apply();

            return;
        }

        $this->pdo()->exec('PRAGMA foreign_keys = OFF');
        if ($this->foreign_keys_enabled()) {
            throw new \LogicException(
                "SQLite yeniden kurma: {$table} yabancı anahtarla referans veriliyor ve açık bir transaction içinde "
                . 'güvenle yeniden kurulamaz. Migration\'da within_transaction() false döndürmelidir.'
            );
        }

        try {
            $apply();
        } finally {
            $this->pdo()->exec('PRAGMA foreign_keys = ON');
        }
    }

    /**
     * @param array<string, string> $definitions kolon adı => yeni kolon tanımı
     * @param list<array{columns: list<string>, on: string, references: list<string>, name: string, on_delete: ?string, on_update: ?string, clause: string}> $added
     * @param list<string> $dropped silinecek yabancı anahtar kısıtlarının adları
     */
    public function rebuild(string $table, array $definitions = [], array $added = [], array $dropped = []): void
    {
        $stored = $this->rows("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name = ? COLLATE NOCASE", [$table]);
        if ($stored === []) {
            throw new \InvalidArgumentException("Tablo bulunamadı: {$table}");
        }
        ['name' => $table, 'sql' => $sql] = $stored[0];
        if (preg_match('/^\s*CREATE\s+VIRTUAL\s/i', $sql) === 1) {
            throw new \LogicException("SQLite yeniden kurma: sanal tablo yeniden kurulamaz: {$table}");
        }

        $quoted = $this->quote($table);
        $columns = $this->rows("PRAGMA table_xinfo({$quoted})");
        $parsed = SqliteTableSql::parse($sql);
        $changed = [];
        foreach ($definitions as $name => $definition) {
            $column = current(array_filter($columns, fn (array $c): bool => strcasecmp($c['name'], $name) === 0));
            if ($column === false) {
                throw new \InvalidArgumentException("Kolon bulunamadı: {$table}.{$name}");
            }
            if ((int) $column['pk'] > 0) {
                throw new \LogicException("Otomatik artan ya da birincil anahtar kolonu change() ile değiştirilemez: {$name}");
            }
            $parsed->replace_column($name, $definition);
            $changed[] = strtolower($name);
        }
        foreach ($dropped as $name) {
            $parsed->remove_foreign_key($name);
        }
        $signatures = [];
        $names = [];
        foreach ($added as $key) {
            if ($this->rows("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? COLLATE NOCASE", [$key['on']]) === []) {
                throw new \InvalidArgumentException("Referans verilen tablo bulunamadı: {$key['on']}");
            }
            // SQLite yinelenen kısıt adını kabul eder; drop_foreign() yalnızca birini silerdi
            if ($parsed->has_constraint($key['name']) || in_array(strtolower($key['name']), $names, true)) {
                throw new \LogicException("SQLite yeniden kurma: kısıt adı zaten kullanılıyor: {$key['name']}");
            }
            $names[] = strtolower($key['name']);
            $parsed->add_constraint($key['clause']);
            $signatures[] = self::signature(
                $key['on'],
                $key['columns'],
                $key['references'],
                $key['on_update'] ?? 'NO ACTION',
                $key['on_delete'] ?? 'NO ACTION'
            );
        }

        $dependents = array_column($this->rows(
            "SELECT sql FROM sqlite_master WHERE type IN ('index', 'trigger') AND tbl_name = ? COLLATE NOCASE"
            . ' AND sql IS NOT NULL',
            [$table]
        ), 'sql');
        $sequence = $this->sequence($table);
        $related = array_unique([$table, ...$this->referencing_tables($table)]);
        $violations = $this->violations($related);
        $unchanged = $this->unchanged_columns($quoted, $changed);
        $foreign_keys = array_values($this->foreign_keys($table));

        $temp = $this->quote('_nsql_rebuild_' . $table);
        $this->db->query($parsed->create_sql($temp));
        $this->copy($quoted, $temp, $columns, $parsed->without_rowid());

        $this->db->query("DROP TABLE {$quoted}");
        $this->rename($temp, $quoted);
        if ($sequence !== null) {
            $this->restore_sequence($table, $sequence);
        }
        foreach ($dependents as $statement) {
            $this->db->query($statement);
        }

        $rebuilt = array_values($this->foreign_keys($table));
        if (
            $this->unchanged_columns($quoted, $changed) !== $unchanged
            || count($rebuilt) !== count($foreign_keys) - count($dropped) + count($signatures)
            || self::without(self::without($rebuilt, $signatures), $foreign_keys) !== []
        ) {
            throw new \LogicException("SQLite yeniden kurma: yeniden kurulan {$table} eskisiyle eşleşmiyor.");
        }
        foreach ($this->violations($related) as $violation => $count) {
            // Eklenen anahtarda tek ihlal bile reddedilir; diğerlerinde yalnızca yenileri
            $new_key = in_array($violation, array_map(fn (string $s): string => "{$table}|{$s}", $signatures), true);
            if ($count > ($new_key ? 0 : ($violations[$violation] ?? 0))) {
                throw new \LogicException("SQLite yeniden kurma: {$table} için yabancı anahtar ihlali oluşuyor.");
            }
        }
    }

    /** @return array<int, string> PRAGMA'daki anahtar numarası => numaradan bağımsız imza */
    private function foreign_keys(string $table): array
    {
        $keys = [];
        foreach ($this->rows('PRAGMA foreign_key_list(' . $this->quote($table) . ')') as $row) {
            $keys[$row['id']][(int) $row['seq']] = $row;
        }

        return array_map(function (array $parts): string {
            ksort($parts);

            return self::signature(
                $parts[0]['table'],
                array_column($parts, 'from'),
                array_column($parts, 'to'),
                $parts[0]['on_update'],
                $parts[0]['on_delete']
            );
        }, $keys);
    }

    /**
     * @param array<int, ?string> $from
     * @param array<int, ?string> $to
     */
    private static function signature(string $parent, array $from, array $to, string $on_update, string $on_delete): string
    {
        return strtolower($parent . '(' . implode(',', $from) . '>' . implode(',', $to) . ") {$on_update}/{$on_delete}");
    }

    /**
     * Yinelenenleri de sayan küme farkı
     *
     * @param list<string> $items
     * @param list<string> $remove
     * @return list<string>
     */
    private static function without(array $items, array $remove): array
    {
        foreach ($remove as $value) {
            $at = array_search($value, $items, true);
            if ($at !== false) {
                unset($items[$at]);
            }
        }

        return array_values($items);
    }

    /**
     * Üretilen kolonlar kopyalanmaz. rowid korunur (FTS gibi dış yapılar ona bağlanabilir).
     *
     * @param list<array<string, mixed>> $columns
     */
    private function copy(string $from, string $to, array $columns, bool $without_rowid): void
    {
        $names = [];
        foreach ($columns as $column) {
            if ((int) $column['hidden'] === 0) {
                $names[] = $this->quote($column['name']);
            }
        }
        if (! $without_rowid) {
            $taken = array_map(fn (array $c): string => strtolower($c['name']), $columns);
            $rowid = array_values(array_diff(['rowid', '_rowid_', 'oid'], $taken))[0] ?? null;
            if ($rowid !== null) {
                array_unshift($names, $rowid);
            }
        }
        $list = implode(', ', $names);
        $this->db->query("INSERT INTO {$to} ({$list}) SELECT {$list} FROM {$from}");

        // ON CONFLICT IGNORE / REPLACE taşıyan bir kısıt satırları hata vermeden düşürebilir
        $expected = $this->rows("SELECT COUNT(*) AS n FROM {$from}")[0]['n'];
        $copied = $this->rows("SELECT COUNT(*) AS n FROM {$to}")[0]['n'];
        if ((int) $expected !== (int) $copied) {
            throw new \LogicException("SQLite change(): {$expected} satırın yalnızca {$copied} tanesi kopyalanabildi.");
        }
    }

    /**
     * legacy_alter_table: yeniden adlandırma, bu tabloyu anan view ve trigger'ları silinmiş tablo yüzünden
     * hata saymasın.
     */
    private function rename(string $from, string $to): void
    {
        $previous = (int) $this->rows('PRAGMA legacy_alter_table')[0]['legacy_alter_table'];
        $this->pdo()->exec('PRAGMA legacy_alter_table = ON');
        try {
            $this->db->query("ALTER TABLE {$from} RENAME TO {$to}");
        } finally {
            $this->pdo()->exec('PRAGMA legacy_alter_table = ' . $previous);
        }
    }

    /** AUTOINCREMENT sayacı; tablonun sayacı yoksa null */
    private function sequence(string $table): ?int
    {
        if ($this->rows("SELECT 1 FROM sqlite_master WHERE name = 'sqlite_sequence'") === []) {
            return null;
        }
        $row = $this->rows('SELECT seq FROM sqlite_sequence WHERE name = ? COLLATE NOCASE', [$table]);

        return $row === [] ? null : (int) $row[0]['seq'];
    }

    private function restore_sequence(string $table, int $sequence): void
    {
        $this->pdo()->prepare('DELETE FROM sqlite_sequence WHERE name = ? COLLATE NOCASE')->execute([$table]);
        $this->pdo()->prepare('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)')->execute([$table, $sequence]);
    }

    /**
     * @param list<string> $changed küçük harfli kolon adları
     * @return list<array<string, mixed>>
     */
    private function unchanged_columns(string $quoted_table, array $changed): array
    {
        return array_values(array_filter(
            $this->rows("PRAGMA table_xinfo({$quoted_table})"),
            fn (array $column): bool => ! in_array(strtolower($column['name']), $changed, true)
        ));
    }

    /**
     * Yalnızca ilgili tablolar denetlenir: veritabanının başka yerindeki bozuk bir yabancı anahtar
     * ("foreign key mismatch") işlemi engellemesin.
     *
     * @param array<int, string> $tables
     * @return array<string, int> "tablo|anahtar imzası" => ihlal sayısı
     */
    private function violations(array $tables): array
    {
        $violations = [];
        foreach ($tables as $table) {
            $keys = $this->foreign_keys($table);
            foreach ($this->rows('PRAGMA foreign_key_check(' . $this->quote($table) . ')') as $row) {
                $violation = $table . '|' . $keys[$row['fkid']];
                $violations[$violation] = ($violations[$violation] ?? 0) + 1;
            }
        }

        return $violations;
    }

    /** @phpstan-impure PRAGMA ile değişir */
    private function foreign_keys_enabled(): bool
    {
        return (int) $this->rows('PRAGMA foreign_keys')[0]['foreign_keys'] === 1;
    }

    /**
     * Yabancı anahtarı bu tabloya işaret eden tablolar (kendisi dahil olabilir)
     *
     * @return list<string>
     */
    private function referencing_tables(string $table): array
    {
        $tables = [];
        foreach ($this->rows("SELECT name FROM sqlite_master WHERE type = 'table'") as ['name' => $name]) {
            foreach ($this->rows('PRAGMA foreign_key_list(' . $this->quote($name) . ')') as $key) {
                if (strcasecmp($key['table'], $table) === 0) {
                    $tables[] = $name;

                    break;
                }
            }
        }

        return $tables;
    }

    /**
     * Şema okumaları cache'e ve sorgu olaylarına girmeden, açık imleç bırakmadan yapılır.
     *
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $params = []): array
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);

        return array_values($statement->fetchAll(PDO::FETCH_ASSOC));
    }

    private function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    private function pdo(): PDO
    {
        $this->db->ensure_connection();

        return $this->db->get_pdo() ?? throw new \RuntimeException('Veritabanı bağlantısı yok.');
    }
}
