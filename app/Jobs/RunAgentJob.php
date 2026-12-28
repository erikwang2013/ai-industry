<?php

namespace App\Jobs;

use App\Domain\Agent\AgentRunner;
use App\Models\SysUser;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Queued entry for agent runs dispatched from automation (invoke_agent) and
 * other async callers. Run idempotency itself is handled by AgentRunner via
 * B18 JobRunState, so retries never duplicate a schedule/event run.
 */
class RunAgentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /** Long multi-round LLM runs must finish well below the worker timeout (950s). */
    public int $timeout = 900;

    public bool $failOnTimeout = true;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly string $agentCode,
        public readonly string $triggerType,
        public readonly array $context = [],
        public readonly ?int $userId = null,
        public readonly ?string $requestId = null,
    ) {}

    public function handle(AgentRunner $runner): void
    {
        $user = null;

        if ($this->userId !== null) {
            $candidate = SysUser::query()->find($this->userId);

            if ($candidate instanceof SysUser && (int) $candidate->tenant_id === $this->tenantId) {
                $user = $candidate;
            }
        }

        $runner->run($this->tenantId, $this->agentCode, $this->triggerType, $this->context, $user, $this->requestId);
    }
}
