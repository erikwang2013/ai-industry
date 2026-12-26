<?php

namespace App\Http\Controllers\Api\V1\Retention;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Retention\RetentionService;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\SysUser;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class RetentionController extends Controller
{
    public function __construct(
        private readonly RetentionService $retention,
        private readonly PermissionService $permissions,
    ) {}

    public function summary(Request $request): JsonResponse
    {
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof SysUser) {
            throw new AuthenticationException;
        }

        $this->permissions->authorize($user, 'admin:data:read', 'retention');

        return ApiResponse::success($request, $this->retention->summary($this->tenantId($request, $user)));
    }

    private function tenantId(Request $request, SysUser $user): int
    {
        $attribute = $request->attributes->get('tenant_id');

        if (is_int($attribute) && $attribute > 0) {
            return $attribute;
        }

        if (is_string($attribute) && ctype_digit($attribute) && (int) $attribute > 0) {
            return (int) $attribute;
        }

        return (int) $user->tenant_id;
    }
}
