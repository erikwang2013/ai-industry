<?php

namespace Tests\Feature;

use App\Domain\Config\DictionaryService;
use App\Models\DictionaryItem;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class DictionaryAdminApiTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    public function test_dictionary_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/admin/dictionaries/mold_status/items')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/admin/dictionaries/mold_status/items', [
            'item_code' => 'designing',
            'item_label' => '设计中',
        ])->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->patchJson('/api/v1/admin/dictionaries/mold_status/items/designing', ['item_label' => 'X'])
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->deleteJson('/api/v1/admin/dictionaries/mold_status/items/designing')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_rbac_guards_dictionary_routes_and_audits_denials(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);
        $domainAdmin = $this->domainAdmin($tenant);
        $executive = $this->executive($tenant);
        $operator = $this->operator($tenant);

        $this->asUser($domainAdmin)->getJson('/api/v1/admin/dictionaries/mold_status/items')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($operator)->postJson('/api/v1/admin/dictionaries/mold_status/items', [
            'item_code' => 'designing',
            'item_label' => '设计中',
        ])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($executive)->patchJson('/api/v1/admin/dictionaries/mold_status/items/designing', ['item_label' => 'X'])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($executive)->deleteJson('/api/v1/admin/dictionaries/mold_status/items/designing')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $this->asUser($admin)->getJson('/api/v1/admin/dictionaries/mold_status/items')
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.items', []);
        $this->asUser($admin)->postJson('/api/v1/admin/dictionaries/mold_status/items', [
            'item_code' => 'designing',
            'item_label' => '设计中',
        ])->assertOk()->assertJsonPath('code', 0);

        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->get();
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $domainAdmin->id
            && is_array($log->after_json)
            && ($log->after_json['permission'] ?? null) === 'admin:config:read'));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $operator->id
            && is_array($log->after_json)
            && ($log->after_json['permission'] ?? null) === 'admin:config:write'));
    }

    public function test_item_crud_validation_and_audit(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);

        $this->asUser($admin)->postJson('/api/v1/admin/dictionaries/mold_status/items', [
            'item_code' => 'designing',
            'item_label' => '设计中',
            'sort' => 10,
        ])->assertOk()
            ->assertJsonPath('data.dict_code', 'mold_status')
            ->assertJsonPath('data.item_code', 'designing')
            ->assertJsonPath('data.item_label', '设计中')
            ->assertJsonPath('data.sort', 10)
            ->assertJsonPath('data.status', 'enabled')
            ->assertJsonPath('data.source', 'tenant_override')
            ->assertJsonPath('data.pack_id', null)
            ->assertJsonPath('data.referenced_count', 0);

        $this->asUser($admin)->postJson('/api/v1/admin/dictionaries/mold_status/items', [
            'item_code' => 'purchasing',
            'item_label' => '采购中',
            'sort' => 5,
            'enabled' => false,
        ])->assertOk()->assertJsonPath('data.status', 'disabled');

        $this->asUser($admin)->getJson('/api/v1/admin/dictionaries/mold_status/items')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.item_code', 'designing');
        $this->asUser($admin)->getJson('/api/v1/admin/dictionaries/mold_status/items?include_disabled=1')
            ->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.item_code', 'purchasing')
            ->assertJsonPath('data.items.1.item_code', 'designing');

        $this->asUser($admin)->patchJson('/api/v1/admin/dictionaries/mold_status/items/designing', [
            'item_label' => '设计进行中',
            'sort' => 20,
        ])->assertOk()
            ->assertJsonPath('data.item_label', '设计进行中')
            ->assertJsonPath('data.sort', 20)
            ->assertJsonPath('data.status', 'enabled');

        $this->asUser($admin)->putJson('/api/v1/admin/dictionaries/mold_status/items/purchasing', [
            'status' => 'enabled',
        ])->assertOk()->assertJsonPath('data.status', 'enabled');

        // Status-only disable goes through DictionaryService::disableItem.
        $this->asUser($admin)->patchJson('/api/v1/admin/dictionaries/mold_status/items/purchasing', [
            'enabled' => false,
        ])->assertOk()->assertJsonPath('data.status', 'disabled');

        $upsertAudit = OperationLog::query()
            ->where('action', 'dictionary.upsert')
            ->where('object_type', 'dictionary_item')
            ->orderBy('id')
            ->get();
        $this->assertGreaterThanOrEqual(4, $upsertAudit->count());
        $this->assertTrue($upsertAudit->contains(fn (OperationLog $log): bool => is_array($log->before_json)
            && ($log->before_json['item_label'] ?? null) === '设计中'
            && is_array($log->after_json)
            && ($log->after_json['item_label'] ?? null) === '设计进行中'
            && $log->actor_id === $admin->id
            && $log->tenant_id === $tenant->id));
        $this->assertSame(1, OperationLog::query()
            ->where('action', 'dictionary.disable')
            ->where('tenant_id', $tenant->id)
            ->where('object_id', (string) DictionaryItem::query()
                ->where('tenant_id', $tenant->id)
                ->where('dict_code', 'mold_status')
                ->where('item_code', 'purchasing')
                ->value('id'))
            ->count());

        $this->asUser($admin)->patchJson('/api/v1/admin/dictionaries/mold_status/items/designing', [
            'item_code' => 'renamed',
        ])->assertStatus(422)->assertJsonPath('code', 'DICTIONARY_INVALID');
        $this->asUser($admin)->patchJson('/api/v1/admin/dictionaries/mold_status/items/missing', [
            'item_label' => 'X',
        ])->assertStatus(404)->assertJsonPath('code', 'DICTIONARY_ITEM_NOT_FOUND');

        $this->asUser($admin)->postJson('/api/v1/admin/dictionaries/mold_status/items', [
            'item_code' => 'no_label',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/dictionaries/mold_status/items', [
            'item_code' => 'bad code',
            'item_label' => 'Bad',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/dictionaries/mold_status/items', [
            'item_code' => 'bad_sort',
            'item_label' => 'Bad',
            'sort' => 'abc',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/dictionaries/mold_status/items', [
            'item_code' => 'bad_status',
            'item_label' => 'Bad',
            'status' => 'archived',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/dictionaries/mold_status/items', [
            'item_code' => 'bad_source',
            'item_label' => 'Bad',
            'source' => 'other',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/dictionaries/mold_status/items', [
            'item_code' => 'pack_missing',
            'item_label' => 'Pack Missing',
            'source' => 'pack',
        ])->assertStatus(422)->assertJsonPath('code', 'DICTIONARY_INVALID');

        $designingId = DictionaryItem::query()->where('tenant_id', $tenant->id)->where('item_code', 'designing')->value('id');
        $this->asUser($admin)->deleteJson('/api/v1/admin/dictionaries/mold_status/items/designing', ['confirm' => true])
            ->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.mode', 'hard');
        $this->assertNull(DictionaryItem::query()->find($designingId));
        $deleteAudit = OperationLog::query()
            ->where('action', 'dictionary.delete')
            ->where('object_type', 'dictionary_item')
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();
        $this->assertIsArray($deleteAudit->before_json);
        $this->assertSame('designing', $deleteAudit->before_json['item_code']);
        $this->assertNull($deleteAudit->after_json);
        $this->assertSame($admin->id, $deleteAudit->actor_id);
    }

    public function test_reference_and_source_protection_allows_disable_but_blocks_delete(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);
        $service = $this->app->make(DictionaryService::class);

        $service->upsertItem($tenant->id, 'mold_status', 'packed', 'Pack Item', [
            'source' => DictionaryService::SOURCE_PACK,
            'packId' => 'MOLD',
        ]);
        $service->upsertItem($tenant->id, 'mold_status', 'baseline', 'Base Item', [
            'source' => DictionaryService::SOURCE_BASE,
        ]);
        $used = $service->upsertItem($tenant->id, 'mold_status', 'used', 'Used Item');
        $used->referenced_count = 2;
        $used->save();

        $this->asUser($admin)->deleteJson('/api/v1/admin/dictionaries/mold_status/items/packed', ['confirm' => true])
            ->assertStatus(409)->assertJsonPath('code', 'DICTIONARY_ITEM_PROTECTED');
        $this->asUser($admin)->deleteJson('/api/v1/admin/dictionaries/mold_status/items/baseline', ['confirm' => true])
            ->assertStatus(409)->assertJsonPath('code', 'DICTIONARY_ITEM_PROTECTED');
        $this->asUser($admin)->deleteJson('/api/v1/admin/dictionaries/mold_status/items/used', ['confirm' => true])
            ->assertStatus(409)->assertJsonPath('code', 'DICTIONARY_ITEM_REFERENCED');

        $this->assertSame(3, DictionaryItem::query()->where('tenant_id', $tenant->id)->count());

        // Disabling pack/base/referenced items is allowed.
        $this->asUser($admin)->patchJson('/api/v1/admin/dictionaries/mold_status/items/packed', [
            'status' => 'disabled',
        ])->assertOk()->assertJsonPath('data.status', 'disabled')->assertJsonPath('data.source', 'pack');
        $this->asUser($admin)->patchJson('/api/v1/admin/dictionaries/mold_status/items/used', [
            'status' => 'disabled',
        ])->assertOk()->assertJsonPath('data.status', 'disabled')->assertJsonPath('data.referenced_count', 2);

        $this->asUser($admin)->getJson('/api/v1/admin/dictionaries/mold_status/items')
            ->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.item_code', 'baseline');
        $this->asUser($admin)->getJson('/api/v1/admin/dictionaries/mold_status/items?include_disabled=1')
            ->assertOk()->assertJsonCount(3, 'data.items');

        $packAudit = OperationLog::query()
            ->where('action', 'dictionary.disable')
            ->where('tenant_id', $tenant->id)
            ->get()
            ->first(fn (OperationLog $log): bool => is_array($log->after_json)
                && ($log->after_json['item_code'] ?? null) === 'packed');
        $this->assertNotNull($packAudit);
        $this->assertIsArray($packAudit->after_json);
        $this->assertSame('pack', $packAudit->after_json['source']);
        $this->assertSame('MOLD', $packAudit->after_json['pack_id']);
    }

    public function test_dictionary_is_tenant_isolated(): void
    {
        $tenantA = $this->makeTenant();
        $tenantB = $this->makeTenant();
        $adminA = $this->admin($tenantA);
        $adminB = $this->admin($tenantB);

        $this->asUser($adminA)->postJson('/api/v1/admin/dictionaries/mold_status/items', [
            'item_code' => 'designing',
            'item_label' => '设计中',
        ])->assertOk();

        $this->asUser($adminB)->getJson('/api/v1/admin/dictionaries/mold_status/items')
            ->assertOk()->assertJsonPath('data.items', []);
        $this->asUser($adminB)->patchJson('/api/v1/admin/dictionaries/mold_status/items/designing', [
            'item_label' => 'Hacked',
        ])->assertStatus(404)->assertJsonPath('code', 'DICTIONARY_ITEM_NOT_FOUND');
        $this->asUser($adminB)->deleteJson('/api/v1/admin/dictionaries/mold_status/items/designing', ['confirm' => true])
            ->assertStatus(404)->assertJsonPath('code', 'DICTIONARY_ITEM_NOT_FOUND');

        $this->asUser($adminB)->postJson('/api/v1/admin/dictionaries/mold_status/items', [
            'item_code' => 'designing',
            'item_label' => 'Tenant B Item',
        ])->assertOk()->assertJsonPath('data.item_label', 'Tenant B Item');

        $rowA = DictionaryItem::query()
            ->where('tenant_id', $tenantA->id)
            ->where('dict_code', 'mold_status')
            ->where('item_code', 'designing')
            ->firstOrFail();
        $this->assertSame('设计中', $rowA->item_label);
        $this->assertSame(2, DictionaryItem::query()->where('dict_code', 'mold_status')->where('item_code', 'designing')->count());
    }

    public function test_dictionary_delete_requires_confirmation_and_non_super_only_disables(): void
    {
        $tenant = $this->makeTenant();
        $super = $this->admin($tenant);
        [$softAdmin] = $this->makeUserWithRole($tenant, 'domain_admin', [
            'permissions' => ['archetype_defaults' => false, 'admin' => ['config' => ['read', 'write']]],
        ]);

        $this->asUser($super)->postJson('/api/v1/admin/dictionaries/mold_status/items', [
            'item_code' => 'soft_del',
            'item_label' => 'Soft Delete Item',
        ])->assertOk();
        $id = DictionaryItem::query()->where('tenant_id', $tenant->id)->where('item_code', 'soft_del')->value('id');
        $this->assertIsInt($id);

        $this->asUser($softAdmin)->deleteJson('/api/v1/admin/dictionaries/mold_status/items/soft_del')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertSame('enabled', DictionaryItem::query()->findOrFail($id)->status);

        $this->asUser($softAdmin)->deleteJson('/api/v1/admin/dictionaries/mold_status/items/soft_del', ['confirm' => true])
            ->assertOk()->assertJsonPath('data.deleted', true)->assertJsonPath('data.mode', 'soft');
        $this->assertSame('disabled', DictionaryItem::query()->findOrFail($id)->status);

        $this->asUser($super)->deleteJson('/api/v1/admin/dictionaries/mold_status/items/soft_del', ['confirm' => true])
            ->assertOk()->assertJsonPath('data.mode', 'hard');
        $this->assertNull(DictionaryItem::query()->find($id));
    }

    private function admin(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'system_admin');

        return $user;
    }

    private function domainAdmin(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'domain_admin');

        return $user;
    }

    private function executive(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'executive');

        return $user;
    }

    private function operator(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'operator');

        return $user;
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('dictionary-test')->plainTextToken);
    }
}
