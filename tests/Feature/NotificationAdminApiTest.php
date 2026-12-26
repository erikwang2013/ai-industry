<?php

namespace Tests\Feature;

use App\Domain\Notification\TemplateService;
use App\Models\NotificationOutbox;
use App\Models\NotificationTemplate;
use App\Models\OperationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\NotificationFixtures;
use Tests\Support\RbacFixtures;
use Tests\Support\RecordingNotificationChannel;
use Tests\TestCase;

class NotificationAdminApiTest extends TestCase
{
    use NotificationFixtures;
    use RbacFixtures;
    use RefreshDatabase;

    public function test_admin_template_endpoints_require_auth_and_permissions(): void
    {
        $base = '/api/v1/admin/notification-templates';
        $payload = [
            'template_code' => 'auth.test',
            'channel' => 'inapp',
            'title_template' => 'Title',
            'body_template' => 'Body',
            'variables_schema' => [],
        ];

        $this->getJson($base)->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson($base, $payload)->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->putJson($base.'/auth.test', ['title_template' => 'X'])->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson($base.'/auth.test/test')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');

        $tenant = $this->makeTenant();
        $noRole = $this->makeUser($tenant);
        $executive = $this->executive($tenant);
        $observer = $this->makeUserWithRole($tenant, 'observer')[0];

        $this->asUser($noRole)->getJson($base)->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($noRole)->postJson($base, $payload)->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($noRole)->putJson($base.'/auth.test', ['title_template' => 'X'])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($noRole)->postJson($base.'/auth.test/test')->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $deniedPermissions = OperationLog::query()->where('action', 'access')->where('result', 'denied')
            ->where('actor_id', $noRole->id)->get()
            ->map(fn (OperationLog $log): string => is_array($log->after_json) ? (string) ($log->after_json['permission'] ?? '') : '')
            ->all();
        $this->assertContains('admin:notification:read', $deniedPermissions);
        $this->assertContains('admin:notification:write', $deniedPermissions);

        $this->asUser($executive)->getJson($base)->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($executive)->postJson($base, $payload)->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($observer)->getJson($base)->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($observer)->postJson($base, $payload)->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $readOnlyRole = $this->makeRole($tenant, 'domain_admin', ['permissions' => ['admin' => ['notification' => ['read']]]]);
        $reader = $this->makeUser($tenant);
        $this->assignRole($reader, $readOnlyRole);
        $this->asUser($reader)->getJson($base)->assertOk()->assertJsonPath('code', 0);
        $this->asUser($reader)->postJson($base, $payload)->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $admin = $this->admin($tenant);
        $created = $this->asUser($admin)->postJson($base, $payload);
        $created->assertStatus(201)->assertJsonPath('code', 0);

        $this->asUser($admin)->getJson($base)->assertOk()->assertJsonPath('data.total', 1);
        $this->asUser($admin)->putJson($base.'/auth.test', ['title_template' => 'Title v2'])
            ->assertOk()->assertJsonPath('data.version', 2);
        $this->asUser($admin)->postJson($base.'/auth.test/test')
            ->assertOk()->assertJsonPath('data.template_code', 'auth.test');
    }

    public function test_admin_can_create_list_and_validate_templates_with_tenant_isolation(): void
    {
        $tenant = $this->makeTenant();
        $otherTenant = $this->makeTenant();
        $admin = $this->admin($tenant);
        $otherAdmin = $this->admin($otherTenant);
        $base = '/api/v1/admin/notification-templates';

        $created = $this->asUser($admin)->postJson($base, [
            'template_code' => 'order.approved',
            'pack_id' => 'mold_pack',
            'channel' => 'inapp',
            'title_template' => 'Approval {{title}}',
            'body_template' => 'Order {{order_no}} approved.',
            'variables_schema' => [
                'title' => ['type' => 'string', 'required' => true],
                'order_no' => ['type' => 'string', 'required' => true],
            ],
        ]);
        $created->assertStatus(201)
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.template_code', 'order.approved')
            ->assertJsonPath('data.pack_id', 'mold_pack')
            ->assertJsonPath('data.channel', 'inapp')
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.variables_schema.order_no.required', true);
        $this->assertSame([
            'id', 'template_code', 'pack_id', 'channel', 'title_template', 'body_template',
            'variables_schema', 'version', 'enabled', 'created_at', 'updated_at',
        ], array_keys((array) $created->json('data')));

        $row = NotificationTemplate::query()->where('template_code', 'order.approved')->firstOrFail();
        $this->assertSame($tenant->id, $row->tenant_id);
        $audit = OperationLog::query()->where('action', 'notification_template.create')->firstOrFail();
        $this->assertSame($tenant->id, $audit->tenant_id);
        $this->assertSame($admin->id, $audit->actor_id);

        $invalidChannel = $this->asUser($admin)->postJson($base, [
            'template_code' => 'bad.channel',
            'channel' => 'fax',
            'title_template' => 'Title',
            'body_template' => 'Body',
        ]);
        $invalidChannel->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $empty = $this->asUser($admin)->postJson($base, [
            'template_code' => 'empty.content',
            'channel' => 'inapp',
            'title_template' => '',
            'body_template' => '',
        ]);
        $empty->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $emptyErrors = $empty->json('errors');
        $this->assertIsArray($emptyErrors);
        $this->assertArrayHasKey('title_template', $emptyErrors);
        $this->assertArrayHasKey('body_template', $emptyErrors);

        $badSchema = $this->asUser($admin)->postJson($base, [
            'template_code' => 'bad.schema',
            'channel' => 'inapp',
            'title_template' => 'Title',
            'body_template' => 'Body {{x}}',
            'variables_schema' => ['x' => ['type' => 'blob', 'required' => 'yes']],
        ]);
        $badSchema->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $schemaErrors = $badSchema->json('errors');
        $this->assertIsArray($schemaErrors);
        $this->assertArrayHasKey('variables_schema.x.type', $schemaErrors);
        $this->assertArrayHasKey('variables_schema.x.required', $schemaErrors);

        $this->asUser($admin)->postJson($base, [
            'template_code' => 'bad.placeholder',
            'channel' => 'inapp',
            'title_template' => 'Title',
            'body_template' => 'Hello {{bad expr}}',
            'variables_schema' => [],
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->asUser($admin)->postJson($base, [
            'template_code' => 'bad code!',
            'channel' => 'inapp',
            'title_template' => 'Title',
            'body_template' => 'Body',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->asUser($admin)->postJson($base, [
            'template_code' => 'order.approved',
            'channel' => 'sms',
            'title_template' => 'Approval SMS',
            'body_template' => 'Order {{order_no}} approved',
            'variables_schema' => ['order_no' => ['type' => 'string', 'required' => true]],
        ])->assertStatus(201)->assertJsonPath('data.version', 1);

        $this->asUser($admin)->postJson($base, [
            'template_code' => 'disabled.tpl',
            'channel' => 'inapp',
            'title_template' => 'Disabled',
            'body_template' => 'Body',
            'enabled' => false,
        ])->assertStatus(201)->assertJsonPath('data.enabled', false);

        $this->asUser($admin)->getJson($base.'?template_code=order.approved')
            ->assertOk()->assertJsonPath('data.total', 2);
        $this->asUser($admin)->getJson($base.'?template_code=order.approved&channel=sms')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.channel', 'sms');
        $this->asUser($admin)->getJson($base.'?enabled=1')
            ->assertOk()->assertJsonPath('data.total', 2);
        $this->asUser($admin)->getJson($base.'?enabled=0')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.template_code', 'disabled.tpl');
        $this->asUser($admin)->getJson($base.'?pack_id=mold_pack')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.template_code', 'order.approved');

        $this->asUser($otherAdmin)->getJson($base)->assertOk()->assertJsonPath('data.total', 0);
        $this->asUser($otherAdmin)->putJson($base.'/order.approved', ['channel' => 'inapp', 'title_template' => 'Hack'])
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->asUser($otherAdmin)->postJson($base.'/order.approved/test')
            ->assertStatus(404)->assertJsonPath('code', 'TEMPLATE_NOT_FOUND');
        $this->assertSame(3, NotificationTemplate::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, NotificationTemplate::query()->where('tenant_id', $otherTenant->id)->count());
    }

    public function test_admin_update_versions_toggles_and_handles_ambiguity(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);
        $base = '/api/v1/admin/notification-templates';
        $service = $this->app->make(TemplateService::class);
        $v1 = $service->create($tenant->id, [
            'template_code' => 'multi.tpl',
            'channel' => 'inapp',
            'title_template' => 'Title {{x}}',
            'body_template' => 'Body {{x}}',
            'variables_schema' => ['x' => ['type' => 'string', 'required' => true]],
        ]);
        $smsV1 = $service->create($tenant->id, [
            'template_code' => 'multi.tpl',
            'channel' => 'sms',
            'title_template' => 'SMS {{x}}',
            'body_template' => 'SMS body {{x}}',
            'variables_schema' => ['x' => ['type' => 'string', 'required' => true]],
        ]);

        $ambiguous = $this->asUser($admin)->putJson($base.'/multi.tpl', ['title_template' => 'New']);
        $ambiguous->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $ambiguousErrors = $ambiguous->json('errors');
        $this->assertIsArray($ambiguousErrors);
        $this->assertArrayHasKey('channel', $ambiguousErrors);

        $v2 = $this->asUser($admin)->putJson($base.'/multi.tpl', [
            'channel' => 'inapp',
            'title_template' => 'Title v2 {{x}}',
            'body_template' => 'Body v2 {{x}}',
        ]);
        $v2->assertOk()
            ->assertJsonPath('data.channel', 'inapp')
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.enabled', true);
        $this->assertNotSame($v1->id, (int) $v2->json('data.id'));
        $this->assertFalse((bool) NotificationTemplate::query()->findOrFail($v1->id)->enabled);
        $this->assertSame(1, OperationLog::query()->where('action', 'notification_template.update')->count());

        $disabled = $this->asUser($admin)->putJson($base.'/multi.tpl', ['channel' => 'inapp', 'enabled' => false]);
        $disabled->assertOk()
            ->assertJsonPath('data.id', (int) $v2->json('data.id'))
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.enabled', false);
        $this->assertSame(1, OperationLog::query()->where('action', 'notification_template.disable')->count());

        $this->asUser($admin)->putJson($base.'/multi.tpl', ['channel' => 'sms', 'body_template' => 'SMS body v2 {{x}}'])
            ->assertOk()
            ->assertJsonPath('data.channel', 'sms')
            ->assertJsonPath('data.version', 2);
        $this->assertFalse((bool) NotificationTemplate::query()->findOrFail($smsV1->id)->enabled);

        $this->asUser($admin)->putJson($base.'/multi.tpl', ['channel' => 'missing'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->putJson($base.'/missing.code', ['channel' => 'inapp', 'title_template' => 'X'])
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->asUser($admin)->putJson($base.'/multi.tpl', ['channel' => 'inapp'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
    }

    public function test_admin_test_send_creates_inapp_and_optional_external_rows(): void
    {
        $tenant = $this->makeTenant();
        $otherTenant = $this->makeTenant();
        $admin = $this->admin($tenant);
        $otherAdmin = $this->admin($otherTenant);
        $this->makeTemplate($tenant, [
            'template_code' => 'order.approved',
            'title_template' => '{{title}}',
            'body_template' => 'Order {{order_no}} approved.',
            'variables_schema' => [
                'title' => ['type' => 'string', 'required' => true],
                'order_no' => ['type' => 'string', 'required' => true],
            ],
        ]);
        $base = '/api/v1/admin/notification-templates';

        $this->asUser($admin)->postJson($base.'/missing.tpl/test')
            ->assertStatus(404)->assertJsonPath('code', 'TEMPLATE_NOT_FOUND');
        $this->asUser($admin)->postJson($base.'/order.approved/test', ['channel' => 'fax'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson($base.'/order.approved/test', ['vars' => 'nope'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $default = $this->asUser($admin)->postJson($base.'/order.approved/test');
        $default->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.template_code', 'order.approved')
            ->assertJsonPath('data.channels', ['inapp'])
            ->assertJsonPath('data.errors', []);
        $this->assertCount(1, (array) $default->json('data.notifications'));
        $this->assertCount(1, (array) $default->json('data.outbox_ids'));
        $firstId = (int) $default->json('data.outbox_ids.0');
        $first = NotificationOutbox::query()->findOrFail($firstId);
        $this->assertSame('admin.test', $first->rule_id);
        $this->assertSame('inapp', $first->channel);
        $this->assertSame('delivered', $first->status);
        $this->assertSame($admin->id, (int) $first->recipient_id);
        $this->assertSame($tenant->id, (int) $first->tenant_id);
        $this->assertNull($first->read_at);
        $this->assertSame('Test', $first->payload['title'] ?? null);
        $this->assertSame('Order Test approved.', $first->payload['body'] ?? null);
        $this->assertTrue($first->payload['mandatory'] ?? false);
        $this->assertTrue($first->payload['urgent'] ?? false);

        $withVars = $this->asUser($admin)->postJson($base.'/order.approved/test', [
            'vars' => ['title' => 'Custom Title', 'order_no' => 'SO-7', 'password' => 'top-secret-pw'],
        ]);
        $withVars->assertOk();
        $this->assertStringNotContainsString('top-secret-pw', (string) $withVars->getContent());
        $this->assertStringNotContainsString('"password"', (string) $withVars->getContent());
        $secondId = (int) $withVars->json('data.outbox_ids.0');
        $second = NotificationOutbox::query()->findOrFail($secondId);
        $this->assertSame('Custom Title', $second->payload['title'] ?? null);
        $this->assertSame('Order SO-7 approved.', $second->payload['body'] ?? null);
        $vars = $second->payload['vars'] ?? [];
        $this->assertIsArray($vars);
        $this->assertSame('SO-7', $vars['order_no'] ?? null);
        $this->assertSame('***', $vars['password'] ?? null);

        $fake = new RecordingNotificationChannel('sms');
        $this->bindFakeChannel($fake);
        $external = $this->asUser($admin)->postJson($base.'/order.approved/test', [
            'channel' => 'sms',
            'vars' => ['title' => 'SMS Title', 'order_no' => 'SO-8'],
        ]);
        $external->assertOk()
            ->assertJsonPath('data.channels', ['inapp', 'sms'])
            ->assertJsonPath('data.errors', []);
        $this->assertCount(2, (array) $external->json('data.outbox_ids'));
        $this->assertCount(2, (array) $external->json('data.notifications'));
        $smsId = (int) $external->json('data.outbox_ids.1');
        $sms = NotificationOutbox::query()->findOrFail($smsId);
        $this->assertSame('sms', $sms->channel);
        $this->assertSame('admin.test', $sms->rule_id);
        $this->assertSame('pending', $sms->status);
        $this->assertSame($admin->id, (int) $sms->recipient_id);
        $this->assertNull($sms->sent_at);
        $this->assertSame([], $fake->sent);
        $this->assertSame(4, NotificationOutbox::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, NotificationOutbox::query()->where('tenant_id', $otherTenant->id)->count());

        $logs = OperationLog::query()->where('action', 'notification_template.test')->get();
        $this->assertCount(3, $logs);
        $log = $logs->first(function (OperationLog $entry): bool {
            return $entry->object_id === 'order.approved'
                && is_array($entry->after_json)
                && in_array('password', $entry->after_json['variable_keys'] ?? [], true);
        });
        $this->assertNotNull($log);
        $this->assertSame($tenant->id, $log->tenant_id);
        $this->assertSame($admin->id, $log->actor_id);
        $this->assertIsArray($log->after_json);
        $this->assertStringNotContainsString('top-secret-pw', (string) json_encode($log->after_json));
        $this->assertStringNotContainsString('Custom Title', (string) json_encode($log->after_json));

        $this->asUser($admin)->putJson($base.'/order.approved', ['channel' => 'inapp', 'enabled' => false])
            ->assertOk()->assertJsonPath('data.enabled', false);
        $this->asUser($admin)->postJson($base.'/order.approved/test')
            ->assertStatus(422)->assertJsonPath('code', 'TEMPLATE_DISABLED');
        $this->asUser($otherAdmin)->postJson($base.'/order.approved/test')
            ->assertStatus(404)->assertJsonPath('code', 'TEMPLATE_NOT_FOUND');
    }
}
