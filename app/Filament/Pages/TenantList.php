<?php

namespace App\Filament\Pages;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Pack\PackInstallException;
use App\Filament\Support\AdminPage;
use App\Models\SysUser;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;

/**
 * Tenant directory: platform admins see all tenants and can switch the active
 * tenant context; other admins only see their own tenant.
 */
class TenantList extends AdminPage
{
    protected string $view = 'filament.pages.tenant-list';

    protected static ?string $slug = 'tenants';

    public function getTitle(): string|Htmlable
    {
        return __('Tenant Management');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Tenant Management');
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('Platform Management');
    }

    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        $user = Auth::guard('admin')->user();

        if (! $user instanceof SysUser) {
            return false;
        }

        $permissions = app(PermissionService::class);

        return $permissions->can($user, 'admin:tenant:create', 'tenant')
            || $permissions->can($user, 'admin:pack:read', 'pack');
    }

    public function selectTenant(int $tenantId): void
    {
        $this->clearMessages();

        try {
            $tenant = $this->ctx()->selectTenant($tenantId);
            $this->notify(__('Switched current tenant: ').$tenant->name);
        } catch (PackInstallException) {
            $this->fail(__('No permission to access this tenant.'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $ctx = $this->ctx();
        $user = $this->user();
        $rows = [];

        foreach ($ctx->visibleTenants($user) as $tenant) {
            $rows[] = [
                'id' => (int) $tenant->id,
                'tenant_code' => (string) $tenant->tenant_code,
                'name' => (string) $tenant->name,
                'status' => (string) $tenant->status,
                'timezone' => (string) $tenant->timezone,
                'current_pack_id' => $tenant->current_pack_id,
                'current_pack_version' => $tenant->current_pack_version,
                'created_at' => $tenant->created_at->format('Y-m-d H:i'),
            ];
        }

        return [
            'tenants' => $rows,
            'selectedTenantId' => $ctx->selectedTenantId($user),
            'isPlatformAdmin' => $ctx->isPlatformAdmin($user),
            'canCreate' => $ctx->can('admin:tenant:create', 'tenant'),
        ];
    }
}
