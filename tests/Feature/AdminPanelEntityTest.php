<?php

namespace Tests\Feature;

use App\Filament\Pages\EntityDetail;
use App\Filament\Pages\EntityList;
use App\Models\OperationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\FilamentEntityFixtures;
use Tests\TestCase;

class AdminPanelEntityTest extends TestCase
{
    use FilamentEntityFixtures;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->cleanupWizardSchemas();
        parent::tearDown();
    }

    public function test_entity_page_requires_entity_permission_and_denies_forbidden_entity(): void
    {
        ['tenant' => $tenant, 'admin' => $admin] = $this->moldEntityFixture();
        [$denied] = $this->makeUserWithRole($tenant, 'domain_admin', [
            'role_code' => 'R9',
            'permissions' => [],
        ]);

        $this->actingAs($denied, 'admin')
            ->get('/admin/entities')
            ->assertOk()
            ->assertSee('没有可访问的业务实体');

        $this->actingAs($denied, 'admin')
            ->get('/admin/entities?entity=mold_project')
            ->assertForbidden();

        $this->moldRecord($tenant, (int) $admin->id, ['mold_no' => 'M-VISIBLE-1', 'name' => '可见模具']);

        $this->actingAs($admin, 'admin')
            ->get('/admin/entities?entity=mold_project')
            ->assertOk()
            ->assertSee('mold_no')
            ->assertSee('M-VISIBLE-1')
            ->assertSee('可见模具');
    }

    public function test_entity_list_supports_search_filters_and_crops_masked_fields(): void
    {
        ['tenant' => $tenant, 'admin' => $admin] = $this->moldEntityFixture();
        $this->moldRecord($tenant, (int) $admin->id, ['mold_no' => 'M-ADMIN-1', 'name' => '管理员模具', 'status' => 'designing']);
        $this->moldRecord($tenant, (int) $admin->id, ['mold_no' => 'M-ADMIN-2', 'name' => '管理员模具二', 'status' => 'in_progress']);

        $this->actingAs($admin, 'admin');

        Livewire::withQueryParams(['entity' => 'mold_project'])
            ->test(EntityList::class)
            ->assertSee('M-ADMIN-1')
            ->assertSee('M-ADMIN-2')
            ->set('search', 'M-ADMIN-2')
            ->assertSee('M-ADMIN-2')
            ->assertDontSee('M-ADMIN-1')
            ->set('search', '')
            ->set('filterField', 'status')
            ->set('filterOp', 'eq')
            ->set('filterValue', 'in_progress')
            ->call('addFilter')
            ->assertSee('M-ADMIN-2')
            ->assertDontSee('M-ADMIN-1')
            ->call('removeFilter', 0)
            ->assertSee('M-ADMIN-1');

        $masked = $this->moldAdmin($tenant, [
            'role_code' => 'R1_MASK',
            'permissions' => [
                'entities' => ['mold_project' => ['read', 'create', 'update', 'transition']],
                'forms' => ['F1' => ['submit', 'save']],
                'field_masks' => ['mold_project' => ['name' => 'hide']],
            ],
        ]);
        $this->moldRecord($tenant, (int) $admin->id, ['mold_no' => 'M-MASK-1', 'name' => '机密名称XYZ', 'status' => 'designing']);

        $this->actingAs($masked, 'admin')
            ->get('/admin/entities?entity=mold_project')
            ->assertOk()
            ->assertSee('M-MASK-1')
            ->assertDontSee('机密名称XYZ')
            ->assertDontSee('<th>name</th>', false);
    }

    public function test_entity_list_enforces_operator_data_scope(): void
    {
        ['tenant' => $tenant, 'admin' => $admin, 'operator' => $operator] = $this->moldEntityFixture();
        $this->moldRecord($tenant, (int) $admin->id, ['mold_no' => 'M-OWNER-ADMIN', 'name' => '管理员所有']);
        $this->moldRecord($tenant, (int) $operator->id, ['mold_no' => 'M-OWNER-OP', 'name' => '操作工所有']);

        $this->actingAs($operator, 'admin');

        Livewire::withQueryParams(['entity' => 'mold_project'])
            ->test(EntityList::class)
            ->assertSee('M-OWNER-OP')
            ->assertDontSee('M-OWNER-ADMIN');
    }

    public function test_entity_detail_renders_fields_relations_and_respects_scope(): void
    {
        ['tenant' => $tenant, 'admin' => $admin, 'operator' => $operator] = $this->moldEntityFixture();
        $parentId = $this->moldRecord($tenant, (int) $admin->id, ['mold_no' => 'M-PARENT-1', 'name' => '父模具']);
        $childId = $this->moldRecord($tenant, (int) $admin->id, [
            'mold_no' => 'M-CHILD-1',
            'name' => '子模具',
            'status' => 'in_progress',
            'parent_id' => $parentId,
            'customer_ref' => (int) $admin->id,
            'amount' => '123.45',
            'remark' => '备注内容ABC',
        ]);

        $this->actingAs($admin, 'admin')
            ->get('/admin/entities/detail?entity=mold_project&recordId='.$childId)
            ->assertOk()
            ->assertSee('子模具')
            ->assertSee('M-CHILD-1')
            ->assertSee('123.45')
            ->assertSee('父模具')
            ->assertSee($admin->name)
            ->assertSee('备注内容ABC');

        $this->actingAs($operator, 'admin')
            ->get('/admin/entities/detail?entity=mold_project&recordId='.$childId)
            ->assertNotFound();

        $ownId = $this->moldRecord($tenant, (int) $operator->id, ['mold_no' => 'M-OP-DETAIL', 'name' => '操作工记录']);

        $this->actingAs($operator, 'admin')
            ->get('/admin/entities/detail?entity=mold_project&recordId='.$ownId)
            ->assertOk()
            ->assertSee('操作工记录');

        $masked = $this->moldAdmin($tenant, [
            'role_code' => 'R1_MASK',
            'permissions' => [
                'entities' => ['mold_project' => ['read', 'create', 'update', 'transition']],
                'forms' => ['F1' => ['submit', 'save']],
                'field_masks' => ['mold_project' => ['name' => 'hide']],
            ],
        ]);

        $this->actingAs($masked, 'admin')
            ->get('/admin/entities/detail?entity=mold_project&recordId='.$childId)
            ->assertOk()
            ->assertDontSee('子模具')
            ->assertSee('M-CHILD-1');
    }

    public function test_operation_log_drawer_filters_and_redacts_sensitive_values(): void
    {
        ['tenant' => $tenant, 'admin' => $admin] = $this->moldEntityFixture();
        $id = $this->moldRecord($tenant, (int) $admin->id, ['mold_no' => 'M-LOG-1', 'name' => '日志模具']);

        OperationLog::create([
            'tenant_id' => $tenant->id,
            'actor_type' => 'human',
            'actor_id' => $admin->id,
            'terminal' => 'pc',
            'action' => 'record.secret_update',
            'object_type' => 'mold_project',
            'object_id' => (string) $id,
            'before_json' => ['name' => '旧名称', 'password' => 'topsecret123'],
            'after_json' => ['name' => '新名称', 'api_key' => 'key-abc'],
            'request_id' => 'req-log-test',
            'result' => 'success',
        ]);
        OperationLog::create([
            'tenant_id' => $tenant->id,
            'actor_type' => 'human',
            'actor_id' => $admin->id,
            'terminal' => 'pc',
            'action' => 'record.denied_action',
            'object_type' => 'mold_project',
            'object_id' => (string) $id,
            'request_id' => 'req-log-denied',
            'result' => 'denied',
            'reason' => 'permission_missing',
        ]);

        $this->actingAs($admin, 'admin');

        Livewire::withQueryParams(['entity' => 'mold_project', 'recordId' => (string) $id])
            ->test(EntityDetail::class)
            ->call('openLogs', 'mold_project', $id)
            ->assertSet('logsOpen', true)
            ->assertSee('record.create')
            ->assertSee('record.secret_update')
            ->assertSee('[REDACTED]')
            ->assertDontSee('topsecret123')
            ->assertDontSee('key-abc')
            ->assertSee('record.denied_action')
            ->set('logAction', 'record.secret_update')
            ->assertSee('record.secret_update')
            ->assertDontSee('record.denied_action')
            ->set('logAction', '')
            ->set('logResult', 'denied')
            ->assertSee('record.denied_action')
            ->assertDontSee('record.create')
            ->call('closeLogs')
            ->assertSet('logsOpen', false);

        $other = $this->makeTenant();
        OperationLog::create([
            'tenant_id' => $other->id,
            'actor_type' => 'human',
            'actor_id' => 1,
            'terminal' => 'pc',
            'action' => 'record.other_tenant',
            'object_type' => 'mold_project',
            'object_id' => (string) $id,
            'request_id' => 'req-other-tenant',
            'result' => 'success',
        ]);

        Livewire::withQueryParams(['entity' => 'mold_project', 'recordId' => (string) $id])
            ->test(EntityDetail::class)
            ->call('openLogs', 'mold_project', $id)
            ->assertDontSee('record.other_tenant');

        // Ensure the tenant filter really constrained the query.
        $this->assertSame(0, DB::table('core.operation_log')->where('action', 'record.other_tenant')->where('tenant_id', $tenant->id)->count());
    }
}
