<?php

namespace Tests\Feature;

use App\Domain\Notification\PreferenceService;
use App\Models\NotificationOutbox;
use App\Models\NotificationPreference;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\NotificationFixtures;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class NotificationApiTest extends TestCase
{
    use NotificationFixtures;
    use RbacFixtures;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function inboxRow(SysTenant $tenant, SysUser $user, array $overrides = []): NotificationOutbox
    {
        $now = Carbon::now();

        return NotificationOutbox::create(array_merge([
            'tenant_id' => $tenant->id,
            'rule_id' => 'order.approve',
            'dedupe_key' => 'test:'.Str::uuid()->toString(),
            'recipient_type' => 'user',
            'recipient_id' => $user->id,
            'channel' => 'inapp',
            'template_code' => 'order.approve.pending',
            'payload' => [
                'title' => 'Title',
                'body' => 'Body',
                'object_ref' => ['type' => 'order', 'id' => 'SO-1', 'url' => 'https://example.test/orders/SO-1'],
                'object_type' => 'order',
                'object_id' => 'SO-1',
                'url' => 'https://example.test/orders/SO-1',
                'vars' => ['secret' => 'should-not-leak'],
            ],
            'status' => 'delivered',
            'retry_count' => 0,
            'scheduled_at' => $now,
            'sent_at' => $now,
            'delivered_at' => $now,
        ], $overrides));
    }

    public function test_message_center_and_preference_endpoints_require_auth_and_permission(): void
    {
        $this->getJson('/api/v1/notifications')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/notifications/read-all')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/notifications/1/read')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->getJson('/api/v1/me/notification-preferences')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->putJson('/api/v1/me/notification-preferences', ['rule_node' => 'order.approve', 'subscribed' => true])
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');

        $tenant = $this->makeTenant();
        $noRole = $this->makeUser($tenant);
        $executive = $this->executive($tenant);

        $this->asUser($noRole)->getJson('/api/v1/notifications')->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($noRole)->postJson('/api/v1/notifications/read-all')->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($noRole)->postJson('/api/v1/notifications/1/read')->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($noRole)->getJson('/api/v1/me/notification-preferences')->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($noRole)->putJson('/api/v1/me/notification-preferences', ['rule_node' => 'order.approve', 'subscribed' => true])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')
            ->where('actor_id', $noRole->id)->get();
        $this->assertGreaterThanOrEqual(5, $denied->count());
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => is_array($log->after_json)
            && ($log->after_json['permission'] ?? null) === 'notification.read'));

        $this->asUser($executive)->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('code', 0);
        $this->asUser($executive)->getJson('/api/v1/me/notification-preferences')->assertOk()->assertJsonPath('code', 0);
    }

    public function test_message_center_paginates_filters_unread_and_isolates_users_and_tenants(): void
    {
        $tenant = $this->makeTenant();
        $otherTenant = $this->makeTenant();
        $userA = $this->executive($tenant);
        $userB = $this->executive($tenant);
        $userC = $this->executive($otherTenant);

        Carbon::setTestNow(Carbon::parse('2026-01-10 01:00:00', 'UTC'));
        $n1 = $this->inboxRow($tenant, $userA, ['payload' => ['title' => 'Title 1', 'body' => 'Body 1', 'object_type' => 'order', 'object_id' => 'SO-1']]);
        Carbon::setTestNow(Carbon::parse('2026-01-10 02:00:00', 'UTC'));
        $n2 = $this->inboxRow($tenant, $userA, ['payload' => ['title' => 'Title 2', 'body' => 'Body 2']]);
        Carbon::setTestNow(Carbon::parse('2026-01-10 03:00:00', 'UTC'));
        $n3 = $this->inboxRow($tenant, $userA, ['payload' => ['title' => 'Title 3', 'body' => 'Body 3', 'url' => 'https://example.test/x']]);
        $n1->read_at = Carbon::parse('2026-01-10 03:30:00', 'UTC');
        $n1->save();

        $this->inboxRow($tenant, $userB, ['payload' => ['title' => 'Other user', 'body' => 'Body']]);
        $this->inboxRow($otherTenant, $userC, ['payload' => ['title' => 'Other tenant', 'body' => 'Body']]);
        $this->inboxRow($tenant, $userA, ['channel' => 'sms', 'status' => 'pending', 'payload' => ['title' => 'SMS', 'body' => 'Body']]);
        $this->inboxRow($tenant, $userA, ['status' => 'pending', 'payload' => ['title' => 'Pending', 'body' => 'Body']]);
        $this->inboxRow($tenant, $userA, ['recipient_type' => 'partner', 'recipient_id' => 999, 'payload' => ['title' => 'Partner', 'body' => 'Body']]);

        $page1 = $this->asUser($userA)->getJson('/api/v1/notifications?per_page=2&page=1');
        $page1->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.page', 1)
            ->assertJsonPath('data.per_page', 2)
            ->assertJsonPath('data.page_size', 2)
            ->assertJsonPath('data.last_page', 2)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.id', (int) $n3->id)
            ->assertJsonPath('data.items.0.title', 'Title 3')
            ->assertJsonPath('data.items.0.url', 'https://example.test/x')
            ->assertJsonPath('data.items.0.read_at', null)
            ->assertJsonPath('data.items.1.id', (int) $n2->id);

        $item = $page1->json('data.items.0');
        $this->assertIsArray($item);
        $this->assertSame([
            'id', 'rule_id', 'template_code', 'title', 'body', 'object_ref',
            'object_type', 'object_id', 'url', 'status', 'read_at', 'delivered_at', 'created_at',
        ], array_keys($item));
        $this->assertStringNotContainsString('should-not-leak', (string) $page1->getContent());
        $this->assertStringNotContainsString('"vars"', (string) $page1->getContent());

        $this->asUser($userA)->getJson('/api/v1/notifications?per_page=2&page=2')
            ->assertOk()
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.last_page', 2)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', (int) $n1->id)
            ->assertJsonPath('data.items.0.read_at', '2026-01-10T03:30:00+00:00');

        $unread = $this->asUser($userA)->getJson('/api/v1/notifications?unread=1');
        $unread->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonCount(2, 'data.items');
        $ids = array_column($unread->json('data.items'), 'id');
        $this->assertSame([(int) $n3->id, (int) $n2->id], $ids);

        $this->asUser($userA)->getJson('/api/v1/notifications?unread=0')
            ->assertOk()
            ->assertJsonPath('data.total', 3);

        $this->asUser($userC)->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.title', 'Other tenant');

        $this->asUser($userB)->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.title', 'Other user');

        $this->asUser($userA)->getJson('/api/v1/notifications?per_page=0')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($userA)->getJson('/api/v1/notifications?per_page=101')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($userA)->getJson('/api/v1/notifications?unread=abc')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
    }

    public function test_mark_read_and_read_all_only_affect_own_inapp_notifications(): void
    {
        $tenant = $this->makeTenant();
        $otherTenant = $this->makeTenant();
        $userA = $this->executive($tenant);
        $userB = $this->executive($tenant);
        $userC = $this->executive($otherTenant);

        $a1 = $this->inboxRow($tenant, $userA);
        $a2 = $this->inboxRow($tenant, $userA);
        $a3 = $this->inboxRow($tenant, $userA, ['channel' => 'sms', 'status' => 'pending']);
        $a4 = $this->inboxRow($tenant, $userA, ['status' => 'pending']);
        $b1 = $this->inboxRow($tenant, $userB);
        $c1 = $this->inboxRow($otherTenant, $userC);

        $firstRead = $this->asUser($userA)->postJson('/api/v1/notifications/'.$a1->id.'/read');
        $firstRead->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.id', (int) $a1->id);
        $readAt = (string) $firstRead->json('data.read_at');
        $this->assertNotSame('', $readAt);
        $this->assertSame($readAt, NotificationOutbox::query()->findOrFail($a1->id)->read_at?->toIso8601String());

        $secondRead = $this->asUser($userA)->postJson('/api/v1/notifications/'.$a1->id.'/read');
        $secondRead->assertOk()->assertJsonPath('data.read_at', $readAt);

        $this->asUser($userB)->postJson('/api/v1/notifications/'.$a2->id.'/read')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($userA)->postJson('/api/v1/notifications/'.$b1->id.'/read')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($userC)->postJson('/api/v1/notifications/'.$a2->id.'/read')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->asUser($userA)->postJson('/api/v1/notifications/'.$c1->id.'/read')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->asUser($userA)->postJson('/api/v1/notifications/999999/read')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->asUser($userA)->postJson('/api/v1/notifications/'.$a3->id.'/read')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->asUser($userA)->postJson('/api/v1/notifications/'.$a4->id.'/read')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');

        $this->assertNull(NotificationOutbox::query()->findOrFail($a2->id)->read_at);
        $this->assertNull(NotificationOutbox::query()->findOrFail($b1->id)->read_at);

        $this->asUser($userA)->postJson('/api/v1/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.updated', 1);

        $this->assertNotNull(NotificationOutbox::query()->findOrFail($a2->id)->read_at);
        $this->assertNull(NotificationOutbox::query()->findOrFail($a3->id)->read_at);
        $this->assertNull(NotificationOutbox::query()->findOrFail($a4->id)->read_at);
        $this->assertNull(NotificationOutbox::query()->findOrFail($b1->id)->read_at);
        $this->assertNull(NotificationOutbox::query()->findOrFail($c1->id)->read_at);

        $this->asUser($userA)->postJson('/api/v1/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('data.updated', 0);
    }

    public function test_preferences_read_write_validation_and_locked_mandatory(): void
    {
        $tenant = $this->makeTenant();
        $otherTenant = $this->makeTenant();
        $user = $this->executive($tenant);
        $otherUser = $this->executive($tenant);
        $this->seedNotificationConfig($tenant, 'notification.mandatory_nodes', ['order.mandatory']);

        $initial = $this->asUser($user)->getJson('/api/v1/me/notification-preferences');
        $initial->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.preferences.0.rule_node', 'order.mandatory')
            ->assertJsonPath('data.preferences.0.subscribed', true)
            ->assertJsonPath('data.preferences.0.locked', true)
            ->assertJsonPath('data.preferences.0.mandatory', true)
            ->assertJsonPath('data.preferences.0.mandatory_note', PreferenceService::DEFAULT_MANDATORY_NOTE)
            ->assertJsonPath('data.preferences.0.quiet_hours', null)
            ->assertJsonPath('data.preferences.0.preferred_channel', null)
            ->assertJsonPath('data.preferences.0.fallback_channel', null);

        $this->asUser($otherUser)->getJson('/api/v1/me/notification-preferences')
            ->assertOk()->assertJsonCount(1, 'data.preferences');

        $updated = $this->asUser($user)->putJson('/api/v1/me/notification-preferences', [
            'rule_node' => 'order.approved',
            'subscribed' => false,
            'quiet_hours' => ['start' => '22:00', 'end' => '07:00'],
            'preferred_channel' => 'inapp',
            'fallback_channel' => 'smtp',
        ]);
        $updated->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonCount(2, 'data.preferences')
            ->assertJsonPath('data.preferences.0.rule_node', 'order.approved')
            ->assertJsonPath('data.preferences.0.subscribed', false)
            ->assertJsonPath('data.preferences.0.locked', false)
            ->assertJsonPath('data.preferences.0.quiet_hours.start', '22:00')
            ->assertJsonPath('data.preferences.0.quiet_hours.end', '07:00')
            ->assertJsonPath('data.preferences.0.preferred_channel', 'inapp')
            ->assertJsonPath('data.preferences.0.fallback_channel', 'smtp');

        $log = OperationLog::query()->where('action', 'notification.preference.update')->firstOrFail();
        $this->assertSame($tenant->id, $log->tenant_id);
        $this->assertSame($user->id, $log->actor_id);
        $this->assertSame($user->id.':order.approved', $log->object_id);
        $this->assertSame('notification_preference', $log->object_type);

        $this->asUser($user)->putJson('/api/v1/me/notification-preferences', ['preferences' => [[
            'rule_node' => 'order.mandatory',
            'quiet_hours' => ['start' => '23:00', 'end' => '06:00'],
            'preferred_channel' => 'sms',
        ]]])->assertOk()
            ->assertJsonPath('data.preferences.1.rule_node', 'order.mandatory')
            ->assertJsonPath('data.preferences.1.subscribed', true)
            ->assertJsonPath('data.preferences.1.locked', true)
            ->assertJsonPath('data.preferences.1.quiet_hours.start', '23:00')
            ->assertJsonPath('data.preferences.1.preferred_channel', 'sms');

        $mandatoryRow = NotificationPreference::query()
            ->where('user_id', $user->id)->where('rule_node', 'order.mandatory')->firstOrFail();
        $this->assertTrue($mandatoryRow->subscribed);
        $this->assertSame(PreferenceService::DEFAULT_MANDATORY_NOTE, $mandatoryRow->mandatory_note);

        $beforeCount = NotificationPreference::query()->count();
        $beforeAudit = OperationLog::query()->where('action', 'notification.preference.update')->count();
        $locked = $this->asUser($user)->putJson('/api/v1/me/notification-preferences', ['preferences' => [
            ['rule_node' => 'order.mandatory', 'subscribed' => false],
            ['rule_node' => 'never.created', 'subscribed' => false],
        ]]);
        $locked->assertStatus(422)->assertJsonPath('code', 'PREFERENCE_LOCKED');
        $lockedErrors = $locked->json('errors');
        $this->assertIsArray($lockedErrors);
        $this->assertSame([PreferenceService::DEFAULT_MANDATORY_NOTE], $lockedErrors['items.0.subscribed'] ?? null);
        $this->assertSame($beforeCount, NotificationPreference::query()->count());
        $this->assertSame($beforeAudit, OperationLog::query()->where('action', 'notification.preference.update')->count());
        $this->assertFalse(NotificationPreference::query()->where('rule_node', 'never.created')->exists());
        $this->assertTrue(NotificationPreference::query()
            ->where('user_id', $user->id)->where('rule_node', 'order.mandatory')->firstOrFail()->subscribed);

        $this->asUser($user)->putJson('/api/v1/me/notification-preferences', [
            'rule_node' => 'order.approved',
            'subscribed' => true,
            'preferred_channel' => '',
            'quiet_hours' => null,
        ])->assertOk()
            ->assertJsonPath('data.preferences.0.subscribed', true)
            ->assertJsonPath('data.preferences.0.preferred_channel', null)
            ->assertJsonPath('data.preferences.0.fallback_channel', 'smtp')
            ->assertJsonPath('data.preferences.0.quiet_hours', null);

        $badChannel = $this->asUser($user)->putJson('/api/v1/me/notification-preferences', [
            'rule_node' => 'order.approved',
            'preferred_channel' => 'fax',
        ]);
        $badChannel->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $badChannelErrors = $badChannel->json('errors');
        $this->assertIsArray($badChannelErrors);
        $this->assertSame(
            ['preferred_channel must be one of: inapp, wecom, wechat, smtp, sms or null.'],
            $badChannelErrors['items.0.preferred_channel'] ?? null,
        );

        $this->asUser($user)->putJson('/api/v1/me/notification-preferences', [
            'rule_node' => 'order.approved',
            'quiet_hours' => ['start' => '25:00', 'end' => '07:00'],
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->asUser($user)->putJson('/api/v1/me/notification-preferences', [
            'rule_node' => 'order.approved',
            'quiet_hours' => ['start' => '07:00', 'end' => '07:00'],
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->asUser($user)->putJson('/api/v1/me/notification-preferences', [
            'rule_node' => 'order.approved',
            'quiet_hours' => ['start' => '07:00', 'end' => '08:00', 'extra' => 'x'],
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->asUser($user)->putJson('/api/v1/me/notification-preferences', [
            'rule_node' => 'order.approved',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->asUser($user)->putJson('/api/v1/me/notification-preferences', [
            'preferences' => [
                ['rule_node' => 'dup.node', 'subscribed' => true],
                ['rule_node' => 'dup.node', 'subscribed' => false],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->asUser($user)->putJson('/api/v1/me/notification-preferences', [
            'rule_node' => 'bad node!',
            'subscribed' => true,
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->asUser($user)->putJson('/api/v1/me/notification-preferences', ['subscribed' => true])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->asUser($user)->putJson('/api/v1/me/notification-preferences', ['preferences' => []])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $otherTenantUser = $this->executive($otherTenant);
        $this->asUser($otherTenantUser)->getJson('/api/v1/me/notification-preferences')
            ->assertOk()->assertJsonPath('data.preferences', []);
        $this->asUser($otherUser)->getJson('/api/v1/me/notification-preferences')
            ->assertOk()->assertJsonPath('data.preferences.0.rule_node', 'order.mandatory');
    }
}
