<x-filament-panels::page>
    <div class="adm-stack">
        <div class="adm-card">
            <div class="adm-row adm-between">
                <div class="adm-row">
                    <h2 class="adm-section-title" style="margin: 0;">{{ __('Tenant Initialization Wizard') }}</h2>
                    @if (! empty($tenant))
                        <span class="adm-badge">{{ $tenant['tenant_code'] }}</span>
                        <span class="adm-badge {{ $tenant['status'] === 'active' ? 'adm-badge-ok' : 'adm-badge-warn' }}">{{ $tenant['status'] }}</span>
                        <span class="adm-badge adm-badge-muted">#{{ $tenant['id'] }}</span>
                    @endif
                </div>
                <a class="adm-link" href="{{ \App\Filament\Pages\TenantList::getUrl() }}">{{ __('← Back to tenants') }}</a>
            </div>

            <div class="adm-row" style="margin-top: 12px;">
                @foreach ([1 => __('Step 1 · Basic Information'), 2 => __('Step 2 · Select Industry Pack'), 3 => __('Step 3 · Preview Report'), 4 => __('Step 4 · Pack Parameters'), 5 => __('Step 5 · Confirm Installation'), 6 => __('Step 6 · Installation Progress'), 8 => __('Step 8 · Health Check'), 9 => __('Step 9 · Activate & Report')] as $number => $label)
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
                    {{ __('Tenant created') }} {{ $provisioned['tenant_code'] }}{{ __(', admin account') }} {{ $provisioned['admin_username'] }}{{ __('(roles') }} {{ $provisioned['admin_role'] }}).
                    @if (! empty($provisioned['admin_password']))
                        <div style="margin-top: 6px; font-weight: 600;">{{ __('Initial Admin Password (shown once, save it now):') }}<code>{{ $provisioned['admin_password'] }}</code></div>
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
