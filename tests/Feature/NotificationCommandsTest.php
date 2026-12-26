<?php

namespace Tests\Feature;

use App\Domain\Notification\NotificationSender;
use App\Domain\Notification\NotificationService;
use App\Domain\Notification\SendNotificationJob;
use App\Models\NotificationOutbox;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Support\NotificationFixtures;
use Tests\Support\RbacFixtures;
use Tests\Support\RecordingNotificationChannel;
use Tests\TestCase;

class NotificationCommandsTest extends TestCase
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

    /**
     * @return array<string, mixed>
     */
    private function outputJson(): array
    {
        $decoded = json_decode(trim(Artisan::output()), true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function pendingRow(SysTenant $tenant, SysUser $user, array $overrides = [], bool $digest = false): NotificationOutbox
    {
        $now = Carbon::now();

        return NotificationOutbox::create(array_merge([
            'tenant_id' => $tenant->id,
            'rule_id' => 'order.approve',
            'dedupe_key' => 'cmd:'.Str::uuid()->toString(),
            'recipient_type' => 'user',
            'recipient_id' => $user->id,
            'channel' => 'sms',
            'template_code' => 'order.approve.pending',
            'payload' => ['title' => 'Title', 'body' => 'Body', 'digest' => $digest, 'vars' => []],
            'status' => 'pending',
            'retry_count' => 0,
            'scheduled_at' => $now,
        ], $overrides));
    }

    public function test_dispatch_command_recovers_leases_honors_tenant_limit_and_validates(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-10 00:00:00', 'UTC'));
        $tenantA = $this->makeTenant();
        $tenantB = $this->makeTenant();
        $userA = $this->makeUser($tenantA);
        $userB = $this->makeUser($tenantB);
        $fake = new RecordingNotificationChannel('sms');
        $this->bindFakeChannel($fake);

        $a1 = $this->pendingRow($tenantA, $userA);
        $a2 = $this->pendingRow($tenantA, $userA);
        $a3 = $this->pendingRow($tenantA, $userA, [
            'status' => 'sending',
            'lease_until' => Carbon::now()->subMinute(),
            'retry_count' => 2,
        ]);
        $b1 = $this->pendingRow($tenantB, $userB);

        $exit = Artisan::call('notifications:dispatch', [
            '--tenant' => $tenantA->tenant_code,
            '--limit' => 100,
        ]);
        $payload = $this->outputJson();
        $this->assertSame(0, $exit);
        $this->assertSame([
            'recovered' => 1, 'sent' => 3, 'delivered' => 0,
            'retried' => 0, 'failed' => 0, 'skipped' => 0, 'attempts' => 3,
        ], $payload);
        $this->assertCount(3, $fake->sent);
        $this->assertSame('sent', NotificationOutbox::query()->findOrFail($a1->id)->status);
        $this->assertSame('sent', NotificationOutbox::query()->findOrFail($a3->id)->status);
        $this->assertSame(2, NotificationOutbox::query()->findOrFail($a3->id)->retry_count);
        $this->assertSame('pending', NotificationOutbox::query()->findOrFail($b1->id)->status);
        $this->assertGreaterThanOrEqual(3, OperationLog::query()->where('action', 'notification.sent')->count());

        $exit = Artisan::call('notifications:dispatch', ['--tenant' => (string) $tenantB->id, '--limit' => 1]);
        $payload = $this->outputJson();
        $this->assertSame(0, $exit);
        $this->assertSame(0, $payload['recovered'] ?? null);
        $this->assertSame(1, $payload['sent'] ?? null);
        $this->assertSame(1, $payload['attempts'] ?? null);
        $this->assertSame('sent', NotificationOutbox::query()->findOrFail($b1->id)->status);
        $this->assertCount(4, $fake->sent);

        $c1 = $this->pendingRow($tenantA, $userA);
        $c2 = $this->pendingRow($tenantA, $userA);
        Artisan::call('notifications:dispatch', ['--tenant' => $tenantA->tenant_code, '--limit' => 1]);
        $payload = $this->outputJson();
        $this->assertSame(1, $payload['attempts'] ?? null);
        $this->assertSame('sent', NotificationOutbox::query()->findOrFail($c1->id)->status);
        $this->assertSame('pending', NotificationOutbox::query()->findOrFail($c2->id)->status);

        Artisan::call('notifications:dispatch', ['--limit' => 10]);
        $payload = $this->outputJson();
        $this->assertSame(1, $payload['attempts'] ?? null);
        $this->assertSame(1, $payload['sent'] ?? null);
        $this->assertSame('sent', NotificationOutbox::query()->findOrFail($c2->id)->status);
        $this->assertCount(6, $fake->sent);
        $this->assertSame($userA->id, $fake->sent[5]->recipientId);

        $exit = Artisan::call('notifications:dispatch', ['--limit' => 0]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('VALIDATION_FAILED', Artisan::output());
        $exit = Artisan::call('notifications:dispatch', ['--limit' => 'abc']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('VALIDATION_FAILED', Artisan::output());
        $exit = Artisan::call('notifications:dispatch', ['--tenant' => 'missing_tenant']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('TENANT_NOT_FOUND', Artisan::output());
    }

    public function test_recover_leases_command_and_send_job_wiring(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-10 04:00:00', 'UTC'));
        $tenantA = $this->makeTenant();
        $tenantB = $this->makeTenant();
        $userA = $this->makeUser($tenantA);
        $userB = $this->makeUser($tenantB);

        $expiredA = $this->pendingRow($tenantA, $userA, [
            'status' => 'sending', 'lease_until' => Carbon::now()->subMinute(), 'retry_count' => 2,
        ]);
        $futureA = $this->pendingRow($tenantA, $userA, [
            'status' => 'sending', 'lease_until' => Carbon::now()->addMinutes(5),
        ]);
        $pendingA = $this->pendingRow($tenantA, $userA);
        $expiredB = $this->pendingRow($tenantB, $userB, [
            'status' => 'sending', 'lease_until' => Carbon::now()->subMinute(),
        ]);

        $exit = Artisan::call('notifications:recover-leases', ['--tenant' => $tenantA->tenant_code]);
        $this->assertSame(0, $exit);
        $this->assertSame(['recovered' => 1], $this->outputJson());
        $recovered = NotificationOutbox::query()->findOrFail($expiredA->id);
        $this->assertSame('pending', $recovered->status);
        $this->assertNull($recovered->lease_until);
        $this->assertNull($recovered->next_retry_at);
        $this->assertSame(2, $recovered->retry_count);
        $this->assertSame('sending', NotificationOutbox::query()->findOrFail($futureA->id)->status);
        $this->assertSame('pending', NotificationOutbox::query()->findOrFail($pendingA->id)->status);
        $this->assertSame('sending', NotificationOutbox::query()->findOrFail($expiredB->id)->status);

        Artisan::call('notifications:recover-leases');
        $this->assertSame(['recovered' => 1], $this->outputJson());
        $this->assertSame('pending', NotificationOutbox::query()->findOrFail($expiredB->id)->status);

        Artisan::call('notifications:recover-leases', ['--tenant' => (string) $tenantB->id]);
        $this->assertSame(['recovered' => 0], $this->outputJson());

        $exit = Artisan::call('notifications:recover-leases', ['--tenant' => 'missing_tenant']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('TENANT_NOT_FOUND', Artisan::output());

        $fake = new RecordingNotificationChannel('sms');
        $this->bindFakeChannel($fake);
        $job = new SendNotificationJob((int) $pendingA->id);
        $this->assertInstanceOf(ShouldQueue::class, $job);
        $job->handle($this->app->make(NotificationSender::class));
        $this->assertSame('sent', NotificationOutbox::query()->findOrFail($pendingA->id)->status);
        $this->assertCount(1, $fake->sent);
        $this->assertSame((int) $pendingA->id, $fake->sent[0]->outboxId);
    }

    public function test_digest_command_sends_only_due_digest_rows_and_validates(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-10 00:00:00', 'UTC'));
        $tenantA = $this->makeTenant();
        $tenantB = $this->makeTenant();
        $userA = $this->makeUser($tenantA);
        $userB = $this->makeUser($tenantB);
        $fake = new RecordingNotificationChannel('sms');
        $this->bindFakeChannel($fake);

        $digestDueA = $this->pendingRow($tenantA, $userA, [], true);
        $nonDigestA = $this->pendingRow($tenantA, $userA);
        $digestFutureA = $this->pendingRow($tenantA, $userA, [
            'scheduled_at' => Carbon::now()->addHour(),
        ], true);
        $digestDueB = $this->pendingRow($tenantB, $userB, [], true);

        $exit = Artisan::call('notifications:digest', ['--tenant' => $tenantA->tenant_code]);
        $payload = $this->outputJson();
        $this->assertSame(0, $exit);
        $this->assertSame([
            'sent' => 1, 'delivered' => 0, 'retried' => 0,
            'failed' => 0, 'skipped' => 0, 'attempts' => 1,
        ], $payload);
        $this->assertSame('sent', NotificationOutbox::query()->findOrFail($digestDueA->id)->status);
        $this->assertSame('pending', NotificationOutbox::query()->findOrFail($nonDigestA->id)->status);
        $this->assertSame('pending', NotificationOutbox::query()->findOrFail($digestFutureA->id)->status);
        $this->assertSame('pending', NotificationOutbox::query()->findOrFail($digestDueB->id)->status);
        $this->assertCount(1, $fake->sent);

        Artisan::call('notifications:digest', ['--tenant' => (string) $tenantB->id, '--limit' => 5]);
        $payload = $this->outputJson();
        $this->assertSame(1, $payload['sent'] ?? null);
        $this->assertSame(1, $payload['attempts'] ?? null);
        $this->assertSame('sent', NotificationOutbox::query()->findOrFail($digestDueB->id)->status);
        $this->assertCount(2, $fake->sent);

        $exit = Artisan::call('notifications:digest', ['--tenant' => 'missing_tenant']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('TENANT_NOT_FOUND', Artisan::output());
        $exit = Artisan::call('notifications:digest', ['--limit' => 0]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('VALIDATION_FAILED', Artisan::output());
        $exit = Artisan::call('notifications:digest', ['--limit' => 'nope']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('VALIDATION_FAILED', Artisan::output());

        Carbon::setTestNow(Carbon::parse('2026-01-10 02:00:00', 'UTC'));
        $exit = Artisan::call('notifications:digest', ['--limit' => 10]);
        $payload = $this->outputJson();
        $this->assertSame(0, $exit);
        $this->assertSame(1, $payload['attempts'] ?? null);
        $this->assertSame(1, $payload['sent'] ?? null);
        $this->assertSame('sent', NotificationOutbox::query()->findOrFail($digestFutureA->id)->status);
        $this->assertSame('pending', NotificationOutbox::query()->findOrFail($nonDigestA->id)->status);
        $this->assertCount(3, $fake->sent);
        $this->assertSame($userA->id, $fake->sent[2]->recipientId);
    }

    public function test_scan_escalations_escalates_unread_rows_repeat_and_respects_limits(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-10 00:00:00', 'UTC'));
        $tenant = $this->makeTenant();
        $owner = $this->executive($tenant);
        $escalationUser = $this->operator($tenant);
        $otherTenant = $this->makeTenant();
        $otherUser = $this->executive($otherTenant);
        $systemTenant = $this->makeTenant();
        $systemUser = $this->executive($systemTenant);

        $this->makeTemplate($tenant);
        $rule = [
            'channel' => 'inapp',
            'template_code' => 'order.approve.pending',
            'escalation' => ['after_minutes' => 30, 'recipients' => [$escalationUser->id]],
        ];
        $this->seedNotificationConfig($tenant, 'notification.rules', ['order.approve' => $rule]);

        $parentId = (int) ($this->notifications->notify(
            $tenant->id,
            'order.approve',
            [$owner->id],
            ['title' => 'Approval', 'order_no' => 'SO-1'],
            ['object_id' => 'SO-1'],
        )['outbox_ids'][0] ?? 0);
        $readId = (int) ($this->notifications->notify(
            $tenant->id,
            'order.approve',
            [$owner->id],
            ['title' => 'Approval', 'order_no' => 'SO-READ'],
            ['object_id' => 'SO-READ'],
        )['outbox_ids'][0] ?? 0);
        NotificationOutbox::query()->whereKey($readId)->update(['read_at' => Carbon::now()]);
        $parent = NotificationOutbox::query()->findOrFail($parentId);

        $this->pendingRow($otherTenant, $otherUser, [
            'channel' => 'inapp',
            'status' => 'delivered',
            'scheduled_at' => Carbon::now(),
            'sent_at' => Carbon::now(),
            'delivered_at' => Carbon::now(),
            'payload' => ['title' => 'No escalation', 'body' => 'Body'],
        ]);
        $this->pendingRow($systemTenant, $systemUser, [
            'rule_id' => 'system.alert',
            'channel' => 'inapp',
            'status' => 'delivered',
            'scheduled_at' => Carbon::now(),
            'sent_at' => Carbon::now(),
            'delivered_at' => Carbon::now(),
            'payload' => ['title' => 'Alert', 'body' => 'Body'],
        ]);

        Carbon::setTestNow(Carbon::parse('2026-01-10 00:20:00', 'UTC'));
        $exit = Artisan::call('notifications:scan-escalations');
        $payload = $this->outputJson();
        $this->assertSame(0, $exit);
        $this->assertSame(['tenants' => 2, 'checked' => 1, 'escalated' => 0], $payload);

        Carbon::setTestNow(Carbon::parse('2026-01-10 00:31:00', 'UTC'));
        Artisan::call('notifications:scan-escalations');
        $payload = $this->outputJson();
        $this->assertSame(['tenants' => 2, 'checked' => 1, 'escalated' => 1], $payload);

        $parent->refresh();
        $this->assertSame(1, $parent->payload['escalation_count'] ?? null);
        $this->assertSame('2026-01-10T00:31:00+00:00', $parent->payload['escalated_at'] ?? null);
        $escalations = $parent->payload['escalations'] ?? [];
        $this->assertIsArray($escalations);
        $this->assertCount(1, $escalations);
        $childId = (int) ($escalations[0]['outbox_ids'][0] ?? 0);
        $child = NotificationOutbox::query()->findOrFail($childId);
        $this->assertSame($tenant->id, (int) $child->tenant_id);
        $this->assertSame('order.approve', $child->rule_id);
        $this->assertSame('user', $child->recipient_type);
        $this->assertSame((int) $escalationUser->id, (int) $child->recipient_id);
        $this->assertSame('inapp', $child->channel);
        $this->assertSame('delivered', $child->status);
        $this->assertNull($child->read_at);
        $this->assertSame($parent->dedupe_key.':esc1:'.$escalationUser->id, $child->dedupe_key);
        $this->assertTrue($child->payload['escalation'] ?? false);
        $this->assertTrue($child->payload['mandatory'] ?? false);
        $this->assertTrue($child->payload['urgent'] ?? false);
        $this->assertSame('Order SO-1 needs your attention.', $child->payload['body'] ?? null);
        $childVars = $child->payload['vars'] ?? [];
        $this->assertIsArray($childVars);
        $this->assertSame(1, $childVars['escalation_level'] ?? null);
        $this->assertSame('order.approve', $childVars['rule_node'] ?? null);
        $audit = OperationLog::query()->where('action', 'notification.escalate')->firstOrFail();
        $this->assertSame('notification_outbox', $audit->object_type);
        $this->assertSame((string) $parentId, $audit->object_id);
        $this->assertIsArray($audit->after_json);
        $this->assertSame(1, $audit->after_json['level'] ?? null);
        $this->assertSame([$childId], $audit->after_json['escalation_outbox_ids'] ?? null);
        $this->assertSame('system', $audit->actor_type);
        $this->assertNull($audit->actor_id);

        $rule['escalation'] = [
            'after_minutes' => 30,
            'repeat_minutes' => 10,
            'max_levels' => 2,
            'recipients' => [$escalationUser->id],
        ];
        $this->seedNotificationConfig($tenant, 'notification.rules', ['order.approve' => $rule]);

        Carbon::setTestNow(Carbon::parse('2026-01-10 00:35:00', 'UTC'));
        Artisan::call('notifications:scan-escalations');
        $payload = $this->outputJson();
        $this->assertSame(['tenants' => 2, 'checked' => 2, 'escalated' => 0], $payload);

        Carbon::setTestNow(Carbon::parse('2026-01-10 00:45:00', 'UTC'));
        Artisan::call('notifications:scan-escalations');
        $payload = $this->outputJson();
        $this->assertSame(['tenants' => 2, 'checked' => 2, 'escalated' => 1], $payload);
        $parent->refresh();
        $this->assertSame(2, $parent->payload['escalation_count'] ?? null);
        $escalations = $parent->payload['escalations'] ?? [];
        $this->assertIsArray($escalations);
        $this->assertCount(2, $escalations);
        $child2Id = (int) ($escalations[1]['outbox_ids'][0] ?? 0);
        $child2 = NotificationOutbox::query()->findOrFail($child2Id);
        $this->assertSame($parent->dedupe_key.':esc2:'.$escalationUser->id, $child2->dedupe_key);
        $this->assertSame(2, OperationLog::query()->where('action', 'notification.escalate')->count());

        Carbon::setTestNow(Carbon::parse('2026-01-10 00:55:00', 'UTC'));
        Artisan::call('notifications:scan-escalations');
        $payload = $this->outputJson();
        $this->assertSame(['tenants' => 2, 'checked' => 3, 'escalated' => 0], $payload);

        $otherRow = NotificationOutbox::query()->where('tenant_id', $otherTenant->id)->firstOrFail();
        $this->assertArrayNotHasKey('escalation_count', $otherRow->payload);
        $this->assertNull(NotificationOutbox::query()->where('tenant_id', $systemTenant->id)->firstOrFail()->read_at);
    }

    public function test_scan_escalations_handles_unconfigured_empty_or_invalid_recipients_and_tenant_filter(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-10 00:00:00', 'UTC'));
        $tenantEmpty = $this->makeTenant();
        $ownerEmpty = $this->executive($tenantEmpty);
        $this->makeTemplate($tenantEmpty);
        $this->seedNotificationConfig($tenantEmpty, 'notification.rules', ['order.approve' => [
            'channel' => 'inapp',
            'template_code' => 'order.approve.pending',
            'escalation' => ['after_minutes' => 10, 'recipients' => []],
        ]]);
        $parentEmptyId = (int) ($this->notifications->notify(
            $tenantEmpty->id,
            'order.approve',
            [$ownerEmpty->id],
            ['title' => 'Approval', 'order_no' => 'E-1'],
            ['object_id' => 'E-1'],
        )['outbox_ids'][0] ?? 0);

        $tenantMissing = $this->makeTenant();
        $ownerMissing = $this->executive($tenantMissing);
        $escalationUser = $this->operator($tenantMissing);
        $this->makeTemplate($tenantMissing);
        $this->seedNotificationConfig($tenantMissing, 'notification.rules', ['order.approve' => [
            'channel' => 'inapp',
            'template_code' => 'order.approve.pending',
            'escalation' => ['after_minutes' => 10, 'recipients' => [999999]],
        ]]);
        $parentMissingId = (int) ($this->notifications->notify(
            $tenantMissing->id,
            'order.approve',
            [$ownerMissing->id],
            ['title' => 'Approval', 'order_no' => 'M-1'],
            ['object_id' => 'M-1'],
        )['outbox_ids'][0] ?? 0);

        Carbon::setTestNow(Carbon::parse('2026-01-10 00:31:00', 'UTC'));
        $exit = Artisan::call('notifications:scan-escalations', ['--tenant' => $tenantEmpty->tenant_code]);
        $this->assertSame(0, $exit);
        $emptyPayload = $this->outputJson();
        $this->assertSame(1, $emptyPayload['tenants'] ?? null);
        $this->assertSame(1, $emptyPayload['checked'] ?? null);
        $this->assertSame(0, $emptyPayload['escalated'] ?? null);

        Artisan::call('notifications:scan-escalations', ['--tenant' => (string) $tenantMissing->id]);
        $missingPayload = $this->outputJson();
        $this->assertSame(1, $missingPayload['tenants'] ?? null);
        $this->assertSame(1, $missingPayload['checked'] ?? null);
        $this->assertSame(0, $missingPayload['escalated'] ?? null);
        $this->assertSame(0, OperationLog::query()->where('action', 'notification.escalate')->count());
        $this->assertArrayNotHasKey('escalation_count', NotificationOutbox::query()->findOrFail($parentEmptyId)->payload);
        $this->assertArrayNotHasKey('escalation_count', NotificationOutbox::query()->findOrFail($parentMissingId)->payload);

        $this->seedNotificationConfig($tenantMissing, 'notification.rules', ['order.approve' => [
            'channel' => 'inapp',
            'template_code' => 'order.approve.pending',
            'escalation' => ['after_minutes' => 10, 'recipients' => [$escalationUser->id]],
        ]]);
        Artisan::call('notifications:scan-escalations', ['--tenant' => $tenantMissing->tenant_code]);
        $this->assertSame(['tenants' => 1, 'checked' => 1, 'escalated' => 1], $this->outputJson());
        $escalatedId = (int) (NotificationOutbox::query()->findOrFail($parentMissingId)->payload['escalations'][0]['outbox_ids'][0] ?? 0);
        $this->assertSame((int) $escalationUser->id, (int) NotificationOutbox::query()->findOrFail($escalatedId)->recipient_id);

        Artisan::call('notifications:scan-escalations', ['--tenant' => $tenantEmpty->tenant_code]);
        $this->assertSame(['tenants' => 1, 'checked' => 1, 'escalated' => 0], $this->outputJson());

        Artisan::call('notifications:scan-escalations');
        $this->assertSame(['tenants' => 2, 'checked' => 3, 'escalated' => 0], $this->outputJson());
        $this->assertSame(1, OperationLog::query()->where('action', 'notification.escalate')->count());

        $exit = Artisan::call('notifications:scan-escalations', ['--tenant' => 'missing_tenant']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('TENANT_NOT_FOUND', Artisan::output());
    }

    public function test_notification_commands_are_scheduled_and_existing_inspire_is_preserved(): void
    {
        $this->app->make(Kernel::class)->bootstrap();
        $events = $this->app->make(Schedule::class)->events();
        $expected = [
            'notifications:dispatch' => ['* * * * *', true],
            'notifications:recover-leases' => ['* * * * *', true],
            'notifications:digest' => ['30 8 * * *', true],
            'notifications:scan-escalations' => ['*/5 * * * *', true],
        ];
        foreach ($expected as $name => [$expression, $overlap]) {
            $event = null;
            foreach ($events as $candidate) {
                if (is_string($candidate->command) && str_contains($candidate->command, $name)) {
                    $event = $candidate;
                    break;
                }
            }
            $this->assertNotNull($event, "Missing scheduled command {$name}");
            $this->assertSame($expression, $event->expression);
            $this->assertSame($overlap, $event->withoutOverlapping);
        }

        $exit = Artisan::call('inspire');
        $this->assertSame(0, $exit);
        $this->assertNotSame('', trim(Artisan::output()));
        $this->assertArrayHasKey('inspire', Artisan::all());
    }
}
