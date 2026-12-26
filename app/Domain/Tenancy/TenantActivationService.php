<?php

namespace App\Domain\Tenancy;

use App\Domain\Audit\OperationLogger;
use App\Domain\Pack\PackHealthChecker;
use App\Domain\Pack\PackInstaller;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackManifestHydrator;
use App\Domain\Pack\PackOperationService;
use App\Domain\Pack\PathRedactor;
use App\Models\PackOperationRecord;
use App\Models\PackRegistry;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * INIT9 activation gate and bootstrap report: activation runs the full
 * PackHealthChecker first and refuses to flip B5/B1 when health fails; a
 * successful activation delegates to PackInstaller::activate (self-check,
 * status flip and B12 audit in one transaction). Repeating activation on an
 * already-active tenant is idempotent and writes no extra audit row.
 */
final class TenantActivationService
{
    public function __construct(
        private readonly PackHealthChecker $health,
        private readonly PackInstaller $installer,
        private readonly PackOperationService $operations,
        private readonly TenantPackParamsService $params,
        private readonly OperationLogger $logger,
        private readonly PathRedactor $paths,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws PackInstallException
     */
    public function activate(int $tenantId, int $actorId): array
    {
        $tenant = SysTenant::query()->find($tenantId);

        if (! $tenant instanceof SysTenant) {
            throw new PackInstallException(
                PackInstallException::PACK_NOT_FOUND,
                "Tenant [{$tenantId}] was not found.",
                404,
            );
        }

        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id')
            ->first();

        if ($tenant->status === 'active' && $binding instanceof TenantPackBinding && $binding->binding_status === 'active') {
            return [
                'tenant' => $this->tenantSummary($tenant),
                'binding' => $this->bindingSummary($binding),
                'health' => $this->health->check($tenantId),
                'activation' => [
                    'activated' => true,
                    'idempotent' => true,
                    'activated_at' => $binding->activated_at?->toIso8601String(),
                ],
            ];
        }

        $health = $this->health->check($tenantId);

        if (! $health['ok']) {
            $this->logFailedActivation($tenant, $binding, $health['errors'], $actorId);

            throw new PackInstallException(
                PackInstallException::PACK_SELF_CHECK_FAILED,
                'Pack self-check failed before activation.',
                422,
                $health['errors'],
            );
        }

        $binding = $this->installer->activate($tenantId, $actorId);
        $tenant->refresh();

        return [
            'tenant' => $this->tenantSummary($tenant),
            'binding' => $this->bindingSummary($binding),
            'health' => $health,
            'activation' => [
                'activated' => true,
                'idempotent' => false,
                'activated_at' => $binding->activated_at?->toIso8601String(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws PackInstallException
     */
    public function bootstrapReport(int $tenantId): array
    {
        $tenant = SysTenant::query()->find($tenantId);

        if (! $tenant instanceof SysTenant) {
            throw new PackInstallException(
                PackInstallException::PACK_NOT_FOUND,
                "Tenant [{$tenantId}] was not found.",
                404,
            );
        }

        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id')
            ->first();
        $operation = PackOperationRecord::query()
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id')
            ->first();
        $health = $this->health->check($tenantId);
        $effective = $this->params->effectiveSummary($tenantId, $tenant);

        return (array) $this->paths->redact([
            'tenant' => $this->tenantSummary($tenant) + [
                'data_region' => $tenant->data_region,
            ],
            'pack' => $this->packSummary($binding),
            'binding' => $binding instanceof TenantPackBinding ? $this->bindingSummary($binding) + [
                'schema_name' => $binding->schema_name,
                'config_keys' => $this->configKeys($binding),
            ] : null,
            'operation' => $operation instanceof PackOperationRecord ? $this->operations->serialize($operation) : null,
            'health' => $health,
            'activation' => [
                'activated' => $tenant->status === 'active',
                'tenant_status' => $tenant->status,
                'activated_at' => $binding?->activated_at?->toIso8601String(),
            ],
            'params' => $effective,
            'generated_at' => Carbon::now()->toIso8601String(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function packSummary(?TenantPackBinding $binding): ?array
    {
        if (! $binding instanceof TenantPackBinding) {
            return null;
        }

        $row = PackRegistry::query()
            ->where('pack_id', $binding->pack_id)
            ->where('version', $binding->pack_version)
            ->first();
        $snapshot = is_array($binding->config_snapshot) ? $binding->config_snapshot : [];
        $summary = [
            'pack_id' => $binding->pack_id,
            'version' => $binding->pack_version,
            'name' => $row instanceof PackRegistry ? $row->name : $binding->pack_id,
            'description' => '',
            'main_object' => null,
            'manifest_checksum' => is_string($snapshot['manifest_checksum'] ?? null)
                ? $snapshot['manifest_checksum']
                : $row?->manifest_checksum,
            'published_at' => $row?->published_at?->toIso8601String(),
        ];

        if ($row instanceof PackRegistry) {
            try {
                $manifest = PackManifestHydrator::hydrate($row);
                $summary['description'] = $manifest->description;
                $summary['main_object'] = $manifest->mainObject;
                $summary['main_entity'] = $manifest->mainObject['entity'];
                $summary['resources'] = [
                    'tables' => count($manifest->entities()),
                    'roles' => count($manifest->roles()),
                    'forms' => count($manifest->forms()),
                    'automations' => count($manifest->automations()),
                    'agents' => count($manifest->agents()),
                    'dashboards' => count($manifest->dashboards()),
                    'dictionaries' => count($manifest->dictionaries()),
                ];
            } catch (Throwable) {
                // Report the binding-level summary even when the registry manifest cannot be hydrated.
            }
        }

        return $summary;
    }

    /**
     * @return list<string>
     */
    private function configKeys(TenantPackBinding $binding): array
    {
        $snapshot = is_array($binding->config_snapshot) ? $binding->config_snapshot : [];
        $params = is_array($snapshot['params'] ?? null) ? $snapshot['params'] : [];
        $config = is_array($params['config'] ?? null) ? $params['config'] : [];

        return array_map('strval', array_keys($config));
    }

    /**
     * @param  list<string>  $healthErrors
     */
    private function logFailedActivation(SysTenant $tenant, ?TenantPackBinding $binding, array $healthErrors, int $actorId): void
    {
        try {
            $overrides = ['tenant_id' => $tenant->id];

            if ($binding instanceof TenantPackBinding) {
                $overrides['pack_id'] = $binding->pack_id;
                $overrides['pack_version'] = $binding->pack_version;
            }

            if ($actorId > 0) {
                $overrides['actor_type'] = 'human';
                $overrides['actor_id'] = $actorId;
            }

            $this->logger->error(
                action: 'tenant.activate',
                objectType: 'sys_tenant',
                reason: PackInstallException::PACK_SELF_CHECK_FAILED,
                objectId: (string) $tenant->id,
                after: [
                    'tenant_id' => $tenant->id,
                    'ok' => false,
                    'errors_count' => count($healthErrors),
                    'errors' => array_slice($healthErrors, 0, 20),
                ],
                overrides: $overrides,
            );
        } catch (Throwable) {
            // Audit failures must not mask the self-check error response.
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function tenantSummary(SysTenant $tenant): array
    {
        return [
            'id' => $tenant->id,
            'tenant_code' => $tenant->tenant_code,
            'name' => $tenant->name,
            'status' => $tenant->status,
            'timezone' => $tenant->timezone,
            'locale' => $tenant->locale,
            'current_pack_id' => $tenant->current_pack_id,
            'current_pack_version' => $tenant->current_pack_version,
            'created_at' => $tenant->created_at->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function bindingSummary(TenantPackBinding $binding): array
    {
        return [
            'id' => $binding->id,
            'tenant_id' => $binding->tenant_id,
            'pack_id' => $binding->pack_id,
            'pack_version' => $binding->pack_version,
            'binding_status' => $binding->binding_status,
            'schema_name' => $binding->schema_name,
            'installed_at' => $binding->installed_at?->toIso8601String(),
            'activated_at' => $binding->activated_at?->toIso8601String(),
            'archived_at' => $binding->archived_at?->toIso8601String(),
        ];
    }
}
