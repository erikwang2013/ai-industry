<?php

namespace Tests\Feature;

use App\Domain\Dashboard\DashboardDefinitionLoader;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackManifestHydrator;
use App\Domain\Pack\PackUpgradePreviewer;
use App\Domain\Pack\PackUpgradeService;
use App\Domain\Pack\TenantOverrideService;
use App\Domain\Pack\TenantOverrideValidator;
use App\Models\DictionaryItem;
use App\Models\OperationLog;
use App\Models\PackInstalledDefinition;
use App\Models\PackOperationRecord;
use App\Models\PackRegistry;
use App\Models\TenantPackOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PackUpgradeFixtures;
use Tests\TestCase;

class OverrideServiceTest extends TestCase
{
    use PackUpgradeFixtures;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->cleanupWizardSchemas();
        $this->cleanupPackUpgradeFixtures();
        parent::tearDown();
    }

    private function service(): TenantOverrideService
    {
        return $this->app->make(TenantOverrideService::class);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function approve(int $tenantId, array $input): TenantPackOverride
    {
        $service = $this->service();
        $row = $service->create($tenantId, $input, 1);
        $service->submit($tenantId, $row->id, 1);

        return $service->approve($tenantId, $row->id, 1);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function expectForbidden(int $tenantId, string $type, string $target, array $payload): void
    {
        try {
            $this->service()->create($tenantId, [
                'override_type' => $type,
                'target_ref' => $target,
                'override_json' => $payload,
            ], 1);
            $this->fail("Expected forbidden override [{$type}:{$target}]");
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_OVERRIDE_FORBIDDEN, $error->errorCode);
            $this->assertSame(422, $error->httpStatus);
            $this->assertNotEmpty($error->issues);
        }
    }

    public function test_validation_allows_supported_types_and_rejects_forbidden_changes(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $validator = $this->app->make(TenantOverrideValidator::class);
        $registry = PackRegistry::query()->where('pack_id', 'MOLD')->where('version', '1.0.0')->firstOrFail();
        $manifest = PackManifestHydrator::hydrate($registry);

        $allowed = [
            ['field', 'mold_project.priority', ['label' => '优先级', 'visible' => true]],
            ['field', 'mold_project.new_note', ['type' => 'string', 'label' => '备注2']],
            ['enum', 'MOLD.project_status', ['labels' => ['designing' => '设计中2'], 'add_items' => [['code' => 'trial', 'label' => '试产']]]],
            ['form', 'F1', ['title' => '新表单', 'labels' => ['remark' => '说明'], 'hidden_fields' => ['remark'], 'field_order' => ['name', 'remark']]],
            ['automation', 'A1', ['name' => '通知2', 'description' => 'desc']],
            ['agent', 'G1', ['name' => '助手2', 'description' => 'd', 'prompt' => '请总结模具项目']],
            ['dashboard', 'DB1', ['name' => '看板2', 'widgets' => [['key' => 'w1', 'type' => 'table', 'title' => 't', 'query' => ['entity' => 'mold_project', 'count' => 'id']]]]],
        ];
        foreach ($allowed as [$type, $target, $payload]) {
            $this->assertSame([], $validator->validate($type, $target, $payload, $manifest), "{$type}:{$target}");
        }

        $forbidden = [
            ['state_machine', 'mold_project', ['states' => []]],
            ['table', 'mold_project', ['columns' => []]],
            ['field', 'mold_project.id', ['label' => 'x']],
            ['field', 'mold_project.priority', ['label' => 'x', 'states' => []]],
            ['field', 'mold_project.unknown', ['label' => 'x']],
            ['field', 'unknown.priority', ['label' => 'x']],
            ['field', 'mold_project.new_a', ['type' => 'string', 'label' => 'A', 'required' => true]],
            ['field', 'mold_project.new_b', ['type' => 'string', 'label' => 'B', 'unique' => true]],
            ['field', 'mold_project.new_c', ['type' => 'string', 'label' => 'C', 'ref' => 'sys_user']],
            ['field', 'mold_project.new_d', ['type' => 'enum', 'label' => 'D']],
            ['enum', 'MOLD.missing', ['labels' => ['x' => 'y']]],
            ['enum', 'MOLD.project_status', ['add_items' => [['code' => 'designing', 'label' => 'dup']]]],
            ['enum', 'MOLD.project_status', ['labels' => ['nope' => 'x']]],
            ['enum', 'MOLD.project_status', ['add_items' => [['code' => 'raw', 'label' => 'x', 'sql' => 'drop']]]],
            ['form', 'F1', ['hidden_fields' => ['name']]],
            ['form', 'F1', ['hidden_fields' => ['unknown']]],
            ['form', 'F1', ['labels' => ['unknown' => 'x']]],
            ['form', 'F1', ['transitions' => []]],
            ['form', 'F1.bad_aspect', ['title' => 'x']],
            ['form', 'F9', ['title' => 'x']],
            ['automation', 'A9', ['name' => 'x']],
            ['automation', 'A1', ['write_tools' => ['x']]],
            ['agent', 'G9', ['name' => 'x']],
            ['agent', 'G1', ['prompt' => '../secret.md']],
            ['agent', 'G1', ['write_tools' => ['update_ai_field']]],
            ['dashboard', 'DB9', ['name' => 'x']],
            ['dashboard', 'DB1', ['widgets' => [['key' => 'w', 'query' => ['entity' => 'mold_project', 'raw_sql' => 'select 1']]]]],
            ['dashboard', 'DB1', ['widgets' => [['key' => 'w', 'query' => ['entity' => 'nope']]]]],
            ['dashboard', 'DB1', ['widgets' => [['key' => 'w', 'query' => ['entity' => 'mold_project'], 'sql' => 'x']]]],
            ['dashboard', 'DB1', ['roles' => ['bad role!']]],
        ];
        foreach ($forbidden as [$type, $target, $payload]) {
            $issues = $validator->validate($type, $target, $payload, $manifest);
            $this->assertNotSame([], $issues, "Expected rejection for {$type}:{$target}");
        }

        $this->expectForbidden($tenant->id, 'state_machine', 'mold_project', ['states' => []]);
        $this->expectForbidden($tenant->id, 'field', 'mold_project.id', ['label' => 'x']);
        $this->expectForbidden($tenant->id, 'dashboard', 'DB1', ['widgets' => [['key' => 'w', 'query' => ['entity' => 'mold_project', 'raw_sql' => 'select 1']]]]);

        PackInstalledDefinition::query()->where('tenant_id', $tenant->id)->where('def_type', 'dashboard')->where('code', 'DB1')->delete();
        $this->expectForbidden($tenant->id, 'dashboard', 'DB1', ['name' => 'x']);
    }

    public function test_crud_workflow_status_rules_and_audit(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $service = $this->service();
        $input = ['override_type' => 'field', 'target_ref' => 'mold_project.priority', 'override_json' => ['label' => '优先级1']];

        $row = $service->create($tenant->id, $input, 1);
        $this->assertSame('draft', $row->status);
        $this->assertSame(1, $row->version);
        $this->assertSame($tenant->id, $row->tenant_id);
        $this->assertSame('MOLD', $row->pack_id);
        $this->assertSame(1, OperationLog::query()->where('action', 'pack.override.create')->count());

        try {
            $service->create($tenant->id, $input, 1);
            $this->fail('Expected duplicate conflict');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_OVERRIDE_CONFLICT, $error->errorCode);
            $this->assertSame(409, $error->httpStatus);
        }

        $updated = $service->update($tenant->id, $row->id, ['override_json' => ['label' => '优先级2']], 1);
        $this->assertSame('优先级2', $updated->override_json['label'] ?? null);
        $submitted = $service->submit($tenant->id, $row->id, 1);
        $this->assertSame('pending_approval', $submitted->status);
        $edited = $service->update($tenant->id, $row->id, ['override_json' => ['label' => '优先级3']], 1);
        $this->assertSame('draft', $edited->status);
        $service->submit($tenant->id, $row->id, 1);
        $rejected = $service->reject($tenant->id, $row->id, 1);
        $this->assertSame('draft', $rejected->status);

        $service->submit($tenant->id, $row->id, 1);
        $effective = $service->approve($tenant->id, $row->id, 5);
        $this->assertSame('effective', $effective->status);
        $this->assertSame(5, $effective->approved_by);
        $this->assertNotNull($effective->effective_at);

        try {
            $service->deleteDraft($tenant->id, $row->id, 1);
            $this->fail('Expected effective delete rejection');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_OVERRIDE_CONFLICT, $error->errorCode);
        }

        $second = $service->create($tenant->id, ['override_type' => 'field', 'target_ref' => 'mold_project.priority', 'override_json' => ['label' => 'v2']], 1);
        $this->assertSame(2, $second->version);
        $this->assertSame('draft', $second->status);
        $service->deleteDraft($tenant->id, $second->id, 1);
        $this->assertNull(TenantPackOverride::query()->find($second->id));
        $this->assertSame(1, OperationLog::query()->where('action', 'pack.override.delete')->count());

        $listed = $service->list($tenant->id, 'field', 'effective');
        $this->assertCount(1, $listed);
        $this->assertSame($row->id, $listed[0]['id']);
        $this->assertSame($row->id, $service->find($tenant->id, $row->id)->id);

        $other = $this->wizardTenant();
        foreach ([fn () => $service->find($other->id, $row->id), fn () => $service->find($tenant->id, 999999)] as $call) {
            try {
                $call();
                $this->fail('Expected override not found');
            } catch (PackInstallException $error) {
                $this->assertSame(PackInstallException::PACK_OVERRIDE_NOT_FOUND, $error->errorCode);
                $this->assertSame(404, $error->httpStatus);
            }
        }

        try {
            $service->create(999999, $input, 1);
            $this->fail('Expected tenant not found');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_NOT_FOUND, $error->errorCode);
        }
        $this->expectForbidden($tenant->id, 'enum', 'MOLD.project_status', ['labels' => ['designing' => 'x'], 'sql' => 'drop']);
    }

    public function test_enum_effects_approve_supersede_and_rollback_previous_version(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $service = $this->service();
        $v1 = $this->approve($tenant->id, [
            'override_type' => 'enum',
            'target_ref' => 'MOLD.project_status',
            'override_json' => [
                'labels' => ['designing' => '设计中(租户)'],
                'add_items' => [['code' => 'trial', 'label' => '试产', 'sort' => 8]],
            ],
        ]);
        $label = DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'designing')->firstOrFail();
        $this->assertSame('设计中(租户)', $label->item_label);
        $trial = DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'trial')->firstOrFail();
        $this->assertSame('试产', $trial->item_label);
        $this->assertSame('enabled', $trial->status);
        $this->assertSame('tenant_override', $trial->source);
        $this->assertSame(8, (int) $trial->sort);
        $this->assertSame('effective', $v1->status);

        $v2 = $this->approve($tenant->id, [
            'override_type' => 'enum',
            'target_ref' => 'MOLD.project_status',
            'override_json' => [
                'labels' => ['designing' => '设计中(v2)'],
                'add_items' => [['code' => 'trial2', 'label' => '试产2']],
            ],
        ]);
        $this->assertSame('rolled_back', $v1->refresh()->status);
        $this->assertSame('effective', $v2->status);
        $this->assertSame('设计中(v2)', DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'designing')->value('item_label'));
        $this->assertSame(1, DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'trial2')->count());

        $result = $service->rollback($tenant->id, $v2->id, 2);
        $this->assertSame($v1->id, $result['restored_override_id']);
        $this->assertSame('rolled_back', $result['override']->status);
        $this->assertSame('effective', $v1->refresh()->status);
        $this->assertSame('设计中(租户)', DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'designing')->value('item_label'));
        $this->assertSame(0, DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'trial2')->count());
        $this->assertSame(1, DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'trial')->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'pack.override.rollback')->count());

        // Rows with references are disabled instead of deleted on revert.
        TenantPackOverride::query()->where('tenant_id', $tenant->id)->update(['status' => 'rolled_back', 'effective_at' => null]);
        DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'trial')->update(['referenced_count' => 3]);
        $v1->refresh();
        $v1->status = 'effective';
        $v1->effective_at = now();
        $v1->save();
        $service->rollback($tenant->id, $v1->id, 2);
        $trial = DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'trial')->first();
        $this->assertNotNull($trial);
        $this->assertSame('disabled', $trial->status);
    }

    public function test_enum_approval_conflicts_when_item_created_after_validation(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $service = $this->service();
        $row = $service->create($tenant->id, [
            'override_type' => 'enum',
            'target_ref' => 'MOLD.project_status',
            'override_json' => ['add_items' => [['code' => 'manual_item', 'label' => '手工']]],
        ], 1);
        $service->submit($tenant->id, $row->id, 1);
        DictionaryItem::create([
            'tenant_id' => $tenant->id,
            'dict_code' => 'MOLD.project_status',
            'item_code' => 'manual_item',
            'item_label' => '已有',
            'sort' => 99,
            'status' => 'enabled',
            'source' => 'base',
            'pack_id' => null,
            'referenced_count' => 0,
        ]);

        try {
            $service->approve($tenant->id, $row->id, 1);
            $this->fail('Expected enum item conflict');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_OVERRIDE_CONFLICT, $error->errorCode);
            $this->assertSame(409, $error->httpStatus);
        }
    }

    public function test_effective_definition_merge_for_dashboard_form_agent_and_field(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $service = $this->service();

        $this->approve($tenant->id, [
            'override_type' => 'dashboard',
            'target_ref' => 'DB1',
            'override_json' => ['name' => '租户看板', 'description' => '自定义描述'],
        ]);
        $baseDashboard = ['code' => 'DB1', 'name' => '项目概览', 'roles' => ['R1'], 'layout' => [], 'widgets' => [['key' => 'w1', 'type' => 'statistic', 'title' => 't', 'query' => ['entity' => 'mold_project', 'count' => 'id']]]];
        $mergedDashboard = $service->effectiveDefinition($tenant->id, 'dashboard', 'DB1', $baseDashboard, 'MOLD');
        $this->assertSame('租户看板', $mergedDashboard['name']);
        $this->assertSame('自定义描述', $mergedDashboard['description']);
        $this->assertSame($baseDashboard['widgets'], $mergedDashboard['widgets']);

        $this->approve($tenant->id, [
            'override_type' => 'form',
            'target_ref' => 'F1',
            'override_json' => ['title' => '自定义表单', 'labels' => ['remark' => '说明'], 'hidden_fields' => ['remark']],
        ]);
        $this->approve($tenant->id, [
            'override_type' => 'field',
            'target_ref' => 'mold_project.priority',
            'override_json' => ['label' => '重要程度', 'visible' => true],
        ]);
        $baseForm = ['code' => 'F1', 'name' => '模具项目表单', 'entity' => 'mold_project'];
        $mergedForm = $service->effectiveDefinition($tenant->id, 'form', 'F1', $baseForm, 'MOLD');
        $this->assertSame('自定义表单', $mergedForm['title']);
        $this->assertSame(['remark' => '说明'], $mergedForm['labels']);
        $this->assertSame(['priority' => ['label' => '重要程度', 'visible' => true]], $mergedForm['field_overrides']);

        $this->approve($tenant->id, [
            'override_type' => 'agent',
            'target_ref' => 'G1',
            'override_json' => ['name' => '租户助手', 'prompt' => '总结项目'],
        ]);
        $mergedAgent = $service->effectiveDefinition($tenant->id, 'agent', 'G1', ['code' => 'G1', 'name' => '项目周报助手', 'prompt' => 'old'], 'MOLD');
        $this->assertSame('租户助手', $mergedAgent['name']);
        $this->assertSame('总结项目', $mergedAgent['prompt']);

        $this->approve($tenant->id, [
            'override_type' => 'automation',
            'target_ref' => 'A1',
            'override_json' => ['description' => '租户通知描述'],
        ]);
        $mergedAutomation = $service->effectiveDefinition($tenant->id, 'automation', 'A1', ['code' => 'A1', 'name' => '项目启动通知'], 'MOLD');
        $this->assertSame('租户通知描述', $mergedAutomation['description']);
        $this->assertSame('项目启动通知', $mergedAutomation['name']);

        $draft = $service->create($tenant->id, [
            'override_type' => 'dashboard',
            'target_ref' => 'DB1',
            'override_json' => ['name' => '草稿不应合并'],
        ], 1);
        $this->assertSame('draft', $draft->status);
        $this->assertSame('租户看板', $service->effectiveDefinition($tenant->id, 'dashboard', 'DB1', $baseDashboard, 'MOLD')['name']);

        $other = $this->wizardTenant();
        $this->assertSame('项目概览', $service->effectiveDefinition($other->id, 'dashboard', 'DB1', $baseDashboard, 'MOLD')['name']);

        $loader = $this->app->make(DashboardDefinitionLoader::class);
        $loaded = $loader->find($tenant->id, 'DB1');
        $this->assertSame('租户看板', $loaded['name']);
        $this->assertSame('DB1', $loaded['code']);
        $this->assertSame('MOLD', $loaded['pack_id']);
        $this->assertNotEmpty($loaded['widgets']);
    }

    public function test_upgrade_preview_blocks_incompatible_effective_override_and_warns_on_draft(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishMoldUpgradeFixture(false, true);
        $service = $this->service();
        $effective = $this->approve($tenant->id, [
            'override_type' => 'enum',
            'target_ref' => 'MOLD.project_status',
            'override_json' => ['labels' => ['cancelled' => '已作废(租户)']],
        ]);
        $draft = $service->create($tenant->id, [
            'override_type' => 'enum',
            'target_ref' => 'MOLD.project_status',
            'override_json' => ['labels' => ['cancelled' => '草稿标签']],
        ], 1);
        $this->assertSame('draft', $draft->status);

        $report = $this->app->make(PackUpgradePreviewer::class)->preview($tenant->id);
        $this->assertFalse($report['compatible']);
        $this->assertSame(2, $report['overrides']['checked']);
        $this->assertFalse($report['overrides']['compatible']);
        $this->assertCount(1, $report['overrides']['incompatible']);
        $this->assertSame($effective->id, $report['overrides']['incompatible'][0]['id']);
        $this->assertCount(1, $report['overrides']['warnings']);
        $this->assertSame($draft->id, $report['overrides']['warnings'][0]['id']);
        $this->assertStringContainsString('Override', implode("\n", $report['conflicts']));
        $warningCodes = array_column($report['risks'], 'code');
        $this->assertContains('override_warning', $warningCodes);
        $this->assertContains('dictionary_item_removed', $warningCodes);

        try {
            $this->app->make(PackUpgradeService::class)->upgrade($tenant->id, null, 'upg-ov-block-'.bin2hex(random_bytes(4)), 1);
            $this->fail('Expected PACK_INCOMPATIBLE');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_INCOMPATIBLE, $error->errorCode);
        }
        $this->assertSame(0, PackOperationRecord::query()->where('tenant_id', $tenant->id)->where('op_type', 'upgrade')->count());

        $service->rollback($tenant->id, $effective->id, 1);

        $afterReport = $this->app->make(PackUpgradePreviewer::class)->preview($tenant->id);
        $this->assertTrue($afterReport['compatible'], implode("\n", $afterReport['conflicts']));
        $this->assertSame(1, $afterReport['overrides']['checked']);
        $this->assertCount(1, $afterReport['overrides']['warnings']);
        $this->assertContains('override_warning', array_column($afterReport['risks'], 'code'));

        $record = $this->app->make(PackUpgradeService::class)->upgrade($tenant->id, null, 'upg-ov-ok-'.bin2hex(random_bytes(4)), 1);
        $this->assertSame('succeeded', $record->status);
        $this->assertSame(1, DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'on_hold')->where('item_label', '暂缓')->count());
        $this->assertSame($draft->id, TenantPackOverride::query()->where('tenant_id', $tenant->id)->where('status', 'draft')->value('id'));
        $this->assertSame('rolled_back', $effective->refresh()->status);
    }
}
