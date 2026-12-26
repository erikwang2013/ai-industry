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
            'erik_migrations',
            'erik_users',
            'erik_sessions',
            'erik_cache',
            'erik_cache_locks',
            'erik_jobs',
            'erik_job_batches',
            'erik_failed_jobs',
            'erik_password_reset_tokens',
            'erik_personal_access_tokens',
        ];

        foreach ($tables as $table) {
            $row = DB::selectOne(
                'select schemaname from pg_catalog.pg_tables where schemaname = ? and tablename = ?',
                ['core', $table]
            );
            $this->assertNotNull($row, "Table [{$table}] should live in the core schema.");
        }

        $publicCount = DB::selectOne("select count(*) as count from pg_catalog.pg_tables where schemaname = 'public'");
        $this->assertSame(0, (int) $publicCount->count);
    }

    public function test_database_check_query_runs(): void
    {
        $this->assertSame(1, (int) DB::scalar('select 1'));
    }
}
