<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Auth\Rbac\PermissionService;
use App\Http\Controllers\Controller;
use App\Models\SysUser;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

abstract class AdminController extends Controller
{
    public function __construct(protected readonly PermissionService $permissions) {}

    /**
     * Authenticate the request and require an admin permission for the tenant.
     *
     * @return array{0: SysUser, 1: int}
     */
    protected function authorizeTenant(Request $request, string $permission, string $resource): array
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, $permission, $resource);

        return [$user, $this->tenantId($request, $user)];
    }

    protected function authenticatedUser(): SysUser
    {
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof SysUser) {
            throw new AuthenticationException;
        }

        return $user;
    }

    protected function tenantId(Request $request, SysUser $user): int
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

    protected function filterBool(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN) === true;
    }

    /**
     * Destructive endpoints require explicit secondary confirmation.
     */
    protected function requireConfirmation(Request $request): void
    {
        if (filter_var($request->input('confirm'), FILTER_VALIDATE_BOOLEAN) !== true) {
            throw ValidationException::withMessages(['confirm' => [__('Secondary confirmation is required (confirm=true).')]]);
        }
    }

    protected function nullableString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    protected function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }
}
