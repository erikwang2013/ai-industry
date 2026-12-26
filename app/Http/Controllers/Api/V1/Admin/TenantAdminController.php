<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Tenancy\TenantAccess;
use App\Domain\Tenancy\TenantActivationService;
use App\Domain\Tenancy\TenantPackParamsService;
use App\Domain\Tenancy\TenantProvisioningService;
use App\Http\Controllers\Api\V1\Admin\Concerns\AdminRequestHelpers;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Admin tenant initialization endpoints: INIT1 provisioning, INIT4 pack
 * params, INIT9 activation and bootstrap report.
 */
class TenantAdminController extends Controller
{
    use AdminRequestHelpers;

    private const PACK_PARAM_KEYS = [
        'timezone', 'config', 'coding_prefixes', 'attachment', 'notification_channels',
        'retention', 'llm_redaction', 'approvers', 'approval_routes', 'pack_id',
    ];

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly TenantProvisioningService $provisioning,
        private readonly TenantPackParamsService $params,
        private readonly TenantActivationService $activation,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:tenant:create', 'tenant');

        $input = $request->validate([
            'tenant_code' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z][A-Za-z0-9_-]{1,31}$/'],
            'name' => ['required', 'string', 'max:128'],
            'admin_name' => ['required', 'string', 'max:64'],
            'admin_username' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z][A-Za-z0-9_.-]{1,31}$/'],
            'admin_mobile' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^[0-9+\-\s()]{3,32}$/'],
            'admin_email' => ['sometimes', 'nullable', 'string', 'email', 'max:128'],
            'admin_password' => ['sometimes', 'nullable', 'string', 'max:128'],
            'timezone' => ['sometimes', 'nullable', 'string', 'max:64', 'timezone'],
            'locale' => ['sometimes', 'nullable', 'string', 'max:16', 'regex:/^[a-z]{2}(-[A-Z]{2})?$/'],
            'data_region' => ['sometimes', 'nullable', 'string', 'max:32'],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:128'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'contact_email' => ['sometimes', 'nullable', 'string', 'email', 'max:128'],
        ]);

        return ApiResponse::success($request, $this->provisioning->provision($input, (int) $user->id));
    }

    public function packParams(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:pack:install', 'pack');
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        $unknown = array_values(array_diff(array_keys($request->all()), self::PACK_PARAM_KEYS));

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'payload' => ['Unknown parameter(s): '.implode(', ', $unknown).'.'],
            ]);
        }

        $input = $request->validate([
            'timezone' => ['sometimes', 'nullable', 'string', 'max:64', 'timezone'],
            'config' => ['sometimes', 'array'],
            'coding_prefixes' => ['sometimes', 'array'],
            'attachment' => ['sometimes', 'array'],
            'notification_channels' => ['sometimes', 'array'],
            'retention' => ['sometimes', 'array'],
            'llm_redaction' => ['sometimes', 'array'],
            'approvers' => ['sometimes'],
            'approval_routes' => ['sometimes', 'array'],
            'pack_id' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/'],
        ]);

        return ApiResponse::success($request, $this->params->update($tenant, $input, (int) $user->id));
    }

    public function activate(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:pack:install', 'pack');
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        return ApiResponse::success($request, $this->activation->activate($tenant->id, (int) $user->id));
    }

    public function bootstrapReport(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:pack:read', 'pack');
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        return ApiResponse::success($request, $this->activation->bootstrapReport($tenant->id));
    }
}
