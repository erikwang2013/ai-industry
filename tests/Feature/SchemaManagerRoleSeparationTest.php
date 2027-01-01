<?php

namespace Tests\Feature;

use App\Domain\Pack\SqlNaming;
use App\Domain\Tenancy\SchemaManager;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\AssertThrows;
use Tests\TestCase;
use Throwable;

/**
 * Proves T-ENG-11 with a real second connection logged in as a non-owner DDL
 * role: the runtime role can write active tenant schemas but only read archive
 * schemas after rename. Admin-connection DDL is committed, so this class does
 * not use RefreshDatabase and cleans up its schemas/roles explicitly.
 */
class SchemaManagerRoleSeparationTest extends TestCase
{
    use AssertThrows;

    private const ADMIN_ROLE = 'schema_admin_itest';

    private const RUNTIME_ROLE = 'runtime_itest';

    private const ADMIN_PASSWORD = 'SchemaAdminItestPassw0rd';

    private const RUNTIME_PASSWORD = 'RuntimeItestPassw0rd';

    private const TENANT_ID = 880001;

    private const ARCHIVE_SCHEMA = 'archive_880001_20261225T120000Z';

    private const ADMIN_CONNECTION = 'schema_admin';

    private bool $archiveReaderExisted = false;

    private mixed $originalAdminConnectionConfig = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->archiveReaderExisted = $this->roleExists('archive_reader');

        $this->dropSchemaIfExists('tenant_'.self::TENANT_ID);
        $this->dropSchemaIfExists(self::ARCHIVE_SCHEMA);
        $this->dropRoleIfExists(self::RUNTIME_ROLE);
        $this->dropRoleIfExists(self::ADMIN_ROLE);

        DB::statement('create role "'.self::ADMIN_ROLE.'" login createrole password \''.self::ADMIN_PASSWORD.'\'');
        DB::statement('create role "'.self::RUNTIME_ROLE.'" login password \''.self::RUNTIME_PASSWORD.'\'');

        $database = DB::connection()->getDatabaseName();
        SchemaManager::assertIdentifier($database, 'database');
        DB::statement('grant create on database "'.$database.'" to "'.self::ADMIN_ROLE.'"');

        $this->originalAdminConnectionConfig = config('database.connections.schema_admin');
        $base = config('database.connections.schema_admin');
        $this->assertIsArray($base);
        $this->assertSame('pgsql', $base['driver']);
        $base['username'] = self::ADMIN_ROLE;
        $base['password'] = self::ADMIN_PASSWORD;

        config([
            'database.connections.schema_admin' => $base,
            'database.schema_admin_connection' => self::ADMIN_CONNECTION,
            'database.schema_runtime_role' => self::RUNTIME_ROLE,
        ]);

        DB::purge(self::ADMIN_CONNECTION);
    }

    protected function tearDown(): void
    {
        try {
            DB::statement('reset role');
        } catch (Throwable) {
            // Connection may already be closed after a failed assertion.
        }

        DB::purge(self::ADMIN_CONNECTION);

        try {
            $this->dropSchemaIfExists('tenant_'.self::TENANT_ID);
            $this->dropSchemaIfExists(self::ARCHIVE_SCHEMA);
            $this->dropRoleIfExists(self::RUNTIME_ROLE);
            if (! $this->archiveReaderExisted) {
                $this->dropRoleIfExists('archive_reader');
            }
            $this->dropRoleIfExists(self::ADMIN_ROLE);
        } finally {
            config([
                'database.schema_admin_connection' => null,
                'database.schema_runtime_role' => null,
                'database.connections.schema_admin' => $this->originalAdminConnectionConfig,
            ]);
            DB::purge(self::ADMIN_CONNECTION);
            parent::tearDown();
        }
    }

    public function test_configured_admin_connection_resolves_with_distinct_credentials(): void
    {
        $this->assertSame(self::ADMIN_CONNECTION, config('database.schema_admin_connection'));

        $admin = DB::connection(self::ADMIN_CONNECTION);
        $adminUser = $admin->selectOne('select current_user as name');
        $runtimeUser = DB::selectOne('select current_user as name');
        $this->assertNotNull($adminUser);
        $this->assertNotNull($runtimeUser);

        $this->assertSame(self::ADMIN_ROLE, $adminUser->name);
        $this->assertNotSame(self::RUNTIME_ROLE, $adminUser->name);
        $this->assertNotSame($runtimeUser->name, $adminUser->name);
        $this->assertSame(DB::connection()->getDatabaseName(), $admin->getDatabaseName());
    }

    public function test_runtime_role_writes_active_tenant_and_is_read_only_on_archive_after_rename(): void
    {
        $manager = $this->app->make(SchemaManager::class);
        $this->assertTrue($manager->archiveReadOnlyEnforced());

        $schema = $manager->createTenantSchema(self::TENANT_ID);
        $admin = DB::connection(self::ADMIN_CONNECTION);
        $admin->statement(
            'create table "'.$schema.'".'.SqlNaming::quote(SqlNaming::physicalTable('items')).' (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                name varchar(64) not null
            )'
        );

        $this->assertSame([
            'SELECT' => 1,
            'INSERT' => 1,
            'UPDATE' => 1,
            'DELETE' => 1,
            'TRUNCATE' => 0,
        ], $this->tablePrivileges(self::RUNTIME_ROLE, $schema, 'items'));

        DB::statement('set role "'.self::RUNTIME_ROLE.'"');
        try {
            $this->assertSame(
                self::RUNTIME_ROLE,
                DB::selectOne('select current_user as name')->name,
            );

            $id = DB::table($schema.'.items')->insertGetId([
                'tenant_id' => self::TENANT_ID,
                'name' => 'active',
            ]);
            $this->assertSame('active', DB::table($schema.'.items')->where('id', $id)->value('name'));

            $deleteId = DB::table($schema.'.items')->insertGetId([
                'tenant_id' => self::TENANT_ID,
                'name' => 'to_delete',
            ]);
            $this->assertSame(1, DB::table($schema.'.items')->where('id', $deleteId)->delete());

            DB::table($schema.'.items')->where('id', $id)->update(['name' => 'updated']);
            $this->assertSame('updated', DB::table($schema.'.items')->value('name'));
        } finally {
            DB::statement('reset role');
        }

        $archive = $manager->archiveSchemaName(
            self::TENANT_ID,
            new DateTimeImmutable('2026-12-25 12:00:00', new DateTimeZone('UTC')),
        );
        $this->assertSame(self::ARCHIVE_SCHEMA, $archive);
        $manager->renameTenantSchema(self::TENANT_ID, $archive);

        $owner = DB::selectOne(
            'select pg_get_userbyid(n.nspowner) as owner from pg_catalog.pg_namespace n where n.nspname = ?',
            [$archive],
        );
        $this->assertNotNull($owner);
        $this->assertSame(self::ADMIN_ROLE, $owner->owner);
        $this->assertTrue($manager->archiveReadOnlyEnforced());

        $admin->statement(
            'create table "'.$archive.'".'.SqlNaming::quote(SqlNaming::physicalTable('later_items')).' (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                name varchar(64) not null
            )'
        );

        $this->assertSame([
            'SELECT' => 1,
            'INSERT' => 0,
            'UPDATE' => 0,
            'DELETE' => 0,
            'TRUNCATE' => 0,
        ], $this->tablePrivileges(self::RUNTIME_ROLE, $archive, 'items'));

        $laterPrivileges = $this->tablePrivileges(self::RUNTIME_ROLE, $archive, 'later_items');
        $this->assertSame(1, $laterPrivileges['SELECT']);
        $this->assertSame(0, $laterPrivileges['INSERT']);

        DB::statement('set role "'.self::RUNTIME_ROLE.'"');
        try {
            $this->assertSame('updated', DB::table($archive.'.items')->value('name'));
            $this->assertSame(0, DB::table($archive.'.later_items')->count());
            $this->assertWritesDenied($archive.'.items');
            $this->assertWritesDenied($archive.'.later_items');
        } finally {
            DB::statement('reset role');
        }

        $this->assertTrue($this->roleExists('archive_reader'));
        $this->assertSame([
            'SELECT' => 1,
            'INSERT' => 0,
            'UPDATE' => 0,
            'DELETE' => 0,
            'TRUNCATE' => 0,
        ], $this->tablePrivileges('archive_reader', $archive, 'items'));

        DB::statement('set role "archive_reader"');
        try {
            $this->assertSame('updated', DB::table($archive.'.items')->value('name'));
            $this->assertWritesDenied($archive.'.items');
        } finally {
            DB::statement('reset role');
        }
    }

    public function test_runtime_role_must_be_separate_non_superuser_and_non_bypassrls(): void
    {
        $ownerManager = new SchemaManager(self::ADMIN_CONNECTION, self::ADMIN_ROLE);
        $exception = $this->assertThrowsAndReturn(
            RuntimeException::class,
            fn () => $ownerManager->createTenantSchema(self::TENANT_ID),
        );
        $this->assertStringContainsString('separate', $exception->getMessage());
        $this->assertFalse($ownerManager->archiveReadOnlyEnforced());
        $this->assertFalse($ownerManager->schemaExists('tenant_'.self::TENANT_ID));

        $superuserManager = new SchemaManager(self::ADMIN_CONNECTION, 'ai_industry');
        $exception = $this->assertThrowsAndReturn(
            RuntimeException::class,
            fn () => $superuserManager->createTenantSchema(self::TENANT_ID),
        );
        $this->assertStringContainsString('SUPERUSER', $exception->getMessage());
        $this->assertFalse($superuserManager->archiveReadOnlyEnforced());
    }

    public function test_rename_requires_runtime_role_configuration_in_production(): void
    {
        config(['database.schema_runtime_role' => null]);
        $manager = new SchemaManager(self::ADMIN_CONNECTION);
        $schema = $manager->createTenantSchema(self::TENANT_ID);
        $archive = $manager->archiveSchemaName(
            self::TENANT_ID,
            new DateTimeImmutable('2026-12-25 12:00:00', new DateTimeZone('UTC')),
        );

        $previousEnv = config('app.env');
        config(['app.env' => 'production']);
        try {
            $exception = $this->assertThrowsAndReturn(
                RuntimeException::class,
                fn () => $manager->renameTenantSchema(self::TENANT_ID, $archive),
            );
            $this->assertStringContainsString('DB_SCHEMA_RUNTIME_ROLE', $exception->getMessage());
        } finally {
            config(['app.env' => $previousEnv]);
        }

        $this->assertTrue($manager->schemaExists($schema));
        $this->assertFalse($manager->schemaExists($archive));
        $this->assertFalse($manager->archiveReadOnlyEnforced());
    }

    public function test_production_rename_requires_runtime_role_and_default_credential_match(): void
    {
        $manager = $this->app->make(SchemaManager::class);
        $schema = $manager->createTenantSchema(self::TENANT_ID);
        $archive = $manager->archiveSchemaName(
            self::TENANT_ID,
            new DateTimeImmutable('2026-12-25 12:00:00', new DateTimeZone('UTC')),
        );

        $previousEnv = config('app.env');
        config(['app.env' => 'production']);

        try {
            $exception = $this->assertThrowsAndReturn(
                RuntimeException::class,
                fn () => $manager->renameTenantSchema(self::TENANT_ID, $archive),
            );
            $this->assertStringContainsString('must match DB_SCHEMA_RUNTIME_ROLE', $exception->getMessage());
            $this->assertFalse($manager->archiveReadOnlyEnforced());

            DB::statement('set role "'.self::RUNTIME_ROLE.'"');
            try {
                $manager->renameTenantSchema(self::TENANT_ID, $archive);
            } finally {
                DB::statement('reset role');
            }
        } finally {
            config(['app.env' => $previousEnv]);
        }

        $this->assertFalse($manager->schemaExists($schema));
        $this->assertTrue($manager->schemaExists($archive));
        $this->assertTrue($manager->archiveReadOnlyEnforced());
    }

    public function test_rename_rolls_back_when_privilege_rewrite_fails(): void
    {
        $manager = $this->app->make(SchemaManager::class);
        $schema = $manager->createTenantSchema(self::TENANT_ID);
        $archive = $manager->archiveSchemaName(
            self::TENANT_ID,
            new DateTimeImmutable('2026-12-25 12:00:00', new DateTimeZone('UTC')),
        );

        $hadArchiveReader = $this->roleExists('archive_reader');
        if ($hadArchiveReader) {
            DB::statement('alter role "archive_reader" login');
        }

        DB::statement('alter role "'.self::ADMIN_ROLE.'" nocreaterole');

        try {
            $exception = $this->assertThrowsAndReturn(
                QueryException::class,
                fn () => $manager->renameTenantSchema(self::TENANT_ID, $archive),
            );
            $this->assertSame('42501', (string) $exception->getCode());
        } finally {
            DB::statement('alter role "'.self::ADMIN_ROLE.'" createrole');
            if ($hadArchiveReader) {
                DB::statement(
                    'alter role "archive_reader" nologin nosuperuser nocreatedb nocreaterole noreplication nobypassrls'
                );
            }
        }

        $this->assertTrue($manager->schemaExists($schema));
        $this->assertFalse($manager->schemaExists($archive));
    }

    private function assertWritesDenied(string $table): void
    {
        foreach ([
            fn () => DB::table($table)->insert(['tenant_id' => self::TENANT_ID, 'name' => 'denied']),
            fn () => DB::table($table)->update(['name' => 'denied']),
            fn () => DB::table($table)->delete(),
        ] as $operation) {
            $exception = $this->assertThrowsAndReturn(QueryException::class, $operation);
            $this->assertInstanceOf(QueryException::class, $exception);
            $this->assertSame('42501', (string) $exception->getCode());
        }
    }

    /**
     * @return array{SELECT: int, INSERT: int, UPDATE: int, DELETE: int, TRUNCATE: int}
     */
    private function tablePrivileges(string $role, string $schema, string $table): array
    {
        $qualified = '"'.$schema.'".'.SqlNaming::quote(SqlNaming::physicalTable($table));

        $row = DB::selectOne(
            "select
                case when has_table_privilege(?, ?, 'SELECT') then 1 else 0 end as can_select,
                case when has_table_privilege(?, ?, 'INSERT') then 1 else 0 end as can_insert,
                case when has_table_privilege(?, ?, 'UPDATE') then 1 else 0 end as can_update,
                case when has_table_privilege(?, ?, 'DELETE') then 1 else 0 end as can_delete,
                case when has_table_privilege(?, ?, 'TRUNCATE') then 1 else 0 end as can_truncate
            ",
            [$role, $qualified, $role, $qualified, $role, $qualified, $role, $qualified, $role, $qualified],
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

    private function roleExists(string $role): bool
    {
        return DB::selectOne('select 1 from pg_catalog.pg_roles where rolname = ?', [$role]) !== null;
    }

    private function dropSchemaIfExists(string $schema): void
    {
        SchemaManager::assertSafeSchema($schema);
        DB::statement('drop schema if exists "'.$schema.'" cascade');
    }

    private function dropRoleIfExists(string $role): void
    {
        SchemaManager::assertIdentifier($role, 'role');

        if (! $this->roleExists($role)) {
            return;
        }

        DB::statement('drop owned by "'.$role.'" cascade');
        DB::statement('drop role "'.$role.'"');
    }
}
