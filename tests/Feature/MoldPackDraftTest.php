<?php

namespace Tests\Feature;

use App\Domain\Pack\GuardExpressionValidator;
use App\Domain\Pack\PackLoader;
use App\Domain\Pack\PackManifest;
use App\Domain\Pack\PackManifestValidator;
use App\Domain\Tenancy\EntityDefinition;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class MoldPackDraftTest extends TestCase
{
    public function test_mold_pack_validates_cleanly_via_cli_and_validator(): void
    {
        $exit = Artisan::call('pack:validate', ['path' => 'MOLD']);
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Pack validation passed.', $output);
        $this->assertStringContainsString('0 error(s), 0 warning(s).', $output);

        $exit = Artisan::call('pack:validate', ['path' => $this->packPath(), '--json' => true]);
        $this->assertSame(0, $exit);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertTrue($payload['valid'] ?? null);
        $this->assertSame('MOLD', $payload['pack_id'] ?? null);
        $this->assertSame('1.0.0', $payload['version'] ?? null);
        $this->assertSame(
            ['tables' => 16, 'roles' => 14, 'forms' => 26, 'automations' => 22, 'agents' => 8, 'dashboards' => 9],
            $payload['counts'] ?? null,
        );
        $this->assertSame([], $payload['errors'] ?? null);
        $this->assertSame([], $payload['warnings'] ?? null);

        $result = $this->app->make(PackManifestValidator::class)->validate($this->packPath());
        $this->assertTrue($result->isValid());
        $this->assertSame([], $result->warnings);
    }

    public function test_manifest_and_loader_expose_draft_contract(): void
    {
        $result = $this->app->make(PackManifestValidator::class)->validate($this->packPath());
        $manifest = $result->requireManifest();

        $this->assertSame('MOLD', $manifest->packId);
        $this->assertSame('模具行业包', $manifest->name);
        $this->assertSame('1.0.0', $manifest->version);
        $this->assertSame('>=1.0.0 <2.0.0', $manifest->coreVersionRange);
        $this->assertSame('模具制造全流程协同', $manifest->description);
        $this->assertSame(['key' => 'mold_no', 'label' => '模号', 'entity' => 'mold_project'], $manifest->mainObject);
        $this->assertSame('postgres16', $manifest->schemaCompat);
        $this->assertNull($manifest->signature);

        $counts = ['tables' => 16, 'roles' => 14, 'forms' => 26, 'automations' => 22, 'agents' => 8, 'dashboards' => 9];
        $this->assertSame($counts, $manifest->counts);
        $this->assertSame($counts, $manifest->declaredCounts);

        $this->assertSame([
            'agents' => 'agents.yaml',
            'automations' => 'automations.yaml',
            'coding_rules' => 'coding_rules.yaml',
            'dashboards' => 'dashboards.yaml',
            'dictionaries' => 'dictionaries.yaml',
            'entities' => 'entities.yaml',
            'forms' => 'forms.yaml',
            'roles' => 'roles.yaml',
            'states' => 'states.yaml',
        ], $manifest->entrypoints);
        $this->assertSame([
            'agent',
            'approval',
            'archive',
            'attachment',
            'audit',
            'coding_rule',
            'dashboard',
            'data_request',
            'dictionary',
            'import',
            'notification',
            'partner_master',
            'schedule',
            'state_machine',
            'work_calendar',
        ], $manifest->capabilitiesRequired);

        $this->assertSame(realpath($this->packPath()), $manifest->directory);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $manifest->manifestChecksum);
        $this->assertSame($manifest->manifestChecksum, $manifest->checksum());
        $this->assertSame($manifest->manifestChecksum, hash('sha256', $manifest->canonicalJson()));

        $this->assertCount(16, $manifest->entities());
        $this->assertCount(13, $manifest->dictionaries());
        $this->assertCount(5, $manifest->codingRules());
        $this->assertCount(8, $this->statesByCode($manifest));
        $this->assertCount(9, $this->transitionsByCode($manifest));
        $this->assertCount(14, $manifest->roles());
        $this->assertCount(26, $manifest->forms());
        $this->assertCount(22, $manifest->automations());
        $this->assertCount(8, $manifest->agents());
        $this->assertCount(9, $manifest->dashboards());
        $this->assertSame([], $manifest->pokaYoke());
        $this->assertSame([], $manifest->migrations);

        $loaded = $this->app->make(PackLoader::class)->load($this->packPath());
        $this->assertSame($manifest->manifestChecksum, $loaded->manifestChecksum);
    }

    public function test_entities_cover_d1_to_d25_and_map_base_tables(): void
    {
        $manifest = $this->manifest();
        $entities = $this->entitiesByCode($manifest);
        $baseMappings = $this->baseTableMappings($manifest);

        $expectedPackage = [
            'D1' => 'mold_project',
            'D2' => 'design_task',
            'D3' => 'purchase_order',
            'D4' => 'warehouse_receipt',
            'D5' => 'programming_task',
            'D6' => 'production_schedule',
            'D7' => 'work_time_record',
            'D8' => 'equipment',
            'D9' => 'outsourcing_record',
            'D10' => 'unplanned_change',
            'D11' => 'delivery_acceptance',
            'D12' => 'mold_notification_rule',
            'D17' => 'mold_process_dict',
            'D18' => 'mold_part_bom',
            'D20' => 'mold_responsibility_record',
            'D22' => 'mold_delivery_change',
        ];

        $actualPackage = [];
        $entityKeys = [];
        foreach ($entities as $code => $entity) {
            $key = $entity['key'] ?? null;
            $this->assertIsString($key, "Entity {$code} key");
            $actualPackage[$code] = $key;
            $entityKeys[$key] = true;
            $this->assertSame($key, $entity['table_name'] ?? null, "Entity {$code} table_name defaults to key");
        }

        $this->assertSame($expectedPackage, $actualPackage);
        $this->assertCount(16, $manifest->entities());

        $expectedBase = [
            'D13' => 'core.operation_log',
            'D14' => 'core.notification_outbox',
            'D15' => 'core.agent_run',
            'D16' => 'core.partner_master',
            'D19' => 'core.work_calendar',
            'D21' => 'core.approval_record',
            'D23' => 'core.sys_config',
            'D24' => 'core.data_request',
            'D25' => 'core.notification_preference',
        ];

        $actualBase = [];
        foreach ($baseMappings as $code => $mapping) {
            $baseTable = $mapping['base_table'] ?? null;
            $this->assertIsString($baseTable, "Base mapping {$code}");
            $actualBase[$code] = $baseTable;
            $this->assertNotEmpty($mapping['name'] ?? null, "Base mapping {$code} name");
            $this->assertNotEmpty($mapping['note'] ?? null, "Base mapping {$code} note");
        }

        $this->assertSame($expectedBase, $actualBase);
        $this->assertCount(9, $baseMappings);
        $this->assertSame([], array_intersect(array_keys($entities), array_keys($baseMappings)));

        $allCodes = [...array_keys($entities), ...array_keys($baseMappings)];
        usort($allCodes, static fn (string $a, string $b): int => (int) substr($a, 1) <=> (int) substr($b, 1));
        $expectedAll = array_map(static fn (int $n): string => "D{$n}", range(1, 25));
        $this->assertSame($expectedAll, $allCodes);

        $fieldTypes = config('pack.field_types');
        $this->assertIsArray($fieldTypes);
        /** @var list<string> $allowedTypes */
        $allowedTypes = array_values(array_filter($fieldTypes, 'is_string'));
        $dictionaryCodes = $this->dictionaryItemCodes($manifest);
        $codingRules = $this->codingRulesByKey($manifest);

        foreach ($entities as $code => $entity) {
            $fields = $this->fieldsByKey($entity);
            $this->assertNotEmpty($fields, "Entity {$code} fields");

            foreach ($fields as $fieldKey => $field) {
                $this->assertNotContains(
                    $fieldKey,
                    EntityDefinition::SYSTEM_COLUMNS,
                    "Entity {$code} must not redeclare system column {$fieldKey}",
                );

                $type = $field['type'] ?? null;
                $this->assertIsString($type, "{$code}.{$fieldKey} type");
                $this->assertContains($type, $allowedTypes, "{$code}.{$fieldKey} type");

                if ($type === 'enum') {
                    if (isset($field['dictionary'])) {
                        $dictionary = $field['dictionary'];
                        $this->assertIsString($dictionary, "{$code}.{$fieldKey} dictionary");
                        $this->assertArrayHasKey($dictionary, $dictionaryCodes, "{$code}.{$fieldKey} dictionary");
                    } else {
                        $values = $this->stringList($field['values'] ?? null);
                        $this->assertNotEmpty($values, "{$code}.{$fieldKey} enum values");
                        $this->assertSame($values, array_values(array_unique($values)), "{$code}.{$fieldKey} unique values");
                    }
                }

                if ($type === 'reference') {
                    $ref = $field['ref'] ?? null;
                    $this->assertIsString($ref, "{$code}.{$fieldKey} ref");
                    $resolves = isset($entityKeys[$ref]) || $ref === 'core_partner_master'
                        || str_starts_with($ref, 'sys_') || str_starts_with($ref, 'core_');
                    $this->assertTrue($resolves, "{$code}.{$fieldKey} ref [{$ref}] must resolve to a declared entity or sys_/core_ table");
                }

                if (isset($field['coding_rule'])) {
                    $rule = $field['coding_rule'];
                    $this->assertIsString($rule, "{$code}.{$fieldKey} coding_rule");
                    $this->assertArrayHasKey($rule, $codingRules, "{$code}.{$fieldKey} coding_rule");
                }
            }
        }
    }

    public function test_core_entities_expose_doc_fields_keys_and_constraints(): void
    {
        $manifest = $this->manifest();
        $entities = $this->entitiesByCode($manifest);

        // D1 项目主表
        $d1 = $entities['D1'];
        $d1Fields = $this->fieldsByKey($d1);
        $this->assertFieldAttributes($d1Fields['mold_no'], [
            'type' => 'string',
            'length' => 32,
            'required' => true,
            'unique' => true,
            'coding_rule' => 'mold_no',
        ], 'D1.mold_no');
        $this->assertFieldAttributes($d1Fields['customer_id'], ['type' => 'reference', 'ref' => 'core_partner_master', 'required' => true], 'D1.customer_id');
        $this->assertFieldAttributes($d1Fields['pm_id'], ['type' => 'reference', 'ref' => 'sys_user', 'required' => true], 'D1.pm_id');
        $this->assertFieldAttributes($d1Fields['status'], ['type' => 'enum', 'dictionary' => 'MOLD.project_status', 'required' => true], 'D1.status');
        $this->assertFieldAttributes($d1Fields['production_mode'], ['type' => 'enum', 'dictionary' => 'MOLD.production_mode'], 'D1.production_mode');
        $this->assertFieldAttributes($d1Fields['ai_summary'], ['type' => 'text', 'ai' => true], 'D1.ai_summary');
        $this->assertSame(
            ['plan_finish_gte_plan_start' => 'plan_finish is null or plan_start is null or plan_finish >= plan_start'],
            $this->validationExpressions($d1),
        );
        $this->assertSame(['status'], $this->indexesByName($d1)['idx_mold_project_status'] ?? null);
        $this->assertSame([['mold_no']], $this->uniqueKeys($d1));
        $this->assertSame(['mold_no'], $this->stringList($d1['business_keys'] ?? null));

        // D2 设计任务
        $d2 = $entities['D2'];
        $d2Fields = $this->fieldsByKey($d2);
        $this->assertFieldAttributes($d2Fields['task_type'], ['type' => 'enum', 'dictionary' => 'MOLD.design_task_type', 'required' => true], 'D2.task_type');
        $this->assertFieldAttributes($d2Fields['plan_finish'], ['type' => 'datetime', 'required' => true], 'D2.plan_finish');
        $this->assertFieldAttributes($d2Fields['attachments'], ['type' => 'attachment'], 'D2.attachments');
        $this->assertArrayHasKey('plan_finish_gte_plan_start', $this->validationExpressions($d2));
        $this->assertSame([['project_id', 'task_type']], $this->uniqueKeys($d2));
        $this->assertSame(['project_id', 'task_type'], $this->stringList($d2['business_keys'] ?? null));

        // D3 采购单
        $d3 = $entities['D3'];
        $d3Fields = $this->fieldsByKey($d3);
        $this->assertFieldAttributes($d3Fields['order_no'], ['type' => 'string', 'length' => 32, 'unique' => true, 'coding_rule' => 'purchase_order_no'], 'D3.order_no');
        $this->assertFieldAttributes($d3Fields['supplier_id'], ['type' => 'reference', 'ref' => 'core_partner_master'], 'D3.supplier_id');
        $this->assertFieldAttributes($d3Fields['quantity'], ['type' => 'decimal', 'precision' => 12, 'scale' => 3, 'required' => true], 'D3.quantity');
        $this->assertFieldAttributes($d3Fields['arrival_status'], ['type' => 'enum', 'dictionary' => 'MOLD.arrival_status', 'required' => true], 'D3.arrival_status');
        $this->assertSame(['quantity_positive' => 'quantity > 0'], $this->validationExpressions($d3));
        $this->assertSame([['order_no']], $this->uniqueKeys($d3));

        // D4 仓库收货
        $d4 = $entities['D4'];
        $d4Fields = $this->fieldsByKey($d4);
        $this->assertFieldAttributes($d4Fields['purchase_order_id'], ['type' => 'reference', 'ref' => 'purchase_order', 'required' => true], 'D4.purchase_order_id');
        $this->assertFieldAttributes($d4Fields['received_quantity'], ['type' => 'decimal', 'precision' => 12, 'scale' => 3], 'D4.received_quantity');
        $this->assertFieldAttributes($d4Fields['quality_result'], ['type' => 'enum', 'dictionary' => 'MOLD.quality_result', 'required' => true], 'D4.quality_result');
        $this->assertSame([['purchase_order_id', 'batch_no']], $this->uniqueKeys($d4));
        $this->assertSame(['received_quantity_positive' => 'received_quantity > 0'], $this->validationExpressions($d4));

        // D5 编程任务
        $d5Fields = $this->fieldsByKey($entities['D5']);
        $this->assertFieldAttributes($d5Fields['programmer_id'], ['type' => 'reference', 'ref' => 'sys_user', 'required' => true], 'D5.programmer_id');
        $this->assertArrayHasKey('plan_finish_gte_plan_start', $this->validationExpressions($entities['D5']));

        // D6 生产排程
        $d6 = $entities['D6'];
        $d6Fields = $this->fieldsByKey($d6);
        $this->assertFieldAttributes($d6Fields['part_id'], ['type' => 'reference', 'ref' => 'mold_part_bom', 'required' => true], 'D6.part_id');
        $this->assertFieldAttributes($d6Fields['equipment_id'], ['type' => 'reference', 'ref' => 'equipment', 'required' => true], 'D6.equipment_id');
        $this->assertFieldAttributes($d6Fields['process_id'], ['type' => 'reference', 'ref' => 'mold_process_dict', 'required' => true], 'D6.process_id');
        $this->assertFieldAttributes($d6Fields['planned_hours'], ['type' => 'decimal', 'precision' => 8, 'scale' => 2], 'D6.planned_hours');
        $this->assertSame([['part_id', 'process_id', 'equipment_id', 'plan_start']], $this->uniqueKeys($d6));
        $this->assertSame(['plan_finish_gte_plan_start' => 'plan_finish >= plan_start'], $this->validationExpressions($d6));

        // D7 工时记录
        $d7Fields = $this->fieldsByKey($entities['D7']);
        $this->assertFieldAttributes($d7Fields['part_id'], ['type' => 'reference', 'ref' => 'mold_part_bom'], 'D7.part_id');
        $this->assertFieldAttributes($d7Fields['operator_id'], ['type' => 'reference', 'ref' => 'sys_user'], 'D7.operator_id');
        $this->assertFieldAttributes($d7Fields['actual_hours'], ['type' => 'decimal', 'precision' => 8, 'scale' => 2], 'D7.actual_hours');
        $this->assertSame(['end_time_after_start_time' => 'end_time is null or end_time > start_time'], $this->validationExpressions($entities['D7']));

        // D8 设备
        $d8 = $entities['D8'];
        $d8Fields = $this->fieldsByKey($d8);
        $this->assertFieldAttributes($d8Fields['machine_no'], ['type' => 'string', 'length' => 32, 'required' => true, 'unique' => true], 'D8.machine_no');
        $this->assertFieldAttributes($d8Fields['machine_type'], ['type' => 'enum', 'dictionary' => 'MOLD.equipment_type', 'required' => true], 'D8.machine_type');
        $this->assertFieldAttributes($d8Fields['dept_id'], ['type' => 'reference', 'ref' => 'sys_org'], 'D8.dept_id');
        $this->assertSame([['machine_no']], $this->uniqueKeys($d8));

        // D9 外发记录
        $d9 = $entities['D9'];
        $d9Fields = $this->fieldsByKey($d9);
        $this->assertFieldAttributes($d9Fields['outsourcing_no'], ['type' => 'string', 'length' => 32, 'unique' => true, 'coding_rule' => 'outsourcing_no'], 'D9.outsourcing_no');
        $this->assertFieldAttributes($d9Fields['supplier_id'], ['type' => 'reference', 'ref' => 'core_partner_master'], 'D9.supplier_id');
        $this->assertFieldAttributes($d9Fields['owner_id'], ['type' => 'reference', 'ref' => 'sys_user', 'required' => true], 'D9.owner_id');
        $this->assertFieldAttributes($d9Fields['quality_result'], ['type' => 'enum', 'dictionary' => 'MOLD.quality_result'], 'D9.quality_result');
        $this->assertSame([
            'plan_finish_gte_sent_date' => 'plan_finish >= sent_date',
            'return_gte_sent_date' => 'actual_return_date is null or actual_return_date >= sent_date',
        ], $this->validationExpressions($d9));

        // D10 计划外变更
        $d10 = $entities['D10'];
        $d10Fields = $this->fieldsByKey($d10);
        $this->assertFieldAttributes($d10Fields['change_no'], ['type' => 'string', 'length' => 32, 'unique' => true, 'coding_rule' => 'unplanned_change_no'], 'D10.change_no');
        $this->assertFieldAttributes($d10Fields['change_type'], ['type' => 'enum', 'dictionary' => 'MOLD.change_type', 'required' => true], 'D10.change_type');
        $this->assertSame(['mold_project', 'production_schedule', 'design_task'], $this->stringList($d10Fields['target_type']['values'] ?? null));
        $this->assertFieldAttributes($d10Fields['approval_status'], ['type' => 'enum', 'dictionary' => 'MOLD.approval_status', 'required' => true], 'D10.approval_status');
        $this->assertFieldAttributes($d10Fields['change_ai_summary'], ['type' => 'text', 'ai' => true], 'D10.change_ai_summary');
        $this->assertFieldAttributes($d10Fields['responsibility_record_id'], ['type' => 'reference', 'ref' => 'mold_responsibility_record'], 'D10.responsibility_record_id');
        $this->assertFieldAttributes($d10Fields['target_id'], ['type' => 'integer', 'required' => true], 'D10.target_id');

        // D11 交付验收
        $d11Fields = $this->fieldsByKey($entities['D11']);
        $this->assertFieldAttributes($d11Fields['project_id'], ['type' => 'reference', 'ref' => 'mold_project', 'required' => true], 'D11.project_id');
        $this->assertFieldAttributes($d11Fields['delivery_date'], ['type' => 'date', 'required' => true], 'D11.delivery_date');

        // D12 通知规则
        $d12 = $entities['D12'];
        $d12Fields = $this->fieldsByKey($d12);
        $this->assertFieldAttributes($d12Fields['rule_node'], ['type' => 'string', 'length' => 64, 'required' => true, 'unique' => true], 'D12.rule_node');
        $this->assertFieldAttributes($d12Fields['channels'], ['type' => 'json', 'required' => true], 'D12.channels');
        $this->assertFieldAttributes($d12Fields['quiet_hours'], ['type' => 'json'], 'D12.quiet_hours');
        $this->assertFieldAttributes($d12Fields['escalation_rule'], ['type' => 'json'], 'D12.escalation_rule');
        $this->assertFieldAttributes($d12Fields['template_code'], ['type' => 'string', 'length' => 64], 'D12.template_code');
        $this->assertSame(['realtime', 'daily_digest'], $this->stringList($d12Fields['summary_strategy']['values'] ?? null));
        $this->assertSame([['rule_node']], $this->uniqueKeys($d12));

        // D17 工序字典
        $d17Fields = $this->fieldsByKey($entities['D17']);
        $this->assertFieldAttributes($d17Fields['process_code'], ['type' => 'string', 'length' => 32, 'unique' => true], 'D17.process_code');
        $this->assertFieldAttributes($d17Fields['equipment_type'], ['type' => 'enum', 'dictionary' => 'MOLD.equipment_type'], 'D17.equipment_type');
        $this->assertFieldAttributes($d17Fields['standard_hours'], ['type' => 'decimal', 'precision' => 8, 'scale' => 2], 'D17.standard_hours');

        // D18 零件/BOM
        $d18 = $entities['D18'];
        $d18Fields = $this->fieldsByKey($d18);
        $this->assertFieldAttributes($d18Fields['process_route'], ['type' => 'json'], 'D18.process_route');
        $this->assertFieldAttributes($d18Fields['design_task_id'], ['type' => 'reference', 'ref' => 'design_task'], 'D18.design_task_id');
        $this->assertFieldAttributes($d18Fields['quantity'], ['type' => 'decimal', 'precision' => 12, 'scale' => 3], 'D18.quantity');
        $this->assertSame([['project_id', 'part_no']], $this->uniqueKeys($d18));

        // D20 责任判定
        $d20Fields = $this->fieldsByKey($entities['D20']);
        $this->assertSame(['mold_project', 'design_task', 'unplanned_change', 'exception'], $this->stringList($d20Fields['target_type']['values'] ?? null));
        $this->assertFieldAttributes($d20Fields['responsibility_type'], ['type' => 'enum', 'dictionary' => 'MOLD.responsibility_type', 'required' => true], 'D20.responsibility_type');
        $this->assertFieldAttributes($d20Fields['responsible_party_type'], ['type' => 'enum', 'dictionary' => 'MOLD.responsible_party_type', 'required' => true], 'D20.responsible_party_type');
        $this->assertSame(['pending', 'confirmed'], $this->stringList($d20Fields['confirmation_status']['values'] ?? null));
        $this->assertFieldAttributes($d20Fields['judge_id'], ['type' => 'reference', 'ref' => 'sys_user'], 'D20.judge_id');

        // D22 交期变更
        $d22 = $entities['D22'];
        $d22Fields = $this->fieldsByKey($d22);
        $this->assertFieldAttributes($d22Fields['change_no'], ['type' => 'string', 'length' => 32, 'unique' => true, 'coding_rule' => 'delivery_change_no'], 'D22.change_no');
        $this->assertFieldAttributes($d22Fields['business_type'], ['type' => 'enum', 'dictionary' => 'MOLD.delivery_change_business_type', 'required' => true], 'D22.business_type');
        $this->assertFieldAttributes($d22Fields['business_id'], ['type' => 'integer', 'required' => true], 'D22.business_id');
        $this->assertFieldAttributes($d22Fields['approval_status'], ['type' => 'enum', 'dictionary' => 'MOLD.approval_status', 'required' => true], 'D22.approval_status');
        $this->assertSame(['new_plan_date_differs' => 'new_plan_date != original_plan_date'], $this->validationExpressions($d22));
        $this->assertSame([['change_no']], $this->uniqueKeys($d22));
    }

    public function test_dictionaries_and_coding_rules_cover_doc(): void
    {
        $manifest = $this->manifest();
        $dictionaries = $this->dictionaryItemCodes($manifest);

        $this->assertSame([
            'MOLD.project_status',
            'MOLD.change_type',
            'MOLD.design_task_type',
            'MOLD.purchase_category',
            'MOLD.arrival_status',
            'MOLD.quality_result',
            'MOLD.production_mode',
            'MOLD.responsibility_type',
            'MOLD.responsible_party_type',
            'MOLD.record_status',
            'MOLD.equipment_type',
            'MOLD.delivery_change_business_type',
            'MOLD.approval_status',
        ], array_keys($dictionaries));

        $this->assertSame([
            'designing',
            'purchasing',
            'pending_capacity_assessment',
            'in_production',
            'pending_delivery_confirm',
            'completed',
            'paused',
            'terminated',
        ], $dictionaries['MOLD.project_status']);
        $this->assertSame(['active', 'cancelled', 'voided'], $dictionaries['MOLD.record_status']);

        foreach ($dictionaries as $code => $items) {
            $this->assertStringStartsWith('MOLD.', $code);
            $this->assertNotEmpty($items, $code);
            $this->assertSame($items, array_values(array_unique($items)), "{$code} item codes must be unique");
        }

        $rules = $this->codingRulesByKey($manifest);
        $this->assertSame([
            'mold_no',
            'purchase_order_no',
            'outsourcing_no',
            'unplanned_change_no',
            'delivery_change_no',
        ], array_keys($rules));

        foreach ($rules as $key => $rule) {
            $this->assertSame('reject', $rule['dedupe'] ?? null, $key);
            $prefix = $rule['prefix'] ?? null;
            $this->assertIsString($prefix, $key);
            $this->assertNotEmpty($prefix, $key);
            $this->assertIsInt($rule['sequence_length'] ?? null, $key);
            $this->assertIsString($rule['reset_period'] ?? null, $key);
        }

        $this->assertFieldAttributes($rules['mold_no'], [
            'prefix' => 'MJ',
            'date_format' => 'Y',
            'sequence_length' => 6,
            'checksum' => 'mod11',
            'reset_period' => 'year',
        ], 'coding_rule.mold_no');
    }

    public function test_states_match_doc_main_state_machine(): void
    {
        $manifest = $this->manifest();
        $statesDoc = $manifest->states();

        $this->assertSame('mold_project', $statesDoc['main_entity'] ?? null);
        $this->assertSame('status', $statesDoc['status_field'] ?? null);
        $this->assertSame('designing', $statesDoc['initial'] ?? null);

        $states = $this->statesByCode($manifest);
        $expectedCodes = [
            'designing',
            'purchasing',
            'pending_capacity_assessment',
            'in_production',
            'pending_delivery_confirm',
            'completed',
            'paused',
            'terminated',
        ];
        $this->assertSame($expectedCodes, array_keys($states));
        $this->assertSame($expectedCodes, $this->dictionaryItemCodes($manifest)['MOLD.project_status']);

        $labels = [
            'designing' => '设计中',
            'purchasing' => '采购中',
            'pending_capacity_assessment' => '待产能评估',
            'in_production' => '生产中',
            'pending_delivery_confirm' => '待交付确认',
            'completed' => '已完成',
            'paused' => '已暂停',
            'terminated' => '已终止',
        ];

        $terminals = [];
        $exceptions = [];
        $sensitive = [];
        $editable = [];
        $initial = [];

        foreach ($states as $code => $state) {
            $this->assertSame($labels[$code], $state['label'] ?? null, $code);

            if (($state['is_terminal'] ?? false) === true) {
                $terminals[] = $code;
            }
            if (($state['is_exception'] ?? false) === true) {
                $exceptions[] = $code;
            }
            if (($state['sensitive'] ?? false) === true) {
                $sensitive[] = $code;
            }
            if (($state['allows_edit'] ?? false) === true) {
                $editable[] = $code;
            }
            if (($state['initial'] ?? false) === true) {
                $initial[] = $code;
            }
        }

        $this->assertSame(['completed', 'terminated'], $terminals);
        $this->assertSame(['paused', 'terminated'], $exceptions);
        $this->assertSame(['paused', 'terminated'], $sensitive);
        $this->assertSame(['designing', 'purchasing', 'pending_capacity_assessment', 'in_production', 'pending_delivery_confirm', 'paused'], $editable);
        $this->assertSame([], $initial);

        $transitions = $this->transitionsByCode($manifest);
        $this->assertSame([
            'start_purchasing',
            'request_capacity_assessment',
            'start_production',
            'assembly_complete',
            'confirm_delivery',
            'pause_project',
            'terminate_project',
            'resume_project',
            'reopen_project',
        ], array_keys($transitions));

        $chain = [
            'start_purchasing' => ['designing', 'purchasing', 'A5', ['notify:R6']],
            'request_capacity_assessment' => ['purchasing', 'pending_capacity_assessment', 'A8', ['notify:R8']],
            'start_production' => ['pending_capacity_assessment', 'in_production', 'A16', ['set_field:production_mode', 'notify:R9']],
            'assembly_complete' => ['in_production', 'pending_delivery_confirm', 'A17', ['record:assembly_confirmed_at', 'notify:R2']],
            'confirm_delivery' => ['pending_delivery_confirm', 'completed', 'A14', ['freeze:mold_project', 'notify:R2']],
        ];

        foreach ($chain as $code => [$from, $to, $automation, $actions]) {
            $transition = $transitions[$code];
            $this->assertSame([$from], $this->stringList($transition['from'] ?? null), $code);
            $this->assertSame($to, $transition['to'] ?? null, $code);
            $this->assertSame($automation, $transition['doc_automation'] ?? null, $code);
            $this->assertSame($actions, $this->stringList($transition['actions'] ?? null), $code);
            $this->assertArrayNotHasKey('doc_form', $transition, $code);
            $this->assertNotSame(true, $transition['requires_approval'] ?? false, $code);
        }

        $activeStates = ['designing', 'purchasing', 'pending_capacity_assessment', 'in_production', 'pending_delivery_confirm'];

        foreach (['pause_project' => 'paused', 'terminate_project' => 'terminated'] as $code => $to) {
            $transition = $transitions[$code];
            $this->assertSame($activeStates, $this->stringList($transition['from'] ?? null), $code);
            $this->assertSame($to, $transition['to'] ?? null, $code);
            $this->assertTrue($transition['requires_approval'] ?? null, $code);
            $this->assertSame('A13', $transition['doc_automation'] ?? null, $code);
            $this->assertSame('F12', $transition['doc_form'] ?? null, $code);
            $this->assertSame(['notify:initiator'], $this->stringList($transition['actions'] ?? null), $code);
        }

        $resume = $transitions['resume_project'];
        $this->assertSame(['paused', 'terminated'], $this->stringList($resume['from'] ?? null));
        $this->assertSame('designing', $resume['to'] ?? null);
        $this->assertTrue($resume['requires_approval'] ?? null);
        $this->assertSame('A13', $resume['doc_automation'] ?? null);
        $this->assertSame('F18', $resume['doc_form'] ?? null);
        $this->assertSame(['notify:initiator'], $this->stringList($resume['actions'] ?? null));

        $reopen = $transitions['reopen_project'];
        $this->assertSame(['completed'], $this->stringList($reopen['from'] ?? null));
        $this->assertSame('designing', $reopen['to'] ?? null);
        $this->assertTrue($reopen['requires_approval'] ?? null);
        $this->assertSame('is_frozen == true', $reopen['guard'] ?? null);
        $this->assertSame('A13', $reopen['doc_automation'] ?? null);
        $this->assertSame('F18', $reopen['doc_form'] ?? null);
        $this->assertSame(
            ['unfreeze:mold_project', 'record:unfreeze_record', 'notify:initiator'],
            $this->stringList($reopen['actions'] ?? null),
        );

        $builtinGuards = $this->stringList(config('pack.builtin_guards'));

        foreach ($transitions as $code => $transition) {
            if ($code === 'resume_project') {
                // F18 管理员审批恢复，不受项目字段 guard 限制（冻结项目仅 F18 可更正/解冻）
                $this->assertArrayNotHasKey('guard', $transition);
            } else {
                $guard = $transition['guard'] ?? null;
                $this->assertIsString($guard, "Transition {$code} must declare a guard.");
                $this->assertNotSame('', trim($guard), "Transition {$code} guard must not be empty.");
                $this->assertNull(
                    GuardExpressionValidator::validate($guard, $builtinGuards),
                    "Transition {$code} has invalid guard [{$guard}].",
                );
            }

            $to = $transition['to'] ?? null;
            $this->assertIsString($to, $code);
            $this->assertArrayHasKey($to, $states, $code);

            if (($states[$to]['sensitive'] ?? false) === true) {
                $this->assertTrue($transition['requires_approval'] ?? false, "{$code} enters sensitive state {$to}");
            }

            foreach ($this->stringList($transition['from'] ?? null) as $from) {
                $this->assertArrayHasKey($from, $states, $code);

                if (! in_array($code, ['resume_project', 'reopen_project'], true)) {
                    $this->assertNotSame(true, $states[$from]['is_terminal'] ?? false, "{$code} must not leave terminal state {$from}");
                }
            }
        }

        $terminalExits = [];
        foreach ($transitions as $code => $transition) {
            foreach ($this->stringList($transition['from'] ?? null) as $from) {
                if (($states[$from]['is_terminal'] ?? false) === true) {
                    $terminalExits[] = $code;
                }
            }
        }
        $this->assertSame(['resume_project', 'reopen_project'], array_values(array_unique($terminalExits)));

        $this->assertSame(
            'not_frozen and production_mode in (\'internal\', \'outsourced\')',
            $transitions['start_production']['guard'] ?? null,
        );
        $this->assertSame(
            'not_frozen and assembly_confirmed_at != null',
            $transitions['assembly_complete']['guard'] ?? null,
        );
    }

    private function packPath(): string
    {
        return base_path('packs/mold');
    }

    private function manifest(): PackManifest
    {
        return $this->app->make(PackManifestValidator::class)->validate($this->packPath())->requireManifest();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function entitiesByCode(PackManifest $manifest): array
    {
        $result = [];

        foreach ($manifest->entities() as $entity) {
            $code = $entity['code'] ?? null;
            $this->assertIsString($code);
            $result[$code] = $entity;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array<string, array<string, mixed>>
     */
    private function fieldsByKey(array $entity): array
    {
        $list = $entity['fields'] ?? null;
        $this->assertIsArray($list);

        $result = [];
        foreach ($list as $field) {
            $this->assertIsArray($field);
            $key = $field['key'] ?? null;
            $this->assertIsString($key);
            /** @var array<string, mixed> $field */
            $result[$key] = $field;
        }

        return $result;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function baseTableMappings(PackManifest $manifest): array
    {
        $doc = $manifest->files['entities'] ?? null;
        $this->assertIsArray($doc);
        $list = $doc['base_table_mappings'] ?? null;
        $this->assertIsArray($list);

        $result = [];
        foreach ($list as $mapping) {
            $this->assertIsArray($mapping);
            $code = $mapping['code'] ?? null;
            $this->assertIsString($code);
            /** @var array<string, mixed> $mapping */
            $result[$code] = $mapping;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $expected
     */
    private function assertFieldAttributes(array $field, array $expected, string $context): void
    {
        foreach ($expected as $attribute => $value) {
            $this->assertArrayHasKey($attribute, $field, $context);
            $this->assertSame($value, $field[$attribute], "{$context}.{$attribute}");
        }
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array<string, string>
     */
    private function validationExpressions(array $entity): array
    {
        $list = $entity['validations'] ?? [];
        $this->assertIsArray($list);

        $result = [];
        foreach ($list as $validation) {
            $this->assertIsArray($validation);
            $rule = $validation['rule'] ?? null;
            $expr = $validation['expr'] ?? null;
            $this->assertIsString($rule);
            $this->assertIsString($expr);
            $result[$rule] = $expr;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array<string, list<string>>
     */
    private function indexesByName(array $entity): array
    {
        $list = $entity['indexes'] ?? [];
        $this->assertIsArray($list);

        $result = [];
        foreach ($list as $index) {
            $this->assertIsArray($index);
            $name = $index['name'] ?? null;
            $columns = $index['columns'] ?? null;
            $this->assertIsString($name);
            $result[$name] = $this->stringList($columns);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return list<list<string>>
     */
    private function uniqueKeys(array $entity): array
    {
        $list = $entity['unique_keys'] ?? [];
        $this->assertIsArray($list);

        $result = [];
        foreach ($list as $uniqueKey) {
            $this->assertIsArray($uniqueKey);
            $result[] = $this->stringList($uniqueKey['columns'] ?? null);
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        $this->assertIsArray($value);

        $result = [];
        foreach ($value as $item) {
            $this->assertIsString($item);
            $result[] = $item;
        }

        return $result;
    }

    /**
     * @return array<string, list<string>>
     */
    private function dictionaryItemCodes(PackManifest $manifest): array
    {
        $result = [];

        foreach ($manifest->dictionaries() as $dictionary) {
            $code = $dictionary['code'] ?? null;
            $this->assertIsString($code);
            $items = $dictionary['items'] ?? null;
            $this->assertIsArray($items);

            $itemCodes = [];
            foreach ($items as $item) {
                $this->assertIsArray($item);
                $itemCode = $item['code'] ?? null;
                $this->assertIsString($itemCode);
                $itemCodes[] = $itemCode;
            }

            $result[$code] = $itemCodes;
        }

        return $result;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function codingRulesByKey(PackManifest $manifest): array
    {
        $result = [];

        foreach ($manifest->codingRules() as $rule) {
            $key = $rule['key'] ?? null;
            $this->assertIsString($key);
            $result[$key] = $rule;
        }

        return $result;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function statesByCode(PackManifest $manifest): array
    {
        $list = $manifest->states()['states'] ?? null;
        $this->assertIsArray($list);

        $result = [];
        foreach ($list as $state) {
            $this->assertIsArray($state);
            $code = $state['code'] ?? null;
            $this->assertIsString($code);
            /** @var array<string, mixed> $state */
            $result[$code] = $state;
        }

        return $result;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function transitionsByCode(PackManifest $manifest): array
    {
        $list = $manifest->states()['transitions'] ?? null;
        $this->assertIsArray($list);

        $result = [];
        foreach ($list as $transition) {
            $this->assertIsArray($transition);
            $code = $transition['code'] ?? null;
            $this->assertIsString($code);
            /** @var array<string, mixed> $transition */
            $result[$code] = $transition;
        }

        return $result;
    }
}
