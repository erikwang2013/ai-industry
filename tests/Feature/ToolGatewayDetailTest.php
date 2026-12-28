<?php

namespace Tests\Feature;

use App\Domain\Agent\ToolContext;
use App\Domain\Agent\ToolGateway;
use App\Models\OperationLog;
use App\Models\SysUser;
use Tests\Support\AgentDashboardFixtures;
use Tests\Support\RbacFixtures;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/AgentDashboardFixtures.php';

class ToolGatewayDetailTest extends RecordServiceTestCase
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

    public function test_get_record_detail_relations_masking_and_errors(): void
    {
        $owner = $this->makeUser($this->tenant, ['username' => 'owner_user', 'name' => '张三']);
        $parentId = RecordTestKit::seedDemo($this->tenant, [
            'code' => 'PARENT-1',
            'title' => '父记录',
            'qty' => 1,
            'price' => '5.00',
            'status' => 'done',
        ]);
        $childId = RecordTestKit::seedDemo($this->tenant, [
            'code' => 'CHILD-1',
            'title' => '子记录',
            'qty' => 2,
            'price' => '20.00',
            'secret' => 'SEC-XYZ-123',
            'status' => 'draft',
            'owner_ref' => $owner->id,
            'parent_ref' => $parentId,
        ]);
        $context = $this->context([
            'user' => $this->user,
            'agentCode' => 'analyst',
            'readEntities' => ['demo_item'],
            'requestId' => 'req-detail-1',
        ]);

        $detail = $this->gateway->invoke('get_record_detail', ['entity' => 'demo_item', 'id' => $childId], $context);
        $this->assertTrue($detail['ok']);
        $this->assertSame('demo_item', $detail['data']['entity']);
        $this->assertSame($childId, $detail['data']['id']);
        $record = $detail['data']['record'];
        $this->assertSame('子记录', $record['title']);
        $this->assertSame($owner->id, $record['owner_ref']);
        $this->assertSame($parentId, $record['parent_ref']);
        $this->assertArrayNotHasKey('price', $record);
        $this->assertArrayNotHasKey('secret', $record);

        $relations = [];
        foreach ($detail['data']['relations'] as $relation) {
            $relations[$relation['field']] = $relation;
        }
        $this->assertSame(['field', 'ref', 'id', 'label'], array_keys($relations['owner_ref']));
        $this->assertSame('sys_user', $relations['owner_ref']['ref']);
        $this->assertSame($owner->id, $relations['owner_ref']['id']);
        $this->assertSame('张三', $relations['owner_ref']['label']);
        $this->assertStringNotContainsString('owner_user', $relations['owner_ref']['label']);
        $this->assertSame('demo_item', $relations['parent_ref']['ref']);
        $this->assertSame($parentId, $relations['parent_ref']['id']);
        $this->assertSame('父记录', $relations['parent_ref']['label']);

        $audit = OperationLog::query()
            ->where('action', 'read_sensitive')
            ->where('object_type', 'demo_item')
            ->where('request_id', 'req-detail-1')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('ai_agent', $audit->actor_type);
        $this->assertNull($audit->actor_id);
        $this->assertSame('detail', $audit->after_json['operation'] ?? null);
        $this->assertSame(['secret'], $audit->after_json['fields'] ?? null);
        $this->assertSame('get_record_detail', $audit->after_json['tool'] ?? null);
        $this->assertSame('77', $audit->after_json['source_ref'] ?? null);
        $this->assertStringNotContainsString('SEC-XYZ-123', (string) json_encode($audit->after_json));

        $missing = $this->gateway->invoke('get_record_detail', ['entity' => 'demo_item', 'id' => 999999], $context);
        $this->assertSame(false, $missing['ok']);
        $this->assertSame('NOT_FOUND', $missing['error']['code']);
        $notFoundDenied = OperationLog::query()
            ->where('action', 'tool.invoke')
            ->where('result', 'denied')
            ->where('object_id', 'get_record_detail')
            ->where('reason', 'NOT_FOUND')
            ->first();
        $this->assertNotNull($notFoundDenied);
        $this->assertSame('get_record_detail', $notFoundDenied->after_json['tool'] ?? null);

        $badId = $this->gateway->invoke('get_record_detail', ['entity' => 'demo_item', 'id' => 0], $context);
        $this->assertError($badId, 'INVALID_ARGUMENTS', 'id');

        $badArg = $this->gateway->invoke('get_record_detail', [
            'entity' => 'demo_item',
            'id' => $childId,
            'raw' => true,
        ], $context);
        $this->assertError($badArg, 'INVALID_ARGUMENTS', 'arguments');

        $notAllowed = $this->gateway->invoke('get_record_detail', [
            'entity' => 'demo_item',
            'id' => $childId,
        ], $this->context(['user' => $this->user, 'readEntities' => ['mold_project']]));
        $this->assertSame('TOOL_NOT_ALLOWED', $notAllowed['error']['code']);

        // Other tenant cannot read this record; mismatched user tenant is rejected outright.
        $tenant2 = $this->createSecondTenant();
        $tenant2User = RecordTestKit::createEntityAdmin($tenant2);
        $crossTenant = $this->gateway->invoke('get_record_detail', [
            'entity' => 'demo_item',
            'id' => $childId,
        ], $this->context(['tenantId' => $tenant2->id, 'user' => $tenant2User]));
        $this->assertSame(false, $crossTenant['ok']);
        $this->assertSame('NOT_FOUND', $crossTenant['error']['code']);

        $mismatch = $this->gateway->invoke('get_record_detail', [
            'entity' => 'demo_item',
            'id' => $childId,
        ], $this->context(['tenantId' => $this->tenant->id, 'user' => $tenant2User]));
        $this->assertSame(false, $mismatch['ok']);
        $this->assertSame('CROSS_TENANT', $mismatch['error']['code']);
        $crossLog = OperationLog::query()
            ->where('action', 'tool.invoke')
            ->where('result', 'denied')
            ->where('reason', 'cross_tenant')
            ->first();
        $this->assertNotNull($crossLog);
        $this->assertSame($tenant2User->id, $crossLog->after_json['user_id'] ?? null);
    }

    public function test_list_dictionaries_and_work_calendar_tools(): void
    {
        $context = $this->context();

        $dict = $this->gateway->invoke('list_dictionaries', ['dict_code' => 'DEMO.status'], $context);
        $this->assertTrue($dict['ok']);
        $this->assertSame('DEMO.status', $dict['data']['dict_code']);
        $this->assertSame(['draft', 'paused', 'done'], array_column($dict['data']['items'], 'item_code'));
        $this->assertSame(['item_code', 'item_label', 'sort', 'status'], array_keys($dict['data']['items'][0]));
        $this->assertSame(10, $dict['data']['items'][0]['sort']);
        $this->assertSame('enabled', $dict['data']['items'][0]['status']);

        $all = $this->gateway->invoke('list_dictionaries', [
            'dict_code' => 'DEMO.status',
            'include_disabled' => true,
        ], $context);
        $this->assertTrue($all['ok']);
        $this->assertSame(['draft', 'paused', 'done', 'legacy'], array_column($all['data']['items'], 'item_code'));
        $this->assertSame('disabled', $all['data']['items'][3]['status']);

        $unknown = $this->gateway->invoke('list_dictionaries', ['dict_code' => 'NOPE.x'], $context);
        $this->assertTrue($unknown['ok']);
        $this->assertSame([], $unknown['data']['items']);

        $badDict = $this->gateway->invoke('list_dictionaries', ['dict_code' => 'bad code!'], $context);
        $this->assertError($badDict, 'INVALID_ARGUMENTS', 'dict_code');

        $calendar = $this->gateway->invoke('get_work_calendar', [
            'from' => '2026-01-05',
            'to' => '2026-01-11',
        ], $context);
        $this->assertTrue($calendar['ok']);
        $this->assertSame('2026-01-05', $calendar['data']['from']);
        $this->assertSame('2026-01-11', $calendar['data']['to']);
        $this->assertNull($calendar['data']['dept_id']);
        $this->assertNull($calendar['data']['equipment_id']);
        $this->assertSame(5, $calendar['data']['workdays']);
        $this->assertSame(40.0, $calendar['data']['available_hours']);

        $weekend = $this->gateway->invoke('get_work_calendar', [
            'from' => '2026-01-10',
            'to' => '2026-01-11',
            'dept_id' => 12,
        ], $context);
        $this->assertTrue($weekend['ok']);
        $this->assertSame(0, $weekend['data']['workdays']);
        $this->assertSame(0.0, $weekend['data']['available_hours']);
        $this->assertSame(12, $weekend['data']['dept_id']);

        $reversed = $this->gateway->invoke('get_work_calendar', ['from' => '2026-01-11', 'to' => '2026-01-05'], $context);
        $this->assertError($reversed, 'INVALID_ARGUMENTS', 'to');

        $badDate = $this->gateway->invoke('get_work_calendar', ['from' => '2026-02-30', 'to' => '2026-03-01'], $context);
        $this->assertError($badDate, 'INVALID_ARGUMENTS', 'from');

        $tooLong = $this->gateway->invoke('get_work_calendar', ['from' => '2026-01-01', 'to' => '2027-01-02'], $context);
        $this->assertError($tooLong, 'INVALID_ARGUMENTS', 'to');

        $badDept = $this->gateway->invoke('get_work_calendar', [
            'from' => '2026-01-05',
            'to' => '2026-01-05',
            'dept_id' => 0,
        ], $context);
        $this->assertError($badDept, 'INVALID_ARGUMENTS', 'dept_id');
    }

    public function test_sensitive_field_read_audit_has_provenance_and_no_values(): void
    {
        RecordTestKit::seedDemo($this->tenant, [
            'code' => 'SENS-1',
            'title' => '敏感',
            'qty' => 1,
            'price' => '9.00',
            'secret' => 'TOP-SECRET-999',
            'status' => 'draft',
        ]);
        $context = $this->context([
            'user' => $this->user,
            'agentCode' => 'analyst',
            'readEntities' => ['demo_item'],
            'agentRunId' => 42,
            'sourceRef' => null,
            'requestId' => 'req-tool-9',
        ]);

        $result = $this->gateway->invoke('read_entity', [
            'entity' => 'demo_item',
            'fields' => ['id', 'secret'],
        ], $context);
        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['data']['total']);
        $this->assertArrayNotHasKey('secret', $result['data']['items'][0]);

        $log = OperationLog::query()
            ->where('action', 'read_sensitive')
            ->where('object_type', 'demo_item')
            ->where('request_id', 'req-tool-9')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('ai_agent', $log->actor_type);
        $this->assertNull($log->actor_id);
        $this->assertSame('DEMO', $log->pack_id);
        $this->assertSame('1.0.0', $log->pack_version);
        $after = $log->after_json;
        $this->assertSame('records', $after['operation'] ?? null);
        $this->assertSame(['secret'], $after['fields'] ?? null);
        $this->assertSame('read_entity', $after['tool'] ?? null);
        $this->assertSame('42', $after['source_ref'] ?? null);
        $this->assertStringNotContainsString('TOP-SECRET-999', (string) json_encode($after));
    }

    public function test_structured_errors_for_unknown_tool_invalid_context_and_cross_tenant(): void
    {
        $unknown = $this->gateway->invoke('drop_database', ['secret' => 'TOP-SECRET-VALUE'], $this->context());
        $this->assertSame([
            'ok' => false,
            'tool' => 'drop_database',
            'error' => [
                'code' => 'TOOL_NOT_FOUND',
                'message' => 'Tool [drop_database] is not available.',
                'errors' => [],
            ],
        ], $unknown);
        $log = OperationLog::query()
            ->where('action', 'tool.invoke')
            ->where('result', 'denied')
            ->where('reason', 'unknown_tool')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('drop_database', $log->object_id);
        $this->assertStringNotContainsString('TOP-SECRET-VALUE', (string) json_encode($log->after_json));

        $unsafe = $this->gateway->invoke('bad tool!', [], $this->context());
        $this->assertFalse($unsafe['ok']);
        $this->assertSame('unknown', $unsafe['tool']);
        $this->assertSame('TOOL_NOT_FOUND', $unsafe['error']['code']);
        $this->assertSame('Tool [unknown] is not available.', $unsafe['error']['message']);

        $invalidContext = $this->gateway->invoke('list_dictionaries', ['dict_code' => 'DEMO.status'], $this->context([
            'tenantId' => 0,
        ]));
        $this->assertFalse($invalidContext['ok']);
        $this->assertSame('INVALID_CONTEXT', $invalidContext['error']['code']);

        $tenant2 = $this->createSecondTenant();
        $tenant2User = $this->makeUser($tenant2);
        $cross = $this->gateway->invoke('list_dictionaries', ['dict_code' => 'DEMO.status'], $this->context([
            'user' => $tenant2User,
        ]));
        $this->assertFalse($cross['ok']);
        $this->assertSame('CROSS_TENANT', $cross['error']['code']);
        $this->assertSame('Tenant access denied.', $cross['error']['message']);
        $log = OperationLog::query()
            ->where('action', 'tool.invoke')
            ->where('result', 'denied')
            ->where('reason', 'cross_tenant')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('ai_agent', $log->actor_type);
        $this->assertNull($log->actor_id);
        $this->assertSame($tenant2User->id, $log->after_json['user_id'] ?? null);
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
