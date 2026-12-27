<?php

namespace nsql\database\cache;

/**
 * Birden fazla anahtarı tek turda okuyabilen adaptörler için isteğe bağlı arayüz.
 */
interface BulkCacheAdapterInterface extends CacheAdapterInterface
{
    /**
     * @param list<string> $keys
     * @return array<string, mixed> anahtar => değer; bulunamayan anahtarlar için null
     */
    public function get_multiple(array $keys): array;
}
