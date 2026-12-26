<?php

namespace Tests\Feature;

use App\Domain\Pack\SqlNaming;
use App\Domain\Tenancy\SchemaManager;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\Support\AssertThrows;
use Tests\TestCase;

class SchemaManagerTest extends TestCase
{
    use AssertThrows, RefreshDatabase;

    private SchemaManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = $this->app->make(SchemaManager::class);
    }

    private function createProbeTable(string $schema, string $table = 'items'): void
    {
        DB::statement(
            'create table "'.$schema.'".'.SqlNaming::quote(SqlNaming::physicalTable($table)).' (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                name varchar(64) not null
            )'
        );
    }

    public function test_identifier_validation_rejects_injection_and_invalid_names(): void
    {
        $this->assertTrue(SchemaManager::isValidIdentifier('abc'));
        $this->assertTrue(SchemaManager::isValidIdentifier('a_b_1'));
        $this->assertTrue(SchemaManager::isValidIdentifier(str_repeat('a', 63)));
        $this->assertFalse(SchemaManager::isValidIdentifier('ab'));
        $this->assertFalse(SchemaManager::isValidIdentifier(str_repeat('a', 64)));
        $this->assertFalse(SchemaManager::isValidIdentifier('Abc'));
        $this->assertFalse(SchemaManager::isValidIdentifier('1abc'));
        $this->assertFalse(SchemaManager::isValidIdentifier('abc-d'));
        $this->assertFalse(SchemaManager::isValidIdentifier('abc"def'));
        $this->assertFalse(SchemaManager::isValidIdentifier('users; drop table x'));
        $this->assertFalse(SchemaManager::isValidIdentifier('core.users'));
        $this->assertFalse(SchemaManager::isValidIdentifier(''));

        foreach ([
            'users; drop table x',
            'Users',
            'core.users',
            'tenant_1"',
            'a',
            'ab',
            '1tenant',
        ] as $invalid) {
            $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => SchemaManager::assertIdentifier($invalid));
        }

        $this->assertTrue(SchemaManager::isValidColumnIdentifier('id'));
        $this->assertTrue(SchemaManager::isValidColumnIdentifier('ab'));
        $this->assertTrue(SchemaManager::isValidColumnIdentifier(str_repeat('a', 63)));
        $this->assertFalse(SchemaManager::isValidColumnIdentifier('a'));
        $this->assertFalse(SchemaManager::isValidColumnIdentifier(str_repeat('a', 64)));
        $this->assertFalse(SchemaManager::isValidColumnIdentifier('Name'));
        $this->assertFalse(SchemaManager::isValidColumnIdentifier('name; drop table x'));
        $this->assertFalse(SchemaManager::isValidColumnIdentifier('a.b'));
        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => SchemaManager::assertColumnIdentifier('name" desc'),
        );
    }

    public function test_tenant_schema_names_and_archive_schema_names(): void
    {
        $this->assertSame('tenant_12', $this->manager->tenantSchema(12));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->manager->tenantSchema(0));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->manager->tenantSchema(-4));

        $utc = new DateTimeImmutable('2026-12-25 12:00:00', new DateTimeZone('UTC'));
        $this->assertSame('archive_12_20261225T120000Z', $this->manager->archiveSchemaName(12, $utc));

        $shanghai = new DateTimeImmutable('2026-12-25 20:30:00', new DateTimeZone('Asia/Shanghai'));
        $this->assertSame('archive_5_20261225T123000Z', $this->manager->archiveSchemaName(5, $shanghai));

        $now = $this->manager->archiveSchemaName(7);
        $this->assertMatchesRegularExpression('/^archive_7_[0-9]{8}T[0-9]{6}Z$/', $now);
        $this->assertTrue(SchemaManager::isArchiveSchema($now));

        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->manager->archiveSchemaName(0));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->manager->archiveSchemaName(-1));

        $this->assertTrue(SchemaManager::isTenantSchema('tenant_1'));
        $this->assertTrue(SchemaManager::isTenantSchema('tenant_1234567890123456789'));
        foreach (['tenant_0', 'tenant_01', 'tenant_abc', 'Tenant_1', 'tenant_1; drop table x', 'core'] as $invalid) {
            $this->assertFalse(SchemaManager::isTenantSchema($invalid));
        }

        foreach ([
            'archive_12_20261225T120000Z',
            'archive_12_20261225T235959Z',
            'archive_1_20240229T000000Z',
        ] as $validArchive) {
            $this->assertTrue(SchemaManager::isArchiveSchema($validArchive), $validArchive);
        }

        foreach ([
            'archive_0_20261225T120000Z',
            'archive_12_20261325T120000Z',
            'archive_12_20261225T250000Z',
            'archive_12_20261225T120000',
            'archive_12_20261225t120000z',
            'archive_12_20261225T120000Z_extra',
            'archive_12_20260229T120000Z',
            'tenant_12',
            'core',
            'public',
        ] as $invalidArchive) {
            $this->assertFalse(SchemaManager::isArchiveSchema($invalidArchive), $invalidArchive);
        }
    }

    public function test_managed_schema_guards_refuse_core_public_and_system_schemas(): void
    {
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => SchemaManager::assertSafeSchema('core'));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => SchemaManager::assertSafeSchema('public'));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => SchemaManager::assertSafeSchema('pg_catalog'));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => SchemaManager::assertSafeSchema('information_schema'));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => SchemaManager::assertSafeSchema('pg_temp_1'));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => SchemaManager::assertSafeSchema('other_schema'));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => SchemaManager::assertSafeSchema('tenant_1; drop schema core'));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => SchemaManager::assertSafeSchema('archive_1_20261225T120000Z; drop table x'));

        foreach (['core', 'public', 'pg_catalog', 'information_schema', 'tenant_1; drop schema core'] as $schema) {
            $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->manager->dropSchema($schema, true));
            $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->manager->grantReadOnly($schema));
            $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->manager->runInSchema($schema, fn () => null));
            $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->manager->setSearchPath($schema));
        }

        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->manager->grantReadOnly('tenant_1', 'bad role; drop table x'));

        $this->assertTrue($this->manager->schemaExists('core'));
        $this->assertFalse($this->manager->schemaExists('tenant_987654'));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->manager->schemaExists('core; drop table x'));
    }

    public function test_create_tenant_schema_and_list_tables(): void
    {
        $schema = $this->manager->createTenantSchema(5001);

        $this->assertSame('tenant_5001', $schema);
        $this->assertTrue($this->manager->schemaExists($schema));
        $this->assertSame([], $this->manager->listTables($schema));

        $this->createProbeTable($schema, 'second_table');
        $this->createProbeTable($schema, 'first_table');

        $this->assertSame([
            SqlNaming::physicalTable('first_table'),
            SqlNaming::physicalTable('second_table'),
        ], $this->manager->listTables($schema));

        $this->assertThrowsAndReturn(RuntimeException::class, fn () => $this->manager->createTenantSchema(5001));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->manager->createTenantSchema(0));
        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => $this->manager->listTables('core; drop table x'),
        );
    }

    public function test_rename_tenant_schema_moves_schema_to_archive_with_guards(): void
    {
        $schema = $this->manager->createTenantSchema(5002);
        $this->createProbeTable($schema);
        DB::table($schema.'.items')->insert(['tenant_id' => 5002, 'name' => 'archived row']);

        $archive = $this->manager->archiveSchemaName(5002, new DateTimeImmutable('2026-12-25 12:00:00', new DateTimeZone('UTC')));
        $this->manager->renameTenantSchema(5002, $archive);

        $this->assertFalse($this->manager->schemaExists($schema));
        $this->assertTrue($this->manager->schemaExists($archive));
        $this->assertSame('archived row', DB::table($archive.'.items')->value('name'));
        $this->assertSame([SqlNaming::physicalTable('items')], $this->manager->listTables($archive));

        $this->assertThrowsAndReturn(RuntimeException::class, fn () => $this->manager->renameTenantSchema(5002, $archive));

        $otherArchive = $this->manager->archiveSchemaName(5003, new DateTimeImmutable('2026-12-25 12:01:00', new DateTimeZone('UTC')));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->manager->renameTenantSchema(5002, $otherArchive));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->manager->renameTenantSchema(5002, 'tenant_5002'));
        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => $this->manager->renameTenantSchema(5002, 'archive_5002_20261225T120000Z; drop table x'),
        );

        $fresh = $this->manager->createTenantSchema(5004);
        $this->assertSame('tenant_5004', $fresh);
        $archive5004 = $this->manager->archiveSchemaName(5004, new DateTimeImmutable('2026-12-25 12:02:00', new DateTimeZone('UTC')));
        $this->manager->renameSchema(5004, $archive5004);
        $this->assertTrue($this->manager->schemaExists($archive5004));
    }

    public function test_rename_rejects_existing_target_and_missing_source(): void
    {
        $schema = $this->manager->createTenantSchema(5005);
        $archive = $this->manager->archiveSchemaName(5005, new DateTimeImmutable('2026-12-25 12:00:00', new DateTimeZone('UTC')));
        $this->manager->renameTenantSchema(5005, $archive);

        $this->manager->createTenantSchema(5005);
        $this->assertThrowsAndReturn(RuntimeException::class, fn () => $this->manager->renameTenantSchema(5005, $archive));

        $missingArchive = $this->manager->archiveSchemaName(5006, new DateTimeImmutable('2026-12-25 12:00:00', new DateTimeZone('UTC')));
        $this->assertThrowsAndReturn(RuntimeException::class, fn () => $this->manager->renameTenantSchema(5006, $missingArchive));
        $this->assertTrue($this->manager->schemaExists($schema));
    }

    public function test_drop_schema_is_idempotent_and_respects_cascade_flag(): void
    {
        $schema = $this->manager->createTenantSchema(5007);
        $this->createProbeTable($schema);

        $exception = $this->assertThrowsAndReturn(QueryException::class, function () use ($schema): void {
            DB::transaction(fn () => $this->manager->dropSchema($schema, false));
        });
        $this->assertInstanceOf(QueryException::class, $exception);
        $this->assertSame('2BP01', (string) $exception->getCode());
        $this->assertTrue($this->manager->schemaExists($schema));

        $this->manager->dropSchema($schema, true);
        $this->assertFalse($this->manager->schemaExists($schema));

        $this->manager->dropSchema($schema, true);
        $this->assertFalse($this->manager->schemaExists($schema));

        $archive = $this->manager->archiveSchemaName(5008, new DateTimeImmutable('2026-12-25 12:00:00', new DateTimeZone('UTC')));
        DB::statement('create schema "'.$archive.'"');
        $this->assertTrue($this->manager->schemaExists($archive));
        $this->manager->dropSchema($archive);
        $this->assertFalse($this->manager->schemaExists($archive));
    }

    public function test_set_search_path_and_run_in_schema_restore_previous_path(): void
    {
        $schema = $this->manager->createTenantSchema(5009);
        $this->createProbeTable($schema);
        $original = $this->manager->currentSearchPath();

        try {
            $this->manager->setSearchPath($schema);
            $this->assertSame($schema, DB::selectOne('select current_schema() as schema')->schema);
            $path = $this->manager->currentSearchPath();
            $this->assertStringContainsString('tenant_5009', $path);
            $this->assertStringNotContainsString('core', $path);
            $this->assertStringContainsString('public', $path);
        } finally {
            DB::selectOne('select set_config(?, ?, false)', ['search_path', $original]);
        }

        $this->assertSame($original, $this->manager->currentSearchPath());

        $result = $this->manager->runInSchema($schema, function () use ($schema): string {
            $this->assertSame($schema, DB::selectOne('select current_schema() as schema')->schema);
            DB::table('items')->insert(['tenant_id' => 5009, 'name' => 'in schema']);
            $this->assertSame(1, DB::table('items')->count());

            return 'scoped';
        });

        $this->assertSame('scoped', $result);
        $this->assertSame($original, $this->manager->currentSearchPath());
        $this->assertSame('core', DB::selectOne('select current_schema() as schema')->schema);

        $exception = $this->assertThrowsAndReturn(RuntimeException::class, function () use ($schema): void {
            $this->manager->runInSchema($schema, function (): void {
                throw new RuntimeException('callback failed');
            });
        });
        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertSame('callback failed', $exception->getMessage());
        $this->assertSame($original, $this->manager->currentSearchPath());
        $this->assertSame('core', DB::selectOne('select current_schema() as schema')->schema);
    }

    public function test_grant_read_only_creates_restricted_role_and_is_idempotent(): void
    {
        $schema = $this->manager->createTenantSchema(5010);
        $this->createProbeTable($schema);

        $this->manager->grantReadOnly($schema);

        $role = DB::selectOne(
            'select 1 as ok from pg_catalog.pg_roles
             where rolname = ? and not rolcanlogin and not rolsuper and not rolcreatedb
               and not rolcreaterole and not rolreplication and not rolbypassrls',
            ['archive_reader'],
        );
        $this->assertNotNull($role, 'archive_reader must exist as a NOLOGIN unprivileged role.');

        $schemaPrivs = DB::selectOne(
            "select
                case when has_schema_privilege(?, ?, 'USAGE') then 1 else 0 end as can_usage,
                case when has_schema_privilege(?, ?, 'CREATE') then 1 else 0 end as can_create
            ",
            ['archive_reader', $schema, 'archive_reader', $schema],
        );
        $this->assertNotNull($schemaPrivs);
        $this->assertSame(1, (int) $schemaPrivs->can_usage);
        $this->assertSame(0, (int) $schemaPrivs->can_create);

        $table = $schema.'.'.SqlNaming::physicalTable('items');
        $privileges = $this->tablePrivileges('archive_reader', $table);
        $this->assertSame(1, $privileges['SELECT']);
        $this->assertSame(0, $privileges['INSERT']);
        $this->assertSame(0, $privileges['UPDATE']);
        $this->assertSame(0, $privileges['DELETE']);
        $this->assertSame(0, $privileges['TRUNCATE']);

        DB::statement('grant insert, update on "'.$schema.'".'.SqlNaming::quote(SqlNaming::physicalTable('items')).' to "archive_reader"');
        $before = $this->tablePrivileges('archive_reader', $table);
        $this->assertSame(1, $before['INSERT']);
        $this->assertSame(1, $before['UPDATE']);

        $this->manager->grantReadOnly($schema, 'archive_reader');

        $after = $this->tablePrivileges('archive_reader', $table);
        $this->assertSame(1, $after['SELECT']);
        $this->assertSame(0, $after['INSERT']);
        $this->assertSame(0, $after['UPDATE']);
        $this->assertSame(0, $after['DELETE']);
        $this->assertSame(0, $after['TRUNCATE']);

        $this->assertThrowsAndReturn(RuntimeException::class, fn () => $this->manager->grantReadOnly('tenant_987654'));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->manager->grantReadOnly($schema, 'Bad Role'));
    }

    public function test_grant_read_only_hardens_existing_unsafe_role_and_sets_default_privileges(): void
    {
        $schema = $this->manager->createTenantSchema(5011);
        $this->createProbeTable($schema);

        DB::statement(
            'create role "archive_reader" login superuser bypassrls createdb createrole replication'
        );

        $this->manager->grantReadOnly($schema);

        $role = DB::selectOne(
            'select rolcanlogin, rolsuper, rolcreatedb, rolcreaterole, rolreplication, rolbypassrls
             from pg_catalog.pg_roles where rolname = ?',
            ['archive_reader'],
        );
        $this->assertNotNull($role);
        $this->assertFalse((bool) $role->rolcanlogin);
        $this->assertFalse((bool) $role->rolsuper);
        $this->assertFalse((bool) $role->rolcreatedb);
        $this->assertFalse((bool) $role->rolcreaterole);
        $this->assertFalse((bool) $role->rolreplication);
        $this->assertFalse((bool) $role->rolbypassrls);

        $this->createProbeTable($schema, 'future_items');
        $privileges = $this->tablePrivileges('archive_reader', $schema.'.'.SqlNaming::physicalTable('future_items'));
        $this->assertSame(1, $privileges['SELECT']);
        $this->assertSame(0, $privileges['INSERT']);
        $this->assertSame(0, $privileges['UPDATE']);
        $this->assertSame(0, $privileges['DELETE']);
    }

    public function test_default_owner_fallback_does_not_claim_archive_read_only_is_enforced(): void
    {
        $this->assertFalse($this->manager->archiveReadOnlyEnforced());
        $this->assertNull(config('database.schema_runtime_role'));
    }

    /**
     * @return array{SELECT: int, INSERT: int, UPDATE: int, DELETE: int, TRUNCATE: int}
     */
    private function tablePrivileges(string $role, string $table): array
    {
        $row = DB::selectOne(
            "select
                case when has_table_privilege(?, ?, 'SELECT') then 1 else 0 end as can_select,
                case when has_table_privilege(?, ?, 'INSERT') then 1 else 0 end as can_insert,
                case when has_table_privilege(?, ?, 'UPDATE') then 1 else 0 end as can_update,
                case when has_table_privilege(?, ?, 'DELETE') then 1 else 0 end as can_delete,
                case when has_table_privilege(?, ?, 'TRUNCATE') then 1 else 0 end as can_truncate
            ",
            [$role, $table, $role, $table, $role, $table, $role, $table, $role, $table],
        );

        $this->assertNotNull($row);

        return [
            'SELECT' => (int) $row->can_select,
            'INSERT' => (int) $row->can_insert,
            'UPDATE' => (int) $row->can_update,
            'DELETE' => (int) $row->can_delete,
            'TRUNCATE' => (int) $row->can_truncate,
        ];
    }
}
