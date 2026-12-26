<?php

namespace App\Http\Controllers\Api\V1\Agent;

use App\Domain\Agent\AgentAdminService;
use App\Http\Controllers\Api\V1\Notification\Concerns\ResolvesApiActor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Agent\ActivateAgentVersionRequest;
use App\Http\Requests\Api\V1\Agent\RunAgentRequest;
use App\Http\Requests\Api\V1\Agent\UpdateAgentRequest;
use App\Http\Responses\ApiResponse;
use erikwang2013\apidoc\annotation as Apidoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Apidoc\Title('Agent Admin')]
#[Apidoc\Group('Agent')]
#[Apidoc\Sort(100)]
class AgentController extends Controller
{
    use ResolvesApiActor;

    public function __construct(
        private readonly AgentAdminService $admin,
    ) {}

    #[
        Apidoc\Title('List Agents'),
        Apidoc\Desc('List agent definitions installed for the tenant with active/default prompt and schema versions. Requires admin:agent:read.'),
        Apidoc\Url('/api/v1/agents'),
        Apidoc\Method('GET'),
        Apidoc\Header(ref: 'bearerHeader'),
    ]
    public function index(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $items = $this->admin->list($user);

        return ApiResponse::success($request, [
            'items' => $items,
            'total' => count($items),
        ]);
    }

    #[
        Apidoc\Title('Update Agent Overrides'),
        Apidoc\Desc('Update per-tenant agent overrides: enabled, limits (null clears) and params (null/[] clears). Requires admin:agent:manage.'),
        Apidoc\Url('/api/v1/agents/{code}'),
        Apidoc\Method('PATCH'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Param(name: 'code', type: 'string', require: true, desc: 'Agent code', in: 'path'),
        Apidoc\Param(name: 'enabled', type: 'boolean', require: false, desc: 'Enable or disable the agent'),
        Apidoc\Param(name: 'limits', type: 'object', require: false, desc: 'max_tool_rounds, timeout_seconds, max_tokens, temperature; null clears'),
        Apidoc\Param(name: 'params', type: 'object', require: false, desc: 'Agent params object; null or {} clears'),
    ]
    public function update(UpdateAgentRequest $request, string $code): JsonResponse
    {
        $user = $this->authenticatedUser();
        $validated = $request->validated();
        $input = [];

        foreach (['enabled', 'limits', 'params'] as $field) {
            if (array_key_exists($field, $validated)) {
                $input[$field] = $validated[$field];
            }
        }

        return ApiResponse::success($request, $this->admin->update($user, $code, $input));
    }

    #[
        Apidoc\Title('Run Agent Manually'),
        Apidoc\Desc('Trigger an agent run synchronously with trigger_type=manual. Requires admin:agent:run.'),
        Apidoc\Url('/api/v1/agents/{code}/run'),
        Apidoc\Method('POST'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Param(name: 'code', type: 'string', require: true, desc: 'Agent code', in: 'path'),
        Apidoc\Param(name: 'context', type: 'object', require: false, desc: 'Optional trigger context object'),
        Apidoc\Param(name: 'idempotency_key', type: 'string', require: false, desc: 'Optional manual dedupe key'),
    ]
    public function run(RunAgentRequest $request, string $code): JsonResponse
    {
        $user = $this->authenticatedUser();
        $validated = $request->validated();
        $context = is_array($validated['context'] ?? null) ? $validated['context'] : [];
        $idempotencyKey = $validated['idempotency_key'] ?? null;

        if (is_string($idempotencyKey) && trim($idempotencyKey) !== '') {
            $context['idempotency_key'] = trim($idempotencyKey);
        }

        return ApiResponse::success($request, $this->admin->manualRun($user, $code, $context));
    }

    #[
        Apidoc\Title('Agent Versions'),
        Apidoc\Desc('List available prompt and schema versions plus the active and default versions. Requires admin:agent:read.'),
        Apidoc\Url('/api/v1/agents/{code}/versions'),
        Apidoc\Method('GET'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Param(name: 'code', type: 'string', require: true, desc: 'Agent code', in: 'path'),
    ]
    public function versions(Request $request, string $code): JsonResponse
    {
        $user = $this->authenticatedUser();

        return ApiResponse::success($request, $this->admin->versions($user, $code));
    }

    #[
        Apidoc\Title('Activate Agent Version'),
        Apidoc\Desc('Activate a prompt_version and/or schema_version stored in B14 agent.versions. Requires admin:agent:manage.'),
        Apidoc\Url('/api/v1/agents/{code}/versions/activate'),
        Apidoc\Method('POST'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Param(name: 'code', type: 'string', require: true, desc: 'Agent code', in: 'path'),
        Apidoc\Param(name: 'prompt_version', type: 'string', require: false, desc: 'Version key from available prompt_versions'),
        Apidoc\Param(name: 'schema_version', type: 'string', require: false, desc: 'Version key from available schema_versions'),
    ]
    public function activateVersion(ActivateAgentVersionRequest $request, string $code): JsonResponse
    {
        $user = $this->authenticatedUser();
        $validated = $request->validated();
        $promptVersion = $validated['prompt_version'] ?? null;
        $schemaVersion = $validated['schema_version'] ?? null;

        return ApiResponse::success($request, $this->admin->activate(
            $user,
            $code,
            is_string($promptVersion) && trim($promptVersion) !== '' ? trim($promptVersion) : null,
            is_string($schemaVersion) && trim($schemaVersion) !== '' ? trim($schemaVersion) : null,
        ));
    }

    #[
        Apidoc\Title('Rollback Agent Versions'),
        Apidoc\Desc('Roll back to the definition default prompt and schema versions. Requires admin:agent:manage.'),
        Apidoc\Url('/api/v1/agents/{code}/versions/rollback'),
        Apidoc\Method('POST'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Param(name: 'code', type: 'string', require: true, desc: 'Agent code', in: 'path'),
    ]
    public function rollbackVersion(Request $request, string $code): JsonResponse
    {
        $user = $this->authenticatedUser();

        return ApiResponse::success($request, $this->admin->rollback($user, $code));
    }
}
