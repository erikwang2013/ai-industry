<?php

namespace Tests\Feature;

use App\Domain\Agent\ToolContext;
use App\Domain\Agent\ToolGateway;
use App\Domain\Feature\FeatureDisabledException;
use App\Domain\Feature\FeatureFlagService;
use App\Domain\Llm\LlmManager;
use App\Domain\Notification\NotificationService;
use App\Models\NotificationOutbox;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use InvalidArgumentException;
use Tests\Support\NotificationFixtures;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class FeatureFlagTest extends TestCase
{
    use NotificationFixtures;
    use RbacFixtures;
    use RefreshDatabase;

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
                putenv($key.'='.$value);
            }
        }
        $this->envBackup = [];
        parent::tearDown();
    }

    public function test_defaults_are_enabled_and_unknown_keys_are_rejected(): void
    {
        $service = $this->app->make(FeatureFlagService::class);
        $this->assertTrue($service->enabled('llm'));
        $this->assertTrue($service->enabled('dashboards'));
        $this->assertTrue($service->isKnown('notifications'));
        $this->assertCount(18, $service->all(null));

        $this->expectException(InvalidArgumentException::class);
        $service->enabled('not_a_feature');
    }

    public function test_admin_api_lists_updates_tenant_switch_and_audits(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);
        $operator = $this->operator($tenant);

        $this->asUser($admin)->getJson('/api/v1/admin/features')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.features.0.key', 'llm')
            ->assertJsonPath('data.features.0.effective', true);

        $this->asUser($operator)->getJson('/api/v1/admin/features')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($operator)->putJson('/api/v1/admin/features/dashboards', ['enabled' => false])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $this->asUser($admin)->putJson('/api/v1/admin/features/dashboards', ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.key', 'dashboards')
            ->assertJsonPath('data.tenant_enabled', false)
            ->assertJsonPath('data.effective', false)
            ->assertJsonPath('data.source', 'tenant');

        $this->asUser($admin)->getJson('/api/v1/dashboards')
            ->assertStatus(503)
            ->assertJsonPath('code', 'FEATURE_DISABLED')
            ->assertJsonPath('errors.feature', 'dashboards');

        $this->asUser($admin)->putJson('/api/v1/admin/features/dashboards', ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.effective', true);

        $this->asUser($admin)->getJson('/api/v1/dashboards')
            ->assertOk()->assertJsonPath('code', 0);

        $this->asUser($admin)->putJson('/api/v1/admin/features/unknown_key', ['enabled' => false])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->putJson('/api/v1/admin/features/llm', ['enabled' => 'nope'])
            ->assertStatus(422);

        $audits = OperationLog::query()->where('action', 'config.set')->orderBy('id')->get();
        $this->assertCount(2, $audits);
        $this->assertSame('config.set', $audits[0]->action);
        $this->assertSame('feature.dashboards.enabled', $audits[0]->after_json['config_key'] ?? null);
        $this->assertSame(true, $audits[1]->after_json['value_json'] ?? null);
    }

    public function test_global_env_kill_switch_cannot_be_overridden_by_tenant(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);
        $service = $this->app->make(FeatureFlagService::class);

        $this->setEnv('FEATURE_DASHBOARDS_ENABLED', 'false');
        $this->setEnv('FEATURE_H5_ENABLED', 'false');

        $this->assertFalse($service->enabled('dashboards', $tenant->id));
        $this->assertFalse($service->envEnabled('dashboards'));

        $this->asUser($admin)->putJson('/api/v1/admin/features/dashboards', ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.tenant_enabled', true)
            ->assertJsonPath('data.effective', false)
            ->assertJsonPath('data.source', 'env');

        $this->asUser($admin)->getJson('/api/v1/dashboards')
            ->assertStatus(503)->assertJsonPath('code', 'FEATURE_DISABLED');

        $this->get('/h5')->assertStatus(503);
        $this->assertStringContainsString('feature [h5] is disabled', strtolower((string) $this->get('/h5')->getContent()));
    }

    public function test_service_level_guards_apply_without_http(): void
    {
        $tenant = $this->makeTenant();
        $service = $this->app->make(FeatureFlagService::class);

        $service->setTenantEnabled($tenant->id, 'notifications', false);
        $notify = $this->app->make(NotificationService::class)->notify(
            $tenant->id,
            'order.approve.pending',
            [['type' => 'user', 'id' => 1]],
            [],
            [],
        );
        $this->assertSame('skipped', $notify['status']);
        $this->assertSame(0, NotificationOutbox::query()->where('tenant_id', $tenant->id)->count());

        $service->setTenantEnabled($tenant->id, 'tools', false);
        $tool = $this->app->make(ToolGateway::class)->invoke('list_dictionaries', ['dict_code' => 'MOLD.project_status'], new ToolContext($tenant->id));
        $this->assertFalse($tool['ok']);
        $this->assertSame('FEATURE_DISABLED', $tool['error']['code']);

        $service->setTenantEnabled($tenant->id, 'llm', false);
        $this->expectException(FeatureDisabledException::class);
        $this->app->make(LlmManager::class)->chat($tenant->id, [['role' => 'user', 'content' => 'ping']]);
    }

    public function test_cli_lists_and_sets_tenant_feature_switch(): void
    {
        $tenant = $this->makeTenant();

        $exit = Artisan::call('feature:list', ['--tenant' => (string) $tenant->id, '--json' => true]);
        $this->assertSame(0, $exit);
        $list = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(18, $list['features']);
        $this->assertSame('automation', $list['features'][1]['key'] ?? null);

        $exit = Artisan::call('feature:set', ['key' => 'automation', 'state' => 'off', '--tenant' => (string) $tenant->id, '--json' => true]);
        $this->assertSame(0, $exit);
        $result = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($result['effective']);
        $this->assertFalse($result['tenant_enabled']);

        $exit = Artisan::call('feature:set', ['key' => 'unknown', 'state' => 'off', '--tenant' => (string) $tenant->id, '--json' => true]);
        $this->assertSame(1, $exit);
    }

    public function test_backup_script_respects_backup_enabled_kill_switch(): void
    {
        $script = base_path('scripts/ops/backup.sh');
        $lines = [];
        $status = 0;
        exec('BACKUP_ENABLED=0 bash '.escapeshellarg($script).' 2>&1', $lines, $status);

        $this->assertSame(0, $status, implode("\n", $lines));
        $this->assertStringContainsString('backup skipped', implode("\n", $lines));
    }

    private function setEnv(string $key, string $value): void
    {
        if (! array_key_exists($key, $this->envBackup)) {
            $existing = getenv($key);
            $this->envBackup[$key] = $existing === false ? false : $existing;
        }

        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv($key.'='.$value);
    }

    private function admin(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'system_admin');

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

        return $this->withToken($user->createToken('feature-test')->plainTextToken);
    }
}
