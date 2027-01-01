<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\TenantOverrideService;
use App\Domain\Pack\TenantOverrideValidator;
use App\Domain\Tenancy\TenantAccess;
use App\Http\Controllers\Api\V1\Admin\Concerns\AdminRequestHelpers;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\SysUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin tenant override endpoints: validated CRUD plus submit/approve/reject/
 * activate/rollback workflow for tenant_pack_override.
 */
class PackOverrideAdminController extends Controller
{
    use AdminRequestHelpers;

    private const READ_PERMISSIONS = ['admin:pack:read', 'admin:config:read'];

    private const WRITE_PERMISSIONS = ['admin:pack:upgrade', 'admin:config:update'];

    private const APPROVE_PERMISSIONS = ['admin:override:approve', 'admin:pack:upgrade', 'admin:config:update'];

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly TenantOverrideService $overrides,
    ) {}

    public function index(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->authorizeAny($user, self::READ_PERMISSIONS);
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        $data = $request->validate([
            'override_type' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', TenantOverrideValidator::ALLOWED_TYPES)],
            'status' => ['sometimes', 'nullable', 'string', 'in:draft,pending_approval,effective,rolled_back'],
        ]);
        $type = is_string($data['override_type'] ?? null) ? $data['override_type'] : null;
        $status = is_string($data['status'] ?? null) ? $data['status'] : null;
        $rows = $this->overrides->list($tenant->id, $type, $status);

        return ApiResponse::success($request, ['overrides' => $rows, 'count' => count($rows)]);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->authorizeAny($user, self::WRITE_PERMISSIONS);
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);
        $input = $request->validate($this->payloadRules(true));

        $row = $this->overrides->create($tenant->id, $input, (int) $user->id);

        return ApiResponse::success($request, $this->overrides->serialize($row));
    }

    public function show(Request $request, string $id, string $overrideId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->authorizeAny($user, self::READ_PERMISSIONS);
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);
        $row = $this->overrides->find($tenant->id, $this->routeId($overrideId, 'Tenant override'));

        return ApiResponse::success($request, $this->overrides->serialize($row));
    }

    public function update(Request $request, string $id, string $overrideId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->authorizeAny($user, self::WRITE_PERMISSIONS);
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);
        $target = $this->routeId($overrideId, 'Tenant override');
        $input = $request->validate([
            'override_json' => ['required', 'array'],
        ]);

        $row = $this->overrides->update($tenant->id, $target, $input, (int) $user->id);

        return ApiResponse::success($request, $this->overrides->serialize($row));
    }

    public function destroy(Request $request, string $id, string $overrideId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->authorizeAny($user, self::WRITE_PERMISSIONS);
        $this->requireConfirmation($request);
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);
        $target = $this->routeId($overrideId, 'Tenant override');
        $this->overrides->deleteDraft($tenant->id, $target, (int) $user->id);

        return ApiResponse::success($request, ['deleted' => true, 'id' => $target, 'tenant_id' => $tenant->id]);
    }

    public function submit(Request $request, string $id, string $overrideId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->authorizeAny($user, self::WRITE_PERMISSIONS);
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        return $this->workflow($request, $tenant->id, $overrideId, 'submit', $user);
    }

    public function approve(Request $request, string $id, string $overrideId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->authorizeAny($user, self::APPROVE_PERMISSIONS);
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        return $this->workflow($request, $tenant->id, $overrideId, 'approve', $user);
    }

    public function activate(Request $request, string $id, string $overrideId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->authorizeAny($user, self::APPROVE_PERMISSIONS);
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        // The B20 status set has no separate "approved" state; activation is approval.
        return $this->workflow($request, $tenant->id, $overrideId, 'approve', $user);
    }

    public function reject(Request $request, string $id, string $overrideId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->authorizeAny($user, self::APPROVE_PERMISSIONS);
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        return $this->workflow($request, $tenant->id, $overrideId, 'reject', $user);
    }

    public function rollback(Request $request, string $id, string $overrideId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->authorizeAny($user, self::WRITE_PERMISSIONS);
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);
        $target = $this->routeId($overrideId, 'Tenant override');

        $result = $this->overrides->rollback($tenant->id, $target, (int) $user->id);

        return ApiResponse::success($request, [
            'override' => $this->overrides->serialize($result['override']),
            'restored_override_id' => $result['restored_override_id'],
        ]);
    }

    private function workflow(Request $request, int $tenantId, string $overrideId, string $action, SysUser $user): JsonResponse
    {
        $target = $this->routeId($overrideId, 'Tenant override');
        $row = match ($action) {
            'submit' => $this->overrides->submit($tenantId, $target, (int) $user->id),
            'approve' => $this->overrides->approve($tenantId, $target, (int) $user->id),
            'reject' => $this->overrides->reject($tenantId, $target, (int) $user->id),
            default => throw new PackInstallException(PackInstallException::PACK_OVERRIDE_NOT_FOUND, 'Unknown override action.', 404),
        };

        return ApiResponse::success($request, $this->overrides->serialize($row));
    }

    /**
     * @return array<string, list<string>>
     */
    private function payloadRules(bool $creating): array
    {
        $rules = [
            'override_json' => ['required', 'array'],
        ];
        if ($creating) {
            $rules['override_type'] = ['required', 'string', 'in:'.implode(',', TenantOverrideValidator::ALLOWED_TYPES)];
            $rules['target_ref'] = ['required', 'string', 'max:128'];
        }

        return $rules;
    }

    /**
     * @param  list<string>  $actions
     */
    private function authorizeAny(SysUser $user, array $actions): void
    {
        foreach ($actions as $action) {
            if ($this->permissions->can($user, $action, 'pack')) {
                return;
            }
        }

        $this->permissions->authorize($user, $actions[0], 'pack');
    }
}
