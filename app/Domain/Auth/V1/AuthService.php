<?php

namespace App\Domain\Auth\V1;

use App\Domain\Audit\OperationLogger;
use App\Domain\Pack\PackI18n;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\SysUserPasswordHistory;
use Erikwang2013\Security\SecurityGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * H5/API account authentication: login with tenant resolution, lockout after
 * consecutive failures, Sanctum token issuance, password change with policy
 * and history enforcement, logout, and current-user payloads. Every outcome is
 * written to B12 through OperationLogger; credentials are never logged.
 */
class AuthService
{
    public function __construct(
        private readonly OperationLogger $logger,
        private readonly PasswordPolicy $policy,
        private readonly MfaService $mfa,
        private readonly MfaPolicyService $mfaPolicy,
    ) {}

    /**
     * @return array{token: string, expires_at: string, must_change_password: bool, user: array<string, mixed>}
     */
    public function login(?string $tenantCode, string $username, string $password, ?string $ip = null, ?string $terminal = null, ?string $mfaCode = null): array
    {
        $terminal ??= 'api';
        $tenantCode = $tenantCode !== null ? trim($tenantCode) : null;

        if ($tenantCode === '') {
            $tenantCode = null;
        }

        $tenant = null;
        $user = null;

        if ($tenantCode !== null) {
            $tenant = SysTenant::query()->where('tenant_code', $tenantCode)->first();

            if (! $tenant instanceof SysTenant) {
                $this->logLoginDenied(null, null, 'tenant_not_found', $username, $ip, $terminal);

                throw new AuthException('INVALID_CREDENTIALS', 'Invalid username or password.', 401);
            }

            $user = SysUser::query()
                ->where('tenant_id', $tenant->id)
                ->where('username', $username)
                ->first();
        } else {
            $matches = SysUser::query()->where('username', $username)->limit(2)->get();

            if ($matches->count() > 1) {
                $this->logLoginDenied(null, null, 'tenant_required', $username, $ip, $terminal);

                throw new AuthException('INVALID_CREDENTIALS', 'Invalid username or password.', 401);
            }

            $candidate = $matches->first();

            if ($candidate instanceof SysUser) {
                $user = $candidate;
                $tenant = SysTenant::query()->find($user->tenant_id);

                if (! $tenant instanceof SysTenant) {
                    $this->logLoginDenied(null, null, 'tenant_not_found', $username, $ip, $terminal);

                    throw new AuthException('INVALID_CREDENTIALS', 'Invalid username or password.', 401);
                }
            }
        }

        if (! $user instanceof SysUser) {
            $this->logLoginDenied(null, $tenant, 'user_not_found', $username, $ip, $terminal);

            throw new AuthException('INVALID_CREDENTIALS', 'Invalid username or password.', 401);
        }

        if ($user->status !== 'active') {
            $this->logLoginDenied($user, $tenant, 'user_disabled', $username, $ip, $terminal);

            throw new AuthException('INVALID_CREDENTIALS', 'Invalid username or password.', 401);
        }

        $locked = $user->locked_until !== null && $user->locked_until->isFuture();

        if (! Hash::check($password, $user->getAuthPassword())) {
            if ($locked) {
                $this->logLoginDenied($user, $tenant, 'account_locked', $username, $ip, $terminal);
            } else {
                $this->handleFailedPassword($user, $tenant, $username, $ip, $terminal);
            }

            throw new AuthException('INVALID_CREDENTIALS', 'Invalid username or password.', 401);
        }

        if ($locked) {
            $this->logLoginDenied($user, $tenant, 'account_locked', $username, $ip, $terminal);

            throw new AuthException('ACCOUNT_LOCKED', 'Account is locked due to too many failed login attempts.', 423);
        }

        $this->assertTenantActive($tenant, $ip, $terminal);

        $mfaMethod = $this->mfa->assertLoginCode($user, $mfaCode, $ip, $terminal);

        $expiresAt = now()->addMinutes($this->tokenExpiryMinutes());

        $result = DB::transaction(function () use ($user, $tenant, $ip, $terminal, $expiresAt, $mfaMethod): array {
            $user->failed_attempts = 0;
            $user->locked_until = null;
            $user->last_login_at = now();
            $user->last_login_ip = $ip;
            $user->save();

            $token = $user->createToken('login:'.$terminal, ['*'], $expiresAt);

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
                overrides: $this->userAuditOverrides($user, $ip, $terminal),
            );

            return [
                'token' => $token->plainTextToken,
                'expires_at' => $expiresAt->toIso8601String(),
                'must_change_password' => (bool) $user->must_change_password,
                'user' => $this->userPayload($user, $tenant),
            ];
        });

        try {
            SecurityGuard::recordLogin((string) $user->id, $ip);
        } catch (Throwable $exception) {
            report($exception);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function me(SysUser $user): array
    {
        return $this->userPayload($user);
    }

    public function changePassword(SysUser $user, string $oldPassword, string $newPassword, ?string $ip = null): void
    {
        $overrides = $this->userAuditOverrides($user, $ip);

        if (! Hash::check($oldPassword, $user->getAuthPassword())) {
            $this->logger->denied('change_password', 'sys_user', 'invalid_old_password', (string) $user->id, overrides: $overrides);

            throw new AuthException(
                'INVALID_OLD_PASSWORD',
                'The current password is incorrect.',
                422,
                ['old_password' => ['The current password is incorrect.']],
            );
        }

        try {
            $this->policy->assertAcceptable($newPassword);
        } catch (AuthException $exception) {
            $this->logger->denied('change_password', 'sys_user', 'password_policy_violation', (string) $user->id, overrides: $overrides);

            throw $exception;
        }

        foreach ($this->recentPasswordHashes($user) as $hash) {
            if (Hash::check($newPassword, $hash)) {
                $this->logger->denied('change_password', 'sys_user', 'password_reused', (string) $user->id, overrides: $overrides);

                throw new AuthException(
                    'PASSWORD_REUSED',
                    'Password was used recently and cannot be reused.',
                    422,
                    ['new_password' => ['Password was used recently and cannot be reused.']],
                );
            }
        }

        $mustChangePassword = (bool) $user->must_change_password;

        $currentToken = $this->currentToken($user);
        $currentTokenId = $currentToken instanceof PersonalAccessToken && $currentToken->exists
            ? (int) $currentToken->id
            : null;

        DB::transaction(function () use ($user, $newPassword, $overrides, $mustChangePassword, $currentTokenId): void {
            SysUserPasswordHistory::create([
                'tenant_id' => $user->tenant_id,
                'user_id' => $user->id,
                'password_hash' => $user->getAuthPassword(),
            ]);

            $user->password_hash = Hash::make($newPassword);
            $user->must_change_password = false;
            $user->failed_attempts = 0;
            $user->locked_until = null;
            $user->save();

            // Revoke every other session token; the caller's current token stays valid.
            if ($currentTokenId !== null) {
                $user->tokens()->where('id', '!=', $currentTokenId)->delete();
            } else {
                $user->tokens()->delete();
            }

            $this->logger->log(
                action: 'change_password',
                objectType: 'sys_user',
                objectId: (string) $user->id,
                before: ['must_change_password' => $mustChangePassword],
                after: [
                    'password_changed' => true,
                    'must_change_password' => false,
                ],
                overrides: $overrides,
            );
        });
    }

    public function logoutCurrent(SysUser $user, ?string $ip = null, ?string $terminal = null): void
    {
        DB::transaction(function () use ($user, $ip, $terminal): void {
            $token = $this->currentToken($user);

            if ($token instanceof PersonalAccessToken && $token->exists) {
                $token->delete();
            }

            $this->logger->log(
                action: 'logout',
                objectType: 'sys_user',
                objectId: (string) $user->id,
                overrides: $this->userAuditOverrides($user, $ip, $terminal),
            );
        });
    }

    public function logoutAll(SysUser $user, ?string $ip = null, ?string $terminal = null): void
    {
        DB::transaction(function () use ($user, $ip, $terminal): void {
            $user->tokens()->delete();

            $this->logger->log(
                action: 'logout_all',
                objectType: 'sys_user',
                objectId: (string) $user->id,
                overrides: $this->userAuditOverrides($user, $ip, $terminal),
            );
        });
    }

    private function handleFailedPassword(SysUser $user, SysTenant $tenant, string $username, ?string $ip, string $terminal): never
    {
        DB::transaction(function () use ($user, $tenant, $username, $ip, $terminal): void {
            $locked = SysUser::query()->lockForUpdate()->find($user->id);

            if (! $locked instanceof SysUser) {
                $this->logLoginDenied($user, $tenant, 'user_not_found', $username, $ip, $terminal);

                return;
            }

            if ($locked->locked_until !== null && $locked->locked_until->isFuture()) {
                $this->logLoginDenied($locked, $tenant, 'account_locked', $username, $ip, $terminal);

                return;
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

            $this->logLoginDenied($locked, $tenant, 'wrong_password', $username, $ip, $terminal);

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
                    overrides: $this->userAuditOverrides($locked, $ip, $terminal),
                );
            }
        });

        // Lockout state is only revealed after a correct password; wrong passwords
        // always look identical so accounts/tenants cannot be enumerated or locked
        // out with distinguishable responses.
        throw new AuthException('INVALID_CREDENTIALS', 'Invalid username or password.', 401);
    }

    private function assertTenantActive(SysTenant $tenant, ?string $ip, string $terminal): void
    {
        if ($tenant->status === 'terminated') {
            $this->logger->denied(
                action: 'login',
                objectType: 'sys_tenant',
                reason: 'tenant_terminated',
                objectId: (string) $tenant->id,
                overrides: $this->tenantAuditOverrides($tenant, $ip, $terminal),
            );

            throw new AuthException('TENANT_TERMINATED', 'Tenant has been terminated.', 403);
        }

        if ($tenant->status !== 'active') {
            $this->logger->denied(
                action: 'login',
                objectType: 'sys_tenant',
                reason: 'tenant_inactive',
                objectId: (string) $tenant->id,
                overrides: $this->tenantAuditOverrides($tenant, $ip, $terminal),
            );

            throw new AuthException('TENANT_INACTIVE', 'Tenant is not active.', 403);
        }
    }

    private function logLoginDenied(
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
            after: $username !== null ? ['username' => $username] : null,
            overrides: $overrides,
        );
    }

    /**
     * @return list<string>
     */
    private function recentPasswordHashes(SysUser $user): array
    {
        $limit = $this->policy->historySize();
        $hashes = [];

        if ($limit > 0) {
            $history = SysUserPasswordHistory::query()
                ->where('tenant_id', $user->tenant_id)
                ->where('user_id', $user->id)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit($limit)
                ->pluck('password_hash');

            foreach ($history as $hash) {
                if (is_string($hash)) {
                    $hashes[] = $hash;
                }
            }
        }

        $hashes[] = $user->getAuthPassword();

        return $hashes;
    }

    /**
     * @return array<string, mixed>
     */
    private function userPayload(SysUser $user, ?SysTenant $tenant = null): array
    {
        $tenant ??= $user->tenant;
        $user->loadMissing('roles');

        return [
            'id' => $user->id,
            'username' => $user->username,
            'name' => $user->name,
            'mobile' => $user->mobile,
            'email' => $user->email,
            'tenant_id' => $user->tenant_id,
            'tenant_code' => $tenant?->tenant_code,
            'timezone' => $tenant?->timezone,
            'locale' => $tenant?->locale,
            'user_locale' => $user->locale,
            'must_change_password' => (bool) $user->must_change_password,
            'mfa_enabled' => (bool) $user->mfa_enabled,
            'mfa_setup_required' => $this->mfaPolicy->setupRequired($user),
            'roles' => $user->roles->map(static fn (SysRole $role): array => [
                'id' => $role->id,
                'role_code' => $role->role_code,
                'name' => (string) PackI18n::t($role->name),
                'archetype' => $role->archetype,
                'is_readonly' => (bool) $role->is_readonly,
            ])->values()->all(),
        ];
    }

    /**
     * @return array{tenant_id: int, actor_type: string, actor_id: null, terminal: string, ip?: string}
     */
    private function tenantAuditOverrides(SysTenant $tenant, ?string $ip, string $terminal): array
    {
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

        return $overrides;
    }

    /**
     * @return array{tenant_id: int, actor_type: string, actor_id: int, terminal?: string, ip?: string}
     */
    private function userAuditOverrides(SysUser $user, ?string $ip, ?string $terminal = null): array
    {
        /** @var array{tenant_id: int, actor_type: string, actor_id: int, terminal?: string, ip?: string} $overrides */
        $overrides = [
            'tenant_id' => $user->tenant_id,
            'actor_type' => 'human',
            'actor_id' => $user->id,
        ];

        if ($terminal !== null) {
            $overrides['terminal'] = $terminal;
        }

        if ($ip !== null) {
            $overrides['ip'] = $ip;
        }

        return $overrides;
    }

    private function currentToken(SysUser $user): mixed
    {
        return $user->currentAccessToken();
    }

    private function tokenExpiryMinutes(): int
    {
        return max(1, (int) config('auth.token_expiry_minutes', 480));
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
