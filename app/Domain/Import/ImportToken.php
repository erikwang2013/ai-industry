<?php

namespace App\Domain\Import;

use Throwable;

/**
 * HMAC-SHA256 signed short-lived import batch token bound to tenant, actor,
 * entity and raw CSV checksum. Signed payload only; the CSV content lives in
 * cache under the nonce and is re-validated on commit.
 *
 * @phpstan-type ImportClaims array{
 *     v: int,
 *     tid: int,
 *     uid: int,
 *     entity: string,
 *     checksum: string,
 *     exp: int,
 *     nonce: string
 * }
 */
final class ImportToken
{
    private const MAX_TOKEN_LENGTH = 4096;

    /**
     * @return array{token: string, claims: ImportClaims}
     */
    public function issue(int $tenantId, int $userId, string $entity, string $checksum, int $ttlMinutes): array
    {
        $claims = [
            'v' => 1,
            'tid' => $tenantId,
            'uid' => $userId,
            'entity' => $entity,
            'checksum' => $checksum,
            'exp' => now()->addMinutes($ttlMinutes)->getTimestamp(),
            'nonce' => bin2hex(random_bytes(16)),
        ];

        $payload = json_encode($claims, JSON_THROW_ON_ERROR);
        $encoded = $this->base64UrlEncode($payload);

        return ['token' => $encoded.'.'.$this->signature($encoded), 'claims' => $claims];
    }

    /**
     * @return ImportClaims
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

        /** @var ImportClaims $data */
        return $data;
    }

    /**
     * @param  array<mixed>  $data
     */
    private function valid(array $data): bool
    {
        return ($data['v'] ?? null) === 1
            && is_int($data['tid'] ?? null) && $data['tid'] > 0
            && is_int($data['uid'] ?? null) && $data['uid'] > 0
            && is_string($data['entity'] ?? null) && $data['entity'] !== '' && strlen($data['entity']) <= 64
            && is_string($data['checksum'] ?? null) && preg_match('/^[0-9a-f]{64}$/', $data['checksum']) === 1
            && is_int($data['exp'] ?? null) && $data['exp'] > 0
            && is_string($data['nonce'] ?? null) && preg_match('/^[0-9a-f]{32}$/', $data['nonce']) === 1;
    }

    private function invalid(): ImportException
    {
        return new ImportException('IMPORT_TOKEN_INVALID', 422, 'Import batch token is invalid.');
    }

    private function signature(string $encodedPayload): string
    {
        return $this->base64UrlEncode(hash_hmac('sha256', $encodedPayload, $this->key(), true));
    }

    private function key(): string
    {
        $appKey = config('app.key');

        if (! is_string($appKey) || $appKey === '') {
            throw new ImportException('IMPORT_TOKEN_UNAVAILABLE', 500, 'Application key is not configured for import token signing.');
        }

        return hash('sha256', 'import-batch|'.$appKey, true);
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
