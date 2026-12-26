<?php

namespace App\Http\Controllers\Api\V1\Notification;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Notification\NotificationException;
use App\Domain\Notification\NotificationSupport;
use App\Http\Controllers\Api\V1\Notification\Concerns\ResolvesApiActor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Notification\ListNotificationsRequest;
use App\Http\Responses\ApiResponse;
use App\Models\NotificationOutbox;
use erikwang2013\apidoc\annotation as Apidoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

#[Apidoc\Title('Notification Message Center')]
#[Apidoc\Group('Notifications')]
class NotificationController extends Controller
{
    use ResolvesApiActor;

    public function __construct(
        private readonly PermissionService $permissions,
    ) {}

    public function index(ListNotificationsRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'notification.read', 'notification');
        $tenantId = $this->tenantId($request, $user);

        $validated = $request->validated();
        $perPage = max(1, min(100, (int) ($validated['per_page'] ?? 20)));
        $page = max(1, (int) ($validated['page'] ?? 1));
        $unread = $validated['unread'] ?? null;

        $query = NotificationOutbox::query()
            ->where('tenant_id', $tenantId)
            ->where('channel', 'inapp')
            ->where('recipient_type', 'user')
            ->where('recipient_id', $user->id)
            ->whereIn('status', ['delivered', 'sent']);

        if ($unread !== null && NotificationSupport::toBool($unread)) {
            $query->whereNull('read_at');
        }

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        $items = [];

        foreach ($rows as $row) {
            $payload = $row->payload;
            $items[] = [
                'id' => (int) $row->id,
                'rule_id' => $row->rule_id,
                'template_code' => $row->template_code,
                'title' => is_string($payload['title'] ?? null) ? $payload['title'] : '',
                'body' => is_string($payload['body'] ?? null) ? $payload['body'] : '',
                'object_ref' => $payload['object_ref'] ?? null,
                'object_type' => is_string($payload['object_type'] ?? null) ? $payload['object_type'] : null,
                'object_id' => is_string($payload['object_id'] ?? null) ? $payload['object_id'] : null,
                'url' => is_string($payload['url'] ?? null) ? $payload['url'] : null,
                'status' => $row->status,
                'read_at' => $row->read_at?->toIso8601String(),
                'delivered_at' => $row->delivered_at?->toIso8601String(),
                'created_at' => $row->created_at->toIso8601String(),
            ];
        }

        return ApiResponse::success($request, [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'page_size' => $perPage,
            'last_page' => $total === 0 ? 1 : (int) ceil($total / $perPage),
        ]);
    }

    public function markRead(Request $request, int $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'notification.read', 'notification');
        $tenantId = $this->tenantId($request, $user);

        $row = NotificationOutbox::query()->whereKey($id)->first();

        if (! $row instanceof NotificationOutbox
            || (int) $row->tenant_id !== $tenantId
            || $row->channel !== 'inapp'
            || $row->recipient_type !== 'user'
            || ! in_array($row->status, ['delivered', 'sent'], true)) {
            throw new NotificationException('NOT_FOUND', 'Notification not found.', 404);
        }

        if ((int) $row->recipient_id !== (int) $user->id) {
            throw new NotificationException('FORBIDDEN', 'You cannot modify this notification.', 403);
        }

        if ($row->read_at === null) {
            $row->read_at = Carbon::now();
            $row->save();
        }

        return ApiResponse::success($request, [
            'id' => (int) $row->id,
            'read_at' => $row->read_at->toIso8601String(),
        ]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'notification.read', 'notification');
        $tenantId = $this->tenantId($request, $user);

        $updated = NotificationOutbox::query()
            ->where('tenant_id', $tenantId)
            ->where('channel', 'inapp')
            ->where('recipient_type', 'user')
            ->where('recipient_id', $user->id)
            ->whereIn('status', ['delivered', 'sent'])
            ->whereNull('read_at')
            ->update(['read_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

        return ApiResponse::success($request, ['updated' => $updated]);
    }
}
