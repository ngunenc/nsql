<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use nsql\database\Nsql;
use nsql\security\SecurityManager;

/**
 * 3.0'da kaldırılan API'ler geri gelmemeli.
 */
class RemovedApiTest extends TestCase
{
    /**
     * @param class-string $class
     */
    #[DataProvider('removed_methods')]
    public function test_method_is_removed(string $class, string $method): void
    {
        $this->assertFalse(method_exists($class, $method), "{$class}::{$method}");
    }

    /**
     * @return array<string, array{class-string, string}>
     */
    public static function removed_methods(): array
    {
        $methods = [
            Nsql::class => [
                'safe_execute_operation', 'execute_with_retry', 'is_recoverable_error',
                'begin_transaction', 'commit_transaction', 'rollback_transaction',
                'preload_query', 'warm_cache_for_table', 'warm_cache_all_tables', 'set_cache_warming_strategy',
                'session', 'session_login', 'secure_session_start', 'end_session', 'escape_html',
                'csrf_token', 'validate_csrf',
            ],
            SecurityManager::class => [
                'secure_session_start', 'enforce_prepared_statement', 'check_query_security', 'prepare_safe_query', 'sanitize_sql_params',
            ],
        ];

        $cases = [];
        foreach ($methods as $class => $names) {
            foreach ($names as $name) {
                $cases["{$class}::{$name}"] = [$class, $name];
            }
        }

        return $cases;
    }

    public function test_error_handling_trait_is_removed(): void
    {
        $this->assertFalse(trait_exists('nsql\\database\\traits\\ErrorHandlingTrait'));
    }
}
