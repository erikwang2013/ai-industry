<?php

namespace Tests\Feature;

use App\Filament\Pages\AccountSecurity;
use App\Models\OperationLog;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class PasswordChangeEnforcementTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    public function test_api_blocks_business_routes_until_initial_password_is_changed(): void
    {
        $tenant = $this->makeTenant(['status' => 'active']);
        $user = $this->makeUser($tenant, [
            'username' => 'initial_user',
            'password_hash' => Hash::make('InitPassw0rd!'),
            'must_change_password' => true,
        ]);
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.must_change_password', true);

        $this->withToken($token)->getJson('/api/v1/me/sessions')
            ->assertStatus(403)
            ->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');

        $this->withToken($token)->putJson('/api/v1/me/password', [
            'old_password' => 'InitPassw0rd!',
            'new_password' => 'NewStrongPass1!',
        ])->assertOk();

        $fresh = SysUser::query()->findOrFail($user->id);
        $this->assertFalse($fresh->must_change_password);
        $this->assertTrue(Hash::check('NewStrongPass1!', $fresh->password_hash));

        $this->withToken($token)->getJson('/api/v1/me/sessions')->assertOk();
    }

    public function test_admin_panel_redirects_to_account_security_and_allows_password_change(): void
    {
        $tenant = $this->makeTenant(['status' => 'active']);
        $user = $this->makeUser($tenant, [
            'username' => 'initial_admin',
            'password_hash' => Hash::make('InitPassw0rd!'),
            'must_change_password' => true,
        ]);

        $this->actingAs($user, 'admin')->get('/admin')->assertRedirect('/admin/account-security');
        $this->actingAs($user, 'admin')->get('/admin/account-security')->assertOk();

        Livewire::actingAs($user, 'admin')
            ->test(AccountSecurity::class)
            ->set('currentPassword', 'InitPassw0rd!')
            ->set('newPassword', 'NewStrongPass1!')
            ->set('confirmPassword', 'NewStrongPass1!')
            ->call('changePassword')
            ->assertSet('errorMessage', null);

        $fresh = SysUser::query()->findOrFail($user->id);
        $this->assertFalse($fresh->must_change_password);
        $this->assertTrue(Hash::check('NewStrongPass1!', $fresh->password_hash));

        $this->actingAs($fresh, 'admin')->get('/admin')->assertOk();
    }

    public function test_reset_password_command_generates_password_and_forces_change(): void
    {
        $tenant = $this->makeTenant(['tenant_code' => 'reset_tenant', 'status' => 'active']);
        $user = $this->makeUser($tenant, [
            'username' => 'reset_user',
            'password_hash' => Hash::make('OldPassw0rd!'),
            'must_change_password' => false,
        ]);

        $exit = Artisan::call('user:reset-password', [
            '--tenant' => 'reset_tenant',
            '--username' => 'reset_user',
            '--json' => true,
        ]);
        $this->assertSame(0, $exit);
        $payload = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($payload['ok']);
        $this->assertIsString($payload['password']);
        $fresh = SysUser::query()->findOrFail($user->id);
        $this->assertTrue($fresh->must_change_password);
        $this->assertTrue(Hash::check($payload['password'], $fresh->password_hash));
        $log = OperationLog::query()
            ->where('tenant_id', $tenant->id)
            ->where('action', 'user.password_reset')
            ->first();
        $this->assertNotNull($log);
    }
}
