<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\FormatsJsonOutput;
use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\RolePermissionMatcher;
use App\Domain\Auth\V1\AuthException;
use App\Domain\Auth\V1\PasswordPolicy;
use App\Domain\Pack\PackPublisher;
use App\Models\PackRegistry;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * First-run bootstrap for one-click installs: ensure an active platform
 * tenant, a BASE_PLATFORM_ADMIN role/user and publish the built-in industry
 * packs. Idempotent: existing admin passwords are only changed when
 * --admin-password is explicitly provided; pack publishing is checksum
 * idempotent via PackPublisher. Plaintext passwords are never stored or
 * logged beyond the one-time generated output.
 */
class SystemBootstrapCommand extends Command
{
    use FormatsJsonOutput;

    protected $signature = 'system:bootstrap
        {--tenant-code=platform : Platform tenant code}
        {--tenant-name=AI Industry Platform : Platform tenant name}
        {--admin-username=admin : Initial platform admin username}
        {--admin-name=System Administrator : Display name}
        {--admin-password= : Initial password (generated when omitted; printed once)}
        {--no-packs : Skip publishing built-in industry packs}
        {--json : Output JSON}';

    protected $description = 'Bootstrap the platform tenant, initial platform admin and built-in industry packs';

    public function handle(PackPublisher $publisher, OperationLogger $logger, PasswordPolicy $policy): int
    {
        $tenantCode = trim((string) $this->option('tenant-code'));
        $tenantName = trim((string) $this->option('tenant-name'));
        $username = trim((string) $this->option('admin-username'));
        $adminName = trim((string) $this->option('admin-name'));
        $providedPassword = $this->option('admin-password');
        $providedPassword = is_string($providedPassword) && $providedPassword !== '' ? $providedPassword : null;

        $validator = Validator::make([
            'tenant_code' => $tenantCode,
            'tenant_name' => $tenantName,
            'admin_username' => $username,
            'admin_name' => $adminName,
        ], [
            'tenant_code' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z][A-Za-z0-9_-]{1,31}$/'],
            'tenant_name' => ['required', 'string', 'max:128'],
            'admin_username' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z][A-Za-z0-9_.-]{1,31}$/'],
            'admin_name' => ['required', 'string', 'max:64'],
        ]);

        if ($validator->fails()) {
            $message = (string) $validator->errors()->first();

            return $this->failure('BOOTSTRAP_VALIDATION_FAILED', $message);
        }

        if ($providedPassword !== null) {
            try {
                $policy->assertAcceptable($providedPassword);
            } catch (AuthException $exception) {
                return $this->failure('BOOTSTRAP_PASSWORD_WEAK', $exception->getMessage());
            }
        }

        $existingTenant = SysTenant::query()->where('tenant_code', $tenantCode)->first();

        if ($existingTenant instanceof SysTenant && $existingTenant->status !== 'active') {
            return $this->failure(
                'BOOTSTRAP_TENANT_INACTIVE',
                "Tenant [{$tenantCode}] exists with status [{$existingTenant->status}]; choose another --tenant-code or activate it first.",
            );
        }

        $generatedPassword = null;
        $passwordToSet = $providedPassword;

        if ($passwordToSet === null) {
            $generatedPassword = 'Aa1!'.bin2hex(random_bytes(12));
            $passwordToSet = $generatedPassword;
        }

        try {
            $result = DB::transaction(function () use (
                $tenantCode,
                $tenantName,
                $username,
                $adminName,
                $passwordToSet,
                $providedPassword,
                $logger,
            ): array {
                $tenant = SysTenant::query()->where('tenant_code', $tenantCode)->lockForUpdate()->first();
                $tenantCreated = false;

                if (! $tenant instanceof SysTenant) {
                    $tenant = SysTenant::create([
                        'tenant_code' => $tenantCode,
                        'name' => $tenantName,
                        'status' => 'active',
                        'timezone' => 'Asia/Shanghai',
                        'locale' => 'zh-CN',
                    ]);
                    $tenantCreated = true;
                }

                $role = SysRole::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('role_code', RolePermissionMatcher::BASE_PLATFORM_ADMIN)
                    ->first();

                if (! $role instanceof SysRole) {
                    $role = SysRole::create([
                        'tenant_id' => $tenant->id,
                        'role_code' => RolePermissionMatcher::BASE_PLATFORM_ADMIN,
                        'name' => __('Platform Admin'),
                        'archetype' => 'system_admin',
                        'pack_id' => null,
                        'pack_version' => null,
                        'permissions' => $this->platformAdminPermissions(),
                        'data_scope' => ['type' => 'all'],
                        'dynamic_rules' => null,
                        'is_readonly' => false,
                        'enabled' => true,
                    ]);
                }

                $user = SysUser::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('username', $username)
                    ->lockForUpdate()
                    ->first();

                $userCreated = false;
                $passwordReset = false;

                if (! $user instanceof SysUser) {
                    $password = $passwordToSet;
                    $user = SysUser::create([
                        'tenant_id' => $tenant->id,
                        'username' => $username,
                        'name' => $adminName,
                        'password_hash' => Hash::make($password),
                        'must_change_password' => true,
                        'failed_attempts' => 0,
                        'locked_until' => null,
                        'status' => 'active',
                    ]);
                    $userCreated = true;
                } elseif ($providedPassword !== null) {
                    $user->password_hash = Hash::make($providedPassword);
                    $user->must_change_password = true;
                    $user->failed_attempts = 0;
                    $user->locked_until = null;
                    $user->save();
                    $passwordReset = true;
                }

                if (! $user->roles()->whereKey($role->id)->exists()) {
                    $user->roles()->attach($role->id, ['tenant_id' => $tenant->id]);
                }

                if ($tenantCreated || $userCreated || $passwordReset) {
                    $logger->log(
                        action: 'system.bootstrap',
                        objectType: 'sys_tenant',
                        objectId: (string) $tenant->id,
                        after: [
                            'tenant_code' => $tenant->tenant_code,
                            'tenant_created' => $tenantCreated,
                            'admin_username' => $user->username,
                            'admin_created' => $userCreated,
                            'password_reset' => $passwordReset,
                            'role_code' => $role->role_code,
                        ],
                        overrides: [
                            'tenant_id' => (int) $tenant->id,
                            'actor_type' => 'system',
                            'actor_id' => null,
                            'terminal' => 'service',
                        ],
                    );
                }

                return [
                    'tenant' => $tenant,
                    'tenant_created' => $tenantCreated,
                    'role' => $role,
                    'user' => $user,
                    'user_created' => $userCreated,
                    'password_reset' => $passwordReset,
                ];
            });
        } catch (Throwable $exception) {
            return $this->failure('BOOTSTRAP_FAILED', $exception->getMessage());
        }

        if (! (bool) $result['user_created']) {
            $generatedPassword = null;
        }

        $packs = [];
        $packErrors = [];

        if (! (bool) $this->option('no-packs')) {
            $packPaths = array_values(array_filter(
                glob(base_path('packs/*'), GLOB_ONLYDIR) ?: [],
                static fn (string $path): bool => is_file($path.'/manifest.yaml'),
            ));

            if ($packPaths === []) {
                $packErrors[] = 'No built-in industry packs found under '.base_path('packs').'; the packs directory is missing or empty.';
            }

            foreach ($packPaths as $path) {
                try {
                    $published = $publisher->publish($path);
                    $packs[] = [
                        'pack_id' => $published->registry->pack_id,
                        'version' => $published->registry->version,
                        'outcome' => $published->outcome,
                    ];
                } catch (Throwable $exception) {
                    $packErrors[] = basename($path).': '.$exception->getMessage();
                }
            }
        }

        $payload = [
            'ok' => $packErrors === [],
            'tenant' => [
                'id' => (int) $result['tenant']->id,
                'tenant_code' => (string) $result['tenant']->tenant_code,
                'name' => (string) $result['tenant']->name,
                'status' => (string) $result['tenant']->status,
                'created' => (bool) $result['tenant_created'],
            ],
            'admin' => [
                'id' => (int) $result['user']->id,
                'username' => (string) $result['user']->username,
                'name' => (string) $result['user']->name,
                'created' => (bool) $result['user_created'],
                'password_reset' => (bool) $result['password_reset'],
                'password' => $generatedPassword,
            ],
            'role' => [
                'id' => (int) $result['role']->id,
                'role_code' => (string) $result['role']->role_code,
            ],
            'packs' => [
                'skipped' => (bool) $this->option('no-packs'),
                'published' => $packs,
                'registry_total' => (int) PackRegistry::query()->where('status', 'published')->count(),
            ],
            'errors' => $packErrors,
            'next' => [
                'admin_url' => '/admin',
                'tenant_code' => (string) $result['tenant']->tenant_code,
                'username' => (string) $result['user']->username,
            ],
        ];

        if ($this->option('json')) {
            $this->output->writeln($this->encode($payload), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line(OutputFormatter::escape(
                sprintf(
                    'Platform tenant: %s (#%d, %s)%s',
                    $result['tenant']->tenant_code,
                    $result['tenant']->id,
                    $result['tenant']->status,
                    $result['tenant_created'] ? ' [created]' : ' [existing]',
                )
            ));
            $this->line(OutputFormatter::escape(
                sprintf(
                    'Platform admin: %s in tenant %s (#%d)%s',
                    $result['user']->username,
                    $result['tenant']->tenant_code,
                    $result['user']->id,
                    $result['user_created'] ? ' [created]' : ' [existing]',
                )
            ));

            if ($generatedPassword !== null) {
                $this->line('Initial admin password (shown once): '.OutputFormatter::escape($generatedPassword));
            } elseif ($result['password_reset']) {
                $this->line('Admin password was updated from --admin-password.');
            } elseif ($result['user_created']) {
                $this->line('Admin created with --admin-password.');
            } else {
                $this->line('Admin already exists; password unchanged.');
            }

            if ((bool) $this->option('no-packs')) {
                $this->line('Built-in industry packs: skipped (--no-packs).');
            } elseif ($packErrors !== []) {
                foreach ($packErrors as $error) {
                    $this->error(OutputFormatter::escape($error));
                }
            } else {
                $this->line(sprintf(
                    'Built-in industry packs: %d published/verified (registry total %d).',
                    count($packs),
                    $payload['packs']['registry_total'],
                ));
            }

            $this->line('Next: sign in at /admin with tenant_code='.$result['tenant']->tenant_code.' and username='.$result['user']->username.'; use the tenant wizard to create business tenants and install packs.');
        }

        return $packErrors === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array<string, mixed>
     */
    private function platformAdminPermissions(): array
    {
        return [
            'admin' => [
                'config' => ['*'],
                'user' => ['*'],
                'role' => ['*'],
                'audit' => ['read', 'platform'],
                'notification' => ['*'],
                'data' => ['*'],
                'import' => ['*'],
                'export' => ['*'],
                'pack' => ['*'],
                'tenant' => ['*'],
                'archive' => ['*'],
                'agent' => ['*'],
            ],
        ];
    }

    private function failure(string $code, string $message): int
    {
        if ($this->option('json')) {
            $this->output->writeln($this->encode([
                'ok' => false,
                'error_code' => $code,
                'message' => $message,
            ]), OutputInterface::OUTPUT_RAW);

            return self::FAILURE;
        }

        $this->error(OutputFormatter::escape("[{$code}] {$message}"));

        return self::FAILURE;
    }
}
