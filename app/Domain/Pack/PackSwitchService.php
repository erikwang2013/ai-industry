<?php

namespace App\Domain\Pack;

use App\Domain\Audit\OperationLogger;
use App\Domain\Feature\FeatureFlagService;
use App\Models\PackOperationRecord;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\TenantPackBinding;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Facade for the controlled cross-pack switch state machine (SW1-SW10).
 *
 * State: pending -> approved -> running -> succeeded (or failed /
 * rolled_back). SW3 requires both tenant owner and platform admin approval
 * from distinct users neither of whom is the requester. Execution steps live
 * in PackSwitchExecutionService; failure compensation / explicit rollback
 * live in PackSwitchCompensator.
 */
final class PackSwitchService
{
    public function __construct(
        private readonly PackInstallSupport $support,
        private readonly OperationLogger $logger,
        private readonly PackSwitchSupport $state,
        private readonly PackSwitchApprovalService $approvals,
        private readonly PackSwitchImpactService $impactService,
        private readonly PackSwitchMappingService $mappingService,
        private readonly PackSwitchExecutionService $execution,
        private readonly PackSwitchCompensator $compensator,
    ) {}

    /**
     * SW1: create a switch request (idempotent on idempotency_key).
     *
     * @param  array<string, mixed>  $input
     * @return array{record: PackOperationRecord, replayed: bool}
     */
    public function create(int $tenantId, array $input, ?int $actorId = null): array
    {
        app(FeatureFlagService::class)->assertEnabled('pack_switch', $tenantId);

        $packId = $input['target_pack_id'] ?? null;
        if (! is_string($packId) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,31}$/', $packId)) {
            throw new PackInstallException(
                PackInstallException::PACK_NOT_FOUND,
                'target_pack_id must be a valid pack id.',
                422,
            );
        }

        $version = $input['target_version'] ?? $input['version'] ?? null;
        if ($version !== null && (! is_string($version) || trim($version) === '' || strlen($version) > 20)) {
            throw new PackInstallException(
                PackInstallException::PACK_NOT_FOUND,
                'target_version must be a non-empty string of at most 20 characters.',
                422,
            );
        }
        $version = is_string($version) && trim($version) !== '' ? trim($version) : null;

        $reason = $input['reason'] ?? null;
        if ($reason !== null && (! is_string($reason) || strlen($reason) > 500)) {
            throw new PackInstallException(
                PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                'reason must be a string of at most 500 characters.',
                422,
            );
        }
        $reason = is_string($reason) ? trim($reason) : null;

        $mapping = $this->mappingService->validateConfig($input['mapping'] ?? null);

        $key = $input['idempotency_key'] ?? null;
        if (! is_string($key)) {
            throw new PackInstallException(
                PackInstallException::IDEMPOTENCY_KEY_INVALID,
                'idempotency_key is required.',
                422,
            );
        }
        $key = trim($key);
        $this->support->assertIdempotencyKey($key);

        $existing = PackOperationRecord::query()->where('tenant_id', $tenantId)->where('idempotency_key', $key)->first();
        if ($existing instanceof PackOperationRecord) {
            return $this->resolveExisting($existing, $tenantId, $packId, $version);
        }

        $requesterId = $actorId !== null && $actorId > 0 ? $actorId : 0;

        try {
            $result = DB::transaction(function () use ($tenantId, $packId, $version, $reason, $mapping, $key, $requesterId, $actorId): array {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ['pack_switch:'.$tenantId]);

                $existing = PackOperationRecord::query()->where('tenant_id', $tenantId)->where('idempotency_key', $key)->first();
                if ($existing instanceof PackOperationRecord) {
                    return $this->resolveExisting($existing, $tenantId, $packId, $version);
                }

                $tenant = SysTenant::query()->whereKey($tenantId)->lockForUpdate()->first();
                if (! $tenant instanceof SysTenant) {
                    throw new PackInstallException(PackInstallException::PACK_NOT_FOUND, "Tenant [{$tenantId}] was not found.", 404);
                }

                if (! in_array($tenant->status, ['active', 'frozen'], true)) {
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                        "Tenant [{$tenantId}] status [{$tenant->status}] cannot be switched.",
                        409,
                    );
                }

                $binding = TenantPackBinding::query()
                    ->where('tenant_id', $tenantId)
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();
                if (! $binding instanceof TenantPackBinding
                    || ! in_array($binding->binding_status, ['active', 'frozen'], true)) {
                    $status = $binding instanceof TenantPackBinding ? $binding->binding_status : 'missing';
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                        "Tenant [{$tenantId}] has no active/frozen pack binding (status: {$status}).",
                        409,
                    );
                }

                $unfinished = PackOperationRecord::query()
                    ->where('tenant_id', $tenantId)
                    ->where('op_type', PackSwitchSupport::OP_TYPE)
                    ->whereIn('status', ['pending', 'approved', 'running'])
                    ->lockForUpdate()
                    ->first();
                if ($unfinished instanceof PackOperationRecord) {
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                        "Tenant [{$tenantId}] already has unfinished switch operation [{$unfinished->id}] in status [{$unfinished->status}].",
                        409,
                    );
                }

                $targetRow = $this->support->resolvePack($packId, $version);
                $targetManifest = PackManifestHydrator::hydrate($targetRow);
                $conflicts = $this->support->compatibilityConflicts($targetManifest, $targetRow);
                if ($conflicts !== []) {
                    throw new PackInstallException(
                        PackInstallException::PACK_INCOMPATIBLE,
                        'Target pack is not compatible with this platform.',
                        422,
                        $conflicts,
                    );
                }

                if ($targetRow->pack_id === $binding->pack_id) {
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                        'Target pack is the same as the current pack; use the same-pack upgrade flow instead.',
                        422,
                    );
                }

                $record = PackOperationRecord::create([
                    'tenant_id' => $tenantId,
                    'op_type' => PackSwitchSupport::OP_TYPE,
                    'from_pack_id' => $binding->pack_id,
                    'from_version' => $binding->pack_version,
                    'to_pack_id' => $targetRow->pack_id,
                    'to_version' => $targetRow->version,
                    'status' => 'pending',
                    'preview_report' => [
                        'request' => [
                            'reason' => $reason,
                            'mapping' => $mapping,
                            'target_version_requested' => $version,
                            'original_binding_id' => $binding->id,
                            'original_binding_status' => $binding->binding_status,
                            'original_binding_schema' => $binding->schema_name,
                            'original_binding_config_snapshot' => is_array($binding->config_snapshot) ? $binding->config_snapshot : [],
                            'original_tenant_status' => $tenant->status,
                            'requested_at' => now()->toIso8601String(),
                            'requester_id' => $requesterId,
                        ],
                    ],
                    'migration_log' => [[
                        'step' => 'create',
                        'status' => 'succeeded',
                        'at' => now()->toIso8601String(),
                        'detail' => 'from='.$binding->pack_id.'@'.$binding->pack_version.' to='.$targetRow->pack_id.'@'.$targetRow->version,
                    ]],
                    'approval_id' => null,
                    'requested_by' => $requesterId,
                    'executed_by' => null,
                    'rollback_point' => null,
                    'idempotency_key' => $key,
                    'error_message' => null,
                    'started_at' => null,
                    'finished_at' => null,
                ]);

                $this->logger->log(
                    action: 'pack.switch.create',
                    objectType: 'pack_operation_record',
                    objectId: (string) $record->id,
                    after: [
                        'operation_id' => $record->id,
                        'tenant_id' => $tenantId,
                        'from_pack_id' => $binding->pack_id,
                        'from_version' => $binding->pack_version,
                        'to_pack_id' => $targetRow->pack_id,
                        'to_version' => $targetRow->version,
                        'status' => 'pending',
                        'approval_required' => true,
                    ],
                    overrides: $this->state->overrides($tenantId, $targetRow->pack_id, $targetRow->version, $actorId),
                );

                return ['record' => $record->refresh(), 'replayed' => false];
            });
        } catch (QueryException $exception) {
            if (! $this->support->isUniqueViolation($exception)) {
                throw $exception;
            }

            $existing = PackOperationRecord::query()->where('tenant_id', $tenantId)->where('idempotency_key', $key)->first();
            if ($existing instanceof PackOperationRecord) {
                return $this->resolveExisting($existing, $tenantId, $packId, $version);
            }

            throw $exception;
        }

        return $result;
    }

    /**
     * SW2: read-only impact/preview report (audited as pack.switch.preview).
     *
     * @return array<string, mixed>
     */
    public function impact(int $tenantId, int $opId, ?int $actorId): array
    {
        $record = $this->state->findOperation($tenantId, $opId);
        $report = $this->impactService->build($record);

        $this->logger->log(
            action: 'pack.switch.preview',
            objectType: 'pack_operation_record',
            objectId: (string) $record->id,
            after: [
                'operation_id' => $record->id,
                'tenant_id' => $tenantId,
                'from_pack_id' => $record->from_pack_id,
                'to_pack_id' => $record->to_pack_id,
                'compatible' => $report['compatible'] ?? false,
                'conflicts_count' => is_array($report['conflicts'] ?? null) ? count($report['conflicts']) : 0,
                'total_rows' => is_array($report['old_schema'] ?? null) ? ($report['old_schema']['total_rows'] ?? 0) : 0,
                'in_progress_records' => is_array($report['old_schema'] ?? null) ? ($report['old_schema']['in_progress_records'] ?? 0) : 0,
                'mapping_manual_review_count' => is_array($report['mapping'] ?? null) && is_array($report['mapping']['manual_review'] ?? null)
                    ? count($report['mapping']['manual_review'])
                    : 0,
            ],
            overrides: $this->state->overrides($tenantId, $record->to_pack_id, $record->to_version, $actorId),
        );

        return $report;
    }

    /**
     * @return array<string, mixed>
     */
    public function approve(SysUser $user, int $tenantId, int $opId, ?string $comment = null): array
    {
        return $this->approvals->approve($user, $tenantId, $opId, $comment);
    }

    /**
     * @return array<string, mixed>
     */
    public function reject(SysUser $user, int $tenantId, int $opId, ?string $comment = null): array
    {
        return $this->approvals->reject($user, $tenantId, $opId, $comment);
    }

    public function freeze(int $tenantId, int $opId, ?int $actorId): PackOperationRecord
    {
        return $this->execution->freeze($tenantId, $opId, $actorId);
    }

    public function snapshot(int $tenantId, int $opId, ?int $actorId): PackOperationRecord
    {
        return $this->execution->snapshot($tenantId, $opId, $actorId);
    }

    public function archive(int $tenantId, int $opId, ?int $actorId): PackOperationRecord
    {
        return $this->execution->archive($tenantId, $opId, $actorId);
    }

    public function install(int $tenantId, int $opId, ?int $actorId): PackOperationRecord
    {
        return $this->execution->install($tenantId, $opId, $actorId);
    }

    public function activate(int $tenantId, int $opId, ?int $actorId): PackOperationRecord
    {
        return $this->execution->activate($tenantId, $opId, $actorId);
    }

    /**
     * @return array<string, mixed>
     */
    public function mappingPreview(int $tenantId, int $opId, ?int $actorId): array
    {
        $record = $this->state->findOperation($tenantId, $opId);

        return $this->mappingService->preview($record, $actorId);
    }

    /**
     * SW8: record the mapping plan (no business rows mutated; skips are explicit).
     *
     * @param  array<string, mixed>|null  $mapping
     * @return array<string, mixed>
     */
    public function mapping(int $tenantId, int $opId, ?array $mapping, ?int $actorId): array
    {
        $record = $this->state->findOperation($tenantId, $opId);

        return $this->mappingService->record($record, $mapping, $actorId);
    }

    /**
     * Explicit rollback of a succeeded switch (drops new schema, restores archive).
     */
    public function rollback(int $tenantId, int $opId, ?int $actorId): PackOperationRecord
    {
        $record = $this->state->findOperation($tenantId, $opId);

        return $this->compensator->rollback((int) $record->id, $actorId);
    }

    /**
     * @return array{record: PackOperationRecord, replayed: bool}
     */
    private function resolveExisting(PackOperationRecord $existing, int $tenantId, string $packId, ?string $version): array
    {
        $versionMatches = $version === null || $existing->to_version === $version;

        if ($existing->op_type !== PackSwitchSupport::OP_TYPE
            || (int) $existing->tenant_id !== $tenantId
            || $existing->to_pack_id !== $packId
            || ! $versionMatches) {
            throw new PackInstallException(
                PackInstallException::IDEMPOTENCY_CONFLICT,
                "Idempotency key [{$existing->idempotency_key}] is already bound to another operation.",
                409,
            );
        }

        if (in_array($existing->status, ['pending', 'succeeded', 'failed', 'rolled_back'], true)) {
            return ['record' => $existing, 'replayed' => true];
        }

        throw new PackInstallException(
            PackInstallException::IDEMPOTENCY_IN_PROGRESS,
            "Operation [{$existing->id}] with idempotency key [{$existing->idempotency_key}] is still [{$existing->status}].",
            409,
        );
    }
}
