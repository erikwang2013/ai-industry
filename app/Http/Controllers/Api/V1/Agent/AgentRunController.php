<?php

namespace App\Http\Controllers\Api\V1\Agent;

use App\Domain\Agent\AgentAdminService;
use App\Domain\Agent\QaService;
use App\Http\Controllers\Api\V1\Notification\Concerns\ResolvesApiActor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Agent\AgentFeedbackRequest;
use App\Http\Requests\Api\V1\Agent\ListAgentRunsRequest;
use App\Http\Responses\ApiResponse;
use erikwang2013\apidoc\annotation as Apidoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Apidoc\Title('Agent Run Records')]
#[Apidoc\Group('Agent')]
#[Apidoc\Sort(100)]
class AgentRunController extends Controller
{
    use ResolvesApiActor;

    public function __construct(
        private readonly AgentAdminService $admin,
        private readonly QaService $qa,
    ) {}

    #[
        Apidoc\Title('List Agent Runs'),
        Apidoc\Desc('List B13 agent runs for the tenant with filters agent/agent_code, status, trigger/trigger_type, feedback_type and date range. Requires admin:agent:read.'),
        Apidoc\Url('/api/v1/agent-runs'),
        Apidoc\Method('GET'),
        Apidoc\Header(ref: 'bearerHeader'),
    ]
    public function index(ListAgentRunsRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser();

        return ApiResponse::success($request, $this->admin->runs($user, $request->validated()));
    }

    #[
        Apidoc\Title('Show Agent Run'),
        Apidoc\Desc('Show one B13 agent run including masked input summary and output JSON. Requires admin:agent:read.'),
        Apidoc\Url('/api/v1/agent-runs/{id}'),
        Apidoc\Method('GET'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Param(name: 'id', type: 'int', require: true, desc: 'Agent run id', in: 'path'),
    ]
    public function show(Request $request, int $id): JsonResponse
    {
        $user = $this->authenticatedUser();

        return ApiResponse::success($request, $this->admin->show($user, $id));
    }

    #[
        Apidoc\Title('Agent Run Feedback'),
        Apidoc\Desc('Record accept/reject/correct feedback on an agent run (owner or agent admin).'),
        Apidoc\Url('/api/v1/agent-runs/{id}/feedback'),
        Apidoc\Method('POST'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Param(name: 'id', type: 'int', require: true, desc: 'Agent run id', in: 'path'),
        Apidoc\Param(name: 'feedback_type', type: 'string', require: true, desc: 'accept | reject | correct'),
        Apidoc\Param(name: 'note', type: 'string', require: false, desc: 'Optional note (max 500 chars)'),
    ]
    public function feedback(AgentFeedbackRequest $request, int $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $validated = $request->validated();
        $note = $validated['note'] ?? null;
        $run = $this->qa->feedback(
            $user,
            $id,
            (string) $validated['feedback_type'],
            is_string($note) ? $note : null,
        );

        return ApiResponse::success($request, [
            'agent_run_id' => (int) $run->id,
            'feedback_type' => $run->feedback_type,
            'feedback_note' => $run->feedback_note,
        ]);
    }
}
