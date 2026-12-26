<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Pack\PackOperationService;
use App\Domain\Pack\PackSwitchService;
use App\Domain\Tenancy\TenantAccess;
use App\Http\Controllers\Api\V1\Admin\Concerns\AdminRequestHelpers;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\PackOperationRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Admin controlled pack switch endpoints (SW1-SW10):
 * create, impact preview, dual approval/reject, freeze, snapshot, archive,
 * install, mapping preview/record, activate and explicit rollback.
 */
class PackSwitchAdminController extends Controller
{
    use AdminRequestHelpers;

    private const PACK_ID_RULE = 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]{0,31}$/';

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly PackSwitchService $switches,
        private readonly PackOperationService $operations,
    ) {}

    public function create(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:pack:switch', 'pack');
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        $data = $request->validate([
            'target_pack_id' => ['required', 'string', 'max:32', self::PACK_ID_RULE],
            'target_version' => ['sometimes', 'nullable', 'string', 'max:20'],
            'version' => ['sometimes', 'nullable', 'string', 'max:20'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'mapping' => ['sometimes', 'nullable', 'array'],
            'idempotency_key' => ['required', 'string', 'max:128'],
        ]);

        $result = $this->switches->create(
            (int) $tenant->id,
            [
                'target_pack_id' => (string) $data['target_pack_id'],
                'target_version' => $data['target_version'] ?? $data['version'] ?? null,
                'reason' => $data['reason'] ?? null,
                'mapping' => $data['mapping'] ?? null,
                'idempotency_key' => (string) $data['idempotency_key'],
            ],
            (int) $user->id,
        );

        $payload = $this->operationData($result['record']);
        $payload['replayed'] = $result['replayed'];
        $payload['idempotency_key'] = $result['record']->idempotency_key;
        $payload['approval_required'] = $result['record']->status === 'pending';

        return ApiResponse::success($request, $payload);
    }

    public function impact(Request $request, string $id, string $opId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:pack:read', 'pack');
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        $report = $this->switches->impact((int) $tenant->id, $this->routeId($opId, 'Pack switch operation'), (int) $user->id);

        return ApiResponse::success($request, $report);
    }

    public function approve(Request $request, string $id, string $opId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        $data = $request->validate([
            'comment' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);
        $comment = $data['comment'] ?? $data['reason'] ?? null;

        $result = $this->switches->approve(
            $user,
            (int) $tenant->id,
            $this->routeId($opId, 'Pack switch operation'),
            is_string($comment) ? $comment : null,
        );

        return ApiResponse::success($request, $this->approvalData($result));
    }

    public function reject(Request $request, string $id, string $opId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        $data = $request->validate([
            'comment' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);
        $comment = $data['comment'] ?? $data['reason'] ?? null;

        $result = $this->switches->reject(
            $user,
            (int) $tenant->id,
            $this->routeId($opId, 'Pack switch operation'),
            is_string($comment) ? $comment : null,
        );

        return ApiResponse::success($request, $this->approvalData($result));
    }

    public function freeze(Request $request, string $id, string $opId): JsonResponse
    {
        return $this->step($request, $id, $opId, 'admin:pack:switch', 'freeze');
    }

    public function snapshot(Request $request, string $id, string $opId): JsonResponse
    {
        return $this->step($request, $id, $opId, 'admin:pack:switch', 'snapshot');
    }

    public function archive(Request $request, string $id, string $opId): JsonResponse
    {
        return $this->step($request, $id, $opId, 'admin:pack:switch', 'archive');
    }

    public function install(Request $request, string $id, string $opId): JsonResponse
    {
        return $this->step($request, $id, $opId, 'admin:pack:install', 'install');
    }

    public function activate(Request $request, string $id, string $opId): JsonResponse
    {
        return $this->step($request, $id, $opId, 'admin:pack:switch', 'activate');
    }

    public function rollback(Request $request, string $id, string $opId): JsonResponse
    {
        return $this->step($request, $id, $opId, 'admin:pack:switch', 'rollback');
    }

    public function mappingPreview(Request $request, string $id, string $opId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:pack:read', 'pack');
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        $preview = $this->switches->mappingPreview(
            (int) $tenant->id,
            $this->routeId($opId, 'Pack switch operation'),
            (int) $user->id,
        );

        return ApiResponse::success($request, $preview);
    }

    public function mapping(Request $request, string $id, string $opId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:pack:switch', 'pack');
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        $data = $request->validate([
            'mapping' => ['sometimes', 'nullable', 'array'],
        ]);
        $mapping = $data['mapping'] ?? $request->input('mapping');
        $mapping = is_array($mapping) ? $mapping : null;

        $result = $this->switches->mapping(
            (int) $tenant->id,
            $this->routeId($opId, 'Pack switch operation'),
            $mapping,
            (int) $user->id,
        );

        return ApiResponse::success($request, $result);
    }

    private function step(Request $request, string $id, string $opId, string $permission, string $action): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, $permission, 'pack');
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);
        $op = $this->routeId($opId, 'Pack switch operation');

        $record = match ($action) {
            'freeze' => $this->switches->freeze((int) $tenant->id, $op, (int) $user->id),
            'snapshot' => $this->switches->snapshot((int) $tenant->id, $op, (int) $user->id),
            'archive' => $this->switches->archive((int) $tenant->id, $op, (int) $user->id),
            'install' => $this->switches->install((int) $tenant->id, $op, (int) $user->id),
            'activate' => $this->switches->activate((int) $tenant->id, $op, (int) $user->id),
            'rollback' => $this->switches->rollback((int) $tenant->id, $op, (int) $user->id),
            default => throw new InvalidArgumentException("Unsupported switch action [{$action}]."),
        };

        return ApiResponse::success($request, $this->operationData($record));
    }

    /**
     * @return array<string, mixed>
     */
    private function operationData(PackOperationRecord $record): array
    {
        $serialized = $this->operations->serialize($record);

        return [
            'operation_id' => $record->id,
            'status' => $record->status,
            'tenant_id' => $record->tenant_id,
            'from_pack_id' => $record->from_pack_id,
            'from_version' => $record->from_version,
            'to_pack_id' => $record->to_pack_id,
            'to_version' => $record->to_version,
            'pack_id' => $record->to_pack_id,
            'version' => $record->to_version,
            'rollback_point' => $serialized['rollback_point'] ?? null,
            'operation' => $serialized,
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function approvalData(array $result): array
    {
        $record = $result['operation'] ?? null;
        if (! $record instanceof PackOperationRecord) {
            return $result;
        }

        return [
            'operation_id' => $record->id,
            'status' => $record->status,
            'tenant_id' => $record->tenant_id,
            'role' => $result['role'] ?? null,
            'approved' => $result['approved'] ?? false,
            'rejected' => $result['rejected'] ?? false,
            'approval_id' => $result['approval_id'] ?? null,
            'approvals' => $result['approvals'] ?? [],
            'remaining_roles' => $result['remaining_roles'] ?? [],
            'operation' => $this->operations->serialize($record),
        ];
    }
}
