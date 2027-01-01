<?php

namespace Tests\Feature;

use App\Domain\Auth\V1\MfaService;
use App\Domain\Auth\V1\TotpService;
use App\Filament\Pages\AccountSecurity;
use App\Models\OperationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class SessionSecurityTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    private const PASSWORD = 'StrongPass1!';

    public function test_user_can_list_revoke_and_revoke_other_sessions(): void
    {
        $tenant = $this->makeTenant(['tenant_code' => 'sess_a']);
        $user = $this->makeUser($tenant, [
            'username' => 'sess_user',
            'password_hash' => Hash::make(self::PASSWORD),
            'must_change_password' => false,
        ]);

        $token1 = $this->login('sess_a', 'sess_user');
        $token2 = $this->login('sess_a', 'sess_user');
        $token3 = $this->login('sess_a', 'sess_user');

        $list = $this->asToken($token1)->getJson('/api/v1/me/sessions')
            ->assertOk()
            ->assertJsonPath('code', 0);
        $sessions = $list->json('data.sessions');
        $this->assertIsArray($sessions);
        $this->assertCount(3, $sessions);
        $current = array_values(array_filter($sessions, static fn (array $s): bool => $s['is_current'] === true));
        $this->assertCount(1, $current);
        $currentId = (int) $current[0]['id'];
        $otherTokenId = (int) collect($sessions)->first(fn (array $s): bool => $s['id'] !== $currentId)['id'];

        $this->asToken($token1)->deleteJson('/api/v1/me/sessions/'.$otherTokenId)
            ->assertOk()
            ->assertJsonPath('data.revoked', true);

        $this->asToken($token1)->getJson('/api/v1/me')
            ->assertOk();
        // Revoked token is rejected; find which token was revoked by testing both others.
        $remaining = 0;
        foreach ([$token2, $token3] as $token) {
            $status = $this->asToken($token)->getJson('/api/v1/me')->status();
            if ($status === 200) {
                $remaining++;
            } else {
                $this->assertSame(401, $status);
            }
        }
        $this->assertSame(1, $remaining);

        $this->asToken($token1)->deleteJson('/api/v1/me/sessions/'.$currentId)
            ->assertStatus(422)
            ->assertJsonPath('code', 'SESSION_CURRENT');

        $revoked = $this->asToken($token1)->postJson('/api/v1/me/sessions/revoke-others')
            ->assertOk();
        $this->assertGreaterThanOrEqual(1, (int) $revoked->json('data.revoked_count'));

        $this->asToken($token1)->getJson('/api/v1/me')->assertOk();
        $this->asToken($token2)->getJson('/api/v1/me')->assertStatus(401);
        $this->asToken($token3)->getJson('/api/v1/me')->assertStatus(401);
        $this->assertSame(1, $user->tokens()->count());

        $this->assertTrue(OperationLog::query()->where('action', 'session.revoke')->where('result', 'success')->exists());
        $this->assertTrue(OperationLog::query()->where('action', 'session.revoke_others')->exists());
    }

    public function test_admin_can_reset_user_mfa_and_list_or_revoke_sessions_with_permission(): void
    {
        $tenant = $this->makeTenant(['tenant_code' => 'sec_admin']);
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin', [], ['password_hash' => Hash::make(self::PASSWORD)]);
        [$operator] = $this->makeUserWithRole($tenant, 'operator', [], ['password_hash' => Hash::make(self::PASSWORD)]);
        $target = $this->makeUser($tenant, [
            'username' => 'target_user',
            'password_hash' => Hash::make(self::PASSWORD),
            'must_change_password' => false,
        ]);

        $mfa = $this->app->make(MfaService::class);
        $setup = $mfa->setup($target);
        $base = Carbon::now()->startOfSecond();
        Carbon::setTestNow($base);
        $mfa->enable($target, (new TotpService)->code($setup['secret']));
        Carbon::setTestNow($base->copy()->addSeconds(31));
        $targetToken = $this->login('sec_admin', 'target_user', 'StrongPass1!', (new TotpService)->code($setup['secret']));
        Carbon::setTestNow();
        $adminToken = $this->login('sec_admin', $admin->username);
        $operatorToken = $this->login('sec_admin', $operator->username);

        $this->asToken($operatorToken)->postJson('/api/v1/admin/users/'.$target->id.'/mfa/reset')
            ->assertStatus(403);
        $this->asToken($operatorToken)->getJson('/api/v1/admin/users/'.$target->id.'/sessions')
            ->assertStatus(403);

        $this->asToken($adminToken)->getJson('/api/v1/admin/users/'.$target->id.'/sessions')
            ->assertOk()
            ->assertJsonPath('data.user_id', $target->id)
            ->assertJsonPath('data.sessions.0.name', 'login:api');

        $tokenId = (int) $this->asToken($adminToken)->getJson('/api/v1/admin/users/'.$target->id.'/sessions')
            ->json('data.sessions.0.id');

        $this->asToken($adminToken)->deleteJson('/api/v1/admin/users/'.$target->id.'/sessions/'.$tokenId)
            ->assertOk()
            ->assertJsonPath('data.revoked', true);
        $this->asToken($targetToken)->getJson('/api/v1/me')->assertStatus(401);

        $reset = $this->asToken($adminToken)->postJson('/api/v1/admin/users/'.$target->id.'/mfa/reset')
            ->assertOk()
            ->assertJsonPath('data.user_id', $target->id)
            ->assertJsonPath('data.enabled', false);
        $this->assertFalse((bool) $target->refresh()->mfa_enabled);
        $this->assertNull($target->mfa_secret);
        $this->assertSame(false, $reset->json('data.enabled'));

        $this->login('sec_admin', 'target_user');
        $this->assertTrue(OperationLog::query()
            ->where('action', 'mfa.admin_reset')
            ->where('result', 'success')
            ->where('object_id', (string) $target->id)
            ->exists());
        $this->assertTrue(OperationLog::query()
            ->where('action', 'session.revoke')
            ->where('actor_id', $admin->id)
            ->where('object_id', (string) $target->id)
            ->exists());
    }

    public function test_admin_cannot_reset_target_in_another_tenant(): void
    {
        $tenant = $this->makeTenant(['tenant_code' => 'sec_one']);
        $other = $this->makeTenant(['tenant_code' => 'sec_two']);
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin', [], ['password_hash' => Hash::make(self::PASSWORD)]);
        $target = $this->makeUser($other, ['username' => 'other_user']);
        $adminToken = $this->login('sec_one', $admin->username);

        $this->asToken($adminToken)->postJson('/api/v1/admin/users/'.$target->id.'/mfa/reset')
            ->assertStatus(404)
            ->assertJsonPath('code', 'USER_NOT_FOUND');
    }

    public function test_admin_account_security_page_lists_and_revokes_api_sessions(): void
    {
        $tenant = $this->makeTenant(['tenant_code' => 'sec_page']);
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin', [], ['password_hash' => Hash::make(self::PASSWORD)]);
        $token = $admin->createToken('login:api')->plainTextToken;

        $component = Livewire::actingAs($admin, 'admin')
            ->test(AccountSecurity::class)
            ->assertSee('API 会话')
            ->assertSee('login:api');

        $tokenId = (int) $admin->tokens()->firstOrFail()->id;
        $component->call('revokeSession', $tokenId)
            ->assertSet('notice', 'API 会话已撤销。');

        $this->assertSame(0, $admin->tokens()->count());
        $this->asToken($token)->getJson('/api/v1/me')->assertStatus(401);
    }

    private function login(string $tenantCode, string $username, string $password = self::PASSWORD, ?string $mfaCode = null): string
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $payload = [
            'tenant_code' => $tenantCode,
            'username' => $username,
            'password' => $password,
        ];

        if ($mfaCode !== null) {
            $payload['mfa_code'] = $mfaCode;
        }

        $response = $this->postJson('/api/v1/auth/login', $payload)->assertOk();
        $token = $response->json('data.token');
        $this->assertIsString($token);

        return $token;
    }

    private function asToken(string $token): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }
}
