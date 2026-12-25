<?php

namespace App\Domain\Audit;

/**
 * Request- or job-scoped audit identity used by OperationLogger.
 *
 * Defaults: actor_type=system and actor_id=null (unattributed), terminal=service
 * (non-HTTP callers; HTTP middleware resolves pc/h5/service/api per request),
 * tenant_id=0 (platform-level per B12), pack/ip/request_id/source unset.
 *
 * HTTP capture is split because global middleware runs before session/auth:
 * AuditContextMiddleware captures transport fields (request_id, ip, terminal,
 * source) early; AuditIdentityMiddleware runs in the web/api groups after auth
 * and captures actor/tenant/pack. OperationLogger also resolves missing
 * actor/tenant/pack late at log time from Auth, request attributes and shared
 * Context, so TenantContext or other route middleware (Task 6) works regardless
 * of ordering. Setters default to explicit=true (caller/service intent, wins
 * over late resolution); AuditIdentityMiddleware captures with explicit=false
 * so later TenantContext values can supersede its snapshot. Queue/automation/AI
 * callers set actor_type, actor_id (or reason for AI) and tenant explicitly.
 */
class AuditContext
{
    public const DEFAULT_ACTOR_TYPE = 'system';

    public const DEFAULT_TERMINAL = 'service';

    public const DEFAULT_TENANT_ID = 0;

    private ?string $requestId = null;

    private string $actorType = self::DEFAULT_ACTOR_TYPE;

    private ?int $actorId = null;

    private bool $actorExplicit = false;

    private string $terminal = self::DEFAULT_TERMINAL;

    private int $tenantId = self::DEFAULT_TENANT_ID;

    private bool $tenantExplicit = false;

    private ?string $packId = null;

    private ?string $packVersion = null;

    private bool $packExplicit = false;

    private ?string $ip = null;

    private ?string $source = null;

    public function setRequestId(?string $requestId): self
    {
        $this->requestId = $requestId;

        return $this;
    }

    public function requestId(): ?string
    {
        return $this->requestId;
    }

    public function setActor(string $type, ?int $actorId = null, bool $explicit = true): self
    {
        $this->actorType = $type;
        $this->actorId = $actorId;
        $this->actorExplicit = $explicit;

        return $this;
    }

    public function actorType(): string
    {
        return $this->actorType;
    }

    public function actorId(): ?int
    {
        return $this->actorId;
    }

    public function hasExplicitActor(): bool
    {
        return $this->actorExplicit;
    }

    public function setTerminal(string $terminal): self
    {
        $this->terminal = $terminal;

        return $this;
    }

    public function terminal(): string
    {
        return $this->terminal;
    }

    public function setTenantId(int $tenantId, bool $explicit = true): self
    {
        $this->tenantId = $tenantId;
        $this->tenantExplicit = $explicit;

        return $this;
    }

    public function tenantId(): int
    {
        return $this->tenantId;
    }

    public function hasExplicitTenantId(): bool
    {
        return $this->tenantExplicit;
    }

    public function setPack(?string $packId, ?string $packVersion = null, bool $explicit = true): self
    {
        $this->packId = $packId;
        $this->packVersion = $packVersion;
        $this->packExplicit = $explicit;

        return $this;
    }

    public function packId(): ?string
    {
        return $this->packId;
    }

    public function packVersion(): ?string
    {
        return $this->packVersion;
    }

    public function hasExplicitPack(): bool
    {
        return $this->packExplicit;
    }

    public function setIp(?string $ip): self
    {
        $this->ip = $ip;

        return $this;
    }

    public function ip(): ?string
    {
        return $this->ip;
    }

    /**
     * Free-form provenance note (e.g. http, queue, cli); not persisted in B12.
     */
    public function setSource(?string $source): self
    {
        $this->source = $source;

        return $this;
    }

    public function source(): ?string
    {
        return $this->source;
    }

    public function reset(): void
    {
        $this->requestId = null;
        $this->actorType = self::DEFAULT_ACTOR_TYPE;
        $this->actorId = null;
        $this->actorExplicit = false;
        $this->terminal = self::DEFAULT_TERMINAL;
        $this->tenantId = self::DEFAULT_TENANT_ID;
        $this->tenantExplicit = false;
        $this->packId = null;
        $this->packVersion = null;
        $this->packExplicit = false;
        $this->ip = null;
        $this->source = null;
    }
}
