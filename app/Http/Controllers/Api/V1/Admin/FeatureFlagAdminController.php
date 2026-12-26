<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Feature\FeatureFlagService;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class FeatureFlagAdminController extends AdminController
{
    public function __construct(
        private readonly FeatureFlagService $features,
        PermissionService $permissions,
    ) {
        parent::__construct($permissions);
    }

    public function index(Request $request): JsonResponse
    {
        [, $tenantId] = $this->authorizeTenant($request, 'admin:config:read', 'feature');

        return ApiResponse::success($request, [
            'features' => $this->features->all($tenantId),
            'tenant_id' => $tenantId,
        ]);
    }

    public function update(Request $request, string $key): JsonResponse
    {
        [$user, $tenantId] = $this->authorizeTenant($request, 'admin:config:write', 'feature');

        $input = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        if (! $this->features->isKnown($key)) {
            return ApiResponse::error($request, 'VALIDATION_FAILED', "Unknown feature kill switch [{$key}].", 422, [
                'key' => ["Unknown feature kill switch [{$key}]."],
            ]);
        }

        try {
            $state = $this->features->setTenantEnabled($tenantId, $key, (bool) $input['enabled'], (int) $user->id);
        } catch (InvalidArgumentException $exception) {
            return ApiResponse::error($request, 'VALIDATION_FAILED', $exception->getMessage(), 422, [
                'key' => [$exception->getMessage()],
            ]);
        }

        return ApiResponse::success($request, $state);
    }
}
