<?php

namespace App\Http\Controllers\Api\V1\Notification;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Notification\PreferenceService;
use App\Http\Controllers\Api\V1\Notification\Concerns\ResolvesApiActor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Notification\UpdateNotificationPreferencesRequest;
use App\Http\Responses\ApiResponse;
use erikwang2013\apidoc\annotation as Apidoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Apidoc\Title('My Notification Preferences')]
#[Apidoc\Group('Notifications')]
class NotificationPreferenceController extends Controller
{
    use ResolvesApiActor;

    public function __construct(
        private readonly PreferenceService $preferences,
        private readonly PermissionService $permissions,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'notification.read', 'notification');
        $tenantId = $this->tenantId($request, $user);

        return ApiResponse::success($request, [
            'preferences' => $this->preferences->list($tenantId, (int) $user->id),
        ]);
    }

    public function update(UpdateNotificationPreferencesRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'notification.read', 'notification');
        $tenantId = $this->tenantId($request, $user);

        /** @var array<string, mixed> $input */
        $input = $request->validated();

        if (isset($input['preferences']) && is_array($input['preferences'])) {
            /** @var list<array<string, mixed>> $items */
            $items = array_values($input['preferences']);
        } else {
            unset($input['preferences']);
            $items = [$input];
        }

        $preferences = $this->preferences->update($tenantId, (int) $user->id, $items, (int) $user->id);

        return ApiResponse::success($request, ['preferences' => $preferences]);
    }
}
