<?php

namespace App\Domain\Record;

use App\Domain\Config\ConfigService;
use App\Models\JobRunState;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;

/**
 * Write-path idempotency on B18 core.job_run_state (design 00 §2.4).
 *
 * Scope is tenant_id + operation + key; the stored idempotency_key is
 * "operation:<operation>:<key>" because the B18 unique index is
 * (tenant_id, idempotency_key). Claiming running, executing business + audit +
 * events, and marking succeeded with response_json happen in one transaction —
 * any failure rolls everything back and leaves no idempotency row so the client
 * can retry the same key. Pre-existing succeeded rows replay, mismatched
 * request hashes return 422, unexpired running rows return 409, failed rows
 * with matching hash retry with retries++, and expired rows are overwritten and
 * re-executed. Default TTL is 24h, configurable via B14
 * threshold.idempotency_ttl_hours.
 */
final class RecordIdempotency
{
    public function __construct(private readonly ConfigService $config) {}

    /**
     * Canonical sha256 request hash (associative keys sorted recursively).
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws RecordValidationException
     */
    public static function hash(array $payload): string
    {
        try {
            $encoded = json_encode(self::canonicalize($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RecordValidationException(['__form' => ['Request payload is not valid JSON.']]);
        }

        return hash('sha256', $encoded);
    }

    /**
     * @param  callable(): array<string, mixed>  $work
     * @return array<string, mixed>
     */
    public function run(int $tenantId, string $operation, ?string $idempotencyKey, string $requestHash, callable $work): array
    {
        if ($idempotencyKey === null || $idempotencyKey === '') {
            return DB::transaction(fn (): array => $work());
        }

        $storageKey = $this->storageKey($operation, $idempotencyKey);
        $expiresAt = now()->addSeconds($this->ttlSeconds($tenantId));

        try {
            return DB::transaction(fn (): array => $this->attempt($tenantId, $operation, $storageKey, $requestHash, $expiresAt, $work));
        } catch (QueryException $exception) {
            if (! $this->isIdempotencyRace($exception)) {
                throw $exception;
            }

            return DB::transaction(fn (): array => $this->attempt($tenantId, $operation, $storageKey, $requestHash, $expiresAt, $work));
        }
    }

    /**
     * Returns the stored response for a completed request without executing
     * work, or null when the key is unused, expired or previously failed.
     *
     * @return array<string, mixed>|null
     */
    public function replay(int $tenantId, string $operation, ?string $idempotencyKey, string $requestHash): ?array
    {
        if ($idempotencyKey === null || $idempotencyKey === '') {
            return null;
        }

        $row = JobRunState::query()
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $this->storageKey($operation, $idempotencyKey))
            ->first();

        if (! $row instanceof JobRunState) {
            return null;
        }

        if ($row->expires_at !== null && ! $row->expires_at->isFuture()) {
            return null;
        }

        $hashMatches = $row->request_hash === null || $row->request_hash === $requestHash;

        if (in_array($row->status, ['pending', 'running', 'skipped'], true)) {
            throw new RecordException('IDEMPOTENCY_IN_PROGRESS', 409, 'A request with this idempotency key is still in progress.');
        }

        if ($row->status === 'failed') {
            if (! $hashMatches) {
                throw new RecordException('IDEMPOTENCY_MISMATCH', 422, 'Idempotency key was already used with a different request.');
            }

            return null;
        }

        if ($row->status !== 'succeeded') {
            throw new RecordException('IDEMPOTENCY_STATE_INVALID', 409, "Unsupported idempotency status [{$row->status}].");
        }

        if (! $hashMatches) {
            throw new RecordException('IDEMPOTENCY_MISMATCH', 422, 'Idempotency key was already used with a different request.');
        }

        $response = $row->response_json;

        if (! is_array($response)) {
            throw new RecordException('IDEMPOTENCY_STATE_INVALID', 409, 'Stored idempotency response is invalid.');
        }

        return $response;
    }

    /**
     * @param  callable(): array<string, mixed>  $work
     * @return array<string, mixed>
     */
    private function attempt(
        int $tenantId,
        string $operation,
        string $storageKey,
        string $requestHash,
        \DateTimeInterface $expiresAt,
        callable $work,
    ): array {
        $now = now();
        $row = JobRunState::query()
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $storageKey)
            ->lockForUpdate()
            ->first();

        if (! $row instanceof JobRunState) {
            $row = JobRunState::create([
                'tenant_id' => $tenantId,
                'job_key' => $operation,
                'run_id' => (string) Str::uuid(),
                'idempotency_key' => $storageKey,
                'request_hash' => $requestHash,
                'response_json' => null,
                'expires_at' => $expiresAt,
                'status' => 'running',
                'retries' => 0,
                'last_run_at' => $now,
                'error' => null,
            ]);
        } else {
            $expired = $row->expires_at !== null && ! $row->expires_at->isFuture();
            $hashMatches = $row->request_hash === null || $row->request_hash === $requestHash;

            if ($expired) {
                $row->forceFill([
                    'job_key' => $operation,
                    'run_id' => (string) Str::uuid(),
                    'request_hash' => $requestHash,
                    'response_json' => null,
                    'expires_at' => $expiresAt,
                    'status' => 'running',
                    'retries' => 0,
                    'last_run_at' => $now,
                    'error' => null,
                ])->save();
            } elseif (in_array($row->status, ['pending', 'running', 'skipped'], true)) {
                throw new RecordException('IDEMPOTENCY_IN_PROGRESS', 409, 'A request with this idempotency key is still in progress.');
            } elseif ($row->status === 'succeeded') {
                if (! $hashMatches) {
                    throw new RecordException('IDEMPOTENCY_MISMATCH', 422, 'Idempotency key was already used with a different request.');
                }

                $response = $row->response_json;

                if (! is_array($response)) {
                    throw new RecordException('IDEMPOTENCY_STATE_INVALID', 409, 'Stored idempotency response is invalid.');
                }

                return $response;
            } elseif ($row->status === 'failed') {
                if (! $hashMatches) {
                    throw new RecordException('IDEMPOTENCY_MISMATCH', 422, 'Idempotency key was already used with a different request.');
                }

                $row->forceFill([
                    'job_key' => $operation,
                    'run_id' => (string) Str::uuid(),
                    'response_json' => null,
                    'expires_at' => $expiresAt,
                    'status' => 'running',
                    'retries' => (int) $row->retries + 1,
                    'last_run_at' => $now,
                    'error' => null,
                ])->save();
            } else {
                throw new RecordException('IDEMPOTENCY_STATE_INVALID', 409, "Unsupported idempotency status [{$row->status}].");
            }
        }

        $result = $work();

        $row->forceFill([
            'status' => 'succeeded',
            'response_json' => $result,
            'expires_at' => $expiresAt,
            'last_run_at' => now(),
            'error' => null,
        ])->save();
        $row->refresh();
        $stored = $row->response_json;

        if (! is_array($stored)) {
            throw new RecordException('IDEMPOTENCY_STATE_INVALID', 409, 'Stored idempotency response is invalid.');
        }

        return $stored;
    }

    private function storageKey(string $operation, string $key): string
    {
        if (trim($key) === '' || strlen($key) > 128 || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
            throw new RecordException(
                'IDEMPOTENCY_KEY_INVALID',
                422,
                'Idempotency key must be non-empty, at most 128 characters and contain no control characters.',
            );
        }

        $storageKey = 'operation:'.$operation.':'.$key;

        if (strlen($storageKey) > 160) {
            throw new RecordException('IDEMPOTENCY_KEY_INVALID', 422, 'Idempotency key is too long.');
        }

        return $storageKey;
    }

    private function ttlSeconds(int $tenantId): int
    {
        $hours = $this->config->get($tenantId, 'threshold.idempotency_ttl_hours', null, 24);

        if (! is_numeric($hours) || (float) $hours <= 0) {
            $hours = 24;
        }

        return max(1, (int) round((float) $hours * 3600));
    }

    private function isIdempotencyRace(QueryException $exception): bool
    {
        $message = $exception->getMessage();
        $unique = (string) $exception->getCode() === '23505'
            || str_contains($message, '23505')
            || str_contains($message, 'duplicate key value violates unique constraint');

        return $unique && (str_contains($message, 'job_run_state') || str_contains($message, 'idempotency_key'));
    }

    private static function canonicalize(mixed $value): mixed
    {
        if ($value instanceof \JsonSerializable) {
            return self::canonicalize($value->jsonSerialize());
        }

        if (is_object($value)) {
            return self::canonicalize(get_object_vars($value));
        }

        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalize($item);
        }

        return $value;
    }
}
