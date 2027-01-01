<?php

namespace App\Domain\Agent;

use App\Domain\Feature\FeatureFlagService;
use App\Http\Middleware\RequestId;
use App\Models\AgentRun;
use App\Models\SysTenant;
use App\Models\SysUser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * AgentRunner (P3-BE-24): runs a tenant agent definition through the LLM tool
 * loop with whitelisted read/write tools, output schema validation/repair,
 * QA citation enforcement, idempotent triggers, token/cost accounting, audit
 * and admin alerts.
 *
 * Tool protocol: unified JSON in assistant content (LlmManager::chat stays
 * protocol-agnostic): {"tool_call":{"name":..,"arguments":{..}}} or
 * {"final": ...}.
 */
final class AgentRunner
{
    public function __construct(
        private readonly AgentRegistry $agents,
        private readonly AgentModelClient $model,
        private readonly ToolGateway $gateway,
        private readonly ToolRegistry $tools,
        private readonly JsonSchemaValidator $schemas,
        private readonly AgentPromptBuilder $prompt,
        private readonly AgentQaCitations $citations,
        private readonly AgentRunStore $store,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public function run(
        int $tenantId,
        string $agentCode,
        string $triggerType,
        array $context = [],
        ?SysUser $user = null,
        ?string $requestId = null,
    ): AgentRun {
        if (! in_array($triggerType, ['schedule', 'event', 'qa', 'manual'], true)) {
            throw new AgentException('AGENT_INVALID_TRIGGER', 'trigger_type must be schedule, event, qa or manual.');
        }

        if ($tenantId <= 0) {
            throw new AgentException('TENANT_NOT_FOUND', 'Tenant not found.', 404);
        }

        if ($user !== null && (int) $user->tenant_id !== $tenantId) {
            throw new AgentException('CROSS_TENANT', 'Tenant access denied.', 403);
        }

        app(FeatureFlagService::class)->assertEnabled('agents', $tenantId);

        $tenant = SysTenant::query()->find($tenantId);

        if (! $tenant instanceof SysTenant) {
            throw new AgentException('TENANT_NOT_FOUND', 'Tenant not found.', 404);
        }

        $definition = $this->agents->get($tenantId, $agentCode);

        if (! $definition->enabled) {
            throw new AgentException('AGENT_DISABLED', "Agent [{$definition->code}] is disabled.", 409);
        }

        if ($triggerType !== 'manual' && ! $definition->supportsTrigger($triggerType)) {
            throw new AgentException('AGENT_TRIGGER_NOT_ALLOWED', "Agent [{$definition->code}] does not allow trigger [{$triggerType}].");
        }

        $question = null;

        if ($triggerType === 'qa') {
            $rawQuestion = $context['question'] ?? null;

            if (! is_string($rawQuestion) || trim($rawQuestion) === ''
                || mb_strlen(trim($rawQuestion)) > (int) config('agent.max_question_chars', 2000)) {
                throw new AgentException('INVALID_QUESTION', 'question must be a non-empty string (max 2000 chars).');
            }

            $question = trim($rawQuestion);
        }

        $requestId = $this->resolveRequestId($requestId, $context);
        $timezone = $tenant->timezone !== '' ? $tenant->timezone : 'UTC';
        $triggerSource = $this->triggerSource($triggerType, $context, $user);
        $idempotencyKey = $this->idempotencyKey($definition, $triggerType, $context, $timezone);

        $summary = [
            'trigger' => ['type' => $triggerType, 'source' => $triggerSource],
            'context' => $this->prompt->mask($context),
            'prompt_version' => $definition->promptVersion,
            'schema_version' => $definition->schemaVersion,
            'pack' => ['id' => $definition->packId, 'version' => $definition->packVersion],
        ];

        $opened = $this->store->open(
            $definition,
            $triggerType,
            $triggerSource,
            $idempotencyKey,
            $summary,
            $definition->reportType ?? '',
        );

        $run = $opened['run'];

        if ($opened['deduplicated']) {
            return $run;
        }

        $startedAt = microtime(true);
        $meter = [
            'token_input' => 0,
            'token_output' => 0,
            'model' => null,
            'tool_trace' => [],
            'llm_calls' => 0,
            'latency_ms' => 0,
        ];

        try {
            $outcome = $triggerType === 'qa'
                ? $this->runQa($definition, $context, $question, $user, $requestId, $run, $timezone, $meter)
                : $this->runStructured($definition, $context, $user, $requestId, $run, $timezone, $meter);
        } catch (AgentException $exception) {
            $outcome = ['status' => 'failed', 'output' => null, 'error' => $exception->errorCode.': '.$exception->getMessage()];
        } catch (Throwable $exception) {
            Log::error('agent.run.exception', [
                'tenant_id' => $tenantId,
                'agent_code' => $definition->code,
                'agent_run_id' => (int) $run->id,
                'exception' => $exception::class,
            ]);
            $outcome = ['status' => 'failed', 'output' => null, 'error' => 'AGENT_INTERNAL_ERROR: unexpected agent failure'];
        }

        $meter['latency_ms'] = (int) round((microtime(true) - $startedAt) * 1000);

        return $this->store->finish(
            $run,
            $definition,
            $outcome['status'],
            $outcome['output'],
            $outcome['error'],
            $meter,
            $summary,
            $opened['job_state']?->id,
            $requestId,
        );
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array{token_input: int, token_output: int, model: string|null, tool_trace: list<array<string, mixed>>, llm_calls: int, latency_ms: int}  $meter
     * @return array{status: string, output: array<mixed>|null, error: string|null}
     */
    private function runStructured(
        AgentDefinition $definition,
        array $context,
        ?SysUser $user,
        ?string $requestId,
        AgentRun $run,
        string $timezone,
        array &$meter,
    ): array {
        $toolContext = $this->toolContext($definition, $user, $requestId, $run, false);
        $toolDefinitions = $this->tools->definitionsFor($toolContext);
        $now = CarbonImmutable::now($timezone);

        $messages = [
            ['role' => 'system', 'content' => $this->prompt->systemPrompt($definition, false, $toolDefinitions, $now, $timezone)],
            ['role' => 'user', 'content' => $this->prompt->userPrompt($definition, $context, false)],
        ];

        $maxRounds = $definition->maxToolRounds(false);
        $maxRepairs = max(0, (int) config('agent.repair_retries', 2));
        $toolRounds = 0;
        $repairs = 0;
        $limitNudged = false;

        while (true) {
            $call = $this->callModel($definition, $messages, $meter);

            if ($call['ok'] === false) {
                return ['status' => 'failed', 'output' => null, 'error' => 'LLM_UNAVAILABLE: '.$call['error_code']];
            }

            $content = $call['content'];
            $parsed = $this->prompt->parseContent($content);

            if ($parsed['type'] === 'tool_call') {
                if ($toolRounds >= $maxRounds) {
                    if ($limitNudged) {
                        return ['status' => 'failed', 'output' => null, 'error' => 'TOOL_ROUNDS_EXCEEDED: tool call limit reached'];
                    }

                    $limitNudged = true;
                    $messages[] = ['role' => 'assistant', 'content' => $content];
                    $messages[] = ['role' => 'user', 'content' => 'Tool round limit reached. Do not call any more tools. Respond now with {"final": <result matching the output schema>}.'];

                    continue;
                }

                $toolRounds++;
                $evidence = [];
                $step = $this->executeToolCall($definition, $toolContext, $parsed['name'], $parsed['arguments'], $meter, false, $evidence);
                $messages[] = ['role' => 'assistant', 'content' => $content];
                $messages[] = ['role' => 'user', 'content' => $step['message']];

                if ($step['blocked'] !== null) {
                    return ['status' => 'blocked', 'output' => null, 'error' => $step['blocked']];
                }

                continue;
            }

            $errors = [];
            $final = $parsed['type'] === 'final' ? $parsed['final'] : null;

            if ($parsed['type'] === 'invalid') {
                $errors[] = ['path' => '$', 'message' => $parsed['message']];
            } elseif (! is_array($final)) {
                $errors[] = ['path' => '$', 'message' => 'must be a JSON object or array'];
            } else {
                $errors = $this->schemas->validate($final, $definition->outputSchema);
            }

            if ($errors === [] && is_array($final)) {
                return ['status' => 'succeeded', 'output' => $this->prompt->mask($final), 'error' => null];
            }

            if ($repairs >= $maxRepairs) {
                $first = $errors[0];

                return [
                    'status' => 'schema_failed',
                    'output' => null,
                    'error' => 'SCHEMA_VALIDATION_FAILED: '.$first['path'].' '.$first['message'],
                ];
            }

            $repairs++;
            $messages[] = ['role' => 'assistant', 'content' => $content];
            $messages[] = ['role' => 'user', 'content' => $this->repairMessage($errors)];
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array{token_input: int, token_output: int, model: string|null, tool_trace: list<array<string, mixed>>, llm_calls: int, latency_ms: int}  $meter
     * @return array{status: string, output: array<mixed>|null, error: string|null}
     */
    private function runQa(
        AgentDefinition $definition,
        array $context,
        string $question,
        ?SysUser $user,
        ?string $requestId,
        AgentRun $run,
        string $timezone,
        array &$meter,
    ): array {
        $toolContext = $this->toolContext($definition, $user, $requestId, $run, true);
        $toolDefinitions = $this->tools->definitionsFor($toolContext);
        $now = CarbonImmutable::now($timezone);
        $promptContext = $context;
        unset($promptContext['question']);

        $messages = [
            ['role' => 'system', 'content' => $this->prompt->systemPrompt($definition, true, $toolDefinitions, $now, $timezone)],
            ['role' => 'user', 'content' => $this->prompt->userPrompt($definition, $promptContext, true, $question)],
        ];

        $maxRounds = $definition->maxToolRounds(true);
        $maxRetries = max(0, (int) config('agent.repair_retries', 2));
        $toolRounds = 0;
        $retries = 0;
        $limitNudged = false;
        $evidence = [];

        while (true) {
            $call = $this->callModel($definition, $messages, $meter);

            if ($call['ok'] === false) {
                return ['status' => 'failed', 'output' => null, 'error' => 'LLM_UNAVAILABLE: '.$call['error_code']];
            }

            $content = $call['content'];
            $parsed = $this->prompt->parseContent($content);

            if ($parsed['type'] === 'tool_call') {
                if ($toolRounds >= $maxRounds) {
                    if ($limitNudged) {
                        return ['status' => 'failed', 'output' => null, 'error' => 'TOOL_ROUNDS_EXCEEDED: tool call limit reached'];
                    }

                    $limitNudged = true;
                    $messages[] = ['role' => 'assistant', 'content' => $content];
                    $messages[] = ['role' => 'user', 'content' => 'Tool round limit reached. Do not call any more tools. Respond now with {"final":{"answer":"...","citations":[]}} or {"final":{"answer":"'.AgentQaCitations::refusal().'","citations":[],"no_evidence":true}}.'];

                    continue;
                }

                $toolRounds++;
                $step = $this->executeToolCall($definition, $toolContext, $parsed['name'], $parsed['arguments'], $meter, true, $evidence);
                $messages[] = ['role' => 'assistant', 'content' => $content];
                $messages[] = ['role' => 'user', 'content' => $step['message']];

                continue;
            }

            if ($evidence === []) {
                return ['status' => 'succeeded', 'output' => ['answer' => AgentQaCitations::refusal(), 'citations' => []], 'error' => null];
            }

            $candidate = $this->qaCandidate($parsed, $content);
            $sanitized = $this->prompt->sanitizeAnswer($candidate['answer']);

            if ($candidate['error'] !== null || $sanitized === '') {
                if ($retries < $maxRetries) {
                    $retries++;
                    $messages[] = ['role' => 'assistant', 'content' => $content];
                    $messages[] = ['role' => 'user', 'content' => 'Invalid QA output: '.($candidate['error'] ?? 'answer is empty').'. Respond with {"final":{"answer":"<plain-text answer>","citations":[{"entity":"<entity>","id":123}]}}.'];

                    continue;
                }

                return ['status' => 'failed', 'output' => null, 'error' => 'QA_OUTPUT_INVALID: final answer invalid'];
            }

            $validation = $this->citations->validateCitations($evidence, $candidate['citations_raw']);

            if ($validation['malformed'] || $validation['invalid'] !== []) {
                $bad = $validation['malformed'] ? ['malformed'] : $validation['invalid'];

                if ($retries < $maxRetries) {
                    $retries++;
                    $messages[] = ['role' => 'assistant', 'content' => $content];
                    $messages[] = ['role' => 'user', 'content' => 'Citations must reference only records returned by tool results. Invalid citations: '.implode(', ', $bad).'. Return corrected final JSON with valid citations or no_evidence true.'];

                    continue;
                }
            }

            $valid = $validation['valid'];

            if ($valid !== []) {
                return [
                    'status' => 'succeeded',
                    'output' => [
                        'answer' => $sanitized,
                        'citations' => $this->citations->present($evidence, $valid),
                    ],
                    'error' => null,
                ];
            }

            if ($candidate['no_evidence'] || $sanitized === AgentQaCitations::refusal()) {
                return ['status' => 'succeeded', 'output' => ['answer' => AgentQaCitations::refusal(), 'citations' => []], 'error' => null];
            }

            if ($retries < $maxRetries) {
                $retries++;
                $messages[] = ['role' => 'assistant', 'content' => $content];
                $messages[] = ['role' => 'user', 'content' => 'Your answer has no citations. Cite at least one record returned by tool results, or return {"final":{"answer":"'.AgentQaCitations::refusal().'","citations":[],"no_evidence":true}} if no evidence is relevant.'];

                continue;
            }

            return ['status' => 'succeeded', 'output' => ['answer' => AgentQaCitations::refusal(), 'citations' => []], 'error' => null];
        }
    }

    /**
     * @param  list<array{role: string, content: string}>  $messages
     * @param  array{token_input: int, token_output: int, model: string|null, tool_trace: list<array<string, mixed>>, llm_calls: int, latency_ms: int}  $meter
     * @return array{ok: true, content: string, model: string, provider: string, usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int}}|array{ok: false, error_code: string, error_message: string}
     */
    private function callModel(AgentDefinition $definition, array $messages, array &$meter): array
    {
        $options = [
            'timeout_seconds' => $definition->timeoutSeconds(),
            'max_tokens' => $definition->maxTokens(),
        ];
        $temperature = $definition->temperature();

        if ($temperature !== null) {
            $options['temperature'] = $temperature;
        }

        $result = $this->model->chat($definition->tenantId, $messages, $options);

        if ($result['ok']) {
            $usage = $result['usage'];
            $meter['token_input'] += max(0, (int) $usage['prompt_tokens']);
            $meter['token_output'] += max(0, (int) $usage['completion_tokens']);
            $meter['model'] = $result['model'] !== '' ? $result['model'] : $meter['model'];
            $meter['llm_calls']++;
        }

        return $result;
    }

    /**
     * @param  array<mixed>  $arguments
     * @param  array{token_input: int, token_output: int, model: string|null, tool_trace: list<array<string, mixed>>, llm_calls: int, latency_ms: int}  $meter
     * @param  array<string, array{entity: string, id: int, code: string, label: string, route: string}>  $evidence
     * @return array{blocked: string|null, message: string}
     */
    private function executeToolCall(
        AgentDefinition $definition,
        ToolContext $toolContext,
        string $name,
        array $arguments,
        array &$meter,
        bool $qa,
        array &$evidence,
    ): array {
        $safeName = preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $name) === 1 ? $name : 'invalid_tool';
        $result = $this->gateway->invoke($name, $arguments, $toolContext);
        $isWrite = $this->tools->isWriteTool($name);

        $entry = [
            'round' => count($meter['tool_trace']) + 1,
            'tool' => $safeName,
            'ok' => $result['ok'],
            'write' => $isWrite,
        ];

        if (! $result['ok']) {
            $entry['error_code'] = $result['error']['code'];
        }

        $meter['tool_trace'][] = $entry;

        if ($result['ok']) {
            if ($qa && $this->tools->isReadTool($name)) {
                $this->citations->collect($evidence, $name, $result['data']);
            }

            return ['blocked' => null, 'message' => $this->prompt->toolResultMessage($safeName, $result['data'])];
        }

        $message = $this->prompt->toolResultMessage($safeName, ['ok' => false, 'error' => $result['error']]);
        $blocked = (! $qa && $isWrite) ? 'WRITEBACK_FORBIDDEN: '.$result['error']['code'] : null;

        return ['blocked' => $blocked, 'message' => $message];
    }

    private function toolContext(AgentDefinition $definition, ?SysUser $user, ?string $requestId, AgentRun $run, bool $qa): ToolContext
    {
        $writeTools = $qa || $definition->humanGate !== [] ? [] : $definition->effectiveWriteTools();

        return new ToolContext(
            tenantId: $definition->tenantId,
            user: $user,
            agentCode: $definition->code,
            readEntities: $definition->readEntities,
            writeTools: $writeTools,
            agentRunId: (int) $run->id,
            sourceRef: null,
            requestId: $requestId,
        );
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @return array{answer: string, citations_raw: mixed, no_evidence: bool, error: string|null}
     */
    private function qaCandidate(array $parsed, string $content): array
    {
        if ($parsed['type'] !== 'final') {
            return ['answer' => trim((string) ($parsed['raw'] ?? $content)), 'citations_raw' => [], 'no_evidence' => false, 'error' => null];
        }

        $final = $parsed['final'];

        if (! is_array($final) || ($final !== [] && array_is_list($final))) {
            return ['answer' => '', 'citations_raw' => [], 'no_evidence' => false, 'error' => 'final must be an object'];
        }

        $answer = $final['answer'] ?? null;

        if (! is_string($answer) || trim($answer) === '') {
            return ['answer' => '', 'citations_raw' => [], 'no_evidence' => false, 'error' => 'final.answer must be a non-empty string'];
        }

        return [
            'answer' => $answer,
            'citations_raw' => $final['citations'] ?? [],
            'no_evidence' => ($final['no_evidence'] ?? false) === true,
            'error' => null,
        ];
    }

    /**
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function repairMessage(array $errors): string
    {
        $lines = [];

        foreach (array_slice($errors, 0, 5) as $error) {
            $lines[] = '- '.$error['path'].': '.$error['message'];
        }

        return "Output validation failed:\n".implode("\n", $lines)."\nRespond with corrected JSON only: {\"final\": <result matching the output schema>}.";
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function resolveRequestId(?string $requestId, array $context): ?string
    {
        $candidate = $requestId;

        if ($candidate === null && is_string($context['request_id'] ?? null)) {
            $candidate = $context['request_id'];
        }

        if ($candidate === null) {
            return null;
        }

        $candidate = trim($candidate);

        return RequestId::isValid($candidate) ? $candidate : null;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function triggerSource(string $triggerType, array $context, ?SysUser $user): string
    {
        if ($user !== null && in_array($triggerType, ['qa', 'manual'], true)) {
            return 'user:'.$user->id;
        }

        $rule = $context['rule_code'] ?? null;

        if (is_string($rule) && trim($rule) !== '') {
            $safe = preg_replace('/[^A-Za-z0-9_.:-]/', '_', trim($rule)) ?? 'rule';

            return mb_substr('automation:'.$safe, 0, 64);
        }

        $source = $context['source'] ?? null;

        if (is_string($source) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/', $source) === 1) {
            return $source;
        }

        return $triggerType;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function idempotencyKey(AgentDefinition $definition, string $triggerType, array $context, string $timezone): ?string
    {
        if ($triggerType === 'qa') {
            return null;
        }

        if ($triggerType === 'schedule') {
            try {
                $date = CarbonImmutable::now($timezone)->toDateString();
            } catch (Throwable) {
                $date = CarbonImmutable::now('UTC')->toDateString();
            }

            $slot = isset($context['slot']) && is_string($context['slot']) && preg_match('/^[A-Za-z0-9_-]{1,32}$/', $context['slot']) === 1
                ? ':'.$context['slot']
                : '';

            return "agent:{$definition->code}:{$date}{$slot}";
        }

        if ($triggerType === 'event') {
            $event = $this->keyToken($context['event'] ?? 'event');
            $entity = $this->keyToken($context['entity'] ?? 'entity');
            $recordId = $context['record_id'] ?? null;
            $recordId = is_int($recordId) && $recordId > 0
                ? (string) $recordId
                : (is_string($recordId) && preg_match('/^[A-Za-z0-9_-]{1,32}$/', $recordId) === 1 ? $recordId : 'none');

            $version = $context['record_version'] ?? $context['version'] ?? null;
            if ($version === null && is_array($context['record'] ?? null)) {
                $version = $context['record']['version'] ?? null;
            }
            $version = (is_int($version) && $version >= 0)
                ? (string) $version
                : (is_string($version) && preg_match('/^\d{1,12}$/', $version) === 1 ? $version : '1');

            $key = "agent:{$definition->code}:event:{$event}:{$entity}:{$recordId}:v{$version}";

            return strlen($key) > 160 ? substr($key, 0, 119).':'.sha1($key) : $key;
        }

        $raw = $context['idempotency_key'] ?? null;

        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_string($raw) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,99}$/', trim($raw)) !== 1) {
            throw new AgentException('AGENT_INVALID', 'idempotency_key must be 1..100 safe characters.');
        }

        return "agent:{$definition->code}:manual:".trim($raw);
    }

    private function keyToken(mixed $value): string
    {
        $token = is_string($value) ? preg_replace('/[^A-Za-z0-9_.:-]/', '_', trim($value)) ?? '' : '';

        return $token === '' ? 'none' : mb_substr($token, 0, 64);
    }
}
