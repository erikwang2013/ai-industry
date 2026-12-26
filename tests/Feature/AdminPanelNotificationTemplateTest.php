<?php

namespace Tests\Feature;

use App\Filament\Pages\NotificationTemplateAdmin;
use App\Models\NotificationOutbox;
use App\Models\NotificationTemplate;
use App\Models\OperationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\TenantWizardFixtures;
use Tests\TestCase;

class AdminPanelNotificationTemplateTest extends TestCase
{
    use RefreshDatabase;
    use TenantWizardFixtures;

    public function test_template_admin_creates_versions_toggles_and_validates(): void
    {
        $tenant = $this->makeTenant(['status' => 'active']);
        $other = $this->makeTenant(['status' => 'active']);
        $admin = $this->systemAdmin($tenant);
        $otherAdmin = $this->systemAdmin($other);

        Livewire::actingAs($otherAdmin, 'admin')
            ->test(NotificationTemplateAdmin::class)
            ->set('formCode', 'order.approved')
            ->set('formTitle', 'OtherTenantTitle')
            ->set('formBody', 'Other body')
            ->call('save')
            ->assertSet('notice', '通知模板已保存：order.approved v1');

        $otherTemplate = NotificationTemplate::query()->where('tenant_id', $other->id)->sole();

        $component = Livewire::actingAs($admin, 'admin')
            ->test(NotificationTemplateAdmin::class)
            ->assertDontSee('OtherTenantTitle')
            ->set('formCode', 'order.approved')
            ->set('formChannel', 'inapp')
            ->set('formTitle', '')
            ->set('formBody', '')
            ->set('formSchema', '{bad')
            ->call('save')
            ->assertSet('errorMessage', '变量定义必须是合法 JSON 对象。')
            ->set('formSchema', '["a"]')
            ->call('save')
            ->assertSet('errorMessage', '变量定义必须是 JSON 对象（键为变量名）。')
            ->set('formSchema', '{"title":{"type":"string","required":true},"order_no":{"type":"string","required":true}}')
            ->call('save')
            ->assertSet('errorMessage', 'title_template must not be empty.')
            ->set('formTitle', '{{title}}')
            ->set('formBody', 'Order {{order_no}} approved.')
            ->set('formPackId', '')
            ->set('formEnabled', true)
            ->call('save')
            ->assertSet('notice', '通知模板已保存：order.approved v1');

        $v1 = NotificationTemplate::query()
            ->where('tenant_id', $tenant->id)
            ->where('template_code', 'order.approved')
            ->where('channel', 'inapp')
            ->sole();
        $this->assertSame(1, $v1->version);
        $this->assertTrue((bool) $v1->enabled);

        $component->call('edit', $v1->id)
            ->assertSet('editingId', $v1->id)
            ->assertSet('formCode', 'order.approved')
            ->assertSet('formChannel', 'inapp')
            ->assertSet('formTitle', '{{title}}')
            ->assertSet('formBody', 'Order {{order_no}} approved.')
            ->assertSet('testCode', 'order.approved')
            ->set('formTitle', 'New {{title}}')
            ->call('save')
            ->assertSet('notice', '通知模板已保存：order.approved v2')
            ->assertSet('editingId', 0);

        $versions = NotificationTemplate::query()
            ->where('tenant_id', $tenant->id)
            ->where('template_code', 'order.approved')
            ->orderBy('version')
            ->get();
        $this->assertCount(2, $versions);
        $this->assertFalse((bool) $versions[0]->enabled);
        $v2 = $versions[1];
        $this->assertSame(2, $v2->version);
        $this->assertSame('New {{title}}', $v2->title_template);
        $this->assertTrue((bool) $v2->enabled);

        $component->call('toggle', $v2->id)
            ->assertSet('notice', '通知模板已停用。');
        $this->assertFalse((bool) $v2->refresh()->enabled);

        $component->set('testCode', 'order.approved')
            ->call('sendTest')
            ->assertSet('errorMessage', 'Notification template [order.approved] is disabled.')
            ->call('toggle', $v2->id)
            ->assertSet('notice', '通知模板已启用。');
        $this->assertTrue((bool) NotificationTemplate::query()->findOrFail($v2->id)->enabled);

        $component->call('edit', $otherTemplate->id)
            ->assertSet('errorMessage', '通知模板不存在。')
            ->call('toggle', $otherTemplate->id)
            ->assertSet('errorMessage', '通知模板不存在。')
            ->set('filterChannel', 'inapp')
            ->set('filterEnabled', '1')
            ->assertSee('order.approved')
            ->assertSee('v2')
            ->assertDontSee('OtherTenantTitle')
            ->set('filterCode', 'nope.tpl')
            ->assertSee('暂无通知模板。')
            ->call('resetFilters')
            ->assertSee('order.approved')
            ->assertSee('v2');

        $this->assertNotNull(OperationLog::query()->where('action', 'notification_template.create')->orderByDesc('id')->first());
        $this->assertNotNull(OperationLog::query()->where('action', 'notification_template.update')->orderByDesc('id')->first());
        $this->assertNotNull(OperationLog::query()->where('action', 'notification_template.disable')->orderByDesc('id')->first());
        $this->assertNotNull(OperationLog::query()->where('action', 'notification_template.enable')->orderByDesc('id')->first());
        $this->assertTrue((bool) $otherTemplate->refresh()->enabled);
    }

    public function test_template_admin_test_send_writes_outbox_and_audit_without_leaking_vars(): void
    {
        $tenant = $this->makeTenant(['status' => 'active']);
        $other = $this->makeTenant(['status' => 'active']);
        $admin = $this->systemAdmin($tenant);

        Livewire::actingAs($admin, 'admin')
            ->test(NotificationTemplateAdmin::class)
            ->set('formCode', 'order.approved')
            ->set('formChannel', 'inapp')
            ->set('formTitle', '{{title}}')
            ->set('formBody', 'Order {{order_no}} approved.')
            ->set('formSchema', '{"title":{"type":"string","required":true},"order_no":{"type":"string","required":true}}')
            ->call('save')
            ->assertSet('notice', '通知模板已保存：order.approved v1');

        $component = Livewire::actingAs($admin, 'admin')
            ->test(NotificationTemplateAdmin::class)
            ->set('testCode', '')
            ->call('sendTest')
            ->assertSet('errorMessage', '请输入模板编码。')
            ->set('testCode', 'missing.tpl')
            ->call('sendTest')
            ->assertSet('errorMessage', 'Notification template [missing.tpl] not found.')
            ->set('testCode', 'order.approved')
            ->set('testChannel', 'fax')
            ->call('sendTest')
            ->assertSet('errorMessage', '测试渠道无效。')
            ->set('testChannel', 'inapp')
            ->set('testVars', '{bad')
            ->call('sendTest')
            ->assertSet('errorMessage', '测试变量必须是合法 JSON 对象。')
            ->set('testVars', '["a"]')
            ->call('sendTest')
            ->assertSet('errorMessage', '测试变量必须是 JSON 对象（键为变量名）。')
            ->set('testVars', '{}')
            ->call('sendTest', 'order.approved')
            ->assertSet('notice', fn (mixed $notice): bool => is_string($notice) && str_starts_with($notice, '测试通知已发送：inapp'))
            ->assertSet('testResult', fn (mixed $result): bool => is_array($result)
                && ($result['template_code'] ?? null) === 'order.approved'
                && ($result['channels'] ?? null) === ['inapp']
                && count($result['outbox_ids'] ?? []) === 1
                && count($result['notifications'] ?? []) === 1);

        $firstId = (int) NotificationOutbox::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('id')
            ->value('id');
        $first = NotificationOutbox::query()->findOrFail($firstId);
        $this->assertSame('admin.test', $first->rule_id);
        $this->assertSame('inapp', $first->channel);
        $this->assertSame('delivered', $first->status);
        $this->assertSame($admin->id, (int) $first->recipient_id);
        $this->assertSame('Test', $first->payload['title'] ?? null);
        $this->assertSame('Order Test approved.', $first->payload['body'] ?? null);

        $component->set('testVars', '{"title":"Custom Title","order_no":"SO-7","password":"top-secret-pw"}')
            ->call('sendTest', 'order.approved')
            ->assertSet('notice', fn (mixed $notice): bool => is_string($notice) && str_starts_with($notice, '测试通知已发送：inapp'))
            ->assertDontSee('top-secret-pw')
            ->assertDontSee('Custom Title');

        $second = NotificationOutbox::query()
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('id')
            ->firstOrFail();
        $this->assertSame('Custom Title', $second->payload['title'] ?? null);
        $this->assertSame('Order SO-7 approved.', $second->payload['body'] ?? null);
        $vars = $second->payload['vars'] ?? [];
        $this->assertIsArray($vars);
        $this->assertSame('SO-7', $vars['order_no'] ?? null);
        $this->assertSame('***', $vars['password'] ?? null);

        $log = OperationLog::query()
            ->where('action', 'notification_template.test')
            ->orderByDesc('id')
            ->firstOrFail();
        $this->assertSame($tenant->id, $log->tenant_id);
        $this->assertSame($admin->id, $log->actor_id);
        $this->assertSame('order.approved', $log->object_id);
        $this->assertIsArray($log->after_json);
        $this->assertContains('password', $log->after_json['variable_keys'] ?? []);
        $encoded = (string) json_encode($log->after_json);
        $this->assertStringNotContainsString('top-secret-pw', $encoded);
        $this->assertStringNotContainsString('Custom Title', $encoded);

        $this->assertSame(0, NotificationOutbox::query()->where('tenant_id', $other->id)->count());
    }
}
