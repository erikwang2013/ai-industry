<?php

namespace Tests\Feature;

use App\Filament\Pages\PackCatalog;
use App\Filament\Pages\TenantList;
use App\Filament\Pages\TenantWizard;
use App\Filament\Support\AdminContext;
use App\Models\OperationLog;
use App\Models\PackRegistry;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\TenantWizardFixtures;
use Tests\TestCase;

class AdminPanelWizardTest extends TestCase
{
    use RefreshDatabase;
    use TenantWizardFixtures;

    protected function tearDown(): void
    {
        $this->cleanupWizardSchemas();
        parent::tearDown();
    }

    public function test_pack_catalog_orders_mold_last_shows_manifest_and_enforces_permission(): void
    {
        $admin = $this->platformAdmin();
        $published = $this->publishMoldFixture();
        $this->publishDraftCopy($published);

        foreach (['DSGN', 'LIGHT', 'TEXT', 'ZZZZ'] as $packId) {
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

        $this->actingAs($admin, 'admin')
            ->get('/admin/packs')
            ->assertOk()
            ->assertSee('已发布行业包（共 5 个）')
            ->assertDontSee('Draft MOLD')
            ->assertSeeInOrder(['TEXT', 'LIGHT', 'DSGN', 'ZZZZ', 'MOLD'], false);

        Livewire::actingAs($admin, 'admin')
            ->test(PackCatalog::class)
            ->assertSee('模具行业包')
            ->call('showPack', 'MOLD', '1.0.0')
            ->assertSet('packId', 'MOLD')
            ->assertSee('清单详情：MOLD v1.0.0')
            ->assertSee('模具制造行业基础包')
            ->assertSee($published->manifest_checksum)
            ->assertSee('mold_project')
            ->assertSee('项目经理')
            ->assertSee('项目周报助手')
            ->call('clearPack')
            ->assertSet('packId', '')
            ->call('showPack', 'NOPE')
            ->assertSet('detail', null)
            ->assertSee('Published pack [NOPE] was not found.');

        ['tenant' => $own, 'operator' => $operator] = $this->ownTenantWithOperator();
        $this->actingAs($operator, 'admin')->get('/admin/packs')->assertForbidden();

        $this->actingAs($this->systemAdmin($own), 'admin')
            ->get('/admin/packs')
            ->assertOk()
            ->assertSee('已发布行业包');
    }

    public function test_tenant_list_scopes_visibility_and_platform_admin_switches_tenant_session(): void
    {
        $admin = $this->platformAdmin();
        $own = SysTenant::query()->findOrFail($admin->tenant_id);
        $other = $this->makeTenant(['status' => 'active', 'name' => '宁波模具二厂', 'tenant_code' => 'NB02']);

        $this->actingAs($admin, 'admin')
            ->get('/admin/tenants')
            ->assertOk()
            ->assertSee($own->tenant_code)
            ->assertSee('宁波模具二厂');

        Livewire::actingAs($admin, 'admin')
            ->test(TenantList::class)
            ->assertSee('可见租户')
            ->call('selectTenant', $other->id)
            ->assertSet('notice', '已切换当前租户：宁波模具二厂')
            ->assertSee('当前');

        $this->assertSame($other->id, session(AdminContext::SESSION_TENANT_KEY));

        Livewire::actingAs($admin, 'admin')
            ->test(TenantList::class)
            ->call('selectTenant', 999999)
            ->assertSet('errorMessage', '无权访问该租户。');

        $sysAdmin = $this->systemAdmin($own);
        $this->actingAs($sysAdmin, 'admin')
            ->get('/admin/tenants')
            ->assertOk()
            ->assertSee($own->tenant_code)
            ->assertDontSee('NB02');
    }

    public function test_wizard_init1_provisions_tenant_and_enforces_validation_and_permission(): void
    {
        $admin = $this->platformAdmin();
        $this->publishMoldFixture();

        Livewire::actingAs($admin, 'admin')
            ->test(TenantWizard::class)
            ->assertSee('步骤 1 · 租户基本信息')
            ->set('info.tenant_code', '1bad')
            ->set('info.name', '宁波模具一厂')
            ->set('info.admin_name', '王管理')
            ->call('provisionTenant')
            ->assertSet('step', 1)
            ->assertSet('stepErrors', fn (mixed $errors): bool => is_array($errors) && isset($errors['tenant_code']))
            ->assertSee('The tenant code field format is invalid.');

        $code = 'wz_'.bin2hex(random_bytes(3));

        $component = Livewire::actingAs($admin, 'admin')
            ->test(TenantWizard::class)
            ->set('info.tenant_code', $code)
            ->set('info.name', '宁波模具一厂')
            ->set('info.admin_name', '王管理')
            ->set('info.admin_username', 'boss')
            ->set('info.admin_password', 'StrongPass1!')
            ->set('info.timezone', 'Asia/Tokyo')
            ->call('provisionTenant')
            ->assertSet('step', 2)
            ->assertSet('provisioned.tenant_code', $code)
            ->assertSet('provisioned.admin_username', 'boss')
            ->assertSet('provisioned.admin_role', 'BASE_TENANT_OWNER')
            ->assertSee('选择行业包')
            ->assertSee('MOLD');

        $tenantId = (int) $component->get('tenantId');
        $this->trackWizardTenant($tenantId);
        $this->assertStringNotContainsString('StrongPass1!', (string) $component->html());

        $tenant = SysTenant::query()->findOrFail($tenantId);
        $this->assertSame('provisioning', $tenant->status);
        $this->assertSame('Asia/Tokyo', $tenant->timezone);
        $this->assertSame(1, SysUser::query()->where('tenant_id', $tenantId)->where('username', 'boss')->count());
        $this->assertSame(1, SysRole::query()->where('tenant_id', $tenantId)->where('role_code', 'BASE_TENANT_OWNER')->count());
        $log = $this->lastLog('tenant.provision');
        $this->assertSame(['sys_tenant', (string) $tenantId, $tenantId, $admin->id], [
            $log->object_type, $log->object_id, $log->tenant_id, $log->actor_id,
        ]);

        $own = $this->makeTenant(['status' => 'active']);
        $sysAdmin = $this->systemAdmin($own);
        $tenantsBefore = SysTenant::query()->count();
        Livewire::actingAs($sysAdmin, 'admin')
            ->test(TenantWizard::class)
            ->set('info.tenant_code', 'wz_denied_1')
            ->set('info.name', '无权租户')
            ->set('info.admin_name', 'Admin')
            ->call('provisionTenant')
            ->assertSet('step', 1)
            ->assertSet('errorMessage', '无权限执行该操作。');
        $this->assertSame($tenantsBefore, SysTenant::query()->count());

        $operator = $this->operatorUser($own);
        $this->actingAs($operator, 'admin')->get('/admin/tenant-wizard')->assertForbidden();
        $this->actingAs($operator, 'admin')->get('/admin/tenants')->assertForbidden();
    }

    public function test_wizard_init2_to_init4_preview_params_audit_and_validation(): void
    {
        $admin = $this->platformAdmin();
        $published = $this->publishMoldFixture();
        $tenant = $this->wizardTenant();
        $logsBefore = OperationLog::query()->count();

        $component = Livewire::actingAs($admin, 'admin')
            ->withQueryParams(['tenantId' => $tenant->id])
            ->test(TenantWizard::class)
            ->assertSet('step', 2)
            ->assertSee('步骤 2 · 选择行业包')
            ->assertSee('MOLD')
            ->call('selectPack', 'MOLD', '1.0.0')
            ->assertSet('packId', 'MOLD')
            ->assertSet('packVersion', '1.0.0')
            ->assertSee('清单摘要：MOLD v1.0.0')
            ->call('goToPreview')
            ->assertSet('step', 3)
            ->assertSet('preview.compatible', true)
            ->assertSee('兼容可安装')
            ->assertSee('erik_mold_project')
            ->assertSee('drop_schema:tenant_'.$tenant->id);

        $this->assertSame($logsBefore + 1, OperationLog::query()->count());
        $log = $this->lastLog('pack.preview');
        $this->assertSame(['sys_tenant', (string) $tenant->id, $tenant->id, 'MOLD', '1.0.0', 'human', $admin->id, 'success'], [
            $log->object_type, $log->object_id, $log->tenant_id, $log->pack_id, $log->pack_version,
            $log->actor_type, $log->actor_id, $log->result,
        ]);
        $this->assertSame([
            'pack_id' => 'MOLD',
            'version' => '1.0.0',
            'checksum' => $published->manifest_checksum,
            'tenant_id' => $tenant->id,
            'compatible' => true,
            'conflicts_count' => 0,
        ], $log->after_json);

        $residue = DB::select(
            'select nspname from pg_catalog.pg_namespace where nspname = ? or nspname like ?',
            ['tenant_'.$tenant->id, 'preview_'.$tenant->id.'_%'],
        );
        $this->assertSame([], $residue);

        $component->call('goToParams')
            ->assertSet('step', 4)
            ->assertSee('步骤 4 · 行业包参数')
            ->assertSee('当前生效配置摘要')
            ->set('paramsJson', '{invalid')
            ->call('saveParams')
            ->assertSee('参数必须是合法 JSON 对象。')
            ->set('paramsJson', '["list"]')
            ->call('saveParams')
            ->assertSee('参数必须是 JSON 对象。')
            ->set('paramsJson', '{"unknown":1}')
            ->call('saveParams')
            ->assertSee('Unknown parameter');

        $secret = 'sk-wizard-secret-1234';
        $component
            ->set('paramsTimezone', 'Asia/Tokyo')
            ->set('paramsJson', json_encode([
                'config' => [
                    'threshold.scan_interval_min' => 15,
                    'llm.default_provider' => 'openai',
                    'llm.providers' => ['openai' => ['api_key' => $secret, 'model' => 'gpt-4o-mini']],
                ],
                'attachment' => ['max_mb' => 30, 'max_count' => 5],
                'coding_prefixes' => ['mold_no' => 'ZZ'],
            ], JSON_THROW_ON_ERROR))
            ->call('saveParams')
            ->assertSet('appliedParams', fn (mixed $applied): bool => is_array($applied) && in_array('timezone', $applied, true) && in_array('llm.providers', $applied, true))
            ->assertSee('包参数已保存')
            ->assertSee('threshold.scan_interval_min');

        $html = (string) $component->html();
        $this->assertStringNotContainsString($secret, $html);
        $this->assertNoInternalPaths($html);

        $tenant->refresh();
        $this->assertSame('Asia/Tokyo', $tenant->timezone);
        $paramsLog = $this->lastLog('tenant.pack_params');
        $this->assertSame(['sys_tenant', (string) $tenant->id, $tenant->id, 'human', $admin->id, 'success'], [
            $paramsLog->object_type, $paramsLog->object_id, $paramsLog->tenant_id, $paramsLog->actor_type, $paramsLog->actor_id, $paramsLog->result,
        ]);

        $component->call('goToConfirm')
            ->assertSet('step', 5)
            ->assertSee('步骤 5 · 确认安装');
        $this->assertNotSame('', (string) $component->get('idempotencyKey'));
    }

    public function test_wizard_enforces_tenant_visibility_and_step_guards(): void
    {
        $this->publishMoldFixture();
        $tenant = $this->wizardTenant();
        $otherTenant = $this->makeTenant(['status' => 'active']);
        $otherSystemAdmin = $this->systemAdmin($otherTenant);

        $this->actingAs($otherSystemAdmin, 'admin')
            ->get('/admin/tenant-wizard?tenantId='.$tenant->id)
            ->assertNotFound();

        $ownSystemAdmin = $this->systemAdmin($otherTenant);
        Livewire::actingAs($ownSystemAdmin, 'admin')
            ->withQueryParams(['tenantId' => $otherTenant->id])
            ->test(TenantWizard::class)
            ->assertSet('step', 2)
            ->call('setStep', 1)
            ->assertSet('errorMessage', '租户创建后不能返回步骤 1。')
            ->call('setStep', 99)
            ->assertSet('errorMessage', '无效步骤。')
            ->call('setStep', 3)
            ->assertSet('errorMessage', '请先选择行业包。')
            ->call('runPreview')
            ->assertSet('errorMessage', '请先选择行业包。')
            ->assertSet('preview', null)
            ->call('selectPack', 'NOPE')
            ->assertSet('packId', '')
            ->assertSet('errorMessage', fn (mixed $message): bool => is_string($message) && $message !== '');
    }

    /**
     * @return array{tenant: SysTenant, operator: SysUser}
     */
    private function ownTenantWithOperator(): array
    {
        $own = $this->makeTenant(['status' => 'active']);

        return ['tenant' => $own, 'operator' => $this->operatorUser($own)];
    }
}
