<?php

namespace App\Domain\Audit;

/**
 * Request- or job-scoped audit identity used by OperationLogger.
 *
 * Defaults: actor_type=system and actor_id=null (unattributed), terminal=service
 * (non-HTTP callers; the HTTP middleware resolves pc/h5/service/api per request),
 * tenant_id=0 (platform-level per B12), pack/ip/request_id/source unset. HTTP
 * middleware upgrades actor to human when an authenticated user is present and
 * fills request_id, terminal, ip and pack metadata; queue/automation/AI callers
 * set their own actor_type, actor_id (or reason for AI) and tenant explicitly.
 */
class AuditContext
{
    public const DEFAULT_ACTOR_TYPE = 'system';

    public const DEFAULT_TERMINAL = 'service';

    public const DEFAULT_TENANT_ID = 0;

    private ?string $requestId = null;

    private string $actorType = self::DEFAULT_ACTOR_TYPE;

    private ?int $actorId = null;

    private string $terminal = self::DEFAULT_TERMINAL;

    private int $tenantId = self::DEFAULT_TENANT_ID;

    private ?string $packId = null;

    private ?string $packVersion = null;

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

    public function setActor(string $type, ?int $actorId = null): self
    {
        $this->actorType = $type;
        $this->actorId = $actorId;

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

    public function setTerminal(string $terminal): self
    {
        $this->terminal = $terminal;

        return $this;
    }

    public function terminal(): string
    {
        return $this->terminal;
    }

    public function setTenantId(int $tenantId): self
    {
        $this->tenantId = $tenantId;

        return $this;
    }

    public function tenantId(): int
    {
        return $this->tenantId;
    }

    public function setPack(?string $packId, ?string $packVersion = null): self
    {
        $this->packId = $packId;
        $this->packVersion = $packVersion;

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
        $this->terminal = self::DEFAULT_TERMINAL;
        $this->tenantId = self::DEFAULT_TENANT_ID;
        $this->packId = null;
        $this->packVersion = null;
        $this->ip = null;
        $this->source = null;
    }
}
