<?php

namespace Tests\Feature;

use App\Domain\Notification\NotificationService;
use App\Domain\Notification\TemplateService;
use App\Models\NotificationOutbox;
use App\Models\OperationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\NotificationFixtures;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class NotificationServiceDedupeTest extends TestCase
{
    use NotificationFixtures;
    use RbacFixtures;
    use RefreshDatabase;

    private NotificationService $notifications;

    protected function setUp(): void
    {
        parent::setUp();
        $this->notifications = $this->app->make(NotificationService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_dedupe_keys_are_idempotent_and_sanitize_audit_and_vars(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $this->makeTemplate($tenant);
        $vars = [
            'title' => 'Approval',
            'order_no' => 'SO-7',
            'password' => 'super-secret-password',
            'api_key' => 'sk-secret-key',
            'nested' => ['token' => 'nested-token', 'safe' => 'ok'],
        ];
        $context = [
            'template_code' => 'order.approve.pending',
            'object_ref' => ['type' => 'order', 'id' => '42', 'url' => 'https://example.test/orders/42'],
            'trigger_key' => 'submitted',
        ];

        $first = $this->notifications->notify($tenant->id, 'order.approve', [$user->id], $vars, $context);
        $second = $this->notifications->notify($tenant->id, 'order.approve', [$user->id], $vars, $context);

        $this->assertSame(1, $first['counts']['created']);
        $this->assertSame(0, $second['counts']['created']);
        $this->assertSame(1, $second['counts']['deduped']);
        $this->assertSame([], $second['outbox_ids']);
        $this->assertSame($first['created'][0]['id'] ?? null, $second['deduped'][0]['id'] ?? null);
        $this->assertSame(1, NotificationOutbox::query()->count());

        $row = NotificationOutbox::query()->firstOrFail();
        $this->assertSame($tenant->id.':order.approve:42:submitted:'.$user->id, $row->dedupe_key);
        $this->assertSame('***', $row->payload['vars']['password'] ?? null);
        $this->assertSame('***', $row->payload['vars']['api_key'] ?? null);
        $this->assertSame('***', $row->payload['vars']['nested']['token'] ?? null);
        $this->assertSame('ok', $row->payload['vars']['nested']['safe'] ?? null);
        $this->assertSame('https://example.test/orders/42', $row->payload['url'] ?? null);
        $this->assertSame('order', $row->payload['object_type'] ?? null);
        $this->assertSame('42', $row->payload['object_id'] ?? null);

        $log = OperationLog::query()->where('action', 'notification.enqueue')->firstOrFail();
        $this->assertSame($tenant->id, $log->tenant_id);
        $this->assertSame('notification_outbox', $log->object_type);
        $encoded = (string) json_encode($log->after_json);
        $this->assertStringNotContainsString('super-secret-password', $encoded);
        $this->assertStringNotContainsString('sk-secret-key', $encoded);
        $this->assertStringNotContainsString('nested-token', $encoded);
        $this->assertStringNotContainsString('Approval', $encoded);
        $this->assertStringNotContainsString('SO-7', $encoded);

        $explicit = $this->notifications->notify(
            $tenant->id,
            'order.approve',
            [$user->id],
            ['title' => 'Approval', 'order_no' => 'SO-8'],
            ['template_code' => 'order.approve.pending', 'dedupe_key' => 'custom-key'],
        );
        $this->assertSame($tenant->id.':custom-key:'.$user->id, NotificationOutbox::query()->findOrFail($explicit['outbox_ids'][0] ?? 0)->dedupe_key);

        $placeholder = $this->notifications->notify(
            $tenant->id,
            'order.approve',
            [$user->id],
            ['title' => 'Approval', 'order_no' => 'SO-9'],
            ['template_code' => 'order.approve.pending', 'dedupe_key' => 'custom-key-{recipient}-{recipient_id}'],
        );
        $this->assertSame($tenant->id.':custom-key-'.$user->id.'-'.$user->id, NotificationOutbox::query()->findOrFail($placeholder['outbox_ids'][0] ?? 0)->dedupe_key);
    }

    public function test_notify_reports_template_and_variable_errors_with_audit(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);

        $missingTemplate = $this->notifications->notify($tenant->id, 'order.missing', [$user->id], [], []);
        $this->assertSame('failed', $missingTemplate['status']);
        $this->assertSame('TEMPLATE_NOT_FOUND', $missingTemplate['errors'][0]['code'] ?? null);
        $missingLog = OperationLog::query()->where('action', 'notification.template_missing')->firstOrFail();
        $this->assertSame('error', $missingLog->result);
        $this->assertSame('template_not_found', $missingLog->reason);

        $template = $this->makeTemplate($tenant);
        $renderFailed = $this->notifications->notify(
            $tenant->id,
            'order.approve',
            [$user->id],
            ['title' => 'Sensitive title value'],
            ['template_code' => 'order.approve.pending'],
        );
        $this->assertSame('failed', $renderFailed['status']);
        $this->assertSame('TEMPLATE_VARIABLE_MISSING', $renderFailed['errors'][0]['code'] ?? null);
        $this->assertSame(['order_no'], $renderFailed['errors'][0]['variables'] ?? null);
        $renderLog = OperationLog::query()->where('action', 'notification.render_failed')->firstOrFail();
        $this->assertSame('TEMPLATE_VARIABLE_MISSING', $renderLog->reason);
        $this->assertStringNotContainsString('Sensitive title value', (string) json_encode($renderLog->after_json));

        $this->app->make(TemplateService::class)->setEnabled($tenant->id, $template->template_code, false, 'inapp');
        $disabled = $this->notifications->notify(
            $tenant->id,
            'order.approve',
            [$user->id],
            ['title' => 'T', 'order_no' => 'O'],
            ['template_code' => 'order.approve.pending'],
        );
        $this->assertSame('failed', $disabled['status']);
        $this->assertSame('TEMPLATE_NOT_FOUND', $disabled['errors'][0]['code'] ?? null);
    }

    public function test_notify_validates_rule_tenant_channel_and_schedule(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $this->makeTemplate($tenant);

        $badRule = $this->notifications->notify($tenant->id, 'bad rule!', [$user->id]);
        $this->assertSame('failed', $badRule['status']);
        $this->assertSame('INVALID_RULE_NODE', $badRule['errors'][0]['code'] ?? null);

        $badTenant = $this->notifications->notify(999999, 'order.approve', [$user->id]);
        $this->assertSame('failed', $badTenant['status']);
        $this->assertSame('TENANT_NOT_FOUND', $badTenant['errors'][0]['code'] ?? null);

        $badChannel = $this->notifications->notify($tenant->id, 'order.approve', [$user->id], ['title' => 'T', 'order_no' => 'O'], [
            'template_code' => 'order.approve.pending',
            'channel' => 'fax',
        ]);
        $this->assertSame('INVALID_CHANNEL', $badChannel['errors'][0]['code'] ?? null);

        $badSchedule = $this->notifications->notify($tenant->id, 'order.approve', [$user->id], ['title' => 'T', 'order_no' => 'O'], [
            'template_code' => 'order.approve.pending',
            'scheduled_at' => 'not-a-date',
        ]);
        $this->assertSame('INVALID_SCHEDULED_AT', $badSchedule['errors'][0]['code'] ?? null);
        $this->assertSame(0, NotificationOutbox::query()->count());
    }
}
