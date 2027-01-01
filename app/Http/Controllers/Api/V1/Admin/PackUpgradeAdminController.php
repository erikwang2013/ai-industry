<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Pack\PackOperationService;
use App\Domain\Pack\PackUpgradePreviewer;
use App\Domain\Pack\PackUpgradeService;
use App\Domain\Tenancy\TenantAccess;
use App\Http\Controllers\Api\V1\Admin\Concerns\AdminRequestHelpers;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\PackOperationRecord;
use App\Models\SysUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin same-pack upgrade endpoints: preview, execute and explicit rollback.
 */
class PackUpgradeAdminController extends Controller
{
    use AdminRequestHelpers;

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly PackUpgradePreviewer $previewer,
        private readonly PackUpgradeService $upgrades,
        private readonly PackOperationService $operations,
        private readonly OperationLogger $logger,
    ) {}

    public function preview(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:pack:read', 'pack');
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        $data = $request->validate([
            'to' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);
        $to = is_string($data['to'] ?? null) && trim($data['to']) !== '' ? trim($data['to']) : null;

        $report = $this->previewer->preview($tenant->id, $to);
        $overrides = $this->auditOverrides($tenant->id, $report, $user);
        $this->logger->log(
            action: 'pack.upgrade.preview',
            objectType: 'sys_tenant',
            objectId: (string) $tenant->id,
            before: null,
            after: [
                'tenant_id' => $tenant->id,
                'pack_id' => $report['pack_id'] ?? null,
                'from_version' => $report['from_version'] ?? null,
                'to_version' => $report['to_version'] ?? null,
                'compatible' => $report['compatible'] ?? false,
                'conflicts_count' => is_array($report['conflicts'] ?? null) ? count($report['conflicts']) : 0,
                'risks_count' => is_array($report['risks'] ?? null) ? count($report['risks']) : 0,
                'overrides_checked' => is_array($report['overrides'] ?? null) ? ($report['overrides']['checked'] ?? 0) : 0,
            ],
            overrides: $overrides,
        );

        return ApiResponse::success($request, $report);
    }

    public function upgrade(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:pack:upgrade', 'pack');
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        $data = $request->validate([
            'to' => ['sometimes', 'nullable', 'string', 'max:20'],
            'idempotency_key' => ['required', 'string', 'max:128'],
        ]);
        $to = is_string($data['to'] ?? null) && trim($data['to']) !== '' ? trim($data['to']) : null;
        $key = (string) $data['idempotency_key'];
        $replayed = PackOperationRecord::query()
            ->where('tenant_id', $tenant->id)
            ->where('idempotency_key', $key)
            ->exists();

        $record = $this->upgrades->upgrade($tenant->id, $to, $key, (int) $user->id);

        return ApiResponse::success($request, [
            'operation_id' => $record->id,
            'status' => $record->status,
            'tenant_id' => $record->tenant_id,
            'pack_id' => $record->to_pack_id,
            'from_version' => $record->from_version,
            'version' => $record->to_version,
            'idempotency_key' => $record->idempotency_key,
            'replayed' => $replayed,
            'operation' => $this->operations->serialize($record),
        ]);
    }

    public function rollback(Request $request, string $opId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:pack:upgrade', 'pack');
        $visible = $this->operations->findVisible($this->routeId($opId, 'Pack operation'), $user);

        $record = $this->upgrades->rollback($visible->id, (int) $user->id);

        return ApiResponse::success($request, [
            'operation_id' => $record->id,
            'status' => $record->status,
            'tenant_id' => $record->tenant_id,
            'pack_id' => $record->from_pack_id,
            'version' => $record->from_version,
            'rollback_point' => $record->rollback_point,
            'operation' => $this->operations->serialize($record),
        ]);
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function auditOverrides(int $tenantId, array $report, SysUser $user): array
    {
        $overrides = ['tenant_id' => $tenantId];
        if (is_string($report['pack_id'] ?? null)) {
            $overrides['pack_id'] = $report['pack_id'];
        }
        if (is_string($report['to_version'] ?? null)) {
            $overrides['pack_version'] = $report['to_version'];
        }
        if ((int) $user->id > 0) {
            $overrides['actor_type'] = 'human';
            $overrides['actor_id'] = (int) $user->id;
        }

        return $overrides;
    }
}
