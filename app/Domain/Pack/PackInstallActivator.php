<?php

namespace App\Domain\Pack;

use App\Domain\Audit\OperationLogger;
use App\Domain\Tenancy\SchemaManager;
use App\Models\PackInstalledAsset;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Activates an installed pack binding after a schema/table self-check.
 *
 * Installing -> self-check -> B5 active + B1 active/current pack + B12 audit in
 * one transaction. Already active binding with active tenant is idempotent.
 */
final class PackInstallActivator
{
    public function __construct(
        private readonly SchemaManager $schemas,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @throws PackInstallException
     */
    public function activate(int $tenantId, ?int $actorId = null): TenantPackBinding
    {
        return DB::transaction(function () use ($tenantId, $actorId): TenantPackBinding {
            $binding = TenantPackBinding::query()
                ->where('tenant_id', $tenantId)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($binding === null) {
                throw new PackInstallException(
                    PackInstallException::PACK_SELF_CHECK_FAILED,
                    "Tenant [{$tenantId}] has no pack binding to activate.",
                    422,
                    ["No pack binding found for tenant [{$tenantId}]."],
                );
            }

            $tenant = SysTenant::query()->whereKey($tenantId)->lockForUpdate()->first();

            if ($tenant === null) {
                throw new PackInstallException(
                    PackInstallException::PACK_SELF_CHECK_FAILED,
                    "Tenant [{$tenantId}] was not found.",
                    422,
                    ["Tenant [{$tenantId}] does not exist."],
                );
            }

            if ($binding->binding_status === 'active') {
                if ($tenant->status === 'active') {
                    return $binding;
                }

                throw new PackInstallException(
                    PackInstallException::PACK_TENANT_NOT_PROVISIONING,
                    "Binding is active but tenant [{$tenantId}] status is [{$tenant->status}], not active.",
                    409,
                    ["Tenant status [{$tenant->status}] is not active."],
                );
            }

            if ($binding->binding_status !== 'installing') {
                throw new PackInstallException(
                    PackInstallException::PACK_TENANT_NOT_PROVISIONING,
                    "Binding [{$binding->id}] status [{$binding->binding_status}] cannot be activated.",
                    409,
                    ["Binding status [{$binding->binding_status}] is not activating."],
                );
            }

            if ($tenant->status !== 'provisioning') {
                throw new PackInstallException(
                    PackInstallException::PACK_TENANT_NOT_PROVISIONING,
                    "Tenant [{$tenantId}] status [{$tenant->status}] must be provisioning before activation.",
                    409,
                    ["Tenant status [{$tenant->status}] is not provisioning."],
                );
            }

            $issues = $this->selfCheck($tenantId, $binding);

            if ($issues !== []) {
                throw new PackInstallException(
                    PackInstallException::PACK_SELF_CHECK_FAILED,
                    'Pack self-check failed before activation.',
                    422,
                    $issues,
                );
            }

            $before = [
                'binding_status' => $binding->binding_status,
                'activated_at' => $binding->activated_at?->toIso8601String(),
                'tenant_status' => $tenant->status,
                'current_pack_id' => $tenant->current_pack_id,
                'current_pack_version' => $tenant->current_pack_version,
            ];

            $now = Carbon::now();
            $binding->binding_status = 'active';
            $binding->activated_at = $now;
            $binding->save();

            $tenant->status = 'active';
            $tenant->current_pack_id = $binding->pack_id;
            $tenant->current_pack_version = $binding->pack_version;
            $tenant->save();

            $overrides = [
                'tenant_id' => $tenantId,
                'pack_id' => $binding->pack_id,
                'pack_version' => $binding->pack_version,
            ];

            if ($actorId !== null) {
                $overrides['actor_type'] = 'human';
                $overrides['actor_id'] = $actorId;
            }

            $this->logger->log(
                action: 'pack.activate',
                objectType: 'tenant_pack_binding',
                objectId: (string) $binding->id,
                before: $before,
                after: [
                    'binding_status' => 'active',
                    'activated_at' => $now->toIso8601String(),
                    'tenant_status' => 'active',
                    'current_pack_id' => $binding->pack_id,
                    'current_pack_version' => $binding->pack_version,
                ],
                overrides: $overrides,
            );

            return $binding->refresh();
        });
    }

    /**
     * @return list<string>
     */
    private function selfCheck(int $tenantId, TenantPackBinding $binding): array
    {
        $issues = [];
        $expectedSchema = $this->schemas->tenantSchema($tenantId);

        if ($binding->schema_name !== $expectedSchema) {
            $issues[] = "Binding schema [{$binding->schema_name}] does not match tenant schema [{$expectedSchema}].";
        }

        if (! $this->schemas->schemaExists($expectedSchema)) {
            $issues[] = "Schema [{$expectedSchema}] does not exist.";

            return $issues;
        }

        $existingTables = $this->schemas->listTables($expectedSchema);
        $expectedTables = PackInstalledAsset::query()
            ->where('tenant_id', $tenantId)
            ->where('pack_id', $binding->pack_id)
            ->where('pack_version', $binding->pack_version)
            ->where('asset_type', 'table')
            ->orderBy('asset_key')
            ->pluck('asset_key')
            ->all();

        foreach ($expectedTables as $table) {
            if (is_string($table) && ! in_array($table, $existingTables, true)) {
                $issues[] = "Missing table [{$table}] in schema [{$expectedSchema}].";
            }
        }

        return $issues;
    }
}
