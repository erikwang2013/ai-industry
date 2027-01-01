<?php

namespace App\Filament\Pages;

use App\Domain\Ops\OpsHealthService;
use App\Filament\Support\AdminPage;
use Illuminate\Contracts\Support\Htmlable;
use Throwable;

/**
 * Read-only operations health page: same OpsHealthService report exposed by
 * ops:health-report, /metrics and /api/v1/admin/ops/health.
 */
class OpsHealth extends AdminPage
{
    protected string $view = 'filament.pages.ops-health';

    protected static ?string $slug = 'ops-health';

    public function getTitle(): string|Htmlable
    {
        return __('Operations Health');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Operations Health');
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-heart';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('System Configuration');
    }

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
            $this->notify(__('Health check refreshed.'));
        } catch (Throwable) {
            $this->fail(__('Failed to load operations health.'));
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
