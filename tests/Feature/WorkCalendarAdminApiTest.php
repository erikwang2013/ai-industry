<?php

namespace Tests\Feature;

use App\Domain\Calendar\WorkCalendarService;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\WorkCalendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class WorkCalendarAdminApiTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    public function test_work_calendar_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/admin/work-calendar')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/admin/work-calendar', [
            'date' => '2026-12-25',
            'is_workday' => false,
            'shift_code' => 'day',
        ])->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->deleteJson('/api/v1/admin/work-calendar/1')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_rbac_guards_work_calendar_routes_and_audits_denials(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);
        $domainAdmin = $this->domainAdmin($tenant);
        $executive = $this->executive($tenant);
        $operator = $this->operator($tenant);

        $this->asUser($domainAdmin)->getJson('/api/v1/admin/work-calendar')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($operator)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2026-12-25',
            'is_workday' => false,
            'shift_code' => 'day',
        ])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($executive)->deleteJson('/api/v1/admin/work-calendar/1')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $this->asUser($admin)->getJson('/api/v1/admin/work-calendar')
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.items', []);
        $this->asUser($admin)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2026-12-25',
            'is_workday' => false,
            'shift_code' => 'day',
        ])->assertOk()->assertJsonPath('code', 0);

        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->get();
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $domainAdmin->id
            && is_array($log->after_json)
            && ($log->after_json['permission'] ?? null) === 'admin:config:read'));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $operator->id
            && is_array($log->after_json)
            && ($log->after_json['permission'] ?? null) === 'admin:config:write'));
    }

    public function test_calendar_upsert_batch_filters_delete_and_audit(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);
        $calendar = $this->app->make(WorkCalendarService::class);

        $first = $this->asUser($admin)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2026-12-25',
            'is_workday' => false,
            'shift_code' => 'day',
            'available_hours' => 0,
            'note' => 'Christmas',
        ]);
        $first->assertOk()
            ->assertJsonPath('data.items.0.date', '2026-12-25')
            ->assertJsonPath('data.items.0.is_workday', false)
            ->assertJsonPath('data.items.0.shift_code', 'day')
            ->assertJsonPath('data.items.0.available_hours', 0)
            ->assertJsonPath('data.items.0.dept_id', null)
            ->assertJsonPath('data.items.0.equipment_id', null)
            ->assertJsonPath('data.items.0.note', 'Christmas');
        $rowId = $first->json('data.items.0.id');
        $this->assertIsInt($rowId);
        $this->assertSame(0.0, $calendar->availableHours($tenant->id, '2026-12-25', '2026-12-25'));

        $createAudit = OperationLog::query()->where('action', 'work_calendar.upsert')->firstOrFail();
        $this->assertNull($createAudit->before_json);
        $this->assertIsArray($createAudit->after_json);
        $this->assertSame('2026-12-25', $createAudit->after_json['date']);
        $this->assertFalse($createAudit->after_json['is_workday']);
        $this->assertSame('Christmas', $createAudit->after_json['note']);
        $this->assertSame($tenant->id, $createAudit->tenant_id);
        $this->assertSame($admin->id, $createAudit->actor_id);
        $this->assertSame('work_calendar', $createAudit->object_type);

        // Same unique slot (tenant,date,shift,dept=0,equipment=0) updates in place.
        $second = $this->asUser($admin)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2026-12-25',
            'is_workday' => true,
            'shift_code' => 'day',
            'start_time' => '09:00',
            'end_time' => '18:00',
            'available_hours' => 8,
        ]);
        $second->assertOk()
            ->assertJsonPath('data.items.0.id', $rowId)
            ->assertJsonPath('data.items.0.is_workday', true)
            ->assertJsonPath('data.items.0.start_time', '09:00:00')
            ->assertJsonPath('data.items.0.end_time', '18:00:00')
            ->assertJsonPath('data.items.0.available_hours', 8)
            ->assertJsonPath('data.items.0.note', 'Christmas');
        $this->assertSame(1, WorkCalendar::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(8.0, $calendar->availableHours($tenant->id, '2026-12-25', '2026-12-25'));

        $updateAudit = OperationLog::query()->where('action', 'work_calendar.upsert')->orderByDesc('id')->firstOrFail();
        $this->assertIsArray($updateAudit->before_json);
        $this->assertIsArray($updateAudit->after_json);
        $this->assertFalse($updateAudit->before_json['is_workday']);
        $this->assertTrue($updateAudit->after_json['is_workday']);
        $this->assertSame('09:00:00', $updateAudit->after_json['start_time']);
        $this->assertSame(8, $updateAudit->after_json['available_hours']);

        $batch = $this->asUser($admin)->postJson('/api/v1/admin/work-calendar', [
            'items' => [
                [
                    'date' => '2026-12-28',
                    'is_workday' => true,
                    'shift_code' => 'day',
                    'available_hours' => 8,
                    'dept_id' => 5,
                    'note' => 'Dept 5 day',
                ],
                [
                    'date' => '2026-12-28',
                    'is_workday' => true,
                    'shift_code' => 'night',
                    'available_hours' => 7.5,
                    'equipment_id' => 7,
                ],
            ],
        ]);
        $batch->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.shift_code', 'day')
            ->assertJsonPath('data.items.0.dept_id', 5)
            ->assertJsonPath('data.items.1.shift_code', 'night')
            ->assertJsonPath('data.items.1.equipment_id', 7)
            ->assertJsonPath('data.items.1.available_hours', 7.5);
        $this->assertSame(4, OperationLog::query()->where('action', 'work_calendar.upsert')->count());

        $this->asUser($admin)->getJson('/api/v1/admin/work-calendar')
            ->assertOk()->assertJsonCount(3, 'data.items');
        $this->asUser($admin)->getJson('/api/v1/admin/work-calendar?from=2026-12-28&to=2026-12-28')
            ->assertOk()->assertJsonCount(2, 'data.items');
        $this->asUser($admin)->getJson('/api/v1/admin/work-calendar?from=2026-12-28&to=2026-12-28&dept_id=5')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.shift_code', 'day')
            ->assertJsonPath('data.items.0.dept_id', 5);
        $this->asUser($admin)->getJson('/api/v1/admin/work-calendar?equipment_id=7')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.shift_code', 'night');
        $this->asUser($admin)->getJson('/api/v1/admin/work-calendar?from=2026-12-29&to=2026-12-28')
            ->assertStatus(422)->assertJsonPath('code', 'WORK_CALENDAR_INVALID');
        $this->asUser($admin)->getJson('/api/v1/admin/work-calendar?from=2026-02-30')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $deleteId = $batch->json('data.items.1.id');
        $this->assertIsInt($deleteId);
        $this->asUser($admin)->deleteJson("/api/v1/admin/work-calendar/{$deleteId}", ['confirm' => true])
            ->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.mode', 'hard');
        $this->assertNull(WorkCalendar::query()->find($deleteId));

        $deleteAudit = OperationLog::query()->where('action', 'work_calendar.delete')->firstOrFail();
        $this->assertIsArray($deleteAudit->before_json);
        $this->assertSame($deleteId, $deleteAudit->before_json['id']);
        $this->assertSame('night', $deleteAudit->before_json['shift_code']);
        $this->assertNull($deleteAudit->after_json);
        $this->assertSame($admin->id, $deleteAudit->actor_id);
        $this->assertSame($tenant->id, $deleteAudit->tenant_id);

        $this->asUser($admin)->getJson('/api/v1/admin/work-calendar')
            ->assertOk()->assertJsonCount(2, 'data.items');
        $this->asUser($admin)->deleteJson('/api/v1/admin/work-calendar/999999', ['confirm' => true])
            ->assertStatus(404)->assertJsonPath('code', 'WORK_CALENDAR_NOT_FOUND');
    }

    public function test_work_calendar_validation_and_batch_atomicity(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);

        $this->asUser($admin)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2026-02-30',
            'is_workday' => true,
            'shift_code' => 'day',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2026-12-25',
            'is_workday' => true,
            'shift_code' => 'day',
            'available_hours' => 25,
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2026-12-25',
            'is_workday' => true,
            'shift_code' => 'day',
            'available_hours' => -1,
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2026-12-25',
            'is_workday' => true,
            'shift_code' => '',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2026-12-25',
            'is_workday' => true,
            'shift_code' => str_repeat('a', 17),
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2026-12-25',
            'is_workday' => true,
            'shift_code' => 'day',
            'start_time' => '09:00',
        ])->assertStatus(422)->assertJsonPath('code', 'WORK_CALENDAR_INVALID');
        $this->asUser($admin)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2026-12-25',
            'is_workday' => true,
            'shift_code' => 'day',
            'start_time' => '25:00',
            'end_time' => '18:00',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2026-12-25',
            'is_workday' => true,
            'shift_code' => 'day',
            'dept_id' => 0,
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2026-12-25',
            'is_workday' => true,
            'shift_code' => 'day',
            'note' => str_repeat('n', 256),
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        // A later invalid item rolls back earlier items and their audit rows.
        $this->asUser($admin)->postJson('/api/v1/admin/work-calendar', [
            'items' => [
                ['date' => '2026-12-30', 'is_workday' => true, 'shift_code' => 'day'],
                ['date' => '2026-12-31', 'is_workday' => true, 'shift_code' => 'day', 'start_time' => '09:00'],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'WORK_CALENDAR_INVALID');

        $this->asUser($admin)->postJson('/api/v1/admin/work-calendar', ['items' => []])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->assertSame(0, WorkCalendar::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, OperationLog::query()->where('action', 'work_calendar.upsert')->count());
    }

    public function test_work_calendar_is_tenant_isolated(): void
    {
        $tenantA = $this->makeTenant();
        $tenantB = $this->makeTenant();
        $adminA = $this->admin($tenantA);
        $adminB = $this->admin($tenantB);

        $created = $this->asUser($adminA)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2026-12-25',
            'is_workday' => false,
            'shift_code' => 'day',
        ]);
        $created->assertOk();
        $rowId = $created->json('data.items.0.id');
        $this->assertIsInt($rowId);

        $this->asUser($adminB)->getJson('/api/v1/admin/work-calendar')
            ->assertOk()->assertJsonCount(0, 'data.items');
        $this->asUser($adminB)->deleteJson("/api/v1/admin/work-calendar/{$rowId}", ['confirm' => true])
            ->assertStatus(404)->assertJsonPath('code', 'WORK_CALENDAR_NOT_FOUND');
        $this->assertNotNull(WorkCalendar::query()->find($rowId));

        $this->asUser($adminB)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2026-12-25',
            'is_workday' => true,
            'shift_code' => 'day',
        ])->assertOk()->assertJsonPath('data.items.0.is_workday', true);

        $rowA = WorkCalendar::query()->findOrFail($rowId);
        $this->assertSame($tenantA->id, $rowA->tenant_id);
        $this->assertFalse($rowA->is_workday);
        $this->assertSame(2, WorkCalendar::query()->where('date', '2026-12-25')->where('shift_code', 'day')->count());

        $auditB = OperationLog::query()
            ->where('action', 'work_calendar.upsert')
            ->where('tenant_id', $tenantB->id)
            ->firstOrFail();
        $this->assertSame($adminB->id, $auditB->actor_id);
        $this->assertIsArray($auditB->after_json);
        $this->assertTrue($auditB->after_json['is_workday']);
    }

    public function test_work_calendar_delete_requires_confirmation_and_non_super_soft_deletes(): void
    {
        $tenant = $this->makeTenant();
        $super = $this->admin($tenant);
        [$softAdmin] = $this->makeUserWithRole($tenant, 'domain_admin', [
            'permissions' => ['archetype_defaults' => false, 'admin' => ['config' => ['read', 'write']]],
        ]);

        $created = $this->asUser($super)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2027-01-04',
            'is_workday' => true,
            'shift_code' => 'day',
        ])->assertOk();
        $rowId = (int) $created->json('data.items.0.id');

        $this->asUser($softAdmin)->deleteJson("/api/v1/admin/work-calendar/{$rowId}")
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertNotNull(WorkCalendar::query()->find($rowId));

        $this->asUser($softAdmin)->deleteJson("/api/v1/admin/work-calendar/{$rowId}", ['confirm' => true])
            ->assertOk()->assertJsonPath('data.mode', 'soft');
        $this->assertNull(WorkCalendar::query()->find($rowId));
        $trashed = WorkCalendar::withTrashed()->findOrFail($rowId);
        $this->assertNotNull($trashed->deleted_at);

        $recreated = $this->asUser($super)->postJson('/api/v1/admin/work-calendar', [
            'date' => '2027-01-04',
            'is_workday' => false,
            'shift_code' => 'day',
        ])->assertOk();
        $newId = (int) $recreated->json('data.items.0.id');
        $this->assertNotSame($rowId, $newId);

        $this->asUser($super)->deleteJson("/api/v1/admin/work-calendar/{$newId}", ['confirm' => true])
            ->assertOk()->assertJsonPath('data.mode', 'hard');
        $this->assertNull(WorkCalendar::withTrashed()->find($newId));
    }

    private function admin(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'system_admin');

        return $user;
    }

    private function domainAdmin(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'domain_admin');

        return $user;
    }

    private function executive(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'executive');

        return $user;
    }

    private function operator(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'operator');

        return $user;
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('calendar-test')->plainTextToken);
    }
}
