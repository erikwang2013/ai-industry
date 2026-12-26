<?php

namespace Tests\Feature;

use App\Domain\Auth\V1\MfaPolicyService;
use App\Domain\Auth\V1\TotpService;
use App\Domain\Config\ConfigService;
use App\Domain\Config\ConfigValidationException;
use App\Models\OperationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class MfaPolicyTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    private const PASSWORD = 'StrongPass1!';

    public function test_forced_mfa_blocks_admin_panel_and_admin_api_until_enrollment(): void
    {
        $tenant = $this->makeTenant(['tenant_code' => 'mfa_policy']);
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin', [], [
            'username' => 'policy_admin',
            'password_hash' => Hash::make(self::PASSWORD),
            'must_change_password' => false,
        ]);

        app(ConfigService::class)->set($tenant->id, 'tenant', null, 'security.mfa.require_all', true, (int) $admin->id);

        $policy = app(MfaPolicyService::class);
        $this->assertTrue($policy->isRequired($admin));
        $this->assertTrue($policy->setupRequired($admin));

        $this->actingAs($admin, 'admin')->get('/admin')
            ->assertRedirect('/admin/account-security');
        $this->actingAs($admin, 'admin')->get('/admin/account-security')
            ->assertOk()
            ->assertSee('安全策略要求当前账号开启双因子认证');

        $login = $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'mfa_policy',
            'username' => 'policy_admin',
            'password' => self::PASSWORD,
        ])->assertOk()
            ->assertJsonPath('data.user.mfa_enabled', false)
            ->assertJsonPath('data.user.mfa_setup_required', true);

        $token = (string) $login->json('data.token');

        $this->asToken($token)->getJson('/api/v1/admin/ops/health')
            ->assertStatus(403)
            ->assertJsonPath('code', 'MFA_SETUP_REQUIRED');

        // Enrollment endpoints stay reachable while policy is pending.
        $setup = $this->asToken($token)->postJson('/api/v1/me/mfa/setup')
            ->assertOk();
        $secret = (string) $setup->json('data.secret');
        $this->asToken($token)->postJson('/api/v1/me/mfa/enable', [
            'code' => (new TotpService)->code($secret),
        ])->assertOk();

        $this->asToken($token)->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.mfa_setup_required', false)
            ->assertJsonPath('data.mfa_enabled', true);
        $this->asToken($token)->getJson('/api/v1/admin/ops/health')->assertOk();
        $this->actingAs($admin->refresh(), 'admin')->get('/admin')->assertOk();

        $audit = OperationLog::query()
            ->where('tenant_id', $tenant->id)
            ->where('action', 'config.set')
            ->latest('id')
            ->first();
        $this->assertInstanceOf(OperationLog::class, $audit);
        $this->assertSame('security.mfa.require_all', $audit->after_json['config_key'] ?? null);
    }

    public function test_required_roles_policy_matches_role_codes_and_archetypes_only(): void
    {
        $tenant = $this->makeTenant(['tenant_code' => 'mfa_roles']);
        [$admin, $adminRole] = $this->makeUserWithRole($tenant, 'system_admin', [], [
            'username' => 'role_admin',
        ]);
        [$operator] = $this->makeUserWithRole($tenant, 'operator', [], [
            'username' => 'role_operator',
        ]);

        app(ConfigService::class)->set($tenant->id, 'tenant', null, 'security.mfa.required_roles', ['system_admin'], (int) $admin->id);

        $policy = app(MfaPolicyService::class);
        $this->assertTrue($policy->isRequired($admin));
        $this->assertFalse($policy->isRequired($operator));
        $this->assertFalse($policy->setupRequired($operator));

        $policyInfo = $policy->policy($tenant->id);
        $this->assertFalse($policyInfo['require_all']);
        $this->assertSame(['system_admin'], $policyInfo['required_roles']);

        // Role code match is also supported.
        app(ConfigService::class)->set($tenant->id, 'tenant', null, 'security.mfa.required_roles', [$adminRole->role_code], (int) $admin->id);
        $this->assertTrue($policy->isRequired($admin->refresh()));
    }

    public function test_mfa_policy_defaults_off_and_security_config_validation(): void
    {
        $tenant = $this->makeTenant();
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin');

        $policy = app(MfaPolicyService::class);
        $this->assertFalse($policy->isRequired($admin));
        $this->assertSame(['require_all' => false, 'required_roles' => []], $policy->policy($tenant->id));

        $config = app(ConfigService::class);

        foreach ([
            ['security.mfa.require_all', 'yes'],
            ['security.mfa.required_roles', 'system_admin'],
            ['security.mfa.required_roles', ['bad role!']],
            ['security.unknown', true],
        ] as [$key, $value]) {
            try {
                $config->set($tenant->id, 'tenant', null, $key, $value, (int) $admin->id);
                $this->fail("Expected ConfigValidationException for {$key}");
            } catch (ConfigValidationException $exception) {
                $this->assertStringContainsString($key, $exception->getMessage());
            }
        }
    }

    private function asToken(string $token): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }
}
