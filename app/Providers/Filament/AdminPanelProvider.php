<?php

namespace App\Providers\Filament;

use App\Filament\Pages\AccountSecurity;
use App\Filament\Pages\AdminLogin;
use App\Filament\Pages\AgentRunAdmin;
use App\Filament\Pages\AuditLogAdmin;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\DictionaryAdmin;
use App\Filament\Pages\EntityDetail;
use App\Filament\Pages\EntityForm;
use App\Filament\Pages\EntityList;
use App\Filament\Pages\NotificationTemplateAdmin;
use App\Filament\Pages\OpsHealth;
use App\Filament\Pages\PackCatalog;
use App\Filament\Pages\PartnerAdmin;
use App\Filament\Pages\QueueMonitor;
use App\Filament\Pages\SystemConfig;
use App\Filament\Pages\TenantList;
use App\Filament\Pages\TenantUsage;
use App\Filament\Pages\TenantWizard;
use App\Filament\Pages\WorkCalendarAdmin;
use App\Http\Middleware\AdminPanelContext;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\SetLocale;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(AdminLogin::class)
            ->authGuard('admin')
            ->brandName(__('ai-industry Admin'))
            ->colors([
                'primary' => Color::Blue,
            ])
            ->pages([
                Dashboard::class,
                EntityList::class,
                EntityDetail::class,
                EntityForm::class,
                PackCatalog::class,
                TenantList::class,
                TenantWizard::class,
                SystemConfig::class,
                DictionaryAdmin::class,
                PartnerAdmin::class,
                WorkCalendarAdmin::class,
                NotificationTemplateAdmin::class,
                AgentRunAdmin::class,
                OpsHealth::class,
                AccountSecurity::class,
                AuditLogAdmin::class,
                QueueMonitor::class,
                TenantUsage::class,
            ])
            ->middleware([
                EnsureFeatureEnabled::class.':admin_panel',
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                SetLocale::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->authMiddleware([
                AdminPanelContext::class,
            ], isPersistent: true);
    }

    public function boot(): void
    {
        FilamentView::registerRenderHook(
            PanelsRenderHook::HEAD_END,
            static fn (): string => view('filament.partials.styles')->render(),
        );
        FilamentView::registerRenderHook(
            PanelsRenderHook::PAGE_START,
            static fn (): string => view('filament.partials.context-bar')->render(),
        );
    }
}
