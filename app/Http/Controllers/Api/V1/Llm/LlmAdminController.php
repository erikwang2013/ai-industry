<?php

namespace App\Http\Controllers\Api\V1\Llm;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Llm\LlmConfigService;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmManager;
use App\Domain\Llm\ProviderCatalog;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Llm\TestLlmRequest;
use App\Http\Requests\Api\V1\Llm\UpdateLlmConfigRequest;
use App\Http\Responses\ApiResponse;
use App\Models\SysUser;
use erikwang2013\apidoc\annotation as Apidoc;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

#[Apidoc\Title('LLM Administration')]
#[Apidoc\Group('LLM')]
class LlmAdminController extends Controller
{
    public function __construct(
        private readonly LlmConfigService $config,
        private readonly LlmManager $manager,
        private readonly PermissionService $permissions,
        private readonly OperationLogger $logger,
    ) {}

    #[
        Apidoc\Title('List LLM Providers'),
        Apidoc\Desc('List the built-in international, domestic, local and custom LLM providers with protocol, default base URL and sample models.'),
        Apidoc\Url('/api/v1/admin/llm/providers'),
        Apidoc\Method('GET'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Returned(name: 'providers', type: 'array', require: true, desc: 'Provider catalogue', children: [
            ['name' => 'id', 'type' => 'string', 'desc' => 'Provider id'],
            ['name' => 'name', 'type' => 'string', 'desc' => 'Display name (Chinese)'],
            ['name' => 'name_en', 'type' => 'string', 'desc' => 'English name'],
            ['name' => 'category', 'type' => 'string', 'desc' => 'international, domestic, local or custom'],
            ['name' => 'protocol', 'type' => 'string', 'desc' => 'openai, anthropic or gemini'],
            ['name' => 'default_base_url', 'type' => 'string', 'desc' => 'Default API base URL'],
            ['name' => 'models', 'type' => 'array', 'desc' => 'Sample model ids'],
            ['name' => 'default_model', 'type' => 'string', 'desc' => 'Default model id'],
            ['name' => 'docs_url', 'type' => 'string', 'desc' => 'Documentation URL'],
            ['name' => 'requires_api_key', 'type' => 'boolean', 'desc' => 'Whether an API key is required'],
        ]),
        Apidoc\Returned(name: 'protocols', type: 'array', require: true, desc: 'Supported protocols'),
    ]
    public function providers(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:config:read', 'llm_config');

        return ApiResponse::success($request, [
            'providers' => $this->config->catalog(),
            'protocols' => ProviderCatalog::protocols(),
        ]);
    }

    #[
        Apidoc\Title('Get LLM Config'),
        Apidoc\Desc('Return the tenant LLM configuration with masked API key hints (never the stored key or ciphertext).'),
        Apidoc\Url('/api/v1/admin/llm/config'),
        Apidoc\Method('GET'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Returned(name: 'default_provider', type: 'string', require: false, desc: 'Default provider id'),
        Apidoc\Returned(name: 'providers', type: 'object', require: true, desc: 'Configured providers keyed by provider id', children: [
            ['name' => 'protocol', 'type' => 'string', 'desc' => 'Protocol'],
            ['name' => 'base_url', 'type' => 'string', 'desc' => 'Base URL'],
            ['name' => 'model', 'type' => 'string', 'desc' => 'Model id'],
            ['name' => 'enabled', 'type' => 'boolean', 'desc' => 'Whether the provider is enabled'],
            ['name' => 'has_api_key', 'type' => 'boolean', 'desc' => 'Whether an API key is stored'],
            ['name' => 'api_key_masked', 'type' => 'string', 'desc' => 'Masked API key hint'],
            ['name' => 'is_custom', 'type' => 'boolean', 'desc' => 'Whether the id is outside the built-in catalogue'],
        ]),
        Apidoc\Returned(name: 'defaults', type: 'object', require: true, desc: 'Runtime defaults', children: [
            ['name' => 'timeout_seconds', 'type' => 'int', 'desc' => 'Default request timeout in seconds'],
            ['name' => 'max_tokens', 'type' => 'int', 'desc' => 'Default max tokens'],
        ]),
    ]
    public function config(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:config:read', 'llm_config');

        return ApiResponse::success($request, $this->config->getConfig($this->tenantId($request, $user)));
    }

    #[
        Apidoc\Title('Update LLM Config'),
        Apidoc\Desc('Merge provider configuration for the tenant. Unsubmitted providers are retained and an omitted or empty api_key keeps the stored key.'),
        Apidoc\Url('/api/v1/admin/llm/config'),
        Apidoc\Method('PUT'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Param(name: 'default_provider', type: 'string', require: false, desc: 'Default provider id; empty/null clears it'),
        Apidoc\Param(name: 'providers', type: 'object', require: false, desc: 'Map provider id to {base_url?, model?, api_key?, protocol?, enabled?}'),
        Apidoc\Returned(name: 'default_provider', type: 'string', require: false, desc: 'Default provider id'),
        Apidoc\Returned(name: 'providers', type: 'object', require: true, desc: 'Configured providers with masked key hints'),
        Apidoc\Returned(name: 'defaults', type: 'object', require: true, desc: 'Runtime defaults'),
    ]
    public function updateConfig(UpdateLlmConfigRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:config:llm', 'llm_config');

        /** @var array<string, mixed> $input */
        $input = $request->validated();

        return ApiResponse::success(
            $request,
            $this->config->saveConfig($this->tenantId($request, $user), $input, (int) $user->id),
        );
    }

    #[
        Apidoc\Title('Test LLM Provider'),
        Apidoc\Desc('Send a minimal ping through the resolved provider and return the reply, token usage and latency.'),
        Apidoc\Url('/api/v1/admin/llm/test'),
        Apidoc\Method('POST'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Param(name: 'provider', type: 'string', require: false, desc: 'Provider id to test; defaults to the tenant default provider'),
        Apidoc\Returned(name: 'ok', type: 'boolean', require: true, desc: 'Always true on success'),
        Apidoc\Returned(name: 'provider', type: 'string', require: true, desc: 'Resolved provider id'),
        Apidoc\Returned(name: 'protocol', type: 'string', require: true, desc: 'Protocol used'),
        Apidoc\Returned(name: 'model', type: 'string', require: true, desc: 'Model used'),
        Apidoc\Returned(name: 'content', type: 'string', require: true, desc: 'Reply content'),
        Apidoc\Returned(name: 'usage', type: 'object', require: true, desc: 'Unified token usage'),
        Apidoc\Returned(name: 'latency_ms', type: 'int', require: true, desc: 'Round trip latency in milliseconds'),
    ]
    public function test(TestLlmRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:config:llm', 'llm_config');
        $tenantId = $this->tenantId($request, $user);
        $provider = $this->optionalString($request->validated('provider'));

        try {
            $result = $this->manager->test($tenantId, $provider);
        } catch (LlmException $exception) {
            $this->logger->error(
                action: 'llm.test',
                objectType: 'llm',
                reason: $exception->errorCode,
                after: ['provider' => $provider, 'error' => $exception->errorCode],
            );

            throw $exception;
        }

        $this->logger->log(
            action: 'llm.test',
            objectType: 'llm',
            after: [
                'provider' => $result['provider'],
                'protocol' => $result['protocol'],
                'model' => $result['model'],
                'usage' => $this->auditUsage($result['usage']),
                'latency_ms' => $result['latency_ms'],
            ],
        );

        return ApiResponse::success($request, $result);
    }

    private function authenticatedUser(): SysUser
    {
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof SysUser) {
            throw new AuthenticationException;
        }

        return $user;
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
