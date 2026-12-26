<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Ops\OpsHealthService;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OpsHealthAdminController extends AdminController
{
    public function __construct(
        private readonly OpsHealthService $health,
        PermissionService $permissions,
    ) {
        parent::__construct($permissions);
    }

    public function health(Request $request): JsonResponse
    {
        [, $tenantId] = $this->authorizeTenant($request, 'admin:config:read', 'config');

        return ApiResponse::success($request, [
            'tenant_id' => $tenantId,
            ...$this->health->report(),
        ]);
    }
}
