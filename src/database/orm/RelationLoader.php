<?php

namespace nsql\database\orm;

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
}
