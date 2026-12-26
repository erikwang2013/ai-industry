<?php

namespace App\Filament\Pages;

use App\Domain\Ops\TenantUsageService;
use App\Filament\Support\AdminPage;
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

    protected static ?string $title = '租户用量';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static string|\UnitEnum|null $navigationGroup = '系统配置';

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
            $this->fail('加载租户用量失败。');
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
