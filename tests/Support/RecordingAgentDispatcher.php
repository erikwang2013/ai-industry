<?php

namespace Tests\Support;

use App\Domain\Automation\Contracts\AgentRunDispatcher;

final class RecordingAgentDispatcher implements AgentRunDispatcher
{
    /** @var list<array{tenantId: int, agentCode: string, context: array<string, mixed>}> */
    public array $calls = [];

    public function dispatch(int $tenantId, string $agentCode, array $context = []): mixed
    {
        $this->calls[] = [
            'tenantId' => $tenantId,
            'agentCode' => $agentCode,
            'context' => $context,
        ];

        return ['status' => 'queued', 'agent' => $agentCode];
    }
}
