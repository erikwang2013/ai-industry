<?php

namespace Tests\Feature;

use App\Domain\Auth\Rbac\RolePermissionMatcher;
use App\Models\OperationLog;
use App\Models\PackRegistry;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SystemBootstrapTest extends TestCase
{
    use RefreshDatabase;

    public function test_bootstrap_creates_platform_admin_and_publishes_builtin_packs(): void
    {
        $exit = Artisan::call('system:bootstrap', ['--json' => true]);
        $this->assertSame(0, $exit);

        $payload = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($payload['ok']);
        $this->assertSame('platform', $payload['tenant']['tenant_code']);
        $this->assertSame('active', $payload['tenant']['status']);
        $this->assertTrue($payload['tenant']['created']);
        $this->assertSame('admin', $payload['admin']['username']);
        $this->assertTrue($payload['admin']['created']);
        $this->assertIsString($payload['admin']['password']);
        $this->assertNotSame('', $payload['admin']['password']);

        $tenant = SysTenant::query()->where('tenant_code', 'platform')->firstOrFail();
        $user = SysUser::query()->where('tenant_id', $tenant->id)->where('username', 'admin')->firstOrFail();
        $role = SysRole::query()
            ->where('tenant_id', $tenant->id)
            ->where('role_code', RolePermissionMatcher::BASE_PLATFORM_ADMIN)
            ->firstOrFail();

        $this->assertTrue(Hash::check((string) $payload['admin']['password'], $user->password_hash));
        $this->assertTrue($user->must_change_password);
        $this->assertTrue($user->roles()->whereKey($role->id)->exists());

        $this->assertSame(14, PackRegistry::query()->where('status', 'published')->count());
        $packIds = PackRegistry::query()->where('status', 'published')->pluck('pack_id')->all();
        foreach (['TEXT', 'CONS', 'CHGR', 'LIGHT', 'FURN', 'DSGN', 'HW', 'COMP', 'CRAFT', 'TOY', 'PKG', 'MED', 'GARM', 'MOLD'] as $packId) {
            $this->assertContains($packId, $packIds);
        }
        $this->assertSame(14, count($payload['packs']['published']));
        $this->assertSame(14, $payload['packs']['registry_total']);

        $audit = OperationLog::query()->where('action', 'system.bootstrap')->where('tenant_id', $tenant->id)->first();
        $this->assertInstanceOf(OperationLog::class, $audit);
        $this->assertSame('system', $audit->actor_type);
        $this->assertSame((string) $tenant->id, $audit->object_id);
    }

    public function test_bootstrap_is_idempotent_and_password_reset_requires_explicit_option(): void
    {
        $exit = Artisan::call('system:bootstrap', [
            '--no-packs' => true,
            '--admin-password' => 'StrongPass1!',
            '--json' => true,
        ]);
        $this->assertSame(0, $exit);
        $user = SysUser::query()->where('username', 'admin')->firstOrFail();
        $hash = $user->password_hash;
        $this->assertTrue(Hash::check('StrongPass1!', $hash));

        $repeat = Artisan::call('system:bootstrap', ['--no-packs' => true, '--json' => true]);
        $this->assertSame(0, $repeat);
        $payload = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($payload['tenant']['created']);
        $this->assertFalse($payload['admin']['created']);
        $this->assertNull($payload['admin']['password']);
        $this->assertSame(1, SysTenant::query()->where('tenant_code', 'platform')->count());
        $this->assertSame(1, SysUser::query()->where('username', 'admin')->count());
        $this->assertSame(1, SysRole::query()->where('role_code', RolePermissionMatcher::BASE_PLATFORM_ADMIN)->count());
        $this->assertSame(0, PackRegistry::query()->where('status', 'published')->count());
        $this->assertSame($hash, $user->refresh()->password_hash);

        $reset = Artisan::call('system:bootstrap', [
            '--no-packs' => true,
            '--admin-password' => 'AnotherPass2@',
            '--json' => true,
        ]);
        $this->assertSame(0, $reset);
        $resetPayload = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($resetPayload['admin']['password_reset']);
        $this->assertNull($resetPayload['admin']['password']);
        $this->assertTrue(Hash::check('AnotherPass2@', $user->refresh()->password_hash));
    }

    public function test_bootstrapped_platform_admin_can_access_admin_pages_and_rejects_weak_password(): void
    {
        Artisan::call('system:bootstrap', ['--no-packs' => true, '--json' => false]);
        $user = SysUser::query()->where('username', 'admin')->firstOrFail();
        $this->assertTrue(Hash::check(
            $this->extractGeneratedPassword(Artisan::output()),
            $user->password_hash,
        ));

        $this->actingAs($user, 'admin')->get('/admin')->assertRedirect('/admin/account-security');
        $this->actingAs($user, 'admin')->get('/admin/account-security')->assertOk();

        $user->forceFill(['must_change_password' => false])->save();
        $this->actingAs($user, 'admin')->get('/admin')->assertOk();
        $this->actingAs($user, 'admin')->get('/admin/tenant-wizard')->assertOk();
        $this->actingAs($user, 'admin')->get('/admin/packs')->assertOk();

        $weak = Artisan::call('system:bootstrap', [
            '--no-packs' => true,
            '--admin-password' => 'weak',
            '--json' => true,
        ]);
        $this->assertSame(1, $weak);
        $payload = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($payload['ok']);
        $this->assertSame('BOOTSTRAP_PASSWORD_WEAK', $payload['error_code']);
    }

    private function extractGeneratedPassword(string $output): string
    {
        if (preg_match('/Initial admin password \(shown once\): (\S+)/', $output, $matches) === 1) {
            return $matches[1];
        }

        $this->fail('Generated password not found in command output: '.$output);
    }
}
