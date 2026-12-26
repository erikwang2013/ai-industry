<?php

namespace App\Domain\Pack;

use App\Domain\Audit\OperationLogger;
use App\Domain\Tenancy\SchemaManager;
use App\Models\DictionaryItem;
use App\Models\PackInstalledAsset;
use App\Models\PackInstalledDefinition;
use App\Models\PackOperationRecord;
use App\Models\SysConfig;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Failure compensation and explicit rollback for controlled pack switches.
 *
 * A switch archives the old schema as archive_<tenant>_<UTC>, installs the
 * target into tenant_<tenant>, and keeps the old B5 binding archived. On
 * failure (or explicit rollback) the new schema is dropped, target pack
 * metadata is removed, archive_<tenant>_<UTC> is renamed back to
 * tenant_<tenant>, the old binding/tenant state is restored, B6 is marked
 * failed/rolled_back with audit rows.
 */
final class PackSwitchCompensator
{
    public function __construct(
        private readonly SchemaManager $schemas,
        private readonly OperationLogger $logger,
        private readonly PackSwitchSupport $support,
        private readonly PathRedactor $paths,
    ) {}

    /**
     * Compensates a failed switch step after the main transaction rolled back.
     *
     * @param  array<string, mixed>  $extraFlags
     */
    public function compensate(int $recordId, string $failedStep, Throwable $error, ?int $actorId, array $extraFlags = []): PackInstallException
    {
        $packaged = $this->support->failure($error, $failedStep, $this->paths, PackInstallException::PACK_SWITCH_FAILED);
        $record = PackOperationRecord::query()->find($recordId);

        if (! $record instanceof PackOperationRecord) {
            return $packaged;
        }

        $tenantId = (int) $record->tenant_id;
        $tenantSchema = $this->schemas->tenantSchema($tenantId);
        $archiveInfo = $this->support->report($record)['archive'] ?? null;
        $archiveSchema = is_array($archiveInfo) && is_string($archiveInfo['schema'] ?? null) ? $archiveInfo['schema'] : null;
        $archiveExists = $archiveSchema !== null
            && SchemaManager::isArchiveSchema($archiveSchema)
            && $this->schemas->schemaExists($archiveSchema);

        try {
            if ($archiveExists) {
                if (in_array($failedStep, ['install', 'activate'], true) && $this->schemas->schemaExists($tenantSchema)) {
                    $this->schemas->dropSchema($tenantSchema, true);
                }

                if (! $this->schemas->schemaExists($tenantSchema)) {
                    $this->schemas->restoreTenantSchemaFromArchive($tenantId, $archiveSchema);
                }
            }
        } catch (Throwable $restoreError) {
            $restoreFailure = $this->support->failure($restoreError, $failedStep, $this->paths, PackInstallException::PACK_SWITCH_FAILED);
            $this->persistFailure($recordId, $failedStep, $restoreFailure, $actorId, $extraFlags + ['compensation_failed' => true]);

            return $restoreFailure;
        }

        $this->persistFailure($recordId, $failedStep, $packaged, $actorId, $extraFlags + ['compensated' => true]);

        return $packaged;
    }

    /**
     * Explicit rollback of a succeeded switch inside the archive retention
     * window. The active target schema (and any rows written to it after the
     * switch) is dropped; the archived source schema is restored.
     */
    public function rollback(int $recordId, ?int $actorId): PackOperationRecord
    {
        $record = PackOperationRecord::query()->find($recordId);

        if (! $record instanceof PackOperationRecord || $record->op_type !== PackSwitchSupport::OP_TYPE) {
            throw new PackInstallException(PackInstallException::PACK_NOT_FOUND, "Pack switch operation [{$recordId}] was not found.", 404);
        }

        $tenantId = (int) $record->tenant_id;
        $overrides = $this->support->overrides($tenantId, $record->from_pack_id, $record->from_version, $actorId);

        if ($record->status !== 'succeeded') {
            $this->logger->denied(
                action: 'pack.switch.rollback',
                objectType: 'pack_operation_record',
                reason: 'status_'.$record->status,
                objectId: (string) $record->id,
                after: ['operation_id' => $record->id, 'status' => $record->status],
                overrides: $overrides,
            );
            throw new PackInstallException(
                PackInstallException::PACK_ROLLBACK_NOT_ALLOWED,
                "Switch operation [{$record->id}] status [{$record->status}] cannot be rolled back.",
                409,
            );
        }

        $oldBinding = $this->originalBinding($record);
        if (! $oldBinding instanceof TenantPackBinding
            || $oldBinding->binding_status !== 'archived'
            || ! SchemaManager::isArchiveSchema((string) $oldBinding->schema_name)) {
            throw new PackInstallException(
                PackInstallException::PACK_ROLLBACK_NOT_ALLOWED,
                'Archived source binding is not available for rollback.',
                409,
            );
        }

        $archiveSchema = (string) $oldBinding->schema_name;
        if (! $this->schemas->schemaExists($archiveSchema)) {
            throw new PackInstallException(
                PackInstallException::PACK_ARCHIVE_NOT_FOUND,
                'Archive schema is no longer available for rollback.',
                404,
            );
        }

        $tenantSchema = $this->schemas->tenantSchema($tenantId);
        $oldBindingId = (int) $oldBinding->id;

        try {
            if ($this->schemas->schemaExists($tenantSchema)) {
                $this->schemas->dropSchema($tenantSchema, true);
            }
            $this->schemas->restoreTenantSchemaFromArchive($tenantId, $archiveSchema);

            return DB::transaction(function () use ($recordId, $tenantId, $oldBindingId, $archiveSchema, $actorId): PackOperationRecord {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ['pack_switch:'.$tenantId]);
                $locked = PackOperationRecord::query()->whereKey($recordId)->lockForUpdate()->firstOrFail();

                if ($locked->status !== 'succeeded') {
                    throw new PackInstallException(
                        PackInstallException::PACK_ROLLBACK_NOT_ALLOWED,
                        "Switch operation [{$locked->id}] is no longer rollback-able.",
                        409,
                    );
                }

                $removedBindings = TenantPackBinding::query()
                    ->where('tenant_id', $tenantId)
                    ->where('id', '!=', $oldBindingId)
                    ->where('pack_id', $locked->to_pack_id)
                    ->whereIn('binding_status', ['installing', 'active', 'frozen', 'switching'])
                    ->delete();

                if ($locked->from_pack_id !== $locked->to_pack_id) {
                    $this->deleteTargetMetadata($tenantId, (string) $locked->to_pack_id, (string) $locked->to_version);
                }

                $oldBindingLocked = TenantPackBinding::query()->whereKey($oldBindingId)->lockForUpdate()->first();
                if ($oldBindingLocked instanceof TenantPackBinding) {
                    $oldBindingLocked->binding_status = 'active';
                    $oldBindingLocked->schema_name = $this->schemas->tenantSchema($tenantId);
                    $oldBindingLocked->archived_at = null;
                    $oldBindingLocked->config_snapshot = $this->support->originalBindingConfig($locked);
                    $oldBindingLocked->save();
                }

                $tenant = SysTenant::query()->whereKey($tenantId)->lockForUpdate()->first();
                if ($tenant instanceof SysTenant) {
                    $tenant->status = 'active';
                    $tenant->current_pack_id = $locked->from_pack_id;
                    $tenant->current_pack_version = $locked->from_version;
                    $tenant->save();
                }

                $this->support->appendLog($locked, 'rollback_drop_new_schema', 'succeeded', 'removed_bindings='.$removedBindings);
                $this->support->appendLog($locked, 'rollback_restore_archive', 'succeeded', 'archive='.$archiveSchema);
                $this->support->patchReport($locked, ['rollback' => [
                    'at' => now()->toIso8601String(),
                    'by' => $actorId,
                    'archive_schema' => $archiveSchema,
                    'restored_binding_id' => $oldBindingId,
                    'removed_new_bindings' => $removedBindings,
                    'new_pack_data_dropped' => true,
                ]]);
                $locked->status = 'rolled_back';
                $locked->finished_at = now();
                if ($actorId !== null && $actorId > 0) {
                    $locked->executed_by = $actorId;
                }
                $locked->save();

                $this->logger->log(
                    action: 'pack.switch.rollback',
                    objectType: 'pack_operation_record',
                    objectId: (string) $locked->id,
                    before: [
                        'status' => 'succeeded',
                        'tenant_id' => $tenantId,
                        'pack_id' => $locked->to_pack_id,
                        'version' => $locked->to_version,
                    ],
                    after: [
                        'operation_id' => $locked->id,
                        'status' => 'rolled_back',
                        'tenant_id' => $tenantId,
                        'pack_id' => $locked->from_pack_id,
                        'version' => $locked->from_version,
                        'restored_binding_id' => $oldBindingId,
                        'archive_schema' => $archiveSchema,
                        'removed_new_bindings' => $removedBindings,
                    ],
                    overrides: $this->support->overrides($tenantId, $locked->from_pack_id, $locked->from_version, $actorId),
                );

                return $locked->refresh();
            });
        } catch (Throwable $error) {
            if ($error instanceof PackInstallException && $error->errorCode === PackInstallException::PACK_ROLLBACK_NOT_ALLOWED) {
                throw $error;
            }

            $packaged = $this->support->failure($error, 'rollback', $this->paths, PackInstallException::PACK_ROLLBACK_FAILED);

            try {
                $this->logger->error(
                    action: 'pack.switch.rollback',
                    objectType: 'pack_operation_record',
                    reason: mb_substr($packaged->getMessage(), 0, 255),
                    objectId: (string) $recordId,
                    after: [
                        'operation_id' => $recordId,
                        'tenant_id' => $tenantId,
                        'archive_schema' => $archiveSchema,
                    ],
                    overrides: $overrides,
                );
            } catch (Throwable) {
                // Best-effort failure audit; never mask the rollback error.
            }

            throw $packaged;
        }
    }

    /**
     * @param  array<string, mixed>  $flags
     */
    private function persistFailure(
        int $recordId,
        string $failedStep,
        PackInstallException $error,
        ?int $actorId,
        array $flags,
    ): void {
        $message = $this->support->redact($this->paths, $error->getMessage());

        DB::transaction(function () use ($recordId, $failedStep, $error, $actorId, $flags, $message): void {
            $record = PackOperationRecord::query()->whereKey($recordId)->lockForUpdate()->first();

            if (! $record instanceof PackOperationRecord) {
                return;
            }

            $tenantId = (int) $record->tenant_id;
            $tenantSchema = $this->schemas->tenantSchema($tenantId);
            $oldBinding = $this->originalBinding($record);
            $oldBindingId = $oldBinding !== null ? (int) $oldBinding->id : 0;

            $removedBindings = TenantPackBinding::query()
                ->where('tenant_id', $tenantId)
                ->where('id', '!=', $oldBindingId)
                ->where('pack_id', $record->to_pack_id)
                ->whereIn('binding_status', ['installing', 'active', 'frozen', 'switching'])
                ->delete();

            if ($record->from_pack_id !== $record->to_pack_id) {
                $this->deleteTargetMetadata($tenantId, (string) $record->to_pack_id, (string) $record->to_version);
            }

            if ($oldBinding instanceof TenantPackBinding) {
                $oldBinding->binding_status = $this->support->originalBindingStatus($record);
                $oldBinding->schema_name = $tenantSchema;
                $oldBinding->archived_at = null;
                $oldBinding->config_snapshot = $this->support->originalBindingConfig($record);
                $oldBinding->save();
            }

            $tenant = SysTenant::query()->whereKey($tenantId)->lockForUpdate()->first();
            if ($tenant instanceof SysTenant) {
                $tenant->status = $this->support->originalTenantStatus($record);
                $tenant->current_pack_id = $record->from_pack_id;
                $tenant->current_pack_version = $record->from_version;
                $tenant->save();
            }

            $this->support->appendLog($record, $failedStep, 'failed', $message);
            $this->support->appendLog(
                $record,
                'compensate_'.$failedStep,
                'succeeded',
                'restored_binding='.$oldBindingId.' removed_new_bindings='.$removedBindings,
            );
            $archiveInfo = $this->support->report($record)['archive'] ?? null;
            $archiveSchema = is_array($archiveInfo) && is_string($archiveInfo['schema'] ?? null) ? $archiveInfo['schema'] : null;
            $this->support->patchReport($record, ['failure' => [
                'step' => $failedStep,
                'error_code' => $error->errorCode,
                'message' => $message,
                'at' => now()->toIso8601String(),
                'flags' => $flags,
            ]]);
            $record->status = 'failed';
            $record->error_message = $message;
            $record->finished_at = now();
            if ($actorId !== null && $actorId > 0) {
                $record->executed_by = $actorId;
            }
            $record->save();

            $this->logger->error(
                action: 'pack.switch.failed',
                objectType: 'pack_operation_record',
                reason: mb_substr($message, 0, 255),
                objectId: (string) $record->id,
                before: ['status' => 'running'],
                after: [
                    'operation_id' => $record->id,
                    'tenant_id' => $tenantId,
                    'step' => $failedStep,
                    'error_code' => $error->errorCode,
                    'message' => $message,
                    'restored_binding_id' => $oldBindingId,
                    'restored_tenant_status' => $this->support->originalTenantStatus($record),
                    'archive_schema' => $archiveSchema,
                    'removed_new_bindings' => $removedBindings,
                    'flags' => $flags,
                ],
                overrides: $this->support->overrides($tenantId, $record->to_pack_id, $record->to_version, $actorId),
            );
        });
    }

    private function originalBinding(PackOperationRecord $record): ?TenantPackBinding
    {
        $id = $this->support->originalBindingId($record);

        if ($id !== null) {
            $binding = TenantPackBinding::query()->find($id);
            if ($binding instanceof TenantPackBinding && (int) $binding->tenant_id === (int) $record->tenant_id) {
                return $binding;
            }
        }

        return TenantPackBinding::query()
            ->where('tenant_id', $record->tenant_id)
            ->where('pack_id', $record->from_pack_id)
            ->orderByDesc('id')
            ->first();
    }

    private function deleteTargetMetadata(int $tenantId, string $packId, string $packVersion): void
    {
        PackInstalledAsset::query()
            ->where('tenant_id', $tenantId)
            ->where('pack_id', $packId)
            ->where('pack_version', $packVersion)
            ->delete();
        PackInstalledDefinition::query()
            ->where('tenant_id', $tenantId)
            ->where('pack_id', $packId)
            ->where('pack_version', $packVersion)
            ->delete();
        SysRole::query()
            ->where('tenant_id', $tenantId)
            ->where('pack_id', $packId)
            ->where('pack_version', $packVersion)
            ->delete();
        DictionaryItem::query()
            ->where('tenant_id', $tenantId)
            ->where('pack_id', $packId)
            ->delete();
        SysConfig::query()
            ->where('tenant_id', $tenantId)
            ->where('scope', 'pack')
            ->where('pack_id', $packId)
            ->delete();
    }
}
