<?php

namespace App\Console\Commands;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\V1\AuthException;
use App\Domain\Auth\V1\PasswordPolicy;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Operator recovery command: reset a tenant user's password, clear lockout
 * counters and force a password change on next login. A generated password is
 * printed once and never written to audit logs.
 */
class UserResetPasswordCommand extends Command
{
    protected $signature = 'user:reset-password
        {--tenant= : Tenant id or tenant_code}
        {--username= : Username within the tenant}
        {--password= : Explicit new password (generated and shown once if omitted)}
        {--json : Output JSON}';

    protected $description = 'Reset a tenant user password and require a password change at next login';

    public function handle(OperationLogger $logger, PasswordPolicy $policy): int
    {
        $tenantKey = trim((string) $this->option('tenant'));
        $username = trim((string) $this->option('username'));
        $provided = $this->option('password');
        $provided = is_string($provided) && $provided !== '' ? $provided : null;

        $validator = Validator::make([
            'tenant' => $tenantKey,
            'username' => $username,
        ], [
            'tenant' => ['required', 'string', 'max:64'],
            'username' => ['required', 'string', 'max:64'],
        ]);

        if ($validator->fails()) {
            return $this->failCommand($validator->errors()->first());
        }

        if ($provided !== null) {
            try {
                $policy->assertAcceptable($provided);
            } catch (AuthException $exception) {
                return $this->failCommand($exception->getMessage());
            }
        }

        $tenant = ctype_digit($tenantKey)
            ? SysTenant::query()->find((int) $tenantKey)
            : SysTenant::query()->where('tenant_code', $tenantKey)->first();

        if (! $tenant instanceof SysTenant) {
            return $this->failCommand('Tenant not found.');
        }

        $user = SysUser::query()
            ->where('tenant_id', $tenant->id)
            ->where('username', $username)
            ->first();

        if (! $user instanceof SysUser) {
            return $this->failCommand('User not found.');
        }

        $generated = null;
        $password = $provided;
        if ($password === null) {
            $password = 'Aa1!'.bin2hex(random_bytes(12));
            $generated = $password;
        }

        try {
            $user->forceFill([
                'password_hash' => Hash::make($password),
                'must_change_password' => true,
                'failed_attempts' => 0,
                'locked_until' => null,
            ])->save();

            $logger->log(
                action: 'user.password_reset',
                objectType: 'sys_user',
                objectId: (string) $user->id,
                before: ['must_change_password' => (bool) $user->must_change_password],
                after: ['password_reset' => true, 'must_change_password' => true],
                overrides: [
                    'tenant_id' => (int) $tenant->id,
                    'actor_type' => 'system',
                    'actor_id' => null,
                    'terminal' => 'service',
                ],
            );
        } catch (Throwable $exception) {
            return $this->failCommand('Password reset failed: '.$exception->getMessage());
        }

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'ok' => true,
                'tenant' => ['id' => (int) $tenant->id, 'tenant_code' => $tenant->tenant_code],
                'user' => ['id' => (int) $user->id, 'username' => $user->username],
                'password_reset' => true,
                'password' => $generated,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->line('Password reset for tenant '.$tenant->tenant_code.' user '.$user->username.'.');
        if ($generated !== null) {
            $this->line('New password (shown once): '.$generated);
        } else {
            $this->line('Password updated from --password; user must change it at next login.');
        }

        return self::SUCCESS;
    }

    private function failCommand(string $message): int
    {
        if ($this->option('json')) {
            $this->line((string) json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
