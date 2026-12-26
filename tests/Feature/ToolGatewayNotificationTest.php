<?php

namespace Tests\Feature;

use App\Domain\Agent\Contracts\NotificationGateway;
use App\Domain\Agent\NotificationServiceGateway;
use App\Domain\Agent\ToolContext;
use App\Domain\Agent\ToolGateway;
use App\Domain\Agent\ToolWriteHandler;
use App\Models\NotificationOutbox;
use App\Models\OperationLog;
use App\Models\SysUser;
use RuntimeException;
use Tests\Support\AgentDashboardFixtures;
use Tests\Support\NotificationFixtures;
use Tests\Support\RbacFixtures;
use Tests\Support\RecordServiceTestCase;

require_once __DIR__.'/../Support/AgentDashboardFixtures.php';

class ToolGatewayNotificationTest extends RecordServiceTestCase
{
    use AgentDashboardFixtures;
    use NotificationFixtures;
    use RbacFixtures;

    private ToolGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureDemoManifest();
        $this->addAgentColumns($this->tenant->id);
        $this->gateway = $this->app->make(ToolGateway::class);
    }

    public function test_default_gateway_is_notification_service_adapter_and_audits(): void
    {
        $this->assertInstanceOf(NotificationServiceGateway::class, $this->app->make(NotificationGateway::class));

        [$notifyUser, $notifyRole] = $this->makeUserWithRole($this->tenant, 'executive');
        $this->makeTemplate($this->tenant, [
            'template_code' => 'mold_delay_notice',
            'channel' => 'inapp',
            'title_template' => 'Mold delay',
            'body_template' => 'Object {{object_ref}} delayed.',
            'variables_schema' => [
                'object_ref' => ['type' => 'string', 'required' => true],
            ],
        ]);
        $this->seedRule($this->tenant, 'mold.delay.notice', [
            'template_code' => 'mold_delay_notice',
            'channel' => 'inapp',
        ]);

        $result = $this->gateway->invoke('create_outbox_notification', [
            'rule_node' => 'mold.delay.notice',
            'template' => 'mold_delay_notice',
            'recipients' => [$notifyUser->id, ['type' => 'role', 'id' => $notifyRole->id]],
            'vars' => ['object_ref' => 'DEMO-REF-1'],
            'object_ref' => 'DEMO-REF-1',
        ], $this->context([
            'user' => $this->user,
            'writeTools' => ['create_outbox_notification'],
            'agentRunId' => 31,
            'requestId' => 'req-notify-1',
        ]));

        $this->assertTrue($result['ok'], (string) json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('mold.delay.notice', $result['data']['rule_node']);
        $this->assertSame('mold_delay_notice', $result['data']['template']);
        $this->assertSame('DEMO-REF-1', $result['data']['object_ref']);
        $this->assertSame([
            ['type' => 'user', 'id' => $notifyUser->id],
            ['type' => 'role', 'id' => $notifyRole->id],
        ], $result['data']['recipients']);
        $this->assertSame('ok', $result['data']['result']['status'] ?? null);
        $this->assertSame(1, NotificationOutbox::query()->where('tenant_id', $this->tenant->id)->where('template_code', 'mold_delay_notice')->count());

        $log = OperationLog::query()
            ->where('action', 'notification.outbox.create')
            ->where('object_id', 'mold.delay.notice')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('ai_agent', $log->actor_type);
        $this->assertNull($log->actor_id);
        $this->assertSame('req-notify-1', $log->request_id);
        $this->assertSame(2, $log->after_json['recipient_count'] ?? null);
        $this->assertSame('31', $log->after_json['source_ref'] ?? null);
    }

    public function test_fake_gateway_receives_normalized_arguments_and_safe_audit(): void
    {
        $fake = $this->fakeGateway();
        $fake->result = ['status' => 'queued', 'notification_ids' => [101, 102]];

        $result = $this->gateway->invoke('create_outbox_notification', [
            'rule_node' => 'mold.delay.alert',
            'template' => 'mold_delay_alert',
            'recipients' => [
                7,
                ['type' => 'role', 'id' => 3],
                ['user_id' => 8],
                ['role_id' => 4],
                ['partner_id' => 9],
            ],
            'vars' => ['mold_no' => 'M-001', 'secret_amount' => '123.45', 'days' => 3],
            'object_ref' => ['entity' => 'demo_item', 'id' => 123],
        ], $this->context([
            'user' => $this->user,
            'agentCode' => 'notify_agent',
            'writeTools' => ['create_outbox_notification'],
            'agentRunId' => 55,
            'sourceRef' => 'run-ref-55',
            'requestId' => 'req-notify-1',
        ]));

        $this->assertTrue($result['ok'], (string) json_encode($result, JSON_UNESCAPED_UNICODE));
        $expectedRecipients = [
            ['type' => 'user', 'id' => 7],
            ['type' => 'role', 'id' => 3],
            ['type' => 'user', 'id' => 8],
            ['type' => 'role', 'id' => 4],
            ['type' => 'partner', 'id' => 9],
        ];
        $this->assertSame($expectedRecipients, $result['data']['recipients']);
        $this->assertSame('mold_delay_alert', $result['data']['template']);
        $this->assertSame(['entity' => 'demo_item', 'id' => 123], $result['data']['object_ref']);
        $this->assertSame(['status' => 'queued', 'notification_ids' => [101, 102]], $result['data']['result']);

        $this->assertCount(1, $fake->calls);
        $call = $fake->calls[0];
        $this->assertSame((int) $this->tenant->id, $call['tenant_id']);
        $this->assertSame('mold.delay.alert', $call['rule_node']);
        $this->assertSame($expectedRecipients, $call['recipients']);
        $this->assertSame(['mold_no' => 'M-001', 'secret_amount' => '123.45', 'days' => 3], $call['vars']);
        $this->assertSame([
            'template_code' => 'mold_delay_alert',
            'object_ref' => ['entity' => 'demo_item', 'id' => 123],
            'agent_code' => 'notify_agent',
            'agent_run_id' => 55,
            'source_ref' => 'run-ref-55',
            'request_id' => 'req-notify-1',
            'user_id' => (int) $this->user->id,
        ], $call['context']);

        $log = OperationLog::query()
            ->where('action', 'notification.outbox.create')
            ->where('object_id', 'mold.delay.alert')
            ->where('request_id', 'req-notify-1')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('ai_agent', $log->actor_type);
        $this->assertNull($log->actor_id);
        $this->assertSame((int) $this->tenant->id, $log->tenant_id);
        $this->assertSame('DEMO', $log->pack_id);
        $this->assertSame('1.0.0', $log->pack_version);
        $after = $log->after_json;
        $this->assertSame('mold.delay.alert', $after['rule_node'] ?? null);
        $this->assertSame('mold_delay_alert', $after['template_code'] ?? null);
        $this->assertSame(5, $after['recipient_count'] ?? null);
        $this->assertSame(['user', 'role', 'partner'], $after['recipient_types'] ?? null);
        $this->assertEquals(['entity' => 'demo_item', 'id' => 123], $after['object_ref'] ?? null);
        $this->assertSame('notify_agent', $after['agent_code'] ?? null);
        $this->assertSame(55, $after['agent_run_id'] ?? null);
        $this->assertSame('run-ref-55', $after['source_ref'] ?? null);
        $encoded = (string) json_encode($after, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('M-001', $encoded);
        $this->assertStringNotContainsString('123.45', $encoded);
        $this->assertStringNotContainsString('mold_no', $encoded);
    }

    public function test_notification_tool_requires_write_whitelist(): void
    {
        $fake = $this->fakeGateway();

        $blocked = $this->gateway->invoke('create_outbox_notification', [
            'rule_node' => 'mold.delay.alert',
            'template' => 'mold_delay_alert',
            'recipients' => [7],
        ], $this->context([
            'user' => $this->user,
            'writeTools' => [],
            'requestId' => 'req-notify-blocked',
        ]));
        $this->assertFalse($blocked['ok']);
        $this->assertSame('TOOL_NOT_ALLOWED', $blocked['error']['code']);
        $this->assertSame('Write tool [create_outbox_notification] is not allowed for this agent.', $blocked['error']['message']);
        $this->assertSame([], $blocked['error']['errors']);

        $blockedOther = $this->gateway->invoke('create_outbox_notification', [
            'rule_node' => 'mold.delay.alert',
            'template' => 'mold_delay_alert',
            'recipients' => [7],
        ], $this->context([
            'user' => $this->user,
            'writeTools' => ['update_ai_summary', 'update_ai_impact_summary'],
        ]));
        $this->assertFalse($blockedOther['ok']);
        $this->assertSame('TOOL_NOT_ALLOWED', $blockedOther['error']['code']);

        $this->assertCount(0, $fake->calls);
        $this->assertSame(0, OperationLog::query()->where('action', 'notification.outbox.create')->count());
        $log = OperationLog::query()
            ->where('action', 'tool.invoke')
            ->where('result', 'denied')
            ->where('reason', 'write_tool_not_allowed')
            ->where('request_id', 'req-notify-blocked')
            ->where('object_id', 'create_outbox_notification')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('ai_agent', $log->actor_type);
    }

    public function test_notification_argument_validation_rejects_without_notifying(): void
    {
        $fake = $this->fakeGateway();
        $valid = [
            'rule_node' => 'mold.delay.alert',
            'template' => 'mold_delay_alert',
            'recipients' => [7],
        ];
        $cases = [
            ['rule_node', array_diff_key($valid, ['rule_node' => true])],
            ['rule_node', array_merge($valid, ['rule_node' => 'bad rule!'])],
            ['rule_node', array_merge($valid, ['rule_node' => 123])],
            ['template', array_diff_key($valid, ['template' => true])],
            ['template', array_merge($valid, ['template' => 'bad template!'])],
            ['recipients', array_diff_key($valid, ['recipients' => true])],
            ['recipients', array_merge($valid, ['recipients' => []])],
            ['recipients', array_merge($valid, ['recipients' => [0]])],
            ['recipients', array_merge($valid, ['recipients' => ['seven']])],
            ['recipients', array_merge($valid, ['recipients' => [['type' => 'team', 'id' => 1]]])],
            ['recipients', array_merge($valid, ['recipients' => [['id' => 1]]])],
            ['recipients', array_merge($valid, ['recipients' => [['user_id' => 1, 'role_id' => 2]]])],
            ['recipients', array_merge($valid, ['recipients' => [['type' => 'user', 'id' => 0]]])],
            ['vars', array_merge($valid, ['vars' => ['a', 'b']])],
            ['vars', array_merge($valid, ['vars' => ['bad-key' => 'x']])],
            ['vars', array_merge($valid, ['vars' => ['nested' => ['a' => 1]]])],
            ['vars', array_merge($valid, ['vars' => ['text' => str_repeat('a', 501)]])],
            ['object_ref', array_merge($valid, ['object_ref' => 123])],
            ['object_ref', array_merge($valid, ['object_ref' => ['entity' => 'demo_item']])],
            ['object_ref', array_merge($valid, ['object_ref' => ['entity' => 'bad entity', 'id' => 1]])],
            ['object_ref', array_merge($valid, ['object_ref' => ['entity' => 'demo_item', 'id' => 0]])],
            ['object_ref', array_merge($valid, ['object_ref' => '   '])],
            ['arguments', array_merge($valid, ['extra' => true])],
            ['recipients', array_merge($valid, ['recipients' => array_fill(0, 51, 7)])],
        ];

        $context = $this->context([
            'user' => $this->user,
            'writeTools' => ['create_outbox_notification'],
        ]);
        foreach ($cases as $index => [$errorKey, $args]) {
            $result = $this->gateway->invoke('create_outbox_notification', $args, $context);
            $this->assertFalse($result['ok'], "Case #{$index} ({$errorKey}) was accepted.");
            $this->assertSame('INVALID_ARGUMENTS', $result['error']['code'], "Case #{$index} ({$errorKey})");
            $this->assertArrayHasKey($errorKey, $result['error']['errors'], "Case #{$index} ({$errorKey})");
        }

        $this->assertCount(0, $fake->calls);
        $this->assertSame(0, OperationLog::query()->where('action', 'notification.outbox.create')->count());
    }

    public function test_gateway_exception_returns_safe_error_and_audits(): void
    {
        $fake = $this->fakeGateway();
        $fake->throw = true;

        $result = $this->gateway->invoke('create_outbox_notification', [
            'rule_node' => 'mold.delay.alert',
            'template' => 'mold_delay_alert',
            'recipients' => [7],
            'vars' => ['mold_no' => 'M-SECRET-777'],
            'object_ref' => ['entity' => 'demo_item', 'id' => 123],
        ], $this->context([
            'user' => $this->user,
            'writeTools' => ['create_outbox_notification'],
            'requestId' => 'req-notify-fail',
        ]));

        $this->assertFalse($result['ok']);
        $this->assertSame('NOTIFICATION_FAILED', $result['error']['code']);
        $this->assertSame('Notification could not be queued.', $result['error']['message']);
        $this->assertSame([], $result['error']['errors']);
        $this->assertStringNotContainsString('smtp password leaked', (string) json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('M-SECRET-777', (string) json_encode($result, JSON_UNESCAPED_UNICODE));

        $this->assertCount(1, $fake->calls);
        $this->assertSame(0, OperationLog::query()->where('action', 'notification.outbox.create')->count());
        $log = OperationLog::query()
            ->where('action', 'tool.invoke')
            ->where('result', 'denied')
            ->where('reason', 'notification_failed')
            ->where('request_id', 'req-notify-fail')
            ->where('object_id', 'create_outbox_notification')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('ai_agent', $log->actor_type);
        $this->assertNull($log->actor_id);
        $encoded = (string) json_encode($log->after_json, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('smtp password leaked', $encoded);
        $this->assertStringNotContainsString('M-SECRET-777', $encoded);
    }

    private function fakeGateway(): object
    {
        $fake = new class implements NotificationGateway
        {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            /** @var array<string, mixed> */
            public array $result = ['status' => 'queued', 'notification_ids' => []];

            public bool $throw = false;

            public function notify(int $tenantId, string $ruleNode, array $recipients, array $vars = [], array $context = []): array
            {
                $this->calls[] = [
                    'tenant_id' => $tenantId,
                    'rule_node' => $ruleNode,
                    'recipients' => $recipients,
                    'vars' => $vars,
                    'context' => $context,
                ];
                if ($this->throw) {
                    throw new RuntimeException('smtp password leaked');
                }

                return $this->result;
            }
        };

        $this->app->instance(NotificationGateway::class, $fake);
        $this->app->forgetInstance(ToolGateway::class);
        $this->app->forgetInstance(ToolWriteHandler::class);
        $this->gateway = $this->app->make(ToolGateway::class);

        return $fake;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function context(array $overrides = []): ToolContext
    {
        $values = array_merge([
            'tenantId' => $this->tenant->id,
            'user' => null,
            'agentCode' => 'analyst',
            'readEntities' => ['demo_item'],
            'writeTools' => [],
            'agentRunId' => 77,
            'sourceRef' => null,
            'requestId' => 'tool-req-1',
        ], $overrides);

        return new ToolContext(
            tenantId: (int) $values['tenantId'],
            user: $values['user'] instanceof SysUser ? $values['user'] : null,
            agentCode: (string) $values['agentCode'],
            readEntities: is_array($values['readEntities']) ? array_values(array_map('strval', $values['readEntities'])) : [],
            writeTools: is_array($values['writeTools']) ? array_values(array_map('strval', $values['writeTools'])) : [],
            agentRunId: is_int($values['agentRunId']) ? $values['agentRunId'] : null,
            sourceRef: is_string($values['sourceRef']) ? $values['sourceRef'] : null,
            requestId: is_string($values['requestId']) ? $values['requestId'] : null,
        );
    }
}
