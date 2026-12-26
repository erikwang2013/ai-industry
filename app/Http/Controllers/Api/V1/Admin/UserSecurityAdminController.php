<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Auth\V1\MfaService;
use App\Domain\Auth\V1\SessionService;
use App\Http\Responses\ApiResponse;
use App\Models\SysUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserSecurityAdminController extends AdminController
{
    public function __construct(
        private readonly MfaService $mfa,
        private readonly SessionService $sessions,
        PermissionService $permissions,
    ) {
        parent::__construct($permissions);
    }

    public function resetMfa(Request $request, string $id): JsonResponse
    {
        [$actor, $tenantId] = $this->authorizeTenant($request, 'admin:user:write', 'user');
        $target = $this->findUser($tenantId, (int) $id);

        if (! $target instanceof SysUser) {
            return ApiResponse::error($request, 'USER_NOT_FOUND', 'User not found.', 404);
        }

        $status = $this->mfa->resetForUser($target, $actor, $request->ip(), 'api');

        return ApiResponse::success($request, [
            'user_id' => (int) $target->id,
            ...$status,
        ]);
    }

    public function sessions(Request $request, string $id): JsonResponse
    {
        [, $tenantId] = $this->authorizeTenant($request, 'admin:user:write', 'user');
        $target = $this->findUser($tenantId, (int) $id);

        if (! $target instanceof SysUser) {
            return ApiResponse::error($request, 'USER_NOT_FOUND', 'User not found.', 404);
        }

        return ApiResponse::success($request, [
            'user_id' => (int) $target->id,
            'sessions' => $this->sessions->list($target),
        ]);
    }

    public function revokeSession(Request $request, string $id, string $tokenId): JsonResponse
    {
        [$actor, $tenantId] = $this->authorizeTenant($request, 'admin:user:write', 'user');
        $target = $this->findUser($tenantId, (int) $id);

        if (! $target instanceof SysUser) {
            return ApiResponse::error($request, 'USER_NOT_FOUND', 'User not found.', 404);
        }

        $result = $this->sessions->revoke(
            $target,
            (int) $tokenId,
            null,
            $actor,
            $request->ip(),
            'api',
        );

        return ApiResponse::success($request, $result);
    }

    private function findUser(int $tenantId, int $userId): ?SysUser
    {
        $user = SysUser::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($userId)
            ->first();

        return $user instanceof SysUser ? $user : null;
    }
}
