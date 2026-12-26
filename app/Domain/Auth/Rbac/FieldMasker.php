<?php

namespace App\Domain\Auth\Rbac;

use App\Models\SysUser;

/**
 * Field-level masking for API / array output (design 02 §1.1 step 5).
 *
 * Sources: config/rbac.php default_field_masks (mobile/phone/email/id_card
 * partial, price hidden), role.permissions.field_masks (direct or entity-
 * scoped map; allow|partial|hide|null|default, string shorthand or
 * sensitivity_level), and manifest $fieldRules (map or list with key/mask/
 * sensitivity_level/sensitive/type). With multiple roles the most permissive
 * mask wins (allow < partial < hide/null). Input is never mutated; hide
 * removes the key and null sets null. Depth is capped at MAX_DEPTH.
 *
 * @phpstan-type MaskRule array{mask: string, type: string}
 * @phpstan-type PreparedMasks array{
 *     roles: list<array<string, MaskRule>>,
 *     meta: array<string, MaskRule>,
 *     defaults: list<array{pattern: string, mask: string, type: string}>
 * }
 */
class FieldMasker
{
    private const MAX_DEPTH = 32;

    private const PARTIAL = 'partial';

    private const HIDE = 'hide';

    private const NULL_MASK = 'null';

    private const ALLOW = 'allow';

    /**
     * @param  array<mixed>  $data  Single record or list of records.
     * @param  array<mixed>  $fieldRules
     * @return array<mixed>
     */
    public function mask(SysUser $user, string $entity, array $data, array $fieldRules = []): array
    {
        if ($data === []) {
            return [];
        }

        $prepared = [
            'roles' => $this->roleRuleSets($user, $entity),
            'meta' => $this->metadataRules($fieldRules, $entity),
            'defaults' => $this->defaultRules(),
        ];

        if (array_is_list($data) && is_array($data[0] ?? null)) {
            $rows = [];

            foreach ($data as $row) {
                $rows[] = is_array($row) ? $this->maskRow($row, $prepared, 0) : $row;
            }

            return $rows;
        }

        return $this->maskRow($data, $prepared, 0);
    }

    /**
     * @return list<array<string, MaskRule>>
     */
    private function roleRuleSets(SysUser $user, string $entity): array
    {
        $sets = [];

        foreach (RolePermissionMatcher::enabledRoles($user) as $role) {
            $permissions = $role->permissions;
            $raw = $permissions['field_masks'] ?? null;
            $sets[] = is_array($raw) ? $this->normalizeRoleMaskMap($raw, $entity) : [];
        }

        return $sets;
    }

    /**
     * @param  array<mixed>  $raw
     * @return array<string, MaskRule>
     */
    private function normalizeRoleMaskMap(array $raw, string $entity): array
    {
        $rules = [];

        foreach ($raw as $key => $value) {
            if (! is_string($key)) {
                continue;
            }

            if ($key === $entity && is_array($value) && ! $this->isRuleArray($value)) {
                foreach ($value as $field => $fieldRule) {
                    if (! is_string($field)) {
                        continue;
                    }
                    $rule = $this->normalizeRule($fieldRule, true);
                    if ($rule !== null) {
                        $rules[$field] = $rule;
                    }
                }

                continue;
            }

            $rule = $this->normalizeRule($value, true);
            if ($rule !== null) {
                $rules[$key] = $rule;
            }
        }

        return $rules;
    }

    /**
     * @param  array<mixed>  $fieldRules
     * @return array<string, MaskRule>
     */
    private function metadataRules(array $fieldRules, string $entity): array
    {
        $definitions = [];

        if (array_is_list($fieldRules)) {
            foreach ($fieldRules as $definition) {
                if (! is_array($definition)) {
                    continue;
                }
                $key = $definition['key'] ?? $definition['name'] ?? null;
                if (is_string($key) && $key !== '') {
                    $definitions[$key] = $definition;
                }
            }
        } else {
            foreach ($fieldRules as $key => $value) {
                if (! is_string($key)) {
                    continue;
                }
                if ($key === $entity && is_array($value) && ! $this->isRuleArray($value)) {
                    foreach ($value as $field => $fieldRule) {
                        if (is_string($field)) {
                            $definitions[$field] = $fieldRule;
                        }
                    }

                    continue;
                }
                $definitions[$key] = $value;
            }
        }

        $defaults = $this->defaultRules();
        $rules = [];

        foreach ($definitions as $field => $raw) {
            $rule = $this->normalizeRule($raw, true);
            if ($rule === null) {
                continue;
            }

            if ($rule['mask'] === 'default') {
                $fallback = $this->matchDefault($field, $defaults);
                $rule = $fallback ?? ['mask' => self::HIDE, 'type' => 'generic'];
            }

            if ($rule['mask'] === self::PARTIAL && $rule['type'] === '') {
                $fallback = $this->matchDefault($field, $defaults);
                $rule['type'] = $fallback['type'] ?? 'generic';
            }

            $rules[$field] = $rule;
        }

        return $rules;
    }

    /**
     * @return MaskRule|null
     */
    private function normalizeRule(mixed $value, bool $allowDefault): ?array
    {
        if (is_string($value)) {
            $token = strtolower(trim($value));
            if ($token === 'default') {
                return $allowDefault ? ['mask' => 'default', 'type' => ''] : null;
            }
            $mask = $this->normalizeMask($token);
            if ($mask !== null) {
                return ['mask' => $mask, 'type' => ''];
            }
            $level = $this->sensitivityMap()[$token] ?? null;

            return $level !== null ? ['mask' => $level, 'type' => ''] : null;
        }

        if (! is_array($value)) {
            return null;
        }

        $type = isset($value['type']) && is_string($value['type'])
            && in_array($value['type'], ['mobile', 'email', 'id_card', 'generic'], true)
            ? $value['type']
            : '';

        if (isset($value['mask']) && is_string($value['mask'])) {
            $token = strtolower(trim($value['mask']));
            if ($token === 'default') {
                return $allowDefault ? ['mask' => 'default', 'type' => $type] : null;
            }
            $mask = $this->normalizeMask($token);
            if ($mask !== null) {
                return ['mask' => $mask, 'type' => $type];
            }
        }

        if (isset($value['sensitivity_level']) && is_string($value['sensitivity_level'])) {
            $level = $this->sensitivityMap()[strtolower(trim($value['sensitivity_level']))] ?? self::HIDE;

            return ['mask' => $level, 'type' => $type];
        }

        if (($value['sensitive'] ?? false) === true) {
            return ['mask' => 'default', 'type' => $type];
        }

        return null;
    }

    /**
     * @param  array<mixed>  $value
     */
    private function isRuleArray(array $value): bool
    {
        foreach (['mask', 'sensitivity_level', 'sensitive', 'type'] as $key) {
            if (array_key_exists($key, $value)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeMask(string $token): ?string
    {
        return match ($token) {
            'partial', 'mask' => self::PARTIAL,
            'hide', 'remove' => self::HIDE,
            'null' => self::NULL_MASK,
            'allow', 'none', 'plain', 'visible' => self::ALLOW,
            default => null,
        };
    }

    /**
     * @return list<array{pattern: string, mask: string, type: string}>
     */
    private function defaultRules(): array
    {
        $fallback = [
            ['pattern' => 'mobile', 'mask' => self::PARTIAL, 'type' => 'mobile'],
            ['pattern' => 'phone', 'mask' => self::PARTIAL, 'type' => 'mobile'],
            ['pattern' => 'email', 'mask' => self::PARTIAL, 'type' => 'email'],
            ['pattern' => 'idcard', 'mask' => self::PARTIAL, 'type' => 'id_card'],
            ['pattern' => 'price', 'mask' => self::HIDE, 'type' => 'generic'],
        ];

        $configured = config('rbac.default_field_masks', $fallback);
        if (! is_array($configured)) {
            return $fallback;
        }

        $rules = [];
        foreach ($configured as $field => $rule) {
            if (! is_string($field)) {
                continue;
            }
            $normalized = $this->normalizeRule($rule, false);
            if ($normalized === null) {
                continue;
            }
            $type = $normalized['type'];
            if ($type === '' && $normalized['mask'] === self::PARTIAL) {
                $type = $this->inferTypeFromField($field);
            }
            $rules[] = [
                'pattern' => self::normalizeKey($field),
                'mask' => $normalized['mask'],
                'type' => $type === '' ? 'generic' : $type,
            ];
        }

        return $rules === [] ? $fallback : $rules;
    }

    private function inferTypeFromField(string $field): string
    {
        $norm = self::normalizeKey($field);

        if (str_contains($norm, 'mobile') || str_contains($norm, 'phone')) {
            return 'mobile';
        }
        if (str_contains($norm, 'email')) {
            return 'email';
        }
        if (str_contains($norm, 'idcard')) {
            return 'id_card';
        }

        return 'generic';
    }

    /**
     * @param  list<array{pattern: string, mask: string, type: string}>  $defaults
     * @return array{mask: string, type: string}|null
     */
    private function matchDefault(string $field, array $defaults): ?array
    {
        $norm = self::normalizeKey($field);

        foreach ($defaults as $rule) {
            if ($rule['pattern'] !== '' && str_contains($norm, $rule['pattern'])) {
                return ['mask' => $rule['mask'], 'type' => $rule['type']];
            }
        }

        return null;
    }

    /**
     * @param  PreparedMasks  $prepared
     * @return MaskRule
     */
    private function baselineRule(string $field, array $prepared): array
    {
        if (isset($prepared['meta'][$field])) {
            return $prepared['meta'][$field];
        }

        return $this->matchDefault($field, $prepared['defaults']) ?? ['mask' => self::ALLOW, 'type' => 'generic'];
    }

    /**
     * @param  PreparedMasks  $prepared
     * @return MaskRule
     */
    private function resolveMask(string $field, array $prepared): array
    {
        $baseline = $this->baselineRule($field, $prepared);

        if ($prepared['roles'] === []) {
            return $baseline;
        }

        $chosen = null;

        foreach ($prepared['roles'] as $roleRules) {
            $explicit = $this->findExplicitRule($field, $roleRules);

            if ($explicit === null || $explicit['mask'] === 'default') {
                $rule = $baseline;
            } else {
                $type = $explicit['type'];
                if ($type === '' && $explicit['mask'] === self::PARTIAL) {
                    $type = $baseline['mask'] === self::PARTIAL ? $baseline['type'] : 'generic';
                }
                $rule = ['mask' => $explicit['mask'], 'type' => $type === '' ? 'generic' : $type];
            }

            if ($chosen === null || $this->rank($rule['mask']) < $this->rank($chosen['mask'])) {
                $chosen = $rule;
            }
        }

        return $chosen;
    }

    /**
     * @param  array<string, MaskRule>  $roleRules
     * @return MaskRule|null
     */
    private function findExplicitRule(string $field, array $roleRules): ?array
    {
        if (isset($roleRules[$field])) {
            return $roleRules[$field];
        }

        $norm = self::normalizeKey($field);

        foreach ($roleRules as $key => $rule) {
            $normKey = self::normalizeKey($key);
            if (strlen($normKey) >= 3 && str_contains($norm, $normKey)) {
                return $rule;
            }
        }

        return null;
    }

    private function rank(string $mask): int
    {
        return match ($mask) {
            self::ALLOW => 0,
            self::PARTIAL => 1,
            self::HIDE, self::NULL_MASK => 2,
            default => 1,
        };
    }

    /**
     * @param  array<mixed>  $row
     * @param  PreparedMasks  $prepared
     * @return array<mixed>
     */
    private function maskRow(array $row, array $prepared, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }

        $masked = [];

        foreach ($row as $key => $value) {
            if (! is_string($key)) {
                $masked[$key] = is_array($value) ? $this->maskRow($value, $prepared, $depth + 1) : $value;

                continue;
            }

            $rule = $this->resolveMask($key, $prepared);

            if ($rule['mask'] === self::HIDE) {
                continue;
            }

            if ($rule['mask'] === self::NULL_MASK) {
                $masked[$key] = null;

                continue;
            }

            if ($rule['mask'] === self::PARTIAL) {
                if (is_array($value)) {
                    $masked[$key] = $this->maskRow($value, $prepared, $depth + 1);

                    continue;
                }
                $masked[$key] = PartialMasker::apply($value, $rule['type'] === '' ? 'generic' : $rule['type']);

                continue;
            }

            $masked[$key] = is_array($value) ? $this->maskRow($value, $prepared, $depth + 1) : $value;
        }

        return $masked;
    }

    private static function normalizeKey(string $key): string
    {
        return strtolower(preg_replace('/[^A-Za-z0-9]+/', '', $key) ?? $key);
    }

    /**
     * @return array<string, string>
     */
    private function sensitivityMap(): array
    {
        $defaults = [
            'public' => self::ALLOW,
            'internal' => self::ALLOW,
            'confidential' => self::PARTIAL,
            'secret' => self::HIDE,
        ];

        $configured = config('rbac.sensitivity_levels', $defaults);
        if (! is_array($configured)) {
            return $defaults;
        }

        $map = $defaults;
        foreach ($configured as $level => $mask) {
            if (! is_string($level) || ! is_string($mask)) {
                continue;
            }
            $normalized = $this->normalizeMask(strtolower(trim($mask)));
            if ($normalized !== null) {
                $map[strtolower(trim($level))] = $normalized;
            }
        }

        return $map;
    }
}
