<?php

namespace App\Domain\Agent;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Domain\Auth\Rbac\RolePermissionMatcher;
use App\Domain\Feature\FeatureFlagService;
use App\Http\Middleware\RequestId;
use App\Models\AgentRun;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Support\Facades\Context;
use Throwable;

/**
 * AI QA (P3-BE-26): read-only question answering through an Agent with a qa
 * trigger, restricted to executive users or users holding a role listed in
 * the agent's qa_roles; plus run feedback (accept/reject/correct) into B13.
 */
final class QaService
{
    public function __construct(
        private readonly AgentRegistry $agents,
        private readonly AgentRunner $runner,
        private readonly PermissionService $permissions,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @return array{answer: string, citations: list<array{entity: string, id: int, code: string, label: string, route: string}>, agent_run_id: int, conversation_id?: string}
     */
    public function ask(SysUser $user, string $question, ?string $conversationId = null): array
    {
        $tenantId = (int) $user->tenant_id;
        app(FeatureFlagService::class)->assertEnabled('qa', $tenantId);
        $question = trim($question);
        $maxChars = (int) config('agent.max_question_chars', 2000);

        if ($question === '' || mb_strlen($question) > $maxChars) {
            throw new AgentException('INVALID_QUESTION', "question must be a non-empty string (max {$maxChars} chars).");
        }

        if ($conversationId !== null) {
            $conversationId = trim($conversationId);

            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/', $conversationId) !== 1) {
                throw new AgentException('INVALID_CONVERSATION', 'conversation_id must be 1..64 safe characters.');
            }
        }

        $definition = $this->agents->qaAgent($tenantId);

        if (! $definition instanceof AgentDefinition) {
            throw new AgentException('QA_AGENT_NOT_CONFIGURED', 'No QA-enabled agent is configured for this tenant.', 404);
        }

        $this->authorizeAsk($user, $definition);

        $context = ['source' => 'qa', 'question' => $question];

        if ($conversationId !== null) {
            $context['conversation_id'] = $conversationId;
        }

        $run = $this->runner->run($tenantId, $definition->code, 'qa', $context, $user, $this->requestId());

        if ($run->status !== 'succeeded') {
            throw new AgentException('QA_FAILED', 'AI QA could not complete.', 502);
        }

        $output = is_array($run->output_json) ? $run->output_json : [];
        $answer = is_string($output['answer'] ?? null) && trim($output['answer']) !== ''
            ? $output['answer']
            : AgentQaCitations::refusal();
        $citations = $this->normalizeCitations($output['citations'] ?? []);

        $this->logger->log(
            action: 'qa.ask',
            objectType: 'agent_run',
            objectId: (string) $run->id,
            after: [
                'agent_code' => $definition->code,
                'status' => $run->status,
                'answer_length' => mb_strlen($answer),
                'citations' => count($citations),
                'conversation_id' => $conversationId,
                'usage' => [
                    'input' => (int) $run->token_input,
                    'output' => (int) $run->token_output,
                    'total' => (int) $run->token_input + (int) $run->token_output,
                ],
            ],
            overrides: $this->actorOverrides($user, $this->requestId()),
        );

        $result = [
            'answer' => $answer,
            'citations' => $citations,
            'agent_run_id' => (int) $run->id,
        ];

        if ($conversationId !== null) {
            $result['conversation_id'] = $conversationId;
        }

        return $result;
    }

    public function feedback(SysUser $user, int $agentRunId, string $feedbackType, ?string $note = null): AgentRun
    {
        if (! in_array($feedbackType, ['accept', 'reject', 'correct'], true)) {
            throw new AgentException('INVALID_FEEDBACK', 'feedback_type must be accept, reject or correct.');
        }

        if ($note !== null) {
            $note = trim($note);

            if (mb_strlen($note) > 500) {
                throw new AgentException('INVALID_FEEDBACK', 'note must be at most 500 characters.');
            }

            if ($note === '') {
                $note = null;
            }
        }

        $tenantId = (int) $user->tenant_id;
        $run = AgentRun::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($agentRunId)
            ->first();

        if (! $run instanceof AgentRun) {
            throw new AgentException('AGENT_RUN_NOT_FOUND', 'Agent run not found.', 404);
        }

        if (! $this->canFeedback($user, $run)) {
            $this->logger->denied(
                action: 'agent.feedback',
                objectType: 'agent_run',
                reason: 'not_owner_or_admin',
                objectId: (string) $run->id,
                overrides: $this->actorOverrides($user, $this->requestId()),
            );

            throw new RbacAccessDeniedException(reason: 'not_owner_or_admin');
        }

        $before = ['feedback_type' => $run->feedback_type];

        $run->feedback_type = $feedbackType;
        $run->feedback_note = $note;
        $run->save();

        $this->logger->log(
            action: 'agent.feedback',
            objectType: 'agent_run',
            objectId: (string) $run->id,
            before: $before,
            after: [
                'agent_code' => $run->agent_code,
                'feedback_type' => $feedbackType,
                'has_note' => $note !== null,
            ],
            overrides: $this->actorOverrides($user, $this->requestId()),
        );

        return $run->refresh();
    }

    private function authorizeAsk(SysUser $user, AgentDefinition $definition): void
    {
        if ($this->canAsk($user, $definition->qaRoles)) {
            return;
        }

        $this->logger->denied(
            action: 'ai.ask',
            objectType: 'agent_qa',
            reason: 'qa_role_required',
            objectId: $definition->code,
            overrides: $this->actorOverrides($user, $this->requestId()),
        );

        throw new RbacAccessDeniedException(reason: 'qa_role_required');
    }

    /**
     * @param  list<string>  $qaRoles
     */
    private function canAsk(SysUser $user, array $qaRoles): bool
    {
        if ($user->status !== 'active') {
            return false;
        }

        $tenant = SysTenant::query()->find((int) $user->tenant_id);

        if (! $tenant instanceof SysTenant || ! in_array($tenant->status, ['active', 'frozen'], true)) {
            return false;
        }

        foreach (RolePermissionMatcher::enabledRoles($user) as $role) {
            if ($role->archetype === 'executive' || in_array($role->role_code, $qaRoles, true)) {
                return true;
            }
        }

        return false;
    }

    private function canFeedback(SysUser $user, AgentRun $run): bool
    {
        if ($run->trigger_source === 'user:'.(int) $user->id) {
            return true;
        }

        if ($this->permissions->can($user, 'admin:agent:manage', 'agent')
            || $this->permissions->can($user, 'admin:agent:run', 'agent')) {
            return true;
        }

        if ($run->trigger_type !== 'qa') {
            return false;
        }

        $qaRoles = [];

        try {
            $qaRoles = $this->agents->get((int) $run->tenant_id, $run->agent_code)->qaRoles;
        } catch (Throwable) {
            $qaRoles = [];
        }

        return $this->canAsk($user, $qaRoles);
    }

    /**
     * @return list<array{entity: string, id: int, code: string, label: string, route: string}>
     */
    private function normalizeCitations(mixed $raw): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            return [];
        }

        $citations = [];

        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $entity = $entry['entity'] ?? null;
            $id = $entry['id'] ?? null;
            $code = $entry['code'] ?? null;
            $label = $entry['label'] ?? null;
            $route = $entry['route'] ?? null;

            if (! is_string($entity) || ! is_int($id) || $id <= 0) {
                continue;
            }

            $citations[] = [
                'entity' => $entity,
                'id' => $id,
                'code' => is_string($code) ? $code : '#'.$id,
                'label' => is_string($label) ? $label : (is_string($code) ? $code : '#'.$id),
                'route' => is_string($route) && str_starts_with($route, '/') ? $route : '/entities/'.$entity.'/'.$id,
            ];
        }

        return $citations;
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

    /**
     * @return array<string, mixed>
     */
    private function actorOverrides(SysUser $user, ?string $requestId): array
    {
        $overrides = [
            'tenant_id' => (int) $user->tenant_id,
            'actor_type' => 'human',
            'actor_id' => (int) $user->id,
        ];

        if ($requestId !== null) {
            $overrides['request_id'] = $requestId;
        }

        return $overrides;
    }
}
