<?php

namespace App\Domain\Agent;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\PermissionService;
use App\Http\Middleware\RequestId;
use App\Models\AgentRun;
use App\Models\SysUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;

/**
 * Admin operations for agents: definition listing/overrides, prompt/schema
 * version activation, manual runs and run-record queries. RBAC checks here
 * throw RbacAccessDeniedException (with B12 denied audit from PermissionService).
 */
final class AgentAdminService
{
    public function __construct(
        private readonly AgentRegistry $agents,
        private readonly PromptRegistry $prompts,
        private readonly AgentRunner $runner,
        private readonly PermissionService $permissions,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function list(SysUser $user): array
    {
        $this->permissions->authorize($user, 'admin:agent:read', 'agent');
        $tenantId = (int) $user->tenant_id;
        $items = [];

        foreach ($this->agents->forTenant($tenantId) as $definition) {
            $items[] = $definition->toArray();
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $input  subset of enabled, limits|null, params|null
     * @return array<string, mixed>
     */
    public function update(SysUser $user, string $code, array $input): array
    {
        $this->permissions->authorize($user, 'admin:agent:manage', 'agent');
        $changes = [];

        foreach (['enabled', 'limits', 'params'] as $field) {
            if (array_key_exists($field, $input)) {
                $changes[$field] = $input[$field];
            }
        }

        if ($changes === []) {
            throw new AgentException('AGENT_INVALID', 'At least one of enabled, limits or params is required.');
        }

        $definition = $this->agents->saveOverrides((int) $user->tenant_id, $code, $changes, (int) $user->id);

        return $definition->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    public function versions(SysUser $user, string $code): array
    {
        $this->permissions->authorize($user, 'admin:agent:read', 'agent');
        $definition = $this->agents->get((int) $user->tenant_id, $code);

        return $this->prompts->describe($definition);
    }

    /**
     * @return array<string, mixed>
     */
    public function activate(SysUser $user, string $code, ?string $promptVersion, ?string $schemaVersion): array
    {
        $this->permissions->authorize($user, 'admin:agent:manage', 'agent');
        $tenantId = (int) $user->tenant_id;
        $definition = $this->agents->get($tenantId, $code);
        $this->prompts->activate($definition, $promptVersion, $schemaVersion, (int) $user->id);
        $this->agents->forget($tenantId, $code);

        return $this->prompts->describe($this->agents->get($tenantId, $code));
    }

    /**
     * @return array<string, mixed>
     */
    public function rollback(SysUser $user, string $code): array
    {
        $this->permissions->authorize($user, 'admin:agent:manage', 'agent');
        $tenantId = (int) $user->tenant_id;
        $definition = $this->agents->get($tenantId, $code);
        $this->prompts->rollback($definition, (int) $user->id);
        $this->agents->forget($tenantId, $code);

        return $this->prompts->describe($this->agents->get($tenantId, $code));
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function manualRun(SysUser $user, string $code, array $context = []): array
    {
        $this->permissions->authorize($user, 'admin:agent:run', 'agent');
        $tenantId = (int) $user->tenant_id;
        $requestId = $this->requestId();
        $run = $this->runner->run($tenantId, $code, 'manual', $context, $user, $requestId);

        $overrides = [
            'tenant_id' => $tenantId,
            'actor_type' => 'human',
            'actor_id' => (int) $user->id,
        ];

        if ($requestId !== null) {
            $overrides['request_id'] = $requestId;
        }

        $this->logger->log(
            action: 'agent.manual_run',
            objectType: 'agent_run',
            objectId: (string) $run->id,
            after: [
                'agent_code' => $run->agent_code,
                'status' => $run->status,
                'trigger_type' => $run->trigger_type,
            ],
            overrides: $overrides,
        );

        return $this->runPayload($run, true);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function runs(SysUser $user, array $filters): array
    {
        $this->permissions->authorize($user, 'admin:agent:read', 'agent');
        $tenantId = (int) $user->tenant_id;
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));

        $query = AgentRun::query()->where('tenant_id', $tenantId);
        $agentCode = $filters['agent_code'] ?? $filters['agent'] ?? null;

        if (is_string($agentCode) && trim($agentCode) !== '') {
            $query->where('agent_code', trim($agentCode));
        }

        $status = $filters['status'] ?? null;

        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        $trigger = $filters['trigger_type'] ?? $filters['trigger'] ?? null;

        if (is_string($trigger) && $trigger !== '') {
            $query->where('trigger_type', $trigger);
        }

        $feedback = $filters['feedback_type'] ?? null;

        if (is_string($feedback) && $feedback !== '') {
            $query->where('feedback_type', $feedback);
        }

        if (is_string($filters['from'] ?? null) && $filters['from'] !== '') {
            $query->where('started_at', '>=', Carbon::parse($filters['from'])->startOfDay());
        }

        if (is_string($filters['to'] ?? null) && $filters['to'] !== '') {
            $query->where('started_at', '<=', Carbon::parse($filters['to'])->endOfDay());
        }

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        $items = [];

        foreach ($rows as $row) {
            $items[] = $this->runPayload($row, false);
        }

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'page_size' => $perPage,
            'last_page' => $total === 0 ? 1 : (int) ceil($total / $perPage),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(SysUser $user, int $id): array
    {
        $this->permissions->authorize($user, 'admin:agent:read', 'agent');

        $run = AgentRun::query()
            ->where('tenant_id', (int) $user->tenant_id)
            ->whereKey($id)
            ->first();

        if (! $run instanceof AgentRun) {
            throw new AgentException('AGENT_RUN_NOT_FOUND', 'Agent run not found.', 404);
        }

        return $this->runPayload($run, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function runPayload(AgentRun $run, bool $detail): array
    {
        $payload = [
            'id' => (int) $run->id,
            'agent_code' => $run->agent_code,
            'trigger_type' => $run->trigger_type,
            'trigger_source' => $run->trigger_source,
            'model' => $run->model,
            'prompt_version' => $run->prompt_version,
            'status' => $run->status,
            'error' => $run->error,
            'token_input' => (int) $run->token_input,
            'token_output' => (int) $run->token_output,
            'total_tokens' => (int) $run->token_input + (int) $run->token_output,
            'cost' => $run->cost,
            'report_type' => $run->report_type,
            'feedback_type' => $run->feedback_type,
            'feedback_note' => $run->feedback_note,
            'started_at' => $run->started_at->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
            'created_at' => $run->created_at->toIso8601String(),
        ];

        if ($detail) {
            $payload['input_summary'] = $run->input_summary;
            $payload['output_json'] = $run->output_json;
        }

        return $payload;
    }

    private function requestId(): ?string
    {
        if (app()->bound('request')) {
            $request = app('request');
            $attribute = $request->attributes->get(RequestId::ATTRIBUTE);

            if (is_string($attribute) && RequestId::isValid($attribute)) {
                return $attribute;
            }
        }

        $shared = Context::get(RequestId::ATTRIBUTE);

        return is_string($shared) && RequestId::isValid($shared) ? $shared : null;
    }
}
