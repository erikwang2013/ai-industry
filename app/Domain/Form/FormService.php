<?php

namespace App\Domain\Form;

use App\Domain\Meta\FormSchema;
use App\Models\SysUser;

/**
 * Entry point for dynamic forms: runtime schema, server-side validation and
 * action orchestration. Business-table writes are delegated to an injected
 * ActionHandler (P2-BE-13 RecordService).
 */
class FormService
{
    private ?ActionHandler $actionHandler = null;

    public function __construct(
        private readonly FormSchema $schemas,
        private readonly FormValidator $validator,
        private readonly ActionRegistry $actions,
    ) {}

    public function setActionHandler(?ActionHandler $handler): void
    {
        $this->actionHandler = $handler;
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(int $tenantId, string $formCode, ?SysUser $user = null): array
    {
        return $this->schemas->load($tenantId, $formCode, $user);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $existingRecord
     */
    public function validate(SysUser $user, string $formCode, array $input, ?array $existingRecord = null): FormValidationResult
    {
        $tenantId = (int) $user->tenant_id;

        if ($tenantId <= 0) {
            throw new FormException('TENANT_NOT_FOUND', 404, 'User has no tenant.');
        }

        $schema = $this->schemas->load($tenantId, $formCode, $user);

        return $this->validator->validate($tenantId, $schema, $input, $existingRecord);
    }

    /**
     * Authorize the action, validate the input, then delegate execution.
     *
     * @param  array<string, mixed>  $input
     * @return array{form_code: string, action: array<string, mixed>, data: array<string, mixed>, idempotency_key: string|null, result: array<string, mixed>}
     */
    public function submit(
        SysUser $user,
        string $formCode,
        array $input,
        ?string $idempotencyKey = null,
        string $actionCode = 'submit',
    ): array {
        $action = $this->actions->authorizeAction($user, $formCode, $actionCode);
        $result = $this->validate($user, $formCode, $input);
        $result->throwIfFails();

        if ($this->actionHandler === null) {
            throw new FormException('ACTION_HANDLER_MISSING', 500, "No action handler is bound for form [{$formCode}] action [{$actionCode}].");
        }

        $handlerResult = $this->actionHandler->handle($user, $formCode, $action, $result->data(), $idempotencyKey);

        return [
            'form_code' => $formCode,
            'action' => $action,
            'data' => $result->data(),
            'idempotency_key' => $idempotencyKey,
            'result' => $handlerResult,
        ];
    }
}
