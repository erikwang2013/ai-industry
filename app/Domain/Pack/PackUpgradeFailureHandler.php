<?php

namespace App\Domain\Pack;

use App\Domain\Audit\OperationLogger;
use App\Models\PackOperationRecord;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Compensates a failed upgrade after the main transaction has rolled back:
 * restores the pre-upgrade snapshot (schema + metadata), persists a failed B6
 * record retaining rollback_point, appends rollback log entries and throws
 * PACK_UPGRADE_FAILED.
 */
final class PackUpgradeFailureHandler
{
    public function __construct(
        private readonly PackSnapshotService $snapshots,
        private readonly OperationLogger $logger,
    ) {}

    public function handle(
        int $tenantId,
        string $idempotencyKey,
        PackUpgradeRun $run,
        Throwable $error,
    ): never {
        $run->fail($error);
        $message = $error->getMessage() !== '' ? $error->getMessage() : $error::class;

        $record = null;
        try {
            $record = DB::transaction(function () use ($tenantId, $idempotencyKey, $run, $message): PackOperationRecord {
                $existing = PackOperationRecord::query()
                    ->where('tenant_id', $tenantId)->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();
                $attributes = [
                    'tenant_id' => $tenantId,
                    'op_type' => 'upgrade',
                    'from_pack_id' => $run->packId,
                    'from_version' => $run->fromVersion,
                    'to_pack_id' => $run->packId,
                    'to_version' => $run->toVersion,
                    'status' => 'failed',
                    'preview_report' => $run->previewReport,
                    'migration_log' => $run->migrationLog,
                    'executed_by' => $run->executedBy,
                    'rollback_point' => $run->snapshotPath,
                    'error_message' => $message,
                    'finished_at' => Carbon::now(),
                ];
                if ($existing instanceof PackOperationRecord) {
                    $existing->fill($attributes);
                    $existing->save();

                    return $existing;
                }

                return PackOperationRecord::create($attributes + [
                    'approval_id' => null,
                    'requested_by' => $run->requestedBy,
                    'idempotency_key' => $idempotencyKey,
                    'started_at' => $run->startedAt,
                ]);
            });
        } catch (Throwable $persistError) {
            report($persistError);
        }

        if ($record instanceof PackOperationRecord && $run->snapshotPath !== null && $run->snapshotChecksum !== null) {
            try {
                $snapshot = $this->snapshots->recordSnapshot(
                    $tenantId,
                    $record->id,
                    $run->snapshotPath,
                    $run->snapshotChecksum,
                    $run->snapshotSize,
                );
                $restored = $this->snapshots->restore($snapshot, $run->executedBy);
                $run->log(
                    'rollback_snapshot',
                    'succeeded',
                    'snapshot='.$snapshot->id.' rows='.$restored['restored_rows'],
                );
            } catch (Throwable $restoreError) {
                $restoreMessage = $restoreError->getMessage() !== '' ? $restoreError->getMessage() : $restoreError::class;
                $run->log('rollback_snapshot', 'failed', mb_substr($restoreMessage, 0, 1000));
            }

            try {
                $record->migration_log = $run->migrationLog;
                $record->save();
            } catch (Throwable $logError) {
                report($logError);
            }
        }

        try {
            $overrides = [
                'tenant_id' => $tenantId,
                'pack_id' => $run->packId,
                'pack_version' => $run->toVersion,
            ];
            if ($run->executedBy !== null && $run->executedBy > 0) {
                $overrides['actor_type'] = 'human';
                $overrides['actor_id'] = $run->executedBy;
            }
            $this->logger->error(
                action: 'pack.upgrade.failed',
                objectType: 'pack_operation_record',
                reason: mb_substr($message, 0, 255),
                objectId: $record instanceof PackOperationRecord ? (string) $record->id : null,
                after: [
                    'operation_id' => $record?->id,
                    'tenant_id' => $tenantId,
                    'pack_id' => $run->packId,
                    'from_version' => $run->fromVersion,
                    'to_version' => $run->toVersion,
                    'rollback_point' => $run->snapshotPath,
                ],
                overrides: $overrides,
            );
        } catch (Throwable $auditError) {
            report($auditError);
        }

        throw new PackInstallException(
            PackInstallException::PACK_UPGRADE_FAILED,
            'Pack upgrade failed: '.$message,
            500,
            [],
            $error,
        );
    }
}
