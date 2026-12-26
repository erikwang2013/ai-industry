<?php

namespace Tests\Feature;

use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SecurityIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->removeSecurityState();
    }

    protected function tearDown(): void
    {
        $this->removeSecurityState();

        parent::tearDown();
    }

    public function test_healthz_includes_security_headers(): void
    {
        $this->getJson('/healthz')
            ->assertOk()
            ->assertHeader('X-Request-Id')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_malicious_login_payload_is_blocked(): void
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'username' => '<script>alert(1)</script>',
            'password' => 'x',
        ]);

        $response->assertStatus(403)
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');

        $this->assertStringContainsString('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertSame(config('security.block_message'), $response->getContent());
    }

    public function test_normal_login_and_me_still_work_with_security_middleware(): void
    {
        $tenant = SysTenant::create([
            'tenant_code' => 'acme',
            'name' => 'Acme',
            'status' => 'active',
        ]);

        SysUser::create([
            'tenant_id' => $tenant->id,
            'username' => 'alice',
            'name' => 'Alice',
            'password_hash' => Hash::make('InitPassw0rd!'),
            'must_change_password' => true,
            'status' => 'active',
        ]);

        $login = $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'acme',
            'username' => 'alice',
            'password' => 'InitPassw0rd!',
        ]);

        $login->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.user.username', 'alice');

        $token = $login->json('data.token');
        $this->assertIsString($token);

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/me')
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.username', 'alice');
    }

    private function removeSecurityState(): void
    {
        foreach (['security.storage.file.path', 'security.log.path'] as $key) {
            $path = config($key);

            if (is_string($path) && $path !== '' && is_file($path)) {
                @unlink($path);
            }
        }
    }
}
