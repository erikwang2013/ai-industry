<?php

namespace App\Http\Controllers\Api\V1\Entity;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Domain\Flow\InvalidTransitionException;
use App\Domain\Query\RecordApiQuery;
use App\Domain\Query\RelationSummaryResolver;
use App\Domain\Record\RecordException;
use App\Domain\Record\RecordService;
use App\Http\Controllers\Api\V1\Notification\Concerns\ResolvesApiActor;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\SysUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EntityController extends Controller
{
    use ResolvesApiActor;

    public function __construct(
        private readonly RecordApiQuery $records,
        private readonly RelationSummaryResolver $relations,
        private readonly RecordService $service,
        private readonly PermissionService $permissions,
    ) {}

    public function index(Request $request, string $entity): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->requireTenant($request, $user);

        $result = $this->records->paginate($user, $tenantId, $entity, $request->query());

        return ApiResponse::success($request, [
            'items' => $result['items'],
            'total' => $result['total'],
            'page' => $result['page'],
            'page_size' => $result['page_size'],
        ]);
    }

    public function show(Request $request, string $entity, int $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->requireTenant($request, $user);

        $result = $this->records->detail($user, $tenantId, $entity, $id);
        $record = $result['record'];
        $version = is_numeric($record['version'] ?? null) ? (int) $record['version'] : 0;
        $summary = $this->relations->resolve($user, $result['schema'], $record);

        return ApiResponse::success($request, [
            'entity' => $result['schema']->entityKey,
            'record' => $record,
            'version' => $version,
            'allowed_actions' => $result['allowed_actions'],
            'relations' => $summary,
        ]);
    }

    public function store(Request $request, string $entity): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->requireTenant($request, $user);

        $body = $this->objectBody($request);
        $data = $this->extractData($body, ['data', 'version', 'idempotency_key']);
        $result = $this->service->create($user, $entity, $data, $this->idempotencyKey($request));

        return ApiResponse::success($request, $this->recordPayload($user, $tenantId, $entity, $result), 201);
    }

    public function update(Request $request, string $entity, int $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->requireTenant($request, $user);

        $body = $this->objectBody($request);
        $version = $this->requiredVersion($body);
        $data = $this->extractData($body, ['data', 'version', 'idempotency_key']);

        try {
            $result = $this->service->update($user, $entity, $id, $data, $version, $this->idempotencyKey($request));
        } catch (RecordException $exception) {
            $conflict = $this->conflictResponse($request, $tenantId, $entity, $id, $data, $exception);
            if ($conflict !== null) {
                return $conflict;
            }

            throw $exception;
        }

        return ApiResponse::success($request, $this->recordPayload($user, $tenantId, $entity, $result));
    }

    public function action(Request $request, string $entity, int $id, string $action): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->requireTenant($request, $user);

        $body = $this->objectBody($request);
        $expectedVersion = $this->optionalVersion($body);
        $approvalId = $this->approvalId($body);
        $payload = $this->extractData($body, ['data', 'version', 'idempotency_key', 'action', 'approval_id']);

        try {
            $result = $this->service->action(
                $user,
                $entity,
                $id,
                $action,
                $payload,
                $expectedVersion,
                $this->idempotencyKey($request),
                $approvalId === null ? [] : ['approval_id' => $approvalId],
            );
        } catch (InvalidTransitionException $exception) {
            $errors = $exception->context();
            if ($exception->currentVersion !== null) {
                $errors['current_version'] = [(string) $exception->currentVersion];
                $errors['version'] = [(string) $exception->currentVersion];
            }

            return ApiResponse::error($request, 'INVALID_TRANSITION', $exception->getMessage(), 409, $errors);
        } catch (RecordException $exception) {
            $conflict = $this->conflictResponse($request, $tenantId, $entity, $id, $payload, $exception);
            if ($conflict !== null) {
                return $conflict;
            }

            throw $exception;
        }

        $payloadData = $this->recordPayload($user, $tenantId, $entity, $result);
        if (array_key_exists('result', $result)) {
            $payloadData['result'] = $result['result'];
        }

        return ApiResponse::success($request, $payloadData);
    }

    public function destroy(Request $request, string $entity, int $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->requireTenant($request, $user);

        if (filter_var($request->input('confirm'), FILTER_VALIDATE_BOOLEAN) !== true) {
            throw ValidationException::withMessages(['confirm' => [__('Secondary confirmation is required (confirm=true).')]]);
        }

        $body = $this->objectBody($request);
        $reasonRaw = $body['reason'] ?? null;
        $reason = is_string($reasonRaw) && trim($reasonRaw) !== '' ? trim($reasonRaw) : 'Removed via API';
        $expectedVersion = $this->optionalVersion($body);
        $hardParam = $body['hard'] ?? $body['force'] ?? null;
        $isSuper = $this->permissions->can($user, 'admin:data:destroy', 'data');
        $hard = $hardParam === null ? $isSuper : filter_var($hardParam, FILTER_VALIDATE_BOOLEAN) === true;
        $schema = $this->records->loadSchema($tenantId, $entity);

        if ($hard) {
            $result = $this->service->forceDelete($user, $entity, $id, $reason, $expectedVersion, $this->idempotencyKey($request));
            $mode = 'hard';
        } else {
            $statusRaw = $body['record_status'] ?? 'cancelled';
            $result = $this->service->softDelete(
                $user,
                $entity,
                $id,
                $reason,
                $expectedVersion,
                $this->idempotencyKey($request),
                is_string($statusRaw) ? $statusRaw : 'cancelled',
            );
            $mode = 'soft';
        }

        return ApiResponse::success($request, [
            'deleted' => true,
            'mode' => $mode,
            'entity' => $entity,
            'id' => $id,
            'record' => $this->records->maskRecord($user, $schema, $result['record']),
        ]);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function recordPayload(SysUser $user, int $tenantId, string $entity, array $result): array
    {
        $schema = $this->records->loadSchema($tenantId, $entity);
        $raw = is_array($result['record'] ?? null) ? $result['record'] : [];
        $actions = is_array($result['allowed_actions'] ?? null) ? $result['allowed_actions'] : [];

        return [
            'record' => $this->records->maskRecord($user, $schema, $raw),
            'allowed_actions' => $this->records->filterActions($user, $schema, $actions),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function conflictResponse(
        Request $request,
        int $tenantId,
        string $entity,
        int $id,
        array $data,
        RecordException $exception,
    ): ?JsonResponse {
        if ($exception->errorCode !== 'CONFLICT' || $exception->currentVersion === null) {
            return null;
        }
        // Only lists differing field names, never echoes hidden values.
        $diff = $this->diffFields($tenantId, $entity, $id, $data);
        $errors = $exception->errors;
        $errors['current_version'] = [(string) $exception->currentVersion];
        $errors['version'] = [(string) $exception->currentVersion];
        $errors['diff'] = $diff;

        return ApiResponse::error($request, 'CONFLICT', $exception->getMessage(), 409, $errors);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function diffFields(int $tenantId, string $entity, int $id, array $data): array
    {
        try {
            $schema = $this->records->loadSchema($tenantId, $entity);
        } catch (RecordException) {
            return [];
        }
        $row = DB::table($schema->qualifiedTable())
            ->where('tenant_id', $tenantId)
            ->where($schema->primaryKey, $id)
            ->first();
        if ($row === null) {
            return [];
        }
        /** @var array<string, mixed> $raw */
        $raw = (array) $row;
        $current = $schema->normalizeRow($raw);

        $diff = [];
        foreach ($data as $field => $value) {
            if ($schema->field($field) === null || ! $schema->hasColumn($field)) {
                continue;
            }
            if ($this->valuesDiffer($current[$field] ?? null, $value)) {
                $diff[] = $field;
            }
        }

        return $diff;
    }

    private function valuesDiffer(mixed $left, mixed $right): bool
    {
        if (is_array($left) || is_array($right)) {
            return json_encode($left) !== json_encode($right);
        }
        if ($left === null || $right === null) {
            return $left !== $right;
        }
        if (is_bool($left) || is_bool($right)) {
            return (bool) $left !== (bool) $right;
        }
        if (is_numeric($left) && is_numeric($right)) {
            return (float) $left !== (float) $right;
        }

        return (string) $left !== (string) $right;
    }

    /**
     * @return array<string, mixed>
     */
    private function objectBody(Request $request): array
    {
        $body = $request->all();
        if ($body !== [] && array_is_list($body)) {
            throw ValidationException::withMessages(['body' => ['Request body must be a JSON object.']]);
        }

        return $body;
    }

    /**
     * Accept either a flat body or {"data": {...}, ...meta} when every other
     * key is reserved metadata.
     *
     * @param  array<string, mixed>  $body
     * @param  list<string>  $reserved
     * @return array<string, mixed>
     */
    private function extractData(array $body, array $reserved): array
    {
        if (array_key_exists('data', $body) && is_array($body['data']) && $body['data'] !== [] && array_is_list($body['data'])) {
            throw ValidationException::withMessages(['data' => ['data must be an object of field values.']]);
        }

        $extra = array_diff(array_keys($body), $reserved);
        if (array_key_exists('data', $body) && is_array($body['data']) && $extra === []) {
            /** @var array<string, mixed> $data */
            $data = $body['data'];

            return $data;
        }

        foreach ($reserved as $key) {
            if ($key !== 'data') {
                unset($body[$key]);
            }
        }
        unset($body['data']);

        /** @var array<string, mixed> $data */
        $data = $body;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function requiredVersion(array $body): int
    {
        if (! array_key_exists('version', $body)) {
            throw ValidationException::withMessages(['version' => ['version is required.']]);
        }
        $version = $this->parseVersion($body['version']);
        if ($version === null) {
            throw ValidationException::withMessages(['version' => ['version must be a positive integer.']]);
        }

        return $version;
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
     * @param  array<string, mixed>  $body
     */
    private function optionalVersion(array $body): ?int
    {
        if (! array_key_exists('version', $body) || $body['version'] === null) {
            return null;
        }
        $version = $this->parseVersion($body['version']);
        if ($version === null) {
            throw ValidationException::withMessages(['version' => ['version must be a positive integer.']]);
        }

        return $version;
    }

    private function parseVersion(mixed $raw): ?int
    {
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }
        if (is_string($raw) && ctype_digit($raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        return null;
    }

    private function idempotencyKey(Request $request): ?string
    {
        $raw = $request->header('Idempotency-Key');
        if (! is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);

        return $trimmed === '' ? null : $trimmed;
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
