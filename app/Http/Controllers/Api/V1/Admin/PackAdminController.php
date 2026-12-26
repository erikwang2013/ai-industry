<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Pack\PackCatalogService;
use App\Domain\Pack\PackHealthChecker;
use App\Domain\Pack\PackInstaller;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackOperationService;
use App\Domain\Pack\TenantPackInstallService;
use App\Domain\Tenancy\TenantAccess;
use App\Http\Controllers\Api\V1\Admin\Concerns\AdminRequestHelpers;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin pack wizard endpoints: INIT2 catalogue, INIT3 preview, INIT5 install
 * confirmation, INIT6 operation progress and INIT8 health self-check.
 */
class PackAdminController extends Controller
{
    use AdminRequestHelpers;

    private const PACK_ID_RULE = 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/';

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly PackCatalogService $catalog,
        private readonly PackInstaller $installer,
        private readonly TenantPackInstallService $installs,
        private readonly PackOperationService $operations,
        private readonly PackHealthChecker $health,
        private readonly OperationLogger $logger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:pack:read', 'pack');

        $data = $request->validate([
            'status' => ['sometimes', 'string', 'in:draft,validated,published,deprecated'],
        ]);
        $status = is_string($data['status'] ?? null) ? $data['status'] : 'published';
        $packs = $this->catalog->list($status);

        return ApiResponse::success($request, [
            'packs' => $packs,
            'count' => count($packs),
        ]);
    }

    public function show(Request $request, string $packId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:pack:read', 'pack');

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/', $packId) !== 1) {
            throw new PackInstallException(
                PackInstallException::PACK_NOT_FOUND,
                "Published pack [{$packId}] was not found.",
                404,
            );
        }

        $data = $request->validate([
            'version' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);
        $version = is_string($data['version'] ?? null) && trim($data['version']) !== ''
            ? trim($data['version'])
            : null;

        return ApiResponse::success($request, $this->catalog->show($packId, $version));
    }

    public function preview(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:pack:read', 'pack');
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        $data = $request->validate([
            'pack_id' => ['required', 'string', 'max:32', self::PACK_ID_RULE],
            'version' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);
        $version = is_string($data['version'] ?? null) && trim($data['version']) !== ''
            ? trim($data['version'])
            : null;

        $report = $this->installer->preview($tenant->id, (string) $data['pack_id'], $version);
        // Design 01 §3.2 names the rollback list "rollback_plan"; keep the field and expose a "rollbacks" alias.
        $report['rollbacks'] = $report['rollback_plan'];

        $overrides = [
            'tenant_id' => $tenant->id,
            'pack_id' => $report['pack']['pack_id'],
            'pack_version' => $report['pack']['version'],
        ];

        if ((int) $user->id > 0) {
            $overrides['actor_type'] = 'human';
            $overrides['actor_id'] = (int) $user->id;
        }

        $this->logger->log(
            action: 'pack.preview',
            objectType: 'sys_tenant',
            objectId: (string) $tenant->id,
            before: null,
            after: [
                'tenant_id' => $tenant->id,
                'pack_id' => $report['pack']['pack_id'],
                'version' => $report['pack']['version'],
                'compatible' => $report['compatible'],
                'conflicts_count' => count($report['conflicts']),
                'checksum' => $report['pack']['checksum'],
            ],
            overrides: $overrides,
        );

        return ApiResponse::success($request, $report);
    }

    public function install(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:pack:install', 'pack');
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        $data = $request->validate([
            'pack_id' => ['required', 'string', 'max:32', self::PACK_ID_RULE],
            'version' => ['sometimes', 'nullable', 'string', 'max:20'],
            'params' => ['sometimes', 'nullable', 'array'],
            'idempotency_key' => ['required', 'string', 'max:128'],
            'confirmed' => ['sometimes', 'accepted'],
        ]);
        $params = is_array($data['params'] ?? null) ? $data['params'] : [];
        $result = $this->installs->confirm($tenant, [
            'pack_id' => $data['pack_id'],
            'version' => $data['version'] ?? null,
            'params' => $params,
            'idempotency_key' => $data['idempotency_key'],
        ], (int) $user->id);
        $record = $result['operation'];

        return ApiResponse::success($request, [
            'operation_id' => $record->id,
            'status' => $record->status,
            'tenant_id' => $record->tenant_id,
            'pack_id' => $record->to_pack_id,
            'version' => $record->to_version,
            'idempotency_key' => $record->idempotency_key,
            'confirmed_by' => $result['replayed'] ? $record->requested_by : (int) $user->id,
            'confirmed_at' => $record->created_at->toIso8601String(),
            'replayed' => $result['replayed'],
            'operation' => $this->operations->serialize($record),
        ]);
    }

    public function operation(Request $request, string $opId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:pack:read', 'pack');
        $record = $this->operations->findVisible($this->routeId($opId, 'Pack operation'), $user);

        return ApiResponse::success($request, $this->operations->serialize($record));
    }

    public function health(Request $request, string $opId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:pack:read', 'pack');
        $record = $this->operations->findVisible($this->routeId($opId, 'Pack operation'), $user);
        $report = $this->health->check($record->tenant_id);

        $overrides = [
            'tenant_id' => $record->tenant_id,
            'pack_id' => $record->to_pack_id,
            'pack_version' => $record->to_version,
        ];

        if ((int) $user->id > 0) {
            $overrides['actor_type'] = 'human';
            $overrides['actor_id'] = (int) $user->id;
        }

        $this->logger->log(
            action: 'pack.health',
            objectType: 'pack_operation_record',
            objectId: (string) $record->id,
            before: null,
            after: [
                'operation_id' => $record->id,
                'tenant_id' => $record->tenant_id,
                'ok' => $report['ok'],
                'errors_count' => count($report['errors']),
            ],
            overrides: $overrides,
        );

        return ApiResponse::success($request, $report);
    }
}
