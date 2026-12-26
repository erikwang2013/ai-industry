<?php

namespace App\Domain\Automation\Contracts;

/**
 * Agent invocation boundary for the automation invoke_agent action. Production
 * bindings enqueue an agent run; tests bind a fake to assert arguments.
 */
interface AgentRunDispatcher
{
    /**
     * @param  int  $tenantId  target tenant
     * @param  string  $agentCode  pack agent code (e.g. G1)
     * @param  array<string, mixed>  $context  rule/record/event context and request_id
     */
    public function dispatch(int $tenantId, string $agentCode, array $context = []): mixed;
}
