<?php

namespace App\Domain\Auth\Rbac;

use InvalidArgumentException;

/**
 * Parsed permission name for the design 02 §1.1 action grammar:
 *   entity:<entity>:<read|create|update|delete|transition|export|...>
 *   form:<F_CODE>:<submit|view|...>
 *   admin:<pack|tenant|config|audit|user|role|...>:<action>
 *   <domain>.<action>  (generic, e.g. approval.approve, project.create)
 *
 * Bare verbs passed to fromAction() are prefixed from the resource:
 * F1 + submit -> form:F1:submit; pack + switch -> admin:pack:switch;
 * mold_project + read -> entity:mold_project:read.
 */
final class PermissionName
{
    public const READ_VERBS = [
        'read', 'view', 'list', 'show', 'index', 'query', 'search',
        'count', 'preview', 'get', 'detail', 'ask',
    ];

    public const ADMIN_RESOURCES = [
        'pack', 'tenant', 'config', 'audit', 'user', 'role',
        'notification', 'data', 'import', 'export', 'archive', 'override',
        'approval', 'agent',
    ];

    private function __construct(
        public readonly string $name,
        public readonly string $kind,
        public readonly string $target,
        public readonly string $verb,
    ) {}

    /**
     * @param  array<mixed>  $context
     */
    public static function fromAction(string $action, string $resource = '', array $context = []): self
    {
        $action = trim($action);
        $resource = trim($resource);

        if ($action === '') {
            throw new InvalidArgumentException('Permission action must not be empty.');
        }

        $name = $action;

        if (! str_contains($action, ':') && ! str_contains($action, '.')) {
            $kind = $context['kind'] ?? null;

            if ($kind === 'form' || preg_match('/^F\d+$/i', $resource) === 1) {
                $name = 'form:'.$resource.':'.$action;
            } elseif ($kind === 'admin' || in_array($resource, self::ADMIN_RESOURCES, true)) {
                $name = 'admin:'.$resource.':'.$action;
            } elseif ($resource !== '') {
                $name = 'entity:'.$resource.':'.$action;
            }
        }

        return self::parse($name);
    }

    public static function parse(string $name): self
    {
        $name = trim($name);
        $segments = explode(':', $name);

        if (count($segments) >= 3 && in_array($segments[0], ['entity', 'form', 'admin', 'dashboard'], true)) {
            return new self(
                $name,
                $segments[0],
                $segments[1],
                $segments[count($segments) - 1],
            );
        }

        if (str_contains($name, '.')) {
            $parts = explode('.', $name);

            return new self($name, 'generic', $parts[0], $parts[count($parts) - 1]);
        }

        return new self($name, 'generic', '', self::normalizeVerb($name));
    }

    public function isWrite(): bool
    {
        if ($this->kind === 'dashboard') {
            return false;
        }

        return ! self::isReadVerb($this->verb);
    }

    public static function isReadVerb(string $verb): bool
    {
        return in_array(self::normalizeVerb($verb), self::READ_VERBS, true);
    }

    /**
     * Entity key used for record-level data scope and dynamic rules.
     *
     * @param  array<mixed>  $context
     */
    public function entityForScope(string $resource, array $context = []): ?string
    {
        $explicit = $context['entity'] ?? null;

        if (is_string($explicit) && $explicit !== '') {
            return $explicit;
        }

        if ($this->kind === 'entity' && $this->target !== '*' && $this->target !== '') {
            return $this->target;
        }

        if ($this->kind === 'generic' && trim($resource) !== '') {
            return trim($resource);
        }

        if ($this->kind === 'generic' && $this->target !== '') {
            return $this->target;
        }

        return null;
    }

    public function matchesPattern(string $pattern): bool
    {
        return self::patternMatches($pattern, $this->name);
    }

    public static function patternMatches(string $pattern, string $value): bool
    {
        $regex = '/^'.str_replace('\\*', '.*', preg_quote($pattern, '/')).'$/';

        return preg_match($regex, $value) === 1;
    }

    private static function normalizeVerb(string $verb): string
    {
        return strtolower(trim($verb));
    }
}
