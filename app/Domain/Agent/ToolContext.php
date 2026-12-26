<?php

namespace App\Domain\Agent;

use App\Models\SysUser;

/**
 * Execution context supplied by AgentRunner (or tests) to ToolGateway::invoke.
 *
 * tenantId scopes every read/write; user (optional) overlays DataScope and
 * FieldMasker rules; readEntities / writeTools are the agent definition's
 * whitelists; agentRunId / sourceRef / requestId carry provenance into B12
 * audit (source_ref is stored in after_json; request_id maps to the B12
 * request_id column).
 */
final class ToolContext
{
    /**
     * @param  list<string>  $readEntities
     * @param  list<string>  $writeTools
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly ?SysUser $user = null,
        public readonly string $agentCode = '',
        public readonly array $readEntities = [],
        public readonly array $writeTools = [],
        public readonly ?int $agentRunId = null,
        public readonly ?string $sourceRef = null,
        public readonly ?string $requestId = null,
    ) {}

    public function effectiveSourceRef(): ?string
    {
        if ($this->sourceRef !== null && trim($this->sourceRef) !== '') {
            return trim($this->sourceRef);
        }

        return $this->agentRunId !== null && $this->agentRunId > 0 ? (string) $this->agentRunId : null;
    }

    public function canReadEntity(string $entity): bool
    {
        return in_array($entity, $this->readEntities, true);
    }

    public function canUseReadTool(string $tool): bool
    {
        return in_array($tool, ToolRegistry::READ_TOOLS, true);
    }

    public function canUseWriteTool(string $tool): bool
    {
        return in_array($tool, ToolRegistry::WRITE_TOOLS, true)
            && in_array($tool, $this->writeTools, true);
    }
}
