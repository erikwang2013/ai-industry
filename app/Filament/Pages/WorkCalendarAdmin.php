<?php

namespace App\Filament\Pages;

use App\Domain\Calendar\WorkCalendarException;
use App\Domain\Calendar\WorkCalendarService;
use App\Filament\Support\AdminPage;
use App\Models\WorkCalendar;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;
use Throwable;

/**
 * B15 work calendar maintenance for the selected tenant: date/dept/equipment
 * filtered listing, slot upsert and delete backed by WorkCalendarService
 * (same validation and B12 audit as the API).
 */
class WorkCalendarAdmin extends AdminPage
{
    protected string $view = 'filament.pages.work-calendar-admin';

    protected static ?string $slug = 'work-calendar';

    public function getTitle(): string|Htmlable
    {
        return __('Work Calendar');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Work Calendar');
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('System Configuration');
    }

    protected static ?int $navigationSort = 4;

    protected static string $requiredPermission = 'admin:config:read';

    protected static string $permissionResource = 'work_calendar';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public string $filterDeptId = '';

    public string $filterEquipmentId = '';

    public int $editingId = 0;

    public string $date = '';

    public bool $isWorkday = true;

    public string $shiftCode = 'day';

    public string $startTime = '';

    public string $endTime = '';

    public string $availableHours = '8';

    public string $formDeptId = '';

    public string $formEquipmentId = '';

    public string $note = '';

    public function resetFilters(): void
    {
        $this->clearMessages();
        $this->from = '';
        $this->to = '';
        $this->filterDeptId = '';
        $this->filterEquipmentId = '';
    }

    public function newEntry(): void
    {
        $this->clearMessages();
        $this->resetForm();
        $this->notice = __('Switched to add/update calendar slot.');
    }

    public function edit(int $id): void
    {
        $this->clearMessages();
        $row = WorkCalendar::query()
            ->where('tenant_id', $this->currentTenantId())
            ->whereKey($id)
            ->first();

        if (! $row instanceof WorkCalendar) {
            $this->fail(__('Work calendar entry not found.'));

            return;
        }

        $this->editingId = (int) $row->id;
        $this->date = $row->date->format('Y-m-d');
        $this->isWorkday = (bool) $row->is_workday;
        $this->shiftCode = (string) $row->shift_code;
        $this->startTime = $this->formatTime($row->start_time);
        $this->endTime = $this->formatTime($row->end_time);
        $this->availableHours = (string) $row->available_hours;
        $this->formDeptId = $row->dept_id !== null ? (string) $row->dept_id : '';
        $this->formEquipmentId = $row->equipment_id !== null ? (string) $row->equipment_id : '';
        $this->note = (string) ($row->note ?? '');
    }

    public function save(): void
    {
        $this->clearMessages();

        if (! $this->ensurePermission('admin:config:write', 'work_calendar')) {
            return;
        }

        $input = [
            'date' => trim($this->date),
            'is_workday' => $this->isWorkday,
            'shift_code' => trim($this->shiftCode),
            'start_time' => trim($this->startTime) === '' ? null : trim($this->startTime),
            'end_time' => trim($this->endTime) === '' ? null : trim($this->endTime),
            'available_hours' => trim($this->availableHours),
            'dept_id' => trim($this->formDeptId) === '' ? null : trim($this->formDeptId),
            'equipment_id' => trim($this->formEquipmentId) === '' ? null : trim($this->formEquipmentId),
            'note' => trim($this->note) === '' ? null : trim($this->note),
        ];

        try {
            $row = app(WorkCalendarService::class)->upsertEntry($this->currentTenantId(), $input);
        } catch (WorkCalendarException $exception) {
            $this->fail($exception->getMessage());

            return;
        } catch (Throwable) {
            $this->fail(__('Failed to save work calendar.'));

            return;
        }

        $this->notify(__('Work calendar saved: ').$row->date->toDateString().' / '.$row->shift_code);
        $this->resetForm();
    }

    public function delete(int $id): void
    {
        $this->clearMessages();

        if (! $this->ensurePermission('admin:config:write', 'work_calendar')) {
            return;
        }

        try {
            app(WorkCalendarService::class)->deleteEntry(
                $this->currentTenantId(),
                $id,
                $this->ctx()->can('admin:data:destroy', 'data'),
            );
        } catch (WorkCalendarException $exception) {
            $this->fail($exception->getMessage());

            return;
        }

        $this->notify(__('Work calendar entry deleted.'));

        if ($this->editingId === $id) {
            $this->resetForm();
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tenantId = $this->currentTenantId();
        $from = trim($this->from);
        $to = trim($this->to);
        $deptRaw = trim($this->filterDeptId);
        $equipmentRaw = trim($this->filterEquipmentId);
        $deptId = ctype_digit($deptRaw) && (int) $deptRaw > 0 ? (int) $deptRaw : null;
        $equipmentId = ctype_digit($equipmentRaw) && (int) $equipmentRaw > 0 ? (int) $equipmentRaw : null;
        $loadError = null;
        $rows = [];

        try {
            $entries = app(WorkCalendarService::class)->listEntries(
                $tenantId,
                $from === '' ? null : $from,
                $to === '' ? null : $to,
                $deptId,
                $equipmentId,
            );

            foreach ($entries as $entry) {
                $rows[] = [
                    'id' => (int) $entry->id,
                    'date' => $entry->date->format('Y-m-d'),
                    'is_workday' => (bool) $entry->is_workday,
                    'shift_code' => $entry->shift_code,
                    'start_time' => $entry->start_time,
                    'end_time' => $entry->end_time,
                    'available_hours' => (string) $entry->available_hours,
                    'dept_id' => $entry->dept_id,
                    'equipment_id' => $entry->equipment_id,
                    'note' => $entry->note,
                ];
            }
        } catch (WorkCalendarException $exception) {
            $loadError = $exception->getMessage();
        }

        return [
            'rows' => $rows,
            'loadError' => $loadError,
            'canWrite' => $this->ctx()->can('admin:config:write', 'work_calendar'),
        ];
    }

    private function resetForm(): void
    {
        $this->editingId = 0;
        $this->date = '';
        $this->isWorkday = true;
        $this->shiftCode = 'day';
        $this->startTime = '';
        $this->endTime = '';
        $this->availableHours = '8';
        $this->formDeptId = '';
        $this->formEquipmentId = '';
        $this->note = '';
    }

    private function formatTime(mixed $value): string
    {
        $text = trim((string) ($value ?? ''));

        return preg_match('/^\d{2}:\d{2}:\d{2}/', $text) === 1 ? substr($text, 0, 5) : $text;
    }
}
