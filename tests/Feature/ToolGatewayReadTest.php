<?php

namespace Tests\Feature;

use App\Domain\Agent\ToolContext;
use App\Domain\Agent\ToolGateway;
use App\Domain\Agent\ToolRegistry;
use App\Models\OperationLog;
use App\Models\SysUser;
use Tests\Support\AgentDashboardFixtures;
use Tests\Support\RbacFixtures;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/AgentDashboardFixtures.php';

class ToolGatewayReadTest extends RecordServiceTestCase
{
    use AgentDashboardFixtures;
    use RbacFixtures;

    private ToolGateway $gateway;

    private ToolRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureDemoManifest();
        $this->addAgentColumns($this->tenant->id);
        $this->gateway = $this->app->make(ToolGateway::class);
        $this->registry = $this->app->make(ToolRegistry::class);
    }

    public function test_registry_definitions_are_filtered_by_context_whitelists(): void
    {
        $all = $this->registry->all();
        $this->assertSame([
            'read_entity', 'query_aggregate', 'search_records', 'get_record_detail',
            'list_dictionaries', 'get_work_calendar',
            'update_ai_summary', 'update_ai_impact_summary', 'create_outbox_notification',
        ], array_column($all, 'name'));
        foreach ($all as $definition) {
            $this->assertSame('object', $definition['input_schema']['type']);
            $this->assertFalse($definition['input_schema']['additionalProperties']);
            $this->assertIsArray($definition['input_schema']['required']);
            $this->assertContains($definition['type'], ['read', 'write']);
        }
        $this->assertTrue($this->registry->isKnown('read_entity'));
        $this->assertTrue($this->registry->isReadTool('query_aggregate'));
        $this->assertTrue($this->registry->isWriteTool('update_ai_summary'));
        $this->assertFalse($this->registry->isKnown('drop_table'));

        $empty = $this->context(['readEntities' => [], 'writeTools' => []]);
        $this->assertSame(
            ['list_dictionaries', 'get_work_calendar'],
            array_column($this->registry->definitionsFor($empty), 'name'),
        );
        $this->assertFalse($empty->canReadEntity('demo_item'));
        $this->assertFalse($empty->canUseWriteTool('update_ai_summary'));

        $scoped = $this->context([
            'readEntities' => ['demo_item'],
            'writeTools' => ['update_ai_summary', 'read_entity'],
        ]);
        $this->assertSame([
            'read_entity', 'query_aggregate', 'search_records', 'get_record_detail',
            'list_dictionaries', 'get_work_calendar', 'update_ai_summary',
        ], array_column($this->registry->definitionsFor($scoped), 'name'));
        $this->assertTrue($scoped->canReadEntity('demo_item'));
        $this->assertFalse($scoped->canReadEntity('mold_project'));
        $this->assertTrue($scoped->canUseWriteTool('update_ai_summary'));
        $this->assertFalse($scoped->canUseWriteTool('update_ai_impact_summary'));
        $this->assertFalse($scoped->canUseWriteTool('read_entity'));
        $this->assertTrue($scoped->effectiveSourceRef() === '77');
    }

    public function test_read_entity_filters_masks_limits_and_whitelist_rejections(): void
    {
        $this->seedDataset();
        $context = $this->context(['user' => $this->user, 'readEntities' => ['demo_item']]);

        $ok = $this->gateway->invoke('read_entity', [
            'entity' => 'demo_item',
            'fields' => ['id', 'title', 'price', 'secret', 'status'],
            'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'draft']],
            'order' => [['id', 'asc']],
            'limit' => 10,
        ], $context);
        $this->assertTrue($ok['ok']);
        $this->assertSame('read_entity', $ok['tool']);
        $this->assertSame('demo_item', $ok['data']['entity']);
        $this->assertSame(10, $ok['data']['limit']);
        $this->assertCount(2, $ok['data']['items']);
        $this->assertSame(2, $ok['data']['total']);
        $this->assertSame('测试A', $ok['data']['items'][0]['title']);
        $this->assertArrayHasKey('title', $ok['data']['items'][0]);
        $this->assertArrayNotHasKey('price', $ok['data']['items'][0]);
        $this->assertArrayNotHasKey('secret', $ok['data']['items'][0]);

        $tooMany = $this->gateway->invoke('read_entity', [
            'entity' => 'demo_item',
            'limit' => 201,
        ], $context);
        $this->assertError($tooMany, 'INVALID_ARGUMENTS', 'limit');

        $unknownArg = $this->gateway->invoke('read_entity', [
            'entity' => 'demo_item',
            'sql' => 'select * from users',
        ], $context);
        $this->assertError($unknownArg, 'INVALID_ARGUMENTS', 'arguments');

        $deniedLog = OperationLog::query()
            ->where('action', 'tool.invoke')
            ->where('result', 'denied')
            ->where('object_id', 'read_entity')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($deniedLog);
        $this->assertSame('INVALID_ARGUMENTS', $deniedLog->reason);

        $notAllowed = $this->gateway->invoke('read_entity', [
            'entity' => 'demo_item',
        ], $this->context(['user' => $this->user, 'readEntities' => ['mold_project']]));
        $this->assertSame(false, $notAllowed['ok']);
        $this->assertSame('TOOL_NOT_ALLOWED', $notAllowed['error']['code']);
        $this->assertSame([], $notAllowed['error']['errors']);
        $entityDenied = OperationLog::query()
            ->where('action', 'tool.invoke')
            ->where('result', 'denied')
            ->where('object_id', 'read_entity')
            ->where('reason', 'entity_not_allowed')
            ->first();
        $this->assertNotNull($entityDenied);
        $this->assertSame('ai_agent', $entityDenied->actor_type);
        $this->assertNull($entityDenied->actor_id);
        $this->assertSame('analyst', $entityDenied->after_json['agent_code'] ?? null);

        $badIdentifier = $this->gateway->invoke('read_entity', [
            'entity' => 'demo_item; drop table x',
        ], $context);
        $this->assertError($badIdentifier, 'INVALID_ARGUMENTS', 'entity');

        $badFilter = $this->gateway->invoke('read_entity', [
            'entity' => 'demo_item',
            'filters' => [['field' => 'status', 'op' => 'raw', 'value' => 'x']],
        ], $context);
        $this->assertError($badFilter, 'INVALID_ARGUMENTS', 'query.filters[0].op');
    }

    public function test_query_aggregate_success_dates_and_validation(): void
    {
        $this->seedDataset();
        $context = $this->context(['user' => $this->user, 'readEntities' => ['demo_item']]);

        $result = $this->gateway->invoke('query_aggregate', [
            'entity' => 'demo_item',
            'group_by' => ['status'],
            'aggregates' => [
                ['fn' => 'count', 'as' => 'cnt'],
                ['fn' => 'sum', 'field' => 'qty', 'as' => 'qty_sum'],
            ],
            'filters' => [['field' => 'status', 'op' => 'in', 'value' => ['draft', 'done']]],
            'order_by' => [['status', 'asc']],
            'limit' => 10,
        ], $context);
        $this->assertTrue($result['ok']);
        $this->assertSame('demo_item', $result['data']['entity']);
        $this->assertSame(2, $result['data']['total']);
        $this->assertSame(['status'], $result['data']['group_by']);
        $this->assertSame(10, $result['data']['limit']);
        $rows = [];
        foreach ($result['data']['rows'] as $row) {
            $rows[$row['status']] = $row;
        }
        $this->assertSame(2, $rows['done']['cnt']);
        $this->assertSame(12, $rows['done']['qty_sum']);
        $this->assertSame(2, $rows['draft']['cnt']);
        $this->assertSame(5, $rows['draft']['qty_sum']);

        $ranged = $this->gateway->invoke('query_aggregate', [
            'entity' => 'demo_item',
            'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
            'time_field' => 'created_at',
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
        ], $context);
        $this->assertTrue($ranged['ok']);
        $this->assertSame(2, $ranged['data']['rows'][0]['cnt']);

        $badOp = $this->gateway->invoke('query_aggregate', [
            'entity' => 'demo_item',
            'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
            'filters' => [['field' => 'status', 'op' => 'raw', 'value' => 'x']],
        ], $context);
        $this->assertError($badOp, 'INVALID_ARGUMENTS', 'query.filters[0].op');

        $limit = $this->gateway->invoke('query_aggregate', [
            'entity' => 'demo_item',
            'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
            'limit' => 1001,
        ], $context);
        $this->assertError($limit, 'INVALID_ARGUMENTS', 'query.limit');

        $badEntity = $this->gateway->invoke('query_aggregate', [
            'entity' => 'demo_item; drop',
            'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
        ], $context);
        $this->assertError($badEntity, 'INVALID_ARGUMENTS', 'entity');

        $ghost = $this->gateway->invoke('query_aggregate', [
            'entity' => 'ghost',
            'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
        ], $this->context(['readEntities' => ['ghost']]));
        $this->assertError($ghost, 'INVALID_ARGUMENTS', 'entity');

        $notAllowed = $this->gateway->invoke('query_aggregate', [
            'entity' => 'mold_project',
            'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
        ], $context);
        $this->assertSame(false, $notAllowed['ok']);
        $this->assertSame('TOOL_NOT_ALLOWED', $notAllowed['error']['code']);
    }

    public function test_search_records_main_object_search_limits_and_unavailable(): void
    {
        $this->seedDataset();
        $context = $this->context(['user' => $this->user, 'readEntities' => ['demo_item', 'mold_project']]);

        $byCode = $this->gateway->invoke('search_records', ['q' => 'draft'], $context);
        $this->assertTrue($byCode['ok']);
        $this->assertSame('demo_item', $byCode['data']['entity']);
        $this->assertCount(2, $byCode['data']['items']);
        $this->assertSame(20, $byCode['data']['limit']);

        $byTitle = $this->gateway->invoke('search_records', ['q' => '测试C'], $context);
        $this->assertTrue($byTitle['ok']);
        $this->assertCount(1, $byTitle['data']['items']);
        $this->assertSame('done', $byTitle['data']['items'][0]['status']);

        $literal = $this->gateway->invoke('search_records', ['q' => "' OR 1=1 --"], $context);
        $this->assertTrue($literal['ok']);
        $this->assertSame([], $literal['data']['items']);

        $limitOne = $this->gateway->invoke('search_records', ['q' => '测试', 'limit' => 1], $context);
        $this->assertTrue($limitOne['ok']);
        $this->assertSame(1, $limitOne['data']['limit']);
        $this->assertCount(1, $limitOne['data']['items']);

        $tooMany = $this->gateway->invoke('search_records', ['q' => 'x', 'limit' => 51], $context);
        $this->assertError($tooMany, 'INVALID_ARGUMENTS', 'limit');

        $missingQ = $this->gateway->invoke('search_records', [], $context);
        $this->assertError($missingQ, 'INVALID_ARGUMENTS', 'q');

        $mismatch = $this->gateway->invoke('search_records', ['q' => 'x', 'entity' => 'mold_project'], $context);
        $this->assertError($mismatch, 'INVALID_ARGUMENTS', 'entity');

        $notWhitelisted = $this->gateway->invoke('search_records', ['q' => 'x', 'entity' => 'mold_project'], $this->context([
            'readEntities' => ['demo_item'],
        ]));
        $this->assertSame(false, $notWhitelisted['ok']);
        $this->assertSame('TOOL_NOT_ALLOWED', $notWhitelisted['error']['code']);

        $this->configureDemoManifest(false);
        $unavailable = $this->gateway->invoke('search_records', ['q' => 'draft'], $context);
        $this->assertSame(false, $unavailable['ok']);
        $this->assertSame('SEARCH_UNAVAILABLE', $unavailable['error']['code']);
        $this->assertSame('Search is not configured for the active pack.', $unavailable['error']['message']);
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

    private function seedDataset(): void
    {
        $base = ['active' => true, 'level' => 'low', 'note' => '备注'];
        RecordTestKit::seedDemo($this->tenant, array_merge($base, [
            'code' => 'DRAFT-A',
            'title' => '测试A',
            'qty' => 2,
            'price' => '10.00',
            'status' => 'draft',
            'secret' => 'SECRET-A-111',
            'created_at' => '2026-01-05 08:00:00',
            'updated_at' => '2026-01-05 08:00:00',
        ]));
        RecordTestKit::seedDemo($this->tenant, array_merge($base, [
            'code' => 'DRAFT-B',
            'title' => '测试B',
            'qty' => 3,
            'price' => '20.00',
            'status' => 'draft',
            'created_at' => '2026-01-10 08:00:00',
            'updated_at' => '2026-01-10 08:00:00',
        ]));
        RecordTestKit::seedDemo($this->tenant, array_merge($base, [
            'code' => 'DONE-C',
            'title' => '测试C',
            'qty' => 5,
            'price' => '30.00',
            'status' => 'done',
            'created_at' => '2026-02-01 08:00:00',
            'updated_at' => '2026-02-01 08:00:00',
        ]));
        RecordTestKit::seedDemo($this->tenant, array_merge($base, [
            'code' => 'DONE-D',
            'title' => '测试D',
            'qty' => 7,
            'price' => null,
            'status' => 'done',
            'created_at' => '2026-02-05 08:00:00',
            'updated_at' => '2026-02-05 08:00:00',
        ]));
    }
}
