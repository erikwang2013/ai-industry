<?php

namespace App\Filament\Pages;

use App\Domain\Dashboard\DashboardException;
use App\Domain\Dashboard\DashboardQueryService;
use App\Domain\Query\QueryException;
use App\Filament\Support\AdminContext;
use Filament\Pages\Dashboard as FilamentDashboard;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;

/**
 * Dashboard page backed by DashboardQueryService: role/permission visibility,
 * data scope, caching and B12 audit stay in the service layer. Charts are
 * rendered as CSS bars (no extra JS chart dependency is bundled).
 */
class Dashboard extends FilamentDashboard
{
    protected string $view = 'filament.pages.dashboard';

    public function getTitle(): string|Htmlable
    {
        return __('Operations Dashboard');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Operations Dashboard');
    }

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
        $ctx = app(AdminContext::class);
        $user = $ctx->requireUser();
        $tenantId = $ctx->tenantId($user);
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
                $error = __('No permission to access dashboard: ').$this->code;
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
            $emptyReason = __('No dashboards are visible to this account. Ensure roles are enabled with dashboard.view or dashboard:{code}:view permission (the industry pack must define dashboards).');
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
