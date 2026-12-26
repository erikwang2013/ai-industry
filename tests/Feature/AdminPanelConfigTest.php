<?php

namespace Tests\Feature;

use App\Domain\Config\ConfigService;
use App\Filament\Pages\AgentRunAdmin;
use App\Filament\Pages\DictionaryAdmin;
use App\Filament\Pages\NotificationTemplateAdmin;
use App\Filament\Pages\PartnerAdmin;
use App\Filament\Pages\SystemConfig;
use App\Filament\Pages\WorkCalendarAdmin;
use App\Models\AgentRun;
use App\Models\DictionaryItem;
use App\Models\OperationLog;
use App\Models\SysConfig;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\TenantWizardFixtures;
use Tests\TestCase;

class AdminPanelConfigTest extends TestCase
{
    use RefreshDatabase;
    use TenantWizardFixtures;

    public function test_config_pages_enforce_read_permission_and_write_guard(): void
    {
        $tenant = $this->makeTenant(['status' => 'active']);
        $reader = $this->configReader($tenant);
        $operator = $this->operatorUser($tenant);
        $admin = $this->systemAdmin($tenant);
        $platform = $this->platformAdmin();

        $paths = [
            '/admin/system-config',
            '/admin/dictionaries',
            '/admin/partners',
            '/admin/work-calendar',
            '/admin/notification-templates',
            '/admin/agent-runs',
        ];

        foreach ($paths as $path) {
            $this->actingAs($reader, 'admin')->get($path)->assertOk();
            $this->actingAs($operator, 'admin')->get($path)->assertForbidden();
            $this->actingAs($platform, 'admin')->get($path)->assertForbidden();
        }

        $this->actingAs($admin, 'admin')->get('/admin/system-config')->assertOk()->assertSee('系统参数');
        $this->actingAs($admin, 'admin')->get('/admin/agent-runs')->assertOk()->assertSee('Agent 运行记录');

        Livewire::actingAs($reader, 'admin')
            ->test(SystemConfig::class)
            ->set('editKey', 'notification.custom')
            ->set('editValue', '{"a":1}')
            ->call('save')
            ->assertSet('errorMessage', '无权限执行该操作。');

        Livewire::actingAs($reader, 'admin')
            ->test(DictionaryAdmin::class)
            ->set('dictCode', 'priority')
            ->set('editItemCode', 'high')
            ->set('editItemLabel', '高')
            ->call('saveItem')
            ->assertSet('errorMessage', '无权限执行该操作。');

        Livewire::actingAs($reader, 'admin')
            ->test(PartnerAdmin::class)
            ->set('formCode', 'SUP-R')
            ->set('formName', '只读')
            ->call('save')
            ->assertSet('errorMessage', '无权限执行该操作。');

        Livewire::actingAs($reader, 'admin')
            ->test(WorkCalendarAdmin::class)
            ->set('date', '2026-10-01')
            ->set('shiftCode', 'day')
            ->call('save')
            ->assertSet('errorMessage', '无权限执行该操作。');

        Livewire::actingAs($reader, 'admin')
            ->test(NotificationTemplateAdmin::class)
            ->set('formCode', 'ro.tpl')
            ->set('formTitle', '标题')
            ->set('formBody', '正文')
            ->call('save')
            ->assertSet('errorMessage', '无权限执行该操作。')
            ->set('testCode', 'ro.tpl')
            ->call('sendTest')
            ->assertSet('errorMessage', '无权限执行该操作。');

        $this->assertSame(0, SysConfig::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, DictionaryItem::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, AgentRun::query()->count());
        $this->assertDatabaseCount('partner_master', 0);
        $this->assertDatabaseCount('work_calendar', 0);
        $this->assertDatabaseCount('notification_template', 0);
    }

    public function test_system_config_lists_masked_values_version_edits_and_delegates_llm(): void
    {
        $tenant = $this->makeTenant(['status' => 'active']);
        $other = $this->makeTenant(['status' => 'active']);
        $admin = $this->systemAdmin($tenant);
        $configs = app(ConfigService::class);

        $configs->set($tenant->id, 'tenant', null, 'notification.custom', [
            'api_key' => 'sk-secret-123',
            'nested' => ['password' => 'p@ss-secret', 'visible' => 'ok-value'],
            'channel' => 'sms',
        ], null, '脱敏测试');

        $configs->set($tenant->id, 'tenant', null, 'llm.default_provider', 'local_llm');
        $configs->set($tenant->id, 'tenant', null, 'llm.providers', [
            'local_llm' => [
                'protocol' => 'openai',
                'base_url' => 'https://llm.example.test/v1',
                'model' => 'demo-model',
                'enabled' => true,
                'api_key' => 'enc:v1:top-secret-ciphertext',
            ],
        ]);

        $otherRow = $configs->set($other->id, 'tenant', null, 'threshold.other_days', 5);

        $this->actingAs($admin, 'admin')
            ->get('/admin/system-config')
            ->assertOk()
            ->assertSee('notification.custom')
            ->assertSee('[REDACTED]')
            ->assertSee('ok-value')
            ->assertDontSee('sk-secret-123')
            ->assertDontSee('p@ss-secret')
            ->assertSee('[LLM 配置已隐藏]')
            ->assertDontSee('top-secret-ciphertext')
            ->assertSee('LLM 配置只读')
            ->assertSee('local_llm')
            ->assertSee('demo-model')
            ->assertSee('openai')
            ->assertSee('****');

        $row = SysConfig::query()
            ->where('tenant_id', $tenant->id)
            ->where('config_key', 'notification.custom')
            ->sole();
        $llmRow = SysConfig::query()
            ->where('tenant_id', $tenant->id)
            ->where('config_key', 'llm.default_provider')
            ->sole();

        Livewire::actingAs($admin, 'admin')
            ->test(SystemConfig::class)
            ->call('selectRow', $row->id)
            ->assertSet('editKey', 'notification.custom')
            ->assertSet('editScope', 'tenant')
            ->assertSet('editValue', fn (mixed $value): bool => is_string($value) && str_contains($value, '[REDACTED]'))
            ->assertSee('[REDACTED]')
            ->call('save')
            ->assertSet('errorMessage', '参数值包含已脱敏字段，请填写完整的新值。')
            ->set('editValue', '{bad')
            ->call('save')
            ->assertSet('errorMessage', '参数值必须是合法 JSON（数字、字符串、对象或数组）。')
            ->set('editValue', '{"channel":"email"}')
            ->set('editDescription', '新说明')
            ->set('editEffectiveAt', '2027-01-01 00:00:00')
            ->call('save')
            ->assertSet('notice', '系统参数已保存：notification.custom')
            ->assertSet('editingId', null)
            ->set('editKey', 'llm.default_provider')
            ->set('editValue', '""')
            ->call('save')
            ->assertSet('errorMessage', 'LLM 配置请通过 LLM 配置接口管理。')
            ->call('selectRow', $llmRow->id)
            ->assertSet('errorMessage', 'LLM 配置请通过 LLM 配置接口管理。')
            ->call('selectRow', $otherRow->id)
            ->assertSet('errorMessage', '系统参数不存在。');

        $updated = $row->refresh();
        $this->assertSame(['channel' => 'email'], $updated->value_json);
        $this->assertSame(2, $updated->version);
        $this->assertSame('新说明', $updated->description);
        $this->assertSame('2027-01-01', $updated->effective_at?->format('Y-m-d'));
        $this->assertSame($admin->id, (int) $updated->updated_by);

        $log = OperationLog::query()->where('action', 'config.set')->orderByDesc('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($tenant->id, $log->tenant_id);
        $this->assertSame($admin->id, $log->actor_id);

        Livewire::actingAs($admin, 'admin')
            ->test(SystemConfig::class)
            ->set('editKey', 'threshold.purchase_remind_days')
            ->set('editValue', '3')
            ->call('save')
            ->assertSet('notice', '系统参数已保存：threshold.purchase_remind_days')
            ->set('editKey', 'foo.bar')
            ->set('editValue', '1')
            ->call('save')
            ->assertSet('errorMessage', fn (mixed $message): bool => is_string($message) && str_contains($message, 'Unknown config key prefix'))
            ->set('editKey', 'threshold.bad_type')
            ->set('editValue', '"text"')
            ->call('save')
            ->assertSet('errorMessage', fn (mixed $message): bool => is_string($message) && str_contains($message, '[threshold.bad_type]'))
            ->set('prefix', 'threshold.')
            ->assertSee('threshold.purchase_remind_days')
            ->assertDontSee('notification.custom')
            ->call('resetFilters')
            ->assertSet('prefix', '')
            ->assertSee('notification.custom');

        $this->assertDatabaseHas('sys_config', [
            'tenant_id' => $tenant->id,
            'config_key' => 'threshold.purchase_remind_days',
            'version' => 1,
        ]);
    }

    public function test_dictionary_admin_manages_items_and_enforces_protection(): void
    {
        $tenant = $this->makeTenant(['status' => 'active']);
        $other = $this->makeTenant(['status' => 'active']);
        $admin = $this->systemAdmin($tenant);

        $protected = DictionaryItem::create([
            'tenant_id' => $tenant->id,
            'dict_code' => 'priority',
            'item_code' => 'urgent',
            'item_label' => '紧急',
            'sort' => 0,
            'status' => 'enabled',
            'source' => 'base',
            'pack_id' => null,
            'referenced_count' => 0,
        ]);

        DictionaryItem::create([
            'tenant_id' => $other->id,
            'dict_code' => 'priority',
            'item_code' => 'other_tenant_item',
            'item_label' => '其他租户',
            'sort' => 1,
            'status' => 'enabled',
            'source' => 'tenant_override',
            'pack_id' => null,
            'referenced_count' => 0,
        ]);

        $component = Livewire::actingAs($admin, 'admin')
            ->test(DictionaryAdmin::class)
            ->set('dictCode', 'priority')
            ->assertSee('urgent')
            ->assertSee('base')
            ->assertDontSee('other_tenant_item')
            ->call('newItem')
            ->set('editItemCode', 'high')
            ->set('editItemLabel', '高')
            ->set('editSort', '2')
            ->set('editStatus', 'enabled')
            ->call('saveItem')
            ->assertSet('notice', '字典项已保存：priority.high')
            ->call('newItem')
            ->set('editItemCode', 'low')
            ->set('editItemLabel', '低')
            ->set('editSort', '9')
            ->set('editStatus', 'disabled')
            ->call('saveItem')
            ->assertSet('notice', '字典项已保存：priority.low');

        $component->assertSee('high')->assertDontSee('低');

        $component->set('includeDisabled', true)
            ->assertSee('low')
            ->call('editItem', 'high')
            ->assertSet('editingExisting', true)
            ->assertSet('editItemLabel', '高')
            ->set('editItemCode', 'SHOULD_NOT_CHANGE')
            ->set('editItemLabel', '高优先级')
            ->call('saveItem')
            ->assertSet('notice', '字典项已保存：priority.high')
            ->call('disableItem', 'high')
            ->assertSet('notice', '字典项已停用：high')
            ->call('newItem')
            ->set('editItemCode', 'temp')
            ->set('editItemLabel', '临时')
            ->call('saveItem')
            ->assertSet('notice', '字典项已保存：priority.temp')
            ->call('deleteItem', 'temp')
            ->assertSet('notice', '字典项已删除：temp')
            ->call('deleteItem', 'urgent')
            ->assertSet('errorMessage', fn (mixed $message): bool => is_string($message) && str_contains($message, 'from source [base] cannot be deleted'))
            ->call('disableItem', 'urgent')
            ->assertSet('notice', '字典项已停用：urgent')
            ->call('disableItem', 'missing')
            ->assertSet('errorMessage', fn (mixed $message): bool => is_string($message) && str_contains($message, 'was not found for tenant'))
            ->call('editItem', 'missing')
            ->assertSet('errorMessage', '字典项不存在。')
            ->set('dictCode', '1bad')
            ->set('editingExisting', false)
            ->set('editItemCode', 'x')
            ->set('editItemLabel', 'X')
            ->call('saveItem')
            ->assertSet('errorMessage', fn (mixed $message): bool => is_string($message) && str_contains($message, 'Dictionary code [1bad] is invalid'))
            ->set('dictCode', 'priority')
            ->set('editSort', 'abc')
            ->call('saveItem')
            ->assertSet('errorMessage', '排序必须为整数。')
            ->set('editSort', '1')
            ->set('editStatus', 'weird')
            ->call('saveItem')
            ->assertSet('errorMessage', '状态必须为 enabled 或 disabled。');

        $this->assertDatabaseHas('dictionary_item', [
            'tenant_id' => $tenant->id,
            'dict_code' => 'priority',
            'item_code' => 'high',
            'item_label' => '高优先级',
            'status' => 'disabled',
            'source' => 'tenant_override',
        ]);
        $this->assertSame('disabled', $protected->refresh()->status);
        $this->assertSame('enabled', DictionaryItem::query()
            ->where('tenant_id', $other->id)
            ->where('item_code', 'other_tenant_item')
            ->value('status'));
    }

    public function test_agent_run_page_lists_filters_details_redacted_payloads_and_empty_state(): void
    {
        $tenant = $this->makeTenant(['status' => 'active']);
        $other = $this->makeTenant(['status' => 'active']);
        $admin = $this->systemAdmin($tenant);

        $this->actingAs($admin, 'admin')
            ->get('/admin/agent-runs')
            ->assertOk()
            ->assertSee('Agent 运行记录')
            ->assertSee('暂无 Agent 运行记录。');

        $run = $this->makeRun($tenant, [
            'agent_code' => 'weekly_report',
            'input_summary' => ['customer_phone' => '13800138000', 'prompt' => 'hello prompt'],
            'output_json' => ['summary' => 'done', 'api_key' => 'sk-agent-secret'],
            'feedback_type' => 'accept',
            'feedback_note' => '有帮助',
        ]);
        $failed = $this->makeRun($tenant, [
            'agent_code' => 'daily_digest',
            'status' => 'failed',
            'error' => 'upstream timeout',
            'feedback_type' => 'reject',
            'feedback_note' => '不准确',
            'token_input' => 4,
            'token_output' => 0,
            'cost' => '0.0000',
        ]);
        $otherRun = $this->makeRun($other, ['agent_code' => 'other_tenant_agent']);

        $this->actingAs($admin, 'admin')
            ->get('/admin/agent-runs')
            ->assertOk()
            ->assertSee('weekly_report')
            ->assertSee('daily_digest')
            ->assertSee('accept')
            ->assertSee('reject')
            ->assertDontSee('other_tenant_agent')
            ->assertSee('共 2 条');

        Livewire::actingAs($admin, 'admin')
            ->test(AgentRunAdmin::class)
            ->assertSee('weekly_report')
            ->call('select', $run->id)
            ->assertSet('detail', fn (mixed $detail): bool => is_array($detail) && ($detail['id'] ?? null) === $run->id)
            ->assertSee('运行详情 #'.$run->id)
            ->assertSee('hello prompt')
            ->assertSee('done')
            ->assertSee('[REDACTED]')
            ->assertDontSee('13800138000')
            ->assertDontSee('sk-agent-secret')
            ->assertSee('有帮助')
            ->assertSee('0.0123')
            ->call('closeDetail')
            ->assertSet('detail', null)
            ->assertDontSee('运行详情 #')
            ->call('select', $otherRun->id)
            ->assertSet('detail', null)
            ->assertSet('errorMessage', 'Agent 运行记录不存在。')
            ->call('select', $failed->id)
            ->assertSee('upstream timeout')
            ->assertSee('不准确')
            ->call('closeDetail')
            ->set('filterAgent', 'daily_digest')
            ->assertSee('daily_digest')
            ->assertDontSee('weekly_report')
            ->call('resetFilters')
            ->set('filterStatus', 'failed')
            ->assertSee('daily_digest')
            ->assertDontSee('weekly_report')
            ->call('resetFilters')
            ->set('filterFeedback', 'accept')
            ->assertSee('weekly_report')
            ->assertDontSee('daily_digest')
            ->set('filterFeedback', 'none')
            ->assertSee('暂无 Agent 运行记录。');
    }

    private function configReader(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'domain_admin', [
            'permissions' => [
                'archetype_defaults' => false,
                'admin' => [
                    'config' => ['read'],
                    'notification' => ['read'],
                ],
            ],
        ]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeRun(SysTenant $tenant, array $overrides = []): AgentRun
    {
        return AgentRun::create(array_merge([
            'tenant_id' => $tenant->id,
            'agent_code' => 'weekly_report',
            'trigger_type' => 'manual',
            'trigger_source' => 'admin',
            'model' => 'qwen-max',
            'prompt_version' => 'v1',
            'input_summary' => ['prompt' => 'hello'],
            'output_json' => ['summary' => 'done'],
            'report_type' => 'weekly',
            'status' => 'succeeded',
            'error' => null,
            'token_input' => 10,
            'token_output' => 20,
            'cost' => '0.0123',
            'feedback_type' => null,
            'feedback_note' => null,
            'started_at' => '2026-10-01 09:00:00',
            'finished_at' => '2026-10-01 09:00:05',
        ], $overrides));
    }
}
