<?php

namespace App\Domain\Pack;

use App\Domain\Audit\OperationLogger;
use App\Domain\Feature\FeatureFlagService;
use App\Domain\Tenancy\SchemaManager;
use App\Models\PackInstalledAsset;
use App\Models\PackInstalledDefinition;
use App\Models\PackOperationRecord;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use App\Models\TenantPackOverride;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Same-pack upgrade execution and explicit rollback.
 *
 * upgrade() previews compatibility, takes an advisory lock, snapshots the
 * tenant first (B6 pack_snapshot + rollback_point), runs declarative
 * migrations, syncs pack metadata/binding and self-checks health. Failures
 * restore the snapshot through PackUpgradeFailureHandler and retain the failed
 * B6 record with its rollback_point. rollback() restores schema, metadata and
 * binding from the operation's snapshot with B12 audit.
 */
final class PackUpgradeService
{
    private const UPGRADEABLE_BINDING_STATUSES = ['active', 'frozen'];

    private const UPGRADEABLE_TENANT_STATUSES = ['active', 'frozen'];

    public function __construct(
        private readonly PackInstallSupport $support,
        private readonly PackUpgradePreviewer $previewer,
        private readonly PackSnapshotService $snapshots,
        private readonly PackUpgradeFailureHandler $failures,
        private readonly MigrationRunner $migrations,
        private readonly DdlGenerator $ddl,
        private readonly PackInstallMetadataWriter $metadata,
        private readonly PackHealthChecker $health,
        private readonly SchemaManager $schemas,
        private readonly OperationLogger $logger,
        private readonly TenantOverrideEffects $effects,
    ) {}

    /**
     * @throws PackInstallException
     */
    public function upgrade(
        int $tenantId,
        ?string $toVersion,
        string $idempotencyKey,
        ?int $actorId = null,
    ): PackOperationRecord {
        app(FeatureFlagService::class)->assertEnabled('pack_upgrade', $tenantId);
        $this->support->assertIdempotencyKey($idempotencyKey);
        $toVersion = $toVersion !== null && trim($toVersion) !== '' ? trim($toVersion) : null;
        $actor = $actorId ?? 0;

        $existing = PackOperationRecord::query()->where('tenant_id', $tenantId)->where('idempotency_key', $idempotencyKey)->first();
        if ($existing instanceof PackOperationRecord) {
            return $this->resolveExisting($existing, $tenantId, $toVersion);
        }

        $run = new PackUpgradeRun('', '', $toVersion ?? '', $actor);

        try {
            return DB::transaction(function () use ($tenantId, $toVersion, $idempotencyKey, $actor, $run): PackOperationRecord {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ['pack_upgrade:'.$tenantId]);

                $existing = PackOperationRecord::query()
                    ->where('tenant_id', $tenantId)->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();
                if ($existing instanceof PackOperationRecord) {
                    return $this->resolveExisting($existing, $tenantId, $toVersion);
                }

                $tenant = SysTenant::query()->whereKey($tenantId)->lockForUpdate()->first();
                if (! $tenant instanceof SysTenant) {
                    throw new PackInstallException(PackInstallException::PACK_NOT_FOUND, "Tenant [{$tenantId}] was not found.", 404);
                }

                $binding = TenantPackBinding::query()
                    ->where('tenant_id', $tenantId)
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();
                if (! $binding instanceof TenantPackBinding
                    || ! in_array($binding->binding_status, self::UPGRADEABLE_BINDING_STATUSES, true)) {
                    $status = $binding instanceof TenantPackBinding ? $binding->binding_status : 'missing';
                    throw new PackInstallException(
                        PackInstallException::PACK_UPGRADE_NOT_ALLOWED,
                        "Tenant [{$tenantId}] has no active pack binding to upgrade (status: {$status}).",
                        422,
                    );
                }
                if (! in_array($tenant->status, self::UPGRADEABLE_TENANT_STATUSES, true)) {
                    throw new PackInstallException(
                        PackInstallException::PACK_UPGRADE_NOT_ALLOWED,
                        "Tenant [{$tenantId}] status [{$tenant->status}] cannot be upgraded.",
                        422,
                    );
                }

                $unfinished = PackOperationRecord::query()
                    ->where('tenant_id', $tenantId)
                    ->whereIn('status', ['pending', 'running'])
                    ->lockForUpdate()
                    ->first();
                if ($unfinished instanceof PackOperationRecord) {
                    throw new PackInstallException(
                        PackInstallException::PACK_UPGRADE_NOT_ALLOWED,
                        "Tenant [{$tenantId}] has an unfinished pack operation [{$unfinished->id}].",
                        422,
                    );
                }

                $preview = $this->previewer->preview($tenantId, $toVersion);
                if ($preview['compatible'] !== true) {
                    $conflicts = is_array($preview['conflicts'] ?? null) ? $preview['conflicts'] : [];
                    throw new PackInstallException(
                        PackInstallException::PACK_INCOMPATIBLE,
                        'Pack upgrade is not compatible: '.($conflicts[0] ?? 'compatibility conflicts detected'),
                        422,
                        array_map('strval', $conflicts),
                    );
                }

                $targetRow = $this->support->resolvePack($binding->pack_id, (string) $preview['to_version']);
                $manifest = PackManifestHydrator::hydrate($targetRow);
                $schema = $this->schemas->tenantSchema($tenantId);
                $adminConnection = $this->support->adminConnectionName();

                $run->packId = $binding->pack_id;
                $run->fromVersion = $binding->pack_version;
                $run->toVersion = $targetRow->version;
                $run->bindingId = $binding->id;
                $run->schema = $schema;
                $run->previewReport = $preview;
                $run->mark('create_operation');

                $record = PackOperationRecord::create([
                    'tenant_id' => $tenantId,
                    'op_type' => 'upgrade',
                    'from_pack_id' => $binding->pack_id,
                    'from_version' => $binding->pack_version,
                    'to_pack_id' => $targetRow->pack_id,
                    'to_version' => $targetRow->version,
                    'status' => 'running',
                    'preview_report' => $preview,
                    'migration_log' => [],
                    'approval_id' => null,
                    'requested_by' => $actor,
                    'executed_by' => $run->executedBy,
                    'rollback_point' => null,
                    'idempotency_key' => $idempotencyKey,
                    'error_message' => null,
                    'started_at' => $run->startedAt,
                    'finished_at' => null,
                ]);
                $run->recordId = $record->id;
                $run->executionStarted = true;
                $run->log('create_operation', 'succeeded', 'operation='.$record->id);

                $run->mark('create_snapshot');
                $snapshot = $this->snapshots->create($tenantId, $record->id);
                $run->snapshotPath = $snapshot->storage_path;
                $run->snapshotChecksum = $snapshot->checksum;
                $run->snapshotSize = (int) $snapshot->size_bytes;
                $record->rollback_point = $snapshot->storage_path;
                $record->save();
                $run->log('create_snapshot', 'succeeded', 'snapshot='.$snapshot->id);

                $run->mark('run_migrations');
                $migrationLog = $this->migrations->run(
                    $manifest,
                    $schema,
                    $tenantId,
                    $adminConnection,
                    $binding->pack_version,
                );
                foreach ($migrationLog as $entry) {
                    $run->log(
                        'migration:'.$entry['version'].'#'.$entry['index'].':'.$entry['type'],
                        $entry['status'] === 'ok' ? 'succeeded' : $entry['status'],
                        $entry['message'],
                    );
                }
                $run->log('run_migrations', 'succeeded', count($migrationLog).' steps');

                $run->mark('update_metadata');
                PackInstalledAsset::query()->where('tenant_id', $tenantId)->where('pack_id', $binding->pack_id)->delete();
                PackInstalledDefinition::query()->where('tenant_id', $tenantId)->where('pack_id', $binding->pack_id)->delete();
                $plan = $this->ddl->plan($manifest, $schema, $adminConnection);
                $this->metadata->write($tenantId, $manifest, $plan, [], $run->executedBy ?? 0);
                // Metadata write upserts pack dictionary labels; re-apply effective enum overrides.
                $this->reapplyEnumOverrides($tenantId, $binding, $manifest);
                $run->log('update_metadata', 'succeeded');

                $run->mark('update_binding');
                $previousVersion = $binding->pack_version;
                $snapshotConfig = is_array($binding->config_snapshot) ? $binding->config_snapshot : [];
                $binding->pack_version = $targetRow->version;
                $binding->config_snapshot = array_merge($snapshotConfig, [
                    'manifest_checksum' => $targetRow->manifest_checksum,
                    'upgraded_from' => $previousVersion,
                    'upgraded_at' => Carbon::now()->toIso8601String(),
                    'upgrade_operation_id' => $record->id,
                ]);
                $binding->save();
                if ($tenant->current_pack_id === $binding->pack_id || $tenant->current_pack_id === null) {
                    $tenant->current_pack_id = $binding->pack_id;
                    $tenant->current_pack_version = $targetRow->version;
                    $tenant->save();
                }
                $run->log('update_binding', 'succeeded', "{$previousVersion}->{$targetRow->version}");

                $run->mark('health_check');
                $health = $this->health->check($tenantId);
                if ($health['ok'] !== true) {
                    throw new PackInstallException(
                        PackInstallException::PACK_SELF_CHECK_FAILED,
                        'Pack upgrade self-check failed: '.($health['errors'][0] ?? 'unknown error'),
                        422,
                        array_map('strval', $health['errors']),
                    );
                }
                $run->log('health_check', 'succeeded');

                $run->mark('finalize');
                $run->log('finalize', 'succeeded');
                $record->fill([
                    'status' => 'succeeded',
                    'preview_report' => $preview,
                    'migration_log' => $run->migrationLog,
                    'from_pack_id' => $binding->pack_id,
                    'from_version' => $previousVersion,
                    'to_pack_id' => $targetRow->pack_id,
                    'to_version' => $targetRow->version,
                    'executed_by' => $run->executedBy,
                    'rollback_point' => $snapshot->storage_path,
                    'error_message' => null,
                    'finished_at' => Carbon::now(),
                ]);
                $record->save();

                $this->audit(
                    'pack.upgrade',
                    $record,
                    [
                        'tenant_id' => $tenantId,
                        'pack_id' => $binding->pack_id,
                        'version' => $previousVersion,
                    ],
                    [
                        'operation_id' => $record->id,
                        'tenant_id' => $tenantId,
                        'pack_id' => $binding->pack_id,
                        'from_version' => $previousVersion,
                        'to_version' => $targetRow->version,
                        'snapshot_id' => $snapshot->id,
                        'snapshot_checksum' => $snapshot->checksum,
                        'migration_steps' => count($migrationLog),
                        'overrides_checked' => $preview['overrides']['checked'] ?? 0,
                    ],
                    $targetRow->version,
                    $run->executedBy,
                );

                return $record->refresh();
            });
        } catch (QueryException $error) {
            if (! $run->executionStarted && $this->support->isUniqueViolation($error)) {
                $existing = PackOperationRecord::query()->where('tenant_id', $tenantId)->where('idempotency_key', $idempotencyKey)->first();
                if ($existing instanceof PackOperationRecord) {
                    return $this->resolveExisting($existing, $tenantId, $toVersion);
                }
            }
            if (! $run->executionStarted) {
                throw new PackInstallException(
                    PackInstallException::PACK_UPGRADE_FAILED,
                    'Pack upgrade failed: '.($error->getMessage() !== '' ? $error->getMessage() : $error::class),
                    500,
                    [],
                    $error,
                );
            }
            $this->failures->handle($tenantId, $idempotencyKey, $run, $error);
        } catch (Throwable $error) {
            if (! $run->executionStarted) {
                if ($error instanceof PackInstallException) {
                    throw $error;
                }
                throw new PackInstallException(
                    PackInstallException::PACK_UPGRADE_FAILED,
                    'Pack upgrade failed: '.($error->getMessage() !== '' ? $error->getMessage() : $error::class),
                    500,
                    [],
                    $error,
                );
            }
            $this->failures->handle($tenantId, $idempotencyKey, $run, $error);
        }
    }

    /**
     * Explicit rollback of an upgrade operation from its snapshot.
     *
     * @throws PackInstallException
     */
    public function rollback(int $operationId, ?int $actorId = null): PackOperationRecord
    {
        $record = PackOperationRecord::query()->find($operationId);
        if (! $record instanceof PackOperationRecord) {
            throw new PackInstallException(
                PackInstallException::PACK_NOT_FOUND,
                "Pack operation [{$operationId}] was not found.",
                404,
            );
        }
        app(FeatureFlagService::class)->assertEnabled('pack_upgrade', (int) $record->tenant_id);

        if ($record->op_type !== 'upgrade') {
            throw new PackInstallException(
                PackInstallException::PACK_ROLLBACK_NOT_ALLOWED,
                "Pack operation [{$operationId}] is not an upgrade operation.",
                409,
            );
        }
        if (! in_array($record->status, ['succeeded', 'failed'], true)) {
            throw new PackInstallException(
                PackInstallException::PACK_ROLLBACK_NOT_ALLOWED,
                "Pack operation [{$operationId}] in status [{$record->status}] cannot be rolled back.",
                409,
            );
        }

        $snapshot = $this->snapshots->findByOperation($operationId);
        if ($snapshot === null) {
            throw new PackInstallException(
                PackInstallException::PACK_SNAPSHOT_NOT_FOUND,
                "Pack operation [{$operationId}] has no rollback snapshot.",
                404,
            );
        }

        try {
            return DB::transaction(function () use ($operationId, $actorId, $snapshot): PackOperationRecord {
                $locked = PackOperationRecord::query()->whereKey($operationId)->lockForUpdate()->first();
                if (! $locked instanceof PackOperationRecord) {
                    throw new PackInstallException(PackInstallException::PACK_NOT_FOUND, "Pack operation [{$operationId}] was not found.", 404);
                }
                if (! in_array($locked->status, ['succeeded', 'failed'], true)) {
                    throw new PackInstallException(
                        PackInstallException::PACK_ROLLBACK_NOT_ALLOWED,
                        "Pack operation [{$operationId}] in status [{$locked->status}] cannot be rolled back.",
                        409,
                    );
                }
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ['pack_upgrade:'.$locked->tenant_id]);

                $before = [
                    'status' => $locked->status,
                    'tenant_id' => $locked->tenant_id,
                    'pack_id' => $locked->to_pack_id,
                    'version' => $locked->to_version,
                    'rollback_point' => $locked->rollback_point,
                    'snapshot_id' => $snapshot->id,
                ];
                $result = $this->snapshots->restore($snapshot, $actorId);

                $log = is_array($locked->migration_log) ? $locked->migration_log : [];
                $log[] = [
                    'step' => 'rollback_snapshot',
                    'status' => 'succeeded',
                    'at' => Carbon::now()->toIso8601String(),
                    'detail' => 'snapshot='.$snapshot->id.' rows='.$result['restored_rows'],
                ];
                $restoredVersion = is_string($result['pack_version'] ?? null) ? $result['pack_version'] : $locked->from_version;
                $locked->status = 'rolled_back';
                $locked->migration_log = $log;
                $locked->finished_at = Carbon::now();
                $locked->save();

                $this->audit(
                    'pack.upgrade.rollback',
                    $locked,
                    $before,
                    [
                        'operation_id' => $locked->id,
                        'tenant_id' => $locked->tenant_id,
                        'pack_id' => $locked->to_pack_id,
                        'from_version' => $locked->to_version,
                        'restored_version' => $restoredVersion,
                        'snapshot_id' => $snapshot->id,
                        'restored_tables' => $result['restored_tables'],
                        'restored_rows' => $result['restored_rows'],
                    ],
                    $restoredVersion,
                    $actorId,
                );

                return $locked->refresh();
            });
        } catch (PackInstallException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new PackInstallException(
                PackInstallException::PACK_ROLLBACK_FAILED,
                'Pack rollback failed: '.($error->getMessage() !== '' ? $error->getMessage() : $error::class),
                500,
                [],
                $error,
            );
        }
    }

    private function reapplyEnumOverrides(int $tenantId, TenantPackBinding $binding, PackManifest $manifest): void
    {
        $overrides = TenantPackOverride::query()
            ->where('tenant_id', $tenantId)
            ->where('pack_id', $binding->pack_id)
            ->where('override_type', 'enum')
            ->where('status', 'effective')
            ->orderBy('version')
            ->orderBy('id')
            ->get();
        foreach ($overrides as $override) {
            $this->effects->apply($override, $binding, $manifest);
        }
    }

    private function resolveExisting(PackOperationRecord $existing, int $tenantId, ?string $toVersion): PackOperationRecord
    {
        $versionMatches = $toVersion === null || $existing->to_version === $toVersion;
        if ($existing->op_type !== 'upgrade' || (int) $existing->tenant_id !== $tenantId || ! $versionMatches) {
            throw new PackInstallException(
                PackInstallException::IDEMPOTENCY_CONFLICT,
                "Idempotency key [{$existing->idempotency_key}] is already bound to another operation.",
                409,
            );
        }
        if (in_array($existing->status, ['succeeded', 'failed', 'rolled_back', 'pending'], true)) {
            return $existing;
        }

        throw new PackInstallException(
            PackInstallException::IDEMPOTENCY_IN_PROGRESS,
            "Operation [{$existing->id}] with idempotency key [{$existing->idempotency_key}] is still [{$existing->status}].",
            409,
        );
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function audit(
        string $action,
        PackOperationRecord $record,
        ?array $before,
        ?array $after,
        ?string $packVersion,
        ?int $actorId,
    ): void {
        $overrides = [
            'tenant_id' => $record->tenant_id,
            'pack_id' => $record->to_pack_id,
        ];
        if ($packVersion !== null && $packVersion !== '') {
            $overrides['pack_version'] = $packVersion;
        }
        if ($actorId !== null && $actorId > 0) {
            $overrides['actor_type'] = 'human';
            $overrides['actor_id'] = $actorId;
        }
        $this->logger->log(
            action: $action,
            objectType: 'pack_operation_record',
            objectId: (string) $record->id,
            before: $before,
            after: $after,
            overrides: $overrides,
        );
    }
}
