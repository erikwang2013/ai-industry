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
                @foreach ([1 => 'INIT1 基本信息', 2 => 'INIT2 选择行业包', 3 => 'INIT3 预览报告', 4 => 'INIT4 包参数', 5 => 'INIT5 确认安装', 6 => 'INIT6 安装进度', 8 => 'INIT8 健康检查', 9 => 'INIT9 激活与报告'] as $number => $label)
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
