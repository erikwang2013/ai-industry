<?php

namespace App\Domain\Calendar;

use App\Domain\Audit\OperationLogger;
use App\Domain\Config\ConfigService;
use App\Models\SysTenant;
use App\Models\WorkCalendar;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * B15 work calendar: Mon-Fri default calendar, per-date shift rows and
 * department/equipment exception rows. Scope precedence for the same
 * date + shift_code is exact (dept+equipment) > equipment > dept > generic.
 * B14 threshold.* values are read through ConfigService (tenant > pack).
 */
class WorkCalendarService
{
    public const FALLBACK_TIMEZONE = 'UTC';

    public const DEFAULT_AVAILABLE_HOURS = 8.0;

    public const MAX_LOOKAHEAD_DAYS = 3660;

    private const LOAD_CHUNK_DAYS = 366;

    public function __construct(
        private readonly ConfigService $configs,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * Whether the date has any effective working shift; dates without any
     * applicable B15 row fall back to the default Mon-Fri calendar.
     */
    public function isWorkday(int $tenantId, CarbonInterface|string $date, ?int $deptId = null, ?int $equipmentId = null): bool
    {
        $this->assertTenantId($tenantId);
        $tz = $this->timezone($tenantId);
        $day = $this->toLocalDate($date, $tz, 'date')->toDateString();
        $effective = $this->loadEffectiveRows($tenantId, $day, $day, $deptId, $equipmentId);

        return $this->isWorkdayOn($day, $effective[$day] ?? []);
    }

    /**
     * Sum of available_hours over all effective working shifts per date,
     * inclusive of both endpoints. Dates without applicable rows contribute
     * DEFAULT_AVAILABLE_HOURS on Mon-Fri and 0 on weekends.
     */
    public function availableHours(int $tenantId, CarbonInterface|string $from, CarbonInterface|string $to, ?int $deptId = null, ?int $equipmentId = null): float
    {
        $this->assertTenantId($tenantId);
        $tz = $this->timezone($tenantId);
        $start = $this->toLocalDate($from, $tz, 'from')->startOfDay();
        $end = $this->toLocalDate($to, $tz, 'to')->startOfDay();

        if ($start->greaterThan($end)) {
            return 0.0;
        }

        $effective = $this->loadEffectiveRows($tenantId, $start->toDateString(), $end->toDateString(), $deptId, $equipmentId);
        $total = 0.0;

        for ($day = $start; $day->lessThanOrEqualTo($end); $day = $day->addDay()->startOfDay()) {
            $date = $day->toDateString();
            $shifts = $effective[$date] ?? [];

            if ($shifts === []) {
                if ($this->isDefaultWorkday($date)) {
                    $total += self::DEFAULT_AVAILABLE_HOURS;
                }

                continue;
            }

            foreach ($shifts as $row) {
                if ($row->is_workday) {
                    $total += (float) $row->available_hours;
                }
            }
        }

        return round($total, 2);
    }

    /**
     * Advance $hours of working time from $start and return the completion
     * instant in the tenant timezone. Shifts with start_time/end_time consume
     * within that window (capacity capped by available_hours); shifts without
     * a time window consume from the cursor up to available_hours within the
     * calendar day; default-calendar weekdays use the same full-day capacity
     * with DEFAULT_AVAILABLE_HOURS.
     */
    public function addWorkHours(int $tenantId, CarbonInterface|string $start, float $hours, ?int $deptId = null, ?int $equipmentId = null): CarbonImmutable
    {
        $this->assertTenantId($tenantId);

        if (! is_finite($hours) || $hours < 0.0) {
            throw new InvalidArgumentException('Work hours must be a non-negative finite number.');
        }

        $tz = $this->timezone($tenantId);
        $cursor = $this->toLocalDate($start, $tz, 'start');

        if ($hours == 0.0) {
            return $cursor;
        }

        $remainingUs = (int) round($hours * 3600 * 1_000_000);
        $cursorUs = $this->toMicros($cursor);
        $day = $cursor->startOfDay();
        $loadedThrough = null;
        /** @var array<string, array<string, WorkCalendar>> $effective */
        $effective = [];

        for ($lookahead = 0; $remainingUs > 0; $lookahead++) {
            if ($lookahead >= self::MAX_LOOKAHEAD_DAYS) {
                throw new RuntimeException('No available work time within '.self::MAX_LOOKAHEAD_DAYS.' days.');
            }

            $date = $day->toDateString();

            if ($loadedThrough === null || $day->greaterThan($loadedThrough)) {
                $chunkEnd = $day->addDays(self::LOAD_CHUNK_DAYS - 1);
                $effective = $this->loadEffectiveRows($tenantId, $date, $chunkEnd->toDateString(), $deptId, $equipmentId);
                $loadedThrough = $chunkEnd;
            }

            foreach ($this->workWindows($date, $effective[$date] ?? [], $tz) as [$windowStart, $windowEnd, $budgetSeconds]) {
                if ($remainingUs <= 0) {
                    break;
                }

                $startUs = $this->toMicros($windowStart);
                $endUs = $this->toMicros($windowEnd);

                if ($endUs <= $cursorUs) {
                    continue;
                }

                $fromUs = max($cursorUs, $startUs);
                $takeUs = (int) min($remainingUs, $budgetSeconds * 1_000_000, $endUs - $fromUs);

                if ($takeUs <= 0) {
                    continue;
                }

                $cursorUs = $fromUs + $takeUs;
                $remainingUs -= $takeUs;
            }

            $day = $day->addDay()->startOfDay();
        }

        return $this->fromMicros($cursorUs, $tz);
    }

    /**
     * Number of working days strictly after $dueDate through $asOf (inclusive),
     * both interpreted as dates in the tenant timezone. 0 when $asOf <= $dueDate.
     */
    public function overdueDays(int $tenantId, CarbonInterface|string $dueDate, ?CarbonInterface $asOf = null, ?int $deptId = null, ?int $equipmentId = null): int
    {
        $this->assertTenantId($tenantId);
        $tz = $this->timezone($tenantId);
        $due = $this->toLocalDate($dueDate, $tz, 'dueDate')->startOfDay();
        $asOfDay = $asOf === null
            ? CarbonImmutable::now($tz)->startOfDay()
            : CarbonImmutable::instance($asOf)->setTimezone($tz)->startOfDay();

        if ($asOfDay->lessThanOrEqualTo($due)) {
            return 0;
        }

        $from = $due->addDay();
        $effective = $this->loadEffectiveRows($tenantId, $from->toDateString(), $asOfDay->toDateString(), $deptId, $equipmentId);
        $count = 0;

        for ($day = $from; $day->lessThanOrEqualTo($asOfDay); $day = $day->addDay()->startOfDay()) {
            $date = $day->toDateString();

            if ($this->isWorkdayOn($date, $effective[$date] ?? [])) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Read threshold.* from B14 (tenant scope wins over pack scope). The
     * "threshold." prefix is optional in $key.
     */
    public function threshold(int $tenantId, string $key, ?string $packId = null, mixed $default = null): mixed
    {
        $this->assertTenantId($tenantId);
        $normalized = trim($key);

        if ($normalized === '') {
            throw new InvalidArgumentException('Threshold key must not be empty.');
        }

        if (! str_starts_with($normalized, 'threshold.')) {
            $normalized = 'threshold.'.$normalized;
        }

        return $this->configs->get($tenantId, $normalized, $packId, $default);
    }

    public function thresholdInt(int $tenantId, string $key, ?string $packId = null, int $default = 0): int
    {
        return (int) $this->thresholdNumber($tenantId, $key, $packId, $default);
    }

    public function thresholdFloat(int $tenantId, string $key, ?string $packId = null, float $default = 0.0): float
    {
        return $this->thresholdNumber($tenantId, $key, $packId, $default);
    }

    /**
     * Tenant-scoped admin listing with inclusive date range and exact
     * dept/equipment filters.
     *
     * @return list<WorkCalendar>
     *
     * @throws WorkCalendarException
     */
    public function listEntries(int $tenantId, ?string $from = null, ?string $to = null, ?int $deptId = null, ?int $equipmentId = null): array
    {
        $this->assertTenantId($tenantId);

        $fromDate = $from === null || trim($from) === '' ? null : $this->normalizeDate($from, 'from');
        $toDate = $to === null || trim($to) === '' ? null : $this->normalizeDate($to, 'to');

        if ($fromDate !== null && $toDate !== null && $fromDate > $toDate) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, 'from date must not be after to date.');
        }

        if ($deptId !== null && $deptId <= 0) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, 'dept_id must be a positive integer.');
        }

        if ($equipmentId !== null && $equipmentId <= 0) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, 'equipment_id must be a positive integer.');
        }

        $query = WorkCalendar::query()->where('tenant_id', $tenantId);

        if ($fromDate !== null) {
            $query->where('date', '>=', $fromDate);
        }

        if ($toDate !== null) {
            $query->where('date', '<=', $toDate);
        }

        if ($deptId !== null) {
            $query->where('dept_id', $deptId);
        }

        if ($equipmentId !== null) {
            $query->where('equipment_id', $equipmentId);
        }

        return array_values($query->orderBy('date')->orderBy('shift_code')->orderBy('id')->get()->all());
    }

    /**
     * Upsert one calendar slot keyed by (tenant, date, shift_code,
     * coalesce(dept_id, 0), coalesce(equipment_id, 0)); omitted optional
     * fields keep existing values on update.
     *
     * @param  array<mixed>  $data
     *
     * @throws WorkCalendarException
     */
    public function upsertEntry(int $tenantId, array $data): WorkCalendar
    {
        $this->assertTenantId($tenantId);

        return DB::transaction(fn (): WorkCalendar => $this->saveEntry($tenantId, $data));
    }

    /**
     * Upsert a batch atomically; any invalid entry rolls back the whole batch
     * and its B12 audit rows.
     *
     * @param  array<mixed>  $entries
     * @return list<WorkCalendar>
     *
     * @throws WorkCalendarException
     */
    public function upsertEntries(int $tenantId, array $entries): array
    {
        $this->assertTenantId($tenantId);

        if ($entries === []) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, 'At least one calendar entry is required.');
        }

        return DB::transaction(function () use ($tenantId, $entries): array {
            $saved = [];

            foreach ($entries as $index => $entry) {
                if (! is_array($entry)) {
                    throw new WorkCalendarException(WorkCalendarException::INVALID, "Calendar entry [{$index}] must be an object.");
                }

                $saved[] = $this->saveEntry($tenantId, $entry);
            }

            return $saved;
        });
    }

    /**
     * @throws WorkCalendarException
     */
    public function deleteEntry(int $tenantId, int $id, bool $force = false): void
    {
        $this->assertTenantId($tenantId);

        if ($id <= 0) {
            throw new WorkCalendarException(WorkCalendarException::NOT_FOUND, "Work calendar entry [{$id}] was not found.", 404);
        }

        DB::transaction(function () use ($tenantId, $id, $force): void {
            $row = WorkCalendar::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($id)
                ->lockForUpdate()
                ->first();

            if (! $row instanceof WorkCalendar) {
                throw new WorkCalendarException(WorkCalendarException::NOT_FOUND, "Work calendar entry [{$id}] was not found.", 404);
            }

            $before = $this->calendarSnapshot($row);

            if ($force) {
                $row->forceDelete();
            } else {
                $row->delete();
            }

            $this->logger->log(
                action: 'work_calendar.delete',
                objectType: 'work_calendar',
                objectId: (string) $row->id,
                before: $before,
                after: $force ? null : ['deleted_at' => now()->toIso8601String(), 'mode' => 'soft'],
                overrides: ['tenant_id' => $tenantId],
            );
        });
    }

    /**
     * @param  array<mixed>  $data
     *
     * @throws WorkCalendarException
     */
    private function saveEntry(int $tenantId, array $data): WorkCalendar
    {
        $date = $this->normalizeDate($data['date'] ?? null, 'date');

        if (! array_key_exists('is_workday', $data)) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, 'is_workday is required.');
        }

        $isWorkday = $this->normalizeBool($data['is_workday'], 'is_workday');
        $shiftCode = $this->normalizeShiftCode($data['shift_code'] ?? null);
        $deptId = $this->normalizeOptionalId($data['dept_id'] ?? null, 'dept_id');
        $equipmentId = $this->normalizeOptionalId($data['equipment_id'] ?? null, 'equipment_id');

        // shortcut: concurrent first-time inserts for the same slot can surface the unique-violation error from uq_work_calendar_slot; add an advisory lock if multi-writer batches race.
        $existing = WorkCalendar::query()
            ->where('tenant_id', $tenantId)
            ->where('date', $date)
            ->where('shift_code', $shiftCode)
            ->whereRaw('coalesce(dept_id, 0) = ?', [$deptId ?? 0])
            ->whereRaw('coalesce(equipment_id, 0) = ?', [$equipmentId ?? 0])
            ->lockForUpdate()
            ->first();

        $start = array_key_exists('start_time', $data)
            ? $this->normalizeTime($data['start_time'], 'start_time')
            : $existing?->start_time;
        $end = array_key_exists('end_time', $data)
            ? $this->normalizeTime($data['end_time'], 'end_time')
            : $existing?->end_time;

        if (($start === null) !== ($end === null)) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, 'start_time and end_time must be provided together.');
        }

        if (array_key_exists('available_hours', $data)) {
            $availableHours = $this->normalizeAvailableHours($data['available_hours']);
        } else {
            $availableHours = $existing !== null ? (float) $existing->available_hours : self::DEFAULT_AVAILABLE_HOURS;
        }

        if (array_key_exists('note', $data)) {
            $note = $this->normalizeNote($data['note']);
        } else {
            $note = $existing?->note;
        }

        $before = $existing === null ? null : $this->calendarSnapshot($existing);
        $row = $existing ?? new WorkCalendar;
        $row->fill([
            'tenant_id' => $tenantId,
            'date' => $date,
            'is_workday' => $isWorkday,
            'shift_code' => $shiftCode,
            'start_time' => $start,
            'end_time' => $end,
            'available_hours' => $availableHours,
            'dept_id' => $deptId,
            'equipment_id' => $equipmentId,
            'note' => $note,
        ]);
        $row->save();
        $row->refresh();

        $this->logger->log(
            action: 'work_calendar.upsert',
            objectType: 'work_calendar',
            objectId: (string) $row->id,
            before: $before,
            after: $this->calendarSnapshot($row),
            overrides: ['tenant_id' => $tenantId],
        );

        return $row;
    }

    /**
     * @throws WorkCalendarException
     */
    private function normalizeDate(mixed $value, string $field): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw new WorkCalendarException(WorkCalendarException::INVALID, "{$field} date is required (YYYY-MM-DD).");
        }

        $trimmed = trim($value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) !== 1) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, "{$field} date [{$trimmed}] must be YYYY-MM-DD.");
        }

        try {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $trimmed, 'UTC');
        } catch (Throwable) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, "{$field} date [{$trimmed}] is invalid.");
        }

        if (! $parsed instanceof CarbonImmutable || $parsed->format('Y-m-d') !== $trimmed) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, "{$field} date [{$trimmed}] is invalid.");
        }

        return $trimmed;
    }

    /**
     * @throws WorkCalendarException
     */
    private function normalizeShiftCode(mixed $value): string
    {
        if (! is_string($value)) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, 'shift_code must be a string (1..16 chars of letters/digits/._-).');
        }

        $trimmed = trim($value);

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,15}$/', $trimmed) !== 1) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, 'shift_code must be 1..16 chars of letters/digits/._- and start with a letter or digit.');
        }

        return $trimmed;
    }

    /**
     * @throws WorkCalendarException
     */
    private function normalizeBool(mixed $value, string $field): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === 1 || $value === '1' || $value === 'true') {
            return true;
        }

        if ($value === 0 || $value === '0' || $value === 'false') {
            return false;
        }

        throw new WorkCalendarException(WorkCalendarException::INVALID, "{$field} must be a boolean.");
    }

    /**
     * @throws WorkCalendarException
     */
    private function normalizeOptionalId(mixed $value, string $field): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }

        if (! is_int($value) || $value <= 0) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, "{$field} must be a positive integer.");
        }

        return $value;
    }

    /**
     * @throws WorkCalendarException
     */
    private function normalizeTime(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, "{$field} must be a time string (HH:MM or HH:MM:SS).");
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $trimmed) !== 1) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, "{$field} [{$trimmed}] must be HH:MM or HH:MM:SS.");
        }

        return strlen($trimmed) === 5 ? $trimmed.':00' : $trimmed;
    }

    /**
     * @throws WorkCalendarException
     */
    private function normalizeAvailableHours(mixed $value): float
    {
        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, 'available_hours must be a number between 0 and 24.');
        }

        $hours = (float) $value;

        if (! is_finite($hours) || $hours < 0.0 || $hours > 24.0) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, 'available_hours must be between 0 and 24.');
        }

        return round($hours, 2);
    }

    /**
     * @throws WorkCalendarException
     */
    private function normalizeNote(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, 'note must be a string.');
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed) > 255) {
            throw new WorkCalendarException(WorkCalendarException::INVALID, 'note must be at most 255 characters.');
        }

        return $trimmed;
    }

    /**
     * @return array<string, mixed>
     */
    private function calendarSnapshot(WorkCalendar $row): array
    {
        return [
            'id' => $row->id,
            'tenant_id' => $row->tenant_id,
            'date' => $row->date->toDateString(),
            'is_workday' => $row->is_workday,
            'shift_code' => $row->shift_code,
            'start_time' => $row->start_time,
            'end_time' => $row->end_time,
            'available_hours' => (float) $row->available_hours,
            'dept_id' => $row->dept_id,
            'equipment_id' => $row->equipment_id,
            'note' => $row->note,
        ];
    }

    private function thresholdNumber(int $tenantId, string $key, ?string $packId, int|float $default): float
    {
        $value = $this->threshold($tenantId, $key, $packId);

        if ($value === null) {
            return (float) $default;
        }

        if (is_int($value)) {
            return (float) $value;
        }

        if (is_float($value) && is_finite($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        throw new InvalidArgumentException("Threshold [{$key}] must be numeric.");
    }

    /**
     * Applicable rows for [from, to] keyed by date then shift_code, with the
     * highest-precedence row kept per shift.
     *
     * @return array<string, array<string, WorkCalendar>>
     */
    private function loadEffectiveRows(int $tenantId, string $fromDate, string $toDate, ?int $deptId, ?int $equipmentId): array
    {
        $rows = WorkCalendar::query()
            ->where('tenant_id', $tenantId)
            ->whereBetween('date', [$fromDate, $toDate])
            ->where(function (Builder $query) use ($deptId): void {
                $query->whereNull('dept_id');

                if ($deptId !== null) {
                    $query->orWhere('dept_id', $deptId);
                }
            })
            ->where(function (Builder $query) use ($equipmentId): void {
                $query->whereNull('equipment_id');

                if ($equipmentId !== null) {
                    $query->orWhere('equipment_id', $equipmentId);
                }
            })
            ->get();

        $effective = [];
        $ranks = [];

        foreach ($rows as $row) {
            $date = $row->date->toDateString();
            $shift = $row->shift_code;
            $rank = $this->scopeRank($row);

            if (! isset($effective[$date][$shift]) || $rank > $ranks[$date][$shift]) {
                $effective[$date][$shift] = $row;
                $ranks[$date][$shift] = $rank;
            }
        }

        return $effective;
    }

    private function scopeRank(WorkCalendar $row): int
    {
        if ($row->dept_id !== null && $row->equipment_id !== null) {
            return 3;
        }

        if ($row->equipment_id !== null) {
            return 2;
        }

        if ($row->dept_id !== null) {
            return 1;
        }

        return 0;
    }

    /**
     * @param  array<string, WorkCalendar>  $shifts
     */
    private function isWorkdayOn(string $date, array $shifts): bool
    {
        if ($shifts === []) {
            return $this->isDefaultWorkday($date);
        }

        foreach ($shifts as $row) {
            if ($row->is_workday) {
                return true;
            }
        }

        return false;
    }

    private function isDefaultWorkday(string $date): bool
    {
        return CarbonImmutable::parse($date, 'UTC')->dayOfWeekIso <= 5;
    }

    /**
     * Consumable windows for one date as [start, end, budgetSeconds].
     *
     * @param  array<string, WorkCalendar>  $shifts
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable, 2: float}>
     */
    private function workWindows(string $date, array $shifts, string $tz): array
    {
        $dayStart = CarbonImmutable::parse($date, $tz)->startOfDay();

        if ($shifts === []) {
            if (! $this->isDefaultWorkday($date)) {
                return [];
            }

            return [[$dayStart, $dayStart->addDay(), self::DEFAULT_AVAILABLE_HOURS * 3600]];
        }

        $windows = [];

        foreach ($shifts as $row) {
            if (! $row->is_workday) {
                continue;
            }

            $hours = (float) $row->available_hours;

            if ($hours <= 0.0) {
                continue;
            }

            if ($row->start_time !== null && $row->end_time !== null) {
                $start = $this->applyTime($dayStart, $row->start_time, $date);
                $end = $this->applyTime($dayStart, $row->end_time, $date);

                if ($end->lessThanOrEqualTo($start)) {
                    $end = $end->addDay();
                }

                $capacityEnd = $start->addSeconds((int) round($hours * 3600));

                if ($capacityEnd->lessThan($end)) {
                    $end = $capacityEnd;
                }

                if ($end->lessThanOrEqualTo($start)) {
                    continue;
                }

                $windows[] = [$start, $end, $hours * 3600];
            } else {
                $windows[] = [$dayStart, $dayStart->addDay(), $hours * 3600];
            }
        }

        usort($windows, static fn (array $a, array $b): int => $a[0]->getTimestamp() <=> $b[0]->getTimestamp());

        return $windows;
    }

    private function applyTime(CarbonImmutable $dayStart, string $time, string $date): CarbonImmutable
    {
        if (preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/', $time, $matches) !== 1) {
            throw new RuntimeException("Invalid work calendar time [{$time}] on [{$date}].");
        }

        $hour = (int) $matches[1];
        $minute = (int) $matches[2];
        $second = isset($matches[3]) ? (int) $matches[3] : 0;

        if ($hour > 23 || $minute > 59 || $second > 59) {
            throw new RuntimeException("Invalid work calendar time [{$time}] on [{$date}].");
        }

        return $dayStart->setTime($hour, $minute, $second);
    }

    private function timezone(int $tenantId): string
    {
        $timezone = SysTenant::query()->whereKey($tenantId)->value('timezone');

        if (is_string($timezone) && $timezone !== '') {
            try {
                new DateTimeZone($timezone);

                return $timezone;
            } catch (Throwable) {
                // Fall through to FALLBACK_TIMEZONE for unparseable tenant timezones.
            }
        }

        return self::FALLBACK_TIMEZONE;
    }

    private function toLocalDate(CarbonInterface|string $value, string $tz, string $param): CarbonImmutable
    {
        if ($value instanceof CarbonInterface) {
            return CarbonImmutable::instance($value)->setTimezone($tz);
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            throw new InvalidArgumentException("Invalid {$param} date: empty string.");
        }

        try {
            return CarbonImmutable::parse($trimmed, $tz)->setTimezone($tz);
        } catch (Throwable $exception) {
            throw new InvalidArgumentException("Invalid {$param} date [{$value}].", 0, $exception);
        }
    }

    private function assertTenantId(int $tenantId): void
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Tenant id must be a positive integer.');
        }
    }

    private function toMicros(CarbonImmutable $value): int
    {
        return (int) round($value->getPreciseTimestamp(6));
    }

    private function fromMicros(int $micros, string $tz): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp(intdiv($micros, 1_000_000), $tz)
            ->addMicroseconds($micros % 1_000_000);
    }
}
