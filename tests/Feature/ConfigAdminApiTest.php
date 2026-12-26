<?php

namespace Tests\Feature;

use App\Domain\Llm\LlmConfigService;
use App\Models\OperationLog;
use App\Models\SysConfig;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class ConfigAdminApiTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    public function test_config_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/admin/configs')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->getJson('/api/v1/admin/configs/threshold.purchase_remind_days')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->putJson('/api/v1/admin/configs/threshold.purchase_remind_days', ['value' => 3])
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_rbac_guards_config_routes_and_audits_denials(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);
        $domainAdmin = $this->domainAdmin($tenant);
        $executive = $this->executive($tenant);
        $operator = $this->operator($tenant);

        $this->asUser($domainAdmin)->getJson('/api/v1/admin/configs')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($executive)->getJson('/api/v1/admin/configs/threshold.purchase_remind_days')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($operator)->putJson('/api/v1/admin/configs/threshold.purchase_remind_days', ['value' => 3])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $this->asUser($admin)->getJson('/api/v1/admin/configs')
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.total', 0);
        $this->asUser($admin)->putJson('/api/v1/admin/configs/threshold.purchase_remind_days', ['value' => 3])
            ->assertOk()->assertJsonPath('code', 0);

        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->get();
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $domainAdmin->id
            && is_array($log->after_json)
            && ($log->after_json['permission'] ?? null) === 'admin:config:read'));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $operator->id
            && is_array($log->after_json)
            && ($log->after_json['permission'] ?? null) === 'admin:config:write'));
    }

    public function test_put_creates_versions_filters_and_supports_effective_at(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);

        $this->asUser($admin)->putJson('/api/v1/admin/configs/threshold.purchase_remind_days', [
            'value' => 3,
            'description' => 'first',
        ])->assertOk()
            ->assertJsonPath('data.key', 'threshold.purchase_remind_days')
            ->assertJsonPath('data.scope', 'tenant')
            ->assertJsonPath('data.pack_id', null)
            ->assertJsonPath('data.value', 3)
            ->assertJsonPath('data.description', 'first')
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.effective_at', null);

        $this->asUser($admin)->putJson('/api/v1/admin/configs/threshold.purchase_remind_days', [
            'value' => 5,
            'description' => 'updated',
        ])->assertOk()
            ->assertJsonPath('data.value', 5)
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.description', 'updated');

        $this->asUser($admin)->putJson('/api/v1/admin/configs/coding.mold_no', [
            'scope' => 'pack',
            'pack_id' => 'MOLD',
            'value' => ['prefix' => 'M', 'sequence_length' => 4],
        ])->assertOk()
            ->assertJsonPath('data.scope', 'pack')
            ->assertJsonPath('data.pack_id', 'MOLD')
            ->assertJsonPath('data.version', 1);

        // Omitting scope infers pack scope when pack_id is supplied.
        $this->asUser($admin)->putJson('/api/v1/admin/configs/coding.purchase_no', [
            'pack_id' => 'MOLD',
            'value' => ['prefix' => 'P', 'sequence_length' => 5],
        ])->assertOk()
            ->assertJsonPath('data.scope', 'pack')
            ->assertJsonPath('data.pack_id', 'MOLD');

        $audits = OperationLog::query()->where('action', 'config.set')->orderBy('id')->get();
        $this->assertCount(4, $audits);
        $second = $audits[1];
        $this->assertSame($tenant->id, $second->tenant_id);
        $this->assertSame($admin->id, $second->actor_id);
        $this->assertSame('sys_config', $second->object_type);
        $this->assertIsArray($second->before_json);
        $this->assertIsArray($second->after_json);
        $this->assertSame(1, $second->before_json['version']);
        $this->assertSame(2, $second->after_json['version']);
        $this->assertSame(5, $second->after_json['value_json']);
        $this->assertSame($tenant->id, $audits[2]->tenant_id);
        $this->assertSame('MOLD', $audits[2]->pack_id);

        $this->asUser($admin)->getJson('/api/v1/admin/configs')
            ->assertOk()
            ->assertJsonPath('data.total', 3)
            ->assertJsonCount(3, 'data.items')
            ->assertJsonPath('data.page', 1)
            ->assertJsonPath('data.page_size', 20)
            ->assertJsonPath('data.items.0.key', 'coding.mold_no')
            ->assertJsonPath('data.items.1.key', 'coding.purchase_no')
            ->assertJsonPath('data.items.2.key', 'threshold.purchase_remind_days');

        $this->asUser($admin)->getJson('/api/v1/admin/configs?scope=pack&pack_id=MOLD')
            ->assertOk()->assertJsonPath('data.total', 2)->assertJsonCount(2, 'data.items');
        $this->asUser($admin)->getJson('/api/v1/admin/configs?prefix=threshold')
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.key', 'threshold.purchase_remind_days');
        $this->asUser($admin)->getJson('/api/v1/admin/configs?page=2&page_size=1')
            ->assertOk()
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.page', 2)
            ->assertJsonPath('data.page_size', 1)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.key', 'coding.purchase_no');

        $this->asUser($admin)->getJson('/api/v1/admin/configs/threshold.purchase_remind_days')
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.value', 5);
        $this->asUser($admin)->getJson('/api/v1/admin/configs/coding.mold_no?scope=pack&pack_id=MOLD')
            ->assertOk()->assertJsonPath('data.pack_id', 'MOLD');
        $this->asUser($admin)->getJson('/api/v1/admin/configs/coding.mold_no?pack_id=MOLD')
            ->assertOk()->assertJsonPath('data.pack_id', 'MOLD');
        $this->asUser($admin)->getJson('/api/v1/admin/configs/threshold.missing')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');

        // Future effective_at is stored/listed but hidden from effective reads until due.
        $scheduled = $this->asUser($admin)->putJson('/api/v1/admin/configs/threshold.future_days', [
            'value' => 99,
            'effective_at' => '2099-01-01T00:00:00Z',
        ]);
        $scheduled->assertOk()
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.effective_at', '2099-01-01T00:00:00+00:00');

        $this->asUser($admin)->getJson('/api/v1/admin/configs/threshold.future_days')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->asUser($admin)->getJson('/api/v1/admin/configs?prefix=threshold.future_days')
            ->assertOk()->assertJsonPath('data.total', 1);

        $this->asUser($admin)->putJson('/api/v1/admin/configs/threshold.future_days', ['value' => 100])
            ->assertOk()
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.effective_at', null);
        $this->asUser($admin)->getJson('/api/v1/admin/configs/threshold.future_days')
            ->assertOk()->assertJsonPath('data.value', 100)->assertJsonPath('data.version', 2);
    }

    public function test_validation_rejects_bad_config_and_generic_llm_writes(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);

        $this->asUser($admin)->putJson('/api/v1/admin/configs/unknown.thing', ['value' => 1])
            ->assertStatus(422)->assertJsonPath('code', 'CONFIG_INVALID');
        $this->asUser($admin)->putJson('/api/v1/admin/configs/threshold.purchase_remind_days', ['value' => 'abc'])
            ->assertStatus(422)->assertJsonPath('code', 'CONFIG_INVALID');
        $this->asUser($admin)->putJson('/api/v1/admin/configs/threshold.purchase_remind_days', [])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->putJson('/api/v1/admin/configs/threshold.purchase_remind_days', [
            'scope' => 'global',
            'value' => 1,
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->putJson('/api/v1/admin/configs/threshold.purchase_remind_days', [
            'scope' => 'pack',
            'value' => 1,
        ])->assertStatus(422)->assertJsonPath('code', 'CONFIG_INVALID');
        $this->asUser($admin)->putJson('/api/v1/admin/configs/threshold.purchase_remind_days', [
            'pack_id' => 'bad pack!',
            'value' => 1,
        ])->assertStatus(422)->assertJsonPath('code', 'CONFIG_INVALID');
        $this->asUser($admin)->putJson('/api/v1/admin/configs/threshold.purchase_remind_days', [
            'value' => 1,
            'effective_at' => 'not-a-date',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        // Generic config API must not bypass LlmConfigService encryption/masking.
        $this->asUser($admin)->putJson('/api/v1/admin/configs/llm.default_provider', ['value' => 'openai'])
            ->assertStatus(422)->assertJsonPath('code', 'CONFIG_INVALID');
        $this->asUser($admin)->putJson('/api/v1/admin/configs/llm.providers', [
            'value' => ['openai' => ['api_key' => 'sk-plain-should-not-store', 'model' => 'gpt-4o-mini']],
        ])->assertStatus(422)->assertJsonPath('code', 'CONFIG_INVALID');

        $this->assertSame(0, SysConfig::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, OperationLog::query()->where('action', 'config.set')->count());
    }

    public function test_sensitive_config_values_are_masked_in_list_and_show(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);
        $llm = $this->app->make(LlmConfigService::class);
        $llm->saveConfig($tenant->id, [
            'default_provider' => 'openai',
            'providers' => [
                'openai' => ['api_key' => 'sk-llm-secret-1234', 'model' => 'gpt-4o-mini'],
            ],
        ], $admin->id);

        $put = $this->asUser($admin)->putJson('/api/v1/admin/configs/notification.channels', [
            'value' => ['sms' => ['enabled' => true, 'api_key' => 'notification-plain-secret-xyz']],
        ]);
        $put->assertOk()->assertJsonPath('data.value.sms.api_key', '[REDACTED]');
        $this->assertStringNotContainsString('notification-plain-secret-xyz', (string) $put->getContent());

        $list = $this->asUser($admin)->getJson('/api/v1/admin/configs');
        $list->assertOk();
        $content = (string) $list->getContent();
        $this->assertStringNotContainsString('sk-llm-secret-1234', $content);
        $this->assertStringNotContainsString('enc:v1:', $content);
        $this->assertStringNotContainsString('notification-plain-secret-xyz', $content);
        $this->assertStringContainsString('****1234', $content);
        $this->assertStringContainsString('[REDACTED]', $content);

        $providersRow = SysConfig::query()
            ->where('tenant_id', $tenant->id)
            ->where('config_key', 'llm.providers')
            ->firstOrFail();
        $raw = $providersRow->value_json['openai']['api_key'] ?? null;
        $this->assertIsString($raw);
        $this->assertStringStartsWith('enc:v1:', $raw);

        $show = $this->asUser($admin)->getJson('/api/v1/admin/configs/llm.providers');
        $show->assertOk()
            ->assertJsonPath('data.value.openai.has_api_key', true)
            ->assertJsonPath('data.value.openai.api_key_masked', '****1234')
            ->assertJsonPath('data.value.openai.model', 'gpt-4o-mini');
        $provider = $show->json('data.value.openai');
        $this->assertIsArray($provider);
        $this->assertArrayNotHasKey('api_key', $provider);
        $this->assertStringNotContainsString('sk-llm-secret-1234', (string) $show->getContent());
        $this->assertStringNotContainsString('enc:v1:', (string) $show->getContent());

        $notification = $this->asUser($admin)->getJson('/api/v1/admin/configs/notification.channels');
        $notification->assertOk()->assertJsonPath('data.value.sms.api_key', '[REDACTED]');
        $this->assertStringNotContainsString('notification-plain-secret-xyz', (string) $notification->getContent());
    }

    public function test_config_is_tenant_isolated(): void
    {
        $tenantA = $this->makeTenant();
        $tenantB = $this->makeTenant();
        $adminA = $this->admin($tenantA);
        $adminB = $this->admin($tenantB);

        $this->asUser($adminA)->putJson('/api/v1/admin/configs/threshold.purchase_remind_days', ['value' => 3])
            ->assertOk()->assertJsonPath('data.version', 1);
        $this->asUser($adminA)->putJson('/api/v1/admin/configs/threshold.purchase_remind_days', ['value' => 5])
            ->assertOk()->assertJsonPath('data.version', 2);

        $this->asUser($adminB)->getJson('/api/v1/admin/configs')
            ->assertOk()->assertJsonPath('data.total', 0)->assertJsonCount(0, 'data.items');
        $this->asUser($adminB)->getJson('/api/v1/admin/configs/threshold.purchase_remind_days')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->asUser($adminB)->putJson('/api/v1/admin/configs/threshold.purchase_remind_days', ['value' => 7])
            ->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.value', 7);

        $rowA = SysConfig::query()->where('tenant_id', $tenantA->id)->where('config_key', 'threshold.purchase_remind_days')->firstOrFail();
        $this->assertSame(5, $rowA->value_json);
        $this->assertSame(2, $rowA->version);

        $rowB = SysConfig::query()->where('tenant_id', $tenantB->id)->where('config_key', 'threshold.purchase_remind_days')->firstOrFail();
        $this->assertSame(7, $rowB->value_json);
        $this->assertSame($tenantB->id, $rowB->tenant_id);

        $auditB = OperationLog::query()
            ->where('action', 'config.set')
            ->where('tenant_id', $tenantB->id)
            ->firstOrFail();
        $this->assertSame($adminB->id, $auditB->actor_id);
        $this->assertIsArray($auditB->after_json);
        $this->assertSame(1, $auditB->after_json['version']);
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

        return $this->withToken($user->createToken('config-test')->plainTextToken);
    }
}
