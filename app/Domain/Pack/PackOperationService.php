<?php

namespace App\Domain\Pack;

use App\Domain\Tenancy\TenantAccess;
use App\Models\PackOperationRecord;
use App\Models\SysUser;

/**
 * INIT6 pack operation progress read model with cross-tenant isolation and
 * path redaction for step logs, errors, preview reports and rollback info.
 */
final class PackOperationService
{
    public function __construct(private readonly PathRedactor $paths) {}

    /**
     * @throws PackInstallException
     */
    public function findVisible(int $operationId, SysUser $user): PackOperationRecord
    {
        $record = $operationId > 0 ? PackOperationRecord::query()->find($operationId) : null;

        if (! $record instanceof PackOperationRecord) {
            throw new PackInstallException(
                PackInstallException::PACK_NOT_FOUND,
                "Pack operation [{$operationId}] was not found.",
                404,
            );
        }

        if (! TenantAccess::isPlatformAdmin($user) && (int) $record->tenant_id !== (int) $user->tenant_id) {
            throw new PackInstallException(
                PackInstallException::PACK_NOT_FOUND,
                "Pack operation [{$operationId}] was not found.",
                404,
            );
        }

        return $record;
    }

    /**
     * @return array<string, mixed>
     */
    public function serialize(PackOperationRecord $record): array
    {
        $log = $this->paths->redact(is_array($record->migration_log) ? $record->migration_log : []);
        $report = $record->preview_report === null ? null : $this->paths->redact($record->preview_report);
        $error = $record->error_message === null ? null : (string) $this->paths->redact($record->error_message);
        $rollbackPoint = $record->rollback_point === null ? null : (string) $this->paths->redact($record->rollback_point);
        $rollbackLog = [];

        if (is_array($log)) {
            foreach ($log as $entry) {
                if (! is_array($entry) || ! is_string($entry['step'] ?? null)) {
                    continue;
                }

                if (str_starts_with($entry['step'], 'compensate') || str_starts_with($entry['step'], 'rollback')) {
                    $rollbackLog[] = $entry;
                }
            }
        }

        $rollbackPlan = is_array($report) && is_array($report['rollback_plan'] ?? null)
            ? $report['rollback_plan']
            : [];

        return [
            'id' => $record->id,
            'operation_id' => $record->id,
            'tenant_id' => $record->tenant_id,
            'op_type' => $record->op_type,
            'from_pack_id' => $record->from_pack_id,
            'from_version' => $record->from_version,
            'to_pack_id' => $record->to_pack_id,
            'to_version' => $record->to_version,
            'status' => $record->status,
            'steps' => $log,
            'step_log' => $log,
            'migration_log' => $log,
            'preview_report' => $report,
            'rollback_plan' => $rollbackPlan,
            'rollbacks' => $rollbackPlan,
            'rollback_log' => $rollbackLog,
            'error_message' => $error,
            'error' => $error,
            'rollback_point' => $rollbackPoint,
            'requested_by' => $record->requested_by,
            'executed_by' => $record->executed_by,
            'approval_id' => $record->approval_id,
            'idempotency_key' => $record->idempotency_key,
            'started_at' => $record->started_at?->toIso8601String(),
            'finished_at' => $record->finished_at?->toIso8601String(),
            'created_at' => $record->created_at->toIso8601String(),
            'updated_at' => $record->updated_at->toIso8601String(),
        ];
    }
}
