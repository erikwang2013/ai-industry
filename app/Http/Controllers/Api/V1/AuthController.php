<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Audit\AuditContext;
use App\Domain\Auth\V1\AuthService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ChangePasswordRequest;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Responses\ApiResponse;
use App\Models\SysUser;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly AuditContext $auditContext,
    ) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $tenantCode = $request->validated('tenant_code');
        $tenantCode = is_string($tenantCode) && $tenantCode !== '' ? $tenantCode : null;

        $data = $this->auth->login(
            $tenantCode,
            $request->string('username')->toString(),
            $request->string('password')->toString(),
            $request->ip(),
            $this->auditContext->terminal(),
        );

        return ApiResponse::success($request, $data);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->auth->logoutCurrent(
            $this->authenticatedUser(),
            $request->ip(),
            $this->auditContext->terminal(),
        );

        return ApiResponse::success($request, null);
    }

    public function logoutAll(Request $request): JsonResponse
    {
        $this->auth->logoutAll(
            $this->authenticatedUser(),
            $request->ip(),
            $this->auditContext->terminal(),
        );

        return ApiResponse::success($request, null);
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success($request, $this->auth->me($this->authenticatedUser()));
    }

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $this->auth->changePassword(
            $this->authenticatedUser(),
            $request->string('old_password')->toString(),
            $request->string('new_password')->toString(),
            $request->ip(),
        );

        return ApiResponse::success($request, null);
    }

    private function authenticatedUser(): SysUser
    {
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof SysUser) {
            throw new AuthenticationException;
        }

        return $user;
    }
}
