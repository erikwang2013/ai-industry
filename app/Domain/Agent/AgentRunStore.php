<?php

namespace App\Domain\Agent;

use App\Domain\Audit\OperationLogger;
use App\Domain\Config\ConfigService;
use App\Domain\Notification\NotificationAlertService;
use App\Models\AgentRun;
use App\Models\JobRunState;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Persistence boundary for AgentRunner: idempotent AgentRun creation via
 * B18 JobRunState, final status/token/cost/output persistence, B12 audit
 * (actor ai_agent) and admin failure alerts (B9 system.alert via B12).
 */
final class AgentRunStore
{
    public function __construct(
        private readonly ConfigService $config,
        private readonly OperationLogger $logger,
        private readonly NotificationAlertService $alerts,
        private readonly AgentPromptBuilder $prompt,
    ) {}

    /**
     * Open a run, or return the existing run when the idempotency key was
     * already claimed (schedule/event/manual dedupe).
     *
     * @param  array<string, mixed>  $inputSummary
     * @return array{run: AgentRun, job_state: JobRunState|null, deduplicated: bool}
     */
    public function open(
        AgentDefinition $definition,
        string $triggerType,
        string $triggerSource,
        ?string $idempotencyKey,
        array $inputSummary,
        string $reportType,
    ): array {
        if ($idempotencyKey === null) {
            $run = $this->createRun($definition, $triggerType, $triggerSource, $inputSummary, $reportType);

            return ['run' => $run, 'job_state' => null, 'deduplicated' => false];
        }

        $existing = $this->findState($definition->tenantId, $idempotencyKey);

        if ($existing !== null) {
            return $this->dedupeResult($existing, $definition->tenantId);
        }

        try {
            return DB::transaction(function () use ($definition, $triggerType, $triggerSource, $idempotencyKey, $inputSummary, $reportType): array {
                $locked = JobRunState::query()
                    ->where('tenant_id', $definition->tenantId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($locked instanceof JobRunState) {
                    return $this->dedupeResult($locked, $definition->tenantId);
                }

                $run = $this->createRun($definition, $triggerType, $triggerSource, $inputSummary, $reportType);

                $state = JobRunState::create([
                    'tenant_id' => $definition->tenantId,
                    'job_key' => 'agent:'.$definition->code,
                    'run_id' => (string) Str::uuid(),
                    'idempotency_key' => $idempotencyKey,
                    'payload_summary' => [
                        'agent_code' => $definition->code,
                        'trigger_type' => $triggerType,
                        'trigger_source' => $triggerSource,
                    ],
                    'response_json' => ['agent_run_id' => (int) $run->id],
                    'status' => 'running',
                    'last_run_at' => Carbon::now(),
                ]);

                return ['run' => $run, 'job_state' => $state, 'deduplicated' => false];
            });
        } catch (UniqueConstraintViolationException) {
            $existing = $this->findState($definition->tenantId, $idempotencyKey);

            if ($existing !== null) {
                return $this->dedupeResult($existing, $definition->tenantId);
            }

            throw new AgentException('AGENT_RUN_STATE_CORRUPT', 'Agent run state could not be created.', 500);
        }
    }

    /**
     * @param  array{token_input: int, token_output: int, model: string|null, tool_trace: list<array<string, mixed>>, llm_calls: int, latency_ms: int}  $meter
     * @param  array<string, mixed>  $inputSummary
     * @param  array<mixed>|null  $output
     */
    public function finish(
        AgentRun $run,
        AgentDefinition $definition,
        string $status,
        ?array $output,
        ?string $error,
        array $meter,
        array $inputSummary,
        ?int $jobStateId,
        ?string $requestId,
    ): AgentRun {
        $safeError = $error === null ? null : $this->prompt->sanitizeError($error);
        $tokensIn = max(0, $meter['token_input']);
        $tokensOut = max(0, $meter['token_output']);
        $cost = $this->cost($definition->tenantId, $tokensIn, $tokensOut);

        $summary = array_merge($inputSummary, [
            'tool_trace' => $meter['tool_trace'],
            'usage' => [
                'input' => $tokensIn,
                'output' => $tokensOut,
                'total' => $tokensIn + $tokensOut,
                'calls' => $meter['llm_calls'],
            ],
            'latency_ms' => $meter['latency_ms'],
        ]);

        $run->fill([
            'status' => $status,
            'output_json' => $output,
            'error' => $safeError,
            'token_input' => $tokensIn,
            'token_output' => $tokensOut,
            'cost' => $cost,
            'model' => $meter['model'],
            'prompt_version' => $definition->promptVersion,
            'input_summary' => $summary,
            'finished_at' => Carbon::now(),
        ]);
        $run->save();

        if ($jobStateId !== null) {
            $this->finishState($jobStateId, $definition, $status, $safeError, (int) $run->id);
        }

        $this->auditRun($run, $definition, $status, $safeError, $meter, $tokensIn, $tokensOut, $cost, $requestId);

        if (in_array($status, ['failed', 'schema_failed'], true)) {
            $this->alert($run, $definition, $status, $safeError);
        }

        return $run->refresh();
    }

    /**
     * @param  array<string, mixed>  $inputSummary
     */
    private function createRun(AgentDefinition $definition, string $triggerType, string $triggerSource, array $inputSummary, string $reportType): AgentRun
    {
        return AgentRun::create([
            'tenant_id' => $definition->tenantId,
            'agent_code' => $definition->code,
            'trigger_type' => $triggerType,
            'trigger_source' => $triggerSource,
            'model' => null,
            'prompt_version' => $definition->promptVersion,
            'input_summary' => $inputSummary,
            'output_json' => null,
            'report_type' => $reportType === '' ? null : $reportType,
            'status' => 'running',
            'error' => null,
            'token_input' => 0,
            'token_output' => 0,
            'cost' => '0.0000',
            'started_at' => Carbon::now(),
            'finished_at' => null,
        ]);
    }

    private function findState(int $tenantId, string $idempotencyKey): ?JobRunState
    {
        $state = JobRunState::query()
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        return $state instanceof JobRunState ? $state : null;
    }

    /**
     * @return array{run: AgentRun, job_state: JobRunState, deduplicated: true}
     */
    private function dedupeResult(JobRunState $state, int $tenantId): array
    {
        $response = is_array($state->response_json) ? $state->response_json : [];
        $runId = $response['agent_run_id'] ?? null;

        if (is_string($runId) && ctype_digit($runId)) {
            $runId = (int) $runId;
        }

        $run = is_int($runId) && $runId > 0
            ? AgentRun::query()->where('tenant_id', $tenantId)->whereKey($runId)->first()
            : null;

        if (! $run instanceof AgentRun) {
            throw new AgentException('AGENT_RUN_STATE_CORRUPT', 'Existing agent run state references a missing run.', 500);
        }

        return ['run' => $run, 'job_state' => $state, 'deduplicated' => true];
    }

    private function finishState(int $jobStateId, AgentDefinition $definition, string $status, ?string $error, int $runId): void
    {
        $state = JobRunState::query()->whereKey($jobStateId)->first();

        if (! $state instanceof JobRunState) {
            return;
        }

        $reason = $this->reason($error);
        $response = is_array($state->response_json) ? $state->response_json : [];

        $state->fill([
            'status' => $status === 'succeeded' ? 'succeeded' : 'failed',
            'error' => $reason,
            'response_json' => array_merge($response, [
                'agent_run_id' => $runId,
                'status' => $status,
                'agent_code' => $definition->code,
            ]),
            'last_run_at' => Carbon::now(),
        ]);
        $state->save();
    }

    private function cost(int $tenantId, int $tokensIn, int $tokensOut): string
    {
        $defaults = config('agent.cost', []);
        $inRate = is_array($defaults) && is_numeric($defaults['input_per_1k'] ?? null) ? (float) $defaults['input_per_1k'] : 0.0;
        $outRate = is_array($defaults) && is_numeric($defaults['output_per_1k'] ?? null) ? (float) $defaults['output_per_1k'] : 0.0;

        $stored = $this->config->get($tenantId, 'agent.cost', null, null);

        if (is_array($stored)) {
            if (is_numeric($stored['input_per_1k'] ?? null)) {
                $inRate = (float) $stored['input_per_1k'];
            }
            if (is_numeric($stored['output_per_1k'] ?? null)) {
                $outRate = (float) $stored['output_per_1k'];
            }
        }

        $inRate = max(0.0, $inRate);
        $outRate = max(0.0, $outRate);
        $cost = ($tokensIn / 1000.0) * $inRate + ($tokensOut / 1000.0) * $outRate;

        return number_format(round($cost, 4), 4, '.', '');
    }

    /**
     * @param  array{token_input: int, token_output: int, model: string|null, tool_trace: list<array<string, mixed>>, llm_calls: int, latency_ms: int}  $meter
     */
    private function auditRun(
        AgentRun $run,
        AgentDefinition $definition,
        string $status,
        ?string $error,
        array $meter,
        int $tokensIn,
        int $tokensOut,
        string $cost,
        ?string $requestId,
    ): void {
        $result = $status === 'succeeded' ? 'success' : ($status === 'blocked' ? 'denied' : 'error');
        $reason = $this->reason($error);

        $overrides = [
            'tenant_id' => $definition->tenantId,
            'actor_type' => 'ai_agent',
            'actor_id' => null,
        ];

        if ($requestId !== null && $requestId !== '') {
            $overrides['request_id'] = $requestId;
        }

        $this->logger->log(
            action: 'agent.run',
            objectType: 'agent_run',
            objectId: (string) $run->id,
            after: [
                'agent_code' => $definition->code,
                'trigger_type' => $run->trigger_type,
                'status' => $status,
                'prompt_version' => $definition->promptVersion,
                'schema_version' => $definition->schemaVersion,
                'model' => $meter['model'],
                'usage' => [
                    'input' => $tokensIn,
                    'output' => $tokensOut,
                    'total' => $tokensIn + $tokensOut,
                    'calls' => $meter['llm_calls'],
                ],
                'cost' => $cost,
                'tool_calls' => count($meter['tool_trace']),
                'latency_ms' => $meter['latency_ms'],
            ],
            result: $result,
            reason: $reason,
            overrides: $overrides,
        );
    }

    private function alert(AgentRun $run, AgentDefinition $definition, string $status, ?string $error): void
    {
        $reason = $this->reason($error);

        try {
            $title = $status === 'schema_failed'
                ? 'Agent output schema validation failed'
                : 'Agent run failed';
            $body = "Agent [{$definition->code}] run #{$run->id} ended with status {$status}."
                .($reason !== null ? " Error: {$reason}." : '');

            $this->alerts->alertAdmins(
                $definition->tenantId,
                "agent.{$status}:{$run->id}",
                $title,
                $body,
                [
                    'agent_code' => $definition->code,
                    'agent_run_id' => (int) $run->id,
                    'status' => $status,
                    'error_code' => $reason,
                ],
            );
        } catch (Throwable) {
            // Alert delivery must never break run persistence.
        }
    }

    private function reason(?string $error): ?string
    {
        if ($error === null || trim($error) === '') {
            return null;
        }

        $code = preg_split('/[:\s]/', trim($error))[0] ?? $error;
        $safe = preg_replace('/[^A-Za-z0-9_]/', '_', $code) ?? 'ERROR';

        return mb_substr($safe, 0, 64);
    }
}
