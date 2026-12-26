<?php

namespace Tests\Feature;

use App\Domain\Pack\SqlNaming;
use App\Domain\Tenancy\EntityDefinition;
use App\Domain\Tenancy\EntityRegistry;
use App\Domain\Tenancy\Exceptions\TenantFrozenException;
use App\Domain\Tenancy\Exceptions\TenantNotResolvedException;
use App\Domain\Tenancy\Exceptions\TenantTerminatedException;
use App\Domain\Tenancy\SchemaManager;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\TenantRepository;
use App\Models\SysTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Support\AssertThrows;
use Tests\TestCase;

class TenantRepositoryTest extends TestCase
{
    use AssertThrows, RefreshDatabase;

    private SchemaManager $manager;

    private TenantContext $context;

    private EntityRegistry $registry;

    private TenantRepository $repository;

    private SysTenant $tenantA;

    private SysTenant $tenantB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = $this->app->make(SchemaManager::class);
        $this->context = $this->app->make(TenantContext::class);
        $this->registry = $this->app->make(EntityRegistry::class);
        $this->repository = $this->app->make(TenantRepository::class);

        $this->tenantA = $this->makeTenant('active');
        $this->tenantB = $this->makeTenant('active');

        $this->createMoldTable($this->manager->createTenantSchema($this->tenantA->id));
        $this->createMoldTable($this->manager->createTenantSchema($this->tenantB->id));

        $this->registry->register(new EntityDefinition(
            'mold_order',
            'mold_order',
            ['mold_no', 'name', 'status', 'owner_id'],
            'id',
            ['mold_no'],
        ));
    }

    private function makeTenant(string $status): SysTenant
    {
        return SysTenant::create([
            'tenant_code' => 't_'.Str::lower(Str::random(8)),
            'name' => 'Tenant '.$status,
            'status' => $status,
        ]);
    }

    private function createMoldTable(string $schema): void
    {
        DB::statement(
            'create table "'.$schema.'".'.SqlNaming::quote(SqlNaming::physicalTable('mold_order')).' (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                mold_no varchar(32) not null,
                name varchar(64) not null,
                status varchar(16) not null default \'active\',
                owner_id bigint,
                record_status varchar(16) not null default \'active\',
                version integer not null default 1,
                created_at timestamptz not null default now(),
                created_by bigint,
                updated_at timestamptz,
                updated_by bigint
            )'
        );
    }

    private function moldTable(string $schema): string
    {
        return $schema.'.mold_order';
    }

    public function test_schema_and_tenant_id_isolation_between_tenants(): void
    {
        $aId = $this->context->run($this->tenantA->id, fn () => $this->repository->insert('mold_order', [
            'mold_no' => 'A-1',
            'name' => 'Tenant A order',
        ]));

        $bId = $this->context->run($this->tenantB->id, fn () => $this->repository->insert('mold_order', [
            'mold_no' => 'B-1',
            'name' => 'Tenant B order',
        ]));
        $bSecondId = $this->context->run($this->tenantB->id, fn () => $this->repository->insert('mold_order', [
            'mold_no' => 'B-2',
            'name' => 'Tenant B second order',
        ]));

        // Each tenant schema has its own identity sequence, so both rows can share id 1.
        $this->assertSame(1, $aId);
        $this->assertSame(1, $bId);

        $this->context->set($this->tenantA->id);
        $rowA = $this->repository->find('mold_order', $aId);
        $this->assertNotNull($rowA);
        $this->assertSame($this->tenantA->id, (int) $rowA->tenant_id);
        $this->assertSame('A-1', $rowA->mold_no);

        $this->context->set($this->tenantB->id);
        $rowB = $this->repository->find('mold_order', $bId);
        $this->assertNotNull($rowB);
        $this->assertSame($this->tenantB->id, (int) $rowB->tenant_id);
        $this->assertSame('B-1', $rowB->mold_no);

        $this->assertSame(1, DB::table($this->moldTable('tenant_'.$this->tenantA->id))->count());
        $this->assertSame(2, DB::table($this->moldTable('tenant_'.$this->tenantB->id))->count());

        $strayId = DB::table($this->moldTable('tenant_'.$this->tenantA->id))->insertGetId([
            'tenant_id' => $this->tenantB->id,
            'mold_no' => 'STRAY',
            'name' => 'Foreign tenant row in tenant A schema',
        ]);

        $this->context->set($this->tenantA->id);

        $this->assertNull($this->repository->find('mold_order', $strayId));
        $this->assertNull($this->repository->first('mold_order', ['mold_no' => 'STRAY']));
        $rows = $this->repository->get('mold_order');
        $this->assertCount(1, $rows);
        $this->assertSame('A-1', $rows[0]->mold_no);

        $this->assertSame(0, $this->repository->update('mold_order', $strayId, ['name' => 'hacked']));
        $this->assertSame(0, $this->repository->softDelete('mold_order', $strayId));
        $stray = DB::table($this->moldTable('tenant_'.$this->tenantA->id))->where('id', $strayId)->first();
        $this->assertNotNull($stray);
        $this->assertSame('Foreign tenant row in tenant A schema', $stray->name);
        $this->assertSame('active', $stray->record_status);

        $this->assertSame(1, $this->repository->update('mold_order', $aId, ['name' => 'Tenant A updated']));
        $this->assertSame('Tenant A updated', $this->repository->find('mold_order', $aId)?->name);
        $this->assertNull($this->repository->find('mold_order', $bSecondId));
        $this->assertSame(0, $this->repository->update('mold_order', $bSecondId, ['name' => 'wrong schema']));
        $this->context->set($this->tenantB->id);
        $this->assertSame('Tenant B second order', $this->repository->find('mold_order', $bSecondId)?->name);
    }

    public function test_insert_forces_tenant_id_and_rejects_foreign_tenant(): void
    {
        $this->context->set($this->tenantA->id);

        $sameTenantId = $this->repository->insert('mold_order', [
            'tenant_id' => $this->tenantA->id,
            'mold_no' => 'A-EXPLICIT',
            'name' => 'Explicit same tenant',
        ]);
        $row = $this->repository->find('mold_order', $sameTenantId);
        $this->assertNotNull($row);
        $this->assertSame($this->tenantA->id, (int) $row->tenant_id);

        $before = DB::table($this->moldTable('tenant_'.$this->tenantA->id))->count();
        $exception = $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->repository->insert('mold_order', [
            'tenant_id' => $this->tenantB->id,
            'mold_no' => 'A-FOREIGN',
            'name' => 'Try other tenant',
        ]));
        $this->assertInstanceOf(InvalidArgumentException::class, $exception);
        $this->assertSame('Cannot insert rows for another tenant.', $exception->getMessage());
        $this->assertSame($before, DB::table($this->moldTable('tenant_'.$this->tenantA->id))->count());
    }

    public function test_update_rejects_tenant_id_change_and_soft_delete_sets_record_status(): void
    {
        $this->context->set($this->tenantA->id);
        $id = $this->repository->insert('mold_order', ['mold_no' => 'A-2', 'name' => 'Original']);

        $exception = $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->repository->update('mold_order', $id, [
            'tenant_id' => $this->tenantB->id,
            'name' => 'Moved',
        ]));
        $this->assertInstanceOf(InvalidArgumentException::class, $exception);
        $this->assertSame('Cannot change tenant_id.', $exception->getMessage());

        $this->assertSame(1, $this->repository->update('mold_order', $id, [
            'tenant_id' => $this->tenantA->id,
            'name' => 'Renamed',
        ]));
        $renamed = $this->repository->find('mold_order', $id);
        $this->assertNotNull($renamed);
        $this->assertSame('Renamed', $renamed->name);
        $this->assertSame($this->tenantA->id, (int) $renamed->tenant_id);

        $empty = $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->repository->update('mold_order', $id, [
            'tenant_id' => $this->tenantA->id,
        ]));
        $this->assertInstanceOf(InvalidArgumentException::class, $empty);
        $this->assertSame('No columns to update.', $empty->getMessage());

        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->repository->softDelete('mold_order', $id, ''));

        $this->assertSame(1, $this->repository->softDelete('mold_order', $id));
        $this->assertSame('deleted', $this->repository->find('mold_order', $id)?->record_status);

        $id2 = $this->repository->insert('mold_order', ['mold_no' => 'A-3', 'name' => 'Archived']);
        $this->assertSame(1, $this->repository->softDelete('mold_order', $id2, 'archived'));
        $this->assertSame('archived', $this->repository->find('mold_order', $id2)?->record_status);
    }

    public function test_find_first_get_support_column_whitelist_criteria_ordering_and_paging(): void
    {
        $this->context->set($this->tenantA->id);
        $this->repository->insert('mold_order', ['mold_no' => 'M-02', 'name' => 'Beta', 'owner_id' => 7]);
        $this->repository->insert('mold_order', ['mold_no' => 'M-01', 'name' => 'Alpha', 'owner_id' => 7]);
        $id3 = $this->repository->insert('mold_order', ['mold_no' => 'M-03', 'name' => 'Gamma', 'status' => 'inactive']);

        $projected = $this->repository->find('mold_order', $id3, ['mold_no', 'name']);
        $this->assertNotNull($projected);
        $this->assertSame('M-03', $projected->mold_no);
        $this->assertSame('Gamma', $projected->name);
        $this->assertFalse(property_exists($projected, 'tenant_id'));

        $byCriteria = $this->repository->first('mold_order', ['mold_no' => 'M-02']);
        $this->assertNotNull($byCriteria);
        $this->assertSame('Beta', $byCriteria->name);

        $active = $this->repository->get(
            'mold_order',
            ['status' => 'active', 'owner_id' => 7],
            ['mold_no', 'name'],
            orderBy: ['mold_no' => 'asc'],
        );
        $this->assertCount(2, $active);
        $this->assertSame(['M-01', 'M-02'], array_map(fn (object $row): string => (string) $row->mold_no, $active));

        $paged = $this->repository->get(
            'mold_order',
            columns: ['mold_no'],
            limit: 1,
            offset: 1,
            orderBy: ['mold_no' => 'desc'],
        );
        $this->assertCount(1, $paged);
        $this->assertSame('M-02', $paged[0]->mold_no);

        $zeroLimit = $this->repository->get('mold_order', limit: 0);
        $this->assertSame([], $zeroLimit);

        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->repository->get('mold_order', limit: -1));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->repository->get('mold_order', offset: -1));
        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => $this->repository->get('mold_order', orderBy: ['name' => 'asc; drop table core.sys_tenant']),
        );
        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => $this->repository->get('mold_order', orderBy: ['name' => 1]),
        );
        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => $this->repository->get('mold_order', orderBy: ['missing_column' => 'asc']),
        );
    }

    public function test_frozen_tenant_allows_reads_but_rejects_writes(): void
    {
        $this->context->set($this->tenantA->id);
        $id = $this->repository->insert('mold_order', ['mold_no' => 'F-1', 'name' => 'Frozen read']);
        DB::table('core.sys_tenant')->where('id', $this->tenantA->id)->update(['status' => 'frozen']);
        $this->context->clear();
        $this->context->set($this->tenantA->id);

        $this->assertSame('frozen', $this->context->tenant()?->status);
        $this->assertNotNull($this->repository->find('mold_order', $id));
        $this->assertCount(1, $this->repository->get('mold_order'));

        foreach ([
            fn () => $this->repository->insert('mold_order', ['mold_no' => 'F-2', 'name' => 'Blocked']),
            fn () => $this->repository->update('mold_order', $id, ['name' => 'Blocked']),
            fn () => $this->repository->softDelete('mold_order', $id),
        ] as $write) {
            $exception = $this->assertThrowsAndReturn(TenantFrozenException::class, $write);
            $this->assertInstanceOf(TenantFrozenException::class, $exception);
            $this->assertSame($this->tenantA->id, $exception->tenantId);
            $this->assertSame('TENANT_FROZEN', TenantFrozenException::ERROR_CODE);
        }

        $row = $this->repository->find('mold_order', $id);
        $this->assertNotNull($row);
        $this->assertSame('Frozen read', $row->name);
        $this->assertSame('active', $row->record_status);
        $this->assertCount(1, $this->repository->get('mold_order'));
    }

    public function test_cached_terminated_tenant_rejects_writes(): void
    {
        $this->context->set($this->tenantB->id);
        $id = $this->repository->insert('mold_order', ['mold_no' => 'T-1', 'name' => 'Before termination']);
        $cached = $this->context->tenant();
        $this->assertNotNull($cached);
        $cached->setAttribute('status', 'terminated');

        foreach ([
            fn () => $this->repository->insert('mold_order', ['mold_no' => 'T-2', 'name' => 'Blocked']),
            fn () => $this->repository->update('mold_order', $id, ['name' => 'Blocked']),
            fn () => $this->repository->softDelete('mold_order', $id),
        ] as $write) {
            $exception = $this->assertThrowsAndReturn(TenantTerminatedException::class, $write);
            $this->assertInstanceOf(TenantTerminatedException::class, $exception);
            $this->assertSame($this->tenantB->id, $exception->tenantId);
        }
    }

    public function test_repository_requires_resolved_tenant_for_reads_and_writes(): void
    {
        $this->assertThrowsAndReturn(TenantNotResolvedException::class, fn () => $this->repository->find('mold_order', 1));
        $this->assertThrowsAndReturn(TenantNotResolvedException::class, fn () => $this->repository->first('mold_order'));
        $this->assertThrowsAndReturn(TenantNotResolvedException::class, fn () => $this->repository->get('mold_order'));
        $this->assertThrowsAndReturn(TenantNotResolvedException::class, fn () => $this->repository->insert('mold_order', [
            'mold_no' => 'X-1',
            'name' => 'No tenant',
        ]));
        $this->assertThrowsAndReturn(TenantNotResolvedException::class, fn () => $this->repository->update('mold_order', 1, ['name' => 'x']));
        $this->assertThrowsAndReturn(TenantNotResolvedException::class, fn () => $this->repository->softDelete('mold_order', 1));
    }

    public function test_whitelist_rejects_unknown_entities_columns_and_injection_payloads(): void
    {
        $this->context->set($this->tenantA->id);
        $id = $this->repository->insert('mold_order', [
            'mold_no' => 'W-1',
            'name' => "literal'); drop table core.sys_tenant; --",
        ]);
        $this->assertGreaterThan(0, $id);

        foreach ([
            'unknown_entity',
            'users; drop table core.sys_tenant',
            'Mold_Order',
            'mold_order; drop table core.sys_tenant',
        ] as $entity) {
            $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->repository->get($entity));
        }

        foreach ([
            '*',
            'Name',
            'name" , "tenant_id',
            'mold_order.name',
            'core.sys_tenant.name',
            'name; drop table core.sys_tenant',
            'name) or 1=1 --',
        ] as $column) {
            $this->assertThrowsAndReturn(
                InvalidArgumentException::class,
                fn () => $this->repository->find('mold_order', $id, [$column]),
            );
            $this->assertThrowsAndReturn(
                InvalidArgumentException::class,
                fn () => $this->repository->first('mold_order', [$column => 'x']),
            );
            $this->assertThrowsAndReturn(
                InvalidArgumentException::class,
                fn () => $this->repository->insert('mold_order', [$column => 'x']),
            );
            $this->assertThrowsAndReturn(
                InvalidArgumentException::class,
                fn () => $this->repository->update('mold_order', $id, [$column => 'x']),
            );
        }

        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->repository->find('mold_order', $id, [123]));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->repository->first('mold_order', [0 => 'x']));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->repository->insert('mold_order', [0 => 'x']));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->repository->update('mold_order', $id, [0 => 'x']));

        $injectionValue = "W-1' OR '1'='1";
        $this->assertNull($this->repository->first('mold_order', ['mold_no' => $injectionValue]));
        $this->assertSame([], $this->repository->get('mold_order', ['mold_no' => $injectionValue]));
        $this->assertNotNull($this->repository->find('mold_order', (string) $id));

        $this->assertSame(2, SysTenant::query()->count());
        $stored = $this->repository->find('mold_order', $id);
        $this->assertSame("literal'); drop table core.sys_tenant; --", $stored?->name);

        $this->assertSame(1, $this->repository->update('mold_order', $id, [
            'name' => "updated'); drop table core.sys_tenant; --",
        ]));
        $this->assertSame("updated'); drop table core.sys_tenant; --", $this->repository->find('mold_order', $id)?->name);
        $this->assertSame(2, SysTenant::query()->count());
    }

    public function test_repository_leaves_session_search_path_untouched(): void
    {
        $original = $this->manager->currentSearchPath();
        $this->context->set($this->tenantA->id);

        $id = $this->repository->insert('mold_order', ['mold_no' => 'S-1', 'name' => 'Search path']);
        $this->repository->find('mold_order', $id);
        $this->repository->update('mold_order', $id, ['name' => 'Search path updated']);
        $this->repository->softDelete('mold_order', $id);

        $this->assertSame($original, $this->manager->currentSearchPath());
        $this->assertSame('core', DB::selectOne('select current_schema() as schema')->schema);
    }

    public function test_entity_definition_validation_and_system_columns(): void
    {
        $definition = new EntityDefinition(
            'sample_entity',
            'sample_table',
            ['name', 'id', 'tenant_id'],
            'id',
            ['name'],
        );

        $this->assertSame([
            'name',
            'id',
            'tenant_id',
            'record_status',
            'version',
            'created_at',
            'created_by',
            'updated_at',
            'updated_by',
        ], $definition->columns);
        $this->assertSame(['name'], $definition->businessKeys);
        $this->assertSame('id', $definition->primaryKey);

        $custom = new EntityDefinition('custom_pk', 'custom_table', ['code', 'name'], 'code', ['code']);
        $this->assertSame('code', $custom->primaryKey);

        foreach ([
            ['Bad Key', 'sample_table', ['name']],
            ['ab', 'sample_table', ['name']],
            ['sample_entity', 'BadTable', ['name']],
            ['sample_entity', 'table; drop table x', ['name']],
            ['sample_entity', 'sample_table', ['Name']],
            ['sample_entity', 'sample_table', ['a']],
            ['sample_entity', 'sample_table', ['name; drop table x']],
            ['sample_entity', 'sample_table', [123]],
            ['sample_entity', 'sample_table', ['name', 'name']],
        ] as [$key, $table, $columns]) {
            $this->assertThrowsAndReturn(
                InvalidArgumentException::class,
                fn () => new EntityDefinition($key, $table, $columns),
            );
        }

        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => new EntityDefinition('sample_entity', 'sample_table', ['name'], 'missing_col'),
        );
        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => new EntityDefinition('sample_entity', 'sample_table', ['name'], 'Name'),
        );
        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => new EntityDefinition('sample_entity', 'sample_table', ['name'], 'id', ['missing_col']),
        );
        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => new EntityDefinition('sample_entity', 'sample_table', ['name'], 'id', ['name', 'name']),
        );
        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => new EntityDefinition('sample_entity', 'sample_table', ['name'], 'id', ['Name']),
        );
        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => new EntityDefinition('sample_entity', 'sample_table', ['name'], 'id', [42]),
        );
    }

    public function test_entity_registry_rejects_duplicates_and_supports_lookup_and_clear(): void
    {
        $this->assertTrue($this->registry->has('mold_order'));
        $this->assertFalse($this->registry->has('missing_entity'));
        $this->assertSame('mold_order', $this->registry->get('mold_order')->table);
        $this->assertArrayHasKey('mold_order', $this->registry->all());

        $duplicateKey = $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->registry->register(
            new EntityDefinition('mold_order', 'different_table', ['name']),
        ));
        $this->assertInstanceOf(InvalidArgumentException::class, $duplicateKey);
        $this->assertStringContainsString('already registered', $duplicateKey->getMessage());

        $duplicateTable = $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->registry->register(
            new EntityDefinition('other_entity', 'mold_order', ['name']),
        ));
        $this->assertInstanceOf(InvalidArgumentException::class, $duplicateTable);
        $this->assertStringContainsString('already registered', $duplicateTable->getMessage());

        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $this->registry->get('missing_entity'));

        $this->registry->clear();
        $this->assertFalse($this->registry->has('mold_order'));
        $this->assertSame([], $this->registry->all());

        $this->registry->register(new EntityDefinition('fresh_entity', 'fresh_table', ['name']));
        $this->assertCount(1, $this->registry->all());
        $this->assertSame('fresh_table', $this->registry->get('fresh_entity')->table);
    }
}
