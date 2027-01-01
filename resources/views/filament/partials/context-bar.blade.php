@php
    use App\Filament\Support\AdminContext;

    $adminContext = app(AdminContext::class);
    $contextUser = $adminContext->user();
@endphp

@if ($contextUser)
    @php
        $contextTenant = $adminContext->tenant($contextUser);
        $isPlatformAdmin = $adminContext->isPlatformAdmin($contextUser);
    @endphp
    <div class="adm-context-bar">
        <div class="adm-row">
            <span class="adm-muted">{{ __('Current Tenant') }}</span>
            <strong>{{ $contextTenant?->name ?? __('Unknown tenant') }}</strong>
            <span class="adm-muted">{{ $contextTenant?->tenant_code ?? '-' }} · {{ $contextTenant?->status ?? '-' }}</span>
            @if ($isPlatformAdmin)
                <span class="adm-badge">{{ __('Platform Admin') }}</span>
            @endif
        </div>
        <div class="adm-row">
            <span>{{ $contextUser->name }} ({{ $contextUser->username }})</span>
            @if ($isPlatformAdmin && class_exists(\App\Filament\Pages\TenantList::class))
                <a class="adm-link" href="{{ \App\Filament\Pages\TenantList::getUrl() }}">{{ __('Switch Tenant') }}</a>
            @endif
            <a class="adm-link" href="{{ request()->fullUrlWithQuery(['locale' => 'zh_CN']) }}">{{ __('Chinese') }}</a>
            <a class="adm-link" href="{{ request()->fullUrlWithQuery(['locale' => 'en']) }}">{{ __('English') }}</a>
        </div>
    </div>
@endif
