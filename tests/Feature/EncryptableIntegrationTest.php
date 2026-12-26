<?php

namespace Tests\Feature;

use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class EncryptableIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_contact_and_account_fields_round_trip_through_the_encryptable_cast(): void
    {
        $tenant = SysTenant::create([
            'tenant_code' => 'acme',
            'name' => 'Acme',
            'status' => 'active',
            'contact_name' => 'Alice',
            'contact_phone' => '13800138000',
            'contact_email' => 'alice@example.test',
        ]);

        $user = SysUser::create([
            'tenant_id' => $tenant->id,
            'username' => 'alice',
            'name' => 'Alice',
            'mobile' => '13900139000',
            'email' => 'bob@example.test',
            'password_hash' => Hash::make('InitPassw0rd!'),
            'must_change_password' => true,
            'status' => 'active',
        ]);

        $freshTenant = SysTenant::query()->findOrFail($tenant->id);
        $this->assertSame('13800138000', $freshTenant->contact_phone);
        $this->assertSame('alice@example.test', $freshTenant->contact_email);

        $freshUser = SysUser::query()->findOrFail($user->id);
        $this->assertSame('13900139000', $freshUser->mobile);
        $this->assertSame('bob@example.test', $freshUser->email);

        /** @var array{contact_phone: string|null, contact_email: string|null} $rawTenant */
        $rawTenant = (array) DB::table('core.sys_tenant')
            ->where('id', $tenant->id)
            ->first(['contact_phone', 'contact_email']);

        $this->assertIsString($rawTenant['contact_phone']);
        $this->assertIsString($rawTenant['contact_email']);
        $this->assertNotSame('13800138000', $rawTenant['contact_phone']);
        $this->assertNotSame('alice@example.test', $rawTenant['contact_email']);

        /** @var array{mobile: string|null, email: string|null} $rawUser */
        $rawUser = (array) DB::table('core.sys_user')
            ->where('id', $user->id)
            ->first(['mobile', 'email']);

        $this->assertIsString($rawUser['mobile']);
        $this->assertIsString($rawUser['email']);
        $this->assertNotSame('13900139000', $rawUser['mobile']);
        $this->assertNotSame('bob@example.test', $rawUser['email']);
    }

    public function test_null_values_stay_null_in_model_and_database(): void
    {
        $tenant = SysTenant::create([
            'tenant_code' => 'nulls',
            'name' => 'Nulls',
            'status' => 'active',
        ]);

        $user = SysUser::create([
            'tenant_id' => $tenant->id,
            'username' => 'nulls',
            'name' => 'Nulls',
            'password_hash' => Hash::make('InitPassw0rd!'),
            'must_change_password' => true,
            'status' => 'active',
        ]);

        $freshTenant = SysTenant::query()->findOrFail($tenant->id);
        $this->assertNull($freshTenant->contact_phone);
        $this->assertNull($freshTenant->contact_email);

        $freshUser = SysUser::query()->findOrFail($user->id);
        $this->assertNull($freshUser->mobile);
        $this->assertNull($freshUser->email);

        $rawTenant = DB::table('core.sys_tenant')
            ->where('id', $tenant->id)
            ->first(['contact_phone', 'contact_email']);
        $this->assertNull($rawTenant?->contact_phone);
        $this->assertNull($rawTenant?->contact_email);

        $rawUser = DB::table('core.sys_user')
            ->where('id', $user->id)
            ->first(['mobile', 'email']);
        $this->assertNull($rawUser?->mobile);
        $this->assertNull($rawUser?->email);
    }

    public function test_same_plaintext_encrypts_differently_and_longer_values_fit_widened_columns(): void
    {
        $phone = str_repeat('1', 32);
        $email = str_repeat('a', 115).'@example.test';
        $this->assertSame(128, strlen($email));

        $first = SysTenant::create([
            'tenant_code' => 'one',
            'name' => 'One',
            'status' => 'active',
            'contact_phone' => $phone,
            'contact_email' => $email,
        ]);

        $second = SysTenant::create([
            'tenant_code' => 'two',
            'name' => 'Two',
            'status' => 'active',
            'contact_phone' => $phone,
            'contact_email' => $email,
        ]);

        $this->assertSame($phone, SysTenant::query()->findOrFail($first->id)->contact_phone);
        $this->assertSame($email, SysTenant::query()->findOrFail($first->id)->contact_email);
        $this->assertSame($phone, SysTenant::query()->findOrFail($second->id)->contact_phone);
        $this->assertSame($email, SysTenant::query()->findOrFail($second->id)->contact_email);

        $rawFirst = DB::table('core.sys_tenant')->where('id', $first->id)->first(['contact_phone', 'contact_email']);
        $rawSecond = DB::table('core.sys_tenant')->where('id', $second->id)->first(['contact_phone', 'contact_email']);

        $this->assertNotNull($rawFirst);
        $this->assertNotNull($rawSecond);

        $this->assertIsString($rawFirst->contact_phone);
        $this->assertIsString($rawSecond->contact_phone);
        $this->assertNotSame($rawFirst->contact_phone, $rawSecond->contact_phone);

        $this->assertIsString($rawFirst->contact_email);
        $this->assertIsString($rawSecond->contact_email);
        $this->assertNotSame($rawFirst->contact_email, $rawSecond->contact_email);
    }
}
