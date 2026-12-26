<?php

namespace App\Domain\Notification;

use App\Models\PartnerMaster;
use App\Models\SysRole;
use App\Models\SysUser;

/**
 * Expands user / role / partner recipient specs into concrete tenant recipients.
 * Invalid, disabled or cross-tenant targets are skipped with a reason.
 */
class RecipientResolver
{
    /**
     * @param  list<array<string, mixed>|int|string>  $recipients
     * @param  array<string, mixed>  $rule
     * @param  array<string, mixed>  $context
     * @return array{resolved: list<array{type: string, id: int}>, skipped: list<array<string, mixed>>}
     */
    public function resolve(int $tenantId, array $recipients, array $rule, array $context): array
    {
        $specs = $recipients;

        if ($specs === [] && is_array($rule['recipients'] ?? null)) {
            /** @var list<array<string, mixed>|int|string> $ruleRecipients */
            $ruleRecipients = array_values($rule['recipients']);
            $specs = $ruleRecipients;
        }

        $contextRecipientId = $context['recipient_id'] ?? null;

        if ((is_int($contextRecipientId) || (is_string($contextRecipientId) && ctype_digit($contextRecipientId)))
            && (int) $contextRecipientId > 0) {
            $specs[] = [
                'type' => is_string($context['recipient_type'] ?? null) ? $context['recipient_type'] : 'user',
                'id' => (int) $contextRecipientId,
            ];
        }

        $resolved = [];
        $skipped = [];
        $seen = [];

        foreach ($specs as $rawSpec) {
            $spec = $this->normalizeSpec($rawSpec);

            if ($spec === null) {
                $skipped[] = [
                    'type' => is_array($rawSpec) && is_string($rawSpec['type'] ?? null) ? $rawSpec['type'] : 'unknown',
                    'id' => is_array($rawSpec) && is_scalar($rawSpec['id'] ?? null) ? $rawSpec['id'] : null,
                    'reason' => 'invalid_recipient_spec',
                ];

                continue;
            }

            match ($spec['type']) {
                'user' => $this->resolveUser($tenantId, $spec, $resolved, $seen, $skipped),
                'role' => $this->resolveRole($tenantId, $spec, $resolved, $seen, $skipped),
                'partner' => $this->resolvePartner($tenantId, $spec, $resolved, $seen, $skipped),
                default => null,
            };
        }

        return ['resolved' => $resolved, 'skipped' => $skipped];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  list<array{type: string, id: int}>  $resolved
     * @param  array<string, bool>  $seen
     * @param  list<array<string, mixed>>  $skipped
     */
    private function resolveUser(int $tenantId, array $spec, array &$resolved, array &$seen, array &$skipped): void
    {
        $id = is_numeric($spec['id'] ?? null) ? (int) $spec['id'] : 0;
        $user = $id > 0 ? SysUser::query()->where('id', $id)->where('tenant_id', $tenantId)->first() : null;

        if (! $user instanceof SysUser) {
            $skipped[] = ['type' => 'user', 'id' => $id, 'reason' => 'user_not_found'];

            return;
        }

        if ($user->status !== 'active') {
            $skipped[] = ['type' => 'user', 'id' => $id, 'reason' => 'user_disabled'];

            return;
        }

        $this->addResolved($resolved, $seen, 'user', (int) $user->id);
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  list<array{type: string, id: int}>  $resolved
     * @param  array<string, bool>  $seen
     * @param  list<array<string, mixed>>  $skipped
     */
    private function resolveRole(int $tenantId, array $spec, array &$resolved, array &$seen, array &$skipped): void
    {
        $role = $this->findRole($tenantId, $spec);

        if (! $role instanceof SysRole) {
            $skipped[] = ['type' => 'role', 'id' => $spec['id'] ?? ($spec['role_code'] ?? null), 'reason' => 'role_not_found'];

            return;
        }

        if (! $role->enabled) {
            $skipped[] = ['type' => 'role', 'id' => (int) $role->id, 'reason' => 'role_disabled'];

            return;
        }

        $userIds = SysUser::query()
            ->select('core.sys_user.id')
            ->join('core.sys_user_role', 'core.sys_user_role.user_id', '=', 'core.sys_user.id')
            ->where('core.sys_user.tenant_id', $tenantId)
            ->where('core.sys_user.status', 'active')
            ->where('core.sys_user_role.role_id', $role->id)
            ->where('core.sys_user_role.tenant_id', $tenantId)
            ->distinct()
            ->orderBy('core.sys_user.id')
            ->pluck('core.sys_user.id');

        if ($userIds->isEmpty()) {
            $skipped[] = ['type' => 'role', 'id' => (int) $role->id, 'reason' => 'role_empty'];

            return;
        }

        foreach ($userIds as $userId) {
            $this->addResolved($resolved, $seen, 'user', (int) $userId);
        }
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  list<array{type: string, id: int}>  $resolved
     * @param  array<string, bool>  $seen
     * @param  list<array<string, mixed>>  $skipped
     */
    private function resolvePartner(int $tenantId, array $spec, array &$resolved, array &$seen, array &$skipped): void
    {
        $partner = $this->findPartner($tenantId, $spec);

        if (! $partner instanceof PartnerMaster) {
            $skipped[] = ['type' => 'partner', 'id' => $spec['id'] ?? ($spec['code'] ?? null), 'reason' => 'partner_not_found'];

            return;
        }

        if ($partner->status !== 'enabled') {
            $skipped[] = ['type' => 'partner', 'id' => (int) $partner->id, 'reason' => 'partner_disabled'];

            return;
        }

        $this->addResolved($resolved, $seen, 'partner', (int) $partner->id);
    }

    /**
     * @param  list<array{type: string, id: int}>  $resolved
     * @param  array<string, bool>  $seen
     */
    private function addResolved(array &$resolved, array &$seen, string $type, int $id): void
    {
        $key = $type.':'.$id;

        if (isset($seen[$key])) {
            return;
        }

        $seen[$key] = true;
        $resolved[] = ['type' => $type, 'id' => $id];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizeSpec(mixed $spec): ?array
    {
        if (is_int($spec) || (is_string($spec) && ctype_digit($spec))) {
            return (int) $spec > 0 ? ['type' => 'user', 'id' => (int) $spec] : null;
        }

        if (is_string($spec) && str_contains($spec, ':')) {
            [$type, $value] = array_pad(explode(':', $spec, 2), 2, '');
            $type = strtolower(trim($type));
            $value = trim($value);

            if ($value === '') {
                return null;
            }

            if ($type === 'user' && ctype_digit($value)) {
                return ['type' => 'user', 'id' => (int) $value];
            }

            if ($type === 'role') {
                return ctype_digit($value) ? ['type' => 'role', 'id' => (int) $value] : ['type' => 'role', 'role_code' => $value];
            }

            if ($type === 'partner') {
                return ctype_digit($value) ? ['type' => 'partner', 'id' => (int) $value] : ['type' => 'partner', 'code' => $value];
            }

            return null;
        }

        if (! is_array($spec)) {
            return null;
        }

        if (isset($spec['user_id'])) {
            return ['type' => 'user', 'id' => $spec['user_id']];
        }

        if (isset($spec['role_id'])) {
            return ['type' => 'role', 'id' => $spec['role_id']];
        }

        if (isset($spec['role_code'])) {
            return ['type' => 'role', 'role_code' => $spec['role_code']];
        }

        if (isset($spec['partner_id'])) {
            return ['type' => 'partner', 'id' => $spec['partner_id']];
        }

        if (isset($spec['partner_code'])) {
            return ['type' => 'partner', 'code' => $spec['partner_code']];
        }

        $type = is_string($spec['type'] ?? null) ? strtolower(trim($spec['type'])) : '';

        if (in_array($type, ['user', 'role', 'partner'], true)) {
            return ['type' => $type] + $spec;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function findRole(int $tenantId, array $spec): ?SysRole
    {
        $query = SysRole::query()->where('tenant_id', $tenantId);

        if (is_numeric($spec['id'] ?? null)) {
            $query->where('id', (int) $spec['id']);
        } elseif (is_string($spec['role_code'] ?? null) && trim($spec['role_code']) !== '') {
            $query->where('role_code', trim($spec['role_code']));
        } else {
            return null;
        }

        $role = $query->first();

        return $role instanceof SysRole ? $role : null;
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function findPartner(int $tenantId, array $spec): ?PartnerMaster
    {
        $query = PartnerMaster::query()->where('tenant_id', $tenantId);

        if (is_numeric($spec['id'] ?? null)) {
            $query->where('id', (int) $spec['id']);
        } elseif (is_string($spec['code'] ?? null) && trim($spec['code']) !== '') {
            $query->where('code', trim($spec['code']));
        } else {
            return null;
        }

        $partner = $query->first();

        return $partner instanceof PartnerMaster ? $partner : null;
    }
}
