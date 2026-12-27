<?php

namespace Tests\Support;

use App\Domain\Pack\SqlNaming;
use App\Models\DictionaryItem;
use App\Models\PackInstalledDefinition;
use App\Models\PackRegistry;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\TenantPackBinding;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Shared fixtures/helpers for RecordServiceTest: demo pack manifest (demo_item
 * + stateful mold_project), tenant schema/tables, dictionaries, state
 * definition, seeded rows and cleanup.
 */
final class RecordTestKit
{
    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function createTenant(array $overrides = []): SysTenant
    {
        $suffix = bin2hex(random_bytes(4));

        return SysTenant::create(array_merge([
            'tenant_code' => 'RT'.$suffix,
            'name' => 'Record Tenant '.$suffix,
            'status' => 'active',
            'timezone' => 'Asia/Shanghai',
            'locale' => 'zh-CN',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function createUser(SysTenant $tenant, array $overrides = []): SysUser
    {
        $suffix = bin2hex(random_bytes(4));

        return SysUser::create(array_merge([
            'tenant_id' => $tenant->id,
            'username' => 'rec_user_'.$suffix,
            'name' => 'Record User '.$suffix,
            'password_hash' => 'hash',
            'must_change_password' => false,
            'status' => 'active',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $roleOverrides
     * @return array{0: SysUser, 1: SysRole}
     */
    public static function createUserWithRole(SysTenant $tenant, string $archetype, array $roleOverrides = []): array
    {
        $suffix = bin2hex(random_bytes(4));
        $role = SysRole::create(array_merge([
            'tenant_id' => $tenant->id,
            'role_code' => 'R_'.strtoupper($archetype).'_'.$suffix,
            'name' => $archetype.' '.$suffix,
            'archetype' => $archetype,
            'permissions' => [],
            'data_scope' => ['type' => 'all'],
        ], $roleOverrides));
        $user = self::createUser($tenant);
        $user->roles()->attach($role->id, ['tenant_id' => $user->tenant_id]);

        return [$user, $role];
    }

    /**
     * @param  array<string, list<string>|string>  $entities
     * @param  array<string, mixed>  $roleOverrides
     */
    public static function createEntityAdmin(
        SysTenant $tenant,
        array $entities = ['demo_item' => ['*'], 'mold_project' => ['*']],
        string $archetype = 'domain_admin',
        array $roleOverrides = [],
    ): SysUser {
        [$user] = self::createUserWithRole($tenant, $archetype, array_merge([
            'permissions' => ['entities' => $entities],
            'data_scope' => ['type' => 'all'],
        ], $roleOverrides));

        return $user;
    }

    public static function installPack(SysTenant $tenant): TenantPackBinding
    {
        $registry = PackRegistry::query()->where('pack_id', 'DEMO')->where('version', '1.0.0')->first();

        if (! $registry instanceof PackRegistry) {
            PackRegistry::create([
                'pack_id' => 'DEMO',
                'version' => '1.0.0',
                'name' => 'Demo Pack',
                'core_version_range' => '>=1.0.0 <2.0.0',
                'manifest' => ['files' => ['entities' => ['entities' => self::demoEntities()]]],
                'manifest_checksum' => str_repeat('a', 64),
                'status' => 'published',
                'counts' => [],
                'published_at' => now(),
            ]);
        }

        $binding = TenantPackBinding::create([
            'tenant_id' => $tenant->id,
            'pack_id' => 'DEMO',
            'pack_version' => '1.0.0',
            'binding_status' => 'active',
            'schema_name' => 'tenant_'.$tenant->id,
            'installed_at' => now(),
            'activated_at' => now(),
        ]);

        $body = self::stateBody();
        PackInstalledDefinition::create([
            'tenant_id' => $tenant->id,
            'pack_id' => 'DEMO',
            'pack_version' => '1.0.0',
            'def_type' => 'state',
            'code' => 'mold_project',
            'body_json' => $body,
            'checksum' => hash('sha256', (string) json_encode($body)),
        ]);

        foreach (self::dictionaryItems() as [$dict, $code, $label, $sort, $status]) {
            DictionaryItem::create([
                'tenant_id' => $tenant->id,
                'dict_code' => $dict,
                'item_code' => $code,
                'item_label' => $label,
                'sort' => $sort,
                'status' => $status,
                'source' => 'tenant_override',
            ]);
        }

        self::createTables($tenant->id);

        return $binding;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function demoEntities(): array
    {
        return [
            [
                'key' => 'demo_item',
                'table_name' => 'demo_item',
                'fields' => [
                    ['key' => 'code', 'type' => 'string', 'length' => 12, 'required' => true, 'unique' => true],
                    ['key' => 'title', 'type' => 'string', 'length' => 10, 'required' => true],
                    ['key' => 'qty', 'type' => 'integer', 'required' => true],
                    ['key' => 'count', 'type' => 'integer'],
                    ['key' => 'price', 'type' => 'decimal', 'precision' => 6, 'scale' => 2],
                    ['key' => 'active', 'type' => 'boolean'],
                    ['key' => 'status', 'type' => 'enum', 'dictionary' => 'DEMO.status', 'required' => true],
                    ['key' => 'level', 'type' => 'enum', 'values' => ['low', 'normal', 'high']],
                    ['key' => 'mode', 'type' => 'string', 'length' => 16],
                    ['key' => 'reason', 'type' => 'string', 'length' => 20],
                    ['key' => 'note', 'type' => 'text'],
                    ['key' => 'start_date', 'type' => 'date'],
                    ['key' => 'end_date', 'type' => 'date'],
                    ['key' => 'plan_start', 'type' => 'date'],
                    ['key' => 'plan_finish', 'type' => 'date'],
                    ['key' => 'owner_ref', 'type' => 'reference', 'ref' => 'sys_user'],
                    ['key' => 'parent_ref', 'type' => 'reference', 'ref' => 'demo_item'],
                    ['key' => 'file_id', 'type' => 'attachment'],
                    ['key' => 'meta', 'type' => 'json'],
                    ['key' => 'total', 'type' => 'computed'],
                    ['key' => 'secret', 'type' => 'string', 'length' => 16],
                    ['key' => 'closed_at', 'type' => 'datetime'],
                ],
                'validations' => [
                    ['rule' => 'price_non_negative', 'expr' => 'price >= 0'],
                    ['rule' => 'plan_finish_gte_plan_start', 'expr' => 'plan_finish >= plan_start'],
                ],
                'unique_keys' => [
                    ['columns' => ['mode', 'reason']],
                ],
            ],
            [
                'key' => 'mold_project',
                'table_name' => 'mold_project',
                'fields' => [
                    ['key' => 'mold_no', 'type' => 'string', 'length' => 32, 'required' => true, 'unique' => true],
                    ['key' => 'name', 'type' => 'string', 'length' => 64, 'required' => true],
                    ['key' => 'status', 'type' => 'enum', 'dictionary' => 'MOLD.status', 'required' => true],
                    ['key' => 'amount', 'type' => 'decimal', 'precision' => 12, 'scale' => 2],
                    ['key' => 'production_mode', 'type' => 'string', 'length' => 32],
                    ['key' => 'due_date', 'type' => 'date'],
                    ['key' => 'plan_start', 'type' => 'date'],
                    ['key' => 'plan_finish', 'type' => 'date'],
                    ['key' => 'assembly_confirmed_at', 'type' => 'datetime'],
                    ['key' => 'is_frozen', 'type' => 'boolean'],
                ],
                'validations' => [
                    ['rule' => 'plan_finish_gte_plan_start', 'expr' => 'plan_finish is null or plan_start is null or plan_finish >= plan_start'],
                ],
            ],
        ];
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: int, 4: string}>
     */
    public static function dictionaryItems(): array
    {
        return [
            ['DEMO.status', 'draft', '草稿', 10, 'enabled'],
            ['DEMO.status', 'paused', '暂停', 15, 'enabled'],
            ['DEMO.status', 'done', '完成', 20, 'enabled'],
            ['DEMO.status', 'legacy', '旧状态', 30, 'disabled'],
            ['MOLD.status', 'designing', '设计中', 10, 'enabled'],
            ['MOLD.status', 'in_progress', '进行中', 20, 'enabled'],
            ['MOLD.status', 'pending_approval', '待审批', 30, 'enabled'],
            ['MOLD.status', 'paused', '暂停', 40, 'enabled'],
            ['MOLD.status', 'completed', '已完成', 50, 'enabled'],
            ['MOLD.status', 'cancelled', '已取消', 60, 'enabled'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function stateBody(): array
    {
        return [
            'main_entity' => 'mold_project',
            'status_field' => 'status',
            'states' => [
                ['code' => 'designing', 'allows_edit' => true],
                ['code' => 'in_progress', 'allows_edit' => true],
                ['code' => 'pending_approval', 'sensitive' => true],
                ['code' => 'paused', 'is_exception' => true],
                ['code' => 'completed', 'is_terminal' => true],
                ['code' => 'cancelled', 'is_terminal' => true, 'is_exception' => true, 'sensitive' => true],
            ],
            'transitions' => [
                ['code' => 'start_progress', 'from' => ['designing'], 'to' => 'in_progress', 'guard' => 'not_frozen'],
                ['code' => 'submit_approval', 'from' => ['in_progress'], 'to' => 'pending_approval', 'requires_approval' => true],
                ['code' => 'approve', 'from' => ['pending_approval'], 'to' => 'in_progress', 'requires_approval' => true],
                ['code' => 'complete', 'from' => ['in_progress'], 'to' => 'completed', 'guard' => 'all_children_completed'],
                ['code' => 'pause', 'from' => ['in_progress'], 'to' => 'paused', 'guard' => "amount >= 100 and (production_mode in ('internal', 'outsourced') or current_user.roles contains 'R8')"],
                ['code' => 'resume', 'from' => ['paused'], 'to' => 'in_progress'],
                ['code' => 'cancel', 'from' => ['*'], 'to' => 'cancelled', 'requires_approval' => true],
                ['code' => 'reopen', 'from' => ['completed'], 'to' => 'designing', 'guard' => 'is_frozen == true'],
                ['code' => 'sneaky_cancel', 'from' => ['*'], 'to' => 'cancelled'],
            ],
        ];
    }

    public static function createTables(int $tenantId): void
    {
        $schema = 'tenant_'.$tenantId;
        $demoTable = SqlNaming::quote($schema).'.'.SqlNaming::quote(SqlNaming::physicalTable('demo_item'));
        $moldTable = SqlNaming::quote($schema).'.'.SqlNaming::quote(SqlNaming::physicalTable('mold_project'));
        DB::statement('create schema "'.$schema.'"');

        DB::statement(<<<SQL
            create table {$demoTable} (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                code varchar(12) not null,
                title varchar(10) not null,
                qty integer not null,
                count integer,
                price numeric(6,2),
                active boolean,
                status varchar(32) not null,
                level varchar(32),
                mode varchar(16),
                reason varchar(20),
                note text,
                start_date date,
                end_date date,
                plan_start date,
                plan_finish date,
                owner_ref bigint,
                parent_ref bigint,
                file_id bigint,
                meta jsonb,
                secret varchar(16),
                closed_at timestamptz,
                record_status varchar(16) not null default 'active',
                version integer not null default 1,
                created_at timestamptz not null default now(),
                created_by bigint,
                updated_at timestamptz,
                updated_by bigint,
                constraint demo_item_tenant_code_unique unique (tenant_id, code)
            )
        SQL);

        DB::statement(<<<SQL
            create table {$moldTable} (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                mold_no varchar(32) not null,
                name varchar(64) not null,
                status varchar(32) not null default 'designing',
                amount numeric(12,2),
                production_mode varchar(32),
                due_date date,
                plan_start date,
                plan_finish date,
                assembly_confirmed_at timestamptz,
                is_frozen boolean not null default false,
                record_status varchar(16) not null default 'active',
                version integer not null default 1,
                created_at timestamptz not null default now(),
                created_by bigint,
                updated_at timestamptz,
                updated_by bigint,
                constraint mold_project_tenant_no_unique unique (tenant_id, mold_no)
            )
        SQL);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function validData(array $overrides = []): array
    {
        return array_merge([
            'code' => 'C-'.strtoupper(substr(bin2hex(random_bytes(3)), 0, 5)),
            'title' => '测试',
            'qty' => 2,
            'count' => 5,
            'price' => '12.50',
            'active' => true,
            'status' => 'draft',
            'level' => 'low',
            'mode' => 'fast',
            'note' => '备注',
            'start_date' => '2026-01-10',
            'end_date' => '2026-01-20',
            'plan_start' => '2026-02-01',
            'plan_finish' => '2026-02-10',
            'owner_ref' => 5,
            'parent_ref' => 6,
            'file_id' => 7,
            'meta' => ['k' => 'v'],
            'closed_at' => '2026-05-01T10:20:30Z',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function seedDemo(SysTenant $tenant, array $overrides = []): int
    {
        $row = array_merge([
            'tenant_id' => $tenant->id,
            'code' => 'S-'.strtoupper(substr(bin2hex(random_bytes(3)), 0, 5)),
            'title' => '种子',
            'qty' => 1,
            'price' => '10.00',
            'active' => true,
            'status' => 'draft',
            'level' => 'low',
            'mode' => 'seed',
            'note' => null,
            'meta' => json_encode(['seed' => true]),
            'record_status' => 'active',
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
            'created_by' => null,
            'updated_by' => null,
        ], $overrides);

        if (is_array($row['meta'] ?? null)) {
            $row['meta'] = json_encode($row['meta']);
        }

        return (int) DB::table('tenant_'.$tenant->id.'.demo_item')->insertGetId($row);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function seedMold(SysTenant $tenant, array $overrides = []): int
    {
        return (int) DB::table('tenant_'.$tenant->id.'.mold_project')->insertGetId(array_merge([
            'tenant_id' => $tenant->id,
            'mold_no' => 'M-'.strtoupper(substr(bin2hex(random_bytes(3)), 0, 5)),
            'name' => '原始模具',
            'status' => 'designing',
            'amount' => '200.00',
            'production_mode' => 'internal',
            'due_date' => '2026-12-31',
            'plan_start' => '2026-12-01',
            'plan_finish' => '2026-12-20',
            'is_frozen' => false,
            'record_status' => 'active',
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
            'created_by' => null,
            'updated_by' => null,
        ], $overrides));
    }

    /**
     * @param  list<int>  $tenantIds
     */
    public static function dropTenantSchemas(array $tenantIds): void
    {
        foreach ($tenantIds as $tenantId) {
            try {
                DB::statement('drop schema if exists "tenant_'.$tenantId.'" cascade');
            } catch (Throwable) {
                // Best-effort cleanup; RefreshDatabase also rolls back test transactions.
            }
        }
    }
}
