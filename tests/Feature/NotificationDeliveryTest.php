<?php

namespace Tests\Feature;

use App\Domain\Notification\ChannelHealthMonitor;
use App\Domain\Notification\NotificationAlertService;
use App\Domain\Notification\NotificationSender;
use App\Domain\Notification\NotificationService;
use App\Models\NotificationOutbox;
use App\Models\OperationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\NotificationFixtures;
use Tests\Support\RbacFixtures;
use Tests\Support\RecordingNotificationChannel;
use Tests\TestCase;

class NotificationDeliveryTest extends TestCase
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

    private function sender(): NotificationSender
    {
        return $this->app->make(NotificationSender::class);
    }

    public function test_due_inapp_delivery_and_digest_only_dispatch(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $this->makeTemplate($tenant, ['template_code' => 'digest.node']);
        $this->makeTemplate($tenant, [
            'template_code' => 'sms.node',
            'channel' => 'sms',
            'title_template' => 'Title',
            'body_template' => 'Body {{order_no}}',
            'variables_schema' => ['order_no' => ['type' => 'string', 'required' => true]],
        ]);
        Carbon::setTestNow(Carbon::parse('2026-01-10 02:00:00', 'UTC'));

        $digest = $this->notifications->notify($tenant->id, 'digest.node', [$user->id], [
            'title' => 'Digest',
            'order_no' => 'O-1',
            'body' => 'ignored',
        ], [
            'template_code' => 'digest.node',
            'digest' => true,
            'object_id' => 'digest',
        ]);
        $digestId = (int) ($digest['outbox_ids'][0] ?? 0);

        $sms = $this->notifications->notify($tenant->id, 'sms.node', [$user->id], [
            'order_no' => 'O-2',
        ], [
            'template_code' => 'sms.node',
            'channel' => 'sms',
            'object_id' => 'sms',
        ]);
        $smsId = (int) ($sms['outbox_ids'][0] ?? 0);
        $this->assertGreaterThan(0, $digestId);
        $this->assertGreaterThan(0, $smsId);

        $fake = new RecordingNotificationChannel('sms');
        $this->bindFakeChannel($fake);

        Carbon::setTestNow(Carbon::parse('2026-01-11 00:31:00', 'UTC'));
        $digestRun = $this->sender()->sendDue(null, 100, true);

        $this->assertSame(1, $digestRun['attempts']);
        $this->assertSame(1, $digestRun['delivered']);
        $this->assertSame(0, $digestRun['sent']);
        $this->assertSame(0, count($fake->sent));

        $digestRow = NotificationOutbox::query()->findOrFail($digestId);
        $this->assertSame('delivered', $digestRow->status);
        $this->assertNotNull($digestRow->sent_at);
        $this->assertNotNull($digestRow->delivered_at);
        $this->assertSame('inapp', $digestRow->receipt['channel'] ?? null);
        $this->assertSame('pending', NotificationOutbox::query()->findOrFail($smsId)->status);

        $secondDigestRun = $this->sender()->sendDue(null, 100, true);
        $this->assertSame(0, $secondDigestRun['attempts']);

        $smsRun = $this->sender()->sendDue($tenant->id, 100, false);
        $this->assertSame(1, $smsRun['attempts']);
        $this->assertSame(1, $smsRun['sent']);
        $this->assertCount(1, $fake->sent);
        $this->assertSame('sms.node', $fake->sent[0]->templateCode);
        $this->assertSame((int) $user->id, $fake->sent[0]->recipientId);

        $smsRow = NotificationOutbox::query()->findOrFail($smsId);
        $this->assertSame('sent', $smsRow->status);
        $this->assertNotNull($smsRow->sent_at);
        $this->assertNull($smsRow->delivered_at);
        $this->assertNull($smsRow->lease_until);
        $this->assertSame(['channel' => 'sms', 'accepted' => true], $smsRow->receipt);
        $this->assertSame(2, OperationLog::query()->where('action', 'notification.sent')->count());
    }

    public function test_external_failure_backoff_sequence_and_inapp_fallback(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-10 00:00:00', 'UTC'));
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $this->makeTemplate($tenant, [
            'template_code' => 'retry.node',
            'channel' => 'sms',
            'title_template' => 'Alert',
            'body_template' => 'Order {{order_no}} failed',
            'variables_schema' => ['order_no' => ['type' => 'string', 'required' => true]],
        ]);
        $fake = new RecordingNotificationChannel('sms', shouldFail: true);
        $this->bindFakeChannel($fake);

        $enqueued = $this->notifications->notify($tenant->id, 'retry.node', [$user->id], ['order_no' => 'SO-5'], [
            'template_code' => 'retry.node',
            'channel' => 'sms',
            'fallback_channel' => 'inapp',
            'object_id' => 'SO-5',
        ]);
        $primaryId = (int) ($enqueued['outbox_ids'][0] ?? 0);
        $primary = NotificationOutbox::query()->findOrFail($primaryId);

        $this->assertSame('pending', $primary->status);
        $this->assertSame('retried', $this->sender()->claimAndSend($primaryId));

        $expected = [
            [1, '2026-01-10T00:01:00+00:00'],
            [2, '2026-01-10T00:06:00+00:00'],
            [3, '2026-01-10T00:21:00+00:00'],
            [4, '2026-01-10T01:21:00+00:00'],
            [5, '2026-01-10T05:21:00+00:00'],
        ];

        $row = NotificationOutbox::query()->findOrFail($primaryId);
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, $row->retry_count);
        $this->assertSame('Channel upstream failed', $row->error);
        $this->assertNull($row->lease_until);
        $this->assertSame($expected[0][1], $row->next_retry_at?->utc()->toIso8601String());
        $this->assertSame(0, $this->sender()->sendDue(null, 100)['attempts']);

        for ($i = 1; $i < 5; $i++) {
            Carbon::setTestNow(Carbon::parse($expected[$i - 1][1], 'UTC'));
            $this->assertSame('retried', $this->sender()->claimAndSend($primaryId));
            $row = NotificationOutbox::query()->findOrFail($primaryId);
            $this->assertSame('pending', $row->status);
            $this->assertSame($i + 1, $row->retry_count);
            $this->assertSame($expected[$i][1], $row->next_retry_at?->utc()->toIso8601String());
        }

        Carbon::setTestNow(Carbon::parse($expected[4][1], 'UTC'));
        $this->assertSame('failed', $this->sender()->claimAndSend($primaryId));
        $row = NotificationOutbox::query()->findOrFail($primaryId);
        $this->assertSame('failed', $row->status);
        $this->assertSame(5, $row->retry_count);
        $this->assertNull($row->next_retry_at);

        $this->assertCount(6, $fake->sent);
        $this->assertSame(5, OperationLog::query()->where('action', 'notification.retry')->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'notification.failed')->count());

        $fallback = NotificationOutbox::query()->where('dedupe_key', $primary->dedupe_key.':fallback')->firstOrFail();
        $this->assertSame('inapp', $fallback->channel);
        $this->assertNull($fallback->fallback_channel);
        $this->assertSame('delivered', $fallback->status);
        $this->assertSame('sms', $fallback->payload['fallback_from'] ?? null);
        $this->assertSame('Alert', $fallback->payload['title'] ?? null);
        $this->assertNotNull($fallback->sent_at);
        $this->assertNotNull($fallback->delivered_at);
        $this->assertSame(true, $fallback->receipt['fallback'] ?? null);
        $this->assertSame(1, OperationLog::query()->where('action', 'notification.fallback')->count());
        $this->assertSame('skipped', $this->sender()->claimAndSend($primaryId));
        $this->assertSame(1, NotificationOutbox::query()->where('dedupe_key', $primary->dedupe_key.':fallback')->count());
    }

    public function test_external_fallback_channel_starts_pending_then_delivers(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $this->makeTemplate($tenant, [
            'template_code' => 'fallback.ext',
            'channel' => 'sms',
            'title_template' => 'Alert',
            'body_template' => 'Body {{order_no}}',
            'variables_schema' => ['order_no' => ['type' => 'string', 'required' => true]],
        ]);
        $smsFake = new RecordingNotificationChannel('sms', shouldFail: true);
        $wecomFake = new RecordingNotificationChannel('wecom', receipt: ['channel' => 'wecom', 'msgid' => 'w-1']);
        $this->bindFakeChannel($smsFake);
        $this->bindFakeChannel($wecomFake);

        $enqueued = $this->notifications->notify($tenant->id, 'fallback.ext', [$user->id], ['order_no' => 'SO-8'], [
            'template_code' => 'fallback.ext',
            'channel' => 'sms',
            'fallback_channel' => 'wecom',
            'object_id' => 'SO-8',
        ]);
        $primaryId = (int) ($enqueued['outbox_ids'][0] ?? 0);
        $primary = NotificationOutbox::query()->findOrFail($primaryId);
        $primary->retry_count = 5;
        $primary->save();

        $this->assertSame('failed', $this->sender()->claimAndSend($primaryId));
        $fallback = NotificationOutbox::query()->where('dedupe_key', $primary->dedupe_key.':fallback')->firstOrFail();
        $this->assertSame('wecom', $fallback->channel);
        $this->assertNull($fallback->fallback_channel);
        $this->assertSame('pending', $fallback->status);
        $this->assertSame(0, $fallback->retry_count);
        $this->assertNull($fallback->sent_at);
        $this->assertSame('sms', $fallback->payload['fallback_from'] ?? null);
        $this->assertSame(0, count($wecomFake->sent));

        $this->assertSame('sent', $this->sender()->claimAndSend((int) $fallback->id));
        $delivered = NotificationOutbox::query()->findOrFail($fallback->id);
        $this->assertSame('sent', $delivered->status);
        $this->assertNotNull($delivered->sent_at);
        $this->assertSame('w-1', $delivered->receipt['msgid'] ?? null);
        $this->assertCount(1, $wecomFake->sent);
        $this->assertSame('Alert', $wecomFake->sent[0]->title);
    }

    public function test_fallback_is_not_duplicated_when_dedupe_key_already_exists(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $this->makeTemplate($tenant, [
            'template_code' => 'fallback.dup',
            'channel' => 'sms',
            'title_template' => 'Alert',
            'body_template' => 'Body {{order_no}}',
            'variables_schema' => ['order_no' => ['type' => 'string', 'required' => true]],
        ]);
        $this->bindFakeChannel(new RecordingNotificationChannel('sms', shouldFail: true));

        $enqueued = $this->notifications->notify($tenant->id, 'fallback.dup', [$user->id], ['order_no' => 'SO-9'], [
            'template_code' => 'fallback.dup',
            'channel' => 'sms',
            'fallback_channel' => 'inapp',
            'object_id' => 'SO-9',
        ]);
        $primaryId = (int) ($enqueued['outbox_ids'][0] ?? 0);
        $primary = NotificationOutbox::query()->findOrFail($primaryId);

        NotificationOutbox::create([
            'tenant_id' => $primary->tenant_id,
            'rule_id' => $primary->rule_id,
            'dedupe_key' => $primary->dedupe_key.':fallback',
            'recipient_type' => $primary->recipient_type,
            'recipient_id' => $primary->recipient_id,
            'channel' => 'inapp',
            'template_code' => $primary->template_code,
            'payload' => $primary->payload,
            'status' => 'delivered',
            'retry_count' => 0,
        ]);

        $primary->retry_count = 5;
        $primary->save();

        $this->assertSame('failed', $this->sender()->claimAndSend($primaryId));
        $this->assertSame(1, NotificationOutbox::query()->where('dedupe_key', $primary->dedupe_key.':fallback')->count());
        $this->assertSame(0, OperationLog::query()->where('action', 'notification.fallback')->count());
    }

    public function test_consecutive_failures_alert_admins_once_and_system_alerts_do_not_recurse(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-10 03:00:00', 'UTC'));
        $tenant = $this->makeTenant();
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin', [], ['email' => 'admin@example.test']);
        $user = $this->makeUser($tenant);
        $this->makeTemplate($tenant, [
            'template_code' => 'health.node',
            'channel' => 'wecom',
            'title_template' => 'Alert',
            'body_template' => 'Body {{order_no}}',
            'variables_schema' => ['order_no' => ['type' => 'string', 'required' => true]],
        ]);
        $wecomFake = new RecordingNotificationChannel('wecom', shouldFail: true);
        $this->bindFakeChannel($wecomFake);
        $monitor = $this->app->make(ChannelHealthMonitor::class);

        for ($i = 1; $i <= 5; $i++) {
            $enqueued = $this->notifications->notify($tenant->id, 'health.node', [$user->id], ['order_no' => 'O-'.$i], [
                'template_code' => 'health.node',
                'channel' => 'wecom',
                'object_id' => 'O-'.$i,
            ]);
            $this->assertSame('retried', $this->sender()->claimAndSend((int) ($enqueued['outbox_ids'][0] ?? 0)));

            $health = $monitor->snapshot($tenant->id);
            $wecom = is_array($health['wecom'] ?? null) ? $health['wecom'] : [];
            $this->assertSame($i, $wecom['consecutive_failures'] ?? null);
            $this->assertFalse($wecom['healthy'] ?? true);

            if ($i < 5) {
                $this->assertFalse($wecom['alerted'] ?? true);
                $this->assertSame(0, NotificationOutbox::query()->where('rule_id', NotificationAlertService::RULE_ID)->count());
            }
        }

        $alertRows = NotificationOutbox::query()->where('rule_id', NotificationAlertService::RULE_ID)->orderBy('id')->get();
        $this->assertCount(2, $alertRows);
        $this->assertSame('inapp', $alertRows[0]->channel);
        $this->assertSame('delivered', $alertRows[0]->status);
        $this->assertSame('smtp', $alertRows[1]->channel);
        $this->assertSame('pending', $alertRows[1]->status);
        $this->assertSame((int) $admin->id, $alertRows[0]->recipient_id);

        $alertKey = 'channel_failure:wecom:2026-01-10';
        $this->assertSame('system.alert:'.$alertKey.':inapp:'.$admin->id, $alertRows[0]->dedupe_key);
        $this->assertSame('system.alert:'.$alertKey.':smtp:'.$admin->id, $alertRows[1]->dedupe_key);
        $this->assertSame($alertKey, $alertRows[0]->payload['alert_key'] ?? null);
        $this->assertTrue($alertRows[0]->payload['system_alert'] ?? false);
        $this->assertSame('wecom', $alertRows[0]->payload['meta']['channel'] ?? null);
        $this->assertSame(5, $alertRows[0]->payload['meta']['consecutive_failures'] ?? null);
        $this->assertSame(1, OperationLog::query()->where('action', 'notification.alert')->count());

        $enqueued = $this->notifications->notify($tenant->id, 'health.node', [$user->id], ['order_no' => 'O-6'], [
            'template_code' => 'health.node',
            'channel' => 'wecom',
            'object_id' => 'O-6',
        ]);
        $this->assertSame('retried', $this->sender()->claimAndSend((int) ($enqueued['outbox_ids'][0] ?? 0)));
        $health = $monitor->snapshot($tenant->id);
        $this->assertSame(6, $health['wecom']['consecutive_failures'] ?? null);
        $this->assertTrue($health['wecom']['alerted'] ?? false);
        $this->assertSame(2, NotificationOutbox::query()->where('rule_id', NotificationAlertService::RULE_ID)->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'notification.alert')->count());

        $monitor->recordSuccess($tenant->id, 'wecom');
        $recovered = $monitor->snapshot($tenant->id);
        $this->assertSame(0, $recovered['wecom']['consecutive_failures'] ?? null);
        $this->assertTrue($recovered['wecom']['healthy'] ?? false);
        $this->assertFalse($recovered['wecom']['alerted'] ?? true);
        $failure = $monitor->recordFailure($tenant->id, 'wecom', 'again');
        $this->assertSame(['consecutive' => 1, 'should_alert' => false, 'threshold' => 5], $failure);

        $this->seedNotificationConfig($tenant, 'notification.settings', ['failure_threshold' => 1]);
        $smtpFake = new RecordingNotificationChannel('smtp', shouldFail: true);
        $this->bindFakeChannel($smtpFake);
        $smtpAlert = NotificationOutbox::query()->findOrFail($alertRows[1]->id);
        $smtpAlert->retry_count = 5;
        $smtpAlert->save();

        $this->assertSame('failed', $this->sender()->claimAndSend((int) $smtpAlert->id));
        $this->assertCount(1, $smtpFake->sent);
        $this->assertSame('system.alert', $smtpFake->sent[0]->ruleId);
        $this->assertSame(2, NotificationOutbox::query()->where('rule_id', NotificationAlertService::RULE_ID)->count());
        $this->assertSame(8, NotificationOutbox::query()->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'notification.alert')->count());
        $smtpHealth = $monitor->snapshot($tenant->id);
        $this->assertSame(1, $smtpHealth['smtp']['consecutive_failures'] ?? null);
    }

    public function test_lease_recovery_duplicate_claim_and_schedule_gating(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-10 04:00:00', 'UTC'));
        $tenant = $this->makeTenant();
        $otherTenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $otherUser = $this->makeUser($otherTenant);
        $template = [
            'template_code' => 'lease.node',
            'channel' => 'sms',
            'title_template' => 'Alert',
            'body_template' => 'Body {{order_no}}',
            'variables_schema' => ['order_no' => ['type' => 'string', 'required' => true]],
        ];
        $this->makeTemplate($tenant, $template);
        $this->makeTemplate($otherTenant, $template);
        $fake = new RecordingNotificationChannel('sms');
        $this->bindFakeChannel($fake);

        $firstId = (int) ($this->notifications->notify($tenant->id, 'lease.node', [$user->id], ['order_no' => 'L-1'], [
            'template_code' => 'lease.node',
            'channel' => 'sms',
            'object_id' => 'L-1',
        ])['outbox_ids'][0] ?? 0);
        $otherId = (int) ($this->notifications->notify($otherTenant->id, 'lease.node', [$otherUser->id], ['order_no' => 'L-2'], [
            'template_code' => 'lease.node',
            'channel' => 'sms',
            'object_id' => 'L-2',
        ])['outbox_ids'][0] ?? 0);
        $futureId = (int) ($this->notifications->notify($tenant->id, 'lease.node', [$user->id], ['order_no' => 'L-3'], [
            'template_code' => 'lease.node',
            'channel' => 'sms',
            'object_id' => 'L-3',
            'scheduled_at' => '2026-01-10 13:00:00',
        ])['outbox_ids'][0] ?? 0);

        NotificationOutbox::query()->whereKey($firstId)->update([
            'status' => 'sending',
            'lease_until' => Carbon::now()->addMinutes(5),
        ]);
        NotificationOutbox::query()->whereKey($otherId)->update([
            'status' => 'sending',
            'lease_until' => Carbon::now()->subMinute(),
            'retry_count' => 2,
        ]);

        $this->assertSame('skipped', $this->sender()->claimAndSend($firstId));
        $this->assertSame('sending', NotificationOutbox::query()->findOrFail($firstId)->status);
        $this->assertSame(0, $this->sender()->recoverExpiredLeases($tenant->id));
        $this->assertSame('sending', NotificationOutbox::query()->findOrFail($otherId)->status);

        $this->assertSame(1, $this->sender()->recoverExpiredLeases($otherTenant->id));
        $otherRow = NotificationOutbox::query()->findOrFail($otherId);
        $this->assertSame('pending', $otherRow->status);
        $this->assertNull($otherRow->lease_until);
        $this->assertNull($otherRow->next_retry_at);
        $this->assertSame(2, $otherRow->retry_count);
        $this->assertTrue(OperationLog::query()->exists());

        Carbon::setTestNow(Carbon::parse('2026-01-10 04:06:00', 'UTC'));
        $this->assertSame(1, $this->sender()->recoverExpiredLeases($tenant->id));
        $recovered = NotificationOutbox::query()->findOrFail($firstId);
        $this->assertSame('pending', $recovered->status);
        $this->assertNull($recovered->lease_until);
        $this->assertSame(0, $recovered->retry_count);

        $this->assertSame('skipped', $this->sender()->claimAndSend($futureId));
        $tenantRun = $this->sender()->sendDue($tenant->id);
        $this->assertSame(1, $tenantRun['attempts']);
        $this->assertSame(1, $tenantRun['sent']);
        $this->assertSame('sent', NotificationOutbox::query()->findOrFail($firstId)->status);
        $this->assertSame('pending', NotificationOutbox::query()->findOrFail($futureId)->status);
        $this->assertCount(1, $fake->sent);

        $otherRun = $this->sender()->sendDue($otherTenant->id);
        $this->assertSame(1, $otherRun['sent']);
        $this->assertSame('sent', NotificationOutbox::query()->findOrFail($otherId)->status);
        $this->assertCount(2, $fake->sent);
    }
}
