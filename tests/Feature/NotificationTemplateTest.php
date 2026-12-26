<?php

namespace Tests\Feature;

use App\Domain\Notification\NotificationRenderException;
use App\Domain\Notification\TemplateRenderer;
use App\Domain\Notification\TemplateService;
use App\Models\NotificationTemplate;
use App\Models\OperationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\NotificationFixtures;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class NotificationTemplateTest extends TestCase
{
    use NotificationFixtures;
    use RbacFixtures;
    use RefreshDatabase;

    public function test_renderer_replaces_variables_defaults_and_escapes_html(): void
    {
        $tenant = $this->makeTenant();
        $template = $this->makeTemplate($tenant, [
            'title_template' => '[{{ level }}] {{ title }}',
            'body_template' => 'Order {{ order_no }} for {{ amount }} ({{ active }}). {{ note }}',
            'variables_schema' => [
                'title' => ['type' => 'string', 'required' => true],
                'level' => ['type' => 'string', 'required' => false],
                'order_no' => ['type' => 'string', 'required' => true],
                'amount' => ['type' => 'number', 'required' => true],
                'active' => ['type' => 'boolean', 'required' => true],
                'note' => ['type' => 'text', 'required' => false, 'default' => 'No note'],
            ],
        ]);

        $rendered = $this->app->make(TemplateRenderer::class)->render($template, [
            'title' => 'PO-1',
            'level' => 'high',
            'order_no' => 'SO-9',
            'amount' => 12.5,
            'active' => true,
        ]);

        $this->assertSame('[high] PO-1', $rendered['title']);
        $this->assertSame('Order SO-9 for 12.5 (true). No note', $rendered['body']);
        $this->assertSame('PO-1', $rendered['data']['title']);

        $unsafe = $this->makeTemplate($tenant, [
            'template_code' => 'unsafe.test',
            'title_template' => '{{title}}',
            'body_template' => 'Hi {{text}}',
            'variables_schema' => [
                'title' => ['type' => 'string', 'required' => true],
                'text' => ['type' => 'string', 'required' => true],
            ],
        ]);

        $result = $this->app->make(TemplateRenderer::class)->render($unsafe, [
            'title' => '<script>alert(1)</script><b>Bold</b>',
            'text' => '<img src=x onerror=alert(2)>text <?php echo 1; ?>',
        ]);

        $this->assertSame('Bold', $result['title']);
        $this->assertStringNotContainsString('<', $result['body']);
        $this->assertStringNotContainsString('script', $result['body']);
        $this->assertStringNotContainsString('alert(', $result['body']);
        $this->assertStringNotContainsString('<?php', $result['body']);
        $this->assertStringContainsString('text', $result['body']);
    }

    public function test_renderer_reports_missing_required_and_undeclared_variables(): void
    {
        $tenant = $this->makeTenant();
        $template = $this->makeTemplate($tenant);
        $renderer = $this->app->make(TemplateRenderer::class);

        try {
            $renderer->render($template, ['title' => 'Only title']);
            $this->fail('Expected missing variable error.');
        } catch (NotificationRenderException $exception) {
            $this->assertSame('TEMPLATE_VARIABLE_MISSING', $exception->errorCode);
            $this->assertSame(422, $exception->httpStatus);
            $this->assertSame(['order_no'], $exception->errors['variables'] ?? null);
            $this->assertStringContainsString('order_no', $exception->getMessage());
        }

        $undeclared = $this->makeTemplate($tenant, [
            'template_code' => 'undeclared.test',
            'title_template' => '{{title}} {{extra}}',
            'body_template' => 'Body',
            'variables_schema' => [
                'title' => ['type' => 'string', 'required' => true],
            ],
        ]);

        try {
            $renderer->render($undeclared, ['title' => 'Hello']);
            $this->fail('Expected undeclared placeholder error.');
        } catch (NotificationRenderException $exception) {
            $this->assertSame(['extra'], $exception->errors['variables'] ?? null);
        }
    }

    public function test_renderer_trims_per_channel_and_appends_sms_link(): void
    {
        $tenant = $this->makeTenant();
        $template = $this->makeTemplate($tenant, [
            'template_code' => 'long.sms',
            'channel' => 'sms',
            'title_template' => '{{title}}',
            'body_template' => '{{body}}',
            'variables_schema' => [
                'title' => ['type' => 'string', 'required' => true],
                'body' => ['type' => 'text', 'required' => true],
            ],
        ]);
        $renderer = $this->app->make(TemplateRenderer::class);
        $vars = [
            'title' => str_repeat('T', 200),
            'body' => str_repeat('B', 3000),
            'url' => 'https://example.test/orders/42',
        ];

        $sms = $renderer->render($template, $vars, 'sms');
        $this->assertSame(70, mb_strlen($sms['title']));
        $this->assertStringEndsWith('…', $sms['title']);
        $this->assertSame(str_repeat('B', 69).'… https://example.test/orders/42', $sms['body']);
        $this->assertSame(70 + 1 + mb_strlen('https://example.test/orders/42'), mb_strlen($sms['body']));

        $wecom = $renderer->render($template, $vars, 'wecom');
        $this->assertSame(128, mb_strlen($wecom['title']));
        $this->assertStringEndsWith('…', $wecom['title']);
        $this->assertSame(2000, mb_strlen($wecom['body']));

        $inapp = $renderer->render($template, $vars, 'inapp');
        $this->assertSame(200, mb_strlen($inapp['title']));
        $this->assertSame(3000, mb_strlen($inapp['body']));
    }

    public function test_template_service_versions_toggle_and_audits(): void
    {
        $tenant = $this->makeTenant();
        $actor = $this->admin($tenant);
        $service = $this->app->make(TemplateService::class);

        $created = $service->create($tenant->id, [
            'template_code' => 'order.approve.pending',
            'channel' => 'inapp',
            'title_template' => 'Approval needed',
            'body_template' => 'Order {{order_no}}',
            'variables_schema' => ['order_no' => ['type' => 'string', 'required' => true]],
        ], $actor->id);

        $this->assertSame(1, $created->version);
        $this->assertTrue($created->enabled);
        $this->assertSame(1, OperationLog::query()->where('action', 'notification_template.create')->count());

        $updated = $service->update($tenant->id, 'order.approve.pending', [
            'title_template' => 'Approval needed v2',
            'body_template' => 'Order {{order_no}} v2',
        ], $actor->id);

        $this->assertSame(2, $updated->version);
        $this->assertTrue($updated->enabled);
        $this->assertNotSame($created->id, $updated->id);
        $this->assertFalse((bool) NotificationTemplate::query()->findOrFail($created->id)->enabled);
        $this->assertSame(2, $service->findForRender($tenant->id, 'order.approve.pending', 'inapp')?->version);
        $this->assertSame(1, OperationLog::query()->where('action', 'notification_template.update')->count());
        $updateLog = OperationLog::query()->where('action', 'notification_template.update')->firstOrFail();
        $this->assertSame($tenant->id, $updateLog->tenant_id);
        $this->assertSame($actor->id, $updateLog->actor_id);
        $this->assertIsArray($updateLog->before_json);
        $this->assertSame(1, $updateLog->before_json['version'] ?? null);

        $disabled = $service->setEnabled($tenant->id, 'order.approve.pending', false, null, $actor->id);
        $this->assertSame($updated->id, $disabled->id);
        $this->assertSame(2, $disabled->version);
        $this->assertFalse($disabled->enabled);
        $this->assertNull($service->findForRender($tenant->id, 'order.approve.pending', 'inapp'));
        $this->assertNull($service->findAnyEnabled($tenant->id, 'order.approve.pending'));
        $this->assertSame(1, OperationLog::query()->where('action', 'notification_template.disable')->count());

        $reenabled = $service->update($tenant->id, 'order.approve.pending', ['enabled' => true], $actor->id);
        $this->assertSame($updated->id, $reenabled->id);
        $this->assertSame(2, $reenabled->version);
        $this->assertTrue($reenabled->enabled);
        $this->assertSame(1, OperationLog::query()->where('action', 'notification_template.enable')->count());

        $list = $service->list($tenant->id, ['template_code' => 'order.approve.pending', 'channel' => 'inapp', 'enabled' => true]);
        $this->assertCount(1, $list);
    }

    public function test_template_service_multi_channel_update_delete_and_tenant_isolation(): void
    {
        $tenant = $this->makeTenant();
        $otherTenant = $this->makeTenant();
        $service = $this->app->make(TemplateService::class);
        $base = [
            'template_code' => 'multi.channel',
            'title_template' => 'Title',
            'body_template' => 'Body {{x}}',
            'variables_schema' => ['x' => ['type' => 'string', 'required' => true]],
        ];

        $inapp = $service->create($tenant->id, $base + ['channel' => 'inapp']);
        $sms = $service->create($tenant->id, $base + ['channel' => 'sms']);
        $this->assertSame(1, $inapp->version);
        $this->assertSame(1, $sms->version);
        $this->assertCount(2, $service->list($tenant->id, ['template_code' => 'multi.channel']));
        $this->assertCount(1, $service->list($tenant->id, ['template_code' => 'multi.channel', 'channel' => 'sms']));

        $ambiguous = $this->expectNotificationError(
            fn () => $service->update($tenant->id, 'multi.channel', ['title_template' => 'New']),
            'VALIDATION_FAILED',
        );
        $this->assertArrayHasKey('channel', $ambiguous->errors);

        $updatedSms = $service->update($tenant->id, 'multi.channel', ['channel' => 'sms', 'title_template' => 'New SMS']);
        $this->assertSame('sms', $updatedSms->channel);
        $this->assertSame(2, $updatedSms->version);

        $this->assertTrue($service->update($tenant->id, 'multi.channel', ['channel' => 'inapp', 'body_template' => 'Body v2 {{x}}'])->version === 2);
        $deleted = $service->delete($tenant->id, 'multi.channel');
        $this->assertSame(4, $deleted);
        $this->assertSame([], $service->list($tenant->id, ['template_code' => 'multi.channel']));
        $this->assertSame(4, OperationLog::query()->where('action', 'notification_template.delete')->count());

        $this->assertNull($service->find($otherTenant->id, 'multi.channel'));
        $this->assertSame([], $service->list($otherTenant->id));
        $this->expectNotificationError(
            fn () => $service->update($tenant->id, 'missing.code', ['title_template' => 'X']),
            'NOT_FOUND',
            404,
        );
    }

    public function test_template_validator_rejects_invalid_input_without_persisting(): void
    {
        $tenant = $this->makeTenant();
        $service = $this->app->make(TemplateService::class);

        $invalidChannel = $this->expectNotificationError(fn () => $service->create($tenant->id, [
            'template_code' => 'bad.channel',
            'channel' => 'fax',
            'title_template' => 'Title',
            'body_template' => 'Body',
            'variables_schema' => [],
        ]), 'VALIDATION_FAILED');
        $this->assertArrayHasKey('channel', $invalidChannel->errors);

        $emptyContent = $this->expectNotificationError(fn () => $service->create($tenant->id, [
            'template_code' => 'empty.content',
            'channel' => 'inapp',
            'title_template' => '   ',
            'body_template' => '',
            'variables_schema' => [],
        ]), 'VALIDATION_FAILED');
        $this->assertArrayHasKey('title_template', $emptyContent->errors);
        $this->assertArrayHasKey('body_template', $emptyContent->errors);

        $badSchema = $this->expectNotificationError(fn () => $service->create($tenant->id, [
            'template_code' => 'bad.schema',
            'channel' => 'inapp',
            'title_template' => 'Title',
            'body_template' => 'Body {{x}}',
            'variables_schema' => ['x' => ['type' => 'blob', 'required' => 'yes', 'extra' => true]],
        ]), 'VALIDATION_FAILED');
        $this->assertArrayHasKey('variables_schema.x.type', $badSchema->errors);
        $this->assertArrayHasKey('variables_schema.x.required', $badSchema->errors);
        $this->assertArrayHasKey('variables_schema.x', $badSchema->errors);

        $listSchema = $this->expectNotificationError(fn () => $service->create($tenant->id, [
            'template_code' => 'list.schema',
            'channel' => 'inapp',
            'title_template' => 'Title',
            'body_template' => 'Body',
            'variables_schema' => [['type' => 'string', 'required' => true]],
        ]), 'VALIDATION_FAILED');
        $this->assertArrayHasKey('variables_schema', $listSchema->errors);

        $badPlaceholder = $this->expectNotificationError(fn () => $service->create($tenant->id, [
            'template_code' => 'bad.placeholder',
            'channel' => 'inapp',
            'title_template' => 'Title',
            'body_template' => 'Hello {{bad expr}}',
            'variables_schema' => [],
        ]), 'VALIDATION_FAILED');
        $this->assertArrayHasKey('body_template', $badPlaceholder->errors);

        $badCode = $this->expectNotificationError(fn () => $service->create($tenant->id, [
            'template_code' => 'bad code!',
            'channel' => 'inapp',
            'title_template' => 'Title',
            'body_template' => 'Body',
            'variables_schema' => [],
        ]), 'VALIDATION_FAILED');
        $this->assertArrayHasKey('template_code', $badCode->errors);

        $longPack = $this->expectNotificationError(fn () => $service->create($tenant->id, [
            'template_code' => 'long.pack',
            'channel' => 'inapp',
            'title_template' => 'Title',
            'body_template' => 'Body',
            'variables_schema' => [],
            'pack_id' => str_repeat('p', 40),
        ]), 'VALIDATION_FAILED');
        $this->assertArrayHasKey('pack_id', $longPack->errors);

        $this->assertSame(0, NotificationTemplate::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, OperationLog::query()->where('action', 'notification_template.create')->count());
    }
}
