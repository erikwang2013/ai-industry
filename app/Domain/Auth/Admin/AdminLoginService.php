<?php

namespace App\Domain\Auth\Admin;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\V1\AuthException;
use App\Domain\Auth\V1\MfaService;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Session login for the Filament admin panel. Mirrors AuthService lockout and
 * B12 audit rules without issuing a Sanctum token; credentials are never logged.
 */
final class AdminLoginService
{
    // B12 terminal check allows pc/h5/service/api; admin panel is a browser terminal.
    public const TERMINAL = 'pc';

    public function __construct(
        private readonly OperationLogger $logger,
        private readonly MfaService $mfa,
    ) {}

    /**
     * @throws AuthException
     */
    public function attempt(?string $tenantCode, string $username, string $password, ?string $ip = null, ?string $mfaCode = null): SysUser
    {
        $terminal = self::TERMINAL;
        $tenantCode = $tenantCode !== null ? trim($tenantCode) : '';
        $username = trim($username);
        $tenant = null;
        $user = null;

        if ($tenantCode !== '') {
            $tenant = SysTenant::query()->where('tenant_code', $tenantCode)->first();

            if (! $tenant instanceof SysTenant) {
                $this->logDenied(null, null, 'tenant_not_found', $username, $ip, $terminal);

                throw new AuthException('TENANT_NOT_FOUND', 'Tenant not found.', 403);
            }

            $this->assertTenantActive($tenant, $ip, $terminal);

            $user = SysUser::query()
                ->where('tenant_id', $tenant->id)
                ->where('username', $username)
                ->first();
        } else {
            $matches = SysUser::query()->where('username', $username)->limit(2)->get();

            if ($matches->count() > 1) {
                $this->logDenied(null, null, 'tenant_required', $username, $ip, $terminal);

                throw new AuthException(
                    'TENANT_REQUIRED',
                    'Tenant code is required when the username exists in multiple tenants.',
                    422,
                );
            }

            $candidate = $matches->first();

            if ($candidate instanceof SysUser) {
                $user = $candidate;
                $tenant = SysTenant::query()->find($user->tenant_id);

                if (! $tenant instanceof SysTenant) {
                    $this->logDenied(null, null, 'tenant_not_found', $username, $ip, $terminal);

                    throw new AuthException('TENANT_NOT_FOUND', 'Tenant not found.', 403);
                }

                $this->assertTenantActive($tenant, $ip, $terminal);
            }
        }

        if (! $user instanceof SysUser) {
            $this->logDenied(null, $tenant, 'user_not_found', $username, $ip, $terminal);

            throw new AuthException('INVALID_CREDENTIALS', 'Invalid username or password.', 401);
        }

        if ($user->status !== 'active') {
            $this->logDenied($user, $tenant, 'user_disabled', $username, $ip, $terminal);

            throw new AuthException('INVALID_CREDENTIALS', 'Invalid username or password.', 401);
        }

        if ($user->locked_until !== null && $user->locked_until->isFuture()) {
            $this->logDenied($user, $tenant, 'account_locked', $username, $ip, $terminal);

            throw new AuthException('ACCOUNT_LOCKED', 'Account is locked due to too many failed login attempts.', 423);
        }

        if (! Hash::check($password, $user->getAuthPassword())) {
            $this->handleFailedPassword($user, $tenant, $username, $ip, $terminal);
        }

        $mfaMethod = $this->mfa->assertLoginCode($user, $mfaCode, $ip, $terminal);

        DB::transaction(function () use ($user, $tenant, $ip, $terminal, $mfaMethod): void {
            $user->failed_attempts = 0;
            $user->locked_until = null;
            $user->last_login_at = now();
            $user->last_login_ip = $ip;
            $user->save();

            $this->logger->log(
                action: 'login',
                objectType: 'sys_user',
                objectId: (string) $user->id,
                after: [
                    'username' => $user->username,
                    'tenant_code' => $tenant->tenant_code,
                    'terminal' => $terminal,
                    'mfa_method' => $mfaMethod,
                ],
                overrides: $this->userOverrides($user, $ip, $terminal),
            );
        });

        return $user->refresh();
    }

    public function logout(SysUser $user, ?string $ip = null): void
    {
        $this->logger->log(
            action: 'logout',
            objectType: 'sys_user',
            objectId: (string) $user->id,
            overrides: $this->userOverrides($user, $ip, self::TERMINAL),
        );
    }

    private function handleFailedPassword(SysUser $user, SysTenant $tenant, string $username, ?string $ip, string $terminal): never
    {
        $outcome = DB::transaction(function () use ($user, $tenant, $username, $ip, $terminal): string {
            $locked = SysUser::query()->lockForUpdate()->find($user->id);

            if (! $locked instanceof SysUser) {
                $this->logDenied($user, $tenant, 'user_not_found', $username, $ip, $terminal);

                return 'failed';
            }

            if ($locked->locked_until !== null && $locked->locked_until->isFuture()) {
                $this->logDenied($locked, $tenant, 'account_locked', $username, $ip, $terminal);

                return 'locked';
            }

            if ($locked->locked_until !== null) {
                $locked->failed_attempts = 0;
                $locked->locked_until = null;
            }

            $locked->failed_attempts++;
            $triggered = $locked->failed_attempts >= $this->maxLoginAttempts();

            if ($triggered) {
                $locked->locked_until = now()->addMinutes($this->lockMinutes());
            }

            $locked->save();

            $this->logDenied($locked, $tenant, 'wrong_password', $username, $ip, $terminal);

            if ($triggered) {
                $this->logger->denied(
                    action: 'lockout',
                    objectType: 'sys_user',
                    reason: 'max_failed_attempts',
                    objectId: (string) $locked->id,
                    after: [
                        'failed_attempts' => $locked->failed_attempts,
                        'locked_until' => $locked->locked_until?->toIso8601String(),
                    ],
                    overrides: $this->userOverrides($locked, $ip, $terminal),
                );
            }

            return $triggered ? 'locked' : 'failed';
        });

        if ($outcome === 'locked') {
            throw new AuthException('ACCOUNT_LOCKED', 'Account is locked due to too many failed login attempts.', 423);
        }

        throw new AuthException('INVALID_CREDENTIALS', 'Invalid username or password.', 401);
    }

    private function assertTenantActive(SysTenant $tenant, ?string $ip, string $terminal): void
    {
        if ($tenant->status !== 'active') {
            $reason = $tenant->status === 'terminated' ? 'tenant_terminated' : 'tenant_inactive';
            /** @var array{tenant_id: int, actor_type: string, actor_id: null, terminal: string, ip?: string} $overrides */
            $overrides = [
                'tenant_id' => $tenant->id,
                'actor_type' => 'human',
                'actor_id' => null,
                'terminal' => $terminal,
            ];

            if ($ip !== null) {
                $overrides['ip'] = $ip;
            }

            $this->logger->denied(
                action: 'login',
                objectType: 'sys_tenant',
                reason: $reason,
                objectId: (string) $tenant->id,
                overrides: $overrides,
            );

            throw new AuthException(
                $tenant->status === 'terminated' ? 'TENANT_TERMINATED' : 'TENANT_INACTIVE',
                $tenant->status === 'terminated' ? 'Tenant has been terminated.' : 'Tenant is not active.',
                403,
            );
        }
    }

    private function logDenied(
        ?SysUser $user,
        ?SysTenant $tenant,
        string $reason,
        ?string $username,
        ?string $ip,
        string $terminal,
    ): void {
        /** @var array{tenant_id: int, actor_type: string, actor_id: int|null, terminal: string, ip?: string} $overrides */
        $overrides = [
            'tenant_id' => $tenant !== null ? $tenant->id : 0,
            'actor_type' => 'human',
            'actor_id' => $user?->id,
            'terminal' => $terminal,
        ];

        if ($ip !== null) {
            $overrides['ip'] = $ip;
        }

        $this->logger->denied(
            action: 'login',
            objectType: 'sys_user',
            reason: $reason,
            objectId: $user !== null ? (string) $user->id : null,
            after: $username !== null && $username !== '' ? ['username' => $username] : null,
            overrides: $overrides,
        );
    }

    /**
     * @return array{tenant_id: int, actor_type: string, actor_id: int, terminal: string, ip?: string}
     */
    private function userOverrides(SysUser $user, ?string $ip, string $terminal): array
    {
        /** @var array{tenant_id: int, actor_type: string, actor_id: int, terminal: string, ip?: string} $overrides */
        $overrides = [
            'tenant_id' => (int) $user->tenant_id,
            'actor_type' => 'human',
            'actor_id' => (int) $user->id,
            'terminal' => $terminal,
        ];

        if ($ip !== null) {
            $overrides['ip'] = $ip;
        }

        return $overrides;
    }

    private function maxLoginAttempts(): int
    {
        return max(1, (int) config('auth.login.max_attempts', 5));
    }

    private function lockMinutes(): int
    {
        return max(1, (int) config('auth.login.lock_minutes', 30));
    }
}
