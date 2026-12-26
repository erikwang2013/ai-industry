<?php

namespace Tests\Feature;

use App\Filament\Pages\PartnerAdmin;
use App\Filament\Pages\WorkCalendarAdmin;
use App\Models\OperationLog;
use App\Models\PartnerMaster;
use App\Models\WorkCalendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\TenantWizardFixtures;
use Tests\TestCase;

class AdminPanelConfigOpsTest extends TestCase
{
    use RefreshDatabase;
    use TenantWizardFixtures;

    public function test_partner_admin_crud_masks_contacts_and_preserves_masked_prefill(): void
    {
        $tenant = $this->makeTenant(['status' => 'active']);
        $other = $this->makeTenant(['status' => 'active']);
        $admin = $this->systemAdmin($tenant);
        $otherAdmin = $this->systemAdmin($other);

        Livewire::actingAs($otherAdmin, 'admin')
            ->test(PartnerAdmin::class)
            ->set('formCode', 'OTH-001')
            ->set('formType', 'supplier')
            ->set('formName', '其他租户供应商')
            ->call('save')
            ->assertSet('notice', '往来单位已创建：OTH-001');

        $otherPartner = PartnerMaster::query()->where('tenant_id', $other->id)->sole();

        $component = Livewire::actingAs($admin, 'admin')
            ->test(PartnerAdmin::class)
            ->assertDontSee('OTH-001')
            ->call('newPartner')
            ->set('formCode', 'SUP-001')
            ->set('formType', 'supplier')
            ->set('formName', '宁波钢材')
            ->set('formCategory', '钢材')
            ->set('formContactName', '张三')
            ->set('formContactPhone', '13800138000')
            ->set('formContactEmail', 'bob@example.test')
            ->set('formStatus', 'enabled')
            ->call('save')
            ->assertSet('notice', '往来单位已创建：SUP-001');

        $partner = PartnerMaster::query()
            ->where('tenant_id', $tenant->id)
            ->where('code', 'SUP-001')
            ->sole();
        $this->assertSame('13800138000', $partner->contact_phone);
        $this->assertSame('bob@example.test', $partner->contact_email);

        $this->actingAs($admin, 'admin')
            ->get('/admin/partners')
            ->assertOk()
            ->assertSee('SUP-001')
            ->assertSee('宁波钢材')
            ->assertSee('138****8000')
            ->assertSee('b***@example.test')
            ->assertDontSee('13800138000')
            ->assertDontSee('bob@example.test')
            ->assertDontSee('OTH-001');

        $component->call('edit', $partner->id)
            ->assertSet('editingId', $partner->id)
            ->assertSet('formCode', 'SUP-001')
            ->assertSet('formContactPhone', '138****8000')
            ->assertSet('formContactEmail', 'b***@example.test')
            ->set('formName', '宁波钢材有限公司')
            ->call('save')
            ->assertSet('notice', '往来单位已更新：SUP-001');

        $partner->refresh();
        $this->assertSame('宁波钢材有限公司', $partner->name);
        $this->assertSame('13800138000', $partner->contact_phone);
        $this->assertSame('bob@example.test', $partner->contact_email);

        $component->call('edit', $partner->id)
            ->set('formContactPhone', '13900139000')
            ->set('formContactEmail', 'new@example.test')
            ->call('save')
            ->assertSet('notice', '往来单位已更新：SUP-001');

        $partner->refresh();
        $this->assertSame('13900139000', $partner->contact_phone);
        $this->assertSame('new@example.test', $partner->contact_email);

        $component->call('newPartner')
            ->set('formCode', 'SUP-001')
            ->set('formName', '重复编码')
            ->call('save')
            ->assertSet('errorMessage', 'Partner code [SUP-001] already exists.')
            ->call('newPartner')
            ->set('formCode', 'bad code')
            ->set('formName', '非法编码')
            ->call('save')
            ->assertSet('errorMessage', fn (mixed $message): bool => is_string($message) && str_contains($message, 'Partner code must be'))
            ->call('newPartner')
            ->set('formCode', 'CUS-002')
            ->set('formType', 'customer')
            ->set('formName', '上海客户')
            ->set('formStatus', 'disabled')
            ->call('save')
            ->assertSet('notice', '往来单位已创建：CUS-002')
            ->set('filterType', 'customer')
            ->assertSee('CUS-002')
            ->assertDontSee('SUP-001')
            ->call('resetFilters')
            ->set('filterStatus', 'disabled')
            ->assertSee('CUS-002')
            ->assertDontSee('SUP-001')
            ->call('resetFilters')
            ->set('filterQ', '上海')
            ->assertSee('CUS-002')
            ->assertDontSee('SUP-001')
            ->call('resetFilters')
            ->call('toggleStatus', $partner->id, 'disabled')
            ->assertSet('notice', '往来单位已停用：SUP-001')
            ->call('toggleStatus', $partner->id, 'bad')
            ->assertSet('errorMessage', '状态必须为 enabled 或 disabled。')
            ->call('toggleStatus', $partner->id, 'enabled')
            ->assertSet('notice', '往来单位已启用：SUP-001')
            ->call('edit', $otherPartner->id)
            ->assertSet('errorMessage', 'Partner ['.$otherPartner->id.'] was not found.')
            ->call('delete', $otherPartner->id)
            ->assertSet('errorMessage', 'Partner ['.$otherPartner->id.'] was not found.');

        $this->assertSame('enabled', $partner->refresh()->status);

        $component->call('delete', $partner->id)
            ->assertSet('notice', '往来单位已删除：SUP-001')
            ->call('delete', $partner->id)
            ->assertSet('errorMessage', 'Partner ['.$partner->id.'] was not found.');

        $this->assertSame(0, PartnerMaster::query()->where('tenant_id', $tenant->id)->where('code', 'SUP-001')->count());
        $this->assertSame('enabled', $otherPartner->refresh()->status);
        $this->assertNotNull(OperationLog::query()->where('action', 'partner.create')->orderByDesc('id')->first());
        $this->assertNotNull(OperationLog::query()->where('action', 'partner.delete')->orderByDesc('id')->first());
    }

    public function test_work_calendar_admin_filters_upserts_validates_and_deletes_slots(): void
    {
        $tenant = $this->makeTenant(['status' => 'active']);
        $other = $this->makeTenant(['status' => 'active']);
        $admin = $this->systemAdmin($tenant);
        $otherAdmin = $this->systemAdmin($other);

        Livewire::actingAs($otherAdmin, 'admin')
            ->test(WorkCalendarAdmin::class)
            ->set('date', '2026-10-01')
            ->set('shiftCode', 'day')
            ->set('note', '其他租户')
            ->call('save')
            ->assertSet('notice', '工作日历已保存：2026-10-01 / day');

        $otherRow = WorkCalendar::query()->where('tenant_id', $other->id)->sole();

        $component = Livewire::actingAs($admin, 'admin')
            ->test(WorkCalendarAdmin::class)
            ->assertDontSee('其他租户')
            ->set('date', '2026-10-01')
            ->set('isWorkday', true)
            ->set('shiftCode', 'day')
            ->set('startTime', '09:00')
            ->set('endTime', '18:00')
            ->set('availableHours', '8')
            ->set('note', '国庆值班')
            ->call('save')
            ->assertSet('notice', '工作日历已保存：2026-10-01 / day');

        $row = WorkCalendar::query()
            ->where('tenant_id', $tenant->id)
            ->where('date', '2026-10-01')
            ->sole();
        $this->assertTrue((bool) $row->is_workday);
        $this->assertStringStartsWith('09:00', (string) $row->start_time);
        $this->assertStringStartsWith('18:00', (string) $row->end_time);
        $this->assertSame(8.0, (float) $row->available_hours);
        $this->assertSame('国庆值班', $row->note);

        $this->actingAs($admin, 'admin')
            ->get('/admin/work-calendar?from=2026-10-01&to=2026-10-31')
            ->assertOk()
            ->assertSee('2026-10-01')
            ->assertSee('day')
            ->assertSee('09:00')
            ->assertSee('18:00')
            ->assertSee('国庆值班')
            ->assertSee('工作日')
            ->assertDontSee('其他租户');

        $component->call('newEntry')
            ->set('date', '2026-11-02')
            ->set('isWorkday', true)
            ->set('shiftCode', 'night')
            ->set('startTime', '')
            ->set('endTime', '')
            ->set('availableHours', '8')
            ->set('formDeptId', '5')
            ->set('note', '夜班')
            ->call('save')
            ->assertSet('notice', '工作日历已保存：2026-11-02 / night')
            ->set('from', '2026-11-01')
            ->set('to', '2026-11-30')
            ->assertSee('2026-11-02')
            ->assertSee('夜班')
            ->assertDontSee('2026-10-01')
            ->set('from', '')
            ->set('to', '')
            ->set('filterDeptId', '5')
            ->assertSee('2026-11-02')
            ->assertDontSee('2026-10-01')
            ->call('resetFilters')
            ->assertSee('2026-10-01')
            ->set('from', '2026-12-01')
            ->set('to', '2026-11-01')
            ->assertSee('from date must not be after to date.')
            ->call('resetFilters')
            ->call('edit', $row->id)
            ->assertSet('editingId', $row->id)
            ->assertSet('date', '2026-10-01')
            ->assertSet('startTime', '09:00')
            ->set('isWorkday', false)
            ->set('availableHours', '7.5')
            ->set('note', '调休')
            ->call('save')
            ->assertSet('notice', '工作日历已保存：2026-10-01 / day');

        $row->refresh();
        $this->assertFalse((bool) $row->is_workday);
        $this->assertSame(7.5, (float) $row->available_hours);
        $this->assertSame('调休', $row->note);
        $this->assertSame(1, WorkCalendar::query()
            ->where('tenant_id', $tenant->id)
            ->where('date', '2026-10-01')
            ->where('shift_code', 'day')
            ->count());

        $component->call('newEntry')
            ->set('date', '2026-13-40')
            ->set('shiftCode', 'day')
            ->call('save')
            ->assertSet('errorMessage', 'date date [2026-13-40] is invalid.')
            ->set('date', '2026-10-02')
            ->set('startTime', '09:00')
            ->set('endTime', '')
            ->call('save')
            ->assertSet('errorMessage', 'start_time and end_time must be provided together.')
            ->set('startTime', '')
            ->set('shiftCode', 'bad shift')
            ->call('save')
            ->assertSet('errorMessage', fn (mixed $message): bool => is_string($message) && str_contains($message, 'shift_code'))
            ->set('shiftCode', 'day')
            ->set('availableHours', '25')
            ->call('save')
            ->assertSet('errorMessage', 'available_hours must be between 0 and 24.')
            ->call('edit', $otherRow->id)
            ->assertSet('errorMessage', '工作日历记录不存在。')
            ->call('delete', $otherRow->id)
            ->assertSet('errorMessage', 'Work calendar entry ['.$otherRow->id.'] was not found.');

        $component->call('delete', $row->id)
            ->assertSet('notice', '工作日历记录已删除。')
            ->call('delete', $row->id)
            ->assertSet('errorMessage', 'Work calendar entry ['.$row->id.'] was not found.');

        $this->assertSame(0, WorkCalendar::query()->whereKey($row->id)->count());
        $this->assertSame(1, WorkCalendar::query()->where('tenant_id', $other->id)->count());
        $this->assertNotNull(OperationLog::query()->where('action', 'work_calendar.upsert')->orderByDesc('id')->first());
        $this->assertNotNull(OperationLog::query()->where('action', 'work_calendar.delete')->orderByDesc('id')->first());
    }
}
