<?php

namespace App\Filament\Pages;

use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Domain\Flow\InvalidTransitionException;
use App\Domain\Flow\StateDefinitionLoader;
use App\Domain\Form\ActionRegistry;
use App\Domain\Form\FormException;
use App\Domain\Form\FormService;
use App\Domain\Query\QueryException;
use App\Domain\Query\QueryService;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordException;
use App\Domain\Record\RecordRuntime;
use App\Domain\Record\RecordService;
use App\Domain\Record\RecordValidationException;
use App\Domain\Record\WriteContext;
use App\Filament\Support\AdminPage;
use App\Filament\Support\EntityCatalog;
use App\Filament\Support\EntityFormAttachments;
use App\Filament\Support\EntityFormSchema;
use App\Filament\Support\HasOperationLogDrawer;
use App\Models\SysUser;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\WithFileUploads;
use Throwable;

/**
 * Dynamic form/action renderer backed by FormSchema + FormService validation,
 * ActionRegistry authorization and RecordService writes (idempotency key and
 * optimistic version included). Attachment files are stored through
 * AttachmentService after the business record exists.
 */
class EntityForm extends AdminPage
{
    use HasOperationLogDrawer;
    use WithFileUploads;

    protected string $view = 'filament.pages.entity-form';

    protected static ?string $slug = 'entities/form';

    public function getTitle(): string|Htmlable
    {
        return __('Business Form');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Business Form');
    }

    protected static bool $shouldRegisterNavigation = false;

    #[Url]
    public string $entity = '';

    #[Url]
    public int $recordId = 0;

    public string $formCode = '';

    /** @var array<string, mixed> */
    public array $data = [];

    /** @var array<string, list<string>> */
    public array $fieldErrors = [];

    /** @var array<string, array<string, mixed>> */
    public array $schemaFields = [];

    /** @var list<array{key: string, title: string, fields: list<string>}> */
    public array $sections = [];

    /** @var list<array{code: string, label: string, type: string}> */
    public array $formActions = [];

    /** @var list<string> */
    public array $transitions = [];

    /** @var array<string, mixed> */
    public array $existingRecord = [];

    /** @var array<string, list<array<string, mixed>>> */
    public array $attachments = [];

    /** @var array<string, mixed> */
    public array $uploads = [];

    public string $idempotencyKey = '';

    public ?int $version = null;

    public string $modalAction = '';

    public string $modalPayload = '{}';

    public ?string $modalError = null;

    public function mount(): void
    {
        if ($this->entity === '') {
            $this->entity = (string) request()->query('entity', '');
        }

        if ($this->recordId <= 0) {
            $this->recordId = (int) request()->query('recordId', 0);
        }

        $user = $this->user();
        $tenantId = $this->ctx()->tenantId();
        $catalog = app(EntityCatalog::class);
        $keys = $catalog->readableKeys($user, $tenantId);

        if ($this->entity === '') {
            abort(404);
        }

        if (! in_array($this->entity, $keys, true)) {
            abort(403, __('No permission to access this entity'));
        }

        $formService = app(FormService::class);
        $schema = null;
        $denied = false;
        $lastError = null;

        foreach ($catalog->formCodes($tenantId, $this->entity) as $code) {
            try {
                $schema = $formService->schema($tenantId, $code, $user);
                $this->formCode = $code;

                break;
            } catch (RbacAccessDeniedException) {
                $denied = true;
            } catch (FormException $exception) {
                $lastError = $exception->getMessage();
            }
        }

        if ($schema === null) {
            if ($denied) {
                abort(403, __('No permission to access this form'));
            }

            abort(404, $lastError ?? __('No available form is configured for this entity'));
        }

        if ($this->recordId > 0) {
            try {
                $result = app(QueryService::class)->findOne($tenantId, $this->entity, $this->recordId, [
                    'user' => $user,
                    'authorize' => true,
                ]);
                $this->existingRecord = $result['record'];
                $this->version = isset($result['record']['version']) ? (int) $result['record']['version'] : null;
            } catch (QueryException $exception) {
                abort($exception->httpStatus >= 400 ? $exception->httpStatus : 400, $exception->getMessage());
            } catch (RecordException $exception) {
                abort(404, $exception->getMessage());
            }
        }

        $this->applySchema($schema, $tenantId);
        $this->initData();
        $this->idempotencyKey = (string) Str::uuid();
        $this->refreshAllowedActions();
        $this->loadAttachments();
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function applySchema(array $schema, int $tenantId): void
    {
        $built = app(EntityFormSchema::class)->build($schema, $tenantId);
        $this->schemaFields = $built['schemaFields'];
        $this->sections = $built['sections'];
        $this->formActions = $built['actions'];
    }

    private function initData(): void
    {
        $this->data = app(EntityFormSchema::class)->initialData($this->schemaFields, $this->existingRecord);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'visibleFields' => $this->visibleFields(),
            'isEdit' => $this->recordId > 0,
            'actions' => $this->formActions,
            'stateActions' => $this->transitions,
        ];
    }

    /**
     * @return array<string, bool>
     */
    private function visibleFields(): array
    {
        return app(EntityFormSchema::class)->visibleFields($this->schemaFields, $this->existingRecord, $this->data);
    }

    public function submitForm(string $actionCode = 'submit'): void
    {
        $this->clearMessages();
        $this->fieldErrors = [];
        $action = $this->findFormAction($actionCode);

        if ($action === null) {
            $this->mapErrors(['__form' => [__('Not allowed to perform this action or the action does not exist.')]]);

            return;
        }

        $user = $this->user();

        try {
            app(ActionRegistry::class)->authorizeAction($user, $this->formCode, $actionCode);
        } catch (RbacAccessDeniedException) {
            $this->mapErrors(['__form' => [__('No permission to perform this action.')]]);

            return;
        } catch (FormException $exception) {
            $this->mapErrors(['__form' => [$exception->getMessage()]]);

            return;
        }

        $collected = $this->collectInput();

        foreach ($collected['errors'] as $field => $messages) {
            $this->fieldErrors[$field] = array_merge($this->fieldErrors[$field] ?? [], $messages);
        }

        if ($collected['errors'] !== []) {
            $this->errorMessage = __('Please fix the form errors.');

            return;
        }

        $input = $collected['input'];

        try {
            $result = app(FormService::class)->validate(
                $user,
                $this->formCode,
                $input,
                $this->recordId > 0 ? $this->existingRecord : null,
            );
        } catch (RbacAccessDeniedException) {
            $this->mapErrors(['__form' => [__('No permission to access this form.')]]);

            return;
        } catch (FormException $exception) {
            $this->mapErrors(['__form' => [$exception->getMessage()]]);

            return;
        }

        if ($result->fails()) {
            $this->mapErrors($result->errors());

            return;
        }

        $clean = $result->data();

        if (in_array($action['type'], ['custom', 'transition'], true)) {
            $this->modalAction = $actionCode;
            $this->modalPayload = (string) json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return;
        }

        $this->persistRecord($user, $clean);
    }

    /**
     * @param  array<string, mixed>  $clean
     */
    private function persistRecord(SysUser $user, array $clean): void
    {
        try {
            $service = app(RecordService::class);

            if ($this->recordId > 0) {
                if ($this->version === null) {
                    $this->mapErrors(['__form' => [__('Missing record version; cannot save.')]]);

                    return;
                }

                $result = $service->update($user, $this->entity, $this->recordId, $clean, $this->version, $this->idempotencyKey);
            } else {
                $result = $service->create($user, $this->entity, $clean, $this->idempotencyKey);
                $this->recordId = (int) ($result['record']['id'] ?? 0);
            }

            $this->applyRecordResult($result['record'], $result['allowed_actions']);
            $attachmentErrors = $this->storeStagedAttachments($user);
            $this->loadAttachments();
            $this->idempotencyKey = (string) Str::uuid();
            $this->notify(__('Saved successfully'));

            if ($attachmentErrors !== []) {
                $this->fieldErrors = $attachmentErrors;
                $this->fail(__('Record saved, but some attachments failed to upload.'));
            }
        } catch (RecordValidationException $exception) {
            $this->mapErrors($exception->errors);
        } catch (RbacAccessDeniedException) {
            $this->mapErrors(['__form' => [__('No permission to perform this action.')]]);
        } catch (RecordException $exception) {
            $this->mapErrors(['__form' => [$exception->getMessage()]]);
        } catch (FormException|InvalidTransitionException $exception) {
            $this->mapErrors(['__form' => [$exception->getMessage()]]);
        }
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  list<string>  $allowedActions
     */
    private function applyRecordResult(array $record, array $allowedActions): void
    {
        if ($record !== []) {
            $this->existingRecord = $record;
            $this->version = isset($record['version']) ? (int) $record['version'] : $this->version;
        }

        $this->transitions = array_values(array_filter($allowedActions, 'is_string'));
        $this->initData();
        $this->loadAttachments();
    }

    public function openActionModal(string $code): void
    {
        $this->clearMessages();
        $this->fieldErrors = [];
        $this->modalError = null;
        $this->modalAction = $code;
        $this->modalPayload = '{}';
    }

    public function closeActionModal(): void
    {
        $this->modalAction = '';
        $this->modalPayload = '{}';
        $this->modalError = null;
    }

    public function confirmAction(): void
    {
        $this->fieldErrors = [];
        $this->modalError = null;
        $code = $this->modalAction;

        if ($code === '' || $this->recordId <= 0) {
            $this->modalError = __('Please save the record before performing an action.');

            return;
        }

        $user = $this->user();
        $payload = json_decode($this->modalPayload !== '' ? $this->modalPayload : '{}', true);

        if (! is_array($payload)) {
            $this->modalError = __('Action parameters must be a JSON object.');

            return;
        }

        $approvalId = null;

        if (array_key_exists('approval_id', $payload)) {
            $rawApprovalId = $payload['approval_id'];
            unset($payload['approval_id']);

            if (is_int($rawApprovalId) && $rawApprovalId > 0) {
                $approvalId = $rawApprovalId;
            } elseif (is_string($rawApprovalId) && ctype_digit($rawApprovalId) && (int) $rawApprovalId > 0) {
                $approvalId = (int) $rawApprovalId;
            } else {
                $this->modalError = __('approval_id must be a positive integer.');

                return;
            }
        }

        try {
            if ($this->findFormAction($code) !== null) {
                app(ActionRegistry::class)->authorizeAction($user, $this->formCode, $code);
            }

            $result = app(RecordService::class)->action(
                $user,
                $this->entity,
                $this->recordId,
                $code,
                $payload,
                $this->version,
                $this->idempotencyKey,
                $approvalId === null ? [] : ['approval_id' => $approvalId],
            );

            $this->applyRecordResult($result['record'] ?? [], $result['allowed_actions'] ?? []);
            $this->idempotencyKey = (string) Str::uuid();
            $this->closeActionModal();
            $this->notify(__('Action executed'));
        } catch (RbacAccessDeniedException) {
            $this->modalError = __('No permission to perform this action.');
            $this->mapErrors(['__form' => [__('No permission to perform this action.')]]);
        } catch (InvalidTransitionException $exception) {
            $this->modalError = $exception->getMessage();
            $this->mapErrors(['__form' => [$exception->getMessage()]]);
        } catch (RecordValidationException $exception) {
            $this->modalError = __('Action parameter validation failed.');
            $this->mapErrors($exception->errors);
        } catch (RecordException $exception) {
            $this->modalError = $exception->getMessage();
            $this->mapErrors(['__form' => [$exception->getMessage()]]);
        } catch (FormException $exception) {
            $this->modalError = $exception->getMessage();
        }
    }

    /**
     * Human label for a state transition: form action label, then target state label, then code.
     */
    public function transitionLabel(string $code): string
    {
        foreach ($this->formActions as $action) {
            if ($action['code'] === $code && $action['label'] !== '') {
                return $action['label'];
            }
        }

        try {
            $definition = app(StateDefinitionLoader::class)->load($this->currentTenantId(), $this->entity);
            $target = null;

            foreach ($definition['transitions'] as $transition) {
                if ($transition['code'] === $code) {
                    $target = $transition['to'];
                    break;
                }
            }

            if ($target !== null) {
                $state = $definition['states'][$target] ?? null;

                if ($state !== null && is_string($state['label'] ?? null) && $state['label'] !== '') {
                    return $state['label'];
                }
            }
        } catch (Throwable) {
            // Fall back to the action/code label below.
        }

        $label = EntityFormSchema::actionLabel($code);

        return $label === $code ? str_replace('_', ' ', $code) : $label;
    }

    private function refreshAllowedActions(): void
    {
        $this->transitions = [];

        if ($this->recordId <= 0 || $this->existingRecord === []) {
            return;
        }

        $user = $this->user();
        $tenantId = $this->currentTenantId();

        if (! app(EntityCatalog::class)->can($user, $this->entity, 'transition')) {
            return;
        }

        try {
            $schema = app(EntitySchemaLoader::class)->load($tenantId, $this->entity);
            $allowed = app(RecordRuntime::class)->allowedActions(
                WriteContext::fromUser($user, $tenantId),
                $schema,
                $this->existingRecord,
            );
            $this->transitions = array_values(array_filter($allowed, 'is_string'));
        } catch (Throwable) {
            $this->transitions = [];
        }
    }

    /**
     * @return array{input: array<string, mixed>, errors: array<string, list<string>>}
     */
    private function collectInput(): array
    {
        return app(EntityFormSchema::class)->collectInput($this->schemaFields, $this->data);
    }

    /**
     * @return array<string, list<string>>
     */
    private function storeStagedAttachments(SysUser $user): array
    {
        if ($this->recordId <= 0) {
            return [];
        }

        $result = app(EntityFormAttachments::class)->storeStaged(
            $user,
            $this->entity,
            $this->recordId,
            $this->schemaFields,
            $this->uploads,
            $this->currentTenantId(),
        );
        $this->uploads = $result['remaining'];

        return $result['errors'];
    }

    private function loadAttachments(): void
    {
        $this->attachments = $this->recordId > 0
            ? app(EntityFormAttachments::class)->load($this->currentTenantId(), $this->entity, $this->recordId, $this->user())
            : [];
    }

    /**
     * @return array{code: string, label: string, type: string}|null
     */
    private function findFormAction(string $code): ?array
    {
        foreach ($this->formActions as $action) {
            if ($action['code'] === $code) {
                return $action;
            }
        }

        return null;
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function mapErrors(array $errors): void
    {
        $mapped = app(EntityFormSchema::class)->mapErrors($errors, $this->schemaFields);

        foreach ($mapped['fieldErrors'] as $field => $messages) {
            $this->fieldErrors[$field] = array_merge($this->fieldErrors[$field] ?? [], $messages);
        }

        if ($this->fieldErrors !== []) {
            $this->errorMessage = $mapped['firstError'] ?? __('Please fix the form errors.');
        }
    }
}
