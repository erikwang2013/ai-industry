<?php

namespace App\Domain\Llm;

use Erikwang2013\Encryption\EncryptionManager;
use Erikwang2013\Encryption\EncryptionManagerFactory;
use Throwable;

/**
 * Encrypts tenant LLM API keys at rest with AES-256-GCM.
 *
 * The 32-byte master key is derived from config('app.key') with a fixed
 * context string; ciphertext is prefixed with "enc:v1:" and base64-encoded so
 * callers can tell stored secrets apart from empty values.
 */
final class LlmSecretCipher
{
    public const PREFIX = 'enc:v1:';

    private const CONTEXT = 'ai-industry:llm-api-key:v1';

    private ?EncryptionManager $manager = null;

    private ?string $managerSource = null;

    public function encrypt(string $plaintext): string
    {
        $blob = $this->manager()->encrypt($plaintext);

        return self::PREFIX.base64_encode($blob);
    }

    /**
     * @throws LlmException when the stored value is malformed or cannot be decrypted
     */
    public function decrypt(string $stored): string
    {
        if (! str_starts_with($stored, self::PREFIX)) {
            throw new LlmException('LLM_CONFIG_INVALID', 'Stored LLM API key is not a recognized ciphertext.', 500);
        }

        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);

        if ($raw === false) {
            throw new LlmException('LLM_CONFIG_INVALID', 'Stored LLM API key is not valid base64.', 500);
        }

        try {
            return $this->manager()->decrypt($raw);
        } catch (Throwable) {
            throw new LlmException('LLM_CONFIG_INVALID', 'Stored LLM API key could not be decrypted.', 500);
        }
    }

    public static function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::PREFIX);
    }

    private function manager(): EncryptionManager
    {
        $appKey = config('app.key');

        if (! is_string($appKey) || trim($appKey) === '') {
            throw new LlmException('LLM_CONFIG_INVALID', 'Application key is not configured for LLM secret encryption.', 500);
        }

        if ($this->manager !== null && $this->managerSource === $appKey) {
            return $this->manager;
        }

        $material = str_starts_with($appKey, 'base64:')
            ? base64_decode(substr($appKey, 7), true)
            : $appKey;

        if ($material === false || $material === '') {
            $material = $appKey;
        }

        try {
            $this->manager = EncryptionManagerFactory::fromMasterKey(
                hash('sha256', self::CONTEXT.'|'.$material, true),
                'aes-256-gcm',
            );
        } catch (Throwable) {
            throw new LlmException('LLM_CONFIG_INVALID', 'Unable to initialize LLM secret encryption.', 500);
        }

        $this->managerSource = $appKey;

        return $this->manager;
    }
}
