<?php

namespace App\Domain\Pack;

use App\Domain\Audit\OperationLogger;
use App\Models\PackRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Publishes a validated pack into core.pack_registry (B4).
 *
 * Rules: validation must pass; same pack_id+version with identical checksum is
 * idempotent (and promotes a draft/validated row); same version with a different
 * checksum is rejected with PACK_CHECKSUM_MISMATCH; deprecated versions cannot
 * be republished. Each state change writes a platform-level (tenant_id=0) B12
 * row on the same transaction.
 */
class PackPublisher
{
    public function __construct(
        private readonly PackManifestValidator $validator,
        private readonly OperationLogger $operationLogger,
    ) {}

    /**
     * @throws PackValidationException
     * @throws PackPublishException
     */
    public function publish(string $path, ?string $expectedVersion = null): PackPublishResult
    {
        $result = $this->validator->validate($path);

        return $this->publishManifest($result->requireManifest(), $expectedVersion);
    }

    /**
     * @throws PackPublishException
     */
    public function publishManifest(PackManifest $manifest, ?string $expectedVersion = null): PackPublishResult
    {
        if ($expectedVersion !== null && $expectedVersion !== '' && $expectedVersion !== $manifest->version) {
            throw new PackPublishException(
                'PACK_VERSION_MISMATCH',
                "Requested version [{$expectedVersion}] does not match manifest version [{$manifest->version}].",
            );
        }

        $attempts = 0;

        while (true) {
            try {
                return DB::transaction(fn (): PackPublishResult => $this->publishLocked($manifest));
            } catch (QueryException $exception) {
                if (! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }

                // Concurrent insert of the same (pack_id, version): retry once against the committed row.
                if (++$attempts >= 2) {
                    throw new PackPublishException('PACK_PUBLISH_FAILED', 'Unable to publish pack after a concurrent update.');
                }
            }
        }
    }

    private function publishLocked(PackManifest $manifest): PackPublishResult
    {
        $existing = PackRegistry::query()
            ->where('pack_id', $manifest->packId)
            ->where('version', $manifest->version)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            if ($existing->manifest_checksum !== $manifest->manifestChecksum) {
                throw new PackPublishException(
                    'PACK_CHECKSUM_MISMATCH',
                    "Pack [{$manifest->packId}] version [{$manifest->version}] is already registered with a different checksum; publish a new version instead.",
                );
            }

            if ($existing->status === 'published') {
                return new PackPublishResult($existing, PackPublishResult::OUTCOME_IDEMPOTENT);
            }

            if ($existing->status === 'deprecated') {
                throw new PackPublishException(
                    'PACK_VERSION_DEPRECATED',
                    "Pack [{$manifest->packId}] version [{$manifest->version}] is deprecated and cannot be republished; publish a new version instead.",
                );
            }

            if ($existing->status !== 'draft' && $existing->status !== 'validated') {
                throw new PackPublishException(
                    'PACK_STATUS_INVALID',
                    "Pack [{$manifest->packId}] version [{$manifest->version}] has status [{$existing->status}] and cannot be published.",
                );
            }

            $before = $this->snapshot($existing);
            $this->fillRow($existing, $manifest);
            $existing->save();
            $this->audit($existing, $before);

            return new PackPublishResult($existing, PackPublishResult::OUTCOME_PUBLISHED);
        }

        $row = new PackRegistry;
        $this->fillRow($row, $manifest);
        $row->save();
        $this->audit($row, null);

        return new PackPublishResult($row, PackPublishResult::OUTCOME_PUBLISHED);
    }

    private function fillRow(PackRegistry $row, PackManifest $manifest): void
    {
        $row->fill([
            'pack_id' => $manifest->packId,
            'version' => $manifest->version,
            'name' => $manifest->name,
            'core_version_range' => $manifest->coreVersionRange,
            'manifest' => $manifest->document(),
            'manifest_checksum' => $manifest->manifestChecksum,
            'signature' => $manifest->signature,
            'status' => 'published',
            'counts' => $manifest->counts,
            'published_at' => $row->published_at ?? now(),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $before
     */
    private function audit(PackRegistry $row, ?array $before): void
    {
        $this->operationLogger->log(
            action: 'publish',
            objectType: 'pack_registry',
            objectId: (string) $row->id,
            before: $before,
            after: $this->snapshot($row),
            overrides: [
                'tenant_id' => 0,
                'pack_id' => $row->pack_id,
                'pack_version' => $row->version,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(PackRegistry $row): array
    {
        return [
            'id' => $row->id,
            'pack_id' => $row->pack_id,
            'version' => $row->version,
            'name' => $row->name,
            'core_version_range' => $row->core_version_range,
            'manifest_checksum' => $row->manifest_checksum,
            'signature' => $row->signature,
            'status' => $row->status,
            'counts' => $row->counts,
            'published_at' => $row->published_at?->toIso8601String(),
        ];
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23505'
            || str_contains($exception->getMessage(), '23505')
            || Str::contains($exception->getMessage(), 'duplicate key value violates unique constraint');
    }
}
