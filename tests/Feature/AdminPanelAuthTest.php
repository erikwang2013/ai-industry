<?php

namespace Tests\Feature;

use App\Filament\Pages\AdminLogin;
use App\Models\OperationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class AdminPanelAuthTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login_page_and_login_page_renders(): void
    {
        $this->get('/')->assertRedirect('/admin');
        $this->get('/admin')->assertRedirect('/admin/login');

        $this->get('/admin/login')
            ->assertOk()
            ->assertSee('租户编码（可选）')
            ->assertSee('wire:model="data.username"', false);
    }

    public function test_admin_can_login_with_tenant_code_and_password(): void
    {
        $tenant = $this->makeTenant(['status' => 'active', 'tenant_code' => 'TENANT1']);
        $user = $this->makeUser($tenant, [
            'username' => 'admin1',
            'password_hash' => Hash::make('StrongPass1!'),
            'status' => 'active',
        ]);

        Livewire::test(AdminLogin::class)
            ->set('data.tenant_code', 'TENANT1')
            ->set('data.username', 'admin1')
            ->set('data.password', 'StrongPass1!')
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect('/admin');

        $this->assertAuthenticatedAs($user, 'admin');
        $this->assertSame(0, $user->refresh()->failed_attempts);
        $this->assertNotNull($user->last_login_at);

        $log = OperationLog::query()->where('action', 'login')->where('result', 'success')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($user->id, $log->actor_id);
        $this->assertSame($tenant->id, $log->tenant_id);
        $this->assertSame('pc', $log->terminal);
    }

    public function test_wrong_password_is_rejected_and_locked_account_cannot_login(): void
    {
        $tenant = $this->makeTenant(['status' => 'active']);
        $user = $this->makeUser($tenant, [
            'username' => 'locked_user',
            'password_hash' => Hash::make('StrongPass1!'),
        ]);

        Livewire::test(AdminLogin::class)
            ->set('data.tenant_code', $tenant->tenant_code)
            ->set('data.username', 'locked_user')
            ->set('data.password', 'wrong-password')
            ->call('authenticate')
            ->assertHasErrors(['data.username']);

        $this->assertGuest('admin');
        $this->assertSame(1, $user->refresh()->failed_attempts);

        $user->forceFill([
            'failed_attempts' => 5,
            'locked_until' => now()->addMinutes(30),
        ])->save();

        Livewire::test(AdminLogin::class)
            ->set('data.tenant_code', $tenant->tenant_code)
            ->set('data.username', 'locked_user')
            ->set('data.password', 'StrongPass1!')
            ->call('authenticate')
            ->assertHasErrors(['data.username']);

        $this->assertGuest('admin');
    }

    public function test_logout_writes_audit_log_and_redirects_to_login(): void
    {
        $tenant = $this->makeTenant(['status' => 'active']);
        $user = $this->makeUser($tenant, ['username' => 'logout_user']);

        $this->actingAs($user, 'admin')
            ->post('/admin/logout')
            ->assertRedirect('/admin/login');

        $this->assertGuest('admin');

        $log = OperationLog::query()->where('action', 'logout')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($user->id, $log->actor_id);
        $this->assertSame($tenant->id, $log->tenant_id);
    }

    public function test_disabled_or_locked_user_cannot_access_panel(): void
    {
        $tenant = $this->makeTenant(['status' => 'active']);
        $disabled = $this->makeUser($tenant, ['status' => 'disabled']);
        $locked = $this->makeUser($tenant, ['locked_until' => now()->addMinutes(10)]);

        $this->actingAs($disabled, 'admin')->get('/admin')->assertForbidden();
        $this->actingAs($locked, 'admin')->get('/admin')->assertForbidden();
    }

    public function test_authenticated_user_can_open_dashboard_and_see_context(): void
    {
        $tenant = $this->makeTenant(['status' => 'active', 'name' => '演示租户']);
        $user = $this->makeUser($tenant, ['username' => 'viewer']);

        $this->actingAs($user, 'admin')
            ->get('/admin')
            ->assertOk()
            ->assertSee('运营看板')
            ->assertSee('演示租户');
    }
}
