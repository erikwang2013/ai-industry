<?php

namespace App\Domain\Archive;

use App\Domain\Audit\OperationLogger;
use App\Domain\Config\ConfigService;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackInstallSupport;
use App\Domain\Pack\PackSnapshotSchemaReader;
use App\Domain\Pack\PackSwitchSupport;
use App\Domain\Pack\PathRedactor;
use App\Domain\Tenancy\SchemaManager;
use App\Models\ApprovalRecord;
use App\Models\Attachment;
use App\Models\DataRequest;
use App\Models\PackOperationRecord;
use App\Models\SysUser;
use App\Models\TenantPackBinding;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Retention scan and archive schema cleanup (P4-BE-33).
 *
 * Cleanup is confirm-only and requires: archive past B14 retention.archive_days
 * (default 180), a completed B16 retention_cleanup data request matching the
 * tenant/archive, at least two distinct human approvers on that request, and
 * a reviewer distinct from all of them. A verified snapshot/export is written
 * before SchemaManager::dropSchema() is called; B5/B16/B6 metadata and B12
 * audit are updated only after the schema has been dropped.
 */
final class ArchiveCleanupService
{
    private const SNAPSHOT_FORMAT = 'ai-industry.archive_cleanup_snapshot.v1';

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    public function __construct(
        private readonly SchemaManager $schemas,
        private readonly ConfigService $configs,
        private readonly PackSnapshotSchemaReader $reader,
        private readonly PackInstallSupport $support,
        private readonly PackSwitchSupport $state,
        private readonly OperationLogger $logger,
        private readonly ArchiveQueryService $archives,
        private readonly PathRedactor $paths,
    ) {}

    /**
     * Read-only retention scan (dry-run). Lists archived bindings with their
     * retention days, expiry, due flag and current state.
     *
     * @return array<string, mixed>
     */
    public function scan(?int $tenantId = null): array
    {
        $tenantIds = [];
        if ($tenantId !== null) {
            $tenantIds = [$tenantId];
        } else {
            $rows = TenantPackBinding::query()
                ->where('binding_status', 'archived')
                ->distinct()
                ->orderBy('tenant_id')
                ->pluck('tenant_id');
            foreach ($rows as $id) {
                if (is_numeric($id)) {
                    $tenantIds[] = (int) $id;
                }
            }
        }

        $archives = [];
        $dueCount = 0;
        $candidateCount = 0;

        foreach ($tenantIds as $id) {
            $listed = $this->archives->listArchives($id)['archives'] ?? [];
            foreach ($listed as $entry) {
                $exists = (bool) ($entry['schema_exists'] ?? false);
                $cleanedAt = $entry['cleaned_at'] ?? null;
                $orphan = (bool) ($entry['orphan'] ?? false);
                $due = ! $orphan && $exists && $cleanedAt === null && (bool) ($entry['due'] ?? false);

                if ($orphan) {
                    $status = 'retained';
                } elseif (! $exists) {
                    $status = $cleanedAt !== null ? 'cleaned' : 'missing';
                } elseif ($cleanedAt !== null) {
                    $status = 'cleaned';
                } elseif ($due) {
                    $status = 'due';
                } else {
                    $status = 'retained';
                }

                $entry['status'] = $status;
                $archives[] = $entry;

                if ($exists && $cleanedAt === null) {
                    $candidateCount++;
                }
                if ($due) {
                    $dueCount++;
                }
            }
        }

        return [
            'dry_run' => true,
            'scanned_at' => now()->toIso8601String(),
            'tenant_id' => $tenantId,
            'retention_default_days' => 180,
            'archive_count' => count($archives),
            'candidate_count' => $candidateCount,
            'due_count' => $dueCount,
            'archives' => $archives,
        ];
    }

    /**
     * Cleanup one archive schema. With $confirm=false returns a preview only.
     *
     * @return array<string, mixed>
     */
    public function cleanupArchive(
        string $archive,
        int $approvalId,
        string $reviewerInput,
        ?int $actorId = null,
        bool $confirm = false,
    ): array {
        $tenantId = ArchiveQueryService::tenantIdFromArchive($archive);
        if ($tenantId === null) {
            throw new PackInstallException(PackInstallException::PACK_ARCHIVE_NOT_FOUND, "Archive [{$archive}] was not found.", 404);
        }

        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->where('schema_name', $archive)
            ->where('binding_status', 'archived')
            ->orderByDesc('id')
            ->first();
        if (! $binding instanceof TenantPackBinding) {
            throw new PackInstallException(PackInstallException::PACK_ARCHIVE_NOT_FOUND, "Archive [{$archive}] was not found.", 404);
        }

        $config = is_array($binding->config_snapshot) ? $binding->config_snapshot : [];
        $cleanup = is_array($config['cleanup'] ?? null) ? $config['cleanup'] : [];
        if (is_string($cleanup['cleaned_at'] ?? null)) {
            throw new PackInstallException(PackInstallException::PACK_ARCHIVE_NOT_FOUND, "Archive [{$archive}] has already been cleaned.", 404);
        }

        if (! $this->schemas->schemaExists($archive)) {
            throw new PackInstallException(PackInstallException::PACK_ARCHIVE_NOT_FOUND, "Archive [{$archive}] schema is missing.", 404);
        }

        $days = $this->retentionDays($binding);
        $expires = $this->expiresAt($binding, $days);
        $due = $expires !== null && now()->utc()->greaterThanOrEqualTo($expires);

        if (! $confirm) {
            return [
                'ok' => true,
                'dry_run' => true,
                'cleaned' => false,
                'archive_id' => $archive,
                'tenant_id' => $tenantId,
                'schema' => $archive,
                'archived_at' => $binding->archived_at?->toIso8601String(),
                'retention_days' => $days,
                'expires_at' => $expires?->toIso8601String(),
                'due' => $due,
                'schema_exists' => true,
                'approval_id' => $approvalId,
                'reviewer' => $reviewerInput,
            ];
        }

        $auditActorId = $actorId !== null && $actorId > 0 ? $actorId : null;

        if (! $due) {
            $this->deny($binding, $archive, 'not_due', $auditActorId, [
                'retention_days' => $days,
                'archived_at' => $binding->archived_at?->toIso8601String(),
                'expires_at' => $expires?->toIso8601String(),
            ]);
            throw new PackInstallException(
                PackInstallException::PACK_ARCHIVE_NOT_DUE,
                "Archive [{$archive}] is not due for cleanup until ".$expires->toIso8601String().'.',
                409,
            );
        }

        $approval = $approvalId > 0 ? DataRequest::query()->find($approvalId) : null;
        $approvalIssue = $this->approvalIssue($approval, $tenantId, $archive);
        if ($approvalIssue !== null || ! $approval instanceof DataRequest) {
            $this->deny($binding, $archive, 'approval_required', $auditActorId, [
                'approval_request_id' => $approvalId,
                'issue' => $approvalIssue ?? 'approval request missing',
            ]);
            throw new PackInstallException(
                PackInstallException::PACK_CLEANUP_APPROVAL_REQUIRED,
                $approvalIssue ?? "Approval request [{$approvalId}] is invalid for archive [{$archive}].",
                409,
            );
        }

        if ($approval->deletion_proof_attachment_id !== null) {
            $proof = Attachment::query()
                ->whereKey((int) $approval->deletion_proof_attachment_id)
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->first();
            if (! $proof instanceof Attachment) {
                $this->deny($binding, $archive, 'invalid_deletion_proof_attachment', $auditActorId, [
                    'approval_request_id' => $approvalId,
                    'attachment_id' => $approval->deletion_proof_attachment_id,
                ]);
                throw new PackInstallException(
                    PackInstallException::PACK_CLEANUP_APPROVAL_REQUIRED,
                    'Deletion proof attachment of the approval request is missing or inactive.',
                    409,
                );
            }
        }

        $reviewer = $this->resolveReviewer($tenantId, $reviewerInput);
        if (! $reviewer instanceof SysUser) {
            $this->deny($binding, $archive, 'invalid_reviewer', $auditActorId, [
                'approval_request_id' => $approvalId,
            ]);
            throw new PackInstallException(
                PackInstallException::PACK_CLEANUP_APPROVAL_REQUIRED,
                'Reviewer must be an active user of the archive tenant.',
                422,
            );
        }

        $humanApprovers = $this->humanApprovers($approval, $tenantId);
        if (count($humanApprovers) < 2) {
            $this->deny($binding, $archive, 'dual_approval_required', $auditActorId, [
                'approval_request_id' => $approvalId,
                'human_approver_ids' => $humanApprovers,
            ]);
            throw new PackInstallException(
                PackInstallException::PACK_CLEANUP_DUAL_REVIEW_REQUIRED,
                'Archive cleanup requires dual approval by at least two distinct people on the retention_cleanup request.',
                409,
            );
        }

        if (in_array((int) $reviewer->id, $humanApprovers, true)) {
            $this->deny($binding, $archive, 'reviewer_not_distinct', $auditActorId, [
                'approval_request_id' => $approvalId,
                'reviewer_id' => (int) $reviewer->id,
                'human_approver_ids' => $humanApprovers,
            ]);
            throw new PackInstallException(
                PackInstallException::PACK_CLEANUP_DUAL_REVIEW_REQUIRED,
                'Cleanup reviewer must be a different person from the requester/approvers.',
                409,
            );
        }

        // Snapshot/export before any deletion; checksum is verified by readback.
        $snapshot = $this->writeSnapshot($binding, $approval, $reviewer, $reviewerInput, $humanApprovers, $days, $expires, $auditActorId);
        $path = $snapshot['path'];
        $checksum = $snapshot['checksum'];
        $size = $snapshot['size_bytes'];
        $tablesRemoved = $snapshot['tables'];
        $rowsSnapshotted = $snapshot['rows'];

        try {
            $this->schemas->dropSchema($archive, true);
        } catch (Throwable $error) {
            $this->fail($binding, $archive, 'drop_failed', $auditActorId, [
                'approval_request_id' => $approvalId,
                'snapshot_checksum' => $checksum,
                'error' => $this->safeError($error),
            ]);
            throw new PackInstallException(
                PackInstallException::PACK_CLEANUP_FAILED,
                "Archive schema [{$archive}] could not be dropped; no metadata was changed.",
                500,
            );
        }

        $deletedAt = now();
        try {
            $this->recordCleanup($binding, $approval, $reviewer, $actorId, $path, $checksum, $size, $tablesRemoved, $rowsSnapshotted, $deletedAt);
        } catch (Throwable $error) {
            $this->fail($binding, $archive, 'metadata_update_failed', $auditActorId, [
                'approval_request_id' => $approvalId,
                'snapshot_checksum' => $checksum,
                'error' => $this->safeError($error),
            ]);
            throw new PackInstallException(
                PackInstallException::PACK_CLEANUP_FAILED,
                'Archive schema was dropped but cleanup metadata update failed.',
                500,
            );
        }

        $this->logger->log(
            action: 'archive.cleanup',
            objectType: 'archive',
            objectId: $archive,
            before: ['tenant_id' => $tenantId, 'archive_schema' => $archive, 'schema_exists' => true],
            after: [
                'tenant_id' => $tenantId,
                'archive_schema' => $archive,
                'binding_id' => $binding->id,
                'pack_id' => $binding->pack_id,
                'pack_version' => $binding->pack_version,
                'approval_request_id' => $approvalId,
                'approval_subject_ref' => $approval->subject_ref,
                'reviewer_id' => (int) $reviewer->id,
                'reviewer_username' => $reviewer->username,
                'human_approver_ids' => $humanApprovers,
                'snapshot_path' => $path,
                'snapshot_checksum' => $checksum,
                'snapshot_size_bytes' => $size,
                'tables_removed' => $tablesRemoved,
                'rows_snapshotted' => $rowsSnapshotted,
                'deletion_proof' => 'verified_snapshot_and_schema_dropped',
                'deleted_at' => $deletedAt->toIso8601String(),
                'status' => 'cleaned',
            ],
            overrides: $this->overrides($binding, $auditActorId ?? (int) $reviewer->id),
        );

        return [
            'ok' => true,
            'dry_run' => false,
            'cleaned' => true,
            'archive_id' => $archive,
            'tenant_id' => $tenantId,
            'schema' => $archive,
            'deleted_at' => $deletedAt->toIso8601String(),
            'tables_removed' => $tablesRemoved,
            'rows_snapshotted' => $rowsSnapshotted,
            'snapshot' => [
                'format' => self::SNAPSHOT_FORMAT,
                'path' => $path,
                'checksum' => $checksum,
                'size_bytes' => $size,
            ],
            'approval_request_id' => $approvalId,
            'approval_subject_ref' => $approval->subject_ref,
            'reviewer' => ['id' => (int) $reviewer->id, 'username' => $reviewer->username],
            'human_approver_ids' => $humanApprovers,
        ];
    }

    private function approvalIssue(?DataRequest $approval, int $tenantId, string $archive): ?string
    {
        if (! $approval instanceof DataRequest) {
            return 'Approval data request was not found.';
        }
        if ((int) $approval->tenant_id !== $tenantId) {
            return 'Approval data request belongs to another tenant.';
        }
        if ($approval->request_type !== 'retention_cleanup') {
            return 'Approval data request must have request_type retention_cleanup.';
        }
        if ($approval->status !== 'completed') {
            return 'Approval data request must be completed.';
        }
        $allowed = [$archive, 'retention:archive:'.$archive, 'archive:'.$archive];
        if (! in_array(trim($approval->subject_ref), $allowed, true)) {
            return 'Approval data request subject_ref does not match the archive.';
        }

        return null;
    }

    private function resolveReviewer(int $tenantId, string $reviewerInput): ?SysUser
    {
        $value = trim($reviewerInput);
        if ($value === '') {
            return null;
        }

        $query = SysUser::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'active');

        if (ctype_digit($value)) {
            $query->where('id', (int) $value);
        } else {
            $query->where('username', $value);
        }

        $user = $query->first();

        return $user instanceof SysUser ? $user : null;
    }

    /**
     * Distinct existing tenant users appearing as human actors/approvers on the
     * B16 request (applicant, approver_id, human steps, B11 approvals).
     *
     * @return list<int>
     */
    private function humanApprovers(DataRequest $request, int $tenantId): array
    {
        $ids = [];
        if (is_int($request->approver_id) && $request->approver_id > 0) {
            $ids[$request->approver_id] = true;
        }

        $applicant = trim($request->applicant);
        if ($applicant !== '') {
            if (ctype_digit($applicant)) {
                $ids[(int) $applicant] = true;
            } else {
                $user = SysUser::query()
                    ->where('tenant_id', $tenantId)
                    ->where('username', $applicant)
                    ->first();
                if ($user instanceof SysUser) {
                    $ids[(int) $user->id] = true;
                }
            }
        }

        foreach ($request->steps as $step) {
            if (is_array($step) && ($step['actor_type'] ?? null) === 'human'
                && is_numeric($step['actor_id'] ?? null) && (int) $step['actor_id'] > 0) {
                $ids[(int) $step['actor_id']] = true;
            }
        }

        $approvals = ApprovalRecord::query()
            ->where('tenant_id', $tenantId)
            ->where('business_type', 'data_request')
            ->where('business_id', $request->id)
            ->where('action', 'approve')
            ->get();

        foreach ($approvals as $approval) {
            if ((int) $approval->approver_id > 0) {
                $ids[(int) $approval->approver_id] = true;
            }
        }

        if ($ids === []) {
            return [];
        }

        $existing = SysUser::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', array_keys($ids))
            ->orderBy('id')
            ->pluck('id');
        $result = [];
        foreach ($existing as $id) {
            if (is_numeric($id)) {
                $result[] = (int) $id;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * @param  list<int>  $humanApprovers
     * @return array{path: string, checksum: string, size_bytes: int, tables: int, rows: int}
     */
    private function writeSnapshot(
        TenantPackBinding $binding,
        DataRequest $approval,
        SysUser $reviewer,
        string $reviewerInput,
        array $humanApprovers,
        int $days,
        Carbon $expires,
        ?int $auditActorId,
    ): array {
        $tenantId = (int) $binding->tenant_id;
        $archive = (string) $binding->schema_name;

        try {
            // shortcut: archive rows are buffered in memory for the cleanup snapshot; stream if archives outgrow PHP memory.
            $capture = $this->reader->capture($tenantId, $archive, $this->support->adminConnectionName());
            if ($capture['schema_exists'] !== true) {
                throw new RuntimeException('Archive schema disappeared before snapshot.');
            }
            $payload = [
                'format' => self::SNAPSHOT_FORMAT,
                'created_at' => now()->toIso8601String(),
                'tenant_id' => $tenantId,
                'archive_schema' => $archive,
                'binding_id' => $binding->id,
                'pack_id' => $binding->pack_id,
                'pack_version' => $binding->pack_version,
                'archived_at' => $binding->archived_at?->toIso8601String(),
                'retention' => ['days' => $days, 'expires_at' => $expires->toIso8601String()],
                'approval' => [
                    'data_request_id' => $approval->id,
                    'subject_ref' => $approval->subject_ref,
                    'reviewer_id' => (int) $reviewer->id,
                    'reviewer_username' => $reviewer->username,
                    'reviewer_input' => trim($reviewerInput),
                    'human_approver_ids' => $humanApprovers,
                ],
                'schema_exists' => true,
                'tables' => $capture['tables'],
            ];
            $json = json_encode($payload, self::JSON_FLAGS);
            $checksum = hash('sha256', $json);
            $path = 'archives/tenant_'.$tenantId.'/cleanup_'.$archive.'_'.Str::uuid().'.json';
            $disk = Storage::disk('local');
            $disk->put($path, $json);
            $stored = $disk->get($path);
            if (! is_string($stored) || ! hash_equals($checksum, hash('sha256', $stored))) {
                throw new RuntimeException('Cleanup snapshot checksum verification failed.');
            }
        } catch (Throwable $error) {
            $this->fail($binding, $archive, 'snapshot_failed', $auditActorId, [
                'approval_request_id' => $approval->id,
                'error' => $this->safeError($error),
            ]);
            throw new PackInstallException(
                PackInstallException::PACK_CLEANUP_FAILED,
                'Cleanup snapshot/export failed; archive schema was not dropped.',
                500,
            );
        }

        $tables = $capture['tables'];
        $rows = 0;
        foreach ($tables as $def) {
            $rows += count($def['rows']);
        }

        return [
            'path' => $path,
            'checksum' => $checksum,
            'size_bytes' => strlen($json),
            'tables' => count($tables),
            'rows' => $rows,
        ];
    }

    private function recordCleanup(
        TenantPackBinding $binding,
        DataRequest $approval,
        SysUser $reviewer,
        ?int $actorId,
        string $path,
        string $checksum,
        int $size,
        int $tablesRemoved,
        int $rowsSnapshotted,
        Carbon $deletedAt,
    ): void {
        $tenantId = (int) $binding->tenant_id;
        $archive = (string) $binding->schema_name;
        $bindingId = (int) $binding->id;
        $approvalId = (int) $approval->id;
        $reviewerId = (int) $reviewer->id;
        $actor = $actorId !== null && $actorId > 0 ? $actorId : $reviewerId;
        $iso = $deletedAt->toIso8601String();

        DB::transaction(function () use ($archive, $bindingId, $approvalId, $reviewerId, $reviewer, $actor, $path, $checksum, $size, $tablesRemoved, $rowsSnapshotted, $iso): void {
            $lockedBinding = TenantPackBinding::query()->whereKey($bindingId)->lockForUpdate()->first();
            if (! $lockedBinding instanceof TenantPackBinding) {
                throw new RuntimeException('Archive binding disappeared during cleanup.');
            }

            $config = is_array($lockedBinding->config_snapshot) ? $lockedBinding->config_snapshot : [];
            $config['cleanup'] = [
                'cleaned_at' => $iso,
                'approval_id' => $approvalId,
                'reviewer_id' => $reviewerId,
                'reviewer_username' => $reviewer->username,
                'snapshot_path' => $path,
                'snapshot_checksum' => $checksum,
                'snapshot_size_bytes' => $size,
                'tables_removed' => $tablesRemoved,
                'rows_snapshotted' => $rowsSnapshotted,
                'operation_id' => is_int($config['archive_operation_id'] ?? null) ? $config['archive_operation_id'] : null,
            ];
            $lockedBinding->config_snapshot = $config;
            $lockedBinding->save();

            $request = DataRequest::query()->whereKey($approvalId)->lockForUpdate()->first();
            if ($request instanceof DataRequest) {
                $steps = $request->steps;
                $steps[] = [
                    'action' => 'cleanup',
                    'actor_type' => 'human',
                    'actor_id' => $actor,
                    'at' => $iso,
                    'note' => 'Archive schema dropped by retention cleanup',
                    'result' => 'deleted',
                    'status_from' => 'completed',
                    'status_to' => 'completed',
                    'archive_schema' => $archive,
                    'approval_request_id' => $approvalId,
                    'reviewer_id' => $reviewerId,
                    'snapshot_path' => $path,
                    'snapshot_checksum' => $checksum,
                    'tables_removed' => $tablesRemoved,
                ];
                $request->steps = $steps;
                $line = "Archive {$archive} schema dropped at {$iso}; approval_request_id={$approvalId}; reviewer={$reviewer->username} (#{$reviewerId}); snapshot_sha256={$checksum}; tables_removed={$tablesRemoved}; rows_snapshotted={$rowsSnapshotted}.";
                $existing = is_string($request->result) ? trim($request->result) : '';
                $request->result = mb_substr($existing === '' ? $line : $existing."\n".$line, 0, 4000);
                $request->save();
            }

            $operationId = is_int($config['archive_operation_id'] ?? null) ? $config['archive_operation_id'] : null;
            if ($operationId !== null && $operationId > 0) {
                $operation = PackOperationRecord::query()
                    ->whereKey($operationId)
                    ->where('op_type', PackSwitchSupport::OP_TYPE)
                    ->lockForUpdate()
                    ->first();
                if ($operation instanceof PackOperationRecord) {
                    $this->state->appendLog(
                        $operation,
                        'archive_cleanup',
                        'succeeded',
                        'archive='.$archive.' approval='.$approvalId.' snapshot_checksum='.$checksum.' tables_removed='.$tablesRemoved,
                        ['archive_schema' => $archive, 'approval_request_id' => $approvalId, 'snapshot_checksum' => $checksum],
                    );
                    $this->state->patchReport($operation, ['archive_cleanup' => [
                        'cleaned_at' => $iso,
                        'archive_schema' => $archive,
                        'approval_request_id' => $approvalId,
                        'reviewer_id' => $reviewerId,
                        'snapshot_path' => $path,
                        'snapshot_checksum' => $checksum,
                        'tables_removed' => $tablesRemoved,
                    ]]);
                    $operation->save();
                }
            }
        });
    }

    private function retentionDays(TenantPackBinding $binding): int
    {
        $value = $this->configs->get((int) $binding->tenant_id, 'retention.archive_days', $binding->pack_id);

        return is_int($value) && $value > 0 ? $value : 180;
    }

    private function expiresAt(TenantPackBinding $binding, int $days): ?Carbon
    {
        if ($binding->archived_at === null) {
            return null;
        }

        return $binding->archived_at->copy()->utc()->addDays($days);
    }

    private function safeError(Throwable $error): string
    {
        $redacted = $this->paths->redact($error->getMessage());

        return mb_substr(is_string($redacted) ? $redacted : $error::class, 0, 500);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function deny(TenantPackBinding $binding, string $archive, string $reason, ?int $actorId, array $extra = []): void
    {
        $this->logger->denied(
            action: 'archive.cleanup',
            objectType: 'archive',
            reason: $reason,
            objectId: $archive,
            after: [
                'tenant_id' => (int) $binding->tenant_id,
                'archive_schema' => $archive,
                'binding_id' => $binding->id,
                'pack_id' => $binding->pack_id,
                'pack_version' => $binding->pack_version,
            ] + $extra,
            overrides: $this->overrides($binding, $actorId),
        );
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function fail(TenantPackBinding $binding, string $archive, string $reason, ?int $actorId, array $extra = []): void
    {
        try {
            $this->logger->error(
                action: 'archive.cleanup',
                objectType: 'archive',
                reason: $reason,
                objectId: $archive,
                after: [
                    'tenant_id' => (int) $binding->tenant_id,
                    'archive_schema' => $archive,
                    'binding_id' => $binding->id,
                ] + $extra,
                overrides: $this->overrides($binding, $actorId),
            );
        } catch (Throwable) {
            // Best-effort failure audit; never mask the cleanup error.
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function overrides(TenantPackBinding $binding, ?int $actorId): array
    {
        $overrides = [
            'tenant_id' => (int) $binding->tenant_id,
            'pack_id' => $binding->pack_id,
            'pack_version' => $binding->pack_version,
        ];
        if ($actorId !== null && $actorId > 0) {
            $overrides['actor_type'] = 'human';
            $overrides['actor_id'] = $actorId;
        }

        return $overrides;
    }
}
