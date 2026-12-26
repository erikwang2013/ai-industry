<?php

namespace App\Domain\Automation;

use App\Domain\Automation\Contracts\AgentRunDispatcher;

/**
 * Default no-op dispatcher until the agent task binds a real one.
 */
final class NullAgentRunDispatcher implements AgentRunDispatcher
{
    public function dispatch(int $tenantId, string $agentCode, array $context = []): mixed
    {
        return ['status' => 'skipped', 'reason' => 'null_dispatcher'];
    }
}
