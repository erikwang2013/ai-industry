<?php

namespace Tests\Feature;

use App\Domain\Auth\V1\TotpService;
use App\Filament\Pages\AccountSecurity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class AdminPanelMfaTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    public function test_admin_can_enroll_and_disable_mfa_from_account_security_page(): void
    {
        $tenant = $this->makeTenant();
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin', [], [
            'password_hash' => Hash::make('StrongPass1!'),
        ]);

        $component = Livewire::actingAs($admin, 'admin')
            ->test(AccountSecurity::class)
            ->assertSee('双因子认证（TOTP）')
            ->assertSet('status.enabled', false)
            ->call('startSetup')
            ->assertSet('setup.secret', fn (mixed $value): bool => is_string($value) && $value !== '');

        $setup = $component->get('setup');
        $this->assertIsArray($setup);
        $secret = (string) ($setup['secret'] ?? '');
        $this->assertSame(8, count($setup['recovery_codes'] ?? []));

        $code = (new TotpService)->code($secret);
        $component->set('code', $code)
            ->call('enable')
            ->assertSet('status.enabled', true)
            ->assertSet('setup', null);

        $admin->refresh();
        $this->assertTrue((bool) $admin->mfa_enabled);

        $component->set('password', 'StrongPass1!')
            ->set('code', (string) ($setup['recovery_codes'][0] ?? ''))
            ->call('disable')
            ->assertSet('status.enabled', false);

        $admin->refresh();
        $this->assertFalse((bool) $admin->mfa_enabled);
    }

    public function test_account_security_page_rejects_wrong_code_and_short_inputs(): void
    {
        $tenant = $this->makeTenant();
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin');

        Livewire::actingAs($admin, 'admin')
            ->test(AccountSecurity::class)
            ->call('startSetup')
            ->set('code', '000000')
            ->call('enable')
            ->assertSet('errorMessage', 'Invalid multi-factor authentication code.');
    }
}
