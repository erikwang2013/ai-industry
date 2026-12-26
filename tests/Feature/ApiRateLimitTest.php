<?php

namespace Tests\Feature;

use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class ApiRateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_authenticated_api_requests_return_429_envelope_with_headers_and_reset(): void
    {
        config([
            'rate_limit.api.per_minute' => 2,
            'rate_limit.login.per_minute' => 100,
            'rate_limit.login_ip.per_minute' => 100,
        ]);

        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $token = $user->createToken('rate-limit-test')->plainTextToken;

        $this->asToken($token)->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->asToken($token)->getJson('/api/v1/me')->assertOk();

        $limited = $this->asToken($token)->getJson('/api/v1/me');
        $limited->assertStatus(429)
            ->assertHeader('X-Request-Id')
            ->assertJsonPath('code', 'RATE_LIMITED')
            ->assertJsonPath('message', 'Too Many Requests.');

        $body = $limited->json();
        $this->assertIsArray($body);
        $this->assertSame(['code', 'message', 'request_id'], array_keys($body));
        $requestId = $body['request_id'] ?? null;
        $this->assertIsString($requestId);
        $this->assertNotSame('', $requestId);
        $this->assertSame($requestId, $limited->headers->get('X-Request-Id'));

        $this->assertHeaderExists($limited, 'Retry-After');
        $this->assertHeaderExists($limited, 'X-RateLimit-Reset');
        $this->assertSame('2', $limited->headers->get('X-RateLimit-Limit'));
        $this->assertSame('0', $limited->headers->get('X-RateLimit-Remaining'));
        $this->assertGreaterThan(0, (int) $limited->headers->get('Retry-After'));

        $this->travel(61)->seconds();

        $this->asToken($token)->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('code', 0);
    }

    public function test_api_limits_are_bucketed_per_route_and_actor(): void
    {
        config([
            'rate_limit.api.per_minute' => 1,
            'rate_limit.login.per_minute' => 100,
            'rate_limit.login_ip.per_minute' => 100,
        ]);

        $tenant = $this->makeTenant();
        $alice = $this->makeUser($tenant);
        $bob = $this->makeUser($tenant, ['username' => 'bob']);
        $aliceToken = $alice->createToken('rate-limit-test')->plainTextToken;
        $bobToken = $bob->createToken('rate-limit-test')->plainTextToken;

        $this->asToken($aliceToken)->getJson('/api/v1/me')->assertOk();
        $this->asToken($aliceToken)->getJson('/api/v1/me')
            ->assertStatus(429)
            ->assertJsonPath('code', 'RATE_LIMITED');

        // Same actor on a different route uses a fresh bucket.
        $this->asToken($aliceToken)->postJson('/api/v1/auth/logout')
            ->assertOk()
            ->assertJsonPath('code', 0);

        // Same route with a different actor uses a fresh bucket.
        $this->asToken($bobToken)->getJson('/api/v1/me')->assertOk();
    }

    public function test_unauthenticated_requests_are_bucketed_by_ip(): void
    {
        config([
            'rate_limit.api.per_minute' => 2,
            'rate_limit.login.per_minute' => 100,
            'rate_limit.login_ip.per_minute' => 100,
        ]);

        $tenant = $this->makeTenant();
        $this->makeUser($tenant);
        $payload = [
            'tenant_code' => 'acme',
            'username' => 'alice',
            'password' => 'WrongPassw0rd!',
        ];

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);
        $this->postJson('/api/v1/auth/login', $payload)
            ->assertStatus(401)
            ->assertJsonPath('code', 'INVALID_CREDENTIALS');
        $this->postJson('/api/v1/auth/login', $payload)->assertStatus(401);
        $this->postJson('/api/v1/auth/login', $payload)
            ->assertStatus(429)
            ->assertJsonPath('code', 'RATE_LIMITED');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.11']);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', $payload)
            ->assertStatus(401)
            ->assertJsonPath('code', 'INVALID_CREDENTIALS');
    }

    public function test_login_limiter_buckets_by_ip_and_lowercase_username(): void
    {
        config([
            'rate_limit.api.per_minute' => 100,
            'rate_limit.login.per_minute' => 2,
            'rate_limit.login_ip.per_minute' => 100,
        ]);

        $tenant = $this->makeTenant();
        $this->makeUser($tenant);
        $wrong = [
            'tenant_code' => 'acme',
            'username' => 'alice',
            'password' => 'WrongPassw0rd!',
        ];

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);
        $this->postJson('/api/v1/auth/login', $wrong)
            ->assertStatus(401)
            ->assertJsonPath('code', 'INVALID_CREDENTIALS');
        $this->postJson('/api/v1/auth/login', ['username' => 'ALICE'] + $wrong)
            ->assertStatus(401)
            ->assertJsonPath('code', 'INVALID_CREDENTIALS');

        $limited = $this->postJson('/api/v1/auth/login', $wrong);
        $limited->assertStatus(429)
            ->assertJsonPath('code', 'RATE_LIMITED');
        $this->assertHeaderExists($limited, 'Retry-After');

        $this->postJson('/api/v1/auth/login', ['username' => 'bob'] + $wrong)
            ->assertStatus(401)
            ->assertJsonPath('code', 'INVALID_CREDENTIALS');
    }

    public function test_login_ip_limiter_buckets_by_ip_across_usernames(): void
    {
        config([
            'rate_limit.api.per_minute' => 100,
            'rate_limit.login.per_minute' => 100,
            'rate_limit.login_ip.per_minute' => 2,
        ]);

        $this->makeTenant();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9']);
        foreach (['user-one', 'user-two'] as $username) {
            $this->postJson('/api/v1/auth/login', [
                'tenant_code' => 'acme',
                'username' => $username,
                'password' => 'WrongPassw0rd!',
            ])->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');
        }

        $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'acme',
            'username' => 'user-three',
            'password' => 'WrongPassw0rd!',
        ])->assertStatus(429)->assertJsonPath('code', 'RATE_LIMITED');

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10']);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', [
            'tenant_code' => 'acme',
            'username' => 'user-four',
            'password' => 'WrongPassw0rd!',
        ])->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');
    }

    private function makeTenant(string $code = 'acme'): SysTenant
    {
        return SysTenant::create([
            'tenant_code' => $code,
            'name' => ucfirst($code),
            'status' => 'active',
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
            'password_hash' => Hash::make('InitPassw0rd!'),
            'must_change_password' => false,
            'status' => 'active',
        ], $overrides));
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

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertHeaderExists(TestResponse $response, string $header): void
    {
        $this->assertTrue($response->headers->has($header), sprintf('Header [%s] is missing.', $header));
        $this->assertNotSame('', (string) $response->headers->get($header));
    }
}
