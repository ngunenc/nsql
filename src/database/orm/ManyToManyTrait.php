<?php

namespace nsql\database\orm;

use nsql\database\QueryBuilder;

/**
 * Model'in çoktan çoğa ilişkisi: pivot tablo üzerinden okuma ve yazma.
 *
 * Okuma JOIN kullanmaz (önce pivot, sonra ilişkili modelin query()'si): böylece query() ve scope
 * içindeki niteliksiz filtreler (soft delete, tenant) pivot kolonlarıyla karışmaz.
 *
 * @internal Yalnızca Model kullanır
 */
trait ManyToManyTrait
{
    /**
     * Relationship: belongsToMany.
     *
     * Varsayılanlar: pivot tablo iki sınıfın snake_case adının alfabetik birleşimi (`role_user`),
     * pivot anahtarları `<sınıf>_id`, yerel ve ilişkili anahtar birincil anahtarlar.
     *
     * @template T of Model
     * @param class-string<T> $related_class
     * @param (callable(QueryBuilder): mixed)|null $scope İlişkili tabloya uygulanan sıralama/filtre
     * @return list<T>
     * @throws \InvalidArgumentException İki pivot anahtarı aynıysa (kendine referans: ikisini de verin)
     */
    protected function belongs_to_many(
        string $related_class,
        ?string $pivot_table = null,
        ?string $foreign_pivot_key = null,
        ?string $related_pivot_key = null,
        ?string $local_key = null,
        ?string $related_key = null,
        ?callable $scope = null
    ): array {
        $own = Inflector::snake(self::short_name(static::class));
        $other = Inflector::snake(self::short_name($related_class));
        $names = [$own, $other];
        sort($names);

        $definition = [
            'type' => 'belongs_to_many',
            'related' => $related_class,
            'foreign_key' => $foreign_pivot_key ?? $own . '_id',
            'key' => $local_key,
            'scope' => $scope,
            'pivot' => $pivot_table ?? implode('_', $names),
            'related_pivot_key' => $related_pivot_key ?? $other . '_id',
            'related_key' => $related_key,
        ];
        if ($definition['foreign_key'] === $definition['related_pivot_key']) {
            throw new \InvalidArgumentException(
                static::class . ": belongs_to_many pivot anahtarları aynı ('{$definition['foreign_key']}'); ikisini de açıkça verin."
            );
        }

        if ($this->capturing_relation) {
            $this->captured_relation = $definition;

            return [];
        }

        /** @var list<T> $models related_by_parent $related_class örnekleri üretir */
        $models = self::related_by_parent([$this], $definition, new $related_class($this->db))[spl_object_id($this)] ?? [];

        return $models;
    }

    /**
     * Eksik pivot kayıtlarını ekler; var olan bağlar yinelenmez.
     *
     * @param int|string|Model|array<int|string|Model> $ids İlişkili anahtarlar ya da modeller
     * @param array<string, mixed> $pivot Yeni pivot satırlarına yazılacak ek kolonlar
     * @return int Eklenen bağ sayısı
     */
    public function attach_related(string $relation, int|string|Model|array $ids, array $pivot = []): int
    {
        [$definition, $parent] = $this->pivot_context($relation);
        $ids = self::related_ids($definition, is_array($ids) ? $ids : [$ids]);

        $added = $this->db->transaction(function () use ($definition, $parent, $ids, $pivot): int {
            $missing = array_diff_key($ids, $this->pivot_links($definition, $parent));
            $this->insert_links($definition, $parent, array_values($missing), $pivot);

            return count($missing);
        });
        $this->unset_relation($relation);

        return $added;
    }

    /**
     * Pivot bağlarını siler; ilişkili kayıtlar silinmez.
     *
     * @param int|string|Model|array<int|string|Model>|null $ids null = bu kaydın tüm bağları, [] = hiçbiri
     * @return int Silinen pivot satırı sayısı
     */
    public function detach_related(string $relation, int|string|Model|array|null $ids = null): int
    {
        [$definition, $parent] = $this->pivot_context($relation);
        $query = $this->db->table($definition['pivot'])->where($definition['foreign_key'], '=', $parent);

        if ($ids !== null) {
            $ids = self::related_ids($definition, is_array($ids) ? $ids : [$ids]);
            if ($ids === []) {
                return 0;
            }
            $query->where_in($definition['related_pivot_key'], array_values($ids));
        }

        $deleted = $this->db->transaction(fn (): int => $query->delete());
        $this->unset_relation($relation);

        return $deleted;
    }

    /**
     * Bağları verilen listeye eşitler: eksikler eklenir, fazlalar silinir (tek transaction).
     *
     * @param array<int|string|Model> $ids
     * @return array{attached: list<mixed>, detached: list<mixed>}
     */
    public function sync_related(string $relation, array $ids): array
    {
        [$definition, $parent] = $this->pivot_context($relation);
        $ids = self::related_ids($definition, $ids);

        $changes = $this->db->transaction(function () use ($definition, $parent, $ids): array {
            $current = $this->pivot_links($definition, $parent);
            $attached = array_values(array_diff_key($ids, $current));
            $detached = array_values(array_diff_key($current, $ids));

            if ($detached !== []) {
                $this->db->table($definition['pivot'])
                    ->where($definition['foreign_key'], '=', $parent)
                    ->where_in($definition['related_pivot_key'], $detached)
                    ->delete();
            }
            $this->insert_links($definition, $parent, $attached, []);

            return ['attached' => $attached, 'detached' => $detached];
        });
        $this->unset_relation($relation);

        return $changes;
    }

    /**
     * @param list<Model> $parents
     * @param array<string, mixed> $definition
     * @return array<int, list<Model>> ebeveynin spl_object_id'si => ilişkili modeller, sorgu sırasıyla
     */
    private static function related_by_parent(array $parents, array $definition, Model $related): array
    {
        $local_key = $definition['key'] ?? $parents[0]->primary_key;
        $related_key = $definition['related_key'] ?? $related->primary_key;
        $values = self::key_values($parents, $local_key);
        if ($values === []) {
            return [];
        }

        $by_parent = [];
        $models = [];
        foreach (RelationLoader::fetch_through_pivot($related->db, $related, $definition, $values, $related_key) as [$pairs, $rows]) {
            // ilişkili anahtar => [ebeveyn anahtarı => true]
            $links = [];
            foreach ($pairs as [$parent, $child]) {
                $links[(string) $child][(string) $parent] = true;
            }
            // Dağıtım satır sırasıyla: scope'taki sıralama her ebeveynde korunur
            foreach ($rows as $row) {
                $key = (string) $row->{$related_key};
                $models[$key] ??= $related->new_from_row($row);
                foreach (array_keys($links[$key] ?? []) as $parent) {
                    $by_parent[(string) $parent][] = $models[$key];
                }
                unset($links[$key]);
            }
        }

        $result = [];
        foreach ($parents as $parent) {
            $value = $parent->attributes[$local_key] ?? null;
            if ($value !== null) {
                $result[spl_object_id($parent)] = $by_parent[(string) $value] ?? [];
            }
        }

        return $result;
    }

    /**
     * @return array{array<string, mixed>, mixed} ilişki tanımı ve bu kaydın yerel anahtarı
     */
    private function pivot_context(string $relation): array
    {
        $definition = $this->relation_definition($relation);
        if ($definition['type'] !== 'belongs_to_many') {
            throw new \InvalidArgumentException(static::class . "::{$relation}() belongs_to_many ilişkisi değil.");
        }
        $parent = $this->attributes[$definition['key'] ?? $this->primary_key] ?? null;
        if ($parent === null || $parent === '') {
            throw new \LogicException(static::class . ": '{$relation}' bağlarını yazmadan önce kaydı kaydedin.");
        }

        return [$definition, $parent];
    }

    /**
     * @param array<string, mixed> $definition
     * @param array<mixed> $ids
     * @return array<int|string, int|string> anahtar metni => değer (yinelenenler elenir)
     */
    private static function related_ids(array $definition, array $ids): array
    {
        $result = [];
        foreach ($ids as $id) {
            if ($id instanceof Model) {
                if (! $id instanceof $definition['related']) {
                    throw new \InvalidArgumentException("İlişkili model {$definition['related']} olmalıdır.");
                }
                $id = $id->attributes[$definition['related_key'] ?? $id->primary_key] ?? null;
            }
            if ((! is_int($id) && ! is_string($id)) || $id === '') {
                throw new \InvalidArgumentException('İlişkili anahtar boş olmayan int veya string olmalıdır.');
            }
            $result[(string) $id] = $id;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $definition
     * @return array<int|string, mixed> anahtar metni => pivottaki ilişkili anahtar
     */
    private function pivot_links(array $definition, mixed $parent): array
    {
        $links = [];
        foreach (RelationLoader::fetch_pivot($this->db, $definition, [$parent]) as [, $child]) {
            $links[(string) $child] = $child;
        }

        return $links;
    }

    /**
     * @param array<string, mixed> $definition
     * @param list<mixed> $ids
     * @param array<string, mixed> $pivot
     */
    private function insert_links(array $definition, mixed $parent, array $ids, array $pivot): void
    {
        $rows = array_map(
            fn (mixed $id): array => [
                $definition['foreign_key'] => $parent,
                $definition['related_pivot_key'] => $id,
            ] + $pivot,
            $ids
        );
        $this->db->table($definition['pivot'])->insert_many($rows);
    }
}
