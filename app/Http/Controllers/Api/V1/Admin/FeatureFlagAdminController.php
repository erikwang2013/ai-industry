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
            'enabled' => ['required_without:rollout_percent', 'sometimes', 'boolean'],
            'rollout_percent' => ['required_without:enabled', 'sometimes', 'integer', 'between:0,100'],
        ]);

        if (! $this->features->isKnown($key)) {
            return ApiResponse::error($request, 'VALIDATION_FAILED', "Unknown feature kill switch [{$key}].", 422, [
                'key' => ["Unknown feature kill switch [{$key}]."],
            ]);
        }

        try {
            if (array_key_exists('enabled', $input)) {
                $this->features->setTenantEnabled($tenantId, $key, (bool) $input['enabled'], (int) $user->id);
            }

            if (array_key_exists('rollout_percent', $input)) {
                $this->features->setTenantRollout($tenantId, $key, (int) $input['rollout_percent'], (int) $user->id);
            }
        } catch (InvalidArgumentException $exception) {
            return ApiResponse::error($request, 'VALIDATION_FAILED', $exception->getMessage(), 422, [
                'key' => [$exception->getMessage()],
            ]);
        }

        return ApiResponse::success($request, $this->features->describeOne($key, $tenantId));
    }
}
