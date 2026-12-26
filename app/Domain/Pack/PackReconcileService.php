<?php

namespace App\Domain\Pack;

use App\Domain\Audit\OperationLogger;
use App\Models\SysTenant;
use Illuminate\Support\Carbon;

/**
 * Daily read-only reconcile: runs drift inspection for active/frozen tenants,
 * records a B12 audit entry per tenant and never mutates tenant state.
 */
final class PackReconcileService
{
    public function __construct(
        private readonly PackDriftService $drift,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function reconcile(?int $tenantId = null): array
    {
        if ($tenantId !== null) {
            if (! SysTenant::query()->whereKey($tenantId)->exists()) {
                throw new PackInstallException(PackInstallException::PACK_NOT_FOUND, "Tenant [{$tenantId}] was not found.", 404);
            }
            $ids = [$tenantId];
        } else {
            $ids = SysTenant::query()
                ->whereIn('status', ['active', 'frozen'])
                ->orderBy('id')
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
        }

        $tenants = [];
        $drifted = 0;
        foreach ($ids as $id) {
            $report = $this->drift->check($id);
            $ok = $report['ok'] === true;
            if (! $ok) {
                $drifted++;
            }
            $drifts = is_array($report['drifts'] ?? null) ? $report['drifts'] : [];
            $sections = [];
            foreach ($drifts as $drift) {
                $section = is_string($drift['section'] ?? null) ? $drift['section'] : 'unknown';
                if (! in_array($section, $sections, true)) {
                    $sections[] = $section;
                }
            }
            $summary = [
                'tenant_id' => $id,
                'pack_id' => $report['pack_id'] ?? null,
                'pack_version' => $report['pack_version'] ?? null,
                'binding_status' => $report['binding_status'] ?? null,
                'ok' => $ok,
                'severity' => $report['severity'],
                'drift_count' => count($drifts),
                'drift_sections' => $sections,
            ];

            $overrides = ['tenant_id' => $id];
            if (is_string($summary['pack_id'])) {
                $overrides['pack_id'] = $summary['pack_id'];
            }
            if (is_string($summary['pack_version'])) {
                $overrides['pack_version'] = $summary['pack_version'];
            }
            $this->logger->log(
                action: 'pack.reconcile',
                objectType: 'sys_tenant',
                objectId: (string) $id,
                before: null,
                after: $summary,
                result: $ok ? 'success' : 'error',
                reason: $ok ? null : 'drift_detected',
                overrides: $overrides,
            );

            $tenants[] = $summary + ['drifts' => $drifts];
        }

        return [
            'ok' => $drifted === 0,
            'checked' => count($tenants),
            'drifted' => $drifted,
            'tenants' => $tenants,
            'checked_at' => Carbon::now()->toIso8601String(),
        ];
    }
}
