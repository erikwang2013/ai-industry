<?php

namespace App\Domain\Auth\V1;

use App\Domain\Config\ConfigService;
use App\Models\SysUser;

/**
 * Tenant-level forced MFA policy: B14 security.mfa.require_all or
 * security.mfa.required_roles (role codes or archetypes), with config/auth.php
 * fallbacks. Used by login payloads, admin panel enforcement and admin APIs;
 * never blocks /me/mfa enrollment endpoints.
 */
final class MfaPolicyService
{
    public function __construct(
        private readonly ConfigService $config,
    ) {}

    /**
     * @return array{require_all: bool, required_roles: list<string>}
     */
    public function policy(int $tenantId, ?string $packId = null): array
    {
        $defaultRequireAll = (bool) config('auth.mfa.require_all', false);
        $defaultRoles = config('auth.mfa.required_roles', []);
        $defaultRoles = is_array($defaultRoles) ? $defaultRoles : [];
        $requireAll = $this->config->get($tenantId, 'security.mfa.require_all', $packId, $defaultRequireAll);
        $roles = $this->config->get($tenantId, 'security.mfa.required_roles', $packId, $defaultRoles);

        return [
            'require_all' => (bool) $requireAll,
            'required_roles' => $this->normalizeRoles($roles),
        ];
    }

    public function isRequired(SysUser $user): bool
    {
        $tenantId = (int) $user->tenant_id;

        if ($tenantId <= 0) {
            return false;
        }

        $policy = $this->policy($tenantId);

        if ($policy['require_all']) {
            return true;
        }

        if ($policy['required_roles'] === []) {
            return false;
        }

        $user->loadMissing('roles');

        foreach ($user->roles as $role) {
            if (in_array((string) $role->role_code, $policy['required_roles'], true)
                || in_array((string) $role->archetype, $policy['required_roles'], true)) {
                return true;
            }
        }

        return false;
    }

    public function setupRequired(SysUser $user): bool
    {
        return ! (bool) $user->mfa_enabled && $this->isRequired($user);
    }

    /**
     * @return list<string>
     */
    private function normalizeRoles(mixed $roles): array
    {
        if (! is_array($roles)) {
            return [];
        }

        $result = [];

        foreach ($roles as $role) {
            if (is_string($role) && trim($role) !== '') {
                $result[] = trim($role);
            }
        }

        return array_values(array_unique($result));
    }
}
