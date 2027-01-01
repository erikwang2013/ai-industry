<?php

namespace App\Domain\Tenancy;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\V1\AuthException;
use App\Domain\Auth\V1\PasswordPolicy;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * INIT1 tenant provisioning: creates B1 tenant (status provisioning), its
 * initial BASE_TENANT_OWNER role and admin user in one transaction with B12
 * audit. Plaintext passwords are hashed immediately and never logged; a generated
 * initial password is returned once to the provisioning caller.
 */
final class TenantProvisioningService
{
    public const BASE_ROLE_CODE = 'BASE_TENANT_OWNER';

    public function __construct(
        private readonly OperationLogger $logger,
        private readonly PasswordPolicy $passwordPolicy,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{tenant: array<string, mixed>, admin: array<string, mixed>, role: array<string, mixed>, generated_password: string|null}
     *
     * @throws ValidationException
     */
    public function provision(array $input, ?int $actorId = null): array
    {
        $validator = Validator::make($input, [
            'tenant_code' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z][A-Za-z0-9_-]{1,31}$/'],
            'name' => ['required', 'string', 'max:128'],
            'admin_name' => ['required', 'string', 'max:64'],
            'admin_username' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z][A-Za-z0-9_.-]{1,31}$/'],
            'admin_mobile' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^[0-9+\-\s()]{3,32}$/'],
            'admin_email' => ['sometimes', 'nullable', 'string', 'email', 'max:128'],
            'admin_password' => ['sometimes', 'nullable', 'string', 'max:128'],
            'timezone' => ['sometimes', 'nullable', 'string', 'max:64', 'timezone'],
            'locale' => ['sometimes', 'nullable', 'string', 'max:16', 'regex:/^[a-z]{2}(-[A-Z]{2})?$/'],
            'data_region' => ['sometimes', 'nullable', 'string', 'max:32'],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:128'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'contact_email' => ['sometimes', 'nullable', 'string', 'email', 'max:128'],
        ]);

        $data = $validator->validate();

        $tenantCode = trim((string) $data['tenant_code']);
        $name = trim((string) $data['name']);
        $adminName = trim((string) $data['admin_name']);
        $username = is_string($data['admin_username'] ?? null) && trim($data['admin_username']) !== ''
            ? trim($data['admin_username'])
            : 'admin';
        $timezone = is_string($data['timezone'] ?? null) && trim($data['timezone']) !== ''
            ? trim($data['timezone'])
            : 'Asia/Shanghai';
        $locale = is_string($data['locale'] ?? null) && trim($data['locale']) !== ''
            ? trim($data['locale'])
            : 'zh-CN';

        if (SysTenant::query()->where('tenant_code', $tenantCode)->exists()) {
            throw ValidationException::withMessages(['tenant_code' => ['Tenant code has already been taken.']]);
        }

        $password = is_string($data['admin_password'] ?? null) ? $data['admin_password'] : '';
        $generatedPassword = null;

        if ($password !== '') {
            try {
                $this->passwordPolicy->assertAcceptable($password);
            } catch (AuthException $exception) {
                throw ValidationException::withMessages(['admin_password' => [$exception->getMessage()]]);
            }
        } else {
            $password = 'Aa1!'.bin2hex(random_bytes(12));
            $generatedPassword = $password;
        }

        $passwordHash = Hash::make($password);
        unset($password);

        try {
            return DB::transaction(function () use (
                $tenantCode,
                $name,
                $adminName,
                $username,
                $data,
                $timezone,
                $locale,
                $passwordHash,
                $actorId,
                $generatedPassword,
            ): array {
                $tenant = SysTenant::create([
                    'tenant_code' => $tenantCode,
                    'name' => $name,
                    'status' => 'provisioning',
                    'timezone' => $timezone,
                    'locale' => $locale,
                    'data_region' => $this->optionalString($data['data_region'] ?? null),
                    'contact_name' => $this->optionalString($data['contact_name'] ?? null) ?? $adminName,
                    'contact_phone' => $this->optionalString($data['contact_phone'] ?? null) ?? $this->optionalString($data['admin_mobile'] ?? null),
                    'contact_email' => $this->optionalString($data['contact_email'] ?? null) ?? $this->optionalString($data['admin_email'] ?? null),
                ]);

                $role = SysRole::create([
                    'tenant_id' => $tenant->id,
                    'role_code' => self::BASE_ROLE_CODE,
                    'name' => __('Tenant Administrator'),
                    'archetype' => 'system_admin',
                    'pack_id' => null,
                    'pack_version' => null,
                    'permissions' => self::ownerPermissions(),
                    'data_scope' => ['type' => 'all'],
                    'dynamic_rules' => null,
                    'is_readonly' => false,
                    'enabled' => true,
                ]);

                $user = SysUser::create([
                    'tenant_id' => $tenant->id,
                    'org_id' => null,
                    'username' => $username,
                    'name' => $adminName,
                    'mobile' => $this->optionalString($data['admin_mobile'] ?? null),
                    'email' => $this->optionalString($data['admin_email'] ?? null),
                    'password_hash' => $passwordHash,
                    'must_change_password' => true,
                    'failed_attempts' => 0,
                    'locked_until' => null,
                    'status' => 'active',
                ]);

                $user->roles()->attach($role->id, ['tenant_id' => $tenant->id]);

                $tenantSummary = $this->tenantSummary($tenant);
                $adminSummary = [
                    'id' => $user->id,
                    'tenant_id' => $user->tenant_id,
                    'username' => $user->username,
                    'name' => $user->name,
                    'mobile' => $user->mobile,
                    'email' => $user->email,
                    'status' => $user->status,
                    'must_change_password' => $user->must_change_password,
                    'roles' => [[
                        'id' => $role->id,
                        'role_code' => $role->role_code,
                        'name' => $role->name,
                        'archetype' => $role->archetype,
                    ]],
                ];
                $roleSummary = [
                    'id' => $role->id,
                    'role_code' => $role->role_code,
                    'name' => $role->name,
                    'archetype' => $role->archetype,
                    'enabled' => $role->enabled,
                ];

                $overrides = ['tenant_id' => $tenant->id];

                if ($actorId !== null && $actorId > 0) {
                    $overrides['actor_type'] = 'human';
                    $overrides['actor_id'] = $actorId;
                }

                $this->logger->log(
                    action: 'tenant.provision',
                    objectType: 'sys_tenant',
                    objectId: (string) $tenant->id,
                    before: null,
                    after: [
                        'tenant_id' => $tenant->id,
                        'tenant_code' => $tenant->tenant_code,
                        'name' => $tenant->name,
                        'status' => $tenant->status,
                        'timezone' => $tenant->timezone,
                        'locale' => $tenant->locale,
                        'admin_user_id' => $user->id,
                        'admin_username' => $user->username,
                        'admin_name' => $user->name,
                        'admin_role_code' => $role->role_code,
                    ],
                    overrides: $overrides,
                );

                return [
                    'tenant' => $tenantSummary,
                    'admin' => $adminSummary,
                    'role' => $roleSummary,
                    'generated_password' => $generatedPassword,
                ];
            });
        } catch (QueryException $exception) {
            if ((string) $exception->getCode() === '23505'
                || str_contains($exception->getMessage(), '23505')
                || str_contains($exception->getMessage(), 'duplicate key')) {
                throw ValidationException::withMessages(['tenant_code' => ['Tenant code has already been taken.']]);
            }

            throw $exception;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function tenantSummary(SysTenant $tenant): array
    {
        return [
            'id' => $tenant->id,
            'tenant_code' => $tenant->tenant_code,
            'name' => $tenant->name,
            'status' => $tenant->status,
            'timezone' => $tenant->timezone,
            'locale' => $tenant->locale,
            'data_region' => $tenant->data_region,
            'current_pack_id' => $tenant->current_pack_id,
            'current_pack_version' => $tenant->current_pack_version,
            'created_at' => $tenant->created_at->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function ownerPermissions(): array
    {
        return [
            'admin' => [
                'config' => ['*'],
                'user' => ['*'],
                'role' => ['*'],
                'audit' => ['read'],
                'notification' => ['*'],
                'data' => ['*'],
                'import' => ['*'],
                'export' => ['*'],
                'pack' => ['read', 'install', 'upgrade', 'switch', 'confirm'],
            ],
            'entities' => [
                'partner_master' => ['*'],
                'dictionary_item' => ['*'],
                'master_data' => ['*'],
                '*' => ['export'],
            ],
        ];
    }

    private function optionalString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
