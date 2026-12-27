<?php

namespace Tests\Feature;

use App\Domain\Tenancy\TenantProvisioningService;
use App\Models\OperationLog;
use App\Models\PackRegistry;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\TenantWizardFixtures;
use Tests\TestCase;

class TenantInitApiTest extends TestCase
{
    use RefreshDatabase;
    use TenantWizardFixtures;

    protected function tearDown(): void
    {
        $this->cleanupWizardSchemas();
        parent::tearDown();
    }

    public function test_admin_wizard_endpoints_require_authentication(): void
    {
        /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> $requests */
        $requests = [
            ['POST', '/api/v1/admin/tenants', []],
            ['PUT', '/api/v1/admin/tenants/1/pack-params', []],
            ['POST', '/api/v1/admin/tenants/1/activate', []],
            ['GET', '/api/v1/admin/tenants/1/bootstrap-report', []],
            ['GET', '/api/v1/admin/packs', []],
            ['GET', '/api/v1/admin/packs/MOLD', []],
            ['POST', '/api/v1/admin/tenants/1/pack-preview', []],
            ['POST', '/api/v1/admin/tenants/1/pack-install', []],
            ['GET', '/api/v1/admin/pack-operations/1', []],
            ['GET', '/api/v1/admin/pack-operations/1/health', []],
        ];

        foreach ($requests as [$method, $uri, $payload]) {
            $this->json($method, $uri, $payload)
                ->assertStatus(401)
                ->assertJsonPath('code', 'UNAUTHENTICATED');
        }
    }

    public function test_rbac_denies_wizard_endpoints_and_writes_denied_audit(): void
    {
        $own = $this->makeTenant(['status' => 'active']);
        $operator = $this->operatorUser($own);
        $sysAdmin = $this->systemAdmin($own);
        $target = $this->wizardTenant();

        /** @var list<array{0: SysUser, 1: string, 2: string, 3: array<string, mixed>, 4: string}> $denied */
        $denied = [
            [$operator, 'POST', '/api/v1/admin/tenants', [], 'admin:tenant:create'],
            [$sysAdmin, 'POST', '/api/v1/admin/tenants', [], 'admin:tenant:create'],
            [$operator, 'GET', '/api/v1/admin/packs', [], 'admin:pack:read'],
            [$operator, 'GET', '/api/v1/admin/packs/MOLD', [], 'admin:pack:read'],
            [$operator, 'POST', "/api/v1/admin/tenants/{$target->id}/pack-preview", [], 'admin:pack:read'],
            [$operator, 'PUT', "/api/v1/admin/tenants/{$target->id}/pack-params", [], 'admin:pack:install'],
            [$operator, 'POST', "/api/v1/admin/tenants/{$target->id}/pack-install", [], 'admin:pack:install'],
            [$operator, 'POST', "/api/v1/admin/tenants/{$target->id}/activate", [], 'admin:pack:install'],
            [$operator, 'GET', "/api/v1/admin/tenants/{$target->id}/bootstrap-report", [], 'admin:pack:read'],
            [$operator, 'GET', '/api/v1/admin/pack-operations/1', [], 'admin:pack:read'],
            [$operator, 'GET', '/api/v1/admin/pack-operations/1/health', [], 'admin:pack:read'],
        ];

        foreach ($denied as [$user, $method, $uri, $payload]) {
            $this->asUser($user)->json($method, $uri, $payload)
                ->assertStatus(403)
                ->assertJsonPath('code', 'FORBIDDEN');
        }

        $logs = OperationLog::query()->where('action', 'access')->where('result', 'denied')->get();
        $this->assertGreaterThanOrEqual(count($denied), $logs->count());

        foreach ($denied as [$user, , , , $permission]) {
            $this->assertTrue($logs->contains(fn (OperationLog $log): bool => $log->actor_id === $user->id
                && is_array($log->after_json)
                && ($log->after_json['permission'] ?? null) === $permission));
        }
    }

    public function test_init1_provisions_tenant_admin_and_base_owner_role_with_audit(): void
    {
        $admin = $this->platformAdmin();
        $code = 'wizard_'.bin2hex(random_bytes(3));
        $response = $this->asUser($admin)->postJson('/api/v1/admin/tenants', [
            'tenant_code' => $code,
            'name' => '宁波模具一厂',
            'admin_name' => '王管理',
            'admin_username' => 'boss',
            'admin_mobile' => '13800000000',
            'admin_email' => 'boss@example.com',
            'admin_password' => 'StrongPass1!',
            'timezone' => 'Asia/Tokyo',
            'locale' => 'en-US',
            'data_region' => 'cn',
            'contact_name' => '联系人',
            'contact_phone' => '13900000000',
            'contact_email' => 'contact@example.com',
        ]);

        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.tenant.tenant_code', $code)
            ->assertJsonPath('data.tenant.name', '宁波模具一厂')
            ->assertJsonPath('data.tenant.status', 'provisioning')
            ->assertJsonPath('data.tenant.timezone', 'Asia/Tokyo')
            ->assertJsonPath('data.tenant.locale', 'en-US')
            ->assertJsonPath('data.tenant.data_region', 'cn')
            ->assertJsonPath('data.tenant.current_pack_id', null)
            ->assertJsonPath('data.tenant.current_pack_version', null)
            ->assertJsonPath('data.admin.username', 'boss')
            ->assertJsonPath('data.admin.name', '王管理')
            ->assertJsonPath('data.admin.status', 'active')
            ->assertJsonPath('data.admin.must_change_password', true)
            ->assertJsonPath('data.admin.roles.0.role_code', TenantProvisioningService::BASE_ROLE_CODE)
            ->assertJsonPath('data.admin.roles.0.archetype', 'system_admin')
            ->assertJsonPath('data.role.role_code', TenantProvisioningService::BASE_ROLE_CODE)
            ->assertJsonPath('data.role.enabled', true);

        $tenantId = (int) $response->json('data.tenant.id');
        $adminId = (int) $response->json('data.admin.id');
        $this->trackWizardTenant($tenantId);
        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('StrongPass1!', $body);
        $this->assertStringNotContainsString('password_hash', $body);
        $adminData = $response->json('data.admin');
        $this->assertIsArray($adminData);
        $this->assertArrayNotHasKey('password', $adminData);
        $this->assertArrayNotHasKey('admin_password', $adminData);

        $tenant = SysTenant::query()->findOrFail($tenantId);
        $this->assertSame('provisioning', $tenant->status);
        $this->assertSame('联系人', $tenant->contact_name);
        $this->assertSame('13900000000', $tenant->contact_phone);
        $this->assertSame('contact@example.com', $tenant->contact_email);

        $role = SysRole::query()->where('tenant_id', $tenantId)->where('role_code', 'BASE_TENANT_OWNER')->firstOrFail();
        $user = SysUser::query()->findOrFail($adminId);
        $this->assertSame($tenantId, $user->tenant_id);
        $this->assertSame('王管理', $user->name);
        $this->assertSame('13800000000', $user->mobile);
        $this->assertSame('boss@example.com', $user->email);
        $this->assertTrue($user->must_change_password);
        $this->assertSame('active', $user->status);
        $this->assertNotSame('StrongPass1!', $user->password_hash);
        $this->assertTrue(Hash::check('StrongPass1!', $user->password_hash));
        $dataScope = $role->data_scope;
        $perms = $role->permissions;
        $packPerms = is_array($perms['admin']['pack'] ?? null) ? $perms['admin']['pack'] : [];
        $this->assertSame([TenantProvisioningService::BASE_ROLE_CODE, 'system_admin', 'all'], [$role->role_code, $role->archetype, $dataScope['type'] ?? null]);
        $this->assertNull($role->pack_id);
        $this->assertTrue($role->enabled);
        $this->assertContains('install', $packPerms);
        $this->assertContains('confirm', $packPerms);
        $attached = DB::table('core.sys_user_role')
            ->where('user_id', $user->id)
            ->where('role_id', $role->id)
            ->where('tenant_id', $tenantId)
            ->exists();
        $this->assertTrue($attached);

        $log = $this->lastLog('tenant.provision');
        $this->assertSame(['sys_tenant', (string) $tenantId, $tenantId, 'human', $admin->id, 'success'], [
            $log->object_type, $log->object_id, $log->tenant_id, $log->actor_type, $log->actor_id, $log->result,
        ]);
        $this->assertSame($code, $log->after_json['tenant_code'] ?? null);
        $this->assertSame('boss', $log->after_json['admin_username'] ?? null);
        $this->assertSame('BASE_TENANT_OWNER', $log->after_json['admin_role_code'] ?? null);
        $this->assertStringNotContainsString('StrongPass1!', (string) json_encode([$log->before_json, $log->after_json]));
    }

    public function test_init1_generates_r_one_time_admin_password_for_login(): void
    {
        $admin = $this->platformAdmin();
        $response = $this->asUser($admin)->postJson('/api/v1/admin/tenants', [
            'tenant_code' => 'wizard_'.bin2hex(random_bytes(3)),
            'name' => 'Generated Tenant',
            'admin_name' => 'Admin',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.admin.username', 'admin')
            ->assertJsonPath('data.tenant.timezone', 'Asia/Shanghai')
            ->assertJsonPath('data.tenant.locale', 'zh-CN')
            ->assertJsonPath('data.admin.must_change_password', true);
        $tenantId = (int) $response->json('data.admin.tenant_id');
        $this->trackWizardTenant($tenantId);
        $generated = $response->json('data.generated_password');
        $this->assertIsString($generated);
        $this->assertNotSame('', $generated);
        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('password_hash', $body);
        $this->assertArrayNotHasKey('password', $response->json('data.admin'));

        $user = SysUser::query()->where('tenant_id', $tenantId)->firstOrFail();
        $this->assertSame('Admin', $user->name);
        $this->assertTrue($user->must_change_password);
        $this->assertTrue(Hash::check($generated, $user->password_hash));
        $log = $this->lastLog('tenant.provision');
        $encoded = (string) json_encode([$log->after_json, $log->before_json]);
        $this->assertStringNotContainsString($generated, $encoded);
        $this->assertSame($tenantId, $log->tenant_id);

        $tenant = SysTenant::query()->findOrFail($tenantId);
        $tenant->update(['status' => 'active']);
        $this->postJson('/api/v1/auth/login', [
            'tenant_code' => $tenant->tenant_code,
            'username' => 'admin',
            'password' => $generated,
        ])->assertOk()->assertJsonPath('data.must_change_password', true);
    }

    public function test_init1_rejects_duplicate_code_and_invalid_fields(): void
    {
        $admin = $this->platformAdmin();
        $this->wizardTenant(['tenant_code' => 'dup_code_1']);
        $tenantsBefore = SysTenant::query()->count();
        $usersBefore = SysUser::query()->count();
        $rolesBefore = SysRole::query()->count();

        $base = ['tenant_code' => 'dup_code_1', 'name' => 'Dup', 'admin_name' => 'Admin'];
        $this->asUser($admin)->postJson('/api/v1/admin/tenants', $base)
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonValidationErrors(['tenant_code']);
        $this->asUser($admin)->postJson('/api/v1/admin/tenants', ['tenant_code' => '1bad'] + $base)
            ->assertStatus(422)->assertJsonValidationErrors(['tenant_code']);
        $this->asUser($admin)->postJson('/api/v1/admin/tenants', ['tenant_code' => 'weak_pass_1', 'admin_password' => 'short'] + $base)
            ->assertStatus(422)->assertJsonValidationErrors(['admin_password']);
        $this->asUser($admin)->postJson('/api/v1/admin/tenants', ['timezone' => 'Invalid/Zone'] + $base)
            ->assertStatus(422)->assertJsonValidationErrors(['timezone']);
        $this->asUser($admin)->postJson('/api/v1/admin/tenants', ['admin_email' => 'not-an-email'] + $base)
            ->assertStatus(422)->assertJsonValidationErrors(['admin_email']);
        $this->asUser($admin)->postJson('/api/v1/admin/tenants', ['tenant_code' => 'missing_name_1', 'name' => ''])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'admin_name']);

        $this->assertSame($tenantsBefore, SysTenant::query()->count());
        $this->assertSame($usersBefore, SysUser::query()->count());
        $this->assertSame($rolesBefore, SysRole::query()->count());
        $this->assertSame(0, SysTenant::query()->where('tenant_code', 'weak_pass_1')->count());
    }

    public function test_init2_catalog_lists_published_packs_and_detail_without_internal_paths(): void
    {
        $admin = $this->platformAdmin();
        $published = $this->publishMoldFixture();
        $this->publishDraftCopy($published);

        $counts = ['tables' => 1, 'roles' => 2, 'forms' => 1, 'automations' => 2, 'agents' => 1, 'dashboards' => 1, 'dictionaries' => 1];
        $list = $this->asUser($admin)->getJson('/api/v1/admin/packs');
        $list->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.packs.0.pack_id', 'MOLD')
            ->assertJsonPath('data.packs.0.name', '模具行业包')
            ->assertJsonPath('data.packs.0.version', '1.0.0')
            ->assertJsonPath('data.packs.0.description', '模具制造行业基础包')
            ->assertJsonPath('data.packs.0.status', 'published')
            ->assertJsonPath('data.packs.0.main_entity', 'mold_project')
            ->assertJsonPath('data.packs.0.main_table', 'mold_project')
            ->assertJsonPath('data.packs.0.main_object', ['key' => 'mold_no', 'label' => '模具编号', 'entity' => 'mold_project'])
            ->assertJsonPath('data.packs.0.process.main_entity', 'mold_project')
            ->assertJsonPath('data.packs.0.process.initial', 'designing')
            ->assertJsonPath('data.packs.0.process.states.0', ['code' => 'designing', 'label' => '设计中', 'is_terminal' => false])
            ->assertJsonCount(6, 'data.packs.0.process.states')
            ->assertJsonCount(7, 'data.packs.0.process.transitions')
            ->assertJsonPath('data.packs.0.process.transitions.0.code', 'start_progress')
            ->assertJsonPath('data.packs.0.process.transitions.0.from', ['designing'])
            ->assertJsonPath('data.packs.0.process.transitions.0.to', 'in_progress')
            ->assertJsonPath('data.packs.0.resources', $counts)
            ->assertJsonPath('data.packs.0.counts', $counts)
            ->assertJsonPath('data.packs.0.sample.form', ['code' => 'F1', 'name' => '模具项目表单'])
            ->assertJsonPath('data.packs.0.sample.dashboard', ['code' => 'DB1', 'name' => '项目概览'])
            ->assertJsonPath('data.packs.0.manifest_checksum', $published->manifest_checksum);
        $this->assertNoInternalPaths((string) $list->getContent());

        $this->asUser($admin)->getJson('/api/v1/admin/packs?status=draft')
            ->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.packs.0.version', '0.9.0')
            ->assertJsonPath('data.packs.0.name', 'Draft MOLD')
            ->assertJsonPath('data.packs.0.status', 'draft');

        $this->asUser($admin)->getJson('/api/v1/admin/packs?status=bogus')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonValidationErrors(['status']);

        $detail = $this->asUser($admin)->getJson('/api/v1/admin/packs/MOLD');
        $detail->assertOk()
            ->assertJsonPath('data.pack_id', 'MOLD')
            ->assertJsonPath('data.version', '1.0.0')
            ->assertJsonPath('data.detail.entities.0.key', 'mold_project')
            ->assertJsonPath('data.detail.entities.0.table', 'mold_project')
            ->assertJsonPath('data.detail.entities.0.code', 'D1')
            ->assertJsonPath('data.detail.entities.0.fields', 15)
            ->assertJsonPath('data.detail.roles', [['code' => 'R1', 'name' => '项目经理'], ['code' => 'R2', 'name' => '操作工']])
            ->assertJsonPath('data.detail.forms', [['code' => 'F1', 'name' => '模具项目表单']])
            ->assertJsonPath('data.detail.automations', [['code' => 'A1', 'name' => '项目启动通知'], ['code' => 'A2', 'name' => '每日超期提醒']])
            ->assertJsonPath('data.detail.agents', [['code' => 'G1', 'name' => '项目周报助手']])
            ->assertJsonPath('data.detail.dashboards', [['code' => 'DB1', 'name' => '项目概览']])
            ->assertJsonPath('data.detail.dictionaries', [['code' => 'MOLD.project_status', 'name' => '项目状态']])
            ->assertJsonPath('data.detail.coding_rules', [['code' => 'mold_no', 'name' => 'mold_no']]);
        $this->assertNoInternalPaths((string) $detail->getContent());

        $this->asUser($admin)->getJson('/api/v1/admin/packs/MOLD?version=9.9.9')
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->getJson('/api/v1/admin/packs/NOPE')
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->getJson('/api/v1/admin/packs/MOLD?version=0.9.0')
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->getJson('/api/v1/admin/packs/bad%20id')
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
    }

    public function test_init2_catalog_orders_industries_with_mold_last(): void
    {
        $admin = $this->platformAdmin();
        $published = $this->publishMoldFixture();

        foreach (['DSGN', 'FURN', 'LIGHT', 'CHGR', 'CONS', 'TEXT', 'ZZZZ'] as $packId) {
            PackRegistry::create([
                'pack_id' => $packId,
                'version' => '1.0.0',
                'name' => $packId.' Pack',
                'core_version_range' => $published->core_version_range,
                'manifest' => $published->manifest,
                'manifest_checksum' => $published->manifest_checksum,
                'signature' => null,
                'status' => 'published',
                'counts' => $published->counts,
                'published_at' => now(),
            ]);
        }

        $response = $this->asUser($admin)->getJson('/api/v1/admin/packs');
        $response->assertOk()->assertJsonPath('data.count', 8);
        $packs = $response->json('data.packs');
        $this->assertIsArray($packs);
        $this->assertSame(
            ['TEXT', 'CONS', 'CHGR', 'LIGHT', 'FURN', 'DSGN', 'ZZZZ', 'MOLD'],
            array_column($packs, 'pack_id'),
        );
    }

    public function test_init3_preview_returns_report_and_audits_without_side_effects(): void
    {
        $admin = $this->platformAdmin();
        $published = $this->publishMoldFixture();
        $tenant = $this->wizardTenant();
        $otherAdminTenant = $this->makeTenant(['status' => 'active']);
        $otherSystemAdmin = $this->systemAdmin($otherAdminTenant);
        $before = $this->businessCounts();
        $logsBefore = OperationLog::query()->count();

        $response = $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-preview", ['pack_id' => 'MOLD']);
        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.pack', ['pack_id' => 'MOLD', 'version' => '1.0.0', 'checksum' => $published->manifest_checksum])
            ->assertJsonPath('data.compatible', true)
            ->assertJsonPath('data.conflicts', [])
            ->assertJsonPath('data.ddl.schema', 'tenant_'.$tenant->id)
            ->assertJsonPath('data.ddl.tables', [['name' => 'erik_mold_project', 'columns' => 22, 'indexes' => 4, 'unique' => 1]])
            ->assertJsonPath('data.resources', ['roles' => 2, 'forms' => 1, 'automations' => 2, 'agents' => 1, 'dashboards' => 1, 'dictionaries' => 1, 'seed_rows' => 0])
            ->assertJsonPath('data.defaults', ['timezone' => 'Asia/Shanghai', 'attachment_max_mb' => 20, 'scan_interval_min' => 10])
            ->assertJsonPath('data.fallbacks', [])
            ->assertJsonPath('data.rollback_plan', ['drop_schema:tenant_'.$tenant->id, 'delete_pack_binding', 'revoke_seed'])
            ->assertJsonPath('data.rollbacks', ['drop_schema:tenant_'.$tenant->id, 'delete_pack_binding', 'revoke_seed']);
        $this->assertGreaterThanOrEqual(50, (int) $response->json('data.ddl.estimated_duration_ms'));
        $this->assertNoInternalPaths((string) $response->getContent());

        $this->assertSame($before, $this->businessCounts());
        $this->assertSame($logsBefore + 1, OperationLog::query()->count());
        $residue = DB::select(
            'select nspname from pg_catalog.pg_namespace where nspname = ? or nspname like ?',
            ['tenant_'.$tenant->id, 'preview_'.$tenant->id.'_%'],
        );
        $this->assertSame([], $residue);

        $log = $this->lastLog('pack.preview');
        $this->assertSame(['sys_tenant', (string) $tenant->id, $tenant->id, 'MOLD', '1.0.0', 'human', $admin->id, 'success'], [
            $log->object_type, $log->object_id, $log->tenant_id, $log->pack_id, $log->pack_version, $log->actor_type, $log->actor_id, $log->result,
        ]);
        $this->assertSame([
            'pack_id' => 'MOLD',
            'version' => '1.0.0',
            'checksum' => $published->manifest_checksum,
            'tenant_id' => $tenant->id,
            'compatible' => true,
            'conflicts_count' => 0,
        ], $log->after_json);
        $this->assertNull($log->before_json);

        $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-preview", ['pack_id' => 'MOLD', 'version' => '1.0.0'])
            ->assertOk()->assertJsonPath('data.pack.version', '1.0.0');
        $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-preview", ['pack_id' => 'NOPE'])
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-preview", ['pack_id' => 'MOLD', 'version' => '9.9.9'])
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-preview", [])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonValidationErrors(['pack_id']);
        $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-preview", ['pack_id' => 'bad id!'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonValidationErrors(['pack_id']);
        $this->asUser($admin)->postJson('/api/v1/admin/tenants/999999/pack-preview', ['pack_id' => 'MOLD'])
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->postJson('/api/v1/admin/tenants/not-a-number/pack-preview', ['pack_id' => 'MOLD'])
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        $this->asUser($otherSystemAdmin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-preview", ['pack_id' => 'MOLD'])
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        $this->assertSame($before, $this->businessCounts());
    }
}
