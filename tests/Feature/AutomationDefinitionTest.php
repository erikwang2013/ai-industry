<?php

namespace Tests\Feature;

use App\Domain\Automation\AutomationTemplate;
use App\Domain\Automation\AutomationThresholdResolver;
use App\Domain\Config\ConfigService;
use Tests\Support\AutomationTestCase;

require_once __DIR__.'/../Support/AutomationTestCase.php';

class AutomationDefinitionTest extends AutomationTestCase
{
    public function test_loader_normalizes_array_yaml_wrapper_and_json_bodies(): void
    {
        $this->installAutomation('A1', $this->baseRule(
            'A1',
            ['type' => 'event', 'event' => 'demo_item.updated'],
            [['type' => 'notify', 'recipients' => ['R1']]],
        ));
        $yaml = <<<'YAML'
automations:
  - code: A2
    name: YAML规则
    trigger:
      type: event
      event: demo_item.updated
    conditions:
      - "qty >= 1"
    actions:
      - type: notify
        recipients: [R1]
    idempotency: status_changed
YAML;
        $this->installAutomation('A2', $yaml);
        $this->installAutomation('A3', (string) json_encode($this->baseRule(
            'A3',
            ['type' => 'schedule', 'cron' => '0 8 * * *'],
            [['type' => 'notify', 'recipients' => ['R1']]],
        )));

        $second = $this->createSecondTenant();
        $this->installAutomation('A9', $this->baseRule(
            'A9',
            ['type' => 'manual'],
            [['type' => 'notify', 'recipients' => ['R1']]],
        ), $second);

        $rules = $this->loader()->loadForTenant($this->tenant->id);
        $this->assertSame(['A1', 'A2', 'A3'], array_column($rules, 'code'));

        $a2 = $rules[1];
        $this->assertSame('YAML规则', $a2['name']);
        $this->assertSame(['type' => 'event', 'event' => 'demo_item.updated', 'cron' => null, 'scan' => null], $a2['trigger']);
        $this->assertSame(['qty >= 1'], $a2['conditions']);
        $this->assertSame([['type' => 'notify', 'recipients' => ['R1']]], $a2['actions']);
        $this->assertSame('status_changed', $a2['idempotency']);
        $this->assertSame(['DEMO', '1.0.0'], [$a2['pack_id'], $a2['pack_version']]);

        $this->assertSame('schedule', $rules[2]['trigger']['type']);
        $this->assertSame('0 8 * * *', $rules[2]['trigger']['cron']);
        $this->assertNull($rules[2]['trigger']['scan']);
        $this->assertSame(['A9'], array_column($this->loader()->loadForTenant($second->id), 'code'));
    }

    public function test_loader_rejects_invalid_definitions(): void
    {
        $valid = fn (array $extra = []): array => $this->baseRule(
            'A1',
            ['type' => 'event', 'event' => 'demo_item.updated'],
            [['type' => 'notify', 'recipients' => ['R1']]],
            $extra,
        );

        $cases = [
            'missing trigger' => array_diff_key($valid(), ['trigger' => 1]),
            'invalid trigger type' => $this->baseRule('A1', ['type' => 'webhook'], [['type' => 'notify', 'recipients' => ['R1']]]),
            'event trigger missing event' => $this->baseRule('A1', ['type' => 'event'], [['type' => 'notify', 'recipients' => ['R1']]]),
            'bad event name' => $this->baseRule('A1', ['type' => 'event', 'event' => 'mold_project'], [['type' => 'notify', 'recipients' => ['R1']]]),
            'schedule missing cron' => $this->baseRule('A1', ['type' => 'schedule'], [['type' => 'notify', 'recipients' => ['R1']]]),
            'schedule bad scan' => $this->baseRule('A1', ['type' => 'schedule', 'cron' => '0 8 * * *', 'scan' => ['entity' => 'demo_item']], [['type' => 'notify', 'recipients' => ['R1']]]),
            'schedule bad filters' => $this->baseRule('A1', ['type' => 'schedule', 'cron' => '0 8 * * *', 'scan' => ['entity' => 'demo_item', 'time_field' => 'start_date', 'filters' => 'bad']], [['type' => 'notify', 'recipients' => ['R1']]]),
            'empty actions' => $this->baseRule('A1', ['type' => 'event', 'event' => 'demo_item.updated'], []),
            'unknown action' => $this->baseRule('A1', ['type' => 'event', 'event' => 'demo_item.updated'], [['type' => 'delete_all']]),
            'sql action' => $this->baseRule('A1', ['type' => 'event', 'event' => 'demo_item.updated'], [['type' => 'update_record', 'entity' => 'demo_item', 'data' => [], 'sql' => 'drop table x']]),
            'missing entity' => $this->baseRule('A1', ['type' => 'event', 'event' => 'demo_item.updated'], [['type' => 'create_record', 'data' => []]]),
            'bad transition code' => $this->baseRule('A1', ['type' => 'event', 'event' => 'demo_item.updated'], [['type' => 'transition', 'entity' => 'demo_item', 'action' => 'Start!']]),
            'bad ai field name' => $this->baseRule('A1', ['type' => 'event', 'event' => 'demo_item.updated'], [['type' => 'update_ai_field', 'entity' => 'demo_item', 'field' => 'bad field']]),
            'recipients not list' => $this->baseRule('A1', ['type' => 'event', 'event' => 'demo_item.updated'], [['type' => 'notify', 'recipients' => 'R1']]),
            'recipient invalid type' => $this->baseRule('A1', ['type' => 'event', 'event' => 'demo_item.updated'], [['type' => 'notify', 'recipients' => [123]]]),
            'notify vars not map' => $this->baseRule('A1', ['type' => 'event', 'event' => 'demo_item.updated'], [['type' => 'notify', 'recipients' => ['R1'], 'vars' => 'nope']]),
            'approval missing business_type' => $this->baseRule('A1', ['type' => 'event', 'event' => 'demo_item.updated'], [['type' => 'create_approval', 'business_id' => '${record.id}']]),
            'approval missing business_id' => $this->baseRule('A1', ['type' => 'event', 'event' => 'demo_item.updated'], [['type' => 'create_approval', 'business_type' => 'demo_item']]),
            'approval bad route_context' => $this->baseRule('A1', ['type' => 'event', 'event' => 'demo_item.updated'], [['type' => 'create_approval', 'business_type' => 'demo_item', 'business_id' => 1, 'route_context' => 'x']]),
            'agent missing code' => $this->baseRule('A1', ['type' => 'event', 'event' => 'demo_item.updated'], [['type' => 'invoke_agent']]),
            'conditions not list' => $valid(['conditions' => 'qty >= 1']),
            'empty condition' => $valid(['conditions' => ['']]),
            'idempotency not string' => $valid(['idempotency' => ['a']]),
            'threshold non numeric' => $valid(['thresholds' => ['days' => 'soon']]),
            'code mismatch' => $this->baseRule('A2', ['type' => 'event', 'event' => 'demo_item.updated'], [['type' => 'notify', 'recipients' => ['R1']]]),
        ];

        foreach ($cases as $label => $body) {
            $this->removeAutomations();
            $this->installAutomation('A1', $body);
            $this->expectAutomationError('AUTOMATION_INVALID_DEFINITION', fn () => $this->loader()->loadForTenant($this->tenant->id));
        }

        $this->removeAutomations();
        $this->installAutomation('A1', '{not valid json');
        $this->expectAutomationError('AUTOMATION_INVALID_DEFINITION', fn () => $this->loader()->loadForTenant($this->tenant->id));
    }

    public function test_template_rendering_preserves_types_and_fails_on_unknown_paths(): void
    {
        $context = [
            'record' => ['id' => 7, 'qty' => 4, 'flag' => true, 'name' => '模具', 'meta' => ['x' => 1]],
            'now' => '2026-12-26',
            'threshold' => ['days' => 3],
        ];

        $this->assertSame(7, AutomationTemplate::render('${record.id}', $context));
        $this->assertTrue(AutomationTemplate::render('${record.flag}', $context));
        $this->assertSame('id=7 flag=true name=模具 meta={"x":1}', AutomationTemplate::render('id=${record.id} flag=${record.flag} name=${record.name} meta=${record.meta}', $context));
        $this->assertSame(['qty' => 4, 'raw' => '2026-12-26'], AutomationTemplate::render(['qty' => '${record.qty}', 'raw' => '${now}'], $context));
        $this->assertSame(3, AutomationTemplate::resolve('threshold.days', $context));

        $this->expectAutomationError('AUTOMATION_INVALID_TEMPLATE', fn () => AutomationTemplate::render('${record.missing}', $context));
    }

    public function test_threshold_resolver_merges_rule_pack_and_tenant_config(): void
    {
        $configs = $this->app->make(ConfigService::class);
        $configs->set($this->tenant->id, 'pack', 'DEMO', 'threshold.remind_days', 2);
        $configs->set($this->tenant->id, 'pack', 'DEMO', 'threshold.pack_only', 4);
        $configs->set($this->tenant->id, 'tenant', null, 'threshold.remind_days', 5);

        $resolved = $this->app->make(AutomationThresholdResolver::class)->resolve(
            $this->tenant->id,
            ['rule_only' => 1, 'remind_days' => 9],
            'DEMO',
        );

        $this->assertSame(1, $resolved['rule_only']);
        $this->assertSame(5, $resolved['remind_days']);
        $this->assertSame(4, $resolved['pack_only']);

        $other = $this->createSecondTenant();
        $this->assertSame(1, $this->app->make(AutomationThresholdResolver::class)->resolve($other->id, ['rule_only' => 1], 'DEMO')['rule_only']);
    }
}
