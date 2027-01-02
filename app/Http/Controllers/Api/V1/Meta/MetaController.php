<?php

namespace App\Http\Controllers\Api\V1\Meta;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Domain\Calendar\WorkCalendarException;
use App\Domain\Calendar\WorkCalendarService;
use App\Domain\Config\DictionaryException;
use App\Domain\Config\DictionaryService;
use App\Domain\Form\FormException;
use App\Domain\Form\FormService;
use App\Domain\Pack\PackI18n;
use App\Domain\Query\QueryDsl;
use App\Domain\Query\QueryService;
use App\Domain\Query\RecordApiQuery;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordRuntime;
use App\Http\Controllers\Api\V1\Notification\Concerns\ResolvesApiActor;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequestId;
use App\Http\Responses\ApiResponse;
use App\Models\DictionaryItem;
use App\Models\PackInstalledDefinition;
use App\Models\PackRegistry;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\TenantPackBinding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class MetaController extends Controller
{
    use ResolvesApiActor;

    private const ENTITY_VERBS = ['read', 'create', 'update', 'delete', 'transition', 'export'];

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly RecordRuntime $runtime,
        private readonly RecordApiQuery $records,
        private readonly EntitySchemaLoader $schemas,
        private readonly FormService $forms,
        private readonly DictionaryService $dictionaries,
        private readonly WorkCalendarService $calendar,
        private readonly QueryService $query,
        private readonly OperationLogger $logger,
    ) {}

    public function manifest(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->requireTenant($request, $user);

        $bundle = $this->activeBundle($tenantId);
        $manifest = $bundle['manifest'];
        $definitions = $this->manifestEntities($manifest);

        $entities = [];
        $stateActions = [];
        foreach ($this->tenantEntityKeys($tenantId) as $key) {
            $verbs = $this->entityVerbs($user, $key);
            if (! in_array('read', $verbs, true)) {
                continue;
            }
            $label = $definitions[$key]['label'] ?? $definitions[$key]['name'] ?? $definitions[$key]['title'] ?? $key;
            $entities[] = [
                'key' => $key,
                'label' => is_string($label) && $label !== '' ? (string) PackI18n::t($label) : $key,
                'actions' => $verbs,
            ];
            if (in_array('transition', $verbs, true)) {
                foreach ($this->entityStateActions($tenantId, $key) as $action) {
                    $stateActions[] = $action;
                }
            }
        }

        $forms = [];
        $codes = PackInstalledDefinition::query()
            ->where('tenant_id', $tenantId)
            ->where('def_type', 'form')
            ->orderBy('code')
            ->pluck('code');
        foreach ($codes as $code) {
            if (! is_string($code) || $code === '') {
                continue;
            }
            try {
                $schema = $this->forms->schema($tenantId, $code, $user);
            } catch (RbacAccessDeniedException|FormException) {
                continue;
            }
            $actions = [];
            foreach ((array) ($schema['actions'] ?? []) as $action) {
                if (is_array($action) && is_string($action['code'] ?? null)) {
                    $actions[] = [
                        'code' => $action['code'],
                        'label' => is_string($action['label'] ?? null) ? $action['label'] : $action['code'],
                        'type' => is_string($action['type'] ?? null) ? $action['type'] : 'submit',
                    ];
                }
            }
            $forms[] = [
                'code' => (string) $schema['code'],
                'name' => is_string($schema['name'] ?? null) ? $schema['name'] : (string) $schema['code'],
                'entity' => is_string($schema['entity'] ?? null) ? $schema['entity'] : null,
                'mode' => is_string($schema['mode'] ?? null) ? $schema['mode'] : 'full',
                'actions' => $actions,
            ];
        }

        $dictionaryCodes = [];
        $rows = DictionaryItem::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'enabled')
            ->orderBy('dict_code')
            ->pluck('dict_code');
        foreach ($rows as $dictCode) {
            if (is_string($dictCode) && $dictCode !== '' && ! in_array($dictCode, $dictionaryCodes, true)) {
                $dictionaryCodes[] = $dictCode;
            }
        }

        $registry = $bundle['registry'];
        $pack = $registry === null ? null : [
            'pack_id' => (string) $registry->pack_id,
            'pack_version' => (string) $registry->version,
            'name' => (string) PackI18n::t($registry->name),
            'description' => is_string($manifest['description'] ?? null) ? (string) PackI18n::t($manifest['description']) : null,
        ];

        return ApiResponse::success($request, [
            'pack' => $pack,
            'main_object' => is_array($manifest['main_object'] ?? null) ? PackI18n::apply($manifest['main_object'], ['label', 'name']) : ($manifest['main_object'] ?? null),
            'entities' => $entities,
            'forms' => $forms,
            'dictionaries' => $dictionaryCodes,
            'actions' => $stateActions,
        ]);
    }

    public function form(Request $request, string $formCode): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->requireTenant($request, $user);
        $requestId = $this->requestId($request);

        if (preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/', $formCode) !== 1) {
            throw ValidationException::withMessages(['form_code' => ['Form code is invalid.']]);
        }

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
                    after: ['permission' => "form:{$formCode}:view", 'resource' => $formCode],
                    overrides: $overrides,
                );
            }

            throw $exception;
        }

        unset($schema['schema_name'], $schema['entity_table']);

        $initial = [];
        $fields = is_array($schema['fields'] ?? null) ? $schema['fields'] : [];
        foreach ($fields as $key => $field) {
            if (! is_string($key) || ! is_array($field)) {
                continue;
            }
            foreach (['default', 'initial', 'default_value'] as $source) {
                if (array_key_exists($source, $field)) {
                    $initial[$key] = $field[$source];

                    break;
                }
            }
        }

        $record = null;
        $rawId = $request->query('id', $request->query('record_id'));
        if ($rawId !== null && $rawId !== '') {
            if (! is_string($rawId) || ! ctype_digit($rawId) || (int) $rawId < 1) {
                throw ValidationException::withMessages(['id' => ['Record id must be a positive integer.']]);
            }
            $entity = is_string($schema['entity'] ?? null) ? $schema['entity'] : '';
            if ($entity === '') {
                throw new FormException('FORM_INVALID', 422, "Form [{$formCode}] has no valid entity.");
            }
            $context = ['user' => $user, 'authorize' => true];
            if ($requestId !== null) {
                $context['request_id'] = $requestId;
            }
            $found = $this->query->findOne($tenantId, $entity, (int) $rawId, $context);
            $visible = array_flip(array_keys($fields));
            $system = array_flip(['id', 'version', 'record_status', 'created_at', 'updated_at']);
            $record = [];
            foreach ($found['record'] as $key => $value) {
                if (isset($visible[$key]) || isset($system[$key])) {
                    $record[$key] = $value;
                }
            }
        }

        $schema['initial_values'] = $initial;
        $schema['record'] = $record;

        return ApiResponse::success($request, $schema);
    }

    public function entity(Request $request, string $entity): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->requireTenant($request, $user);

        $schema = $this->records->loadSchema($tenantId, $entity);
        $this->permissions->authorize($user, "entity:{$schema->entityKey}:read", $schema->entityKey, null, [
            'entity' => $schema->entityKey,
            'kind' => 'entity',
        ]);

        $allowed = QueryDsl::allowedColumns($schema);
        $visible = $this->records->visibleKeys($user, $schema);

        $fields = [];
        $listColumns = [];
        $filters = [];
        foreach ($schema->fields as $key => $definition) {
            if (! isset($visible[$key])) {
                continue;
            }
            $type = is_string($definition['type'] ?? null) ? $definition['type'] : 'string';
            $meta = [
                'key' => $key,
                'label' => $this->fieldLabel($definition, $key),
                'type' => $type,
                'required' => ($definition['required'] ?? false) === true,
                'readonly' => $type === 'computed' || ($definition['readonly'] ?? false) === true,
                'unique' => ($definition['unique'] ?? false) === true,
                'sensitive' => QueryDsl::isSensitive($definition),
            ];
            foreach (['dictionary', 'dictionary_code', 'values', 'ref', 'length', 'precision', 'scale'] as $optional) {
                if (array_key_exists($optional, $definition)) {
                    $meta[$optional] = $definition[$optional];
                }
            }
            $fields[] = $meta;
            $listColumns[] = $key;

            if (isset($allowed[$key]) && $type !== 'computed' && $type !== 'json') {
                $filter = ['field' => $key, 'type' => $type];
                if (is_string($definition['dictionary'] ?? null)) {
                    $filter['dictionary'] = $definition['dictionary'];
                }
                if (is_array($definition['values'] ?? null)) {
                    $filter['values'] = $definition['values'];
                }
                $filters[] = $filter;
            }
        }

        $actions = in_array('transition', $this->entityVerbs($user, $schema->entityKey), true)
            ? $this->entityStateActions($tenantId, $schema->entityKey)
            : [];

        $permissions = [];
        foreach (self::ENTITY_VERBS as $verb) {
            $permissions[$verb] = $this->permissions->can(
                $user,
                "entity:{$schema->entityKey}:{$verb}",
                $schema->entityKey,
                null,
                ['entity' => $schema->entityKey, 'kind' => 'entity'],
            );
        }

        return ApiResponse::success($request, [
            'entity' => $schema->entityKey,
            'label' => $this->entityLabel($tenantId, $schema->entityKey),
            'primary_key' => $schema->primaryKey,
            'fields' => $fields,
            'list_columns' => $listColumns,
            'filters' => $filters,
            'actions' => $actions,
            'permissions' => $permissions,
        ]);
    }

    public function dictionary(Request $request, string $dictCode): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->requireTenant($request, $user);

        if (preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/', $dictCode) !== 1) {
            throw ValidationException::withMessages(['dict_code' => ['Dictionary code is invalid.']]);
        }

        $includeDisabled = $request->boolean('include_disabled');

        try {
            $items = $this->dictionaries->listItems($tenantId, $dictCode, $includeDisabled);
        } catch (DictionaryException $exception) {
            return ApiResponse::error($request, $exception->errorCode, $exception->getMessage(), 422, [
                'dict_code' => [$exception->getMessage()],
            ]);
        }

        $payload = [];
        foreach ($items as $item) {
            $payload[] = [
                'code' => $item->item_code,
                'label' => PackI18n::t($item->item_label),
                'item_code' => $item->item_code,
                'item_label' => PackI18n::t($item->item_label),
                'sort' => (int) $item->sort,
                'status' => $item->status,
                'source' => $item->source,
                'referenced_count' => (int) $item->referenced_count,
            ];
        }

        return ApiResponse::success($request, [
            'dict_code' => $dictCode,
            'include_disabled' => $includeDisabled,
            'items' => $payload,
        ]);
    }

    public function workCalendar(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->requireTenant($request, $user);

        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'dept_id' => ['nullable', 'integer', 'min:1'],
            'equipment_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $from = (string) $validated['from'];
        $to = (string) $validated['to'];
        $deptId = isset($validated['dept_id']) ? (int) $validated['dept_id'] : null;
        $equipmentId = isset($validated['equipment_id']) ? (int) $validated['equipment_id'] : null;

        try {
            $hours = $this->calendar->availableHours($tenantId, $from, $to, $deptId, $equipmentId);
        } catch (WorkCalendarException $exception) {
            return ApiResponse::error($request, $exception->errorCode, $exception->getMessage(), $exception->httpStatus, $exception->errors);
        } catch (InvalidArgumentException $exception) {
            return ApiResponse::error($request, 'VALIDATION_FAILED', $exception->getMessage(), 422, [
                'from' => [$exception->getMessage()],
            ]);
        }

        $tenant = SysTenant::query()->find($tenantId);
        $timezone = $tenant instanceof SysTenant && $tenant->timezone !== ''
            ? $tenant->timezone
            : WorkCalendarService::FALLBACK_TIMEZONE;

        return ApiResponse::success($request, [
            'from' => $from,
            'to' => $to,
            'dept_id' => $deptId,
            'equipment_id' => $equipmentId,
            'available_hours' => $hours,
            'timezone' => $timezone,
        ]);
    }

    private function requireTenant(Request $request, SysUser $user): int
    {
        $tenantId = $this->tenantId($request, $user);

        if ($tenantId <= 0 || $tenantId !== (int) $user->tenant_id) {
            throw new RbacAccessDeniedException('tenant_mismatch');
        }

        return $tenantId;
    }

    private function requestId(Request $request): ?string
    {
        $requestId = $request->attributes->get(RequestId::ATTRIBUTE) ?? Context::get(RequestId::ATTRIBUTE);

        return is_string($requestId) && $requestId !== '' ? $requestId : null;
    }

    /**
     * @return list<string>
     */
    private function tenantEntityKeys(int $tenantId): array
    {
        return $this->schemas->entityKeys($tenantId);
    }

    /**
     * @return array{registry: PackRegistry|null, manifest: array<string, mixed>}
     */
    private function activeBundle(int $tenantId): array
    {
        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->where('binding_status', 'active')
            ->orderByDesc('id')
            ->first();

        if (! $binding instanceof TenantPackBinding) {
            return ['registry' => null, 'manifest' => []];
        }

        $registry = PackRegistry::query()
            ->where('pack_id', $binding->pack_id)
            ->where('version', $binding->pack_version)
            ->first();

        $manifest = $registry instanceof PackRegistry ? $registry->manifest : [];

        return ['registry' => $registry instanceof PackRegistry ? $registry : null, 'manifest' => $manifest];
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, array<string, mixed>>
     */
    private function manifestEntities(array $manifest): array
    {
        $entities = $manifest['files']['entities']['entities'] ?? $manifest['entities'] ?? [];
        $map = [];
        if (is_array($entities)) {
            foreach ($entities as $entity) {
                if (is_array($entity) && is_string($entity['key'] ?? null) && $entity['key'] !== '') {
                    $map[$entity['key']] = $entity;
                }
            }
        }

        return $map;
    }

    /**
     * @return list<string>
     */
    private function entityVerbs(SysUser $user, string $entityKey): array
    {
        $verbs = [];
        foreach (self::ENTITY_VERBS as $verb) {
            if ($this->permissions->can($user, "entity:{$entityKey}:{$verb}", $entityKey, null, [
                'entity' => $entityKey,
                'kind' => 'entity',
            ])) {
                $verbs[] = $verb;
            }
        }

        return $verbs;
    }

    /**
     * @return list<array{entity: string, code: string, from: list<string>, to: string, requires_approval: bool}>
     */
    private function entityStateActions(int $tenantId, string $entityKey): array
    {
        $definition = $this->runtime->stateDefinition($tenantId, $entityKey);
        if ($definition === null) {
            return [];
        }
        $actions = [];
        foreach ($definition['transitions'] as $transition) {
            $actions[] = [
                'entity' => $entityKey,
                'code' => $transition['code'],
                'from' => $transition['from'],
                'to' => $transition['to'],
                'requires_approval' => $transition['requires_approval'],
            ];
        }

        return $actions;
    }

    private function entityLabel(int $tenantId, string $entityKey): string
    {
        $bundle = $this->activeBundle($tenantId);
        $definitions = $this->manifestEntities($bundle['manifest']);
        $definition = $definitions[$entityKey] ?? null;
        if (is_array($definition)) {
            $label = $this->fieldLabel($definition, $entityKey);

            return $label;
        }

        return $entityKey;
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function fieldLabel(array $definition, string $fallback): string
    {
        foreach (['label', 'title', 'name'] as $key) {
            if (is_string($definition[$key] ?? null) && trim($definition[$key]) !== '') {
                return (string) PackI18n::t($definition[$key]);
            }
        }

        return $fallback;
    }
}
