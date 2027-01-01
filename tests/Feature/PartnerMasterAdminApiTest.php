<?php

namespace Tests\Feature;

use App\Domain\Partner\PartnerReferenceChecker;
use App\Models\OperationLog;
use App\Models\PartnerMaster;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class PartnerMasterAdminApiTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    public function test_partner_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/admin/partners')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->getJson('/api/v1/admin/partners/1')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/admin/partners', ['code' => 'SUP-001', 'type' => 'supplier', 'name' => 'Acme'])
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->patchJson('/api/v1/admin/partners/1', ['name' => 'Acme'])
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->deleteJson('/api/v1/admin/partners/1')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_rbac_guards_partner_routes_and_audits_denials(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);
        $domainAdmin = $this->domainAdmin($tenant);
        $executive = $this->executive($tenant);
        $operator = $this->operator($tenant);

        $this->asUser($domainAdmin)->getJson('/api/v1/admin/partners')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($operator)->postJson('/api/v1/admin/partners', [
            'code' => 'SUP-001',
            'type' => 'supplier',
            'name' => 'Acme',
        ])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($executive)->patchJson('/api/v1/admin/partners/1', ['name' => 'X'])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($executive)->deleteJson('/api/v1/admin/partners/1')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $this->asUser($admin)->getJson('/api/v1/admin/partners')
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.total', 0);
        $this->asUser($admin)->postJson('/api/v1/admin/partners', [
            'code' => 'SUP-001',
            'type' => 'supplier',
            'name' => 'Acme',
        ])->assertOk()->assertJsonPath('code', 0);

        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->get();
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $domainAdmin->id
            && is_array($log->after_json)
            && ($log->after_json['permission'] ?? null) === 'admin:config:read'));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $operator->id
            && is_array($log->after_json)
            && ($log->after_json['permission'] ?? null) === 'admin:config:write'));
    }

    public function test_partner_crud_masks_contacts_and_audits_redacted_snapshots(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);

        $created = $this->asUser($admin)->postJson('/api/v1/admin/partners', [
            'code' => 'SUP-001',
            'type' => 'supplier',
            'name' => 'Acme Supplies',
            'category' => 'mold_base',
            'contact_name' => 'Bob',
            'contact_phone' => '13800138000',
            'contact_email' => 'bob@example.test',
            'status' => 'enabled',
        ]);
        $created->assertOk()
            ->assertJsonPath('data.code', 'SUP-001')
            ->assertJsonPath('data.type', 'supplier')
            ->assertJsonPath('data.name', 'Acme Supplies')
            ->assertJsonPath('data.category', 'mold_base')
            ->assertJsonPath('data.contact_name', 'Bob')
            ->assertJsonPath('data.contact_phone', '138****8000')
            ->assertJsonPath('data.contact_email', 'b***@example.test')
            ->assertJsonPath('data.status', 'enabled');
        $this->assertStringNotContainsString('13800138000', (string) $created->getContent());
        $this->assertStringNotContainsString('bob@example.test', (string) $created->getContent());
        $partnerId = $created->json('data.id');
        $this->assertIsInt($partnerId);

        $rawPartner = DB::selectOne(
            'select contact_phone, contact_email from core.erik_partner_master where id = ?',
            [$partnerId],
        );
        $this->assertNotNull($rawPartner);
        $this->assertIsString($rawPartner->contact_phone);
        $this->assertIsString($rawPartner->contact_email);
        $this->assertNotSame('13800138000', $rawPartner->contact_phone);
        $this->assertNotSame('bob@example.test', $rawPartner->contact_email);
        $this->assertSame('13800138000', PartnerMaster::query()->findOrFail($partnerId)->contact_phone);

        $createAudit = OperationLog::query()->where('action', 'partner.create')->firstOrFail();
        $this->assertSame($tenant->id, $createAudit->tenant_id);
        $this->assertSame($admin->id, $createAudit->actor_id);
        $this->assertSame('partner_master', $createAudit->object_type);
        $this->assertNull($createAudit->before_json);
        $this->assertIsArray($createAudit->after_json);
        $this->assertSame('SUP-001', $createAudit->after_json['code']);
        $this->assertSame('[REDACTED]', $createAudit->after_json['contact_phone']);
        $this->assertSame('[REDACTED]', $createAudit->after_json['contact_email']);

        $second = $this->asUser($admin)->postJson('/api/v1/admin/partners', [
            'code' => 'CUS-001',
            'type' => 'customer',
            'name' => 'Beta Customer',
            'status' => 'disabled',
        ]);
        $second->assertOk()->assertJsonPath('data.status', 'disabled');

        $this->asUser($admin)->getJson('/api/v1/admin/partners')
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.page', 1)
            ->assertJsonPath('data.page_size', 20);
        $this->asUser($admin)->getJson('/api/v1/admin/partners?type=supplier')
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.code', 'SUP-001');
        $this->asUser($admin)->getJson('/api/v1/admin/partners?status=disabled')
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.code', 'CUS-001');
        $this->asUser($admin)->getJson('/api/v1/admin/partners?q=Acme')
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.code', 'SUP-001');
        $this->asUser($admin)->getJson('/api/v1/admin/partners?q=NoSuchPartner')
            ->assertOk()->assertJsonPath('data.total', 0);
        $this->asUser($admin)->getJson('/api/v1/admin/partners?page=2&page_size=1')
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.page', 2)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.code', 'CUS-001');

        $this->asUser($admin)->getJson("/api/v1/admin/partners/{$partnerId}")
            ->assertOk()
            ->assertJsonPath('data.code', 'SUP-001')
            ->assertJsonPath('data.contact_phone', '138****8000');

        $updated = $this->asUser($admin)->patchJson("/api/v1/admin/partners/{$partnerId}", [
            'name' => 'Acme Supplies Ltd',
            'contact_phone' => '13900139000',
            'status' => 'disabled',
        ]);
        $updated->assertOk()
            ->assertJsonPath('data.name', 'Acme Supplies Ltd')
            ->assertJsonPath('data.contact_phone', '139****9000')
            ->assertJsonPath('data.status', 'disabled');
        $this->assertStringNotContainsString('13900139000', (string) $updated->getContent());

        $updateAudit = OperationLog::query()->where('action', 'partner.update')->firstOrFail();
        $this->assertIsArray($updateAudit->before_json);
        $this->assertIsArray($updateAudit->after_json);
        $this->assertSame('Acme Supplies', $updateAudit->before_json['name']);
        $this->assertSame('Acme Supplies Ltd', $updateAudit->after_json['name']);
        $this->assertSame('[REDACTED]', $updateAudit->before_json['contact_phone']);
        $this->assertSame('[REDACTED]', $updateAudit->after_json['contact_phone']);
        $this->assertSame($admin->id, $updateAudit->actor_id);

        // Code is immutable; the same code in a PATCH is tolerated.
        $this->asUser($admin)->patchJson("/api/v1/admin/partners/{$partnerId}", [
            'code' => 'SUP-999',
        ])->assertStatus(422)->assertJsonPath('code', 'PARTNER_CODE_IMMUTABLE');
        $this->assertSame('SUP-001', PartnerMaster::query()->findOrFail($partnerId)->code);
        $this->asUser($admin)->patchJson("/api/v1/admin/partners/{$partnerId}", [
            'code' => 'SUP-001',
            'category' => 'mold_base_v2',
        ])->assertOk()->assertJsonPath('data.category', 'mold_base_v2');

        $this->asUser($admin)->postJson('/api/v1/admin/partners', [
            'code' => 'SUP-001',
            'type' => 'supplier',
            'name' => 'Duplicate',
        ])->assertStatus(409)->assertJsonPath('code', 'PARTNER_CODE_EXISTS');
        $this->asUser($admin)->postJson('/api/v1/admin/partners', [
            'code' => 'bad code',
            'type' => 'supplier',
            'name' => 'Bad Code',
        ])->assertStatus(422)->assertJsonPath('code', 'PARTNER_INVALID');
        $this->asUser($admin)->postJson('/api/v1/admin/partners', [
            'code' => 'SUP-002',
            'type' => 'supplier',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/partners', [
            'code' => 'SUP-003',
            'type' => 'vendor',
            'name' => 'Bad Type',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/partners', [
            'code' => 'SUP-004',
            'type' => 'partner',
            'name' => 'Bad Email',
            'contact_email' => 'not-an-email',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/partners', [
            'code' => 'SUP-005',
            'type' => 'partner',
            'name' => 'Bad Status',
            'status' => 'archived',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->asUser($admin)->deleteJson("/api/v1/admin/partners/{$partnerId}", ['confirm' => true])
            ->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.mode', 'hard');
        $this->assertNull(PartnerMaster::query()->find($partnerId));

        $deleteAudit = OperationLog::query()->where('action', 'partner.delete')->firstOrFail();
        $this->assertIsArray($deleteAudit->before_json);
        $this->assertSame('SUP-001', $deleteAudit->before_json['code']);
        $this->assertSame('[REDACTED]', $deleteAudit->before_json['contact_phone']);
        $this->assertNull($deleteAudit->after_json);
        $this->assertSame($admin->id, $deleteAudit->actor_id);

        $this->asUser($admin)->getJson("/api/v1/admin/partners/{$partnerId}")
            ->assertStatus(404)->assertJsonPath('code', 'PARTNER_NOT_FOUND');
    }

    public function test_referenced_partner_can_be_disabled_but_not_deleted(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);
        $checker = new class implements PartnerReferenceChecker
        {
            public int $count = 1;

            /** @var list<array{int, string}> */
            public array $calls = [];

            public function referenceCount(int $tenantId, PartnerMaster $partner): int
            {
                $this->calls[] = [$tenantId, $partner->code];

                return $this->count;
            }
        };
        $this->app->instance(PartnerReferenceChecker::class, $checker);

        $created = $this->asUser($admin)->postJson('/api/v1/admin/partners', [
            'code' => 'USED-001',
            'type' => 'supplier',
            'name' => 'Referenced Partner',
        ]);
        $created->assertOk();
        $partnerId = $created->json('data.id');
        $this->assertIsInt($partnerId);

        $this->asUser($admin)->patchJson("/api/v1/admin/partners/{$partnerId}", ['status' => 'disabled'])
            ->assertOk()->assertJsonPath('data.status', 'disabled');

        $this->asUser($admin)->deleteJson("/api/v1/admin/partners/{$partnerId}", ['confirm' => true])
            ->assertStatus(409)->assertJsonPath('code', 'PARTNER_IN_USE');
        $this->assertNotNull(PartnerMaster::query()->find($partnerId));
        $this->assertSame([[$tenant->id, 'USED-001']], $checker->calls);

        $checker->count = 0;
        $this->asUser($admin)->deleteJson("/api/v1/admin/partners/{$partnerId}", ['confirm' => true])
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.mode', 'hard');
        $this->assertNull(PartnerMaster::query()->find($partnerId));
    }

    public function test_partner_is_tenant_isolated(): void
    {
        $tenantA = $this->makeTenant();
        $tenantB = $this->makeTenant();
        $adminA = $this->admin($tenantA);
        $adminB = $this->admin($tenantB);

        $created = $this->asUser($adminA)->postJson('/api/v1/admin/partners', [
            'code' => 'SUP-001',
            'type' => 'supplier',
            'name' => 'Tenant A Partner',
        ]);
        $created->assertOk();
        $partnerId = $created->json('data.id');
        $this->assertIsInt($partnerId);

        $this->asUser($adminB)->getJson('/api/v1/admin/partners')
            ->assertOk()->assertJsonPath('data.total', 0)->assertJsonCount(0, 'data.items');
        $this->asUser($adminB)->getJson("/api/v1/admin/partners/{$partnerId}")
            ->assertStatus(404)->assertJsonPath('code', 'PARTNER_NOT_FOUND');
        $this->asUser($adminB)->patchJson("/api/v1/admin/partners/{$partnerId}", ['name' => 'Hacked'])
            ->assertStatus(404)->assertJsonPath('code', 'PARTNER_NOT_FOUND');
        $this->asUser($adminB)->deleteJson("/api/v1/admin/partners/{$partnerId}", ['confirm' => true])
            ->assertStatus(404)->assertJsonPath('code', 'PARTNER_NOT_FOUND');

        $this->asUser($adminB)->postJson('/api/v1/admin/partners', [
            'code' => 'SUP-001',
            'type' => 'supplier',
            'name' => 'Tenant B Partner',
        ])->assertOk()->assertJsonPath('data.name', 'Tenant B Partner');

        $this->assertSame('Tenant A Partner', PartnerMaster::query()->findOrFail($partnerId)->name);
        $this->assertSame(2, PartnerMaster::query()->where('code', 'SUP-001')->count());
        $auditB = OperationLog::query()
            ->where('action', 'partner.create')
            ->where('tenant_id', $tenantB->id)
            ->firstOrFail();
        $this->assertSame($adminB->id, $auditB->actor_id);
        $this->assertIsArray($auditB->after_json);
        $this->assertSame('Tenant B Partner', $auditB->after_json['name']);
    }

    public function test_partner_delete_requires_confirmation_and_non_super_only_disables(): void
    {
        $tenant = $this->makeTenant();
        $super = $this->admin($tenant);
        [$softAdmin] = $this->makeUserWithRole($tenant, 'domain_admin', [
            'permissions' => ['archetype_defaults' => false, 'admin' => ['config' => ['read', 'write']]],
        ]);

        $created = $this->asUser($super)->postJson('/api/v1/admin/partners', [
            'code' => 'DEL-SOFT',
            'type' => 'supplier',
            'name' => 'Soft Delete Partner',
        ])->assertOk();
        $partnerId = (int) $created->json('data.id');

        $this->asUser($softAdmin)->deleteJson("/api/v1/admin/partners/{$partnerId}")
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertSame('enabled', PartnerMaster::query()->findOrFail($partnerId)->status);

        $this->asUser($softAdmin)->deleteJson("/api/v1/admin/partners/{$partnerId}", ['confirm' => true])
            ->assertOk()->assertJsonPath('data.deleted', true)->assertJsonPath('data.mode', 'soft');
        $this->assertSame('disabled', PartnerMaster::query()->findOrFail($partnerId)->status);

        $this->asUser($super)->deleteJson("/api/v1/admin/partners/{$partnerId}", ['confirm' => true])
            ->assertOk()->assertJsonPath('data.mode', 'hard');
        $this->assertNull(PartnerMaster::query()->find($partnerId));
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

        return $this->withToken($user->createToken('partner-test')->plainTextToken);
    }
}
