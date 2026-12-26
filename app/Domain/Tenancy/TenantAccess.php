<?php

namespace App\Domain\Tenancy;

use App\Domain\Auth\Rbac\RolePermissionMatcher;
use App\Domain\Pack\PackInstallException;
use App\Models\SysTenant;
use App\Models\SysUser;

/**
 * Tenant visibility for admin APIs: platform admins see every tenant, other
 * users only their own tenant; invisible/missing tenants look like 404.
 */
final class TenantAccess
{
    public static function isPlatformAdmin(SysUser $user): bool
    {
        foreach (RolePermissionMatcher::enabledRoles($user) as $role) {
            if ($role->role_code === RolePermissionMatcher::BASE_PLATFORM_ADMIN) {
                return true;
            }
        }

        return false;
    }

    public static function visibleTenant(int $tenantId, SysUser $user): ?SysTenant
    {
        if ($tenantId <= 0) {
            return null;
        }

        $tenant = SysTenant::query()->find($tenantId);

        if (! $tenant instanceof SysTenant) {
            return null;
        }

        if (self::isPlatformAdmin($user)) {
            return $tenant;
        }

        return (int) $user->tenant_id === $tenantId ? $tenant : null;
    }

    /**
     * @throws PackInstallException
     */
    public static function requireVisibleTenant(int $tenantId, SysUser $user): SysTenant
    {
        $tenant = self::visibleTenant($tenantId, $user);

        if ($tenant === null) {
            throw new PackInstallException(
                PackInstallException::PACK_NOT_FOUND,
                "Tenant [{$tenantId}] was not found.",
                404,
            );
        }

        return $tenant;
    }
}
