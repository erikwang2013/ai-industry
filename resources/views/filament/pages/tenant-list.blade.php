<x-filament-panels::page>
    <div class="adm-stack">
        @if ($notice)
            <div class="adm-flash-ok">{{ $notice }}</div>
        @endif
        @if ($errorMessage)
            <div class="adm-flash-err">{{ $errorMessage }}</div>
        @endif

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">可见租户（{{ count($tenants) }}）</h2>
                <div class="adm-row">
                    @if ($canCreate)
                        <a class="adm-btn adm-btn-primary" href="{{ \App\Filament\Pages\TenantWizard::getUrl() }}">新建租户</a>
                    @endif
                </div>
            </div>

            @if ($tenants === [])
                <div class="adm-empty">暂无可见租户。</div>
            @else
                <div class="adm-table-wrap" style="margin-top: 12px;">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>租户编码</th>
                                <th>名称</th>
                                <th>状态</th>
                                <th>当前行业包</th>
                                <th>时区</th>
                                <th>创建时间</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($tenants as $tenant)
                                <tr wire:key="tenant-{{ $tenant['id'] }}">
                                    <td>{{ $tenant['id'] }}</td>
                                    <td><span class="adm-code">{{ $tenant['tenant_code'] }}</span></td>
                                    <td>
                                        {{ $tenant['name'] }}
                                        @if ($selectedTenantId === $tenant['id'])
                                            <span class="adm-badge">当前</span>
                                        @endif
                                    </td>
                                    <td>
                                        <span class="adm-badge {{ in_array($tenant['status'], ['active'], true) ? 'adm-badge-ok' : ($tenant['status'] === 'terminated' ? 'adm-badge-err' : 'adm-badge-warn') }}">
                                            {{ $tenant['status'] }}
                                        </span>
                                    </td>
                                    <td>
                                        @if ($tenant['current_pack_id'])
                                            {{ $tenant['current_pack_id'] }} v{{ $tenant['current_pack_version'] }}
                                        @else
                                            -
                                        @endif
                                    </td>
                                    <td>{{ $tenant['timezone'] }}</td>
                                    <td>{{ $tenant['created_at'] ?? '-' }}</td>
                                    <td>
                                        <div class="adm-row">
                                            @if ($isPlatformAdmin)
                                                <button
                                                    type="button"
                                                    class="adm-btn adm-btn-sm"
                                                    wire:click="selectTenant({{ $tenant['id'] }})"
                                                    @disabled($selectedTenantId === $tenant['id'])
                                                >切换租户</button>
                                            @endif
                                            <a class="adm-btn adm-btn-sm" href="{{ \App\Filament\Pages\TenantWizard::getUrl(['tenantId' => $tenant['id']]) }}">初始化 / 管理</a>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</x-filament-panels::page>
