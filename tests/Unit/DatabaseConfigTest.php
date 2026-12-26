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
        $this->assertSame('erik_', config('database.connections.pgsql.prefix'));
        $this->assertSame('erik_', config('database.connections.schema_admin.prefix'));
        $this->assertSame('migrations', config('database.migrations.table'));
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
            'DB_PREFIX=erik_',
            'DB_SEARCH_PATH=core,public',
            'DB_SCHEMA_ADMIN_CONNECTION=schema_admin',
            '# DB_SCHEMA_ADMIN_HOST=',
            '# DB_SCHEMA_ADMIN_PORT=',
            '# DB_SCHEMA_ADMIN_DATABASE=',
            '# DB_SCHEMA_ADMIN_USERNAME=',
            '# DB_SCHEMA_ADMIN_PASSWORD=',
            'SESSION_DRIVER=database',
            'CACHE_STORE=database',
            'QUEUE_CONNECTION=database',
        ] as $line) {
            $this->assertStringContainsString($line, $env);
        }

        $this->assertStringNotContainsString('REDIS_HOST', $env);
    }

    public function test_schema_admin_connection_is_disabled_in_test_environment_for_default_fallback(): void
    {
        $this->assertSame('', config('database.schema_admin_connection'));
    }

    public function test_schema_admin_connection_defaults_to_schema_admin_and_db_credentials(): void
    {
        $config = $this->loadDatabaseConfig(
            [
                'DB_CONNECTION' => 'pgsql',
                'DB_HOST' => 'runtime-db.internal',
                'DB_PORT' => '5432',
                'DB_DATABASE' => 'ai_industry',
                'DB_USERNAME' => 'runtime_user',
                'DB_PASSWORD' => 'runtime_secret',
                'DB_SEARCH_PATH' => 'core,public',
            ],
            [
                'DB_SCHEMA_ADMIN_CONNECTION',
                'DB_SCHEMA_ADMIN_HOST',
                'DB_SCHEMA_ADMIN_PORT',
                'DB_SCHEMA_ADMIN_DATABASE',
                'DB_SCHEMA_ADMIN_USERNAME',
                'DB_SCHEMA_ADMIN_PASSWORD',
                'DB_URL',
                'DB_PREFIX',
            ],
        );

        $this->assertSame('schema_admin', $config['schema_admin_connection']);

        $runtime = $config['connections']['pgsql'];
        $admin = $config['connections']['schema_admin'];
        $this->assertIsArray($runtime);
        $this->assertIsArray($admin);
        $this->assertSame('erik_', $runtime['prefix']);
        $this->assertSame('erik_', $admin['prefix']);
        $this->assertSame('pgsql', $admin['driver']);
        $this->assertSame('runtime-db.internal', $admin['host']);
        $this->assertSame('5432', (string) $admin['port']);
        $this->assertSame('ai_industry', $admin['database']);
        $this->assertSame('runtime_user', $admin['username']);
        $this->assertSame('runtime_secret', $admin['password']);
        $this->assertArrayNotHasKey('url', $admin);
    }

    public function test_schema_admin_connection_uses_distinct_env_credentials_from_runtime_connection(): void
    {
        $config = $this->loadDatabaseConfig([
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => 'runtime-db.internal',
            'DB_PORT' => '5432',
            'DB_DATABASE' => 'ai_industry',
            'DB_USERNAME' => 'runtime_user',
            'DB_PASSWORD' => 'runtime_secret',
            'DB_URL' => '',
            'DB_SCHEMA_ADMIN_CONNECTION' => 'schema_admin',
            'DB_SCHEMA_ADMIN_HOST' => 'admin-db.internal',
            'DB_SCHEMA_ADMIN_PORT' => '6543',
            'DB_SCHEMA_ADMIN_DATABASE' => 'ai_industry_admin',
            'DB_SCHEMA_ADMIN_USERNAME' => 'schema_owner',
            'DB_SCHEMA_ADMIN_PASSWORD' => 'owner_secret',
        ]);

        $runtime = $config['connections']['pgsql'];
        $admin = $config['connections']['schema_admin'];
        $this->assertIsArray($runtime);
        $this->assertIsArray($admin);

        $this->assertSame('schema_admin', $config['schema_admin_connection']);
        $this->assertSame('admin-db.internal', $admin['host']);
        $this->assertSame('6543', (string) $admin['port']);
        $this->assertSame('ai_industry_admin', $admin['database']);
        $this->assertSame('schema_owner', $admin['username']);
        $this->assertSame('owner_secret', $admin['password']);
        $this->assertNotSame($runtime['username'], $admin['username']);
        $this->assertNotSame($runtime['password'], $admin['password']);
    }

    public function test_db_prefix_env_overrides_pgsql_and_schema_admin_connections(): void
    {
        $config = $this->loadDatabaseConfig([
            'DB_CONNECTION' => 'pgsql',
            'DB_PREFIX' => 'custom_',
        ]);

        $runtime = $config['connections']['pgsql'];
        $admin = $config['connections']['schema_admin'];
        $this->assertIsArray($runtime);
        $this->assertIsArray($admin);
        $this->assertSame('custom_', $runtime['prefix']);
        $this->assertSame('custom_', $admin['prefix']);
    }

    /**
     * Evaluate the database config against temporary env values without
     * disturbing the running application config or process environment.
     *
     * @param  array<string, string>  $env
     * @param  list<string>  $unset
     * @return array<string, mixed>
     */
    private function loadDatabaseConfig(array $env, array $unset = []): array
    {
        /** @var array<string, array{env: mixed, env_exists: bool, server: mixed, server_exists: bool, putenv: string|false}> $backup */
        $backup = [];

        foreach ([...array_keys($env), ...$unset] as $key) {
            $backup[$key] = [
                'env' => $_ENV[$key] ?? null,
                'env_exists' => array_key_exists($key, $_ENV),
                'server' => $_SERVER[$key] ?? null,
                'server_exists' => array_key_exists($key, $_SERVER),
                'putenv' => getenv($key),
            ];
        }

        foreach ($unset as $key) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }

        foreach ($env as $key => $value) {
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv($key.'='.$value);
        }

        try {
            /** @var array<string, mixed> $config */
            $config = require config_path('database.php');

            return $config;
        } finally {
            foreach ($backup as $key => $state) {
                if ($state['env_exists']) {
                    $_ENV[$key] = $state['env'];
                } else {
                    unset($_ENV[$key]);
                }

                if ($state['server_exists']) {
                    $_SERVER[$key] = $state['server'];
                } else {
                    unset($_SERVER[$key]);
                }

                if ($state['putenv'] === false) {
                    putenv($key);
                } else {
                    putenv($key.'='.$state['putenv']);
                }
            }
        }
    }
}
