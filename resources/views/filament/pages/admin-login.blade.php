<x-filament-panels::page.simple heading="{{ __('Admin Panel') }}" subheading="{{ __('Sign in with a platform or tenant account') }}">
    <form wire:submit="authenticate" class="adm-login-card">
        <div class="adm-field">
            <label class="adm-label" for="adm-tenant-code">{{ __('Tenant Code (optional)') }}</label>
            <input
                id="adm-tenant-code"
                class="adm-input"
                type="text"
                wire:model="data.tenant_code"
                autocomplete="organization"
                placeholder="{{ __('e.g. DEMO; required when the username exists in multiple tenants') }}"
            >
            @error('data.tenant_code')
                <div class="adm-error">{{ $message }}</div>
            @enderror
        </div>

        <div class="adm-field">
            <label class="adm-label" for="adm-username">{{ __('Username') }}</label>
            <input
                id="adm-username"
                class="adm-input"
                type="text"
                wire:model="data.username"
                autocomplete="username"
                autofocus
                required
            >
            @error('data.username')
                <div class="adm-error">{{ $message }}</div>
            @enderror
        </div>

        <div class="adm-field">
            <label class="adm-label" for="adm-password">{{ __('Password') }}</label>
            <input
                id="adm-password"
                class="adm-input"
                type="password"
                wire:model="data.password"
                autocomplete="current-password"
                required
            >
            @error('data.password')
                <div class="adm-error">{{ $message }}</div>
            @enderror
        </div>

        <div class="adm-field">
            <label class="adm-label" for="adm-mfa-code">{{ __('MFA code (required when MFA is enabled)') }}</label>
            <input
                id="adm-mfa-code"
                class="adm-input"
                type="text"
                inputmode="numeric"
                wire:model="data.mfa_code"
                autocomplete="one-time-code"
                placeholder="{{ __('6-digit code or recovery code; leave blank if MFA is not enabled') }}"
            >
            @error('data.mfa_code')
                <div class="adm-error">{{ $message }}</div>
            @enderror
        </div>

        <button type="submit" class="adm-btn adm-btn-primary adm-btn-block" wire:loading.attr="disabled">
            <span wire:loading.remove wire:target="authenticate">{{ __('Sign In') }}</span>
            <span wire:loading wire:target="authenticate">{{ __('Signing in…') }}</span>
        </button>

        <p class="adm-hint">{{ __('Sign-ins, sign-outs and failed attempts are audited; 5 consecutive failures lock the account for 30 minutes.') }}</p>
        <div class="adm-row" style="justify-content: center; gap: 12px; margin-top: 8px;">
            <a class="adm-link" href="{{ request()->fullUrlWithQuery(['locale' => 'zh_CN']) }}">{{ __('Chinese') }}</a>
            <a class="adm-link" href="{{ request()->fullUrlWithQuery(['locale' => 'en']) }}">{{ __('English') }}</a>
        </div>
    </form>
</x-filament-panels::page.simple>
