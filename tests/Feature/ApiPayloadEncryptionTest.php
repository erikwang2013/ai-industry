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

class ApiPayloadEncryptionTest extends TestCase
{
    use RefreshDatabase;

    private const KEY_HEX = '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';

    private const OTHER_KEY_HEX = 'ffeeddccbbaa99887766554433221100ffeeddccbbaa99887766554433221100';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'rate_limit.api.per_minute' => 1000,
            'rate_limit.login.per_minute' => 1000,
            'rate_limit.login_ip.per_minute' => 1000,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_encryption_is_disabled_by_default_and_ignores_header(): void
    {
        $this->assertFalse((bool) config('api_security.encryption.enabled'));
        $this->assertSame('', config('api_security.encryption.key'));

        $tenant = $this->makeTenant();
        $this->makeUser($tenant);

        $response = $this->rawCall(
            'POST',
            '/api/v1/auth/login',
            json_encode($this->loginPayload(), JSON_THROW_ON_ERROR),
            ['X-Payload-Encrypted' => '1'],
        );

        $response->assertOk()
            ->assertHeaderMissing('X-Payload-Encrypted')
            ->assertJsonPath('code', 0);
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
    }

    public function test_misconfigured_key_or_cipher_returns_plaintext_500(): void
    {
        $cases = [
            ['', 'aes-256-gcm'],
            ['short', 'aes-256-gcm'],
            ['base64:AAAA', 'aes-256-gcm'],
            [str_repeat('x', 40), 'aes-256-gcm'],
            [self::KEY_HEX, 'not-a-cipher'],
            [self::KEY_HEX, ''],
        ];

        foreach ($cases as [$key, $cipher]) {
            $this->enableEncryption(key: $key, cipher: $cipher);

            $response = $this->rawCall('GET', '/api/v1/me', '', ['X-Payload-Encrypted' => '1']);
            $this->assertPlainError($response, 500, 'PAYLOAD_ENCRYPTION_MISCONFIGURED');
        }
    }

    public function test_encrypted_login_roundtrip_preserves_headers_and_returns_token(): void
    {
        $this->enableEncryption();
        $tenant = $this->makeTenant();
        $this->makeUser($tenant);

        $response = $this->encryptedCall('POST', '/api/v1/auth/login', $this->loginPayload());
        $response->assertOk()
            ->assertHeader('X-Request-Id')
            ->assertHeader('X-RateLimit-Limit')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertEncryptedResponse($response);

        $body = $this->decryptJson($response);
        $this->assertSame(0, $body['code']);
        $this->assertSame('ok', $body['message']);
        $this->assertSame($response->headers->get('X-Request-Id'), $body['request_id']);
        $data = $body['data'] ?? null;
        $this->assertIsArray($data);
        $token = $data['token'] ?? null;
        $this->assertIsString($token);
        $this->assertNotSame('', $token);
    }

    public function test_encrypted_get_me_with_bearer_token_and_empty_body(): void
    {
        $this->enableEncryption();
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $token = $user->createToken('encryption-test')->plainTextToken;

        $response = $this->encryptedCall('GET', '/api/v1/me', '', [], $token);

        $response->assertOk();
        $this->assertEncryptedResponse($response);
        $body = $this->decryptJson($response);
        $this->assertSame(0, $body['code']);
        $this->assertSame($response->headers->get('X-Request-Id'), $body['request_id']);
        $data = $body['data'] ?? null;
        $this->assertIsArray($data);
        $this->assertSame('alice', $data['username'] ?? null);
    }

    public function test_encryption_is_opt_in_without_header_and_accepts_true_header(): void
    {
        $this->enableEncryption();
        $tenant = $this->makeTenant();
        $this->makeUser($tenant);

        $plain = $this->rawCall(
            'POST',
            '/api/v1/auth/login',
            json_encode($this->loginPayload(), JSON_THROW_ON_ERROR),
        );
        $plain->assertOk()
            ->assertHeaderMissing('X-Payload-Encrypted')
            ->assertJsonPath('code', 0);
        $token = $plain->json('data.token');
        $this->assertIsString($token);

        $encrypted = $this->encryptedCall('GET', '/api/v1/me', '', ['X-Payload-Encrypted' => 'true'], $token);
        $encrypted->assertOk();
        $this->assertEncryptedResponse($encrypted);
        $this->assertSame(0, $this->decryptJson($encrypted)['code']);
    }

    public function test_encrypted_validation_and_auth_errors_are_encrypted(): void
    {
        $this->enableEncryption();
        $tenant = $this->makeTenant();
        $this->makeUser($tenant);

        $invalid = $this->encryptedCall('POST', '/api/v1/auth/login', ['tenant_code' => 'acme']);
        $invalid->assertStatus(422)->assertHeader('X-Request-Id');
        $this->assertEncryptedResponse($invalid);
        $invalidBody = $this->decryptJson($invalid);
        $this->assertSame('VALIDATION_FAILED', $invalidBody['code']);
        $this->assertSame($invalid->headers->get('X-Request-Id'), $invalidBody['request_id']);
        $errors = $invalidBody['errors'] ?? null;
        $this->assertIsArray($errors);
        $this->assertArrayHasKey('username', $errors);
        $this->assertArrayHasKey('password', $errors);

        $wrong = $this->encryptedCall('POST', '/api/v1/auth/login', $this->loginPayload('WrongPassw0rd!'));
        $wrong->assertStatus(401)->assertHeader('X-Request-Id');
        $this->assertEncryptedResponse($wrong);
        $wrongBody = $this->decryptJson($wrong);
        $this->assertSame('INVALID_CREDENTIALS', $wrongBody['code']);
        $this->assertSame($wrong->headers->get('X-Request-Id'), $wrongBody['request_id']);
    }

    public function test_invalid_encrypted_bodies_return_plaintext_400_errors(): void
    {
        $this->enableEncryption();
        $cipher = ApiPayloadCipher::fromConfig();

        $response = $this->rawCall('POST', '/api/v1/auth/login', 'not-base64!!!', ['X-Payload-Encrypted' => '1']);
        $this->assertPlainError($response, 400, 'PAYLOAD_DECRYPT_FAILED');

        $valid = $cipher->encrypt(json_encode($this->loginPayload(), JSON_THROW_ON_ERROR));
        $middle = intdiv(strlen($valid), 2);
        $tampered = substr($valid, 0, $middle)
            .($valid[$middle] === 'A' ? 'B' : 'A')
            .substr($valid, $middle + 1);
        $response = $this->rawCall('POST', '/api/v1/auth/login', $tampered, ['X-Payload-Encrypted' => '1']);
        $this->assertPlainError($response, 400, 'PAYLOAD_DECRYPT_FAILED');

        $this->enableEncryption(key: self::OTHER_KEY_HEX);
        $wrongKey = ApiPayloadCipher::fromConfig()->encrypt(json_encode($this->loginPayload(), JSON_THROW_ON_ERROR));
        $this->enableEncryption();
        $response = $this->rawCall('POST', '/api/v1/auth/login', $wrongKey, ['X-Payload-Encrypted' => '1']);
        $this->assertPlainError($response, 400, 'PAYLOAD_DECRYPT_FAILED');

        foreach (['not json', '"just a string"', '123', 'null', 'true'] as $plaintext) {
            $body = $cipher->encrypt($plaintext);
            $response = $this->rawCall('POST', '/api/v1/auth/login', $body, ['X-Payload-Encrypted' => '1']);
            $this->assertPlainError($response, 400, 'PAYLOAD_INVALID');
        }
    }

    public function test_force_mode_encrypts_responses_and_requires_encrypted_bodies(): void
    {
        $this->enableEncryption(force: true);
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $token = $user->createToken('encryption-force-test')->plainTextToken;

        $response = $this->rawCall('GET', '/api/v1/me', '', [], $token);
        $response->assertOk();
        $this->assertEncryptedResponse($response);
        $body = $this->decryptJson($response);
        $this->assertSame(0, $body['code']);
        $data = $body['data'] ?? null;
        $this->assertIsArray($data);
        $this->assertSame('alice', $data['username'] ?? null);

        $plaintext = $this->rawCall(
            'POST',
            '/api/v1/auth/login',
            json_encode($this->loginPayload(), JSON_THROW_ON_ERROR),
        );
        $this->assertPlainError($plaintext, 400, 'PAYLOAD_DECRYPT_FAILED');
    }

    public function test_all_supported_ciphers_roundtrip_request_and_response(): void
    {
        $ciphers = ['aes-256-gcm', 'aes-256-cbc-hmac', 'sm4-cbc', 'zuc-128'];
        if (extension_loaded('sodium')) {
            $ciphers[] = 'sodium-xchacha20';
        }

        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);

        foreach ($ciphers as $cipher) {
            $this->enableEncryption(cipher: $cipher);
            $token = $user->createToken('cipher-'.$cipher)->plainTextToken;

            $response = $this->encryptedCall('POST', '/api/v1/auth/logout', ['noop' => true], [], $token);

            $response->assertOk();
            $this->assertEncryptedResponse($response);
            $this->assertSame(0, $this->decryptJson($response)['code'], 'Cipher failed: '.$cipher);
        }
    }

    public function test_supported_key_formats_are_accepted(): void
    {
        $raw = str_repeat("\x01", 32);
        $formats = [
            'base64:'.base64_encode($raw),
            base64_encode($raw),
            bin2hex($raw),
            $raw,
        ];

        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $token = $user->createToken('key-format-test')->plainTextToken;

        foreach ($formats as $key) {
            $this->enableEncryption(key: $key);

            $response = $this->encryptedCall('GET', '/api/v1/me', '', [], $token);

            $response->assertOk();
            $this->assertEncryptedResponse($response);
            $this->assertSame(0, $this->decryptJson($response)['code']);
        }
    }

    public function test_encrypted_rate_limit_429_is_encrypted_with_headers(): void
    {
        $this->enableEncryption();
        config(['rate_limit.api.per_minute' => 1]);

        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $token = $user->createToken('encrypted-rate-limit-test')->plainTextToken;

        $this->encryptedCall('GET', '/api/v1/me', '', [], $token)->assertOk();

        $limited = $this->encryptedCall('GET', '/api/v1/me', '', [], $token);
        $limited->assertStatus(429)
            ->assertHeader('X-Request-Id')
            ->assertHeader('Retry-After')
            ->assertHeader('X-RateLimit-Reset')
            ->assertHeader('X-RateLimit-Limit', '1')
            ->assertHeader('X-RateLimit-Remaining', '0');
        $this->assertEncryptedResponse($limited);

        $body = $this->decryptJson($limited);
        $this->assertSame('RATE_LIMITED', $body['code']);
        $this->assertSame('Too Many Requests.', $body['message']);
        $this->assertSame(['code', 'message', 'request_id'], array_keys($body));
        $this->assertSame($limited->headers->get('X-Request-Id'), $body['request_id']);
        $this->assertGreaterThan(0, (int) $limited->headers->get('Retry-After'));
    }

    private function enableEncryption(string $key = self::KEY_HEX, string $cipher = 'aes-256-gcm', bool $force = false): void
    {
        config([
            'api_security.encryption.enabled' => true,
            'api_security.encryption.force' => $force,
            'api_security.encryption.key' => $key,
            'api_security.encryption.cipher' => $cipher,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function loginPayload(string $password = 'InitPassw0rd!'): array
    {
        return [
            'tenant_code' => 'acme',
            'username' => 'alice',
            'password' => $password,
        ];
    }

    /**
     * @param  array<string, mixed>|string  $payload
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function encryptedCall(
        string $method,
        string $uri,
        array|string $payload = '',
        array $headers = [],
        ?string $token = null,
    ): TestResponse {
        $raw = is_string($payload) ? $payload : json_encode($payload, JSON_THROW_ON_ERROR);
        $body = $raw === '' ? '' : ApiPayloadCipher::fromConfig()->encrypt($raw);

        return $this->rawCall(
            $method,
            $uri,
            $body,
            array_merge(['X-Payload-Encrypted' => '1'], $headers),
            $token,
        );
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
     */
    private function assertEncryptedResponse(TestResponse $response): void
    {
        $response->assertHeader('X-Payload-Encrypted', '1');
        $this->assertSame('text/plain; charset=UTF-8', $response->headers->get('Content-Type'));
        $content = $this->rawContent($response);
        $this->assertNotSame('', $content);
        $this->assertStringNotContainsString('"code"', $content);
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertPlainError(TestResponse $response, int $status, string $code): void
    {
        $response->assertStatus($status)
            ->assertHeaderMissing('X-Payload-Encrypted')
            ->assertHeader('X-Request-Id')
            ->assertJsonPath('code', $code);

        $contentType = (string) $response->headers->get('Content-Type');
        $this->assertStringContainsString('application/json', $contentType);
        $body = $this->jsonBody($response);
        $this->assertSame(['code', 'message', 'request_id'], array_keys($body));
        $this->assertSame($body['request_id'], $response->headers->get('X-Request-Id'));
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function decryptJson(TestResponse $response): array
    {
        $plaintext = ApiPayloadCipher::fromConfig()->decrypt($this->rawContent($response));
        $decoded = json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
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
}
