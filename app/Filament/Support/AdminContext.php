<?php

namespace App\Filament\Support;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Tenancy\TenantAccess;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Admin panel session context: authenticated SysUser, operating tenant for
 * platform admins and RBAC helpers backed by PermissionService.
 */
final class AdminContext
{
    public const SESSION_TENANT_KEY = 'admin.selected_tenant_id';

    public function user(): ?SysUser
    {
        $user = Auth::guard('admin')->user();

        return $user instanceof SysUser ? $user : null;
    }

    public function requireUser(): SysUser
    {
        $user = $this->user();

        if (! $user instanceof SysUser) {
            abort(403, __('Not logged in or session expired'));
        }

        return $user;
    }

    public function isPlatformAdmin(?SysUser $user = null): bool
    {
        return TenantAccess::isPlatformAdmin($user ?? $this->requireUser());
    }

    public function selectedTenantId(?SysUser $user = null): ?int
    {
        $user ??= $this->requireUser();

        if (! $this->isPlatformAdmin($user)) {
            return null;
        }

        $value = session(self::SESSION_TENANT_KEY);
        $tenantId = is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : 0;

        if ($tenantId <= 0) {
            return null;
        }

        return TenantAccess::visibleTenant($tenantId, $user) !== null ? $tenantId : null;
    }

    public function tenantId(?SysUser $user = null): int
    {
        $user ??= $this->requireUser();

        return $this->selectedTenantId($user) ?? (int) $user->tenant_id;
    }

    public function tenant(?SysUser $user = null): ?SysTenant
    {
        return SysTenant::query()->find($this->tenantId($user));
    }

    public function selectTenant(int $tenantId): SysTenant
    {
        $tenant = TenantAccess::requireVisibleTenant($tenantId, $this->requireUser());
        session([self::SESSION_TENANT_KEY => $tenant->id]);

        return $tenant;
    }

    public function clearTenantSelection(): void
    {
        session()->forget(self::SESSION_TENANT_KEY);
    }

    /**
     * @return Collection<int, SysTenant>
     */
    public function visibleTenants(?SysUser $user = null): Collection
    {
        $user ??= $this->requireUser();

        if ($this->isPlatformAdmin($user)) {
            return SysTenant::query()->orderBy('id')->get();
        }

        return SysTenant::query()->whereKey($user->tenant_id)->get();
    }

    /**
     * @param  array<mixed>|object|null  $record
     * @param  array<mixed>  $context
     */
    public function can(string $action, string $resource, array|object|null $record = null, array $context = []): bool
    {
        return app(PermissionService::class)->can($this->requireUser(), $action, $resource, $record, $context);
    }

    /**
     * @param  array<mixed>|object|null  $record
     * @param  array<mixed>  $context
     */
    public function authorize(string $action, string $resource, array|object|null $record = null, array $context = []): void
    {
        app(PermissionService::class)->authorize($this->requireUser(), $action, $resource, $record, $context);
    }
}
