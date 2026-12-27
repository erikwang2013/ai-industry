<x-filament-panels::page>
    <div class="adm-stack">
        <div class="adm-card">
            <div class="adm-row adm-between">
                <div class="adm-row">
                    <h2 class="adm-section-title" style="margin: 0;">租户初始化向导</h2>
                    @if (! empty($tenant))
                        <span class="adm-badge">{{ $tenant['tenant_code'] }}</span>
                        <span class="adm-badge {{ $tenant['status'] === 'active' ? 'adm-badge-ok' : 'adm-badge-warn' }}">{{ $tenant['status'] }}</span>
                        <span class="adm-badge adm-badge-muted">#{{ $tenant['id'] }}</span>
                    @endif
                </div>
                <a class="adm-link" href="{{ \App\Filament\Pages\TenantList::getUrl() }}">← 返回租户列表</a>
            </div>

            <div class="adm-row" style="margin-top: 12px;">
                @foreach ([1 => '步骤 1 · 基本信息', 2 => '步骤 2 · 选择行业包', 3 => '步骤 3 · 预览报告', 4 => '步骤 4 · 包参数', 5 => '步骤 5 · 确认安装', 6 => '步骤 6 · 安装进度', 8 => '步骤 8 · 健康检查', 9 => '步骤 9 · 激活与报告'] as $number => $label)
                    <button
                        type="button"
                        class="adm-btn adm-btn-sm {{ $step === $number ? 'adm-btn-primary' : '' }}"
                        wire:click="setStep({{ $number }})"
                        @disabled(($number > 1 && $tenantId <= 0) || ($number === 1 && $tenantId > 0))
                    >{{ $label }}</button>
                @endforeach
            </div>

            @if ($notice)
                <div class="adm-flash-ok" style="margin-top: 10px;">{{ $notice }}</div>
            @endif
            @if (! empty($provisioned))
                <div class="adm-flash-ok" style="margin-top: 10px;">
                    已创建租户 {{ $provisioned['tenant_code'] }}，管理员账号 {{ $provisioned['admin_username'] }}（角色 {{ $provisioned['admin_role'] }}）。
                    @if (! empty($provisioned['admin_password']))
                        <div style="margin-top: 6px; font-weight: 600;">管理员初始密码（仅显示一次，请立即保存）：<code>{{ $provisioned['admin_password'] }}</code></div>
                    @endif
                </div>
            @endif
            @if ($errorMessage)
                <div class="adm-flash-err" style="margin-top: 10px;">{{ $errorMessage }}</div>
            @endif
            @if (! empty($stepErrors['__form']))
                <div class="adm-flash-err" style="margin-top: 10px;">
                    @foreach ($stepErrors['__form'] as $message)
                        <div>{{ $message }}</div>
                    @endforeach
                </div>
            @endif
        </div>

        @if ($step === 1)
            @include('filament.pages.wizard.step-info')
        @elseif ($step === 2)
            @include('filament.pages.wizard.step-pack')
        @elseif ($step === 3)
            @include('filament.pages.wizard.step-preview')
        @elseif ($step === 4)
            @include('filament.pages.wizard.step-params')
        @elseif ($step === 5)
            @include('filament.pages.wizard.step-confirm')
        @elseif ($step === 6)
            @include('filament.pages.wizard.step-progress')
        @elseif ($step === 8)
            @include('filament.pages.wizard.step-health')
        @elseif ($step === 9)
            @include('filament.pages.wizard.step-activate')
        @endif
    </div>
</x-filament-panels::page>
