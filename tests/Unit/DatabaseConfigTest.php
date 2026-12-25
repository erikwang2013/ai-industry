<?php

namespace Tests\Unit;

use Tests\TestCase;

class DatabaseConfigTest extends TestCase
{
    public function test_default_database_is_postgresql_with_core_search_path(): void
    {
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        $this->assertSame('5432', (string) config('database.connections.pgsql.port'));
        $this->assertSame('ai_industry_test', config('database.connections.pgsql.database'));
        $this->assertSame('ai_industry', config('database.connections.pgsql.username'));
        $this->assertSame('core,public', config('database.connections.pgsql.search_path'));
    }

    public function test_sessions_cache_and_queue_use_database_drivers(): void
    {
        $this->assertSame('database', config('session.driver'));
        $this->assertSame('database', config('cache.default'));
        $this->assertSame('database', config('queue.default'));
    }

    public function test_env_example_targets_postgresql_core_schema_without_redis(): void
    {
        $env = file_get_contents(base_path('.env.example'));
        $this->assertIsString($env);

        foreach ([
            'DB_CONNECTION=pgsql',
            'DB_HOST=127.0.0.1',
            'DB_PORT=5432',
            'DB_DATABASE=ai_industry',
            'DB_USERNAME=ai_industry',
            'DB_PASSWORD=ai_industry',
            'DB_SEARCH_PATH=core,public',
            'SESSION_DRIVER=database',
            'CACHE_STORE=database',
            'QUEUE_CONNECTION=database',
        ] as $line) {
            $this->assertStringContainsString($line, $env);
        }

        $this->assertStringNotContainsString('REDIS_HOST', $env);
    }
}
