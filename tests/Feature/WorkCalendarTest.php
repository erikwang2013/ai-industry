<?php

namespace Tests\Feature;

use App\Domain\Calendar\WorkCalendarService;
use App\Domain\Config\ConfigService;
use App\Models\SysConfig;
use App\Models\SysTenant;
use App\Models\WorkCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class WorkCalendarTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    private WorkCalendarService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = $this->app->make(WorkCalendarService::class);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function row(SysTenant $tenant, string $date, array $overrides = []): WorkCalendar
    {
        return WorkCalendar::create(array_merge([
            'tenant_id' => $tenant->id,
            'date' => $date,
            'is_workday' => true,
            'shift_code' => 'day',
        ], $overrides));
    }

    public function test_default_calendar_uses_weekdays_and_tenant_timezone(): void
    {
        $shanghai = $this->makeTenant(['timezone' => 'Asia/Shanghai']);
        $losAngeles = $this->makeTenant(['timezone' => 'America/Los_Angeles']);

        $this->assertTrue($this->service->isWorkday($shanghai->id, '2026-12-25'));
        $this->assertFalse($this->service->isWorkday($shanghai->id, '2026-12-26'));
        $this->assertFalse($this->service->isWorkday($shanghai->id, '2026-12-27'));
        $this->assertTrue($this->service->isWorkday($shanghai->id, '2026-12-28'));

        // 2026-12-26T02:00Z is Friday 18:00 in Los Angeles but Saturday 10:00 in Shanghai.
        $instant = CarbonImmutable::parse('2026-12-26T02:00:00Z');
        $this->assertTrue($this->service->isWorkday($losAngeles->id, $instant));
        $this->assertFalse($this->service->isWorkday($shanghai->id, $instant));

        // String dates without offset are interpreted in the tenant timezone.
        $this->assertTrue($this->service->isWorkday($shanghai->id, '2026-12-25 23:30:00'));
        $this->assertFalse($this->service->isWorkday($shanghai->id, '2026-12-26 10:00:00'));

        // Unknown tenant or invalid timezone falls back to UTC.
        $this->assertTrue($this->service->isWorkday(987654, '2026-12-25'));
        $this->assertFalse($this->service->isWorkday(987654, '2026-12-26'));

        $broken = $this->makeTenant(['timezone' => 'Invalid/Zone']);
        $this->assertFalse($this->service->isWorkday($broken->id, '2026-12-26T02:00:00Z'));
    }

    public function test_default_calendar_available_hours_and_range_edges(): void
    {
        $tenant = $this->makeTenant();

        $this->assertEquals(40.0, $this->service->availableHours($tenant->id, '2026-12-21', '2026-12-27'));
        $this->assertEquals(8.0, $this->service->availableHours($tenant->id, '2026-12-25', '2026-12-25'));
        $this->assertEquals(0.0, $this->service->availableHours($tenant->id, '2026-12-26', '2026-12-27'));
        $this->assertEquals(0.0, $this->service->availableHours($tenant->id, '2026-12-28', '2026-12-21'));
        $this->assertEquals(40.0, $this->service->availableHours(987654, '2026-12-21', '2026-12-27'));
    }

    public function test_generic_rows_mark_holidays_adjusted_weekends_and_multiple_shifts(): void
    {
        $tenant = $this->makeTenant();

        $this->row($tenant, '2026-12-25', ['is_workday' => false]);
        $this->row($tenant, '2026-12-27');
        $this->row($tenant, '2026-12-28', ['available_hours' => '4.50']);
        $this->row($tenant, '2026-12-29', ['shift_code' => 'day', 'available_hours' => '8.00']);
        $this->row($tenant, '2026-12-29', ['shift_code' => 'night', 'available_hours' => '7.50']);
        $this->row($tenant, '2026-12-30', ['shift_code' => 'day', 'is_workday' => false]);
        $this->row($tenant, '2026-12-30', ['shift_code' => 'night', 'is_workday' => false]);
        $this->row($tenant, '2026-12-31', ['shift_code' => 'day', 'available_hours' => '6.00']);
        $this->row($tenant, '2026-12-31', ['shift_code' => 'night', 'is_workday' => false]);

        $this->assertFalse($this->service->isWorkday($tenant->id, '2026-12-25'));
        $this->assertTrue($this->service->isWorkday($tenant->id, '2026-12-27'));

        // Mon-Thu 32h, Fri holiday 0, Sat 0, Sun adjusted 8 => 40h.
        $this->assertEquals(40.0, $this->service->availableHours($tenant->id, '2026-12-21', '2026-12-27'));
        $this->assertEquals(4.5, $this->service->availableHours($tenant->id, '2026-12-28', '2026-12-28'));
        $this->assertEquals(15.5, $this->service->availableHours($tenant->id, '2026-12-29', '2026-12-29'));
        $this->assertFalse($this->service->isWorkday($tenant->id, '2026-12-30'));
        $this->assertEquals(0.0, $this->service->availableHours($tenant->id, '2026-12-30', '2026-12-30'));
        $this->assertTrue($this->service->isWorkday($tenant->id, '2026-12-31'));
        $this->assertEquals(6.0, $this->service->availableHours($tenant->id, '2026-12-31', '2026-12-31'));
    }

    public function test_scope_exceptions_override_per_shift_with_priority(): void
    {
        $tenant = $this->makeTenant();

        $this->row($tenant, '2026-12-21', ['available_hours' => '8.00']);
        $this->row($tenant, '2026-12-21', ['shift_code' => 'night', 'available_hours' => '8.00']);
        $this->row($tenant, '2026-12-21', ['dept_id' => 5, 'available_hours' => '4.00']);
        $this->row($tenant, '2026-12-21', ['equipment_id' => 9, 'available_hours' => '6.00']);
        $this->row($tenant, '2026-12-21', ['dept_id' => 5, 'equipment_id' => 9, 'available_hours' => '3.00']);

        $this->assertEquals(16.0, $this->service->availableHours($tenant->id, '2026-12-21', '2026-12-21'));
        $this->assertEquals(12.0, $this->service->availableHours($tenant->id, '2026-12-21', '2026-12-21', 5));
        $this->assertEquals(16.0, $this->service->availableHours($tenant->id, '2026-12-21', '2026-12-21', 6));
        $this->assertEquals(14.0, $this->service->availableHours($tenant->id, '2026-12-21', '2026-12-21', null, 9));
        $this->assertEquals(11.0, $this->service->availableHours($tenant->id, '2026-12-21', '2026-12-21', 5, 9));

        // Exception replaces the default calendar day for that scope only.
        $this->row($tenant, '2026-12-25', ['dept_id' => 5, 'is_workday' => false]);
        $this->assertFalse($this->service->isWorkday($tenant->id, '2026-12-25', 5));
        $this->assertEquals(0.0, $this->service->availableHours($tenant->id, '2026-12-25', '2026-12-25', 5));
        $this->assertTrue($this->service->isWorkday($tenant->id, '2026-12-25', 6));
        $this->assertEquals(8.0, $this->service->availableHours($tenant->id, '2026-12-25', '2026-12-25', 6));
        $this->assertEquals(8.0, $this->service->availableHours($tenant->id, '2026-12-25', '2026-12-25', null, 9));

        // A department exception on one shift merges with generic rows on other shifts.
        $this->row($tenant, '2026-12-22', ['available_hours' => '8.00']);
        $this->row($tenant, '2026-12-22', ['shift_code' => 'night', 'dept_id' => 5, 'available_hours' => '4.00']);
        $this->assertEquals(8.0, $this->service->availableHours($tenant->id, '2026-12-22', '2026-12-22'));
        $this->assertEquals(12.0, $this->service->availableHours($tenant->id, '2026-12-22', '2026-12-22', 5));
        $this->assertEquals(8.0, $this->service->availableHours($tenant->id, '2026-12-22', '2026-12-22', 6));

        // A non-work exception overrides a generic working day.
        $this->row($tenant, '2026-12-23', ['available_hours' => '8.00']);
        $this->row($tenant, '2026-12-23', ['dept_id' => 5, 'is_workday' => false]);
        $this->assertFalse($this->service->isWorkday($tenant->id, '2026-12-23', 5));
        $this->assertEquals(0.0, $this->service->availableHours($tenant->id, '2026-12-23', '2026-12-23', 5));
        $this->assertTrue($this->service->isWorkday($tenant->id, '2026-12-23', 6));
        $this->assertEquals(8.0, $this->service->availableHours($tenant->id, '2026-12-23', '2026-12-23', 6));
    }

    public function test_add_work_hours_respects_windows_weekends_and_capacity(): void
    {
        $tenant = $this->makeTenant();

        $this->row($tenant, '2026-12-25', ['start_time' => '08:00', 'end_time' => '17:00']);
        $this->row($tenant, '2026-12-28', ['start_time' => '08:00', 'end_time' => '17:00']);
        $this->row($tenant, '2026-12-29', ['start_time' => '08:00', 'end_time' => '17:00']);

        // 08:00-17:00 with available_hours=8 caps consumption at 16:00.
        $result = $this->service->addWorkHours($tenant->id, '2026-12-25 14:00', 6.0);
        $this->assertSame('2026-12-28 12:00:00', $result->format('Y-m-d H:i:s'));
        $this->assertSame('Asia/Shanghai', $result->timezoneName);
        $this->assertInstanceOf(CarbonImmutable::class, $result);

        $before = $this->service->addWorkHours($tenant->id, '2026-12-25 07:00', 1.0);
        $this->assertSame('2026-12-25 09:00:00', $before->format('Y-m-d H:i:s'));

        $afterWindow = $this->service->addWorkHours($tenant->id, '2026-12-25 16:30', 0.5);
        $this->assertSame('2026-12-28 08:30:00', $afterWindow->format('Y-m-d H:i:s'));

        $nextShift = $this->service->addWorkHours($tenant->id, '2026-12-25 15:00', 2.0);
        $this->assertSame('2026-12-28 09:00:00', $nextShift->format('Y-m-d H:i:s'));
    }

    public function test_add_work_hours_spans_multiple_shifts_and_skips_holidays(): void
    {
        $tenant = $this->makeTenant();

        $this->row($tenant, '2026-12-24', ['start_time' => '08:00', 'end_time' => '12:00', 'available_hours' => '4.00']);
        $this->row($tenant, '2026-12-24', ['shift_code' => 'night', 'start_time' => '13:00', 'end_time' => '17:00', 'available_hours' => '4.00']);
        $this->row($tenant, '2026-12-25', ['is_workday' => false]);
        $this->row($tenant, '2026-12-28', ['start_time' => '08:00', 'end_time' => '17:00']);

        $result = $this->service->addWorkHours($tenant->id, '2026-12-24 10:00', 12.0);
        $this->assertSame('2026-12-28 14:00:00', $result->format('Y-m-d H:i:s'));

        $gap = $this->service->addWorkHours($tenant->id, '2026-12-24 12:30', 1.0);
        $this->assertSame('2026-12-24 14:00:00', $gap->format('Y-m-d H:i:s'));

        $fraction = $this->service->addWorkHours($tenant->id, '2026-12-24 11:30', 0.75);
        $this->assertSame('2026-12-24 13:15:00', $fraction->format('Y-m-d H:i:s'));
    }

    public function test_add_work_hours_supports_overnight_shift_windows(): void
    {
        $tenant = $this->makeTenant();

        $this->row($tenant, '2026-12-21', ['shift_code' => 'night', 'start_time' => '20:00', 'end_time' => '04:00', 'available_hours' => '8.00']);
        $this->row($tenant, '2026-12-22', ['start_time' => '08:00', 'end_time' => '17:00', 'available_hours' => '8.00']);

        $result = $this->service->addWorkHours($tenant->id, '2026-12-21 22:00', 8.0);
        $this->assertSame('2026-12-22 10:00:00', $result->format('Y-m-d H:i:s'));
    }

    public function test_add_work_hours_without_windows_zero_negative_and_timezone(): void
    {
        $tenant = $this->makeTenant();

        $this->row($tenant, '2026-12-21', ['available_hours' => '8.00']);
        $this->row($tenant, '2026-12-22', ['is_workday' => false]);

        $sameDay = $this->service->addWorkHours($tenant->id, '2026-12-21 10:00', 8.0);
        $this->assertSame('2026-12-21 18:00:00', $sameDay->format('Y-m-d H:i:s'));

        // Carries 2h to midnight, skips the Tuesday holiday and continues on the default Wednesday.
        $carry = $this->service->addWorkHours($tenant->id, '2026-12-21 22:00', 8.0);
        $this->assertSame('2026-12-23 06:00:00', $carry->format('Y-m-d H:i:s'));

        $zero = $this->service->addWorkHours($tenant->id, '2026-12-21 10:00', 0.0);
        $this->assertSame('2026-12-21 10:00:00', $zero->format('Y-m-d H:i:s'));
        $this->assertSame('Asia/Shanghai', $zero->timezoneName);

        $defaultTenant = $this->makeTenant();
        $weekend = $this->service->addWorkHours($defaultTenant->id, '2026-12-25 20:00', 8.0);
        $this->assertSame('2026-12-28 04:00:00', $weekend->format('Y-m-d H:i:s'));

        $utcStart = CarbonImmutable::parse('2026-12-26T01:00:00Z');
        $fromUtc = $this->service->addWorkHours($defaultTenant->id, $utcStart, 4.0);
        $this->assertSame('2026-12-28 04:00:00', $fromUtc->format('Y-m-d H:i:s'));
        $this->assertSame('Asia/Shanghai', $fromUtc->timezoneName);

        $this->expectException(InvalidArgumentException::class);
        $this->service->addWorkHours($tenant->id, '2026-12-21 10:00', -1.0);
    }

    public function test_add_work_hours_rejects_non_finite_hours(): void
    {
        $tenant = $this->makeTenant();

        $this->expectException(InvalidArgumentException::class);
        $this->service->addWorkHours($tenant->id, '2026-12-21 10:00', INF);
    }

    public function test_overdue_days_counts_workdays_strictly_after_due_date(): void
    {
        $tenant = $this->makeTenant();

        $this->assertSame(2, $this->service->overdueDays($tenant->id, '2026-12-24', CarbonImmutable::parse('2026-12-28 12:00:00', 'Asia/Shanghai')));
        $this->assertSame(0, $this->service->overdueDays($tenant->id, '2026-12-28', CarbonImmutable::parse('2026-12-28 23:00:00', 'Asia/Shanghai')));
        $this->assertSame(0, $this->service->overdueDays($tenant->id, '2026-12-28', CarbonImmutable::parse('2026-12-24 08:00:00', 'Asia/Shanghai')));

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-28 09:00:00', 'Asia/Shanghai'));
        $this->assertSame(2, $this->service->overdueDays($tenant->id, '2026-12-24'));

        CarbonImmutable::setTestNow();

        $adjusted = $this->makeTenant();
        $this->row($adjusted, '2026-12-25', ['is_workday' => false]);
        $this->row($adjusted, '2026-12-26');
        $this->row($adjusted, '2026-12-28', ['dept_id' => 5, 'is_workday' => false]);
        $this->row($adjusted, '2026-12-28', ['equipment_id' => 9, 'is_workday' => false]);

        $asOf = CarbonImmutable::parse('2026-12-28 18:00:00', 'Asia/Shanghai');
        $this->assertSame(2, $this->service->overdueDays($adjusted->id, '2026-12-24', $asOf));
        $this->assertSame(1, $this->service->overdueDays($adjusted->id, '2026-12-24', $asOf, 5));
        $this->assertSame(2, $this->service->overdueDays($adjusted->id, '2026-12-24', $asOf, 6));
        $this->assertSame(1, $this->service->overdueDays($adjusted->id, '2026-12-24', $asOf, null, 9));

        $losAngeles = $this->makeTenant(['timezone' => 'America/Los_Angeles']);
        $this->assertSame(1, $this->service->overdueDays($losAngeles->id, '2026-12-24', CarbonImmutable::parse('2026-12-28T02:00:00Z')));
    }

    public function test_threshold_reads_pack_scope_then_tenant_override(): void
    {
        $tenant = $this->makeTenant();
        $configs = $this->app->make(ConfigService::class);

        $configs->set($tenant->id, 'pack', 'MOLD', 'threshold.purchase_remind_days', 4, 7);

        $this->assertSame(4, $this->service->thresholdInt($tenant->id, 'purchase_remind_days', 'MOLD'));
        $this->assertSame(4, $this->service->thresholdInt($tenant->id, 'threshold.purchase_remind_days', 'MOLD'));
        $this->assertSame(4, $this->service->threshold($tenant->id, 'threshold.purchase_remind_days', 'MOLD'));
        $this->assertSame(9, $this->service->thresholdInt($tenant->id, 'purchase_remind_days', 'TEXT', 9));
        $this->assertSame('fallback', $this->service->threshold($tenant->id, 'purchase_remind_days', 'TEXT', 'fallback'));

        $configs->set($tenant->id, 'pack', 'MOLD', 'threshold.worktime_over_ratio', 1.2, 7);
        $this->assertSame(1.2, $this->service->thresholdFloat($tenant->id, 'worktime_over_ratio', 'MOLD'));
        $this->assertSame(1.0, $this->service->thresholdFloat($tenant->id, 'task_start_remind_hours', null, 1.0));

        $configs->set($tenant->id, 'pack', 'MOLD', 'threshold.approval_remind_minutes', 60, 7);
        $configs->set($tenant->id, 'tenant', null, 'threshold.approval_remind_minutes', 30, 7, effectiveAt: '2099-01-01T00:00:00Z');
        $this->assertSame(60, $this->service->thresholdInt($tenant->id, 'approval_remind_minutes', 'MOLD'));

        $configs->set($tenant->id, 'tenant', null, 'threshold.purchase_remind_days', 6, 7);
        $this->assertSame(6, $this->service->thresholdInt($tenant->id, 'purchase_remind_days', 'MOLD'));
        $this->assertSame(6, $this->service->thresholdInt($tenant->id, 'purchase_remind_days'));
    }

    public function test_threshold_rejects_empty_key_and_non_numeric_value(): void
    {
        $tenant = $this->makeTenant();

        SysConfig::create([
            'tenant_id' => $tenant->id,
            'scope' => 'tenant',
            'pack_id' => null,
            'config_key' => 'threshold.malformed',
            'value_json' => ['bad' => true],
            'version' => 1,
            'updated_by' => 0,
        ]);

        $this->assertSame(['bad' => true], $this->service->threshold($tenant->id, 'malformed'));

        try {
            $this->service->thresholdInt($tenant->id, 'malformed');
            $this->fail('Expected non-numeric threshold to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('malformed', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->service->threshold($tenant->id, '   ');
    }

    public function test_invalid_inputs_and_missing_tenant_defaults(): void
    {
        $tenant = $this->makeTenant();

        foreach (['not-a-date', '   '] as $invalid) {
            foreach ([
                fn () => $this->service->isWorkday($tenant->id, $invalid),
                fn () => $this->service->availableHours($tenant->id, $invalid, '2026-12-25'),
                fn () => $this->service->availableHours($tenant->id, '2026-12-21', $invalid),
                fn () => $this->service->addWorkHours($tenant->id, $invalid, 1.0),
                fn () => $this->service->overdueDays($tenant->id, $invalid),
            ] as $call) {
                try {
                    $call();
                    $this->fail("Expected invalid date [{$invalid}] to be rejected.");
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        foreach ([
            fn () => $this->service->isWorkday(0, '2026-12-25'),
            fn () => $this->service->availableHours(-1, '2026-12-21', '2026-12-25'),
            fn () => $this->service->addWorkHours(0, '2026-12-25', 1.0),
            fn () => $this->service->overdueDays(0, '2026-12-24'),
            fn () => $this->service->threshold(0, 'purchase_remind_days'),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected non-positive tenant id to be rejected.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $missing = 424242;
        $this->assertTrue($this->service->isWorkday($missing, '2026-12-25'));
        $this->assertFalse($this->service->isWorkday($missing, '2026-12-26'));
        $this->assertEquals(40.0, $this->service->availableHours($missing, '2026-12-21', '2026-12-27'));
        $this->assertSame(5, $this->service->thresholdInt($missing, 'purchase_remind_days', null, 5));
        $this->assertSame('fallback', $this->service->threshold($missing, 'purchase_remind_days', null, 'fallback'));

        $advanced = $this->service->addWorkHours($missing, '2026-12-25 20:00', 8.0);
        $this->assertSame('2026-12-28 04:00:00', $advanced->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $advanced->timezoneName);
    }
}
