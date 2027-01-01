<?php

namespace App\Http\Controllers\Api\V1\Agent;

use App\Domain\Agent\QaService;
use App\Http\Controllers\Api\V1\Notification\Concerns\ResolvesApiActor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Agent\AskQaRequest;
use App\Http\Requests\Api\V1\Agent\QaFeedbackRequest;
use App\Http\Responses\ApiResponse;
use erikwang2013\apidoc\annotation as Apidoc;
use Illuminate\Http\JsonResponse;

#[Apidoc\Title('AI QA')]
#[Apidoc\Group('Agent')]
#[Apidoc\Sort(100)]
class QaController extends Controller
{
    use ResolvesApiActor;

    public function __construct(
        private readonly QaService $qa,
    ) {}

    #[
        Apidoc\Title('Ask AI QA'),
        Apidoc\Desc('Ask a read-only question answered by the tenant QA agent with validated citations. Requires an executive role or a role listed in the agent qa_roles.'),
        Apidoc\Url('/api/v1/qa/ask'),
        Apidoc\Method('POST'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Param(name: 'question', type: 'string', require: true, desc: 'Question (1..2000 chars)'),
        Apidoc\Param(name: 'conversation_id', type: 'string', require: false, desc: 'Optional conversation identifier'),
        Apidoc\Returned(name: 'answer', type: 'string', require: true, desc: 'Plain-text answer or "No relevant records" refusal'),
        Apidoc\Returned(name: 'citations', type: 'array', require: true, desc: 'Validated citations: entity, id, code, label, route'),
        Apidoc\Returned(name: 'agent_run_id', type: 'int', require: true, desc: 'B13 agent run id'),
        Apidoc\Returned(name: 'conversation_id', type: 'string', require: false, desc: 'Echoed conversation id'),
    ]
    public function ask(AskQaRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $validated = $request->validated();
        $conversationId = $validated['conversation_id'] ?? null;

        $result = $this->qa->ask(
            $user,
            (string) $validated['question'],
            is_string($conversationId) && trim($conversationId) !== '' ? $conversationId : null,
        );

        return ApiResponse::success($request, $result);
    }

    #[
        Apidoc\Title('AI QA Feedback'),
        Apidoc\Desc('Record accept/reject/correct feedback on an AI QA run.'),
        Apidoc\Url('/api/v1/qa/feedback'),
        Apidoc\Method('POST'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Param(name: 'agent_run_id', type: 'int', require: true, desc: 'B13 agent run id'),
        Apidoc\Param(name: 'feedback_type', type: 'string', require: true, desc: 'accept | reject | correct'),
        Apidoc\Param(name: 'note', type: 'string', require: false, desc: 'Optional note (max 500 chars)'),
        Apidoc\Returned(name: 'agent_run_id', type: 'int', require: true, desc: 'Updated agent run id'),
        Apidoc\Returned(name: 'feedback_type', type: 'string', require: true, desc: 'Stored feedback type'),
        Apidoc\Returned(name: 'feedback_note', type: 'string', require: false, desc: 'Stored feedback note'),
    ]
    public function feedback(QaFeedbackRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $validated = $request->validated();
        $note = $validated['note'] ?? null;
        $run = $this->qa->feedback(
            $user,
            (int) $validated['agent_run_id'],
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
