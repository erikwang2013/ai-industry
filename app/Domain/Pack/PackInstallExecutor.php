<?php

namespace App\Domain\Pack;

use App\Domain\Tenancy\SchemaManager;
use App\Models\PackOperationRecord;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Executes one pack install: transaction-scoped tenant advisory lock, B5/B6
 * preconditions, schema + DDL (same or separate admin connection), metadata
 * writes, and failure compensation through PackInstallFailureHandler.
 */
final class PackInstallExecutor
{
    public function __construct(
        private readonly DdlGenerator $ddl,
        private readonly SchemaManager $schemas,
        private readonly PackInstallSupport $support,
        private readonly PackInstallMetadataWriter $metadata,
        private readonly PackInstallFailureHandler $failures,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     *
     * @throws PackInstallException
     */
    public function install(
        int $tenantId,
        string $packId,
        ?string $version = null,
        array $params = [],
        string $idempotencyKey = '',
        int $requestedBy = 0,
    ): PackOperationRecord {
        $this->support->assertIdempotencyKey($idempotencyKey);

        $pendingId = null;
        $existing = PackOperationRecord::query()
            ->where('tenant_id', $tenantId)->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            $this->support->assertExistingMatches($existing, $tenantId, $packId, $version);

            if ($existing->status !== 'pending') {
                return $this->support->resolveExisting($existing, $tenantId, $packId, $version);
            }

            $pendingId = $existing->id;
        }

        $run = new PackInstallRun($packId, $version ?? '', $requestedBy);

        try {
            return DB::transaction(function () use ($tenantId, $packId, $version, $params, $idempotencyKey, $requestedBy, $run, &$pendingId): PackOperationRecord {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ['pack_install:'.$tenantId]);

                $pendingRecord = null;
                $existing = PackOperationRecord::query()
                    ->where('tenant_id', $tenantId)->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    $this->support->assertExistingMatches($existing, $tenantId, $packId, $version);

                    if ($existing->status !== 'pending') {
                        return $this->support->resolveExisting($existing, $tenantId, $packId, $version);
                    }

                    $pendingRecord = $existing;
                    $pendingId = $existing->id;
                }

                $tenant = SysTenant::query()->whereKey($tenantId)->first();

                if ($tenant === null || $tenant->status !== 'provisioning') {
                    $status = $tenant === null ? 'missing' : $tenant->status;
                    throw new PackInstallException(
                        PackInstallException::PACK_TENANT_NOT_PROVISIONING,
                        "Tenant [{$tenantId}] is not in provisioning status (current: {$status}).",
                        409,
                    );
                }

                $activeBinding = TenantPackBinding::query()
                    ->where('tenant_id', $tenantId)
                    ->whereIn('binding_status', PackInstallSupport::ACTIVE_BINDING_STATUSES)
                    ->lockForUpdate()
                    ->first();

                if ($activeBinding !== null) {
                    throw new PackInstallException(
                        PackInstallException::PACK_ALREADY_BOUND,
                        "Tenant [{$tenantId}] already has a pack binding in status [{$activeBinding->binding_status}].",
                        409,
                    );
                }

                $row = $this->support->resolvePack($packId, $version);
                $manifest = PackManifestHydrator::hydrate($row);
                $conflicts = $this->support->compatibilityConflicts($manifest, $row);

                if ($conflicts !== []) {
                    throw new PackInstallException(
                        PackInstallException::PACK_INCOMPATIBLE,
                        'Pack is not compatible with this core version or platform capabilities.',
                        422,
                        $conflicts,
                    );
                }

                $schema = $this->schemas->tenantSchema($tenantId);
                $run->toPackId = $row->pack_id;
                $run->toVersion = $row->version;
                $run->manifestChecksum = $row->manifest_checksum;
                $run->schema = $schema;
                $run->executionStarted = true;
                $run->mark('create_operation');

                if ($pendingRecord instanceof PackOperationRecord) {
                    $pendingRecord->fill([
                        'tenant_id' => $tenantId,
                        'op_type' => 'install',
                        'from_pack_id' => null,
                        'from_version' => null,
                        'to_pack_id' => $row->pack_id,
                        'to_version' => $row->version,
                        'status' => 'running',
                        'preview_report' => null,
                        'migration_log' => [],
                        'approval_id' => null,
                        'requested_by' => $requestedBy > 0 ? $requestedBy : $pendingRecord->requested_by,
                        'executed_by' => $run->executedBy,
                        'rollback_point' => null,
                        'idempotency_key' => $idempotencyKey,
                        'error_message' => null,
                        'started_at' => $run->startedAt,
                        'finished_at' => null,
                    ]);
                    $pendingRecord->save();
                    $record = $pendingRecord;
                } else {
                    $record = PackOperationRecord::create([
                        'tenant_id' => $tenantId,
                        'op_type' => 'install',
                        'from_pack_id' => null,
                        'from_version' => null,
                        'to_pack_id' => $row->pack_id,
                        'to_version' => $row->version,
                        'status' => 'running',
                        'preview_report' => null,
                        'migration_log' => [],
                        'approval_id' => null,
                        'requested_by' => $requestedBy,
                        'executed_by' => $run->executedBy,
                        'rollback_point' => null,
                        'idempotency_key' => $idempotencyKey,
                        'error_message' => null,
                        'started_at' => $run->startedAt,
                        'finished_at' => null,
                    ]);
                }
                $run->recordId = $record->id;
                $run->log('create_operation', 'succeeded', 'operation='.$record->id);

                $binding = TenantPackBinding::create([
                    'tenant_id' => $tenantId,
                    'pack_id' => $row->pack_id,
                    'pack_version' => $row->version,
                    'binding_status' => 'installing',
                    'schema_name' => $schema,
                    'config_snapshot' => [
                        'manifest_checksum' => $row->manifest_checksum,
                        'params' => $params,
                    ],
                    'installed_at' => $run->startedAt,
                    'activated_at' => null,
                    'archived_at' => null,
                ]);
                $run->bindingId = $binding->id;
                $run->log('create_binding', 'succeeded', 'binding='.$binding->id);

                $run->mark('plan_ddl');
                $adminConnection = $this->support->adminConnectionName();
                $plan = $this->ddl->plan($manifest, $schema, $adminConnection);
                $report = $this->support->buildReport(
                    $tenant,
                    $manifest,
                    $plan,
                    $this->support->estimateDuration(count($plan->statements)),
                    [],
                );
                $run->previewReport = $report;
                $run->log('plan_ddl', 'succeeded', count($plan->statements).' statements');

                $record->preview_report = $report;
                $record->save();

                $this->prepareSchema($schema, $run);
                $this->applySchemaAndDdl($tenantId, $schema, $plan, $run, $adminConnection);

                $run->mark('write_metadata');
                $this->metadata->write($tenantId, $manifest, $plan, $params, $requestedBy);
                $run->log('write_metadata', 'succeeded');

                $run->mark('finalize');
                $run->log('finalize', 'succeeded');

                $record->fill([
                    'status' => 'succeeded',
                    'preview_report' => $report,
                    'migration_log' => $run->migrationLog,
                    'executed_by' => $run->executedBy,
                    'error_message' => null,
                    'finished_at' => Carbon::now(),
                ]);
                $record->save();

                return $record->refresh();
            });
        } catch (PackInstallException $exception) {
            if ($pendingId !== null && ! $run->executionStarted) {
                PackOperationRecord::query()
                    ->whereKey($pendingId)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'failed',
                        'error_message' => $exception->getMessage(),
                        'finished_at' => Carbon::now(),
                        'updated_at' => Carbon::now(),
                    ]);
            }

            throw $exception;
        } catch (Throwable $error) {
            if (! $run->executionStarted) {
                throw new PackInstallException(
                    PackInstallException::PACK_INSTALL_FAILED,
                    'Pack installation failed: '.$error->getMessage(),
                    500,
                    [],
                    $error,
                );
            }

            if ($error instanceof QueryException && $this->support->isUniqueViolation($error)) {
                $existing = PackOperationRecord::query()
                    ->where('tenant_id', $tenantId)->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null) {
                    return $this->support->resolveExisting($existing, $tenantId, $packId, $version);
                }

                if (TenantPackBinding::query()
                    ->where('tenant_id', $tenantId)
                    ->whereIn('binding_status', PackInstallSupport::ACTIVE_BINDING_STATUSES)
                    ->exists()) {
                    throw new PackInstallException(
                        PackInstallException::PACK_ALREADY_BOUND,
                        "Tenant [{$tenantId}] already has a pack binding.",
                        409,
                        [],
                        $error,
                    );
                }
            }

            $this->failures->handle($tenantId, $idempotencyKey, $run, $error);
        }
    }

    private function prepareSchema(string $schema, PackInstallRun $run): void
    {
        $run->mark('prepare_schema');

        if (! $this->schemas->schemaExists($schema)) {
            return;
        }

        $existingTables = $this->schemas->listTables($schema);

        if ($existingTables !== []) {
            throw new RuntimeException(
                "Schema [{$schema}] already exists and contains tables; refusing to overwrite existing data."
            );
        }

        $this->schemas->dropSchema($schema, true);
        $run->log('drop_empty_schema', 'succeeded', $schema);
    }

    private function applySchemaAndDdl(int $tenantId, string $schema, DdlPlan $plan, PackInstallRun $run, ?string $adminConnection): void
    {
        if ($adminConnection === null) {
            $run->mark('create_schema');
            $this->schemas->createTenantSchema($tenantId);
            $run->schemaCreated = true;
            $run->log('create_schema', 'succeeded', $schema);

            $run->mark('execute_ddl');
            $this->ddl->execute($plan);
            $run->log('execute_ddl', 'succeeded', count($plan->statements).' statements');

            return;
        }

        $run->mark('create_schema');
        DB::connection($adminConnection)->transaction(function () use ($tenantId, $schema, $plan, $run, $adminConnection): void {
            $this->schemas->createTenantSchema($tenantId);
            $run->schemaCreated = true;
            $run->log('create_schema', 'succeeded', $schema);

            $run->mark('execute_ddl');
            $this->ddl->execute($plan, $adminConnection);
        });
        $run->log('execute_ddl', 'succeeded', count($plan->statements).' statements');
    }
}
