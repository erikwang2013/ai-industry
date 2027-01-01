<?php

namespace App\Http\Controllers\Api\V1\Approval;

use App\Domain\Approval\ApprovalQueryService;
use App\Domain\Approval\ApprovalService;
use App\Domain\Attachment\AttachmentPolicy;
use App\Domain\Auth\Rbac\FieldMasker;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Domain\Query\QueryDsl;
use App\Domain\Query\QueryException;
use App\Domain\Query\QueryService;
use App\Domain\Query\RecordApiQuery;
use App\Domain\Record\EntitySchema;
use App\Domain\Record\RecordException;
use App\Http\Controllers\Api\V1\Notification\Concerns\ResolvesApiActor;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequestId;
use App\Http\Responses\ApiResponse;
use App\Models\Attachment;
use App\Models\OperationLog;
use App\Models\SysUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;

/**
 * Approval center API: inbox/outbox/detail plus approve/reject/transfer/
 * withdraw. Workflow rules, self-approval guard, B11 history and B12 audit
 * live in ApprovalService/ApprovalQueryService; this controller adds API
 * permissions, pagination and read-side enrichment with masking/scope.
 */
class ApprovalController extends Controller
{
    use ResolvesApiActor;

    private const MAX_SCAN = 500;

    private const HISTORY_ACTIONS = ['record.create', 'record.update', 'record.action', 'record.delete', 'transition'];

    public function __construct(
        private readonly ApprovalService $service,
        private readonly ApprovalQueryService $query,
        private readonly PermissionService $permissions,
        private readonly QueryService $records,
        private readonly RecordApiQuery $apiQuery,
        private readonly FieldMasker $masker,
        private readonly AttachmentPolicy $attachmentPolicy,
    ) {}

    public function inbox(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->requireTenant($request, $user);
        $this->permissions->authorize($user, 'approval.read', 'approval');

        [$page, $pageSize] = $this->pagination($request);
        $items = $this->query->inbox($user, $this->listFilters($request));

        return ApiResponse::success($request, [
            'items' => $this->pageSlice($items, $page, $pageSize),
            'total' => count($items),
            'page' => $page,
            'page_size' => $pageSize,
        ]);
    }

    public function outbox(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->requireTenant($request, $user);
        $this->permissions->authorize($user, 'approval.read', 'approval');

        [$page, $pageSize] = $this->pagination($request);
        $result = $this->query->outbox($user, $this->listFilters($request));
        $submitted = $result['submitted'];

        return ApiResponse::success($request, [
            'items' => $this->pageSlice($submitted, $page, $pageSize),
            'total' => count($submitted),
            'page' => $page,
            'page_size' => $pageSize,
            'processed' => $result['processed'],
        ]);
    }

    public function show(Request $request, string $businessType, int $businessId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->requireTenant($request, $user);
        $this->permissions->authorize($user, 'approval.read', 'approval');

        $detail = $this->query->detail($user, $businessType, $businessId);
        $summary = $this->businessSummary($user, $tenantId, $businessType, $businessId, $request);

        return ApiResponse::success($request, [
            'subject' => $detail['subject'],
            'business_summary' => $summary,
            'before_after' => $this->beforeAfter($user, $tenantId, $businessType, $businessId),
            'attachments' => $this->attachments($user, $tenantId, $businessType, $businessId),
            'ai_summary' => $this->aiSummary($summary),
            'history' => $detail['history'],
            'available_actions' => $detail['available_actions'],
            'allow_transfer' => $detail['allow_transfer'],
            'allow_withdraw' => $detail['allow_withdraw'],
        ]);
    }

    /**
     * Request an approval for a state transition that declares
     * requires_approval. The approval is bound to the transition code and its
     * cleaned payload; granting it applies the transition atomically.
     */
    public function request(Request $request, string $businessType, int $businessId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->requireTenant($request, $user);

        if (! QueryDsl::isIdentifier($businessType)) {
            throw ValidationException::withMessages(['business_type' => ['business_type is invalid.']]);
        }

        $this->permissions->authorize($user, "entity:{$businessType}:transition", $businessType);

        $body = $this->objectBody($request);
        $validated = $request->validate([
            'action' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,62}$/'],
            'payload' => ['nullable', 'array'],
            'context' => ['nullable', 'array'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'request_id' => ['nullable', 'string'],
            'idempotency_key' => ['nullable', 'string'],
        ]);

        $payload = is_array($validated['payload'] ?? null) ? $validated['payload'] : [];
        $context = is_array($validated['context'] ?? null) ? $validated['context'] : [];

        $result = $this->service->submit(
            $user,
            $businessType,
            $businessId,
            $context,
            $this->comment($validated),
            (string) $validated['action'],
            $payload,
        );

        return ApiResponse::success($request, $result);
    }

    public function approve(Request $request, string $businessType, int $businessId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->requireTenant($request, $user);
        $this->permissions->authorize($user, 'approval.approve', 'approval');

        $body = $this->objectBody($request);
        $validated = $request->validate([
            'comment' => ['nullable', 'string', 'max:2000'],
            'request_id' => ['nullable', 'string'],
            'idempotency_key' => ['nullable', 'string'],
        ]);

        $result = $this->service->approve(
            $user,
            $businessType,
            $businessId,
            $this->comment($validated),
            $this->actionRequestId($request, $body),
        );

        return ApiResponse::success($request, $result);
    }

    public function reject(Request $request, string $businessType, int $businessId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->requireTenant($request, $user);
        $this->permissions->authorize($user, 'approval.approve', 'approval');

        $body = $this->objectBody($request);
        $validated = $request->validate([
            'comment' => ['required', 'string', 'max:2000'],
            'request_id' => ['nullable', 'string'],
            'idempotency_key' => ['nullable', 'string'],
        ]);

        $result = $this->service->reject(
            $user,
            $businessType,
            $businessId,
            $this->comment($validated),
            $this->actionRequestId($request, $body),
        );

        return ApiResponse::success($request, $result);
    }

    public function transfer(Request $request, string $businessType, int $businessId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->requireTenant($request, $user);
        $this->permissions->authorize($user, 'approval.approve', 'approval');

        $body = $this->objectBody($request);
        $validated = $request->validate([
            'transfer_to_user_id' => ['required', 'integer', 'min:1'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'request_id' => ['nullable', 'string'],
            'idempotency_key' => ['nullable', 'string'],
        ]);

        $result = $this->service->transfer(
            $user,
            $businessType,
            $businessId,
            (int) $validated['transfer_to_user_id'],
            $this->comment($validated),
            $this->actionRequestId($request, $body),
        );

        return ApiResponse::success($request, $result);
    }

    public function withdraw(Request $request, string $businessType, int $businessId): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->requireTenant($request, $user);

        $body = $this->objectBody($request);
        $validated = $request->validate([
            'comment' => ['nullable', 'string', 'max:2000'],
            'request_id' => ['nullable', 'string'],
            'idempotency_key' => ['nullable', 'string'],
        ]);

        $result = $this->service->withdraw(
            $user,
            $businessType,
            $businessId,
            $this->comment($validated),
            $this->actionRequestId($request, $body),
        );

        return ApiResponse::success($request, $result);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function pageSlice(array $items, int $page, int $pageSize): array
    {
        return array_slice($items, ($page - 1) * $pageSize, $pageSize);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function pagination(Request $request): array
    {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'page_size' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ]);

        $page = (int) ($validated['page'] ?? 1);
        $rawSize = $validated['page_size'] ?? $validated['per_page'] ?? 20;
        $pageSize = max(1, min(100, (int) $rawSize));

        return [max(1, $page), $pageSize];
    }

    /**
     * @return array{business_type?: string, status?: string, limit: int}
     */
    private function listFilters(Request $request): array
    {
        $validated = $request->validate([
            'business_type' => ['nullable', 'string', 'regex:/^[a-z][a-z0-9_]{0,63}$/'],
            'status' => ['nullable', 'string', 'max:32'],
        ]);

        $filters = ['limit' => self::MAX_SCAN];
        if (isset($validated['business_type']) && $validated['business_type'] !== '') {
            $filters['business_type'] = (string) $validated['business_type'];
        }
        if (isset($validated['status']) && $validated['status'] !== '') {
            $filters['status'] = (string) $validated['status'];
        }

        return $filters;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function businessSummary(
        SysUser $user,
        int $tenantId,
        string $businessType,
        int $businessId,
        Request $request,
    ): ?array {
        if (! QueryDsl::isIdentifier($businessType)) {
            return null;
        }
        $context = ['user' => $user, 'authorize' => false];
        $requestId = $this->requestId($request);
        if ($requestId !== null) {
            $context['request_id'] = $requestId;
        }

        try {
            $result = $this->records->findOne($tenantId, $businessType, $businessId, $context);

            return $result['record'];
        } catch (QueryException|RecordException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>|null  $summary
     */
    private function aiSummary(?array $summary): ?string
    {
        $value = $summary['ai_summary'] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * Latest successful write audit row for the business record, masked with
     * the same field rules as record reads.
     *
     * @return array<string, mixed>|null
     */
    private function beforeAfter(SysUser $user, int $tenantId, string $businessType, int $businessId): ?array
    {
        $log = OperationLog::query()
            ->where('tenant_id', $tenantId)
            ->where('object_type', $businessType)
            ->where('object_id', (string) $businessId)
            ->whereIn('action', self::HISTORY_ACTIONS)
            ->where('result', 'success')
            ->orderByDesc('id')
            ->first();

        if (! $log instanceof OperationLog) {
            return null;
        }

        $schema = $this->schemaOrNull($tenantId, $businessType);

        if ($schema === null) {
            // Without an entity schema field masking cannot be applied; fail
            // closed instead of exposing raw audit values.
            $before = null;
            $after = null;
        } else {
            $rules = array_values($schema->fields);
            $before = is_array($log->before_json) ? $this->masker->mask($user, $schema->entityKey, $log->before_json, $rules) : null;
            $after = is_array($log->after_json) ? $this->masker->mask($user, $schema->entityKey, $log->after_json, $rules) : null;
        }

        return [
            'action' => $log->action,
            'actor_type' => $log->actor_type,
            'actor_id' => $log->actor_id === null ? null : (int) $log->actor_id,
            'request_id' => $log->request_id,
            'created_at' => $log->created_at->toIso8601String(),
            'before' => $before,
            'after' => $after,
        ];
    }

    private function schemaOrNull(int $tenantId, string $entityKey): ?EntitySchema
    {
        if (! QueryDsl::isIdentifier($entityKey)) {
            return null;
        }

        try {
            return $this->apiQuery->loadSchema($tenantId, $entityKey);
        } catch (RecordException) {
            return null;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function attachments(SysUser $user, int $tenantId, string $businessType, int $businessId): array
    {
        $rows = Attachment::query()
            ->where('tenant_id', $tenantId)
            ->where('business_type', $businessType)
            ->where('business_id', $businessId)
            ->where('status', 'active')
            ->orderBy('id')
            ->limit(100)
            ->get();

        $items = [];
        $tenantDenied = $this->attachmentPolicy->readDeniedReason($user, $tenantId) !== null;

        foreach ($rows as $row) {
            $id = (int) $row->id;
            $required = $this->attachmentPolicy->downloadPermissionFor((string) $row->sensitivity_level);
            $allowed = ! $tenantDenied
                && ($required === null || $this->permissions->can($user, $required, 'attachment'));

            if (! $allowed) {
                // Metadata of sensitive attachments the viewer may not download
                // is withheld; approval participants still see internal ones.
                $items[] = ['attachment_id' => $id, 'restricted' => true];

                continue;
            }

            $items[] = [
                'attachment_id' => $id,
                'field_code' => $row->field_code,
                'filename' => $row->filename,
                'mime' => $row->mime,
                'size_bytes' => (int) $row->size_bytes,
                'sensitivity_level' => $row->sensitivity_level,
                'download_url' => '/api/v1/attachments/'.$id.'/download',
            ];
        }

        return $items;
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
     * @param  array<string, mixed>  $validated
     */
    private function comment(array $validated): ?string
    {
        return isset($validated['comment']) && is_string($validated['comment']) ? $validated['comment'] : null;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function actionRequestId(Request $request, array $body): ?string
    {
        $header = $request->header('Idempotency-Key');
        if (is_string($header) && trim($header) !== '') {
            return trim($header);
        }

        foreach (['request_id', 'idempotency_key'] as $key) {
            if (! array_key_exists($key, $body) || $body[$key] === null) {
                continue;
            }
            if (! is_string($body[$key])) {
                throw ValidationException::withMessages([$key => ["{$key} must be a string."]]);
            }
            $trimmed = trim($body[$key]);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return null;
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
