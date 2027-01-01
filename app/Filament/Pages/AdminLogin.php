<?php

namespace App\Filament\Pages;

use App\Domain\Auth\Admin\AdminLoginService;
use App\Domain\Auth\V1\AuthException;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

/**
 * Custom panel login: tenant code + username + password, delegated to
 * AdminLoginService for lockout and B12 audit. Reads the admin guard only.
 */
class AdminLogin extends Login
{
    protected string $view = 'filament.pages.admin-login';

    public function mount(): void
    {
        if (Filament::auth()->check()) {
            redirect()->intended(Filament::getUrl());
        }

        $this->data = [
            'tenant_code' => '',
            'username' => '',
            'password' => '',
            'mfa_code' => '',
        ];
    }

    public function getTitle(): string|Htmlable
    {
        return __('Admin Panel Login');
    }

    public function hasLogo(): bool
    {
        return false;
    }

    public function authenticate(): ?LoginResponse
    {
        try {
            $this->rateLimit(10);
        } catch (TooManyRequestsException $exception) {
            $this->addError('data.username', __('Too many login attempts. Try again in ').$exception->secondsUntilAvailable.__(' seconds.'));

            return null;
        }

        $this->validate([
            'data.tenant_code' => ['nullable', 'string', 'max:32'],
            'data.username' => ['required', 'string', 'max:64'],
            'data.password' => ['required', 'string', 'max:128'],
            'data.mfa_code' => ['nullable', 'string', 'max:32'],
        ]);

        $tenantCode = is_string($this->data['tenant_code'] ?? null) ? trim($this->data['tenant_code']) : '';

        try {
            $user = app(AdminLoginService::class)->attempt(
                $tenantCode !== '' ? $tenantCode : null,
                (string) ($this->data['username'] ?? ''),
                (string) ($this->data['password'] ?? ''),
                request()->ip(),
                is_string($this->data['mfa_code'] ?? null) && trim($this->data['mfa_code']) !== '' ? trim($this->data['mfa_code']) : null,
            );
        } catch (AuthException $exception) {
            $field = match (true) {
                $exception->errorCode === 'TENANT_REQUIRED' || str_starts_with($exception->errorCode, 'TENANT_') => 'data.tenant_code',
                in_array($exception->errorCode, ['MFA_REQUIRED', 'MFA_INVALID_CODE', 'MFA_LOCKED'], true) => 'data.mfa_code',
                default => 'data.username',
            };

            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }

        if (! $user->canAccessPanel(Filament::getCurrentOrDefaultPanel())) {
            throw ValidationException::withMessages(['data.username' => __('This account is not allowed to access the admin panel.')]);
        }

        Filament::auth()->login($user, false);
        session()->regenerate();
        $this->data['password'] = '';
        $this->data['mfa_code'] = '';

        return app(LoginResponse::class);
    }
}
