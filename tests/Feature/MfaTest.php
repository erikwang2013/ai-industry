<?php

namespace Tests\Feature;

use App\Domain\Auth\V1\MfaService;
use App\Domain\Auth\V1\TotpService;
use App\Filament\Pages\AdminLogin;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class MfaTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    private const PASSWORD = 'StrongPass1!';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_totp_matches_rfc6238_vector_and_windows(): void
    {
        $totp = new TotpService;
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

        $this->assertSame('287082', $totp->code($secret, 59));
        $this->assertSame(intdiv(59, 30), $totp->verify($secret, '287082', 59));
        $this->assertSame(intdiv(59, 30), $totp->verify($secret, '287082', 80));
        $this->assertNull($totp->verify($secret, '000000', 59));
        $this->assertNull($totp->verify($secret, 'not-a-code', 59));

        $generated = $totp->generateSecret();
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $generated);
        $this->assertStringStartsWith('otpauth://totp/', $totp->otpauthUri($generated, 'alice'));
    }

    public function test_api_enrollment_login_replay_protection_and_recovery_codes(): void
    {
        Carbon::setTestNow('2026-12-27 10:00:00');
        $tenant = $this->makeTenant(['tenant_code' => 'mfa_api']);
        $user = $this->makeUser($tenant, [
            'username' => 'mfa_alice',
            'password_hash' => Hash::make(self::PASSWORD),
            'must_change_password' => false,
        ]);

        $login = $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'mfa_api',
            'username' => 'mfa_alice',
            'password' => self::PASSWORD,
        ])->assertOk();
        $token = (string) $login->json('data.token');
        $this->assertFalse((bool) $login->json('data.user.mfa_enabled'));

        $this->asToken($token)->getJson('/api/v1/me/mfa')
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.recovery_codes_remaining', 0);

        $setup = $this->asToken($token)->postJson('/api/v1/me/mfa/setup')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonStructure(['data' => ['secret', 'otpauth_uri', 'recovery_codes']]);
        $secret = (string) $setup->json('data.secret');
        $recoveryCodes = $setup->json('data.recovery_codes');
        $this->assertIsArray($recoveryCodes);
        $this->assertCount(8, $recoveryCodes);
        $this->assertStringStartsWith('otpauth://totp/', (string) $setup->json('data.otpauth_uri'));

        $storedSecret = DB::table('sys_user')->where('id', $user->id)->value('mfa_secret');
        $this->assertIsString($storedSecret);
        $this->assertNotSame($secret, $storedSecret);
        $this->assertStringNotContainsString($secret, (string) json_encode(OperationLog::query()->get()->toArray()));

        $this->asToken($token)->postJson('/api/v1/me/mfa/enable', ['code' => '000000'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'MFA_INVALID_CODE');

        $totp = new TotpService;
        $code = $totp->code($secret);
        $this->asToken($token)->postJson('/api/v1/me/mfa/enable', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.recovery_codes_remaining', 8);

        $this->asToken($token)->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.mfa_enabled', true);

        // The enrollment confirmation code cannot be reused for a login within
        // the same TOTP time step.
        $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'mfa_api',
            'username' => 'mfa_alice',
            'password' => self::PASSWORD,
            'mfa_code' => $code,
        ])->assertStatus(401)->assertJsonPath('code', 'MFA_INVALID_CODE');

        // Login without code is rejected and does not issue a token.
        $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'mfa_api',
            'username' => 'mfa_alice',
            'password' => self::PASSWORD,
        ])->assertStatus(401)->assertJsonPath('code', 'MFA_REQUIRED');
        $this->assertTrue(OperationLog::query()
            ->where('action', 'login')
            ->where('result', 'denied')
            ->where('reason', 'mfa_required')
            ->exists());

        Carbon::setTestNow('2026-12-27 10:00:31');
        $code = $totp->code($secret);
        $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'mfa_api',
            'username' => 'mfa_alice',
            'password' => self::PASSWORD,
            'mfa_code' => $code,
        ])->assertOk()->assertJsonPath('data.user.username', 'mfa_alice');

        // Same TOTP step cannot be replayed.
        $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'mfa_api',
            'username' => 'mfa_alice',
            'password' => self::PASSWORD,
            'mfa_code' => $code,
        ])->assertStatus(401)->assertJsonPath('code', 'MFA_INVALID_CODE');

        Carbon::setTestNow('2026-12-27 10:01:02');
        $nextCode = $totp->code($secret);
        $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'mfa_api',
            'username' => 'mfa_alice',
            'password' => self::PASSWORD,
            'mfa_code' => $nextCode,
        ])->assertOk();

        // Recovery code works once and is consumed.
        $recoveryCode = (string) $recoveryCodes[0];
        $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'mfa_api',
            'username' => 'mfa_alice',
            'password' => self::PASSWORD,
            'mfa_code' => $recoveryCode,
        ])->assertOk();
        $user->refresh();
        $this->assertCount(7, $user->mfa_recovery_codes ?? []);

        $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'mfa_api',
            'username' => 'mfa_alice',
            'password' => self::PASSWORD,
            'mfa_code' => $recoveryCode,
        ])->assertStatus(401)->assertJsonPath('code', 'MFA_INVALID_CODE');

        // Disable requires password and valid code.
        $this->asToken($token)->postJson('/api/v1/me/mfa/disable', [
            'password' => 'WrongPass1!',
            'code' => $nextCode,
        ])->assertStatus(422)->assertJsonPath('code', 'INVALID_OLD_PASSWORD');

        $this->asToken($token)->postJson('/api/v1/me/mfa/disable', [
            'password' => self::PASSWORD,
            'code' => (string) $recoveryCodes[1],
        ])->assertOk();

        $this->asToken($token)->getJson('/api/v1/me/mfa')
            ->assertOk()
            ->assertJsonPath('data.enabled', false);

        $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'mfa_api',
            'username' => 'mfa_alice',
            'password' => self::PASSWORD,
        ])->assertOk();

        $this->assertTrue(OperationLog::query()->where('action', 'mfa.setup')->exists());
        $this->assertTrue(OperationLog::query()->where('action', 'mfa.enable')->where('result', 'success')->exists());
        $this->assertTrue(OperationLog::query()->where('action', 'mfa.disable')->where('result', 'success')->exists());
    }

    public function test_login_throttles_repeated_invalid_mfa_codes(): void
    {
        Carbon::setTestNow('2026-12-27 11:00:00');
        $tenant = $this->makeTenant(['tenant_code' => 'mfa_lock']);
        $user = $this->makeUser($tenant, [
            'username' => 'mfa_bob',
            'password_hash' => Hash::make(self::PASSWORD),
        ]);
        $mfa = $this->app->make(MfaService::class);
        $setup = $mfa->setup($user);
        $mfa->enable($user, (new TotpService)->code($setup['secret']));

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'tenant_code' => 'mfa_lock',
                'username' => 'mfa_bob',
                'password' => self::PASSWORD,
                'mfa_code' => '000000',
            ])->assertStatus(401)->assertJsonPath('code', 'MFA_INVALID_CODE');
        }

        $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'mfa_lock',
            'username' => 'mfa_bob',
            'password' => self::PASSWORD,
            'mfa_code' => (new TotpService)->code($setup['secret']),
        ])->assertStatus(423)->assertJsonPath('code', 'MFA_LOCKED');
    }

    public function test_admin_login_accepts_mfa_code_when_enabled(): void
    {
        Carbon::setTestNow('2026-12-27 12:00:00');
        $tenant = $this->makeTenant(['tenant_code' => 'ADMIN_MFA', 'status' => 'active']);
        $user = $this->makeUser($tenant, [
            'username' => 'admin_mfa',
            'password_hash' => Hash::make(self::PASSWORD),
            'status' => 'active',
        ]);
        $mfa = $this->app->make(MfaService::class);
        $setup = $mfa->setup($user);
        $mfa->enable($user, (new TotpService)->code($setup['secret']));

        Livewire::test(AdminLogin::class)
            ->set('data.tenant_code', 'ADMIN_MFA')
            ->set('data.username', 'admin_mfa')
            ->set('data.password', self::PASSWORD)
            ->call('authenticate')
            ->assertHasErrors(['data.mfa_code']);
        $this->assertGuest('admin');

        // The confirmation code used at enrollment cannot be replayed for login.
        Carbon::setTestNow('2026-12-27 12:00:31');
        $code = (new TotpService)->code($setup['secret']);
        Livewire::test(AdminLogin::class)
            ->set('data.tenant_code', 'ADMIN_MFA')
            ->set('data.username', 'admin_mfa')
            ->set('data.password', self::PASSWORD)
            ->set('data.mfa_code', $code)
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect('/admin');

        $this->assertAuthenticatedAs($user->refresh(), 'admin');
    }

    private function asToken(string $token): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeUser(SysTenant $tenant, array $overrides = []): SysUser
    {
        return SysUser::create(array_merge([
            'tenant_id' => $tenant->id,
            'username' => 'mfa_user',
            'name' => 'MFA User',
            'password_hash' => Hash::make(self::PASSWORD),
            'must_change_password' => false,
            'status' => 'active',
        ], $overrides));
    }
}
