<?php

namespace App\Domain\Record;

use App\Models\SysUser;
use InvalidArgumentException;

/**
 * Actor and tenant scope for a RecordService write.
 *
 * A SysUser context runs RBAC checks (PermissionService + DataScope). A system
 * context (automation, AI agent, queue) bypasses RBAC but stays bound to one
 * tenant and writes B12 audit with its own actor_type/actor_id.
 */
final class WriteContext
{
    public const ACTOR_TYPES = ['human', 'automation', 'ai_agent', 'system'];

    private function __construct(
        public readonly int $tenantId,
        public readonly string $actorType,
        public readonly ?int $actorId,
        public readonly ?SysUser $user,
    ) {}

    public static function fromUser(SysUser $user): self
    {
        return new self((int) $user->tenant_id, 'human', (int) $user->id, $user);
    }

    /**
     * Trusted backend write on behalf of an already-authorized human actor:
     * skips per-entity RBAC (the caller enforces a dedicated admin permission)
     * while keeping human actor attribution and tenant scope in audit/events.
     */
    public static function onBehalfOf(SysUser $user): self
    {
        if ((int) $user->tenant_id <= 0 || (int) $user->id <= 0) {
            throw new InvalidArgumentException('User must belong to a tenant.');
        }

        return new self((int) $user->tenant_id, 'human', (int) $user->id, null);
    }

    public static function system(int $tenantId, string $actorType = 'system', ?int $actorId = null): self
    {
        if (! in_array($actorType, self::ACTOR_TYPES, true) || $actorType === 'human') {
            throw new InvalidArgumentException("Actor type [{$actorType}] is not valid for a system write context.");
        }

        return new self($tenantId, $actorType, $actorId, null);
    }

    public function isSystem(): bool
    {
        return $this->user === null;
    }
}
