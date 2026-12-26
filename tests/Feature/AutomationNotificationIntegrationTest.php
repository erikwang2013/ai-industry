<?php

namespace Tests\Feature;

use App\Domain\Automation\Contracts\NotificationSender;
use App\Domain\Automation\NotificationServiceSender;
use App\Models\NotificationOutbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\NotificationFixtures;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class AutomationNotificationIntegrationTest extends TestCase
{
    use NotificationFixtures;
    use RbacFixtures;
    use RefreshDatabase;

    public function test_automation_notification_contract_is_bound_to_notification_service(): void
    {
        $sender = $this->app->make(NotificationSender::class);

        $this->assertInstanceOf(NotificationServiceSender::class, $sender);

        $tenant = $this->makeTenant();
        [$user] = $this->makeUserWithRole($tenant, 'executive');

        $this->makeTemplate($tenant, [
            'template_code' => 'order.test',
            'channel' => 'inapp',
            'title_template' => 'Hi {{title}}',
            'body_template' => 'Body {{order_no}}',
            'variables_schema' => [
                'title' => ['type' => 'string', 'required' => true],
                'order_no' => ['type' => 'string', 'required' => true],
            ],
        ]);
        $this->seedRule($tenant, 'order.test', ['template_code' => 'order.test', 'channel' => 'inapp']);

        $result = $sender->notify(
            $tenant->id,
            'order.test',
            [['type' => 'user', 'user_id' => $user->id]],
            ['title' => 'Hello', 'order_no' => 'ORD-1'],
            ['rule_code' => 'A1', 'trigger' => 'event'],
        );

        $this->assertSame('ok', $result['status']);
        $this->assertSame(1, NotificationOutbox::query()->where('tenant_id', $tenant->id)->count());
        $row = NotificationOutbox::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('delivered', $row->status);
        $this->assertSame($user->id, (int) $row->recipient_id);
        $this->assertSame('order.test', $row->template_code);
    }
}
