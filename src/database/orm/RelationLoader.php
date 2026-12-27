<?php

namespace nsql\database\orm;

use nsql\database\Nsql;
use nsql\database\QueryBuilder;

/**
 * Toplu ilişki yüklemesinin sorgusu. İlişkili modelin query()'si kullanılır: alt sınıfın eklediği
 * filtreler (ör. tenant, soft delete) burada da geçerlidir.
 *
 * @internal
 */
final class RelationLoader
{
    private const CHUNK_SIZE = 1000;

    /**
     * @param list<mixed> $values
     * @param (callable(QueryBuilder): mixed)|null $scope
     * @return array<int|string, non-empty-list<object>> satırlar, $column değerine göre
     */
    public static function fetch_grouped(Model $related, string $column, array $values, ?callable $scope): array
    {
        $groups = [];
        foreach (array_chunk($values, self::CHUNK_SIZE) as $chunk) {
            $builder = $related->query()->constrain(fn (QueryBuilder $q) => $q->where_in($column, $chunk));
            if ($scope !== null) {
                $scope($builder);
            }
            foreach ($builder->get() as $row) {
                $groups[(string) $row->{$column}][] = $row;
            }
        }

        return $groups;
    }

    /**
     * belongs_to_many okuması, ebeveyn parçası başına iki sorgu (pivot, ilişkili tablo).
     *
     * Parçalama ebeveyn anahtarlarındadır: bir ebeveynin bütün satırları tek sorgudan gelir,
     * scope'taki sıralama ve limit ilişkili kayıt sayısından etkilenmez.
     *
     * @param array<string, mixed> $definition belongs_to_many tanımı
     * @param list<mixed> $parents
     * @return iterable<array{list<array{mixed, mixed}>, iterable<object>}> [pivot çiftleri, ilişkili satırlar]
     */
    public static function fetch_through_pivot(
        Nsql $db,
        Model $related,
        array $definition,
        array $parents,
        string $related_key
    ): iterable {
        foreach (array_chunk($parents, self::CHUNK_SIZE) as $chunk) {
            $pairs = self::fetch_pivot($db, $definition, $chunk);
            if ($pairs === []) {
                continue;
            }
            $linked = $db->table($definition['pivot'])
                ->select($definition['related_pivot_key'])
                ->where_in($definition['foreign_key'], $chunk);
            $builder = $related->query()->constrain(
                fn (QueryBuilder $q) => $q->where_in_subquery($related_key, $linked)
            );
            if ($definition['scope'] !== null) {
                $definition['scope']($builder);
            }

            yield [$pairs, $builder->get()];
        }
    }

    /**
     * @param array<string, mixed> $definition belongs_to_many tanımı
     * @param list<mixed> $parents
     * @return list<array{mixed, mixed}> [ebeveyn anahtarı, ilişkili anahtar]
     */
    public static function fetch_pivot(Nsql $db, array $definition, array $parents): array
    {
        $parent_column = $definition['foreign_key'];
        $related_column = $definition['related_pivot_key'];
        $pairs = [];
        foreach (array_chunk($parents, self::CHUNK_SIZE) as $chunk) {
            $rows = $db->table($definition['pivot'])
                ->select($parent_column, $related_column)
                ->where_in($parent_column, $chunk)
                ->get();
            foreach ($rows as $row) {
                if ($row->{$related_column} !== null) {
                    $pairs[] = [$row->{$parent_column}, $row->{$related_column}];
                }
            }
        }

        return $pairs;
    }
}
