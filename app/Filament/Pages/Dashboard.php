<?php

namespace App\Filament\Pages;

use App\Domain\Dashboard\DashboardException;
use App\Domain\Dashboard\DashboardQueryService;
use App\Domain\Query\QueryException;
use App\Filament\Support\AdminContext;
use Filament\Pages\Dashboard as FilamentDashboard;
use Livewire\Attributes\Url;

/**
 * Dashboard page backed by DashboardQueryService: role/permission visibility,
 * data scope, caching and B12 audit stay in the service layer. Charts are
 * rendered as CSS bars (no extra JS chart dependency is bundled).
 */
class Dashboard extends FilamentDashboard
{
    protected string $view = 'filament.pages.dashboard';

    protected static ?string $title = '运营看板';

    #[Url]
    public string $code = '';

    #[Url]
    public string $dateFrom = '';

    #[Url]
    public string $dateTo = '';

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        // Dashboards read business data with the user's own tenant id.
        $user = app(AdminContext::class)->requireUser();
        $tenantId = (int) $user->tenant_id;
        $service = app(DashboardQueryService::class);

        $dashboards = [];
        $activeCode = null;
        $widgets = null;
        $generatedAt = null;
        $emptyReason = null;
        $error = null;

        try {
            $dashboards = $service->listFor($user, $tenantId);
        } catch (DashboardException $exception) {
            $error = $exception->getMessage();
        }

        if ($dashboards !== []) {
            $codes = array_column($dashboards, 'code');

            if ($this->code === '') {
                $activeCode = $codes[0];
            } elseif (in_array($this->code, $codes, true)) {
                $activeCode = $this->code;
            } else {
                $error = '无权访问看板：'.$this->code;
            }

            if ($activeCode !== null) {
                try {
                    $data = $service->data($user, $tenantId, $activeCode, [
                        'date_from' => $this->dateFrom,
                        'date_to' => $this->dateTo,
                    ]);
                    $widgets = $data['widgets'];
                    $generatedAt = $data['generated_at'];
                } catch (DashboardException|QueryException $exception) {
                    $error = $exception->getMessage();
                }
            }
        } elseif ($error === null) {
            $emptyReason = '当前账号没有可见的看板。请确认角色已启用并具备 dashboard.view 或 dashboard:{code}:view 权限（行业包需包含看板定义）。';
        }

        return [
            'dashboards' => $dashboards,
            'activeCode' => $activeCode,
            'widgets' => $widgets,
            'generatedAt' => $generatedAt,
            'emptyReason' => $emptyReason,
            'error' => $error,
        ];
    }
}
