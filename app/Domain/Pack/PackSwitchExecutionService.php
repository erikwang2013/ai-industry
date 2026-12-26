<?php

namespace App\Domain\Pack;

use App\Domain\Audit\OperationLogger;
use App\Domain\Config\ConfigService;
use App\Domain\Tenancy\SchemaManager;
use App\Models\Attachment;
use App\Models\PackOperationRecord;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * SW4-SW7 and SW9 execution steps for a controlled pack switch:
 * freeze -> snapshot -> archive (rename + archive_reader) -> install target
 * pack -> activate (self-check + binding/tenant switch). Each step is
 * idempotent once its log entry succeeded and compensates on failure via
 * PackSwitchCompensator.
 */
final class PackSwitchExecutionService
{
    public function __construct(
        private readonly SchemaManager $schemas,
        private readonly PackInstallSupport $support,
        private readonly PackSnapshotService $snapshots,
        private readonly PackInstallMetadataWriter $metadata,
        private readonly DdlGenerator $ddl,
        private readonly PackHealthChecker $health,
        private readonly ConfigService $configs,
        private readonly OperationLogger $logger,
        private readonly PackSwitchSupport $state,
        private readonly PackSwitchCompensator $compensator,
    ) {}

    public function freeze(int $tenantId, int $opId, ?int $actorId): PackOperationRecord
    {
        $record = $this->state->findOperation($tenantId, $opId);

        if ($record->status === 'running' && $this->state->hasStep($record, 'freeze')) {
            return $record;
        }

        if ($record->status === 'pending') {
            throw new PackInstallException(
                PackInstallException::PACK_SWITCH_APPROVAL_REQUIRED,
                'Switch approval by the tenant owner and a platform admin is required before freeze.',
                403,
            );
        }

        if ($record->status !== 'approved') {
            throw new PackInstallException(
                PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                "Switch operation [{$record->id}] status [{$record->status}] cannot be frozen.",
                409,
            );
        }

        $recordId = (int) $record->id;

        try {
            return DB::transaction(function () use ($tenantId, $recordId, $actorId): PackOperationRecord {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ['pack_switch:'.$tenantId]);
                $locked = PackOperationRecord::query()->whereKey($recordId)->lockForUpdate()->firstOrFail();

                if ($locked->status === 'running' && $this->state->hasStep($locked, 'freeze')) {
                    return $locked;
                }

                if ($locked->status !== 'approved') {
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                        "Switch operation [{$locked->id}] status [{$locked->status}] cannot be frozen.",
                        409,
                    );
                }

                $tenant = SysTenant::query()->whereKey($tenantId)->lockForUpdate()->first();
                if (! $tenant instanceof SysTenant) {
                    throw new PackInstallException(PackInstallException::PACK_NOT_FOUND, "Tenant [{$tenantId}] was not found.", 404);
                }

                $binding = $this->originalBinding($locked, true);
                if (! $binding instanceof TenantPackBinding
                    || ! in_array($binding->binding_status, ['active', 'frozen'], true)) {
                    $status = $binding instanceof TenantPackBinding ? $binding->binding_status : 'missing';
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                        "Tenant [{$tenantId}] has no active/frozen pack binding to switch (status: {$status}).",
                        409,
                    );
                }

                if (! in_array($tenant->status, ['active', 'frozen'], true)) {
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                        "Tenant [{$tenantId}] status [{$tenant->status}] cannot be switched.",
                        409,
                    );
                }

                $schema = $this->schemas->tenantSchema($tenantId);
                if (! $this->schemas->schemaExists($schema)) {
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                        "Tenant schema [{$schema}] does not exist.",
                        409,
                    );
                }

                $before = [
                    'tenant_status' => $tenant->status,
                    'binding_status' => $binding->binding_status,
                    'binding_id' => $binding->id,
                ];

                $tenant->status = 'frozen';
                $tenant->save();
                $binding->binding_status = 'frozen';
                $binding->save();

                $locked->status = 'running';
                $locked->started_at = $locked->started_at ?? now();
                if ($actorId !== null && $actorId > 0) {
                    $locked->executed_by = $actorId;
                }
                $this->state->appendLog($locked, 'freeze', 'succeeded', 'tenant=frozen binding='.$binding->id);
                $this->state->patchReport($locked, ['freeze' => [
                    'at' => now()->toIso8601String(),
                    'tenant_status' => 'frozen',
                    'binding_status' => 'frozen',
                    'binding_id' => $binding->id,
                ]]);
                $locked->save();

                $this->logger->log(
                    action: 'pack.switch.freeze',
                    objectType: 'pack_operation_record',
                    objectId: (string) $locked->id,
                    before: $before,
                    after: [
                        'operation_id' => $locked->id,
                        'tenant_id' => $tenantId,
                        'tenant_status' => 'frozen',
                        'binding_id' => $binding->id,
                        'binding_status' => 'frozen',
                    ],
                    overrides: $this->state->overrides($tenantId, $locked->from_pack_id, $locked->from_version, $actorId),
                );

                return $locked->refresh();
            });
        } catch (Throwable $error) {
            if ($error instanceof PackInstallException
                && in_array($error->errorCode, [PackInstallException::PACK_SWITCH_NOT_ALLOWED, PackInstallException::PACK_NOT_FOUND], true)) {
                throw $error;
            }

            throw $this->compensator->compensate($recordId, 'freeze', $error, $actorId);
        }
    }

    public function snapshot(int $tenantId, int $opId, ?int $actorId): PackOperationRecord
    {
        $record = $this->state->findOperation($tenantId, $opId);

        if ($record->status === 'running' && $this->state->hasStep($record, 'snapshot')) {
            return $record;
        }

        $this->assertStage($record, 'snapshot', 'running', 'freeze');
        $recordId = (int) $record->id;

        try {
            return DB::transaction(function () use ($tenantId, $recordId, $actorId): PackOperationRecord {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ['pack_switch:'.$tenantId]);
                $locked = PackOperationRecord::query()->whereKey($recordId)->lockForUpdate()->firstOrFail();
                $this->assertStage($locked, 'snapshot', 'running', 'freeze');

                $tenant = SysTenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
                $binding = $this->originalBinding($locked, true);
                if ($tenant->status !== 'frozen' || ! $binding instanceof TenantPackBinding || $binding->binding_status !== 'frozen') {
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                        'Tenant and source binding must be frozen before snapshotting.',
                        409,
                    );
                }

                $snapshot = $this->snapshots->create($tenantId, $recordId);
                if (! $this->snapshots->verify($snapshot)) {
                    throw new PackInstallException(
                        PackInstallException::PACK_SNAPSHOT_CHECKSUM_MISMATCH,
                        "Snapshot [{$snapshot->id}] checksum verification failed.",
                        409,
                    );
                }

                $days = $this->retentionDays($tenantId, $binding->pack_id);
                $expiresAt = now()->utc()->addDays($days);
                $snapshot->expires_at = $expiresAt;
                $snapshot->save();

                $attachments = [];
                $rows = Attachment::query()
                    ->where('tenant_id', $tenantId)
                    ->where('status', 'active')
                    ->orderBy('id')
                    ->get();
                foreach ($rows as $row) {
                    $attachments[] = [
                        'id' => $row->id,
                        'business_type' => $row->business_type,
                        'business_id' => $row->business_id,
                        'field_code' => $row->field_code,
                        'filename' => $row->filename,
                        'mime' => $row->mime,
                        'size_bytes' => $row->size_bytes,
                        'sha256' => $row->sha256,
                    ];
                }

                $locked->rollback_point = $snapshot->storage_path;
                $this->state->patchReport($locked, ['snapshot' => [
                    'id' => $snapshot->id,
                    'snapshot_type' => $snapshot->snapshot_type,
                    'storage_path' => $snapshot->storage_path,
                    'checksum' => $snapshot->checksum,
                    'size_bytes' => $snapshot->size_bytes,
                    'verified' => true,
                    'attachment_count' => count($attachments),
                    'attachments' => $attachments,
                    'retention_days' => $days,
                    'expires_at' => $expiresAt->toIso8601String(),
                ]]);
                $this->state->appendLog(
                    $locked,
                    'snapshot',
                    'succeeded',
                    'snapshot='.$snapshot->id.' attachments='.count($attachments).' retention_days='.$days,
                );
                $locked->save();

                $this->logger->log(
                    action: 'pack.switch.snapshot',
                    objectType: 'pack_operation_record',
                    objectId: (string) $locked->id,
                    after: [
                        'operation_id' => $locked->id,
                        'tenant_id' => $tenantId,
                        'snapshot_id' => $snapshot->id,
                        'checksum' => $snapshot->checksum,
                        'size_bytes' => $snapshot->size_bytes,
                        'attachment_count' => count($attachments),
                        'retention_days' => $days,
                        'expires_at' => $expiresAt->toIso8601String(),
                    ],
                    overrides: $this->state->overrides($tenantId, $locked->from_pack_id, $locked->from_version, $actorId),
                );

                return $locked->refresh();
            });
        } catch (Throwable $error) {
            if ($error instanceof PackInstallException
                && in_array($error->errorCode, [PackInstallException::PACK_SWITCH_NOT_ALLOWED, PackInstallException::PACK_NOT_FOUND], true)) {
                throw $error;
            }

            throw $this->compensator->compensate($recordId, 'snapshot', $error, $actorId);
        }
    }

    public function archive(int $tenantId, int $opId, ?int $actorId): PackOperationRecord
    {
        $record = $this->state->findOperation($tenantId, $opId);

        if ($record->status === 'running' && $this->state->hasStep($record, 'archive')) {
            return $record;
        }

        $this->assertStage($record, 'archive', 'running', 'snapshot');
        if ($record->rollback_point === null || ! is_array($this->state->report($record)['snapshot'] ?? null)) {
            throw new PackInstallException(
                PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                'A verified snapshot (rollback_point) is required before archiving.',
                409,
            );
        }

        $recordId = (int) $record->id;

        try {
            return DB::transaction(function () use ($tenantId, $recordId, $actorId): PackOperationRecord {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ['pack_switch:'.$tenantId]);
                $locked = PackOperationRecord::query()->whereKey($recordId)->lockForUpdate()->firstOrFail();
                $this->assertStage($locked, 'archive', 'running', 'snapshot');

                $tenant = SysTenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
                $binding = $this->originalBinding($locked, true);
                $tenantSchema = $this->schemas->tenantSchema($tenantId);

                if ($tenant->status !== 'frozen'
                    || ! $binding instanceof TenantPackBinding
                    || $binding->binding_status !== 'frozen'
                    || $binding->schema_name !== $tenantSchema
                    || ! $this->schemas->schemaExists($tenantSchema)) {
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                        'Frozen tenant binding/schema is not in a switchable state.',
                        409,
                    );
                }

                $days = $this->ensureRetentionDays($tenantId, $binding->pack_id, $actorId);
                $at = now()->utc();
                $archiveSchema = $this->schemas->archiveSchemaName($tenantId, $at);
                while ($this->schemas->schemaExists($archiveSchema)) {
                    $at = $at->addSecond();
                    $archiveSchema = $this->schemas->archiveSchemaName($tenantId, $at);
                }

                $this->schemas->renameTenantSchema($tenantId, $archiveSchema);

                $archivedAt = now();
                $expiresAt = $archivedAt->copy()->addDays($days);
                $snapshotInfo = $this->state->report($locked)['snapshot'] ?? [];
                $config = is_array($binding->config_snapshot) ? $binding->config_snapshot : [];
                $binding->binding_status = 'archived';
                $binding->schema_name = $archiveSchema;
                $binding->archived_at = $archivedAt;
                $binding->config_snapshot = array_replace($config, [
                    'archive_schema' => $archiveSchema,
                    'archive_retention_days' => $days,
                    'archive_expires_at' => $expiresAt->toIso8601String(),
                    'archive_operation_id' => $locked->id,
                    'archive_snapshot_id' => is_array($snapshotInfo) ? ($snapshotInfo['id'] ?? null) : null,
                    'archive_snapshot_checksum' => is_array($snapshotInfo) ? ($snapshotInfo['checksum'] ?? null) : null,
                ]);
                $binding->save();

                $this->state->patchReport($locked, ['archive' => [
                    'schema' => $archiveSchema,
                    'binding_id' => $binding->id,
                    'archived_at' => $archivedAt->toIso8601String(),
                    'retention_days' => $days,
                    'expires_at' => $expiresAt->toIso8601String(),
                    'read_only_role' => 'archive_reader',
                    'archive_read_only_enforced' => $this->schemas->archiveReadOnlyEnforced(),
                ]]);
                $this->state->appendLog(
                    $locked,
                    'archive',
                    'succeeded',
                    'schema='.$archiveSchema.' retention_days='.$days,
                );
                $locked->save();

                $this->logger->log(
                    action: 'pack.switch.archive',
                    objectType: 'pack_operation_record',
                    objectId: (string) $locked->id,
                    before: [
                        'binding_id' => $binding->id,
                        'binding_status' => 'frozen',
                        'schema' => $tenantSchema,
                    ],
                    after: [
                        'operation_id' => $locked->id,
                        'tenant_id' => $tenantId,
                        'binding_id' => $binding->id,
                        'binding_status' => 'archived',
                        'schema' => $archiveSchema,
                        'archived_at' => $archivedAt->toIso8601String(),
                        'retention_days' => $days,
                        'expires_at' => $expiresAt->toIso8601String(),
                    ],
                    overrides: $this->state->overrides($tenantId, $locked->from_pack_id, $locked->from_version, $actorId),
                );

                return $locked->refresh();
            });
        } catch (Throwable $error) {
            if ($error instanceof PackInstallException
                && in_array($error->errorCode, [PackInstallException::PACK_SWITCH_NOT_ALLOWED, PackInstallException::PACK_NOT_FOUND], true)) {
                throw $error;
            }

            throw $this->compensator->compensate($recordId, 'archive', $error, $actorId);
        }
    }

    public function install(int $tenantId, int $opId, ?int $actorId): PackOperationRecord
    {
        $record = $this->state->findOperation($tenantId, $opId);

        if ($record->status === 'running' && $this->state->hasStep($record, 'install')) {
            return $record;
        }

        $this->assertStage($record, 'install', 'running', 'archive');
        $recordId = (int) $record->id;

        try {
            return DB::transaction(function () use ($tenantId, $recordId, $actorId): PackOperationRecord {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ['pack_switch:'.$tenantId]);
                $locked = PackOperationRecord::query()->whereKey($recordId)->lockForUpdate()->firstOrFail();
                $this->assertStage($locked, 'install', 'running', 'archive');

                $tenant = SysTenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
                $oldBinding = $this->originalBinding($locked, true);
                $tenantSchema = $this->schemas->tenantSchema($tenantId);
                $archiveInfo = $this->state->report($locked)['archive'] ?? null;
                $archiveSchema = is_array($archiveInfo) && is_string($archiveInfo['schema'] ?? null) ? $archiveInfo['schema'] : null;

                if ($tenant->status !== 'frozen'
                    || ! $oldBinding instanceof TenantPackBinding
                    || $oldBinding->binding_status !== 'archived'
                    || $archiveSchema === null
                    || $oldBinding->schema_name !== $archiveSchema
                    || ! $this->schemas->schemaExists($archiveSchema)) {
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                        'Archived source schema/binding is not in an installable state.',
                        409,
                    );
                }

                $targetRow = $this->support->resolvePack($locked->to_pack_id, $locked->to_version);
                $manifest = PackManifestHydrator::hydrate($targetRow);
                $conflicts = $this->support->compatibilityConflicts($manifest, $targetRow);
                if ($conflicts !== []) {
                    throw new PackInstallException(
                        PackInstallException::PACK_INCOMPATIBLE,
                        'Target pack is not compatible with this platform.',
                        422,
                        $conflicts,
                    );
                }

                $active = TenantPackBinding::query()
                    ->where('tenant_id', $tenantId)
                    ->whereIn('binding_status', PackInstallSupport::ACTIVE_BINDING_STATUSES)
                    ->lockForUpdate()
                    ->first();
                if ($active instanceof TenantPackBinding) {
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                        "Tenant [{$tenantId}] already has a non-archived binding [{$active->id}].",
                        409,
                    );
                }

                if ($this->schemas->schemaExists($tenantSchema)) {
                    if ($this->schemas->listTables($tenantSchema) !== []) {
                        throw new PackInstallException(
                            PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                            "Schema [{$tenantSchema}] already exists with tables; refusing to overwrite.",
                            409,
                        );
                    }
                    $this->schemas->dropSchema($tenantSchema, true);
                }

                $newBinding = TenantPackBinding::create([
                    'tenant_id' => $tenantId,
                    'pack_id' => $targetRow->pack_id,
                    'pack_version' => $targetRow->version,
                    'binding_status' => 'installing',
                    'schema_name' => $tenantSchema,
                    'config_snapshot' => [
                        'manifest_checksum' => $targetRow->manifest_checksum,
                        'params' => [],
                        'switch_operation_id' => $locked->id,
                    ],
                    'installed_at' => now(),
                    'activated_at' => null,
                    'archived_at' => null,
                ]);

                $adminConnection = $this->support->adminConnectionName();
                $plan = $this->ddl->plan($manifest, $tenantSchema, $adminConnection);
                $this->applySchemaAndDdl($tenantId, $tenantSchema, $plan, $adminConnection);
                $this->metadata->write($tenantId, $manifest, $plan, [], $actorId !== null && $actorId > 0 ? $actorId : 0);

                $this->state->patchReport($locked, ['install' => [
                    'binding_id' => $newBinding->id,
                    'schema' => $tenantSchema,
                    'pack_id' => $targetRow->pack_id,
                    'version' => $targetRow->version,
                    'tables' => array_map(static fn (array $table): string => (string) $table['name'], $plan->tables),
                    'statements' => count($plan->statements),
                    'installed_at' => now()->toIso8601String(),
                ]]);
                $this->state->appendLog(
                    $locked,
                    'install',
                    'succeeded',
                    'binding='.$newBinding->id.' tables='.count($plan->tables),
                );
                $locked->save();

                $this->logger->log(
                    action: 'pack.switch.install',
                    objectType: 'pack_operation_record',
                    objectId: (string) $locked->id,
                    before: [
                        'binding_id' => $oldBinding->id,
                        'binding_status' => 'archived',
                        'schema' => $archiveSchema,
                    ],
                    after: [
                        'operation_id' => $locked->id,
                        'tenant_id' => $tenantId,
                        'binding_id' => $newBinding->id,
                        'binding_status' => 'installing',
                        'schema' => $tenantSchema,
                        'pack_id' => $targetRow->pack_id,
                        'version' => $targetRow->version,
                        'tables' => count($plan->tables),
                    ],
                    overrides: $this->state->overrides($tenantId, $targetRow->pack_id, $targetRow->version, $actorId),
                );

                return $locked->refresh();
            });
        } catch (Throwable $error) {
            if ($error instanceof PackInstallException
                && in_array($error->errorCode, [PackInstallException::PACK_SWITCH_NOT_ALLOWED, PackInstallException::PACK_NOT_FOUND], true)) {
                throw $error;
            }

            throw $this->compensator->compensate($recordId, 'install', $error, $actorId);
        }
    }

    public function activate(int $tenantId, int $opId, ?int $actorId): PackOperationRecord
    {
        $record = $this->state->findOperation($tenantId, $opId);

        if ($record->status === 'succeeded') {
            return $record;
        }

        $this->assertStage($record, 'activate', 'running', 'install');
        $recordId = (int) $record->id;

        try {
            $newBinding = TenantPackBinding::query()
                ->where('tenant_id', $tenantId)
                ->where('pack_id', $record->to_pack_id)
                ->where('pack_version', $record->to_version)
                ->where('binding_status', 'installing')
                ->orderByDesc('id')
                ->first();
            $oldBinding = $this->originalBinding($record);
            $archiveSchema = $oldBinding instanceof TenantPackBinding && $oldBinding->binding_status === 'archived'
                ? $oldBinding->schema_name
                : null;

            $acceptance = [];
            if (! $newBinding instanceof TenantPackBinding) {
                $acceptance[] = 'Target binding in installing state is missing.';
            }
            if ($oldBinding === null || $archiveSchema === null || ! $this->schemas->schemaExists($archiveSchema)) {
                $acceptance[] = 'Archived source schema is missing.';
            }
            if ($acceptance !== []) {
                throw new PackInstallException(
                    PackInstallException::PACK_SELF_CHECK_FAILED,
                    'Switch acceptance check failed.',
                    422,
                    $acceptance,
                );
            }

            $health = $this->health->check($tenantId);
            if ($health['ok'] !== true) {
                $errors = array_values(array_filter($health['errors'], 'is_string'));
                throw new PackInstallException(
                    PackInstallException::PACK_SELF_CHECK_FAILED,
                    'Target pack self-check failed; switch was rolled back.',
                    422,
                    $errors !== [] ? $errors : ['Target pack health check failed.'],
                );
            }

            return DB::transaction(function () use ($tenantId, $recordId, $actorId, $archiveSchema, $health): PackOperationRecord {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ['pack_switch:'.$tenantId]);
                $locked = PackOperationRecord::query()->whereKey($recordId)->lockForUpdate()->firstOrFail();
                $this->assertStage($locked, 'activate', 'running', 'install');

                $binding = TenantPackBinding::query()
                    ->where('tenant_id', $tenantId)
                    ->where('pack_id', $locked->to_pack_id)
                    ->where('pack_version', $locked->to_version)
                    ->where('binding_status', 'installing')
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();
                if (! $binding instanceof TenantPackBinding) {
                    throw new PackInstallException(
                        PackInstallException::PACK_SELF_CHECK_FAILED,
                        'Target binding disappeared before activation.',
                        422,
                    );
                }

                $tenant = SysTenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
                $before = [
                    'tenant_status' => $tenant->status,
                    'tenant_pack_id' => $tenant->current_pack_id,
                    'tenant_pack_version' => $tenant->current_pack_version,
                    'binding_id' => $binding->id,
                    'binding_status' => $binding->binding_status,
                    'pack_id' => $binding->pack_id,
                    'version' => $binding->pack_version,
                ];

                $binding->binding_status = 'active';
                $binding->activated_at = now();
                $binding->save();

                $tenant->status = 'active';
                $tenant->current_pack_id = $locked->to_pack_id;
                $tenant->current_pack_version = $locked->to_version;
                $tenant->save();

                $this->state->patchReport($locked, [
                    'health' => [
                        'ok' => true,
                        'checked_at' => $health['checked_at'],
                        'checks_count' => count($health['checks']),
                        'errors' => [],
                    ],
                    'activate' => [
                        'at' => now()->toIso8601String(),
                        'binding_id' => $binding->id,
                        'tenant_status' => 'active',
                        'archive_retained' => true,
                        'archive_schema' => $archiveSchema,
                    ],
                ]);
                $this->state->appendLog(
                    $locked,
                    'activate',
                    'succeeded',
                    'binding='.$binding->id.' pack='.$locked->to_pack_id.'@'.$locked->to_version,
                );
                $locked->status = 'succeeded';
                $locked->finished_at = now();
                if ($actorId !== null && $actorId > 0) {
                    $locked->executed_by = $actorId;
                }
                $locked->save();

                $this->logger->log(
                    action: 'pack.switch.activate',
                    objectType: 'pack_operation_record',
                    objectId: (string) $locked->id,
                    before: $before,
                    after: [
                        'operation_id' => $locked->id,
                        'tenant_id' => $tenantId,
                        'tenant_status' => 'active',
                        'binding_id' => $binding->id,
                        'binding_status' => 'active',
                        'pack_id' => $locked->to_pack_id,
                        'version' => $locked->to_version,
                        'archive_retained' => true,
                        'archive_schema' => $archiveSchema,
                    ],
                    overrides: $this->state->overrides($tenantId, $locked->to_pack_id, $locked->to_version, $actorId),
                );

                return $locked->refresh();
            });
        } catch (Throwable $error) {
            if ($error instanceof PackInstallException
                && in_array($error->errorCode, [PackInstallException::PACK_SWITCH_NOT_ALLOWED, PackInstallException::PACK_NOT_FOUND], true)) {
                throw $error;
            }

            throw $this->compensator->compensate($recordId, 'activate', $error, $actorId);
        }
    }

    private function assertStage(PackOperationRecord $record, string $step, string $requiredStatus, string $requiredPrevious): void
    {
        if ($record->status !== $requiredStatus || ! $this->state->hasStep($record, $requiredPrevious)) {
            throw new PackInstallException(
                PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                "Switch step [{$step}] requires status [{$requiredStatus}] and completed [{$requiredPrevious}] step.",
                409,
            );
        }
    }

    private function originalBinding(PackOperationRecord $record, bool $lock = false): ?TenantPackBinding
    {
        $id = $this->state->originalBindingId($record);
        $query = TenantPackBinding::query();

        if ($lock) {
            $query->lockForUpdate();
        }

        if ($id !== null) {
            $binding = (clone $query)->find($id);
            if ($binding instanceof TenantPackBinding && (int) $binding->tenant_id === (int) $record->tenant_id) {
                return $binding;
            }
        }

        return $query
            ->where('tenant_id', $record->tenant_id)
            ->where('pack_id', $record->from_pack_id)
            ->orderByDesc('id')
            ->first();
    }

    private function retentionDays(int $tenantId, ?string $packId): int
    {
        $value = $this->configs->get($tenantId, 'retention.archive_days', $packId);

        return is_int($value) && $value > 0 ? $value : 180;
    }

    private function ensureRetentionDays(int $tenantId, ?string $packId, ?int $actorId): int
    {
        $value = $this->configs->get($tenantId, 'retention.archive_days', $packId);

        if (is_int($value) && $value > 0) {
            return $value;
        }

        $this->configs->set(
            $tenantId,
            ConfigService::SCOPE_TENANT,
            null,
            'retention.archive_days',
            180,
            $actorId !== null && $actorId > 0 ? $actorId : null,
            'Default archive retention days (B14)',
        );

        return 180;
    }

    private function applySchemaAndDdl(int $tenantId, string $schema, DdlPlan $plan, ?string $adminConnection): void
    {
        if ($adminConnection === null) {
            $this->schemas->createTenantSchema($tenantId);
            $this->ddl->execute($plan);

            return;
        }

        DB::connection($adminConnection)->transaction(function () use ($tenantId, $plan, $adminConnection): void {
            $this->schemas->createTenantSchema($tenantId);
            $this->ddl->execute($plan, $adminConnection);
        });
    }
}
