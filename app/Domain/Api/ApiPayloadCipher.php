<?php

namespace App\Domain\Api;

use Erikwang2013\Encryption\EncryptionManager;
use Erikwang2013\Encryption\EncryptionManagerFactory;
use Erikwang2013\Encryption\Exception\EncryptionException;

/**
 * Encrypts and decrypts API payloads with the configured symmetric cipher.
 *
 * Ciphertext is the raw library blob base64-encoded for transport. The 32-byte
 * master key is accepted as "base64:"-prefixed base64, 64-char hex, plain
 * base64, or a raw 32-byte string; anything else is a configuration error.
 */
final class ApiPayloadCipher
{
    private const CIPHERS = ['aes-256-gcm', 'aes-256-cbc-hmac', 'sm4-cbc', 'zuc-128'];

    private const SODIUM_CIPHER = 'sodium-xchacha20';

    private function __construct(
        private readonly EncryptionManager $manager,
        private readonly string $cipher,
    ) {}

    public static function fromConfig(): self
    {
        $config = config('api_security.encryption');
        $key = self::parseKey(is_array($config) ? ($config['key'] ?? '') : '');
        $cipher = is_array($config) && is_string($config['cipher'] ?? null)
            ? strtolower(trim($config['cipher']))
            : 'aes-256-gcm';

        $supported = self::CIPHERS;
        if (extension_loaded('sodium')) {
            $supported[] = self::SODIUM_CIPHER;
        }
        if (! in_array($cipher, $supported, true)) {
            throw new EncryptionException(sprintf('Unsupported payload cipher "%s".', $cipher));
        }

        return new self(EncryptionManagerFactory::fromMasterKey($key, 'aes-256-gcm'), $cipher);
    }

    public function encrypt(string $plaintext): string
    {
        return base64_encode($this->manager->encrypt($plaintext, $this->cipher));
    }

    public function decrypt(string $payload): string
    {
        $raw = base64_decode(trim($payload), true);
        if ($raw === false) {
            throw new EncryptionException('Payload is not valid base64.');
        }

        return $this->manager->decrypt($raw, $this->cipher);
    }

    private static function parseKey(mixed $configured): string
    {
        $value = is_string($configured) ? trim($configured) : '';
        if ($value === '') {
            throw new EncryptionException('Payload encryption key is not configured.');
        }

        if (str_starts_with($value, 'base64:')) {
            $decoded = base64_decode(substr($value, 7), true);
            if ($decoded === false || strlen($decoded) !== 32) {
                throw new EncryptionException('Payload encryption key must decode to exactly 32 bytes.');
            }

            return $decoded;
        }

        if (strlen($value) === 64 && ctype_xdigit($value)) {
            $decoded = hex2bin($value);
            if ($decoded !== false) {
                return $decoded;
            }
        }

        if (strlen($value) === 32) {
            return $value;
        }

        $decoded = base64_decode($value, true);
        if ($decoded !== false && strlen($decoded) === 32) {
            return $decoded;
        }

        throw new EncryptionException('Payload encryption key must be 32 bytes (base64, hex, or raw).');
    }
}
