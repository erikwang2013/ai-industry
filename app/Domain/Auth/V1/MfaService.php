<?php

namespace App\Domain\Auth\V1;

use App\Domain\Audit\OperationLogger;
use App\Models\SysUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * TOTP multi-factor authentication enrollment, login verification, replay
 * protection, hashed single-use recovery codes and failed-attempt throttling.
 * Secrets and codes are never written to audit logs.
 */
final class MfaService
{
    private const RECOVERY_CODES = 8;

    private const RECOVERY_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const MAX_FAILURES = 5;

    public function __construct(
        private readonly TotpService $totp,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @return array{enabled: bool, confirmed_at: string|null, recovery_codes_remaining: int}
     */
    public function status(SysUser $user): array
    {
        $codes = $user->mfa_recovery_codes;

        return [
            'enabled' => (bool) $user->mfa_enabled,
            'confirmed_at' => $user->mfa_confirmed_at?->toIso8601String(),
            'recovery_codes_remaining' => is_array($codes) ? count($codes) : 0,
        ];
    }

    /**
     * Start or restart enrollment; returns the plaintext secret and recovery
     * codes once (only hashes are persisted).
     *
     * @return array{secret: string, otpauth_uri: string, recovery_codes: list<string>}
     */
    public function setup(SysUser $user, ?string $ip = null, string $terminal = 'api'): array
    {
        if ((bool) $user->mfa_enabled) {
            throw new AuthException('MFA_ALREADY_ENABLED', 'Multi-factor authentication is already enabled.', 409);
        }

        $secret = $this->totp->generateSecret();
        $plainCodes = [];

        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $plainCodes[] = $this->generateRecoveryCode();
        }

        $user->mfa_secret = $secret;
        $user->mfa_enabled = false;
        $user->mfa_confirmed_at = null;
        $user->mfa_last_used_step = null;
        $user->mfa_recovery_codes = array_map(fn (string $code): string => $this->hashRecoveryCode($code), $plainCodes);
        $user->save();

        $this->logger->log(
            action: 'mfa.setup',
            objectType: 'sys_user',
            objectId: (string) $user->id,
            after: ['method' => 'totp', 'recovery_codes' => count($plainCodes)],
            overrides: $this->auditOverrides($user, $ip, $terminal),
        );

        return [
            'secret' => $secret,
            'otpauth_uri' => $this->totp->otpauthUri($secret, $this->accountLabel($user)),
            'recovery_codes' => $plainCodes,
        ];
    }

    /**
     * Confirm the pending secret with a valid TOTP code and enable MFA.
     *
     * @return array{enabled: bool, confirmed_at: string|null, recovery_codes_remaining: int}
     */
    public function enable(SysUser $user, string $code, ?string $ip = null, string $terminal = 'api'): array
    {
        if ((bool) $user->mfa_enabled) {
            throw new AuthException('MFA_ALREADY_ENABLED', 'Multi-factor authentication is already enabled.', 409);
        }

        $secret = $user->mfa_secret;

        if (! is_string($secret) || $secret === '') {
            throw new AuthException('MFA_NOT_CONFIGURED', 'Run MFA setup before enabling.', 422);
        }

        if ($this->hasTooManyFailures($user, $ip)) {
            $this->logger->denied(
                action: 'mfa.enable',
                objectType: 'sys_user',
                reason: 'mfa_rate_limited',
                objectId: (string) $user->id,
                overrides: $this->auditOverrides($user, $ip, $terminal),
            );

            throw new AuthException('MFA_LOCKED', 'Too many invalid MFA attempts. Try again later.', 423);
        }

        $step = $this->totp->verify($secret, $code);

        if ($step === null) {
            $this->recordFailure($user, $ip);

            $this->logger->denied(
                action: 'mfa.enable',
                objectType: 'sys_user',
                reason: 'invalid_code',
                objectId: (string) $user->id,
                overrides: $this->auditOverrides($user, $ip, $terminal),
            );

            throw new AuthException('MFA_INVALID_CODE', 'Invalid multi-factor authentication code.', 422, [
                'code' => ['Invalid multi-factor authentication code.'],
            ]);
        }

        $this->clearFailures($user, $ip);

        $user->mfa_enabled = true;
        $user->mfa_confirmed_at = now();
        // Mark the confirmation step as used so the same code cannot be
        // replayed for a login within the same 30-second window.
        $user->mfa_last_used_step = $step;
        $user->save();

        $this->logger->log(
            action: 'mfa.enable',
            objectType: 'sys_user',
            objectId: (string) $user->id,
            after: ['mfa_enabled' => true],
            overrides: $this->auditOverrides($user, $ip, $terminal),
        );

        return $this->status($user);
    }

    /**
     * Verify MFA during login; returns the verification method used.
     *
     * @throws AuthException
     */
    public function assertLoginCode(SysUser $user, ?string $code, ?string $ip, string $terminal): ?string
    {
        if (! (bool) $user->mfa_enabled) {
            return null;
        }

        $overrides = $this->auditOverrides($user, $ip, $terminal);

        if ($code === null || trim($code) === '') {
            $this->logger->denied(
                action: 'login',
                objectType: 'sys_user',
                reason: 'mfa_required',
                objectId: (string) $user->id,
                overrides: $overrides,
            );

            throw new AuthException('MFA_REQUIRED', 'Multi-factor authentication code is required.', 401);
        }

        if ($this->hasTooManyFailures($user, $ip)) {
            $this->logger->denied(
                action: 'login',
                objectType: 'sys_user',
                reason: 'mfa_rate_limited',
                objectId: (string) $user->id,
                overrides: $overrides,
            );

            throw new AuthException('MFA_LOCKED', 'Too many invalid MFA attempts. Try again later.', 423);
        }

        $method = $this->verifyForLogin($user, $code);

        if ($method === null) {
            $this->recordFailure($user, $ip);

            $this->logger->denied(
                action: 'login',
                objectType: 'sys_user',
                reason: 'invalid_mfa_code',
                objectId: (string) $user->id,
                overrides: $overrides,
            );

            throw new AuthException('MFA_INVALID_CODE', 'Invalid multi-factor authentication code.', 401);
        }

        $this->clearFailures($user, $ip);

        return $method;
    }

    public function disable(SysUser $user, string $password, string $code, ?string $ip = null, string $terminal = 'api'): void
    {
        if (! (bool) $user->mfa_enabled) {
            throw new AuthException('MFA_NOT_ENABLED', 'Multi-factor authentication is not enabled.', 422);
        }

        $overrides = $this->auditOverrides($user, $ip, $terminal);

        if (! Hash::check($password, $user->getAuthPassword())) {
            $this->logger->denied('mfa.disable', 'sys_user', 'invalid_password', (string) $user->id, overrides: $overrides);

            throw new AuthException('INVALID_OLD_PASSWORD', 'The current password is incorrect.', 422, [
                'password' => ['The current password is incorrect.'],
            ]);
        }

        if ($this->hasTooManyFailures($user, $ip)) {
            $this->logger->denied('mfa.disable', 'sys_user', 'mfa_rate_limited', (string) $user->id, overrides: $overrides);

            throw new AuthException('MFA_LOCKED', 'Too many invalid MFA attempts. Try again later.', 423);
        }

        $method = $this->verifyCodeAtomically($user, $code);

        if ($method === null) {
            $this->recordFailure($user, $ip);

            $this->logger->denied('mfa.disable', 'sys_user', 'invalid_mfa_code', (string) $user->id, overrides: $overrides);

            throw new AuthException('MFA_INVALID_CODE', 'Invalid multi-factor authentication code.', 422, [
                'code' => ['Invalid multi-factor authentication code.'],
            ]);
        }

        $this->clearFailures($user, $ip);

        $user->mfa_enabled = false;
        $user->mfa_secret = null;
        $user->mfa_recovery_codes = null;
        $user->mfa_confirmed_at = null;
        $user->mfa_last_used_step = null;
        $user->save();

        $this->logger->log(
            action: 'mfa.disable',
            objectType: 'sys_user',
            objectId: (string) $user->id,
            before: ['mfa_enabled' => true],
            after: ['mfa_enabled' => false],
            overrides: $overrides,
        );
    }

    /**
     * Administrative reset: clears MFA enrollment so the user can re-enroll.
     *
     * @return array{enabled: bool, confirmed_at: string|null, recovery_codes_remaining: int}
     */
    public function resetForUser(SysUser $user, SysUser $actor, ?string $ip = null, string $terminal = 'api'): array
    {
        $wasEnabled = (bool) $user->mfa_enabled;

        $user->mfa_enabled = false;
        $user->mfa_secret = null;
        $user->mfa_recovery_codes = null;
        $user->mfa_confirmed_at = null;
        $user->mfa_last_used_step = null;
        $user->save();

        $this->logger->log(
            action: 'mfa.admin_reset',
            objectType: 'sys_user',
            objectId: (string) $user->id,
            before: ['mfa_enabled' => $wasEnabled],
            after: ['mfa_enabled' => false],
            overrides: [
                'tenant_id' => (int) $user->tenant_id,
                'actor_type' => 'human',
                'actor_id' => (int) $actor->id,
                'terminal' => $terminal,
                ...($ip !== null ? ['ip' => $ip] : []),
            ],
        );

        return $this->status($user);
    }

    private function verifyForLogin(SysUser $user, string $code): ?string
    {
        return $this->verifyCodeAtomically($user, $code);
    }

    /**
     * Verify a TOTP or recovery code while holding a row lock so concurrent
     * requests cannot both consume the same 30-second step or recovery code.
     * The caller's model is refreshed with the persisted replay/consumption
     * state so a later save() cannot write stale values back.
     */
    private function verifyCodeAtomically(SysUser $user, string $code): ?string
    {
        return DB::transaction(function () use ($user, $code): ?string {
            $locked = SysUser::query()->whereKey($user->id)->lockForUpdate()->first();

            if (! $locked instanceof SysUser) {
                return null;
            }

            $secret = $locked->mfa_secret;
            $step = is_string($secret) && $secret !== '' ? $this->totp->verify($secret, $code) : null;

            if ($step !== null) {
                if ($locked->mfa_last_used_step !== null && $step <= (int) $locked->mfa_last_used_step) {
                    return null;
                }

                $locked->mfa_last_used_step = $step;
                $locked->save();
                $this->syncFromLocked($user, $locked, ['mfa_last_used_step']);

                return 'totp';
            }

            if ($this->consumeRecoveryCode($locked, $code)) {
                $this->syncFromLocked($user, $locked, ['mfa_recovery_codes']);

                return 'recovery_code';
            }

            return null;
        });
    }

    /**
     * @param  list<string>  $fields
     */
    private function syncFromLocked(SysUser $user, SysUser $locked, array $fields): void
    {
        foreach ($fields as $field) {
            $user->setAttribute($field, $locked->getAttribute($field));
            $user->syncOriginalAttribute($field);
        }
    }

    private function consumeRecoveryCode(SysUser $user, string $code): bool
    {
        $normalized = $this->normalizeRecoveryCode($code);
        $codes = $user->mfa_recovery_codes;

        if ($normalized === '' || ! is_array($codes) || $codes === []) {
            return false;
        }

        $hash = hash('sha256', $normalized);
        $remaining = [];
        $matched = false;

        foreach ($codes as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            if (! $matched && hash_equals($candidate, $hash)) {
                $matched = true;

                continue;
            }

            $remaining[] = $candidate;
        }

        if (! $matched) {
            return false;
        }

        $user->mfa_recovery_codes = $remaining;
        $user->save();

        return true;
    }

    private function generateRecoveryCode(): string
    {
        $raw = '';
        $max = strlen(self::RECOVERY_ALPHABET) - 1;

        for ($i = 0; $i < 10; $i++) {
            $raw .= self::RECOVERY_ALPHABET[random_int(0, $max)];
        }

        return substr($raw, 0, 5).'-'.substr($raw, 5, 5);
    }

    private function normalizeRecoveryCode(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }

    private function hashRecoveryCode(string $code): string
    {
        return hash('sha256', $this->normalizeRecoveryCode($code));
    }

    private function accountLabel(SysUser $user): string
    {
        return $user->username;
    }

    private function throttleKey(SysUser $user, ?string $ip): string
    {
        return 'mfa:fail:'.(int) $user->id.':'.sha1((string) ($ip ?? 'unknown'));
    }

    private function hasTooManyFailures(SysUser $user, ?string $ip): bool
    {
        return RateLimiter::tooManyAttempts($this->throttleKey($user, $ip), self::MAX_FAILURES);
    }

    private function recordFailure(SysUser $user, ?string $ip): void
    {
        RateLimiter::hit($this->throttleKey($user, $ip), 300);
    }

    private function clearFailures(SysUser $user, ?string $ip): void
    {
        RateLimiter::clear($this->throttleKey($user, $ip));
    }

    /**
     * @return array{tenant_id: int, actor_type: string, actor_id: int, terminal?: string, ip?: string}
     */
    private function auditOverrides(SysUser $user, ?string $ip = null, string $terminal = 'api'): array
    {
        /** @var array{tenant_id: int, actor_type: string, actor_id: int, terminal?: string, ip?: string} $overrides */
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
}
