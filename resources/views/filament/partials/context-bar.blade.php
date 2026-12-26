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
            <span class="adm-muted">当前租户</span>
            <strong>{{ $contextTenant?->name ?? '未知租户' }}</strong>
            <span class="adm-muted">{{ $contextTenant?->tenant_code ?? '-' }} · {{ $contextTenant?->status ?? '-' }}</span>
            @if ($isPlatformAdmin)
                <span class="adm-badge">平台管理员</span>
            @endif
        </div>
        <div class="adm-row">
            <span>{{ $contextUser->name }}（{{ $contextUser->username }}）</span>
            @if ($isPlatformAdmin && class_exists(\App\Filament\Pages\TenantList::class))
                <a class="adm-link" href="{{ \App\Filament\Pages\TenantList::getUrl() }}">切换租户</a>
            @endif
        </div>
    </div>
@endif
