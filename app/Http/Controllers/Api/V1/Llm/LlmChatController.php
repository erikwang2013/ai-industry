<?php

namespace App\Http\Controllers\Api\V1\Llm;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmManager;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Llm\ChatLlmRequest;
use App\Http\Responses\ApiResponse;
use App\Models\SysUser;
use erikwang2013\apidoc\annotation as Apidoc;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

#[Apidoc\Title('LLM Chat')]
#[Apidoc\Group('LLM')]
class LlmChatController extends Controller
{
    public function __construct(
        private readonly LlmManager $manager,
        private readonly PermissionService $permissions,
        private readonly OperationLogger $logger,
    ) {}

    #[
        Apidoc\Title('Chat Completion'),
        Apidoc\Desc('Send chat messages to the configured LLM provider and return the reply with unified token usage. Requires the ai.ask permission.'),
        Apidoc\Url('/api/v1/llm/chat'),
        Apidoc\Method('POST'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Param(name: 'messages', type: 'array', require: true, desc: 'Non-empty list of {role: system|user|assistant, content}'),
        Apidoc\Param(name: 'provider', type: 'string', require: false, desc: 'Provider id override; defaults to the tenant default provider'),
        Apidoc\Param(name: 'model', type: 'string', require: false, desc: 'Model override'),
        Apidoc\Param(name: 'temperature', type: 'number', require: false, desc: 'Sampling temperature (0-2)'),
        Apidoc\Param(name: 'max_tokens', type: 'int', require: false, desc: 'Maximum output tokens (1-32768)'),
        Apidoc\Returned(name: 'provider', type: 'string', require: true, desc: 'Resolved provider id'),
        Apidoc\Returned(name: 'protocol', type: 'string', require: true, desc: 'Protocol used'),
        Apidoc\Returned(name: 'model', type: 'string', require: true, desc: 'Model used'),
        Apidoc\Returned(name: 'content', type: 'string', require: true, desc: 'Assistant reply content'),
        Apidoc\Returned(name: 'usage', type: 'object', require: true, desc: 'Unified usage: prompt_tokens, completion_tokens, total_tokens', children: [
            ['name' => 'prompt_tokens', 'type' => 'int', 'desc' => 'Prompt tokens'],
            ['name' => 'completion_tokens', 'type' => 'int', 'desc' => 'Completion tokens'],
            ['name' => 'total_tokens', 'type' => 'int', 'desc' => 'Total tokens'],
        ]),
    ]
    public function chat(ChatLlmRequest $request): JsonResponse
    {
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof SysUser) {
            throw new AuthenticationException;
        }

        $this->permissions->authorize($user, 'ai.ask', 'llm_chat');
        $tenantId = $this->tenantId($request, $user);
        $validated = $request->validated();
        $messages = $this->messagesFrom($validated['messages'] ?? null);
        $options = $this->optionsFrom($validated);
        $provider = $this->optionalString($validated['provider'] ?? null);
        $start = hrtime(true);

        try {
            $response = $this->manager->chat($tenantId, $messages, $options, $provider);
        } catch (LlmException $exception) {
            $this->logger->error(
                action: 'llm.chat',
                objectType: 'llm',
                reason: $exception->errorCode,
                after: ['provider' => $provider, 'error' => $exception->errorCode],
            );

            throw $exception;
        }

        $latencyMs = (int) round((hrtime(true) - $start) / 1_000_000);

        $this->logger->log(
            action: 'llm.chat',
            objectType: 'llm',
            after: [
                'provider' => $response->provider,
                'protocol' => $response->protocol,
                'model' => $response->model,
                'usage' => $this->auditUsage($response->usage),
                'latency_ms' => $latencyMs,
            ],
        );

        return ApiResponse::success($request, $response->toArray());
    }

    /**
     * @return list<array{role: string, content: string}>
     */
    private function messagesFrom(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $messages = [];

        foreach ($raw as $item) {
            if (is_array($item) && is_string($item['role'] ?? null) && is_string($item['content'] ?? null)) {
                $messages[] = ['role' => $item['role'], 'content' => $item['content']];
            }
        }

        return $messages;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function optionsFrom(array $validated): array
    {
        $options = [];
        $model = $validated['model'] ?? null;

        if (is_string($model) && trim($model) !== '') {
            $options['model'] = trim($model);
        }

        $temperature = $validated['temperature'] ?? null;

        if (is_int($temperature) || is_float($temperature) || (is_string($temperature) && is_numeric($temperature))) {
            $options['temperature'] = (float) $temperature;
        }

        $maxTokens = $validated['max_tokens'] ?? null;

        if (is_int($maxTokens) || (is_string($maxTokens) && ctype_digit($maxTokens))) {
            $options['max_tokens'] = (int) $maxTokens;
        }

        return $options;
    }

    private function tenantId(Request $request, SysUser $user): int
    {
        $attribute = $request->attributes->get('tenant_id');

        if (is_int($attribute) && $attribute > 0) {
            return $attribute;
        }

        if (is_string($attribute) && ctype_digit($attribute) && (int) $attribute > 0) {
            return (int) $attribute;
        }

        return (int) $user->tenant_id;
    }

    /**
     * Audit redaction masks keys containing "token", so log usage counts under
     * neutral keys while keeping the API response shape unchanged.
     *
     * @param  array{prompt_tokens: int, completion_tokens: int, total_tokens: int}  $usage
     * @return array{prompt: int, completion: int, total: int}
     */
    private function auditUsage(array $usage): array
    {
        return [
            'prompt' => $usage['prompt_tokens'],
            'completion' => $usage['completion_tokens'],
            'total' => $usage['total_tokens'],
        ];
    }

    private function optionalString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
