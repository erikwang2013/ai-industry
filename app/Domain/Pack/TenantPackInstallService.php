<?php

namespace App\Domain\Pack;

use App\Domain\Audit\OperationLogger;
use App\Domain\Config\ConfigService;
use App\Domain\Config\ConfigValidationException;
use App\Jobs\PackInstallJob;
use App\Models\PackOperationRecord;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * INIT5 install confirmation: validates the idempotency key, tenant/pack
 * compatibility and install-time config params, records a pending B6
 * operation plus B12 confirmation audit, then dispatches PackInstallJob.
 * Replaying the same idempotency key returns the existing operation without
 * reinstalling or re-dispatching.
 */
final class TenantPackInstallService
{
    public function __construct(
        private readonly PackInstallSupport $support,
        private readonly ConfigService $config,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{operation: PackOperationRecord, replayed: bool}
     *
     * @throws PackInstallException
     * @throws ValidationException
     */
    public function confirm(SysTenant $tenant, array $input, int $actorId): array
    {
        $packId = is_string($input['pack_id'] ?? null) ? trim($input['pack_id']) : '';
        $version = is_string($input['version'] ?? null) && trim($input['version']) !== ''
            ? trim($input['version'])
            : null;
        $params = is_array($input['params'] ?? null) ? $input['params'] : [];
        $idempotencyKey = is_string($input['idempotency_key'] ?? null) ? trim($input['idempotency_key']) : '';

        $this->support->assertIdempotencyKey($idempotencyKey);

        if ($packId === '') {
            throw ValidationException::withMessages(['pack_id' => ['pack_id is required.']]);
        }

        $existing = PackOperationRecord::query()
            ->where('tenant_id', $tenant->id)->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing instanceof PackOperationRecord) {
            return [
                'operation' => $this->support->resolveExisting($existing, $tenant->id, $packId, $version),
                'replayed' => true,
            ];
        }

        if ($tenant->status !== 'provisioning') {
            throw new PackInstallException(
                PackInstallException::PACK_TENANT_NOT_PROVISIONING,
                "Tenant [{$tenant->id}] is not in provisioning status (current: {$tenant->status}).",
                409,
            );
        }

        $activeBinding = TenantPackBinding::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('binding_status', PackInstallSupport::ACTIVE_BINDING_STATUSES)
            ->first();

        if ($activeBinding !== null) {
            throw new PackInstallException(
                PackInstallException::PACK_ALREADY_BOUND,
                "Tenant [{$tenant->id}] already has a pack binding in status [{$activeBinding->binding_status}].",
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

        $this->validateParams($params);
        $confirmedAt = Carbon::now();

        try {
            $replayed = false;
            $record = DB::transaction(function () use ($tenant, $row, $params, $idempotencyKey, $actorId, $confirmedAt, &$replayed): PackOperationRecord {
                $lockedTenant = SysTenant::query()->whereKey($tenant->id)->lockForUpdate()->first();

                if (! $lockedTenant instanceof SysTenant || $lockedTenant->status !== 'provisioning') {
                    $current = $lockedTenant instanceof SysTenant ? $lockedTenant->status : 'missing';
                    throw new PackInstallException(
                        PackInstallException::PACK_TENANT_NOT_PROVISIONING,
                        "Tenant [{$tenant->id}] is not in provisioning status (current: {$current}).",
                        409,
                    );
                }

                $existing = PackOperationRecord::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing instanceof PackOperationRecord) {
                    $replayed = true;

                    return $existing;
                }

                $lockedBinding = TenantPackBinding::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('binding_status', PackInstallSupport::ACTIVE_BINDING_STATUSES)
                    ->lockForUpdate()
                    ->first();

                if ($lockedBinding !== null) {
                    throw new PackInstallException(
                        PackInstallException::PACK_ALREADY_BOUND,
                        "Tenant [{$tenant->id}] already has a pack binding in status [{$lockedBinding->binding_status}].",
                        409,
                    );
                }

                $record = PackOperationRecord::create([
                    'tenant_id' => $tenant->id,
                    'op_type' => 'install',
                    'from_pack_id' => null,
                    'from_version' => null,
                    'to_pack_id' => $row->pack_id,
                    'to_version' => $row->version,
                    'status' => 'pending',
                    'preview_report' => null,
                    'migration_log' => [],
                    'approval_id' => null,
                    'requested_by' => $actorId,
                    'executed_by' => null,
                    'rollback_point' => null,
                    'idempotency_key' => $idempotencyKey,
                    'error_message' => null,
                    'started_at' => null,
                    'finished_at' => null,
                ]);

                $overrides = [
                    'tenant_id' => $tenant->id,
                    'pack_id' => $row->pack_id,
                    'pack_version' => $row->version,
                ];

                if ($actorId > 0) {
                    $overrides['actor_type'] = 'human';
                    $overrides['actor_id'] = $actorId;
                }

                $config = is_array($params['config'] ?? null) ? $params['config'] : [];

                $this->logger->log(
                    action: 'pack.install.confirm',
                    objectType: 'pack_operation_record',
                    objectId: (string) $record->id,
                    before: null,
                    after: [
                        'tenant_id' => $tenant->id,
                        'operation_id' => $record->id,
                        'pack_id' => $row->pack_id,
                        'version' => $row->version,
                        'idempotency_key' => $idempotencyKey,
                        'confirmed_by' => $actorId,
                        'confirmed_at' => $confirmedAt->toIso8601String(),
                        'params_keys' => array_map('strval', array_keys($params)),
                        'config_keys' => array_map('strval', array_keys($config)),
                    ],
                    overrides: $overrides,
                );

                return $record;
            });
        } catch (QueryException $exception) {
            if ($this->support->isUniqueViolation($exception)) {
                $existing = PackOperationRecord::query()
                    ->where('tenant_id', $tenant->id)->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing instanceof PackOperationRecord) {
                    return [
                        'operation' => $this->support->resolveExisting($existing, $tenant->id, $packId, $version),
                        'replayed' => true,
                    ];
                }
            }

            throw $exception;
        }

        if ($replayed) {
            return [
                'operation' => $this->support->resolveExisting($record, $tenant->id, $packId, $version),
                'replayed' => true,
            ];
        }

        PackInstallJob::dispatch(
            $tenant->id,
            $row->pack_id,
            $row->version,
            $params,
            $idempotencyKey,
            $actorId,
        );

        return [
            'operation' => $record->refresh(),
            'replayed' => false,
        ];
    }

    /**
     * Install-time params are passed through to PackInstallMetadataWriter as
     * B14 tenant overrides. LLM provider keys are refused here and in the
     * writer so plaintext API keys never reach B14/audit logs.
     *
     * @param  array<mixed>  $params
     */
    private function validateParams(array $params): void
    {
        if ($params === []) {
            return;
        }

        if (array_is_list($params)) {
            throw ValidationException::withMessages(['params' => ['params must be an object.']]);
        }

        if (! array_key_exists('config', $params)) {
            return;
        }

        $config = $params['config'];

        if (! is_array($config) || ($config !== [] && array_is_list($config))) {
            throw ValidationException::withMessages(['params.config' => ['params.config must be an object mapping config keys to values.']]);
        }

        foreach ($config as $key => $value) {
            if (! is_string($key) || trim($key) === '') {
                throw ValidationException::withMessages(['params.config' => ['params.config keys must be non-empty strings.']]);
            }

            if (str_starts_with($key, 'llm.')) {
                throw ValidationException::withMessages([
                    "params.config.{$key}" => ['LLM configuration must be set through PUT /admin/tenants/{id}/pack-params, not install params.'],
                ]);
            }

            try {
                $this->config->validate($key, $value);
            } catch (ConfigValidationException $exception) {
                throw ValidationException::withMessages(["params.config.{$key}" => [$exception->getMessage()]]);
            }
        }
    }
}
