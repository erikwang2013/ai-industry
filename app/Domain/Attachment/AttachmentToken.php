<?php

namespace App\Domain\Attachment;

use Throwable;

/**
 * HMAC-SHA256 signed presign upload token bound to tenant, actor, storage path
 * and business metadata. Tokens are self-contained (no server state), expire
 * within 15 minutes and never carry secrets.
 *
 * @phpstan-type TokenClaims array{
 *     v: int,
 *     tid: int,
 *     bid: int,
 *     uid: int,
 *     biz: string,
 *     fld: string|null,
 *     fn: string,
 *     mime: string,
 *     size: int,
 *     drv: string,
 *     path: string,
 *     sens: string,
 *     exp: int,
 *     nonce: string
 * }
 */
class AttachmentToken
{
    public const TTL_MINUTES = 15;

    private const MAX_TOKEN_LENGTH = 8192;

    /**
     * @param  array<string, mixed>  $claims
     */
    public function issue(array $claims): string
    {
        $payload = json_encode($claims, JSON_THROW_ON_ERROR);
        $encoded = $this->base64UrlEncode($payload);

        return $encoded.'.'.$this->signature($encoded);
    }

    /**
     * @return TokenClaims
     */
    public function parse(string $token): array
    {
        if ($token === '' || strlen($token) > self::MAX_TOKEN_LENGTH) {
            throw $this->invalid();
        }

        $parts = explode('.', $token);

        if (count($parts) !== 2) {
            throw $this->invalid();
        }

        [$encoded, $signature] = $parts;

        if (! hash_equals($this->signature($encoded), $signature)) {
            throw $this->invalid();
        }

        $payload = $this->base64UrlDecode($encoded);

        if ($payload === null) {
            throw $this->invalid();
        }

        try {
            $data = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw $this->invalid();
        }

        if (! is_array($data) || ! $this->valid($data)) {
            throw $this->invalid();
        }

        /** @var TokenClaims $data */
        return $data;
    }

    /**
     * @param  array<mixed>  $data
     */
    private function valid(array $data): bool
    {
        return ($data['v'] ?? null) === 1
            && is_int($data['tid'] ?? null) && $data['tid'] > 0
            && is_int($data['bid'] ?? null) && $data['bid'] >= 0
            && is_int($data['uid'] ?? null) && $data['uid'] > 0
            && is_string($data['biz'] ?? null)
            && (($data['fld'] ?? null) === null || is_string($data['fld']))
            && is_string($data['fn'] ?? null) && $data['fn'] !== ''
            && is_string($data['mime'] ?? null) && $data['mime'] !== ''
            && is_int($data['size'] ?? null) && $data['size'] > 0
            && is_string($data['drv'] ?? null) && $data['drv'] !== ''
            && is_string($data['path'] ?? null) && $data['path'] !== ''
            && is_string($data['sens'] ?? null) && $data['sens'] !== ''
            && is_int($data['exp'] ?? null) && $data['exp'] > 0
            && is_string($data['nonce'] ?? null) && $data['nonce'] !== '';
    }

    private function invalid(): AttachmentException
    {
        return new AttachmentException('ATTACHMENT_TOKEN_INVALID', 422, __('Invalid attachment upload token.'));
    }

    private function signature(string $encodedPayload): string
    {
        return $this->base64UrlEncode(hash_hmac('sha256', $encodedPayload, $this->key(), true));
    }

    private function key(): string
    {
        $appKey = config('app.key');

        if (! is_string($appKey) || $appKey === '') {
            throw new AttachmentException('TOKEN_SIGNING_UNAVAILABLE', 500, __('Application key is not configured; cannot sign upload tokens.'));
        }

        return hash('sha256', 'attachment-presign|'.$appKey, true);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): ?string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            return null;
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return is_string($decoded) ? $decoded : null;
    }
}
