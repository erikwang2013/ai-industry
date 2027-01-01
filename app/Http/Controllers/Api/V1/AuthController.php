<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Audit\AuditContext;
use App\Domain\Auth\V1\AuthService;
use App\Domain\Auth\V1\MfaService;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetLocale;
use App\Http\Requests\Api\V1\ChangePasswordRequest;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Responses\ApiResponse;
use App\Models\SysUser;
use erikwang2013\apidoc\annotation as Apidoc;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

#[Apidoc\Title('Authentication')]
#[Apidoc\Group('Auth')]
class AuthController extends Controller
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly MfaService $mfa,
        private readonly AuditContext $auditContext,
    ) {}

    #[
        Apidoc\Title('Login'),
        Apidoc\Desc('Authenticate with optional tenant code, username and password and issue a Sanctum bearer token.'),
        Apidoc\Url('/api/v1/auth/login'),
        Apidoc\Method('POST'),
        Apidoc\Param(name: 'tenant_code', type: 'string', require: false, desc: 'Tenant code; optional when the username is unique across tenants'),
        Apidoc\Param(name: 'username', type: 'string', require: true, desc: 'Login username'),
        Apidoc\Param(name: 'password', type: 'string', require: true, desc: 'Login password'),
        Apidoc\Returned(name: 'token', type: 'string', require: true, desc: 'Sanctum bearer access token'),
        Apidoc\Returned(name: 'expires_at', type: 'string', require: true, desc: 'Token expiry (ISO-8601)'),
        Apidoc\Returned(name: 'must_change_password', type: 'boolean', require: true, desc: 'Whether the user must change password before normal use'),
        Apidoc\Returned(name: 'user', type: 'object', require: true, desc: 'Authenticated user profile', children: [
            ['name' => 'id', 'type' => 'int', 'desc' => 'User ID'],
            ['name' => 'username', 'type' => 'string', 'desc' => 'Username'],
            ['name' => 'name', 'type' => 'string', 'desc' => 'Display name'],
            ['name' => 'mobile', 'type' => 'string', 'require' => false, 'desc' => 'Mobile phone'],
            ['name' => 'email', 'type' => 'string', 'require' => false, 'desc' => 'Email address'],
            ['name' => 'tenant_id', 'type' => 'int', 'desc' => 'Tenant ID'],
            ['name' => 'tenant_code', 'type' => 'string', 'desc' => 'Tenant code'],
            ['name' => 'timezone', 'type' => 'string', 'desc' => 'Tenant timezone'],
            ['name' => 'locale', 'type' => 'string', 'desc' => 'Tenant locale'],
            ['name' => 'user_locale', 'type' => 'string', 'require' => false, 'desc' => 'User locale preference (en / zh_CN)'],
            ['name' => 'must_change_password', 'type' => 'boolean', 'desc' => 'Whether the user must change password'],
            ['name' => 'roles', 'type' => 'array', 'desc' => 'Assigned roles', 'children' => [
                ['name' => 'id', 'type' => 'int', 'desc' => 'Role ID'],
                ['name' => 'role_code', 'type' => 'string', 'desc' => 'Role code'],
                ['name' => 'name', 'type' => 'string', 'desc' => 'Role name'],
                ['name' => 'archetype', 'type' => 'string', 'desc' => 'Role archetype'],
                ['name' => 'is_readonly', 'type' => 'boolean', 'desc' => 'Whether the role is read-only'],
            ]],
        ]),
    ]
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
            $this->mfaCode($request),
        );

        return ApiResponse::success($request, $data);
    }

    #[
        Apidoc\Title('Logout'),
        Apidoc\Desc('Revoke the current Sanctum bearer token.'),
        Apidoc\Url('/api/v1/auth/logout'),
        Apidoc\Method('POST'),
        Apidoc\Header(ref: 'bearerHeader'),
    ]
    public function logout(Request $request): JsonResponse
    {
        $this->auth->logoutCurrent(
            $this->authenticatedUser(),
            $request->ip(),
            $this->auditContext->terminal(),
        );

        return ApiResponse::success($request, null);
    }

    #[
        Apidoc\Title('Logout All Sessions'),
        Apidoc\Desc('Revoke all Sanctum tokens for the authenticated user.'),
        Apidoc\Url('/api/v1/auth/logout-all'),
        Apidoc\Method('POST'),
        Apidoc\Header(ref: 'bearerHeader'),
    ]
    public function logoutAll(Request $request): JsonResponse
    {
        $this->auth->logoutAll(
            $this->authenticatedUser(),
            $request->ip(),
            $this->auditContext->terminal(),
        );

        return ApiResponse::success($request, null);
    }

    #[
        Apidoc\Title('Current User'),
        Apidoc\Desc('Return the authenticated user profile with tenant and roles.'),
        Apidoc\Url('/api/v1/me'),
        Apidoc\Method('GET'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Returned(name: 'id', type: 'int', require: true, desc: 'User ID'),
        Apidoc\Returned(name: 'username', type: 'string', require: true, desc: 'Username'),
        Apidoc\Returned(name: 'name', type: 'string', require: true, desc: 'Display name'),
        Apidoc\Returned(name: 'mobile', type: 'string', require: false, desc: 'Mobile phone'),
        Apidoc\Returned(name: 'email', type: 'string', require: false, desc: 'Email address'),
        Apidoc\Returned(name: 'tenant_id', type: 'int', require: true, desc: 'Tenant ID'),
        Apidoc\Returned(name: 'tenant_code', type: 'string', require: true, desc: 'Tenant code'),
        Apidoc\Returned(name: 'timezone', type: 'string', require: true, desc: 'Tenant timezone'),
        Apidoc\Returned(name: 'locale', type: 'string', require: true, desc: 'Tenant locale'),
        Apidoc\Returned(name: 'user_locale', type: 'string', require: false, desc: 'User locale preference (en / zh_CN)'),
        Apidoc\Returned(name: 'must_change_password', type: 'boolean', require: true, desc: 'Whether the user must change password'),
        Apidoc\Returned(name: 'roles', type: 'array', require: true, desc: 'Assigned roles', children: [
            ['name' => 'id', 'type' => 'int', 'desc' => 'Role ID'],
            ['name' => 'role_code', 'type' => 'string', 'desc' => 'Role code'],
            ['name' => 'name', 'type' => 'string', 'desc' => 'Role name'],
            ['name' => 'archetype', 'type' => 'string', 'desc' => 'Role archetype'],
            ['name' => 'is_readonly', 'type' => 'boolean', 'desc' => 'Whether the role is read-only'],
        ]),
    ]
    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success($request, $this->auth->me($this->authenticatedUser()));
    }

    public function updateLocale(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $input = $request->validate([
            'locale' => ['required', 'string', 'max:16'],
        ]);
        $locale = SetLocale::normalize($input['locale']);

        if ($locale === null) {
            throw ValidationException::withMessages([
                'locale' => [__('Unsupported locale. Supported values: en, zh_CN.')],
            ]);
        }

        $user->locale = $locale;
        $user->save();

        return ApiResponse::success($request, ['locale' => $locale]);
    }

    #[
        Apidoc\Title('Change Password'),
        Apidoc\Desc('Change the authenticated user password after verifying the current password and password policy.'),
        Apidoc\Url('/api/v1/me/password'),
        Apidoc\Method('PUT'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Param(name: 'old_password', type: 'string', require: true, desc: 'Current password'),
        Apidoc\Param(name: 'new_password', type: 'string', require: true, desc: 'New password'),
    ]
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

    public function mfaStatus(Request $request): JsonResponse
    {
        return ApiResponse::success($request, $this->mfa->status($this->authenticatedUser()));
    }

    public function mfaSetup(Request $request): JsonResponse
    {
        return ApiResponse::success($request, $this->mfa->setup($this->authenticatedUser(), $request->ip(), $this->auditContext->terminal()));
    }

    public function mfaEnable(Request $request): JsonResponse
    {
        $input = $request->validate([
            'code' => ['required', 'string', 'max:32'],
        ]);

        return ApiResponse::success(
            $request,
            $this->mfa->enable($this->authenticatedUser(), (string) $input['code'], $request->ip(), $this->auditContext->terminal()),
        );
    }

    public function mfaDisable(Request $request): JsonResponse
    {
        $input = $request->validate([
            'password' => ['required', 'string', 'max:128'],
            'code' => ['required', 'string', 'max:32'],
        ]);

        $this->mfa->disable(
            $this->authenticatedUser(),
            (string) $input['password'],
            (string) $input['code'],
            $request->ip(),
            $this->auditContext->terminal(),
        );

        return ApiResponse::success($request, null);
    }

    private function mfaCode(Request $request): ?string
    {
        $value = $request->input('mfa_code');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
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
