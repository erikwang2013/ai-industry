<x-filament-panels::page>
    <div class="adm-stack">
        @if ($notice)
            <div class="adm-flash-ok">{{ $notice }}</div>
        @endif
        @if ($errorMessage)
            <div class="adm-flash-err">{{ $errorMessage }}</div>
        @endif
        @if (($policyRequired ?? false) && ! $status['enabled'])
            <div class="adm-flash-err">{{ __('Security policy requires MFA for this account; other admin pages and admin APIs are restricted until enrollment is completed and enabled.') }}</div>
        @endif
        @if ($mustChangePassword ?? false)
            <div class="adm-flash-err">{{ __('This account still uses the initial password; change the login password before using the admin panel.') }}</div>
        @endif

        <div class="adm-card">
            <h2 class="adm-section-title">{{ __('Change Login Password') }}</h2>
            <div class="adm-hint" style="margin-top: 0;">{{ __('After saving, this account\'s forced initial password change flag is cleared. Use at least 10 characters including at least 3 of uppercase, lowercase, digits and symbols, and do not reuse the last 3 passwords.') }}</div>
            <div class="adm-grid adm-grid-2" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-pw-current">{{ __('Current Password') }}</label>
                    <input id="adm-pw-current" class="adm-input" type="password" wire:model="currentPassword" autocomplete="current-password">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-pw-new">{{ __('New Password') }}</label>
                    <input id="adm-pw-new" class="adm-input" type="password" wire:model="newPassword" autocomplete="new-password">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-pw-confirm">{{ __('Confirm New Password') }}</label>
                    <input id="adm-pw-confirm" class="adm-input" type="password" wire:model="confirmPassword" autocomplete="new-password">
                </div>
            </div>
            <button type="button" class="adm-btn adm-btn-primary" wire:click="changePassword" wire:loading.attr="disabled">{{ __('Save New Password') }}</button>
        </div>

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">
                    {{ __('Multi-Factor Authentication (TOTP)') }}
                    <span class="adm-badge {{ $status['enabled'] ? 'adm-badge-ok' : 'adm-badge-warn' }}">{{ $status['enabled'] ? __('Enabled') : __('Not enabled') }}</span>
                </h2>
            </div>
            <div class="adm-hint">{{ __('Use a TOTP app such as Google Authenticator or Microsoft Authenticator; after enabling, sign-in requires a 6-digit code or one-time recovery code. Remaining recovery codes:') }}{{ $status['recovery_codes_remaining'] }} {{ __(' items.') }}</div>
        </div>

        @if ($status['enabled'])
            <div class="adm-card">
                <h2 class="adm-section-title">{{ __('Disable MFA') }}</h2>
                <div class="adm-field">
                    <label class="adm-label" for="adm-mfa-password">{{ __('Current Login Password') }}</label>
                    <input id="adm-mfa-password" class="adm-input" type="password" wire:model="password" autocomplete="current-password">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-mfa-disable-code">{{ __('Code or Recovery Code') }}</label>
                    <input id="adm-mfa-disable-code" class="adm-input" type="text" wire:model="code" inputmode="numeric" autocomplete="one-time-code" placeholder="{{ __('6-digit code or recovery code') }}">
                </div>
                <button type="button" class="adm-btn adm-btn-danger" wire:click="disable" wire:confirm="{{ __('Disable MFA?') }}" wire:loading.attr="disabled">{{ __('Confirm Disable') }}</button>
            </div>
        @elseif ($setup !== null)
            <div class="adm-card">
                <h2 class="adm-section-title">{{ __('Bind Authenticator') }}</h2>
                <div class="adm-grid adm-grid-2" style="margin-top: 12px;">
                    <div>
                        <div class="adm-muted">{{ __('Enter secret manually (base32)') }}</div>
                        <div class="adm-row" style="align-items: flex-start;">
                            <code id="adm-mfa-secret" class="adm-code" style="word-break: break-all; flex: 1;">{{ $setup['secret'] ?? '' }}</code>
                            <button type="button" class="adm-btn adm-btn-sm" onclick="navigator.clipboard && navigator.clipboard.writeText(document.getElementById('adm-mfa-secret').textContent)">{{ __('Copy Secret') }}</button>
                        </div>
                    </div>
                    <div>
                        <div class="adm-muted">otpauth URI</div>
                        <div class="adm-row" style="align-items: flex-start;">
                            <code class="adm-code" style="word-break: break-all; flex: 1;">{{ $setup['otpauth_uri'] ?? '' }}</code>
                            <a class="adm-btn adm-btn-sm" href="{{ $setup['otpauth_uri'] ?? '#' }}">{{ __('Open Authenticator') }}</a>
                        </div>
                    </div>
                </div>
                <div class="adm-field" style="margin-top: 12px;">
                    <label class="adm-label">{{ __('Recovery Codes (shown once, save offline)') }}</label>
                    <div class="adm-code" style="word-break: break-all;">{{ implode('  ', $setup['recovery_codes'] ?? []) }}</div>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-mfa-enable-code">{{ __('Authenticator Code') }}</label>
                    <input id="adm-mfa-enable-code" class="adm-input" type="text" wire:model="code" inputmode="numeric" autocomplete="one-time-code" placeholder="{{ __('Enter 6-digit code') }}">
                </div>
                <div class="adm-row" style="gap: 8px;">
                    <button type="button" class="adm-btn adm-btn-primary" wire:click="enable" wire:loading.attr="disabled">{{ __('Confirm Enable') }}</button>
                    <button type="button" class="adm-btn" wire:click="cancelSetup" wire:loading.attr="disabled">{{ __('Cancel') }}</button>
                </div>
            </div>
        @else
            <div class="adm-card">
                <h2 class="adm-section-title">{{ __('Enable MFA') }}</h2>
                <div class="adm-hint">{{ __('Generates a TOTP secret, otpauth:// URI and 8 one-time recovery codes; add the secret to your authenticator and submit the code to confirm.') }}</div>
                <button type="button" class="adm-btn adm-btn-primary" style="margin-top: 12px;" wire:click="startSetup" wire:loading.attr="disabled">{{ __('Generate and Bind') }}</button>
            </div>
        @endif

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">{{ __('API Sessions (recent devices kept)') }}</h2>
                @if (count($sessions) > 1)
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="revokeOtherSessions" wire:confirm="{{ __('Revoke all API sessions?') }}" wire:loading.attr="disabled">{{ __('Revoke All API Sessions') }}</button>
                @endif
            </div>
            <div class="adm-hint">{{ __('Use Sign Out for admin browser sessions; this manages API/PWA Sanctum token sessions and revoked devices must sign in again.') }}</div>
            @if ($sessionsError ?? false)
                <div class="adm-empty">{{ __('Failed to load API sessions. Please refresh and try again later.') }}</div>
            @elseif ($sessions === [])
                <div class="adm-empty">{{ __('No active API sessions.') }}</div>
            @else
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>{{ __('Session Name') }}</th>
                                <th>{{ __('Created At') }}</th>
                                <th>{{ __('Last Used') }}</th>
                                <th>{{ __('Expires At') }}</th>
                                <th>{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($sessions as $session)
                                <tr wire:key="admin-session-{{ $session['id'] }}">
                                    <td><span class="adm-code">{{ $session['name'] }}</span></td>
                                    <td>{{ $session['created_at'] ?? '-' }}</td>
                                    <td>{{ $session['last_used_at'] ?? '-' }}</td>
                                    <td>{{ $session['expires_at'] ?? '-' }}</td>
                                    <td>
                                        <button type="button" class="adm-btn adm-btn-sm" wire:click="revokeSession({{ $session['id'] }})" wire:confirm="{{ __('Revoke this API session?') }}" wire:loading.attr="disabled">{{ __('Revoke') }}</button>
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
