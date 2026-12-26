<?php

namespace App\Filament\Pages;

use App\Domain\Ops\OpsHealthService;
use App\Filament\Support\AdminPage;
use Throwable;

/**
 * Read-only operations health page: same OpsHealthService report exposed by
 * ops:health-report, /metrics and /api/v1/admin/ops/health.
 */
class OpsHealth extends AdminPage
{
    protected string $view = 'filament.pages.ops-health';

    protected static ?string $slug = 'ops-health';

    protected static ?string $title = '运维健康';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-heart';

    protected static string|\UnitEnum|null $navigationGroup = '系统配置';

    protected static ?int $navigationSort = 7;

    protected static string $requiredPermission = 'admin:config:read';

    protected static string $permissionResource = 'config';

    /** @var array<string, mixed> */
    public array $report = [];

    public function mount(): void
    {
        $this->refreshHealth();
    }

    public function refreshHealth(): void
    {
        $this->clearMessages();

        try {
            $this->report = app(OpsHealthService::class)->report();
            $this->notify('健康检查已刷新。');
        } catch (Throwable) {
            $this->fail('加载运维健康信息失败。');
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'report' => $this->report,
        ];
    }
}
