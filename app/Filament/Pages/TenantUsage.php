<?php

namespace App\Filament\Pages;

use App\Domain\Ops\TenantUsageService;
use App\Filament\Support\AdminPage;
use Illuminate\Contracts\Support\Htmlable;
use Throwable;

/**
 * Read-only tenant usage and soft-quota page. Metrics come from
 * TenantUsageService (same source as tenant:usage CLI); quotas are configured
 * globally in config/tenancy.php or per tenant via B14 quota.<metric>.
 */
class TenantUsage extends AdminPage
{
    protected string $view = 'filament.pages.tenant-usage';

    protected static ?string $slug = 'tenant-usage';

    public function getTitle(): string|Htmlable
    {
        return __('Tenant Usage');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Tenant Usage');
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('System Configuration');
    }

    protected static ?int $navigationSort = 11;

    protected static string $requiredPermission = 'admin:config:read';

    protected static string $permissionResource = 'config';

    /** @var array<string, mixed> */
    public array $usage = [];

    public function mount(): void
    {
        $this->refreshUsage();
    }

    public function refreshUsage(): void
    {
        $this->clearMessages();

        try {
            $this->usage = app(TenantUsageService::class)->usage($this->currentTenantId());
        } catch (Throwable) {
            $this->fail(__('Failed to load tenant usage.'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        if ($this->usage === []) {
            $this->refreshUsage();
        }

        return [
            'usage' => $this->usage,
        ];
    }
}
