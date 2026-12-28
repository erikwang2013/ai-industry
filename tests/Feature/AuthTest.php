<?php

namespace Tests\Feature;

use App\Models\OperationLog;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\SysUserPasswordHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private const INITIAL = 'InitPassw0rd!';

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_login_returns_token_and_me_resolves_user_with_tenant_and_roles(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $role = SysRole::create([
            'tenant_id' => $tenant->id,
            'role_code' => 'R1',
            'name' => 'Operator',
            'archetype' => 'operator',
            'permissions' => [],
            'data_scope' => [],
        ]);
        $user->roles()->attach($role->id, ['tenant_id' => $tenant->id]);

        $response = $this->withHeaders([
            'X-Client' => 'h5',
            'X-Request-Id' => 'auth-login-1',
        ])->postJson('/api/v1/auth/login', [
            'tenant_code' => 'acme',
            'username' => 'alice',
            'password' => self::INITIAL,
        ]);

        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('message', 'ok')
            ->assertJsonPath('request_id', 'auth-login-1')
            ->assertJsonPath('data.must_change_password', true)
            ->assertJsonPath('data.user.username', 'alice')
            ->assertJsonPath('data.user.tenant_code', 'acme')
            ->assertJsonPath('data.user.timezone', 'Asia/Shanghai')
            ->assertJsonPath('data.user.roles.0.role_code', 'R1');
        $this->assertArrayNotHasKey('password_hash', $response->json('data.user'));

        $token = $response->json('data.token');
        $this->assertIsString($token);
        $expiresAt = Carbon::parse($response->json('data.expires_at'));
        $this->assertTrue($expiresAt->between(now()->addMinutes(479), now()->addMinutes(481)));

        $user->refresh();
        $this->assertNotNull($user->last_login_at);
        $this->assertSame('127.0.0.1', $user->last_login_ip);
        $this->assertSame(0, $user->failed_attempts);

        $pat = PersonalAccessToken::findToken($token);
        $this->assertInstanceOf(PersonalAccessToken::class, $pat);
        $this->assertSame('login:h5', $pat->name);
        $this->assertNotNull($pat->expires_at);

        $log = OperationLog::query()->where('action', 'login')->where('result', 'success')->first();
        $this->assertInstanceOf(OperationLog::class, $log);
        $this->assertSame($user->id, $log->actor_id);
        $this->assertSame($tenant->id, $log->tenant_id);
        $this->assertSame('h5', $log->terminal);
        $this->assertSame('auth-login-1', $log->request_id);

        $this->flushHeaders();
        $this->asToken($token)->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.tenant_code', 'acme')
            ->assertJsonPath('data.must_change_password', true)
            ->assertJsonPath('data.roles.0.id', $role->id)
            ->assertJsonPath('data.roles.0.is_readonly', false);
    }

    public function test_login_resolves_unique_username_globally_and_requires_tenant_when_ambiguous(): void
    {
        $acme = $this->makeTenant('acme');
        $acmeUser = $this->makeUser($acme);

        $this->postJson('/api/v1/auth/login', ['username' => 'alice', 'password' => self::INITIAL])
            ->assertOk()->assertJsonPath('data.user.id', $acmeUser->id);

        $beta = $this->makeTenant('beta');
        $betaUser = $this->makeUser($beta);

        $this->postJson('/api/v1/auth/login', ['username' => 'alice', 'password' => self::INITIAL])
            ->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');

        $this->postJson('/api/v1/auth/login', ['tenant_code' => 'beta', 'username' => 'alice', 'password' => self::INITIAL])
            ->assertOk()->assertJsonPath('data.user.id', $betaUser->id);
    }

    public function test_five_wrong_passwords_lock_account_for_30_minutes_then_unlock(): void
    {
        Carbon::setTestNow('2026-12-26 10:00:00');
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->postJson('/api/v1/auth/login', ['tenant_code' => 'acme', 'username' => 'alice', 'password' => 'WrongPassw0rd!'])
                ->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');

            $user->refresh();
            $this->assertSame($attempt, $user->failed_attempts);
            $this->assertNull($user->locked_until);
        }

        $this->postJson('/api/v1/auth/login', ['tenant_code' => 'acme', 'username' => 'alice', 'password' => 'WrongPassw0rd!'])
            ->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');

        $user->refresh();
        $this->assertSame(5, $user->failed_attempts);
        $this->assertTrue($user->locked_until->equalTo(Carbon::parse('2026-12-26 10:30:00')));

        $this->postJson('/api/v1/auth/login', ['tenant_code' => 'acme', 'username' => 'alice', 'password' => self::INITIAL])
            ->assertStatus(423)->assertJsonPath('code', 'ACCOUNT_LOCKED');

        $this->assertTrue(OperationLog::query()
            ->where('action', 'lockout')
            ->where('result', 'denied')
            ->where('object_id', (string) $user->id)
            ->where('reason', 'max_failed_attempts')
            ->exists());
        $this->assertTrue(OperationLog::query()
            ->where('action', 'login')
            ->where('result', 'denied')
            ->where('reason', 'wrong_password')
            ->exists());

        Carbon::setTestNow('2026-12-26 10:30:01');
        $this->postJson('/api/v1/auth/login', ['tenant_code' => 'acme', 'username' => 'alice', 'password' => self::INITIAL])
            ->assertOk();

        $user->refresh();
        $this->assertSame(0, $user->failed_attempts);
        $this->assertNull($user->locked_until);
    }

    public function test_successful_login_resets_previous_failed_attempts(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/api/v1/auth/login', ['tenant_code' => 'acme', 'username' => 'alice', 'password' => 'WrongPassw0rd!'])
                ->assertStatus(401);
        }

        $this->assertSame(3, $user->refresh()->failed_attempts);

        $this->postJson('/api/v1/auth/login', ['tenant_code' => 'acme', 'username' => 'alice', 'password' => self::INITIAL])
            ->assertOk();

        $user->refresh();
        $this->assertSame(0, $user->failed_attempts);
        $this->assertNull($user->locked_until);
    }

    public function test_tenant_state_and_invalid_credentials_errors(): void
    {
        $provisioning = $this->makeTenant('prov', 'provisioning');
        $this->makeUser($provisioning);
        $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'prov',
            'username' => 'alice',
            'password' => self::INITIAL,
        ])->assertStatus(403)->assertJsonPath('code', 'TENANT_INACTIVE');

        $frozen = $this->makeTenant('frozen', 'frozen');
        $this->makeUser($frozen);
        $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'frozen',
            'username' => 'alice',
            'password' => self::INITIAL,
        ])->assertStatus(403)->assertJsonPath('code', 'TENANT_INACTIVE');

        $terminated = $this->makeTenant('term', 'terminated');
        $this->makeUser($terminated);
        $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'term',
            'username' => 'alice',
            'password' => self::INITIAL,
        ])->assertStatus(403)->assertJsonPath('code', 'TENANT_TERMINATED');

        $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'nope',
            'username' => 'alice',
            'password' => self::INITIAL,
        ])->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');

        $tenant = $this->makeTenant();
        $this->makeUser($tenant);

        $responses = [
            $this->postJson('/api/v1/auth/login', [
                'tenant_code' => 'acme', 'username' => 'alice', 'password' => 'WrongPassw0rd!',
            ]),
            $this->postJson('/api/v1/auth/login', [
                'tenant_code' => 'acme', 'username' => 'missing', 'password' => self::INITIAL,
            ]),
        ];

        $tenantB = $this->makeTenant('beta');
        $this->makeUser($tenantB, ['status' => 'disabled']);
        $responses[] = $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'beta', 'username' => 'alice', 'password' => self::INITIAL,
        ]);

        foreach ($responses as $response) {
            $response->assertStatus(401)->assertJson([
                'code' => 'INVALID_CREDENTIALS',
                'message' => 'Invalid username or password.',
            ]);
        }

        foreach (['wrong_password', 'user_not_found', 'user_disabled'] as $reason) {
            $this->assertTrue(OperationLog::query()
                ->where('action', 'login')
                ->where('result', 'denied')
                ->where('reason', $reason)
                ->exists(), "Missing audit row for {$reason}");
        }
    }

    public function test_change_password_rejects_wrong_old_weak_and_reused_passwords_then_updates(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $user->forceFill(['failed_attempts' => 2])->save();
        $token = $this->loginToken('acme', 'alice', self::INITIAL);

        $this->asToken($token)->putJson('/api/v1/me/password', [
            'old_password' => 'WrongPassw0rd!',
            'new_password' => 'ChangedPass1!',
        ])->assertStatus(422)->assertJsonPath('code', 'INVALID_OLD_PASSWORD');

        $this->asToken($token)->putJson('/api/v1/me/password', [
            'old_password' => self::INITIAL,
            'new_password' => 'Ab1!',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'PASSWORD_POLICY_VIOLATION')
            ->assertJsonStructure(['code', 'message', 'errors' => ['new_password'], 'request_id']);

        $this->asToken($token)->putJson('/api/v1/me/password', [
            'old_password' => self::INITIAL,
            'new_password' => 'onlylowercaseletters',
        ])->assertStatus(422)->assertJsonPath('code', 'PASSWORD_POLICY_VIOLATION');

        $this->asToken($token)->putJson('/api/v1/me/password', [
            'old_password' => self::INITIAL,
            'new_password' => 'ChangedPass1!',
        ])->assertOk()->assertJsonPath('code', 0);

        $user->refresh();
        $this->assertTrue(Hash::check('ChangedPass1!', $user->password_hash));
        $this->assertFalse($user->must_change_password);
        $this->assertSame(0, $user->failed_attempts);
        $this->assertNull($user->locked_until);

        $history = SysUserPasswordHistory::query()->where('user_id', $user->id)->get();
        $this->assertCount(1, $history);
        $this->assertTrue(Hash::check(self::INITIAL, $history->first()->password_hash));
        $this->assertSame($tenant->id, $history->first()->tenant_id);

        $log = OperationLog::query()
            ->where('action', 'change_password')
            ->where('result', 'success')
            ->first();
        $this->assertInstanceOf(OperationLog::class, $log);
        $payload = json_encode([$log->before_json, $log->after_json]);
        $this->assertIsString($payload);
        $this->assertStringNotContainsString('ChangedPass1!', $payload);
        $this->assertStringNotContainsString(self::INITIAL, $payload);
        $this->assertStringNotContainsString('$2y$', $payload);

        $this->asToken($token)->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.must_change_password', false);
    }

    public function test_password_history_blocks_last_three_passwords_and_slides_window(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $token = $this->loginToken('acme', 'alice', self::INITIAL);

        $this->putPassword($token, self::INITIAL, 'ChangedPass1!')->assertOk();
        $this->putPassword($token, 'ChangedPass1!', self::INITIAL)
            ->assertStatus(422)->assertJsonPath('code', 'PASSWORD_REUSED');
        $this->putPassword($token, 'ChangedPass1!', 'ChangedPass1!')
            ->assertStatus(422)->assertJsonPath('code', 'PASSWORD_REUSED');

        $this->putPassword($token, 'ChangedPass1!', 'ChangedPass2!')->assertOk();
        $this->putPassword($token, 'ChangedPass2!', 'ChangedPass3!')->assertOk();
        $this->putPassword($token, 'ChangedPass3!', 'ChangedPass4!')->assertOk();

        $this->assertSame(4, SysUserPasswordHistory::query()->where('user_id', $user->id)->count());

        $this->putPassword($token, 'ChangedPass4!', 'ChangedPass1!')
            ->assertStatus(422)->assertJsonPath('code', 'PASSWORD_REUSED');

        // Once four changes exist, the initial password falls out of the latest-3 history window.
        $this->putPassword($token, 'ChangedPass4!', self::INITIAL)->assertOk();
    }

    public function test_logout_revokes_current_token_and_logout_all_revokes_every_token(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $token1 = $this->loginToken('acme', 'alice', self::INITIAL);
        $token2 = $this->loginToken('acme', 'alice', self::INITIAL);

        $this->asToken($token1)->getJson('/api/v1/me')->assertOk();

        $this->asToken($token1)->postJson('/api/v1/auth/logout')
            ->assertOk()->assertJsonPath('code', 0);

        $this->assertNull(PersonalAccessToken::findToken($token1));

        $this->asToken($token1)->getJson('/api/v1/me')
            ->assertStatus(401)
            ->assertJsonPath('code', 'UNAUTHENTICATED')
            ->assertJsonStructure(['code', 'message', 'request_id']);

        $this->asToken($token2)->getJson('/api/v1/me')->assertOk();

        $token3 = $this->loginToken('acme', 'alice', self::INITIAL);

        $this->asToken($token2)->postJson('/api/v1/auth/logout-all')
            ->assertOk()->assertJsonPath('code', 0);

        $this->assertSame(0, $user->tokens()->count());
        $this->asToken($token2)->getJson('/api/v1/me')->assertStatus(401);
        $this->asToken($token3)->getJson('/api/v1/me')->assertStatus(401);

        $this->assertTrue(OperationLog::query()->where('action', 'logout')->where('result', 'success')->exists());
        $this->assertTrue(OperationLog::query()->where('action', 'logout_all')->where('result', 'success')->exists());
    }

    public function test_unauthenticated_me_returns_401_envelope_with_request_id(): void
    {
        $this->withHeader('X-Request-Id', 'unauth-trace-1')->getJson('/api/v1/me')
            ->assertStatus(401)
            ->assertHeader('X-Request-Id', 'unauth-trace-1')
            ->assertJson([
                'code' => 'UNAUTHENTICATED',
                'message' => 'Unauthenticated.',
                'request_id' => 'unauth-trace-1',
            ])
            ->assertJsonMissingPath('data');

        $this->flushHeaders();
        $this->asToken('999|not-a-real-token')->getJson('/api/v1/me')
            ->assertStatus(401)
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_login_validation_errors_use_error_envelope(): void
    {
        $this->postJson('/api/v1/auth/login', ['username' => 'alice'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonStructure([
                'code',
                'message',
                'errors' => ['password'],
                'request_id',
            ]);
    }

    public function test_token_expires_after_configured_eight_hours(): void
    {
        Carbon::setTestNow('2026-12-26 08:00:00');
        $tenant = $this->makeTenant();
        $this->makeUser($tenant);
        $token = $this->loginToken('acme', 'alice', self::INITIAL);

        Carbon::setTestNow('2026-12-26 15:59:00');
        $this->asToken($token)->getJson('/api/v1/me')->assertOk();

        Carbon::setTestNow('2026-12-26 16:00:01');
        $this->asToken($token)->getJson('/api/v1/me')
            ->assertStatus(401)
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_frozen_tenant_still_allows_auth_routes_and_reads(): void
    {
        $tenant = $this->makeTenant();
        $this->makeUser($tenant);
        $token = $this->loginToken('acme', 'alice', self::INITIAL);

        $tenant->update(['status' => 'frozen']);

        $this->asToken($token)->putJson('/api/v1/me/password', ['old_password' => self::INITIAL, 'new_password' => 'ChangedPass1!'])
            ->assertStatus(423)->assertJsonPath('code', 'TENANT_FROZEN');

        $this->asToken($token)->getJson('/api/v1/me')->assertOk();
        $this->asToken($token)->postJson('/api/v1/auth/logout')->assertOk();
    }

    private function makeTenant(string $code = 'acme', string $status = 'active'): SysTenant
    {
        return SysTenant::create([
            'tenant_code' => $code,
            'name' => ucfirst($code),
            'status' => $status,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeUser(SysTenant $tenant, array $overrides = []): SysUser
    {
        return SysUser::create(array_merge([
            'tenant_id' => $tenant->id,
            'username' => 'alice',
            'name' => 'Alice',
            'password_hash' => Hash::make(self::INITIAL),
            'must_change_password' => true,
            'status' => 'active',
        ], $overrides));
    }

    private function loginToken(string $tenantCode, string $username, string $password): string
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $response = $this->postJson('/api/v1/auth/login', [
            'tenant_code' => $tenantCode,
            'username' => $username,
            'password' => $password,
        ]);
        $response->assertOk();

        $token = $response->json('data.token');
        $this->assertIsString($token);

        $this->flushHeaders();

        return $token;
    }

    /**
     * @return TestResponse<Response>
     */
    private function putPassword(string $token, string $old, string $new): TestResponse
    {
        return $this->asToken($token)->putJson('/api/v1/me/password', [
            'old_password' => $old,
            'new_password' => $new,
        ]);
    }

    /**
     * Break the guard's per-request user cache between simulated requests.
     */
    private function asToken(string $token): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }
}
