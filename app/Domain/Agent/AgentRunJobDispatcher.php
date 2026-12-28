<?php

namespace App\Domain\Agent;

use App\Domain\Automation\Contracts\AgentRunDispatcher;
use App\Jobs\RunAgentJob;

/**
 * Production binding for the automation invoke_agent action: enqueues a
 * RunAgentJob instead of running the LLM inside the automation transaction.
 */
final class AgentRunJobDispatcher implements AgentRunDispatcher
{
    public function dispatch(int $tenantId, string $agentCode, array $context = []): mixed
    {
        $rawTrigger = $context['trigger'] ?? null;
        $trigger = is_string($rawTrigger) && in_array($rawTrigger, ['schedule', 'event', 'manual'], true)
            ? $rawTrigger
            : 'event';
        $requestId = is_string($context['request_id'] ?? null) && $context['request_id'] !== ''
            ? $context['request_id']
            : null;

        // Automation calls this inside its DB transaction; dispatch only after commit.
        RunAgentJob::dispatch($tenantId, trim($agentCode), $trigger, $context, null, $requestId)->afterCommit();

        return [
            'status' => 'queued',
            'agent' => $agentCode,
            'trigger_type' => $trigger,
        ];
    }
}
