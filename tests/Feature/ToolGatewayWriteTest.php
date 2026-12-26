<?php

namespace Tests\Feature;

use App\Domain\Agent\ToolContext;
use App\Domain\Agent\ToolGateway;
use App\Models\OperationLog;
use App\Models\SysUser;
use Illuminate\Support\Facades\DB;
use Tests\Support\AgentDashboardFixtures;
use Tests\Support\RbacFixtures;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/AgentDashboardFixtures.php';

class ToolGatewayWriteTest extends RecordServiceTestCase
{
    use AgentDashboardFixtures;
    use RbacFixtures;

    private ToolGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureDemoManifest();
        $this->addAgentColumns($this->tenant->id);
        $this->gateway = $this->app->make(ToolGateway::class);
    }

    public function test_ai_summary_update_success_audit_and_human_fields_untouched(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, [
            'title' => '原始标题',
            'qty' => 2,
            'price' => '12.50',
            'status' => 'draft',
        ]);
        $context = $this->context([
            'user' => null,
            'agentCode' => 'summary_agent',
            'writeTools' => ['update_ai_summary', 'update_ai_impact_summary'],
            'agentRunId' => 88,
            'requestId' => 'req-write-1',
        ]);

        $result = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'demo_item',
            'id' => $id,
            'summary' => '  AI摘要内容  ',
        ], $context);

        $this->assertTrue($result['ok'], (string) json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('demo_item', $result['data']['entity']);
        $this->assertSame($id, $result['data']['id']);
        $this->assertSame('ai_summary', $result['data']['field']);
        $this->assertSame('AI摘要内容', $result['data']['summary']);
        $this->assertSame(2, $result['data']['version']);

        $row = $this->row($id);
        $this->assertSame('AI摘要内容', $row->ai_summary);
        $this->assertNull($row->ai_impact_summary);
        $this->assertNull($row->ai_note);
        $this->assertSame(2, (int) $row->version);
        $this->assertSame('原始标题', $row->title);
        $this->assertSame('draft', $row->status);
        $this->assertSame(2, (int) $row->qty);
        $this->assertSame('12.50', $row->price);

        $audit = OperationLog::query()
            ->where('action', 'record.update')
            ->where('object_type', 'demo_item')
            ->where('object_id', (string) $id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('ai_agent', $audit->actor_type);
        $this->assertNull($audit->actor_id);
        $this->assertSame('req-write-1', $audit->request_id);
        $this->assertSame('DEMO', $audit->pack_id);
        $this->assertSame('1.0.0', $audit->pack_version);
        $this->assertSame((int) $this->tenant->id, $audit->tenant_id);
        $after = $audit->after_json;
        $this->assertSame('AI摘要内容', $after['ai_summary'] ?? null);
        $this->assertSame(2, $after['version'] ?? null);
        $this->assertSame('88', $after['source_ref'] ?? null);
        $this->assertSame('原始标题', $after['title'] ?? null);
        $this->assertSame('draft', $after['status'] ?? null);
        $this->assertSame(2, $after['qty'] ?? null);
        $before = $audit->before_json;
        $this->assertNull($before['ai_summary'] ?? null);
        $this->assertSame(1, $before['version'] ?? null);
        $this->assertArrayNotHasKey('source_ref', $before);
    }

    public function test_impact_summary_and_schema_declared_ai_field_with_explicit_source_ref(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, ['title' => '一条记录', 'status' => 'draft']);
        $writeTools = ['update_ai_summary', 'update_ai_impact_summary'];

        $first = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'demo_item',
            'id' => $id,
            'summary' => '第一段摘要',
        ], $this->context([
            'user' => $this->user,
            'writeTools' => $writeTools,
            'agentRunId' => 10,
            'requestId' => 'req-write-a',
        ]));
        $this->assertTrue($first['ok']);
        $this->assertSame(2, $first['data']['version']);

        $second = $this->gateway->invoke('update_ai_impact_summary', [
            'entity' => 'demo_item',
            'id' => $id,
            'summary' => '影响说明',
            'field' => 'ai_note',
        ], $this->context([
            'user' => $this->user,
            'writeTools' => $writeTools,
            'agentRunId' => 99,
            'sourceRef' => 'custom-run-ref',
            'requestId' => 'req-write-b',
        ]));
        $this->assertTrue($second['ok']);
        $this->assertSame('ai_note', $second['data']['field']);
        $this->assertSame('影响说明', $second['data']['summary']);
        $this->assertSame(3, $second['data']['version']);

        $row = $this->row($id);
        $this->assertSame('第一段摘要', $row->ai_summary);
        $this->assertNull($row->ai_impact_summary);
        $this->assertSame('影响说明', $row->ai_note);
        $this->assertSame(3, (int) $row->version);

        $audit = OperationLog::query()
            ->where('action', 'record.update')
            ->where('object_id', (string) $id)
            ->where('request_id', 'req-write-b')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('ai_agent', $audit->actor_type);
        $this->assertNull($audit->actor_id);
        $this->assertSame('custom-run-ref', $audit->after_json['source_ref'] ?? null);
        $this->assertSame('影响说明', $audit->after_json['ai_note'] ?? null);
        $this->assertSame('第一段摘要', $audit->after_json['ai_summary'] ?? null);
        $this->assertSame(3, $audit->after_json['version'] ?? null);

        $impact = $this->gateway->invoke('update_ai_impact_summary', [
            'entity' => 'demo_item',
            'id' => $id,
            'summary' => '默认影响字段',
        ], $this->context([
            'user' => $this->user,
            'writeTools' => $writeTools,
            'requestId' => 'req-write-c',
        ]));
        $this->assertTrue($impact['ok']);
        $this->assertSame('ai_impact_summary', $impact['data']['field']);
        $this->assertSame('默认影响字段', $this->row($id)->ai_impact_summary);
    }

    public function test_ai_field_restrictions_reject_human_status_version_and_unknown_fields(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, ['title' => '原始标题', 'status' => 'draft', 'qty' => 2]);
        $context = $this->context([
            'user' => $this->user,
            'writeTools' => ['update_ai_summary', 'update_ai_impact_summary'],
            'requestId' => 'req-field-guard',
        ]);

        $forbidden = ['title', 'note', 'status', 'version', 'qty', 'id', 'record_status', 'ai_status', 'ghost_field'];
        foreach ($forbidden as $field) {
            $result = $this->gateway->invoke('update_ai_summary', [
                'entity' => 'demo_item',
                'id' => $id,
                'summary' => '恶意写入',
                'field' => $field,
            ], $context);
            $this->assertFalse($result['ok'], "Field [{$field}] was accepted.");
            $this->assertSame('FIELD_NOT_ALLOWED', $result['error']['code'], "Field [{$field}]");
            $this->assertSame([], $result['error']['errors'], "Field [{$field}]");
        }

        $badIdentifier = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'demo_item',
            'id' => $id,
            'summary' => '恶意写入',
            'field' => 'AI_SUMMARY',
        ], $context);
        $this->assertError($badIdentifier, 'INVALID_ARGUMENTS', 'field');

        $row = $this->row($id);
        $this->assertSame(1, (int) $row->version);
        $this->assertNull($row->ai_summary);
        $this->assertNull($row->ai_status);
        $this->assertSame('原始标题', $row->title);
        $this->assertSame('draft', $row->status);
        $this->assertSame(0, OperationLog::query()->where('action', 'record.update')->count());

        $denied = OperationLog::query()
            ->where('action', 'tool.invoke')
            ->where('result', 'denied')
            ->where('reason', 'field_not_allowed')
            ->where('request_id', 'req-field-guard')
            ->where('object_id', 'update_ai_summary')
            ->get();
        $this->assertCount(count($forbidden), $denied);
        $loggedFields = $denied->map(fn (OperationLog $log): ?string => $log->after_json['field'] ?? null)->all();
        $this->assertContains('title', $loggedFields);
        $this->assertContains('status', $loggedFields);
    }

    public function test_write_tool_whitelist_blocks_and_audits_without_writing(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, ['title' => '未改动', 'status' => 'draft']);
        $args = ['entity' => 'demo_item', 'id' => $id, 'summary' => '不应写入'];

        $blocked = $this->gateway->invoke('update_ai_summary', $args, $this->context([
            'user' => $this->user,
            'writeTools' => [],
            'requestId' => 'req-blocked-1',
        ]));
        $this->assertFalse($blocked['ok']);
        $this->assertSame('TOOL_NOT_ALLOWED', $blocked['error']['code']);
        $this->assertSame('Write tool [update_ai_summary] is not allowed for this agent.', $blocked['error']['message']);
        $this->assertSame([], $blocked['error']['errors']);

        $blockedOther = $this->gateway->invoke('update_ai_summary', $args, $this->context([
            'user' => $this->user,
            'writeTools' => ['create_outbox_notification', 'update_ai_impact_summary'],
            'requestId' => 'req-blocked-2',
        ]));
        $this->assertFalse($blockedOther['ok']);
        $this->assertSame('TOOL_NOT_ALLOWED', $blockedOther['error']['code']);

        // Whitelist is checked before argument validation.
        $blockedArgs = $this->gateway->invoke('update_ai_summary', [], $this->context([
            'user' => $this->user,
            'writeTools' => [],
        ]));
        $this->assertFalse($blockedArgs['ok']);
        $this->assertSame('TOOL_NOT_ALLOWED', $blockedArgs['error']['code']);

        $row = $this->row($id);
        $this->assertNull($row->ai_summary);
        $this->assertSame(1, (int) $row->version);
        $this->assertSame(0, OperationLog::query()->where('action', 'record.update')->count());

        $log = OperationLog::query()
            ->where('action', 'tool.invoke')
            ->where('result', 'denied')
            ->where('reason', 'write_tool_not_allowed')
            ->where('request_id', 'req-blocked-1')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('ai_agent', $log->actor_type);
        $this->assertSame('update_ai_summary', $log->object_id);
        $this->assertStringNotContainsString('不应写入', (string) json_encode($log->after_json));
    }

    public function test_invalid_arguments_not_found_and_entity_errors(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, ['title' => '参数校验', 'status' => 'draft']);
        $context = $this->context([
            'user' => $this->user,
            'writeTools' => ['update_ai_summary'],
        ]);

        $missingSummary = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'demo_item',
            'id' => $id,
        ], $context);
        $this->assertError($missingSummary, 'INVALID_ARGUMENTS', 'summary');

        $nonString = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'demo_item',
            'id' => $id,
            'summary' => 123,
        ], $context);
        $this->assertError($nonString, 'INVALID_ARGUMENTS', 'summary');

        $blank = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'demo_item',
            'id' => $id,
            'summary' => '   ',
        ], $context);
        $this->assertError($blank, 'INVALID_ARGUMENTS', 'summary');

        $tooLong = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'demo_item',
            'id' => $id,
            'summary' => str_repeat('a', 4001),
        ], $context);
        $this->assertError($tooLong, 'INVALID_ARGUMENTS', 'summary');

        $badId = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'demo_item',
            'id' => 0,
            'summary' => 'x',
        ], $context);
        $this->assertError($badId, 'INVALID_ARGUMENTS', 'id');

        $stringId = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'demo_item',
            'id' => '1',
            'summary' => 'x',
        ], $context);
        $this->assertError($stringId, 'INVALID_ARGUMENTS', 'id');

        $extra = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'demo_item',
            'id' => $id,
            'summary' => 'x',
            'status' => 'done',
        ], $context);
        $this->assertError($extra, 'INVALID_ARGUMENTS', 'arguments');

        $badEntity = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'demo_item; drop',
            'id' => $id,
            'summary' => 'x',
        ], $context);
        $this->assertError($badEntity, 'INVALID_ARGUMENTS', 'entity');

        $ghostEntity = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'ghost',
            'id' => $id,
            'summary' => 'x',
        ], $context);
        $this->assertFalse($ghostEntity['ok']);
        $this->assertSame('ENTITY_NOT_FOUND', $ghostEntity['error']['code']);

        $missingRecord = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'demo_item',
            'id' => 999999,
            'summary' => 'x',
        ], $context);
        $this->assertFalse($missingRecord['ok']);
        $this->assertSame('NOT_FOUND', $missingRecord['error']['code']);

        $row = $this->row($id);
        $this->assertNull($row->ai_summary);
        $this->assertSame(1, (int) $row->version);
        $this->assertSame(0, OperationLog::query()->where('action', 'record.update')->count());
    }

    public function test_data_scope_restriction_for_ai_update(): void
    {
        $selfUser = $this->makeUserWithRole($this->tenant, 'domain_admin', [
            'role_code' => 'RSELF',
            'data_scope' => ['type' => 'self'],
            'permissions' => ['entities' => ['demo_item' => ['*']]],
        ])[0];
        $other = RecordTestKit::createUser($this->tenant);
        $otherId = RecordTestKit::seedDemo($this->tenant, [
            'title' => '别人的',
            'status' => 'draft',
            'created_by' => $other->id,
        ]);
        $ownId = RecordTestKit::seedDemo($this->tenant, [
            'title' => '自己的',
            'status' => 'draft',
            'created_by' => $selfUser->id,
        ]);
        $context = $this->context([
            'user' => $selfUser,
            'agentCode' => 'scoped_agent',
            'writeTools' => ['update_ai_summary'],
            'requestId' => 'req-scope-1',
        ]);

        $denied = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'demo_item',
            'id' => $otherId,
            'summary' => '越权写入',
        ], $context);
        $this->assertFalse($denied['ok']);
        $this->assertSame('FORBIDDEN', $denied['error']['code']);
        $this->assertSame('Record is outside your data scope.', $denied['error']['message']);
        $this->assertNull($this->row($otherId)->ai_summary);

        $scopeLog = OperationLog::query()
            ->where('action', 'tool.invoke')
            ->where('result', 'denied')
            ->where('reason', 'data_scope_denied')
            ->where('request_id', 'req-scope-1')
            ->first();
        $this->assertNotNull($scopeLog);
        $this->assertSame('ai_agent', $scopeLog->actor_type);
        $this->assertSame($otherId, $scopeLog->after_json['id'] ?? null);

        $allowed = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'demo_item',
            'id' => $ownId,
            'summary' => '允许写入',
        ], $context);
        $this->assertTrue($allowed['ok']);
        $this->assertSame('允许写入', $this->row($ownId)->ai_summary);
        $this->assertSame(2, (int) $this->row($ownId)->version);
        $this->assertNull($this->row($otherId)->ai_summary);

        $audit = OperationLog::query()
            ->where('action', 'record.update')
            ->where('object_id', (string) $ownId)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('ai_agent', $audit->actor_type);
        $this->assertNull($audit->actor_id);
    }

    public function test_cross_tenant_context_and_other_tenant_record_rejected(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, ['title' => '租户一', 'status' => 'draft']);
        $tenant2 = $this->createSecondTenant();
        $this->addAgentColumns($tenant2->id);
        $tenant2User = $this->makeUser($tenant2);

        $cross = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'demo_item',
            'id' => $id,
            'summary' => '跨租户',
        ], $this->context([
            'tenantId' => $this->tenant->id,
            'user' => $tenant2User,
            'writeTools' => ['update_ai_summary'],
        ]));
        $this->assertFalse($cross['ok']);
        $this->assertSame('CROSS_TENANT', $cross['error']['code']);

        $otherTenant = $this->gateway->invoke('update_ai_summary', [
            'entity' => 'demo_item',
            'id' => $id,
            'summary' => '跨租户',
        ], $this->context([
            'tenantId' => $tenant2->id,
            'user' => $tenant2User,
            'writeTools' => ['update_ai_summary'],
        ]));
        $this->assertFalse($otherTenant['ok']);
        $this->assertSame('NOT_FOUND', $otherTenant['error']['code']);

        $row = $this->row($id);
        $this->assertNull($row->ai_summary);
        $this->assertSame(1, (int) $row->version);
        $this->assertSame(0, OperationLog::query()->where('action', 'record.update')->count());
    }

    private function row(int $id): object
    {
        $row = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $id)->first();
        $this->assertNotNull($row);

        return $row;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function assertError(array $result, string $code, string $errorKey): void
    {
        $this->assertFalse($result['ok']);
        $this->assertSame($code, $result['error']['code']);
        $this->assertIsArray($result['error']['errors']);
        $this->assertArrayHasKey($errorKey, $result['error']['errors']);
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
