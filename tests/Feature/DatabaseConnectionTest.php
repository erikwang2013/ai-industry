<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseConnectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_postgres_runs_in_core_schema_with_laravel_system_tables_in_core(): void
    {
        $this->assertSame('core', DB::scalar('select current_schema()'));
        $this->assertSame(
            'core,public',
            str_replace(['"', ' '], '', (string) DB::scalar("select current_setting('search_path')"))
        );

        $tables = [
            'migrations',
            'users',
            'sessions',
            'cache',
            'cache_locks',
            'jobs',
            'job_batches',
            'failed_jobs',
            'personal_access_tokens',
        ];

        foreach ($tables as $table) {
            $this->assertSame(
                'core',
                DB::table('pg_catalog.pg_tables')->where('tablename', $table)->value('schemaname'),
                "Table [{$table}] should live in the core schema."
            );
        }

        $this->assertSame(0, DB::table('pg_catalog.pg_tables')->where('schemaname', 'public')->count());
    }

    public function test_database_check_query_runs(): void
    {
        $this->assertSame(1, (int) DB::scalar('select 1'));
    }
}
