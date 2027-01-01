<?php

namespace App\Filament\Pages;

use App\Domain\Auth\V1\AuthException;
use App\Domain\Auth\V1\AuthService;
use App\Domain\Auth\V1\MfaPolicyService;
use App\Domain\Auth\V1\MfaService;
use App\Domain\Auth\V1\SessionService;
use App\Filament\Support\AdminPage;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Self-service password change and MFA/TOTP enrollment for the signed-in admin
 * user. Uses the same AuthService/MfaService as the API and H5 profile; secrets
 * and recovery codes are shown once and audited without logging sensitive values.
 */
class AccountSecurity extends AdminPage
{
    protected string $view = 'filament.pages.account-security';

    protected static ?string $slug = 'account-security';

    public function getTitle(): string|Htmlable
    {
        return __('Account Security');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Account Security');
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('System Configuration');
    }

    protected static ?int $navigationSort = 8;

    protected static string $requiredPermission = '';

    protected static string $permissionResource = '';

    public string $code = '';

    public string $password = '';

    public string $currentPassword = '';

    public string $newPassword = '';

    public string $confirmPassword = '';

    /** @var array{secret: string, otpauth_uri: string, recovery_codes: list<string>}|null */
    public ?array $setup = null;

    /** @var array{enabled: bool, confirmed_at: string|null, recovery_codes_remaining: int} */
    public array $status = ['enabled' => false, 'confirmed_at' => null, 'recovery_codes_remaining' => 0];

    public function mount(MfaService $mfa): void
    {
        $this->status = $mfa->status($this->user());
    }

    public function changePassword(): void
    {
        $this->clearMessages();

        if ($this->currentPassword === '' || $this->newPassword === '' || $this->confirmPassword === '') {
            $this->fail(__('Please enter the current password, new password and confirmation.'));

            return;
        }

        if ($this->newPassword !== $this->confirmPassword) {
            $this->fail(__('The two new passwords do not match.'));

            return;
        }

        try {
            $user = $this->user();
            app(AuthService::class)->changePassword($user, $this->currentPassword, $this->newPassword, request()->ip());
            $user->refresh();
            Auth::guard('admin')->login($user);
            session()->regenerate();
            $this->currentPassword = '';
            $this->newPassword = '';
            $this->confirmPassword = '';
            $this->notify(__('Login password changed.'));
        } catch (AuthException $exception) {
            $this->fail($exception->getMessage());
        } catch (Throwable) {
            $this->fail(__('Failed to change password; please try again later.'));
        }
    }

    public function startSetup(): void
    {
        $this->clearMessages();

        try {
            $this->setup = app(MfaService::class)->setup($this->user(), request()->ip(), 'pc');
            $this->status = app(MfaService::class)->status($this->user());
            $this->code = '';
            $this->notify(__('MFA secret and recovery codes generated. Add the secret to your authenticator and submit the 6-digit code to confirm.'));
        } catch (AuthException $exception) {
            $this->fail($exception->getMessage());
        } catch (Throwable) {
            $this->fail(__('Failed to generate MFA setup.'));
        }
    }

    public function enable(): void
    {
        $this->clearMessages();

        if (trim($this->code) === '') {
            $this->fail(__('Please enter the 6-digit code from your authenticator.'));

            return;
        }

        try {
            $this->status = app(MfaService::class)->enable($this->user(), trim($this->code), request()->ip(), 'pc');
            $this->setup = null;
            $this->code = '';
            $this->notify(__('MFA has been enabled.'));
        } catch (AuthException $exception) {
            $this->fail($exception->getMessage());
        } catch (Throwable) {
            $this->fail(__('Failed to enable MFA.'));
        }
    }

    public function cancelSetup(): void
    {
        $this->clearMessages();
        $this->setup = null;
        $this->code = '';
    }

    public function disable(): void
    {
        $this->clearMessages();

        if ($this->password === '' || trim($this->code) === '') {
            $this->fail(__('Please enter your current password and a code or recovery code.'));

            return;
        }

        try {
            app(MfaService::class)->disable($this->user(), $this->password, trim($this->code), request()->ip(), 'pc');
            $this->status = app(MfaService::class)->status($this->user());
            $this->password = '';
            $this->code = '';
            $this->notify(__('MFA has been disabled.'));
        } catch (AuthException $exception) {
            $this->fail($exception->getMessage());
        } catch (Throwable) {
            $this->fail(__('Failed to disable MFA.'));
        }
    }

    public function revokeSession(int $tokenId): void
    {
        $this->clearMessages();

        try {
            app(SessionService::class)->revoke($this->user(), $tokenId, null, null, request()->ip(), 'pc');
            $this->notify(__('API session revoked.'));
        } catch (AuthException $exception) {
            $this->fail($exception->getMessage());
        } catch (Throwable) {
            $this->fail(__('Failed to revoke session.'));
        }
    }

    public function revokeOtherSessions(): void
    {
        $this->clearMessages();

        try {
            $count = app(SessionService::class)->revokeOthers($this->user(), null, null, request()->ip(), 'pc');
            $this->notify(__('Revoked ').$count.__(' API sessions.'));
        } catch (Throwable) {
            $this->fail(__('Failed to revoke session.'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $this->status = app(MfaService::class)->status($this->user());

        $sessionsError = false;

        try {
            $sessions = app(SessionService::class)->list($this->user());
        } catch (Throwable) {
            $sessions = [];
            $sessionsError = true;
        }
        $policyRequired = false;

        try {
            $policyRequired = app(MfaPolicyService::class)->setupRequired($this->user());
        } catch (Throwable) {
            $policyRequired = false;
        }

        return [
            'status' => $this->status,
            'sessions' => $sessions,
            'sessionsError' => $sessionsError,
            'policyRequired' => $policyRequired,
            'mustChangePassword' => (bool) $this->user()->must_change_password,
        ];
    }
}
