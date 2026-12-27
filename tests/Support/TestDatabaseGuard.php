<?php

namespace Tests\Support;

/**
 * Testler ve test betikleri tablo/veritabanı siler; yalnızca test veritabanında çalışmalıdır.
 */
final class TestDatabaseGuard
{
    public static function require_test_database(string $name): string
    {
        if (preg_match('/^[A-Za-z0-9_]+$/D', $name) !== 1 || preg_match('/_test$|_test_/D', $name) !== 1) {
            throw new \RuntimeException(
                "Güvenlik: '{$name}' bir test veritabanı adı değil. DB_NAME '_test' ile bitmeli veya "
                . "'_test_' içermeli (ör. DB_NAME=nsql_test_db)."
            );
        }

        return $name;
    }
}
