<?php

namespace Tests\Feature;

use App\Domain\Notification\NotificationRuleCatalog;
use App\Domain\Notification\NotificationService;
use App\Models\NotificationOutbox;
use App\Models\PartnerMaster;
use App\Models\TenantPackBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\NotificationFixtures;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class NotificationServiceTest extends TestCase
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

    public function test_notify_resolves_user_role_partner_and_context_recipients(): void
    {
        $tenant = $this->makeTenant();
        $otherTenant = $this->makeTenant();
        $this->makeTemplate($tenant);

        $userA = $this->makeUser($tenant);
        $userB = $this->makeUser($tenant);
        $userDisabled = $this->makeUser($tenant, ['status' => 'disabled']);
        $contextUser = $this->makeUser($tenant);
        $otherUser = $this->makeUser($otherTenant);

        $role = $this->makeRole($tenant, 'operator', ['role_code' => 'OPS_TEAM']);
        $this->assignRole($userB, $role);

        $partner = PartnerMaster::create([
            'tenant_id' => $tenant->id,
            'code' => 'SUP-1',
            'type' => 'supplier',
            'name' => 'Enabled Partner',
            'status' => 'enabled',
        ]);
        PartnerMaster::create([
            'tenant_id' => $tenant->id,
            'code' => 'SUP-2',
            'type' => 'supplier',
            'name' => 'Disabled Partner',
            'status' => 'disabled',
        ]);

        $result = $this->notifications->notify(
            $tenant->id,
            'order.approve',
            [
                ['type' => 'user', 'id' => $userA->id],
                $userA->id,
                'role:OPS_TEAM',
                ['type' => 'partner', 'partner_code' => 'SUP-1'],
                'partner:SUP-2',
                ['type' => 'user', 'id' => $userDisabled->id],
                ['type' => 'user', 'id' => $otherUser->id],
                'bad-spec',
            ],
            ['title' => 'Approval', 'order_no' => 'SO-1'],
            [
                'template_code' => 'order.approve.pending',
                'recipient_id' => $contextUser->id,
                'object_type' => 'order',
                'object_id' => 'SO-1',
            ],
        );

        $this->assertTrue($result['ok']);
        $this->assertSame('ok', $result['status']);
        $this->assertSame(4, $result['counts']['created']);
        $this->assertSame(4, $result['counts']['skipped']);
        $this->assertCount(4, $result['outbox_ids']);

        $rows = NotificationOutbox::query()->where('tenant_id', $tenant->id)->orderBy('id')->get();
        $this->assertCount(4, $rows);

        $this->assertSame(['user', (int) $userA->id, 'inapp', 'delivered'], [
            $rows[0]->recipient_type,
            $rows[0]->recipient_id,
            $rows[0]->channel,
            $rows[0]->status,
        ]);
        $this->assertSame(['user', (int) $userB->id], [$rows[1]->recipient_type, $rows[1]->recipient_id]);
        $this->assertSame(['partner', (int) $partner->id], [$rows[2]->recipient_type, $rows[2]->recipient_id]);
        $this->assertSame(['user', (int) $contextUser->id], [$rows[3]->recipient_type, $rows[3]->recipient_id]);
        $this->assertSame('Approval', $rows[0]->payload['title'] ?? null);
        $this->assertSame('Order SO-1 needs your attention.', $rows[0]->payload['body'] ?? null);
        $this->assertNull($rows[0]->read_at);

        $reasons = array_column($result['skipped'], 'reason');
        $this->assertSame(['partner_disabled', 'user_disabled', 'user_not_found', 'invalid_recipient_spec'], $reasons);
    }

    public function test_notify_without_valid_recipients_returns_structured_result(): void
    {
        $tenant = $this->makeTenant();
        $otherTenant = $this->makeTenant();
        $this->makeTemplate($tenant);
        $otherUser = $this->makeUser($otherTenant);

        $result = $this->notifications->notify(
            $tenant->id,
            'order.approve',
            [['type' => 'user', 'id' => $otherUser->id]],
            ['title' => 'T', 'order_no' => 'O'],
            ['template_code' => 'order.approve.pending'],
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('no_recipients', $result['status']);
        $this->assertSame(0, $result['counts']['created']);
        $this->assertSame('user_not_found', $result['skipped'][0]['reason'] ?? null);
        $this->assertSame(0, NotificationOutbox::query()->count());

        $empty = $this->notifications->notify($tenant->id, 'order.approve', [], [], ['template_code' => 'order.approve.pending']);
        $this->assertSame('no_recipients', $empty['status']);
        $this->assertSame([], $empty['skipped']);
    }

    public function test_notify_uses_rule_recipients_when_argument_is_empty(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $this->makeTemplate($tenant);
        $this->seedRule($tenant, 'rule.with.recipients', [
            'recipients' => [['type' => 'user', 'id' => $user->id]],
            'template_code' => 'order.approve.pending',
            'channel' => 'inapp',
        ]);

        $result = $this->notifications->notify($tenant->id, 'rule.with.recipients', [], ['title' => 'T', 'order_no' => 'O']);

        $this->assertSame('ok', $result['status']);
        $this->assertSame(1, $result['counts']['created']);
        $this->assertSame((int) $user->id, NotificationOutbox::query()->firstOrFail()->recipient_id);
    }

    public function test_preference_unsubscribe_is_skipped_unless_mandatory(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $this->makeTemplate($tenant);
        $this->makePreference($tenant, $user, 'order.approve', ['subscribed' => false]);

        $skipped = $this->notifications->notify(
            $tenant->id,
            'order.approve',
            [$user->id],
            ['title' => 'T', 'order_no' => 'O'],
            ['template_code' => 'order.approve.pending', 'object_id' => 'skip'],
        );
        $this->assertSame('skipped', $skipped['status']);
        $this->assertSame('unsubscribed', $skipped['skipped'][0]['reason'] ?? null);
        $this->assertSame(0, NotificationOutbox::query()->count());

        $this->seedNotificationConfig($tenant, 'notification.mandatory_nodes', ['order.approve' => 'Legal notice']);
        $mandatory = $this->notifications->notify(
            $tenant->id,
            'order.approve',
            [$user->id],
            ['title' => 'T', 'order_no' => 'O'],
            ['template_code' => 'order.approve.pending', 'object_id' => 'mandatory'],
        );
        $this->assertSame('ok', $mandatory['status']);
        $this->assertSame(1, $mandatory['counts']['created']);
        $this->assertTrue(NotificationOutbox::query()->firstOrFail()->payload['mandatory'] === true);

        $this->makePreference($tenant, $user, 'order.urgent', ['subscribed' => false]);
        $contextMandatory = $this->notifications->notify(
            $tenant->id,
            'order.urgent',
            [$user->id],
            ['title' => 'T', 'order_no' => 'O'],
            ['template_code' => 'order.approve.pending', 'mandatory' => true, 'object_id' => 'ctx'],
        );
        $this->assertSame(1, $contextMandatory['counts']['created']);
    }

    public function test_preference_channel_overrides_take_effect(): void
    {
        $tenant = $this->makeTenant();
        $userPrefersSms = $this->makeUser($tenant);
        $userPrefersInApp = $this->makeUser($tenant);
        $this->makeTemplate($tenant, [
            'template_code' => 'override.node',
            'channel' => 'inapp',
            'title_template' => 'Title',
            'body_template' => 'Body {{order_no}}',
            'variables_schema' => ['order_no' => ['type' => 'string', 'required' => true]],
        ]);
        $this->makeTemplate($tenant, [
            'template_code' => 'override.node',
            'channel' => 'sms',
            'title_template' => 'Title',
            'body_template' => 'Body {{order_no}}',
            'variables_schema' => ['order_no' => ['type' => 'string', 'required' => true]],
        ]);

        $this->makePreference($tenant, $userPrefersSms, 'override.node', [
            'preferred_channel' => 'sms',
            'fallback_channel' => 'inapp',
        ]);
        $this->makePreference($tenant, $userPrefersInApp, 'override.node', [
            'preferred_channel' => 'inapp',
            'fallback_channel' => 'inapp',
        ]);

        $result = $this->notifications->notify(
            $tenant->id,
            'override.node',
            [$userPrefersSms->id, $userPrefersInApp->id],
            ['order_no' => 'O-1'],
            ['channel' => 'inapp'],
        );

        $this->assertSame(2, $result['counts']['created']);
        $smsRow = NotificationOutbox::query()->where('recipient_id', $userPrefersSms->id)->firstOrFail();
        $this->assertSame('sms', $smsRow->channel);
        $this->assertSame('inapp', $smsRow->fallback_channel);
        $this->assertSame('pending', $smsRow->status);

        $inappRow = NotificationOutbox::query()->where('recipient_id', $userPrefersInApp->id)->firstOrFail();
        $this->assertSame('inapp', $inappRow->channel);
        $this->assertNull($inappRow->fallback_channel);
        $this->assertSame('delivered', $inappRow->status);
    }

    public function test_quiet_hours_delay_only_non_urgent_notifications(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $this->makeTemplate($tenant, ['template_code' => 'quiet.node']);
        $this->makePreference($tenant, $user, 'quiet.node', [
            'quiet_hours' => ['start' => '22:00', 'end' => '07:00'],
        ]);

        Carbon::setTestNow(Carbon::parse('2026-01-10 14:00:00', 'UTC')); // 22:00 Asia/Shanghai
        $baseContext = ['template_code' => 'quiet.node', 'object_id' => 'base'];
        $vars = ['title' => 'T', 'order_no' => 'O'];

        $delayed = $this->notifications->notify($tenant->id, 'quiet.node', [$user->id], $vars, $baseContext);
        $row = NotificationOutbox::query()->findOrFail($delayed['outbox_ids'][0] ?? 0);
        $this->assertSame('pending', $row->status);
        $this->assertSame('2026-01-10T23:00:00+00:00', $row->scheduled_at?->utc()->toIso8601String());

        foreach ([
            'urgent' => ['urgent' => true],
            'escalation' => ['escalation' => true],
            'mandatory' => ['mandatory' => true],
            'bypass' => ['bypass_quiet_hours' => true],
        ] as $name => $flag) {
            $result = $this->notifications->notify(
                $tenant->id,
                'quiet.node',
                [$user->id],
                $vars,
                array_merge($baseContext, ['object_id' => $name], $flag),
            );
            $row = NotificationOutbox::query()->findOrFail($result['outbox_ids'][0] ?? 0);
            $this->assertSame('delivered', $row->status, $name);
            $this->assertSame('2026-01-10T14:00:00+00:00', $row->scheduled_at?->utc()->toIso8601String(), $name);
        }
    }

    public function test_quiet_hours_same_day_window_context_override_and_disabled_preference(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $this->makeTemplate($tenant, ['template_code' => 'sameday.node']);
        $vars = ['title' => 'T', 'order_no' => 'O'];
        $context = [
            'template_code' => 'sameday.node',
            'quiet_hours' => ['start' => '09:00', 'end' => '12:00'],
        ];

        Carbon::setTestNow(Carbon::parse('2026-01-10 01:00:00', 'UTC')); // 09:00 Asia/Shanghai
        $delayed = $this->notifications->notify($tenant->id, 'sameday.node', [$user->id], $vars, $context + ['object_id' => 'same']);
        $row = NotificationOutbox::query()->findOrFail($delayed['outbox_ids'][0] ?? 0);
        $this->assertSame('2026-01-10T04:00:00+00:00', $row->scheduled_at?->utc()->toIso8601String());

        $this->makePreference($tenant, $user, 'sameday.node', ['quiet_hours' => []]);
        $disabled = $this->notifications->notify($tenant->id, 'sameday.node', [$user->id], $vars, $context + ['object_id' => 'disabled']);
        $row = NotificationOutbox::query()->findOrFail($disabled['outbox_ids'][0] ?? 0);
        $this->assertSame('delivered', $row->status);
        $this->assertSame('2026-01-10T01:00:00+00:00', $row->scheduled_at?->utc()->toIso8601String());

        Carbon::setTestNow(Carbon::parse('2026-01-10 05:00:00', 'UTC')); // 13:00 Asia/Shanghai, outside window
        $outside = $this->notifications->notify($tenant->id, 'sameday.node', [$user->id], $vars, $context + ['object_id' => 'outside']);
        $row = NotificationOutbox::query()->findOrFail($outside['outbox_ids'][0] ?? 0);
        $this->assertSame('delivered', $row->status);
        $this->assertSame('2026-01-10T05:00:00+00:00', $row->scheduled_at?->utc()->toIso8601String());
    }

    public function test_digest_schedule_and_explicit_scheduled_at_override(): void
    {
        $tenant = $this->makeTenant(['timezone' => 'Asia/Shanghai']);
        $user = $this->makeUser($tenant);
        $this->makeTemplate($tenant, ['template_code' => 'digest.node']);
        Carbon::setTestNow(Carbon::parse('2026-01-10 02:00:00', 'UTC')); // 10:00 Asia/Shanghai
        $vars = ['title' => 'T', 'order_no' => 'O'];

        $digest = $this->notifications->notify($tenant->id, 'digest.node', [$user->id], $vars, [
            'template_code' => 'digest.node',
            'digest' => true,
            'object_id' => 'digest',
        ]);
        $row = NotificationOutbox::query()->findOrFail($digest['outbox_ids'][0] ?? 0);
        $this->assertTrue($row->payload['digest'] === true);
        $this->assertSame('pending', $row->status);
        $this->assertSame('2026-01-11T00:30:00+00:00', $row->scheduled_at?->utc()->toIso8601String());

        $explicit = $this->notifications->notify($tenant->id, 'digest.node', [$user->id], $vars, [
            'template_code' => 'digest.node',
            'digest' => true,
            'scheduled_at' => '2026-01-10 12:00',
            'object_id' => 'explicit',
        ]);
        $row = NotificationOutbox::query()->findOrFail($explicit['outbox_ids'][0] ?? 0);
        $this->assertSame('2026-01-10T04:00:00+00:00', $row->scheduled_at?->utc()->toIso8601String());

        $this->seedNotificationConfig($tenant, 'notification.settings', ['digest_time' => '09:15']);
        $configured = $this->notifications->notify($tenant->id, 'digest.node', [$user->id], $vars, [
            'template_code' => 'digest.node',
            'digest' => true,
            'object_id' => 'configured',
        ]);
        $row = NotificationOutbox::query()->findOrFail($configured['outbox_ids'][0] ?? 0);
        $this->assertSame('2026-01-11T01:15:00+00:00', $row->scheduled_at?->utc()->toIso8601String());
    }

    public function test_rule_digest_strategy_from_tenant_and_pack_config_is_read_only_compatible(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $this->makeTemplate($tenant, ['template_code' => 'daily.report']);
        TenantPackBinding::create([
            'tenant_id' => $tenant->id,
            'pack_id' => 'mold_pack',
            'pack_version' => '1.0.0',
            'binding_status' => 'active',
            'schema_name' => 'mold_pack',
        ]);
        $this->seedNotificationConfig($tenant, 'notification.rules', [
            'daily.report' => [
                'template_code' => 'daily.report',
                'channel' => 'inapp',
                'summary_strategy' => 'daily_digest',
            ],
        ], 'mold_pack');
        $this->seedNotificationConfig($tenant, 'notification.mandatory_nodes', ['daily.report' => 'Required report'], 'mold_pack');

        $catalog = $this->app->make(NotificationRuleCatalog::class)->load($tenant->id);
        $this->assertSame('mold_pack', $catalog['pack_id']);
        $this->assertArrayHasKey('daily.report', $catalog['rules']);
        $this->assertSame('Required report', $catalog['mandatory_nodes']['daily.report'] ?? null);

        $this->seedNotificationConfig($tenant, 'notification.mandatory_nodes', ['daily.report' => 'Tenant override']);
        $catalog = $this->app->make(NotificationRuleCatalog::class)->load($tenant->id);
        $this->assertSame('Tenant override', $catalog['mandatory_nodes']['daily.report'] ?? null);

        Carbon::setTestNow(Carbon::parse('2026-01-10 02:00:00', 'UTC'));
        $result = $this->notifications->notify($tenant->id, 'daily.report', [$user->id], ['title' => 'T', 'order_no' => 'O']);
        $row = NotificationOutbox::query()->findOrFail($result['outbox_ids'][0] ?? 0);
        $this->assertTrue($row->payload['digest'] === true);
        $this->assertTrue($row->payload['mandatory'] === true);
        $this->assertSame('2026-01-11T00:30:00+00:00', $row->scheduled_at?->utc()->toIso8601String());
    }
}
