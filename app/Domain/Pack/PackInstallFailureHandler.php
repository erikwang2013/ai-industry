<?php

namespace App\Domain\Pack;

use App\Domain\Tenancy\SchemaManager;
use App\Models\PackOperationRecord;
use App\Models\TenantPackBinding;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Compensates a failed install after the main transaction has rolled back:
 * drops the tenant schema only if this run created it, removes any residual
 * installing binding, and persists the failed B6 record in a fresh transaction
 * using the same idempotency key.
 */
final class PackInstallFailureHandler
{
    public function __construct(private readonly SchemaManager $schemas) {}

    public function handle(
        int $tenantId,
        string $idempotencyKey,
        PackInstallRun $run,
        Throwable $error,
    ): never {
        $run->fail($error);

        if ($run->schemaCreated && $run->schema !== '') {
            try {
                $this->schemas->dropSchema($run->schema, true);
                $run->log('compensate_schema', 'succeeded', $run->schema);
            } catch (Throwable $cleanupError) {
                $run->log('compensate_schema', 'failed', $cleanupError->getMessage());
            }
        }

        $message = $error->getMessage() !== '' ? $error->getMessage() : $error::class;

        try {
            DB::transaction(function () use ($tenantId, $idempotencyKey, $run, $message): void {
                if ($run->bindingId !== null) {
                    TenantPackBinding::query()
                        ->whereKey($run->bindingId)
                        ->where('binding_status', 'installing')
                        ->delete();
                }

                $existing = PackOperationRecord::query()
                    ->where('tenant_id', $tenantId)->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                $attributes = [
                    'status' => 'failed',
                    'preview_report' => $run->previewReport,
                    'migration_log' => $run->migrationLog,
                    'executed_by' => $run->executedBy,
                    'error_message' => $message,
                    'finished_at' => Carbon::now(),
                ];

                if ($existing !== null) {
                    $existing->fill($attributes);
                    $existing->save();

                    return;
                }

                PackOperationRecord::create($attributes + [
                    'tenant_id' => $tenantId,
                    'op_type' => 'install',
                    'from_pack_id' => null,
                    'from_version' => null,
                    'to_pack_id' => $run->toPackId,
                    'to_version' => $run->toVersion,
                    'approval_id' => null,
                    'requested_by' => $run->requestedBy,
                    'rollback_point' => null,
                    'idempotency_key' => $idempotencyKey,
                    'started_at' => $run->startedAt,
                ]);
            });
        } catch (Throwable $persistError) {
            report($persistError);
        }

        throw new PackInstallException(
            PackInstallException::PACK_INSTALL_FAILED,
            'Pack installation failed: '.$message,
            500,
            [],
            $error,
        );
    }
}
