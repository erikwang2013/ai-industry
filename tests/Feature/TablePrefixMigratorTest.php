<?php

namespace Tests\Feature;

use App\Domain\Pack\SqlNaming;
use App\Domain\Tenancy\TablePrefixMigrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class TablePrefixMigratorTest extends TestCase
{
    use RefreshDatabase;

    public function test_migrate_renames_legacy_tables_in_core_tenant_and_archive_and_preserves_data(): void
    {
        $tenantSchema = 'tenant_970001';
        $archiveSchema = 'archive_970001_20261225T120000Z';
        $reader = 'prefix_reader_'.bin2hex(random_bytes(4));

        DB::statement('create table core.legacy_probe (id bigint generated always as identity primary key, name text not null)');
        DB::statement("insert into core.legacy_probe (name) values ('core-row')");

        DB::statement('create schema '.SqlNaming::quote($tenantSchema));
        DB::statement('create table '.$this->qualified($tenantSchema, 'mold_project').' (id bigint generated always as identity primary key, name text not null)');
        DB::statement('insert into '.$this->qualified($tenantSchema, 'mold_project')." (name) values ('tenant-a'), ('tenant-b')");
        DB::statement('create index idx_mold_project_name on '.$this->qualified($tenantSchema, 'mold_project').' (name)');
        DB::statement('create function '.$this->qualified($tenantSchema, 'legacy_touch').'() returns trigger language plpgsql as $$ begin return new; end; $$');
        DB::statement('create trigger trg_legacy_touch before insert on '.$this->qualified($tenantSchema, 'mold_project')
            .' for each row execute function '.$this->qualified($tenantSchema, 'legacy_touch').'()');
        DB::statement('create view '.$this->qualified($tenantSchema, 'legacy_view').' as select id, name from '.$this->qualified($tenantSchema, 'mold_project'));
        DB::statement('create table '.$this->qualified($tenantSchema, 'erik_existing').' (id bigint generated always as identity primary key, name text not null)');
        DB::statement('insert into '.$this->qualified($tenantSchema, 'erik_existing')." (name) values ('already')");
        DB::statement('create role '.SqlNaming::quote($reader));
        DB::statement('grant select on '.$this->qualified($tenantSchema, 'mold_project').' to '.SqlNaming::quote($reader));

        DB::statement('create schema '.SqlNaming::quote($archiveSchema));
        DB::statement('create table '.$this->qualified($archiveSchema, 'mold_project').' (id bigint generated always as identity primary key, name text not null)');
        DB::statement('insert into '.$this->qualified($archiveSchema, 'mold_project')." (name) values ('archived')");

        $migrator = new TablePrefixMigrator;
        $plan = $migrator->migrate(DB::connection(), 'erik_');

        $this->assertContains(['schema' => 'core', 'from' => 'legacy_probe', 'to' => 'erik_legacy_probe'], $plan);
        $this->assertContains(['schema' => $tenantSchema, 'from' => 'mold_project', 'to' => 'erik_mold_project'], $plan);
        $this->assertContains(['schema' => $archiveSchema, 'from' => 'mold_project', 'to' => 'erik_mold_project'], $plan);
        $this->assertNotContains(['schema' => $tenantSchema, 'from' => 'erik_existing', 'to' => 'erik_erik_existing'], $plan);
        $this->assertNotContains(['schema' => $tenantSchema, 'from' => 'legacy_view', 'to' => 'erik_legacy_view'], $plan);

        $this->assertFalse($this->relationExists('core', 'legacy_probe'));
        $this->assertTrue($this->relationExists('core', 'erik_legacy_probe'));
        $this->assertSame('core-row', DB::table('core.legacy_probe')->value('name'));

        $this->assertFalse($this->relationExists($tenantSchema, 'mold_project'));
        $this->assertTrue($this->relationExists($tenantSchema, 'erik_mold_project'));
        $this->assertSame(2, DB::table($tenantSchema.'.mold_project')->count());
        $this->assertTrue($this->relationExists($tenantSchema, 'erik_existing'));
        $this->assertFalse($this->relationExists($tenantSchema, 'erik_erik_existing'));
        $this->assertSame('already', DB::scalar('select name from '.$this->qualified($tenantSchema, 'erik_existing')));
        $this->assertTrue($this->relationExists($tenantSchema, 'legacy_view'));
        $this->assertFalse($this->relationExists($tenantSchema, 'erik_legacy_view'));
        $this->assertSame(2, (int) DB::scalar('select count(*) from '.$this->qualified($tenantSchema, 'legacy_view')));

        $this->assertNotNull(DB::selectOne(
            'select 1 from pg_catalog.pg_indexes where schemaname = ? and tablename = ? and indexname = ?',
            [$tenantSchema, 'erik_mold_project', 'idx_mold_project_name']
        ));
        $triggers = DB::select(
            'select tgname as name from pg_catalog.pg_trigger where tgrelid = ?::regclass and not tgisinternal',
            [$this->qualified($tenantSchema, 'erik_mold_project')]
        );
        $this->assertSame(
            ['trg_legacy_touch'],
            array_map(static fn (object $row): string => (string) $row->name, $triggers)
        );
        $privilege = DB::selectOne(
            "select has_table_privilege(?, ?, 'SELECT') as allowed",
            [$reader, $this->qualified($tenantSchema, 'erik_mold_project')]
        );
        $this->assertNotNull($privilege);
        $this->assertTrue((bool) $privilege->allowed);

        $this->assertFalse($this->relationExists($archiveSchema, 'mold_project'));
        $this->assertTrue($this->relationExists($archiveSchema, 'erik_mold_project'));
        $this->assertSame('archived', DB::table($archiveSchema.'.mold_project')->value('name'));

        $this->assertSame([], $migrator->migrate(DB::connection(), 'erik_'));
    }

    public function test_migrate_rejects_target_name_over_pg_identifier_limit_without_renaming(): void
    {
        $schema = 'tenant_970002';
        $longName = str_repeat('a', 59);

        DB::statement('create schema '.SqlNaming::quote($schema));
        DB::statement('create table '.$this->qualified($schema, 'legacy_short').' (id bigint primary key)');
        DB::statement('create table '.$this->qualified($schema, $longName).' (id bigint primary key)');

        try {
            (new TablePrefixMigrator)->migrate(DB::connection(), 'erik_');
            $this->fail('Expected long prefixed table name to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('63-byte', $exception->getMessage());
            $this->assertStringContainsString($longName, $exception->getMessage());
        }

        $this->assertTrue($this->relationExists($schema, 'legacy_short'));
        $this->assertFalse($this->relationExists($schema, 'erik_legacy_short'));
        $this->assertTrue($this->relationExists($schema, $longName));
    }

    public function test_migrate_rejects_collision_with_existing_prefixed_table_without_renaming(): void
    {
        $schema = 'tenant_970003';

        DB::statement('create schema '.SqlNaming::quote($schema));
        DB::statement('create table '.$this->qualified($schema, 'mold_project').' (id bigint primary key, name text not null)');
        DB::statement('insert into '.$this->qualified($schema, 'mold_project')." (id, name) values (1, 'legacy')");
        DB::statement('create table '.$this->qualified($schema, 'erik_mold_project').' (id bigint primary key)');

        try {
            (new TablePrefixMigrator)->migrate(DB::connection(), 'erik_');
            $this->fail('Expected existing target relation collision to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('already exists', $exception->getMessage());
            $this->assertStringContainsString($schema, $exception->getMessage());
        }

        $this->assertTrue($this->relationExists($schema, 'mold_project'));
        $this->assertTrue($this->relationExists($schema, 'erik_mold_project'));
        $this->assertSame('legacy', DB::scalar('select name from '.$this->qualified($schema, 'mold_project')));
    }

    public function test_rename_legacy_table_only_renames_when_legacy_exists_and_target_is_absent(): void
    {
        $migrator = new TablePrefixMigrator;
        $connection = DB::connection();

        $schema = 'tenant_970004';
        DB::statement('create schema '.SqlNaming::quote($schema));
        DB::statement('create table '.$this->qualified($schema, 'migrations').' (id int primary key)');
        DB::statement('insert into '.$this->qualified($schema, 'migrations').' (id) values (1)');

        $this->assertTrue($migrator->renameLegacyTable($connection, 'erik_', $schema, 'migrations'));
        $this->assertFalse($this->relationExists($schema, 'migrations'));
        $this->assertTrue($this->relationExists($schema, 'erik_migrations'));
        $this->assertSame(1, (int) DB::table($schema.'.migrations')->value('id'));
        $this->assertFalse($migrator->renameLegacyTable($connection, 'erik_', $schema, 'migrations'));

        $schemaBoth = 'tenant_970005';
        DB::statement('create schema '.SqlNaming::quote($schemaBoth));
        DB::statement('create table '.$this->qualified($schemaBoth, 'migrations').' (id int primary key)');
        DB::statement('insert into '.$this->qualified($schemaBoth, 'migrations').' (id) values (7)');
        DB::statement('create table '.$this->qualified($schemaBoth, 'erik_migrations').' (id int primary key)');
        DB::statement('insert into '.$this->qualified($schemaBoth, 'erik_migrations').' (id) values (9)');

        $this->assertFalse($migrator->renameLegacyTable($connection, 'erik_', $schemaBoth, 'migrations'));
        $this->assertFalse($migrator->renameLegacyTable($connection, '', $schemaBoth, 'migrations'));
        $this->assertTrue($this->relationExists($schemaBoth, 'migrations'));
        $this->assertTrue($this->relationExists($schemaBoth, 'erik_migrations'));
        $this->assertSame(7, (int) DB::scalar('select id from '.$this->qualified($schemaBoth, 'migrations')));
        $this->assertSame(9, (int) DB::scalar('select id from '.$this->qualified($schemaBoth, 'erik_migrations')));
    }

    public function test_compatibility_migration_renames_legacy_tables_using_connection_prefix(): void
    {
        $schema = 'tenant_970007';
        DB::statement('create schema '.SqlNaming::quote($schema));
        DB::statement('create table '.$this->qualified($schema, 'legacy_probe').' (id int primary key, name text not null)');
        DB::statement('insert into '.$this->qualified($schema, 'legacy_probe')." (id, name) values (1, 'kept')");

        $migration = require base_path('database/migrations/2026_12_26_235000_rename_legacy_tables_to_erik_prefix.php');

        if (! is_object($migration) || ! method_exists($migration, 'up') || ! method_exists($migration, 'down')) {
            $this->fail('Expected compatibility migration to expose up() and down().');
        }

        $migration->up();

        $this->assertFalse($this->relationExists($schema, 'legacy_probe'));
        $this->assertTrue($this->relationExists($schema, 'erik_legacy_probe'));
        $this->assertSame('kept', DB::table($schema.'.legacy_probe')->value('name'));

        $migration->down();
    }

    public function test_fresh_install_has_only_prefixed_tables_in_core_tenant_and_archive_schemas(): void
    {
        $rows = DB::select(
            "select n.nspname as schema_name, c.relname as table_name
             from pg_catalog.pg_class c
             join pg_catalog.pg_namespace n on n.oid = c.relnamespace
             where c.relkind in ('r', 'p')
               and (n.nspname = 'core' or n.nspname ~ '^(tenant|archive)_')
             order by n.nspname, c.relname"
        );

        $this->assertNotEmpty($rows);
        $prefix = SqlNaming::tablePrefix();

        foreach ($rows as $row) {
            $schemaName = (string) $row->schema_name;
            $tableName = (string) $row->table_name;

            $this->assertStringStartsWith(
                $prefix,
                $tableName,
                "Table [{$schemaName}.{$tableName}] must start with [{$prefix}]."
            );
        }
    }

    private function qualified(string $schema, string $table): string
    {
        return SqlNaming::quote($schema).'.'.SqlNaming::quote($table);
    }

    private function relationExists(string $schema, string $table): bool
    {
        $row = DB::selectOne('select to_regclass(?::text) as rel', [$this->qualified($schema, $table)]);

        return is_object($row) && isset($row->rel);
    }
}
