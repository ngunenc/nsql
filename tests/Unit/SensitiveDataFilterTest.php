<?php

namespace Tests\Unit;

use nsql\database\Config;
use nsql\database\ConnectionPool;
use nsql\security\SecurityManager;
use nsql\database\sql\SensitiveDataFilter;
use PHPUnit\Framework\TestCase;

class SensitiveDataFilterTest extends TestCase
{
    protected function setUp(): void
    {
        Config::set_project_root(dirname(__DIR__, 2));
        Config::refresh();
    }

    protected function tearDown(): void
    {
        Config::set('sensitive_keys', null);
        Config::set('log_dir', null);
    }

    public function test_default_keys_are_masked_including_named_placeholders(): void
    {
        $masked = SensitiveDataFilter::mask_array([
            'password' => 'p@ss',
            ':user_password' => 'x',
            'api_token' => 't',
            'client_secret' => 's',
            'id' => 5,
            'name' => 'ali',
            'nested' => ['passwd' => 'n', 'ok' => 1],
        ]);

        $this->assertSame('********', $masked['password']);
        $this->assertSame('********', $masked[':user_password']);
        $this->assertSame('********', $masked['api_token']);
        $this->assertSame('********', $masked['client_secret']);
        $this->assertSame('********', $masked['nested']['passwd']);
        $this->assertSame(5, $masked['id']);
        $this->assertSame('ali', $masked['name']);
        $this->assertSame(1, $masked['nested']['ok']);
    }

    public function test_sql_literals_and_driver_messages_are_masked(): void
    {
        $this->assertSame(
            "SQLSTATE[23000]: Duplicate entry '***' for key '***'",
            SensitiveDataFilter::mask_sql_literals("SQLSTATE[23000]: Duplicate entry 'ali@x.com' for key 'users.email'")
        );
        $this->assertSame(
            "SELECT * FROM \"Users\" WHERE a = '***' AND b = '***' AND c = 1",
            SensitiveDataFilter::mask_sql_literals("SELECT * FROM \"Users\" WHERE a = 'it''s' AND b = 'x\\'y' AND c = 1")
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function driver_messages(): array
    {
        return [
            'mysql duplicate' => [
                "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'ali@x.com' for key 'users.email'",
                "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '***' for key 'users.email'",
            ],
            'mysql incorrect value' => [
                "SQLSTATE[HY000]: General error: 1366 Incorrect integer value: 'gizli' for column 'age' at row 1",
                "SQLSTATE[HY000]: General error: 1366 Incorrect integer value: '***' for column 'age' at row 1",
            ],
            'mysql truncated' => [
                "1292 Truncated incorrect DOUBLE value: '4111-1111'",
                "1292 Truncated incorrect DOUBLE value: '***'",
            ],
            'mysql identifiers kept' => [
                "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing_column' in 'field list'",
                "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing_column' in 'field list'",
            ],
            'pgsql unique' => [
                'DETAIL:  Key (email)=(ali@x.com) already exists.',
                'DETAIL:  Key (email)=(***) already exists.',
            ],
            'pgsql expression index' => [
                'DETAIL:  Key (lower(email::text))=(ali@x.com) already exists.',
                'DETAIL:  Key (lower(email::text))=(***) already exists.',
            ],
            'pgsql exclusion' => [
                'DETAIL:  Key (during)=([1,5)) conflicts with existing key (during)=([2,9)).',
                'DETAIL:  Key (during)=(***) conflicts with existing key.',
            ],
            'pgsql invalid input' => [
                'ERROR:  invalid input syntax for type integer: "gizli"',
                'ERROR:  invalid input syntax for type integer: "***"',
            ],
            'pgsql relation kept' => [
                'ERROR:  relation "missing_table" does not exist',
                'ERROR:  relation "missing_table" does not exist',
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('driver_messages')]
    public function test_driver_error_messages_mask_values_but_keep_identifiers(string $message, string $expected): void
    {
        $this->assertSame($expected, SensitiveDataFilter::mask_error_message($message));
    }

    /** @return array<string, array{string}> */
    public static function hostile_echoes(): array
    {
        return [
            'many keys' => [str_repeat('Key (', 2000) . str_repeat(')=(', 2000)],
            'many key values' => [str_repeat('Key (a)=(', 4000)],
            'many type phrases' => [str_repeat('for type ', 8000)],
            'long quoted value' => ["value '" . str_repeat('a', 100000)],
        ];
    }

    /** İstek verisi taşıyan hata mesajı PCRE sınırını aşıp log kaydını boşaltamamalı. */
    #[\PHPUnit\Framework\Attributes\DataProvider('hostile_echoes')]
    public function test_hostile_echo_does_not_blank_the_error_message(string $echo): void
    {
        $masked = SensitiveDataFilter::mask_error_message('ERROR:  invalid input syntax for type integer: "' . $echo . '"');

        $this->assertStringStartsWith('ERROR:  invalid input syntax for type integer: ', $masked);
    }

    public function test_key_values_are_masked_when_the_tail_is_unrecognised(): void
    {
        $this->assertSame(
            'DETAIL:  Key (email)=(***',
            SensitiveDataFilter::mask_error_message('DETAIL:  Key (email)=(ali@x.com) zaten mevcut.')
        );
    }

    public function test_long_key_value_is_masked(): void
    {
        $this->assertSame(
            'DETAIL:  Key (email)=(***) already exists.',
            SensitiveDataFilter::mask_error_message('DETAIL:  Key (email)=(' . str_repeat('gizli ) ', 20000) . ') already exists.')
        );
    }

    public function test_exclusion_value_cannot_fake_the_tail(): void
    {
        $masked = SensitiveDataFilter::mask_error_message(
            'DETAIL:  Key (a)=(x) already exists) conflicts with existing key (a)=(gizli).'
        );

        $this->assertStringNotContainsString('gizli', $masked);
    }

    /** Kuyruktan sonrası mesajdan kopyalanmaz: sahte kuyruk değerin kalanını sızdıramaz. */
    public function test_text_after_a_fake_tail_is_dropped(): void
    {
        $masked = SensitiveDataFilter::mask_error_message('DETAIL:  Key (a)=(x) already exists gizli');

        $this->assertStringNotContainsString('gizli', $masked);
    }

    /** @return array<string, array{string}> */
    public static function apostrophe_values(): array
    {
        return [
            'duplicate entry' => ["Duplicate entry 'O'gizli' for key 'users.name'"],
            'truncated' => ["Truncated incorrect DOUBLE value: 'O'gizli'"],
            'incorrect integer' => ["Incorrect integer value: 'O'gizli' for column 'age' at row 1"],
        ];
    }

    /** MySQL değerdeki kesme işaretini kaçırmaz */
    #[\PHPUnit\Framework\Attributes\DataProvider('apostrophe_values')]
    public function test_value_with_apostrophe_is_fully_masked(string $message): void
    {
        $this->assertStringNotContainsString('gizli', SensitiveDataFilter::mask_error_message($message));
    }

    public function test_value_cannot_fake_the_table_name(): void
    {
        $masked = SensitiveDataFilter::mask_error_message(
            'DETAIL:  Key (a, b)=(x) is not present in table "gizli", y) is not present in table "users".'
        );

        $this->assertSame('DETAIL:  Key (a, b)=(***) is not present in table "users".', $masked);
        $this->assertStringNotContainsString(
            'gizli',
            SensitiveDataFilter::mask_error_message('DETAIL:  Key (a)=(x) is not present in table "gizli", y')
        );
    }

    public function test_type_value_with_double_quote_is_fully_masked(): void
    {
        $this->assertStringNotContainsString(
            'gizli',
            SensitiveDataFilter::mask_error_message('invalid input syntax for type integer: "O"gizli"')
        );
    }

    public function test_foreign_key_tail_keeps_the_table_name(): void
    {
        foreach (['is not present in table "users".', 'is still referenced from table "orders".'] as $tail) {
            $this->assertSame(
                'DETAIL:  Key (id)=(***) ' . $tail,
                SensitiveDataFilter::mask_error_message('DETAIL:  Key (id)=(5) ' . $tail)
            );
        }
    }

    public function test_long_sql_literal_is_masked_without_blanking(): void
    {
        $sql = "SELECT * FROM t WHERE a = '" . str_repeat('g', 100000) . "' AND b = 1";

        $this->assertSame("SELECT * FROM t WHERE a = '***' AND b = 1", SensitiveDataFilter::mask_sql_literals($sql));
    }

    /** @return array<string, array{string}> */
    public static function unclosed_values(): array
    {
        return [
            'doubled quote at end' => ["Truncated incorrect DOUBLE value: 'gizli''"],
            'trailing backslash' => ["Truncated incorrect DOUBLE value: 'gizli\\"],
            'unterminated' => ["Incorrect integer value: 'gizli"],
            'unterminated pgsql' => ['ERROR:  invalid input syntax for type integer: "gizli'],
        ];
    }

    /** Kapanışı bulunamayan değer açıkta kalmaz: sonrası tümüyle gizlenir. */
    #[\PHPUnit\Framework\Attributes\DataProvider('unclosed_values')]
    public function test_unclosed_value_is_hidden_to_the_end(string $message): void
    {
        $this->assertStringNotContainsString('gizli', SensitiveDataFilter::mask_error_message($message));
    }

    public function test_positional_params_are_not_treated_as_keys(): void
    {
        $this->assertSame(['a', 'b'], SensitiveDataFilter::mask_array(['a', 'b']));
    }

    public function test_positional_insert_values_are_masked_by_column(): void
    {
        $masked = SensitiveDataFilter::mask_params(
            'INSERT INTO `users` (`email`, password, created_at) VALUES (?, ?, NOW())',
            ['a@b.c', 'hash']
        );

        $this->assertSame(['a@b.c', '********'], $masked);
    }

    public function test_multi_row_insert_maps_each_tuple(): void
    {
        $masked = SensitiveDataFilter::mask_params(
            "INSERT INTO users (name, api_token, note) VALUES (?, ?, COALESCE(?, 'x')), (?, ?, ?)",
            ['a', 't1', 'n1', 'b', 't2', 'n2']
        );

        $this->assertSame(['a', '********', 'n1', 'b', '********', 'n2'], $masked);
    }

    public function test_positional_update_and_where_are_masked_by_column(): void
    {
        $masked = SensitiveDataFilter::mask_params(
            "UPDATE users SET name = ?, u.password = ? WHERE note = '?' AND id = ? AND secret_key IN (?, ?)",
            ['ali', 'hash', 7, 's1', 's2']
        );

        $this->assertSame(['ali', '********', 7, '********', '********'], $masked);
    }

    public function test_named_placeholders_are_masked_by_column(): void
    {
        $masked = SensitiveDataFilter::mask_params(
            'INSERT INTO users (email, password) VALUES (:__p0, :__p1) ON DUPLICATE KEY UPDATE password = :__p2',
            [
                ':__p0' => ['value' => 'a@b.c', 'type' => \PDO::PARAM_STR],
                ':__p1' => ['value' => 'h1', 'type' => \PDO::PARAM_STR],
                ':__p2' => ['value' => 'h2', 'type' => \PDO::PARAM_STR],
            ]
        );

        $this->assertSame('a@b.c', $masked[':__p0']['value']);
        $this->assertSame('********', $masked[':__p1']['value']);
        $this->assertSame(\PDO::PARAM_STR, $masked[':__p1']['type']);
        $this->assertSame('********', $masked[':__p2']['value']);

        $this->assertSame(
            ['id' => 3, 'pw' => '********'],
            SensitiveDataFilter::mask_params('UPDATE users SET password = :pw WHERE id = :id', ['id' => 3, 'pw' => 'x'])
        );
    }

    public function test_unmapped_values_are_kept(): void
    {
        $this->assertSame(
            [1, 'x'],
            SensitiveDataFilter::mask_params('SELECT * FROM t WHERE a BETWEEN ? AND ?', [1, 'x'])
        );
        $this->assertSame([5], SensitiveDataFilter::mask_params('SELECT ?::int', [5]));
    }

    public function test_sensitive_keys_config_extends_list(): void
    {
        Config::set('sensitive_keys', 'phone, iban_no');

        $masked = SensitiveDataFilter::mask_array(['phone' => '555', 'iban_no' => 'TR', 'city' => 'x']);

        $this->assertSame('********', $masked['phone']);
        $this->assertSame('********', $masked['iban_no']);
        $this->assertSame('x', $masked['city']);
    }

    public function test_filter_does_not_mutate_original_object(): void
    {
        $obj = (object) ['password' => 'secret', 'name' => 'a'];

        $filtered = (new SensitiveDataFilter())->filter($obj);

        $this->assertSame('********', $filtered->password);
        $this->assertSame('secret', $obj->password);
    }

    public function test_security_manager_debug_log_is_masked(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nsql_mask_' . uniqid('', true);
        Config::set('log_dir', $dir);

        SecurityManager::log_debug_info('login', ['user' => 'ali', 'password' => 'hunter2', 'token' => 'abc'], 'mask.txt');

        $content = (string) file_get_contents($dir . DIRECTORY_SEPARATOR . 'mask.txt');
        $this->assertStringNotContainsString('hunter2', $content);
        $this->assertStringNotContainsString('"abc"', $content);
        $this->assertStringContainsString('ali', $content);

        @unlink($dir . DIRECTORY_SEPARATOR . 'mask.txt');
        @rmdir($dir);
    }

    public function test_safe_connection_message_has_no_credentials(): void
    {
        $e = new \PDOException("SQLSTATE[HY000] [1045] Access denied for user 'root'@'db.internal' (using password: YES)");

        $message = ConnectionPool::safe_error_message($e);

        $this->assertStringNotContainsString('root', $message);
        $this->assertStringNotContainsString('db.internal', $message);
        $this->assertStringContainsString('1045', $message);
        $this->assertStringContainsString('HY000', $message);
    }
}
