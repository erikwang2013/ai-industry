<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Calendar\WorkCalendarException;
use App\Domain\Calendar\WorkCalendarService;
use App\Http\Responses\ApiResponse;
use App\Models\WorkCalendar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WorkCalendarAdminController extends AdminController
{
    public function __construct(
        private readonly WorkCalendarService $calendar,
        PermissionService $permissions,
    ) {
        parent::__construct($permissions);
    }

    public function index(Request $request): JsonResponse
    {
        [, $tenantId] = $this->authorizeTenant($request, 'admin:config:read', 'work_calendar');

        $input = $request->validate([
            'from' => ['sometimes', 'nullable', 'string', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'string', 'date_format:Y-m-d'],
            'dept_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'equipment_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        try {
            $rows = $this->calendar->listEntries(
                $tenantId,
                $this->nullableString($input['from'] ?? null),
                $this->nullableString($input['to'] ?? null),
                $this->nullableInt($input['dept_id'] ?? null),
                $this->nullableInt($input['equipment_id'] ?? null),
            );
        } catch (WorkCalendarException $exception) {
            return $this->error($request, $exception);
        }

        return ApiResponse::success($request, [
            'items' => array_map(fn (WorkCalendar $row): array => $this->present($row), $rows),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        [, $tenantId] = $this->authorizeTenant($request, 'admin:config:write', 'work_calendar');

        try {
            if ($request->exists('items')) {
                $input = $request->validate([
                    'items' => ['required', 'array', 'min:1', 'max:200'],
                    'items.*.date' => ['required', 'string', 'date_format:Y-m-d'],
                    'items.*.is_workday' => ['required', 'boolean'],
                    'items.*.shift_code' => ['required', 'string', 'max:16'],
                    'items.*.start_time' => ['sometimes', 'nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
                    'items.*.end_time' => ['sometimes', 'nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
                    'items.*.available_hours' => ['sometimes', 'numeric', 'between:0,24'],
                    'items.*.dept_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
                    'items.*.equipment_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
                    'items.*.note' => ['sometimes', 'nullable', 'string', 'max:255'],
                ]);

                $entries = [];
                $rawItems = $input['items'] ?? [];

                if (is_array($rawItems)) {
                    foreach ($rawItems as $entry) {
                        if (is_array($entry)) {
                            /** @var array<string, mixed> $entry */
                            $entries[] = $entry;
                        }
                    }
                }

                $rows = $this->calendar->upsertEntries($tenantId, $entries);
            } else {
                $input = $request->validate([
                    'date' => ['required', 'string', 'date_format:Y-m-d'],
                    'is_workday' => ['required', 'boolean'],
                    'shift_code' => ['required', 'string', 'max:16'],
                    'start_time' => ['sometimes', 'nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
                    'end_time' => ['sometimes', 'nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
                    'available_hours' => ['sometimes', 'numeric', 'between:0,24'],
                    'dept_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
                    'equipment_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
                    'note' => ['sometimes', 'nullable', 'string', 'max:255'],
                ]);

                /** @var array<string, mixed> $input */
                $rows = [$this->calendar->upsertEntry($tenantId, $input)];
            }
        } catch (WorkCalendarException $exception) {
            return $this->error($request, $exception);
        }

        return ApiResponse::success($request, [
            'items' => array_map(fn (WorkCalendar $row): array => $this->present($row), $rows),
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        [$user, $tenantId] = $this->authorizeTenant($request, 'admin:config:write', 'work_calendar');
        $this->requireConfirmation($request);

        $hard = $this->permissions->can($user, 'admin:data:destroy', 'data');

        try {
            $this->calendar->deleteEntry($tenantId, max(0, (int) $id), $hard);
        } catch (WorkCalendarException $exception) {
            return $this->error($request, $exception);
        }

        return ApiResponse::success($request, ['deleted' => true, 'mode' => $hard ? 'hard' : 'soft', 'id' => max(0, (int) $id)]);
    }

    private function error(Request $request, WorkCalendarException $exception): JsonResponse
    {
        return ApiResponse::error(
            $request,
            $exception->errorCode,
            $exception->getMessage(),
            $exception->httpStatus,
            $exception->errors,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function present(WorkCalendar $row): array
    {
        return [
            'id' => $row->id,
            'date' => $row->date->toDateString(),
            'is_workday' => $row->is_workday,
            'shift_code' => $row->shift_code,
            'start_time' => $row->start_time,
            'end_time' => $row->end_time,
            'available_hours' => (float) $row->available_hours,
            'dept_id' => $row->dept_id,
            'equipment_id' => $row->equipment_id,
            'note' => $row->note,
            'updated_at' => $row->updated_at->toIso8601String(),
        ];
    }
}
