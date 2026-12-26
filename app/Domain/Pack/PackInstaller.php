<?php

namespace App\Domain\Pack;

use App\Models\PackOperationRecord;
use App\Models\TenantPackBinding;

/**
 * Public entry point for pack preview, install and activation
 * (design 01 §3.2-§3.3, §8).
 *
 * - preview() reports compatibility, DDL summary, resources, defaults and a
 *   rollback plan without persistent side effects (temporary preview schema is
 *   rolled back and dropped).
 * - install() executes under a transaction-scoped advisory lock keyed by
 *   tenant, keeps B5 installing and B6 succeeded, and compensates schema +
 *   binding before persisting a failed B6 when execution fails.
 * - activate() self-checks the schema and flips B5/B1 to active with B12 audit.
 *
 * PackSnapshot generation, upgrade/switch/archive and the override layer are
 * P4 concerns and are intentionally not implemented here.
 *
 * @phpstan-import-type PreviewReport from PackInstallSupport
 */
class PackInstaller
{
    public function __construct(
        private readonly PackInstallPreviewer $previewer,
        private readonly PackInstallExecutor $executor,
        private readonly PackInstallActivator $activator,
    ) {}

    /**
     * @return PreviewReport
     *
     * @throws PackInstallException
     */
    public function preview(int $tenantId, string $packId, ?string $version = null): array
    {
        return $this->previewer->preview($tenantId, $packId, $version);
    }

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
        return $this->executor->install($tenantId, $packId, $version, $params, $idempotencyKey, $requestedBy);
    }

    /**
     * @throws PackInstallException
     */
    public function activate(int $tenantId, ?int $actorId = null): TenantPackBinding
    {
        return $this->activator->activate($tenantId, $actorId);
    }
}
