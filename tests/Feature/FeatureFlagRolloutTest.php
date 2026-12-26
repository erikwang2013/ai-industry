<?php

namespace Tests\Feature;

use App\Domain\Config\ConfigValidationException;
use App\Domain\Config\FeatureFlagValidator;
use App\Domain\Feature\FeatureFlagService;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class FeatureFlagRolloutTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    public function test_rollout_percent_controls_effective_switch_and_source(): void
    {
        $tenant = $this->makeTenant(['tenant_code' => 'rollout_a']);
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin', [], ['password_hash' => 'hash']);
        $service = $this->app->make(FeatureFlagService::class);

        $this->assertSame(100, $service->rolloutPercent('dashboards', $tenant->id));
        $this->assertTrue($service->enabled('dashboards', $tenant->id));

        $state = $service->setTenantRollout($tenant->id, 'dashboards', 0, (int) $admin->id);
        $this->assertSame(0, $state['rollout_percent']);
        $this->assertFalse($state['in_rollout']);
        $this->assertFalse($state['effective']);
        $this->assertSame('rollout', $state['source']);

        $this->asUser($admin)->getJson('/api/v1/dashboards')
            ->assertStatus(503)
            ->assertJsonPath('code', 'FEATURE_DISABLED')
            ->assertJsonPath('errors.feature', 'dashboards');

        $service->setTenantRollout($tenant->id, 'dashboards', 100, (int) $admin->id);
        $this->assertTrue($service->enabled('dashboards', $tenant->id));
        $this->asUser($admin)->getJson('/api/v1/dashboards')->assertOk();

        $service->setTenantRollout($tenant->id, 'dashboards', 50, (int) $admin->id);
        $this->assertContains($service->enabled('dashboards', $tenant->id), [true, false]);
        $this->assertSame($service->enabled('dashboards', $tenant->id), $service->inRollout('dashboards', $tenant->id));
    }

    public function test_admin_api_and_cli_set_rollout_and_validate_range(): void
    {
        $tenant = $this->makeTenant(['tenant_code' => 'rollout_b']);
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin', [], ['password_hash' => 'hash']);
        $token = $this->asUser($admin);

        $response = $token->putJson('/api/v1/admin/features/dashboards', ['rollout_percent' => 0])
            ->assertOk()
            ->assertJsonPath('data.rollout_percent', 0)
            ->assertJsonPath('data.in_rollout', false)
            ->assertJsonPath('data.effective', false)
            ->assertJsonPath('data.source', 'rollout');

        $this->assertTrue($response->json('data.tenant_enabled'));

        $token->putJson('/api/v1/admin/features/dashboards', ['enabled' => true, 'rollout_percent' => 100])
            ->assertOk()
            ->assertJsonPath('data.effective', true)
            ->assertJsonPath('data.rollout_percent', 100);

        $token->putJson('/api/v1/admin/features/dashboards', ['rollout_percent' => 101])
            ->assertStatus(422);
        $token->putJson('/api/v1/admin/features/unknown', ['rollout_percent' => 50])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->assertSame(0, Artisan::call('feature:set', [
            'key' => 'dashboards',
            'state' => 'on',
            '--rollout' => '0',
            '--tenant' => $tenant->tenant_code,
            '--json' => true,
        ]));
        $cli = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, $cli['rollout_percent']);
        $this->assertFalse($cli['effective']);

        $this->assertSame(0, Artisan::call('feature:set', [
            'key' => 'dashboards',
            'state' => 'on',
            '--rollout' => '100',
            '--tenant' => $tenant->tenant_code,
            '--json' => true,
        ]));
        $cli = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($cli['effective']);

        $this->assertSame(1, Artisan::call('feature:set', [
            'key' => 'dashboards',
            'state' => 'on',
            '--rollout' => '101',
            '--tenant' => $tenant->tenant_code,
            '--json' => true,
        ]));
        $error = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('FEATURE_INVALID_ROLLOUT', $error['error_code'] ?? null);

        $list = $this->asUser($admin)->getJson('/api/v1/admin/features')
            ->assertOk()
            ->assertJsonPath('data.features.0.rollout_percent', 100);
        $this->assertIsArray($list->json('data.features'));
    }

    public function test_feature_flag_validator_accepts_rollout_percent_and_rejects_invalid_values(): void
    {
        $validator = new FeatureFlagValidator;
        $validator->validate('feature.dashboards.rollout_percent', 50);
        $validator->validate('feature.dashboards.enabled', true);

        foreach ([
            ['feature.dashboards.rollout_percent', 101],
            ['feature.dashboards.rollout_percent', -1],
            ['feature.dashboards.rollout_percent', '50'],
            ['feature.unknown.rollout_percent', 50],
            ['feature.dashboards.other', true],
        ] as [$key, $value]) {
            try {
                $validator->validate($key, $value);
                $this->fail('Expected ConfigValidationException for '.$key);
            } catch (ConfigValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('feature-rollout-test')->plainTextToken);
    }
}
