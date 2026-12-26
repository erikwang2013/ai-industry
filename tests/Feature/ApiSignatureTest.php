<?php

namespace Tests\Feature;

use App\Domain\Api\ApiPayloadCipher;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class ApiSignatureTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = '0123456789abcdef0123456789abcdef';

    private const ENCRYPTION_KEY = '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';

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

    public function test_signature_is_disabled_by_default_and_passes_through(): void
    {
        $this->assertFalse((bool) config('api_security.signature.enabled'));

        [$token] = $this->makeUserAndToken();

        $this->rawCall('GET', '/api/v1/me', '', ['X-Signature' => 'garbage'], $token)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.username', 'alice');
    }

    public function test_enabled_signature_requires_all_headers(): void
    {
        $this->enableSignature();

        $response = $this->rawCall('GET', '/api/v1/me');
        $response->assertStatus(401)
            ->assertHeader('X-Request-Id')
            ->assertJsonPath('code', 'SIGNATURE_MISSING')
            ->assertJsonPath('message', 'Signature headers are required.');
        $this->assertSame(['code', 'message', 'request_id'], array_keys($this->jsonBody($response)));

        foreach (['X-Timestamp', 'X-Nonce', 'X-Signature'] as $missing) {
            $headers = $this->headersFor('GET', '/api/v1/me', '');
            unset($headers[$missing]);

            $this->rawCall('GET', '/api/v1/me', '', $headers)
                ->assertStatus(401)
                ->assertJsonPath('code', 'SIGNATURE_MISSING');
        }
    }

    public function test_misconfigured_secret_fails_closed_with_500(): void
    {
        foreach (['', 'too-short'] as $secret) {
            $this->enableSignature($secret);

            $response = $this->rawCall('GET', '/api/v1/me');
            $response->assertStatus(500)
                ->assertHeader('X-Request-Id')
                ->assertJsonPath('code', 'SIGNATURE_MISCONFIGURED');
            $requestId = $this->jsonBody($response)['request_id'] ?? null;
            $this->assertIsString($requestId);
            $this->assertNotSame('', $requestId);
        }
    }

    public function test_expired_and_future_timestamps_are_rejected(): void
    {
        $this->enableSignature();
        $now = now()->timestamp;

        foreach ([$now - 301, $now + 301] as $timestamp) {
            $this->signedCall('GET', '/api/v1/me', '', [], null, (string) $timestamp)
                ->assertStatus(401)
                ->assertJsonPath('code', 'SIGNATURE_EXPIRED');
        }
    }

    public function test_malformed_signature_headers_are_rejected(): void
    {
        $this->enableSignature();

        $cases = [
            ['timestamp' => 'not-a-number'],
            ['timestamp' => '-1'],
            ['nonce' => 'short'],
            ['nonce' => 'bad nonce!'],
            ['nonce' => str_repeat('a', 65)],
            ['signature' => 'abc'],
            ['signature' => str_repeat('z', 64)],
        ];

        foreach ($cases as $case) {
            $this->signedCall(
                'GET',
                '/api/v1/me',
                '',
                [],
                null,
                $case['timestamp'] ?? null,
                $case['nonce'] ?? null,
                $case['signature'] ?? null,
            )
                ->assertStatus(401)
                ->assertJsonPath('code', 'SIGNATURE_INVALID');
        }
    }

    public function test_uppercase_hex_signature_is_accepted(): void
    {
        $this->enableSignature();
        [$token] = $this->makeUserAndToken();

        $headers = $this->headersFor('GET', '/api/v1/me', '');
        $headers['X-Signature'] = strtoupper($headers['X-Signature']);

        $this->rawCall('GET', '/api/v1/me', '', $headers, $token)
            ->assertOk()
            ->assertJsonPath('code', 0);
    }

    public function test_valid_signature_allows_get_me_including_query_string(): void
    {
        $this->enableSignature();
        [$token] = $this->makeUserAndToken();

        $this->signedCall('GET', '/api/v1/me', '', [], $token)
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.username', 'alice');

        $this->signedCall('GET', '/api/v1/me?foo=bar', '', [], $token)
            ->assertOk()
            ->assertJsonPath('code', 0);
    }

    public function test_valid_signature_allows_login_request(): void
    {
        $this->enableSignature();
        $tenant = $this->makeTenant();
        $this->makeUser($tenant);
        $body = json_encode([
            'tenant_code' => 'acme',
            'username' => 'alice',
            'password' => 'InitPassw0rd!',
        ], JSON_THROW_ON_ERROR);

        $response = $this->signedCall('POST', '/api/v1/auth/login', $body);

        $response->assertOk()
            ->assertJsonPath('code', 0);
        $token = $response->json('data.token');
        $this->assertIsString($token);
        $this->assertNotSame('', $token);
    }

    public function test_tampered_method_path_query_body_and_signature_are_rejected(): void
    {
        $this->enableSignature();
        [$token] = $this->makeUserAndToken();

        // Method tampering: signature computed for GET, sent as POST.
        $methodHeaders = $this->headersFor('GET', '/api/v1/auth/logout', '');
        $this->rawCall('POST', '/api/v1/auth/logout', '', $methodHeaders, $token)
            ->assertStatus(401)
            ->assertJsonPath('code', 'SIGNATURE_INVALID');

        // Query tampering: signature without query, request with query.
        $pathHeaders = $this->headersFor('GET', '/api/v1/me?foo=bar', '');
        $this->rawCall('GET', '/api/v1/me', '', $pathHeaders, $token)
            ->assertStatus(401)
            ->assertJsonPath('code', 'SIGNATURE_INVALID');

        $pathHeaders = $this->headersFor('GET', '/api/v1/me', '');
        $this->rawCall('GET', '/api/v1/me?foo=bar', '', $pathHeaders, $token)
            ->assertStatus(401)
            ->assertJsonPath('code', 'SIGNATURE_INVALID');

        // Body tampering: signature over one body, request carries another.
        $signedBody = json_encode([
            'tenant_code' => 'acme',
            'username' => 'alice',
            'password' => 'WrongPassw0rd!',
        ], JSON_THROW_ON_ERROR);
        $actualBody = json_encode([
            'tenant_code' => 'acme',
            'username' => 'alice',
            'password' => 'InitPassw0rd!',
        ], JSON_THROW_ON_ERROR);
        $bodyHeaders = $this->headersFor('POST', '/api/v1/auth/login', $signedBody);
        $this->rawCall('POST', '/api/v1/auth/login', $actualBody, $bodyHeaders)
            ->assertStatus(401)
            ->assertJsonPath('code', 'SIGNATURE_INVALID');

        // Signature tampering.
        $headers = $this->headersFor('GET', '/api/v1/me', '');
        $signature = $headers['X-Signature'];
        $headers['X-Signature'] = substr($signature, 0, -1).($signature[-1] === '0' ? '1' : '0');
        $this->rawCall('GET', '/api/v1/me', '', $headers, $token)
            ->assertStatus(401)
            ->assertJsonPath('code', 'SIGNATURE_INVALID');
    }

    public function test_replayed_nonce_is_rejected(): void
    {
        $this->enableSignature();
        [$token] = $this->makeUserAndToken();
        $nonce = bin2hex(random_bytes(8));

        $this->rawCall('GET', '/api/v1/me', '', $this->headersFor('GET', '/api/v1/me', '', null, $nonce), $token)
            ->assertOk();

        $this->travel(1)->seconds();
        $response = $this->rawCall('GET', '/api/v1/me', '', $this->headersFor('GET', '/api/v1/me', '', null, $nonce), $token);
        $response->assertStatus(409)
            ->assertHeader('X-Request-Id')
            ->assertJsonPath('code', 'REPLAY_DETECTED')
            ->assertJsonPath('message', 'Request replay detected.');
        $this->assertSame(['code', 'message', 'request_id'], array_keys($this->jsonBody($response)));
    }

    public function test_invalid_signature_does_not_consume_nonce_and_nonce_expires_after_ttl(): void
    {
        $this->enableSignature();
        [$token] = $this->makeUserAndToken();
        $timestamp = (string) now()->timestamp;
        $nonce = 'nonce-'.bin2hex(random_bytes(6));
        $cacheKey = 'api:nonce:'.hash('sha256', $nonce);

        $badHeaders = [
            'X-Timestamp' => $timestamp,
            'X-Nonce' => $nonce,
            'X-Signature' => str_repeat('0', 64),
        ];
        $this->rawCall('GET', '/api/v1/me', '', $badHeaders, $token)
            ->assertStatus(401)
            ->assertJsonPath('code', 'SIGNATURE_INVALID');
        $this->assertFalse(Cache::has($cacheKey));

        $goodHeaders = $this->headersFor('GET', '/api/v1/me', '', $timestamp, $nonce);
        $this->rawCall('GET', '/api/v1/me', '', $goodHeaders, $token)->assertOk();
        $this->assertTrue(Cache::has($cacheKey));

        $this->travel(601)->seconds();
        $this->assertFalse(Cache::has($cacheKey));

        $this->rawCall('GET', '/api/v1/me', '', $this->headersFor('GET', '/api/v1/me', '', null, $nonce), $token)
            ->assertOk();
    }

    public function test_signature_is_verified_over_ciphertext_body_before_encryption(): void
    {
        $this->enableSignature();
        config([
            'api_security.encryption.enabled' => true,
            'api_security.encryption.key' => self::ENCRYPTION_KEY,
            'api_security.encryption.cipher' => 'aes-256-gcm',
        ]);
        $tenant = $this->makeTenant();
        $this->makeUser($tenant);

        $cipher = ApiPayloadCipher::fromConfig();
        $body = $cipher->encrypt(json_encode([
            'tenant_code' => 'acme',
            'username' => 'alice',
            'password' => 'InitPassw0rd!',
        ], JSON_THROW_ON_ERROR));

        $headers = $this->headersFor('POST', '/api/v1/auth/login', $body)
            + ['X-Payload-Encrypted' => '1'];
        $response = $this->rawCall('POST', '/api/v1/auth/login', $body, $headers);

        $response->assertOk();
        $this->assertSame('1', $response->headers->get('X-Payload-Encrypted'));
        $plain = $cipher->decrypt($this->rawContent($response));
        $decoded = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertSame(0, $decoded['code']);
        $this->assertIsString($decoded['data']['token'] ?? null);

        // Tampering with the ciphertext invalidates the signature before decryption runs.
        $tampered = ($body[0] === 'A' ? 'B' : 'A').substr($body, 1);
        $tamperedHeaders = $this->headersFor('POST', '/api/v1/auth/login', $body)
            + ['X-Payload-Encrypted' => '1'];
        $tamperedResponse = $this->rawCall('POST', '/api/v1/auth/login', $tampered, $tamperedHeaders);
        $tamperedResponse->assertStatus(401);
        $this->assertSame('1', $tamperedResponse->headers->get('X-Payload-Encrypted'));
        $tamperedBody = json_decode($cipher->decrypt($this->rawContent($tamperedResponse)), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($tamperedBody);
        $this->assertSame('SIGNATURE_INVALID', $tamperedBody['code']);
    }

    private function enableSignature(string $secret = self::SECRET): void
    {
        config([
            'api_security.signature.enabled' => true,
            'api_security.signature.secret' => $secret,
        ]);
    }

    private function sign(string $method, string $uri, string $body, string $timestamp, string $nonce, string $secret = self::SECRET): string
    {
        $canonical = strtoupper($method)."\n"
            .$uri."\n"
            .$timestamp."\n"
            .$nonce."\n"
            .hash('sha256', $body);

        return hash_hmac('sha256', $canonical, $secret);
    }

    /**
     * @return array<string, string>
     */
    private function headersFor(
        string $method,
        string $uri,
        string $body,
        ?string $timestamp = null,
        ?string $nonce = null,
        ?string $signature = null,
        ?string $secret = null,
    ): array {
        $timestamp ??= (string) now()->timestamp;
        $nonce ??= bin2hex(random_bytes(8));
        $signature ??= $this->sign($method, $uri, $body, $timestamp, $nonce, $secret ?? self::SECRET);

        return [
            'X-Timestamp' => $timestamp,
            'X-Nonce' => $nonce,
            'X-Signature' => $signature,
        ];
    }

    /**
     * @param  array<string, mixed>|string  $body
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function signedCall(
        string $method,
        string $uri,
        array|string $body = '',
        array $headers = [],
        ?string $token = null,
        ?string $timestamp = null,
        ?string $nonce = null,
        ?string $signature = null,
    ): TestResponse {
        $raw = is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR);
        $signatureHeaders = $this->headersFor($method, $uri, $raw, $timestamp, $nonce, $signature);

        return $this->rawCall($method, $uri, $raw, array_merge($signatureHeaders, $headers), $token);
    }

    /**
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function rawCall(string $method, string $uri, string $body = '', array $headers = [], ?string $token = null): TestResponse
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        if ($token !== null) {
            $this->withToken($token);
        }

        $this->withHeaders($headers);
        $server = $this->transformHeadersToServerVars([]);
        $server['CONTENT_TYPE'] = 'application/json';
        $server['HTTP_ACCEPT'] = 'application/json';

        return $this->call($method, $uri, [], [], [], $server, $body);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function jsonBody(TestResponse $response): array
    {
        $body = $response->json();
        $this->assertIsArray($body);

        /** @var array<string, mixed> $body */
        return $body;
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function rawContent(TestResponse $response): string
    {
        $content = $response->getContent();
        $this->assertIsString($content);

        return $content;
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
     * @return array{0: string, 1: SysUser}
     */
    private function makeUserAndToken(): array
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $token = $user->createToken('signature-test')->plainTextToken;

        return [$token, $user];
    }
}
