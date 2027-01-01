<?php

namespace App\Http\Controllers\Api\V1\Form;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Domain\Flow\InvalidTransitionException;
use App\Domain\Flow\StateDefinitionLoader;
use App\Domain\Flow\StateDefinitionNotFoundException;
use App\Domain\Form\ActionRegistry;
use App\Domain\Form\FormService;
use App\Domain\Query\RecordApiQuery;
use App\Domain\Record\RecordException;
use App\Domain\Record\RecordIdempotency;
use App\Domain\Record\RecordService;
use App\Http\Controllers\Api\V1\Notification\Concerns\ResolvesApiActor;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequestId;
use App\Http\Responses\ApiResponse;
use App\Models\SysUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Form submit endpoint: create/update/business-action is decided by the form
 * action descriptor (submit/draft/action/custom) and executed through
 * RecordService so state machine, optimistic locking, idempotency and B12
 * audit stay identical to direct entity APIs.
 */
class FormController extends Controller
{
    use ResolvesApiActor;

    private const META_KEYS = ['data', 'action', 'action_code', 'id', 'record_id', 'version', 'idempotency_key', 'approval_id'];

    public function __construct(
        private readonly FormService $forms,
        private readonly ActionRegistry $actions,
        private readonly RecordService $records,
        private readonly RecordIdempotency $idempotency,
        private readonly RecordApiQuery $queries,
        private readonly PermissionService $permissions,
        private readonly OperationLogger $logger,
        private readonly StateDefinitionLoader $stateDefinitions,
    ) {}

    public function submit(Request $request, string $formCode): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->requireTenant($request, $user);
        $requestId = $this->requestId($request);

        if (preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/', $formCode) !== 1) {
            throw ValidationException::withMessages(['form_code' => ['Form code is invalid.']]);
        }

        $body = $request->all();
        if ($body !== [] && array_is_list($body)) {
            throw ValidationException::withMessages(['body' => ['Request body must be a JSON object.']]);
        }

        $input = $this->extractInput($body);
        $actionCode = $this->actionCode($body);
        $recordId = $this->recordId($body);
        $version = $this->optionalVersion($body);
        $idempotencyKey = $this->idempotencyKey($request, $body);
        $approvalId = $this->approvalId($body);

        try {
            $schema = $this->forms->schema($tenantId, $formCode, $user);
        } catch (RbacAccessDeniedException $exception) {
            if ($exception->reason === 'form_role_denied') {
                $overrides = [
                    'tenant_id' => $tenantId,
                    'actor_type' => 'human',
                    'actor_id' => (int) $user->id,
                ];
                if ($requestId !== null) {
                    $overrides['request_id'] = $requestId;
                }
                $this->logger->denied(
                    action: 'access',
                    objectType: 'form',
                    reason: 'form_role_denied',
                    objectId: $formCode,
                    after: ['permission' => "form:{$formCode}:{$actionCode}", 'resource' => $formCode],
                    overrides: $overrides,
                );
            }

            throw $exception;
        }

        $descriptor = $this->actions->authorizeAction($user, $formCode, $actionCode);
        $type = is_string($descriptor['type'] ?? null) ? $descriptor['type'] : 'submit';
        $entity = is_string($schema['entity'] ?? null) ? $schema['entity'] : '';
        if ($entity === '') {
            throw new RecordException('ENTITY_INVALID', 422, "Form [{$formCode}] has no valid entity.");
        }

        if ($type === 'draft') {
            $validation = $this->forms->validate($user, $formCode, $input);
            $validation->throwIfFails();

            return ApiResponse::success($request, [
                'form_code' => $formCode,
                'action' => $actionCode,
                'draft_mode' => 'client',
                'saved' => false,
                'data' => $validation->data(),
                'record' => null,
                'allowed_actions' => [],
                'next_actions' => [],
                'idempotency_key' => $idempotencyKey,
            ]);
        }

        $isAction = in_array($type, ['action', 'custom'], true);
        $stateDefinition = $this->stateDefinition($tenantId, $entity);
        $isTransitionForm = $stateDefinition !== null && in_array($type, ['approve', 'reject'], true);

        try {
            if ($recordId !== null) {
                $result = $this->updateOrAct($user, $tenantId, $formCode, $entity, $recordId, $actionCode, $type, $stateDefinition, $input, $version, $idempotencyKey, $approvalId);
            } elseif ($isAction || $isTransitionForm) {
                throw ValidationException::withMessages(['id' => ['Record id is required for this action.']]);
            } else {
                $validation = $this->forms->validate($user, $formCode, $input);
                $result = null;
                if ($validation->fails() && $idempotencyKey !== null) {
                    $result = $this->idempotency->replay(
                        (int) $user->tenant_id,
                        'record.create',
                        $idempotencyKey,
                        RecordIdempotency::hash([
                            'operation' => 'record.create',
                            'entity' => $entity,
                            'data' => $validation->data(),
                        ]),
                    );
                }
                if ($result === null) {
                    $validation->throwIfFails();
                    $result = $this->records->create($user, $entity, $validation->data(), $idempotencyKey);
                }
            }
        } catch (InvalidTransitionException $exception) {
            $errors = $exception->context();
            if ($exception->currentVersion !== null) {
                $errors['current_version'] = [(string) $exception->currentVersion];
                $errors['version'] = [(string) $exception->currentVersion];
            }

            return ApiResponse::error($request, 'INVALID_TRANSITION', $exception->getMessage(), 409, $errors);
        } catch (RecordException $exception) {
            if ($exception->errorCode === 'CONFLICT' && $exception->currentVersion !== null) {
                $errors = $exception->errors;
                $errors['current_version'] = [(string) $exception->currentVersion];
                $errors['version'] = [(string) $exception->currentVersion];

                return ApiResponse::error($request, 'CONFLICT', $exception->getMessage(), 409, $errors);
            }

            throw $exception;
        }

        $data = [
            'form_code' => $formCode,
            'action' => $actionCode,
            ...$this->maskedPayload($user, $tenantId, $entity, $result, $actionCode),
            'idempotency_key' => $idempotencyKey,
        ];
        if (array_key_exists('result', $result)) {
            $data['result'] = $result['result'];
        }

        return ApiResponse::success($request, $data);
    }

    /**
     * @param  array<string, mixed>|null  $stateDefinition
     * @param  array<string, mixed>  $input
     * @return array{record: array<string, mixed>, allowed_actions: list<string>, result?: mixed}
     */
    private function updateOrAct(
        SysUser $user,
        int $tenantId,
        string $formCode,
        string $entity,
        int $recordId,
        string $actionCode,
        string $actionType,
        ?array $stateDefinition,
        array $input,
        ?int $version,
        ?string $idempotencyKey,
        ?int $approvalId = null,
    ): array {
        $schema = $this->queries->loadSchema($tenantId, $entity);
        $row = DB::table($schema->qualifiedTable())
            ->where('tenant_id', $tenantId)
            ->where($schema->primaryKey, $recordId)
            ->where('record_status', 'active')
            ->first();
        if ($row === null) {
            throw new RecordException('NOT_FOUND', 404, "Record [{$recordId}] was not found for entity [{$entity}].");
        }
        /** @var array<string, mixed> $rawRow */
        $rawRow = (array) $row;
        $existing = $schema->normalizeRow($rawRow);

        $this->permissions->authorize($user, "entity:{$entity}:update", $entity, $existing, [
            'entity' => $entity,
            'kind' => 'entity',
        ]);

        $validation = $this->forms->validate($user, $formCode, $input, $existing);
        $validation->throwIfFails();
        $clean = $validation->data();
        $expectedVersion = $version ?? (int) ($existing['version'] ?? 0);
        $context = $approvalId === null ? [] : ['approval_id' => $approvalId];

        if ($stateDefinition !== null && in_array($actionType, ['approve', 'reject'], true)) {
            // Approval-type form actions on a stateful entity are state
            // transitions: never a direct status write (guards and approval
            // evidence are enforced by the state machine).
            $statusField = $stateDefinition['status_field'];
            $transition = $this->resolveFormTransition($stateDefinition, $formCode, $statusField, $clean, $existing, $actionCode);
            unset($clean[$statusField]);

            return $this->records->action($user, $entity, $recordId, $transition, $clean, $expectedVersion, $idempotencyKey, $context);
        }

        if (in_array($actionType, ['action', 'custom'], true)) {
            return $this->records->action($user, $entity, $recordId, $actionCode, $clean, $expectedVersion, $idempotencyKey, $context);
        }

        return $this->records->update($user, $entity, $recordId, $clean, max(1, $expectedVersion), $idempotencyKey);
    }

    /**
     * Resolve the state transition a status-driven approve/reject form action
     * targets: the submitted status picks the transition whose target matches
     * and whose from states include the current status (form-triggered
     * transitions win when several match).
     *
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $clean
     * @param  array<string, mixed>  $existing
     */
    private function resolveFormTransition(
        array $definition,
        string $formCode,
        string $statusField,
        array $clean,
        array $existing,
        string $actionCode,
    ): string {
        $target = $clean[$statusField] ?? null;

        if (! is_string($target) || $target === '') {
            throw ValidationException::withMessages([$statusField => ['A target status is required for this form action.']]);
        }

        $current = is_string($existing[$statusField] ?? null) ? $existing[$statusField] : null;
        $trigger = 'form:'.$formCode;
        $candidates = [];

        foreach ($definition['transitions'] as $transition) {
            if ($transition['to'] !== $target) {
                continue;
            }

            $from = $transition['from'];

            if ($current !== null && ! in_array($current, $from, true) && ! in_array('*', $from, true)) {
                continue;
            }

            $raw = $transition['raw'];
            $formBound = is_array($raw) && ($raw['trigger'] ?? null) === $trigger;
            $candidates[] = ['code' => $transition['code'], 'form' => $formBound];
        }

        $formBound = array_values(array_filter($candidates, static fn (array $candidate): bool => $candidate['form']));

        if ($formBound !== []) {
            if (count($formBound) === 1) {
                return $formBound[0]['code'];
            }

            throw ValidationException::withMessages([$statusField => ["Form [{$formCode}] action [{$actionCode}] is ambiguous for status [{$target}]."]]);
        }

        if (count($candidates) === 1) {
            return $candidates[0]['code'];
        }

        if ($candidates === []) {
            throw ValidationException::withMessages([$statusField => ["No state transition to [{$target}] is available for form [{$formCode}]."]]);
        }

        throw ValidationException::withMessages([$statusField => ["Form [{$formCode}] action [{$actionCode}] is ambiguous for status [{$target}]."]]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function stateDefinition(int $tenantId, string $entity): ?array
    {
        try {
            return $this->stateDefinitions->load($tenantId, $entity);
        } catch (StateDefinitionNotFoundException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function approvalId(array $body): ?int
    {
        if (! array_key_exists('approval_id', $body) || $body['approval_id'] === null) {
            return null;
        }

        $raw = $body['approval_id'];

        if (is_int($raw) && $raw > 0) {
            return $raw;
        }

        if (is_string($raw) && ctype_digit($raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        throw ValidationException::withMessages(['approval_id' => ['approval_id must be a positive integer.']]);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array{record: array<string, mixed>, allowed_actions: list<string>, next_actions: list<string>}
     */
    private function maskedPayload(SysUser $user, int $tenantId, string $entity, array $result, string $actionCode): array
    {
        $schema = $this->queries->loadSchema($tenantId, $entity);
        $raw = is_array($result['record'] ?? null) ? $result['record'] : [];
        $actions = is_array($result['allowed_actions'] ?? null) ? $result['allowed_actions'] : [];
        $filtered = $this->queries->filterActions($user, $schema, $actions);

        return [
            'record' => $this->queries->maskRecord($user, $schema, $raw),
            'allowed_actions' => $filtered,
            'next_actions' => array_values(array_diff($filtered, [$actionCode])),
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function extractInput(array $body): array
    {
        if (array_key_exists('data', $body)) {
            $data = $body['data'];
            if (! is_array($data)) {
                throw ValidationException::withMessages(['data' => ['data must be an object of field values.']]);
            }
            if ($data !== [] && array_is_list($data)) {
                throw ValidationException::withMessages(['data' => ['data must be an object of field values.']]);
            }
            $extra = array_diff(array_keys($body), self::META_KEYS);
            if ($extra === []) {
                /** @var array<string, mixed> $data */
                return $data;
            }
        }

        foreach (self::META_KEYS as $key) {
            unset($body[$key]);
        }

        /** @var array<string, mixed> $body */
        return $body;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function actionCode(array $body): string
    {
        $raw = $body['action'] ?? $body['action_code'] ?? 'submit';
        if (! is_string($raw) || preg_match('/^[a-z][a-z0-9_]{0,62}$/', $raw) !== 1) {
            throw ValidationException::withMessages(['action' => ['Action code is invalid.']]);
        }

        return $raw;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function recordId(array $body): ?int
    {
        $raw = $body['id'] ?? $body['record_id'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }
        if (is_string($raw) && ctype_digit($raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        throw ValidationException::withMessages(['id' => ['Record id must be a positive integer.']]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function optionalVersion(array $body): ?int
    {
        if (! array_key_exists('version', $body) || $body['version'] === null) {
            return null;
        }
        $raw = $body['version'];
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }
        if (is_string($raw) && ctype_digit($raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        throw ValidationException::withMessages(['version' => ['version must be a positive integer.']]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function idempotencyKey(Request $request, array $body): ?string
    {
        $header = $request->header('Idempotency-Key');
        $raw = is_string($header) && trim($header) !== '' ? $header : ($body['idempotency_key'] ?? null);
        if (! is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);

        return $trimmed === '' ? null : $trimmed;
    }

    private function requestId(Request $request): ?string
    {
        $requestId = $request->attributes->get(RequestId::ATTRIBUTE) ?? Context::get(RequestId::ATTRIBUTE);

        return is_string($requestId) && $requestId !== '' ? $requestId : null;
    }

    private function requireTenant(Request $request, SysUser $user): int
    {
        $tenantId = $this->tenantId($request, $user);
        if ($tenantId <= 0 || $tenantId !== (int) $user->tenant_id) {
            throw new RbacAccessDeniedException('tenant_mismatch');
        }

        return $tenantId;
    }
}
