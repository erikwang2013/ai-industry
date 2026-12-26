<?php

namespace Tests\Feature;

use App\Domain\Config\DictionaryService;
use App\Domain\Form\ActionHandler;
use App\Domain\Form\ActionRegistry;
use App\Domain\Form\ConditionEvaluator;
use App\Domain\Form\FormService;
use App\Domain\Form\FormValidationException;
use App\Domain\Pack\PackInstaller;
use App\Domain\Pack\PackPublisher;
use App\Domain\Pack\SqlNaming;
use App\Models\DictionaryItem;
use App\Models\PackInstalledDefinition;
use App\Models\PackRegistry;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\TenantPackBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\FormTestKit;
use Tests\TestCase;

require_once __DIR__.'/../Support/FormTestKit.php';

class FormServiceTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<int> */
    private array $tenantIds = [];

    private SysTenant $tenant;

    private SysUser $r1;

    private SysUser $r2;

    private SysUser $r3;

    private TenantPackBinding $binding;

    private FormService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = FormTestKit::createTenant();
        $this->tenantIds[] = $this->tenant->id;
        $id = $this->tenant->id;
        PackRegistry::create([
            'pack_id' => 'DEMO', 'version' => '1.0.0', 'name' => 'Demo Pack',
            'core_version_range' => '>=1.0.0 <2.0.0',
            'manifest' => ['files' => ['entities' => ['entities' => FormTestKit::demoEntities()]]],
            'manifest_checksum' => str_repeat('a', 64), 'status' => 'published', 'counts' => [], 'published_at' => now(),
        ]);
        $this->binding = TenantPackBinding::create([
            'tenant_id' => $id, 'pack_id' => 'DEMO', 'pack_version' => '1.0.0',
            'binding_status' => 'active', 'schema_name' => 'tenant_'.$id,
            'installed_at' => now(), 'activated_at' => now(),
        ]);
        PackInstalledDefinition::create([
            'tenant_id' => $id, 'pack_id' => 'DEMO', 'pack_version' => '1.0.0', 'def_type' => 'form',
            'code' => 'F1', 'body_json' => FormTestKit::demoForm(), 'checksum' => str_repeat('b', 64),
        ]);
        foreach (FormTestKit::dictionaryItems() as [$code, $label, $sort, $status]) {
            DictionaryItem::create([
                'tenant_id' => $id, 'dict_code' => 'DEMO.status', 'item_code' => $code,
                'item_label' => $label, 'sort' => $sort, 'status' => $status, 'source' => 'tenant_override',
            ]);
        }
        [$this->r1] = FormTestKit::createUserWithRole($this->tenant, 'domain_admin', [
            'role_code' => 'R1', 'permissions' => ['forms' => ['F1' => ['submit', 'save_draft', 'approve']]],
        ]);
        [$this->r2] = FormTestKit::createUserWithRole($this->tenant, 'operator', [
            'role_code' => 'R2', 'permissions' => ['forms' => ['F1']],
        ]);
        [$this->r3] = FormTestKit::createUserWithRole($this->tenant, 'domain_admin', [
            'role_code' => 'R3', 'permissions' => ['forms' => ['F1' => ['*']]],
        ]);
        FormTestKit::createDemoTable($id);
        $this->service = $this->app->make(FormService::class);
    }

    protected function tearDown(): void
    {
        FormTestKit::dropTenantSchemas($this->tenantIds);
        parent::tearDown();
    }

    public function test_schema_merges_entity_fields_overrides_components_and_dictionaries(): void
    {
        $schema = $this->service->schema($this->tenant->id, 'F1');
        $this->assertSame(['F1', 'Demo Form', 'demo_item', 'demo_item', 'tenant_'.$this->tenant->id, 'id', 'edit'], [$schema['code'], $schema['name'], $schema['entity'], $schema['entity_table'], $schema['schema_name'], $schema['primary_key'], $schema['mode']]);
        $this->assertSame(['title', ['columns' => 2], ['R1', 'R2'], 'automation:DESIGN', 'POST /api/v1/demo'], [$schema['title_field'], $schema['layout'], $schema['roles'], $schema['on_submit'], $schema['submit_api']]);
        $this->assertEquals(['F1.note' => ['field' => 'active', 'op' => 'eq', 'value' => true]], $schema['visible_when']);
        $this->assertSame([['field' => 'end_date', 'rule' => 'date_order:start_date']], $schema['validations']);
        $this->assertSame([['rule' => 'price_non_negative', 'expr' => 'price >= 0'], ['rule' => 'plan_finish_gte_plan_start', 'expr' => 'plan_finish >= plan_start']], $schema['entity_validations']);
        /** @var list<array{key: string, title: string, fields: list<string>}> $sections */
        $sections = $schema['sections'];
        $this->assertSame([['key' => 'base', 'title' => '基本信息'], ['key' => 'advanced', 'title' => '高级'], ['total', 'secret', 'id']], [['key' => $sections[0]['key'], 'title' => $sections[0]['title']], ['key' => $sections[1]['key'], 'title' => $sections[1]['title']], $sections[1]['fields']]);
        /** @var array<string, array<string, mixed>> $fields */
        $fields = $schema['fields'];
        $this->assertSame([
            'code', 'title', 'qty', 'count', 'price', 'active', 'status', 'level', 'mode', 'reason', 'note',
            'start_date', 'end_date', 'plan_start', 'plan_finish', 'owner_ref', 'parent_ref', 'file_id', 'meta', 'closed_at',
            'total', 'secret', 'id',
        ], array_keys($fields));
        $expectations = [
            ['code', 'rules', ['regex:/^(A|B)-\d+$/', 'length:8']], ['code', 'required', true], ['code', 'unique', true],
            ['title', 'label', '标题'], ['title', 'rules', ['max:5']], ['count', 'rules', ['min:1', 'max:100']],
            ['qty', 'component', 'number'], ['active', 'component', 'switch'], ['status', 'rules', ['dictionary_enabled']],
            ['status', 'component', 'select'], ['status', 'help', '选择状态'], ['status', 'dictionary', 'DEMO.status'],
            ['status', 'options', [['code' => 'draft', 'label' => '草稿'], ['code' => 'paused', 'label' => '暂停'], ['code' => 'done', 'label' => '完成']]],
            ['level', 'values', ['low', 'normal', 'high']], ['level', 'component', 'select'],
            ['note', 'component', 'textarea'],
            ['reason', 'required', true], ['reason', 'label', '原因'],
            ['start_date', 'component', 'date_picker'], ['closed_at', 'component', 'datetime_picker'],
            ['owner_ref', 'component', 'user_select'], ['parent_ref', 'component', 'remote_select'],
            ['file_id', 'component', 'upload'], ['meta', 'component', 'json_editor'],
            ['total', 'component', 'computed'], ['total', 'type', 'computed'], ['total', 'readonly', true], ['total', 'rules', []],
            ['secret', 'roles', ['R1']], ['id', 'type', 'bigint'], ['id', 'readonly', true], ['id', 'system', true],
        ];
        foreach ($expectations as [$key, $property, $expected]) {
            $this->assertSame($expected, $fields[$key][$property], $key.'.'.$property);
        }
        $this->assertEquals(['field' => 'active', 'op' => 'eq', 'value' => true], $fields['note']['visible_when']);
        $this->assertEquals(['field' => 'status', 'op' => 'in', 'value' => ['paused', 'completed']], $fields['reason']['visible_when']);
        /** @var list<array<string, mixed>> $actions */
        $actions = $schema['actions'];
        $this->assertSame(['submit', 'save_draft', 'approve'], array_column($actions, 'code'));
        $this->assertSame(['submit', 'draft', 'custom'], array_column($actions, 'type'));
        $this->assertSame(['form:F1:submit', 'form:F1:save_draft', 'form:F1:approve'], array_column($actions, 'permission'));
        $this->assertSame('提交', $actions[0]['label']);
    }

    public function test_schema_crops_fields_and_actions_by_roles_and_rejects_form_role(): void
    {
        $schemaR1 = $this->service->schema($this->tenant->id, 'F1', $this->r1);
        /** @var array<string, array<string, mixed>> $fieldsR1 */
        $fieldsR1 = $schemaR1['fields'];
        /** @var list<array<string, mixed>> $actionsR1 */
        $actionsR1 = $schemaR1['actions'];
        $this->assertArrayHasKey('secret', $fieldsR1);
        $this->assertSame(['submit', 'save_draft', 'approve'], array_column($actionsR1, 'code'));

        $schemaR2 = $this->service->schema($this->tenant->id, 'F1', $this->r2);
        /** @var array<string, array<string, mixed>> $fieldsR2 */
        $fieldsR2 = $schemaR2['fields'];
        /** @var list<array{key: string, fields: list<string>}> $sectionsR2 */
        $sectionsR2 = $schemaR2['sections'];
        /** @var list<array<string, mixed>> $actionsR2 */
        $actionsR2 = $schemaR2['actions'];
        $this->assertArrayNotHasKey('secret', $fieldsR2);
        $this->assertArrayHasKey('total', $fieldsR2);
        $this->assertSame(['total', 'id'], $sectionsR2[1]['fields']);
        $this->assertSame(['submit'], array_column($actionsR2, 'code'));

        $denied = FormTestKit::expectForbidden($this, fn () => $this->service->schema($this->tenant->id, 'F1', $this->r3));
        $this->assertSame('form_role_denied', $denied->reason);
    }

    public function test_schema_reports_missing_tenant_form_binding_registry_and_entity(): void
    {
        FormTestKit::expectFormError($this, 'TENANT_NOT_FOUND', 404, fn () => $this->service->schema(0, 'F1'));
        FormTestKit::expectFormError($this, 'TENANT_NOT_FOUND', 404, fn () => $this->service->schema(99999999, 'F1'));
        FormTestKit::expectFormError($this, 'FORM_NOT_FOUND', 404, fn () => $this->service->schema($this->tenant->id, 'NOPE'));
        $other = FormTestKit::createTenant();
        $this->tenantIds[] = $other->id;
        $denied = FormTestKit::expectForbidden($this, fn () => $this->service->schema($this->tenant->id, 'F1', FormTestKit::createUser($other)));
        $this->assertSame('tenant_mismatch', $denied->reason);
        $terminated = FormTestKit::createTenant(['status' => 'terminated']);
        $this->tenantIds[] = $terminated->id;
        FormTestKit::expectFormError($this, 'TENANT_TERMINATED', 403, fn () => $this->service->schema($terminated->id, 'F1'));

        $this->binding->update(['binding_status' => 'archived']);
        FormTestKit::expectFormError($this, 'PACK_BINDING_MISSING', 422, fn () => $this->service->schema($this->tenant->id, 'F1'));
        $this->binding->update(['binding_status' => 'active']);
        $form = PackInstalledDefinition::query()
            ->where('tenant_id', $this->tenant->id)->where('def_type', 'form')->where('code', 'F1')->firstOrFail();
        $body = $form->body_json;
        $body['entity'] = 'missing_entity';
        $form->update(['body_json' => $body]);
        FormTestKit::expectFormError($this, 'FORM_ENTITY_NOT_FOUND', 422, fn () => $this->service->schema($this->tenant->id, 'F1'));
        $body['entity'] = 'demo_item';
        $form->update(['body_json' => $body]);
        PackRegistry::query()->where('pack_id', 'DEMO')->delete();
        FormTestKit::expectFormError($this, 'PACK_REGISTRY_MISSING', 422, fn () => $this->service->schema($this->tenant->id, 'F1'));
    }

    public function test_validation_accepts_clean_input_and_drops_hidden_fields(): void
    {
        $input = FormTestKit::validInput(['reason' => '隐藏值']);
        $result = $this->service->validate($this->r1, 'F1', $input);
        $this->assertTrue($result->passes());
        $this->assertFalse($result->fails());
        $this->assertSame([], $result->errors());
        $this->assertSame(['reason'], $result->hiddenFields());
        $expected = $input;
        unset($expected['reason']);
        $this->assertSame($expected, $result->data());
        $this->assertSame(['valid' => true, 'data' => $expected, 'errors' => [], 'hidden_fields' => ['reason']], $result->toArray());
        $this->assertSame($result, $result->throwIfFails());
    }

    public function test_validation_rejects_unknown_fields_and_invalid_types_and_rules(): void
    {
        $unknown = $this->service->validate($this->r1, 'F1', ['bogus' => 'x', 'tenant_id' => 5, 'total' => '1', 'id' => 9]);
        $this->assertFalse($unknown->passes());
        $this->assertStringContainsString('not part of form', $unknown->errors()['bogus'][0]);
        $this->assertStringContainsString('read-only', $unknown->errors()['total'][0]);
        foreach (['tenant_id', 'id'] as $field) {
            $this->assertArrayHasKey($field, $unknown->errors());
        }
        $this->assertSame([], $unknown->data());
        $missing = FormTestKit::validInput();
        unset($missing['code'], $missing['title'], $missing['qty'], $missing['status']);
        $required = $this->service->validate($this->r1, 'F1', $missing);
        foreach (['code', 'title', 'qty', 'status'] as $field) {
            $this->assertStringContainsString('required', $required->errors()[$field][0]);
        }
        $this->assertArrayNotHasKey('title', $required->data());
        foreach (FormTestKit::invalidCases() as [$override, $field, $needle]) {
            $res = $this->service->validate($this->r1, 'F1', FormTestKit::validInput($override));
            $this->assertArrayHasKey($field, $res->errors(), $field.' '.json_encode($override));
            $this->assertStringContainsString($needle, $res->errors()[$field][0], $field.' '.json_encode($override));
        }
    }

    public function test_dictionary_linkage_handles_enabled_disabled_and_historical_values(): void
    {
        $this->assertTrue($this->service->validate($this->r1, 'F1', FormTestKit::validInput(['status' => 'draft']))->passes());
        $unknown = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['status' => 'ghost']));
        $this->assertStringContainsString('not in dictionary', $unknown->errors()['status'][0]);
        $disabled = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['status' => 'legacy']));
        $this->assertStringContainsString('disabled in dictionary', $disabled->errors()['status'][0]);
        $historical = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['status' => 'legacy']), ['status' => 'legacy']);
        $this->assertTrue($historical->passes());
        $this->assertSame('legacy', $historical->data()['status']);
        $this->assertTrue($this->service->validate($this->r1, 'F1', FormTestKit::validInput(['status' => 'done']), ['status' => 'legacy'])->passes());
        $leftDisabled = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['status' => 'legacy']), ['status' => 'draft']);
        $this->assertArrayHasKey('status', $leftDisabled->errors());

        $other = FormTestKit::createTenant();
        $this->tenantIds[] = $other->id;
        DictionaryItem::create([
            'tenant_id' => $other->id, 'dict_code' => 'DEMO.status', 'item_code' => 'ghost',
            'item_label' => '幽灵', 'sort' => 1, 'status' => 'enabled', 'source' => 'tenant_override',
        ]);
        $isolated = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['status' => 'ghost']));
        $this->assertStringContainsString('not in dictionary', $isolated->errors()['status'][0]);
        $inline = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['level' => 'urgent']));
        $this->assertStringContainsString('must be one of: low, normal, high', $inline->errors()['level'][0]);
    }

    public function test_unique_lookup_uses_tenant_schema_isolation_and_handles_missing_table(): void
    {
        $schemaName = 'tenant_'.$this->tenant->id;
        $rowId = (int) DB::table($schemaName.'.demo_item')->insertGetId(['tenant_id' => $this->tenant->id, 'code' => 'A-1']);
        DB::table($schemaName.'.demo_item')->insert(['tenant_id' => 987654321, 'code' => 'A-2']);
        $duplicate = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['code' => 'A-1']));
        $this->assertStringContainsString('already exists', $duplicate->errors()['code'][0]);
        $this->assertTrue($this->service->validate($this->r1, 'F1', FormTestKit::validInput(['code' => 'A-2']))->passes());
        $this->assertTrue($this->service->validate($this->r1, 'F1', FormTestKit::validInput(['code' => 'A-3']))->passes());
        $this->assertTrue($this->service->validate($this->r1, 'F1', FormTestKit::validInput(['code' => 'A-1']), ['id' => $rowId])->passes());
        $otherRow = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['code' => 'A-1']), ['id' => $rowId + 100]);
        $this->assertArrayHasKey('code', $otherRow->errors());
        DB::statement('drop table "'.$schemaName.'".'.SqlNaming::quote(SqlNaming::physicalTable('demo_item')));
        FormTestKit::expectFormError($this, 'FORM_TABLE_MISSING', 422, fn () => $this->service->validate(
            $this->r1, 'F1', FormTestKit::validInput(['code' => 'A-4']),
        ));
    }

    public function test_conditional_visibility_required_and_existing_record_handling(): void
    {
        $hidden = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['active' => false, 'reason' => 'dropped']));
        $this->assertTrue($hidden->passes());
        $this->assertSame(['reason', 'note'], $hidden->hiddenFields());
        $this->assertArrayNotHasKey('reason', $hidden->data());
        $this->assertArrayNotHasKey('note', $hidden->data());

        $visibleRequired = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['status' => 'paused']));
        $this->assertStringContainsString('required', $visibleRequired->errors()['reason'][0]);
        $this->assertTrue($this->service->validate($this->r1, 'F1', FormTestKit::validInput(['status' => 'paused', 'reason' => '客户原因']))->passes());
        $this->assertTrue($this->service->validate($this->r1, 'F1', FormTestKit::validInput(['status' => 'paused']), ['reason' => '旧原因'])->passes());
        $hiddenBad = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['active' => false, 'note' => ['bad']]));
        $this->assertTrue($hiddenBad->passes());
        $visibleBad = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['active' => true, 'note' => ['bad']]));
        $this->assertArrayHasKey('note', $visibleBad->errors());
        $cleared = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['price' => '', 'active' => false]));
        $this->assertTrue($cleared->passes());
        $this->assertSame('', $cleared->data()['price']);
        $this->assertArrayNotHasKey('note', $cleared->data());
    }

    public function test_cross_field_and_entity_validation_rules_and_error_envelope(): void
    {
        $this->assertTrue($this->service->validate($this->r1, 'F1', FormTestKit::validInput(['plan_start' => '2026-04-10', 'plan_finish' => '2026-04-10']))->passes());
        $reversed = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['start_date' => '2026-03-20', 'end_date' => '2026-03-10']));
        $this->assertStringContainsString('date_order', $reversed->errors()['end_date'][0]);
        $this->assertTrue($this->service->validate($this->r1, 'F1', FormTestKit::validInput(['start_date' => null, 'end_date' => '2020-01-01']))->passes());
        $existingStartInput = FormTestKit::validInput(['end_date' => '2026-01-01']);
        unset($existingStartInput['start_date']);
        $existingStart = $this->service->validate($this->r1, 'F1', $existingStartInput, ['start_date' => '2026-02-01']);
        $this->assertArrayHasKey('end_date', $existingStart->errors());

        $planReversed = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['plan_start' => '2026-04-10', 'plan_finish' => '2026-04-01']));
        $this->assertStringContainsString('greater than or equal', $planReversed->errors()['plan_finish'][0]);
        $this->assertTrue($this->service->validate($this->r1, 'F1', FormTestKit::validInput(['plan_start' => null, 'plan_finish' => '2020-01-01']))->passes());
        $existingPlanInput = FormTestKit::validInput(['plan_finish' => '2026-03-01']);
        unset($existingPlanInput['plan_start']);
        $existingPlan = $this->service->validate($this->r1, 'F1', $existingPlanInput, ['plan_start' => '2026-04-01']);
        $this->assertArrayHasKey('plan_finish', $existingPlan->errors());

        $negative = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['price' => '-0.01']));
        $this->assertSame('Field [price] failed validation [price_non_negative].', $negative->errors()['price'][0]);
        $this->assertTrue($this->service->validate($this->r1, 'F1', FormTestKit::validInput(['price' => '0']))->passes());
        $this->assertTrue($this->service->validate($this->r1, 'F1', FormTestKit::validInput(['price' => null]))->passes());
        $requiredFields = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['mode' => 'fast', 'count' => null]));
        $this->assertStringContainsString('required', $requiredFields->errors()['count'][0]);

        $invalid = $this->service->validate($this->r1, 'F1', FormTestKit::validInput(['title' => null]));
        $caught = null;
        try {
            $invalid->throwIfFails();
        } catch (FormValidationException $exception) {
            $caught = $exception;
        }
        if (! $caught instanceof FormValidationException) {
            $this->fail('Expected FormValidationException.');
        }
        $this->assertSame(['VALIDATION_FAILED', 422, '表单校验失败'], [$caught->errorCode, $caught->httpStatus, $caught->getMessage()]);
        $this->assertSame($invalid->errors(), $caught->errors);
        $response = $caught->render(Request::create('/api/v1/forms/F1/submit', 'POST'));
        $this->assertSame(422, $response->getStatusCode());
        /** @var array<string, mixed> $payload */
        $payload = $response->getData(true);
        $this->assertSame(['VALIDATION_FAILED', $invalid->errors()], [$payload['code'], $payload['errors']]);
    }

    public function test_condition_evaluator_operators_and_compounds(): void
    {
        $conditions = $this->app->make(ConditionEvaluator::class);
        $context = [
            'status' => 'complete', 'kit' => ['qty' => 3], 'tags' => ['a', 'b'],
            'desc' => 'hello world', 'count' => 10, 'empty' => '',
        ];
        $this->assertTrue($conditions->evaluate(null, $context));
        $this->assertTrue($conditions->evaluate([], $context));
        /** @var list<array{0: mixed, 1: bool}> $cases */
        $cases = FormTestKit::conditionCases();
        foreach ($cases as [$condition, $expected]) {
            $this->assertSame($expected, $conditions->evaluate($condition, $context), json_encode($condition) ?: '');
        }
        FormTestKit::expectFormError($this, 'FORM_CONDITION_INVALID', 422, fn () => $conditions->evaluate(['op' => 'eq', 'value' => 1], $context));
        FormTestKit::expectFormError($this, 'FORM_CONDITION_INVALID', 422, fn () => $conditions->evaluate(['field' => 'x', 'op' => 'wat'], $context));
    }

    public function test_action_registry_resolves_and_authorizes_actions(): void
    {
        $registry = $this->app->make(ActionRegistry::class);
        $submit = $registry->resolveAction('F1', 'submit', $this->tenant->id);
        $this->assertSame(['submit', 'submit', 'form:F1:submit', '提交'], [$submit['code'], $submit['type'], $submit['permission'], $submit['label']]);
        $save = $registry->resolveAction('F1', 'save_draft', $this->tenant->id);
        $this->assertSame(['save_draft', 'draft', 'form:F1:save_draft'], [$save['code'], $save['type'], $save['permission']]);
        $approve = $registry->resolveAction('F1', 'approve', $this->tenant->id);
        $this->assertSame(['approve', 'custom', 'form:F1:approve'], [$approve['code'], $approve['type'], $approve['permission']]);
        FormTestKit::expectFormError($this, 'ACTION_NOT_FOUND', 404, fn () => $registry->resolveAction('F1', 'nope', $this->tenant->id));
        FormTestKit::expectFormError($this, 'FORM_NOT_FOUND', 404, fn () => $registry->resolveAction('NOPE', 'submit', $this->tenant->id));
        FormTestKit::expectFormError($this, 'FORM_ACTION_INVALID', 422, fn () => $registry->register('F1', ['code' => 'Bad Code']));
        $global = $registry->register('F1', ['code' => 'global_action']);
        $this->assertSame(['form:F1:global_action', 'action'], [$global['permission'], $global['type']]);
        $this->assertSame('global_action', $registry->resolveAction('F1', 'global_action')['code']);
        $this->assertSame('submit', $registry->authorizeAction($this->r1, 'F1', 'submit')['code']);
        $this->assertSame('save_draft', $registry->authorizeAction($this->r1, 'F1', 'save_draft')['code']);
        $this->assertSame('approve', $registry->authorizeAction($this->r1, 'F1', 'approve')['code']);
        $this->assertSame('submit', $registry->authorizeAction($this->r2, 'F1', 'submit')['code']);
        $denied = FormTestKit::expectForbidden($this, fn () => $registry->authorizeAction($this->r2, 'F1', 'save_draft'));
        $this->assertSame('permission_missing', $denied->reason);
        $this->assertSame('permission_missing', FormTestKit::expectForbidden($this, fn () => $registry->authorizeAction($this->r2, 'F1', 'approve'))->reason);
    }

    public function test_submit_delegates_to_action_handler_after_authorization_and_validation(): void
    {
        $handler = new class implements ActionHandler
        {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            public function handle(SysUser $user, string $formCode, array $action, array $data, ?string $idempotencyKey): array
            {
                $this->calls[] = [
                    'user_id' => $user->id, 'form_code' => $formCode, 'action_code' => $action['code'],
                    'data' => $data, 'key' => $idempotencyKey,
                ];

                return ['record_id' => 77];
            }
        };
        $this->service->setActionHandler($handler);
        $outcome = $this->service->submit($this->r1, 'F1', FormTestKit::validInput(['reason' => 'dropped']), 'idem-1');
        $this->assertSame(['F1', 'submit', 'form:F1:submit', 'idem-1', ['record_id' => 77]], [
            $outcome['form_code'], $outcome['action']['code'], $outcome['action']['permission'], $outcome['idempotency_key'], $outcome['result'],
        ]);
        $this->assertArrayNotHasKey('reason', $outcome['data']);
        $this->assertCount(1, $handler->calls);
        $this->assertSame([$this->r1->id, 'idem-1', $outcome['data']], [$handler->calls[0]['user_id'], $handler->calls[0]['key'], $handler->calls[0]['data']]);

        $caught = null;
        try {
            $this->service->submit($this->r1, 'F1', FormTestKit::validInput(['title' => null]));
        } catch (FormValidationException $exception) {
            $caught = $exception;
        }
        $this->assertInstanceOf(FormValidationException::class, $caught);
        $this->assertCount(1, $handler->calls);
        FormTestKit::expectForbidden($this, fn () => $this->service->submit($this->r2, 'F1', FormTestKit::validInput(), null, 'approve'));
        $this->assertCount(1, $handler->calls);
        $fresh = $this->app->make(FormService::class);
        FormTestKit::expectFormError($this, 'ACTION_HANDLER_MISSING', 500, fn () => $fresh->submit($this->r1, 'F1', FormTestKit::validInput()));
    }

    public function test_mold_fixture_form_schema_and_validation_round_trip(): void
    {
        $this->app->make(PackPublisher::class)->publish(base_path('tests/Fixtures/packs/mold'), '1.0.0');
        $tenant = FormTestKit::createTenant(['status' => 'provisioning']);
        $this->tenantIds[] = $tenant->id;
        $installer = $this->app->make(PackInstaller::class);
        $installer->install($tenant->id, 'MOLD', null, [], 'form-mold-install', 1);
        $installer->activate($tenant->id, 1);
        $this->assertSame('active', $tenant->refresh()->status);
        $r1 = FormTestKit::createUser($tenant);
        FormTestKit::assignRole($r1, SysRole::query()->where('tenant_id', $tenant->id)->where('role_code', 'R1')->firstOrFail());
        $r2 = FormTestKit::createUser($tenant);
        FormTestKit::assignRole($r2, SysRole::query()->where('tenant_id', $tenant->id)->where('role_code', 'R2')->firstOrFail());

        $schema = $this->service->schema($tenant->id, 'F1', $r2);
        $this->assertSame(
            ['模具项目表单', 'mold_project', 'full', 'POST /api/v1/mold-projects', 'POST /api/v1/mold-projects'],
            [$schema['name'], $schema['entity'], $schema['mode'], $schema['submit_api'], $schema['on_submit']],
        );
        /** @var list<array{title: string}> $sections */
        $sections = $schema['sections'];
        $this->assertSame(['基本信息', '其他'], array_column($sections, 'title'));
        /** @var array<string, array<string, mixed>> $fields */
        $fields = $schema['fields'];
        $this->assertSame(['mold_no', 'name', 'status', 'priority', 'customer_ref', 'due_date', 'ai_summary', 'amount', 'remark'], array_keys($fields));
        $this->assertSame(
            [true, true, true, 'text', 32],
            [$fields['mold_no']['required'], $fields['mold_no']['unique'], $fields['mold_no']['readonly'], $fields['mold_no']['component'], $fields['mold_no']['length']],
        );
        $this->assertSame([true, ['required'], 'date_picker'], [$fields['due_date']['required'], $fields['due_date']['rules'], $fields['due_date']['component']]);
        $this->assertSame([['field' => 'due_date', 'rule' => 'required']], $schema['validations']);
        $this->assertSame(['dictionary_select', 'MOLD.project_status'], [$fields['status']['component'], $fields['status']['dictionary']]);
        /** @var list<array{code: string, label: string}> $options */
        $options = $fields['status']['options'];
        $this->assertSame(['designing', 'in_progress', 'pending_approval', 'paused', 'completed', 'cancelled'], array_column($options, 'code'));
        $this->assertSame('设计中', $options[0]['label']);
        $this->assertSame(
            ['user_select', 'number', 12, 2, 'textarea'],
            [$fields['customer_ref']['component'], $fields['amount']['component'], $fields['amount']['precision'], $fields['amount']['scale'], $fields['ai_summary']['component']],
        );
        /** @var list<array<string, mixed>> $actions */
        $actions = $schema['actions'];
        $this->assertSame(['submit'], array_column($actions, 'code'));
        $this->assertSame(['update', 'automation:A1', 'form:F1:submit'], [$actions[0]['type'], $actions[0]['on_success'], $actions[0]['permission']]);

        $valid = [
            'mold_no' => 'M-0001', 'name' => '注塑模具', 'status' => 'designing',
            'due_date' => '2026-12-31', 'amount' => '100.50', 'priority' => 'normal', 'remark' => '备注',
        ];
        $result = $this->service->validate($r2, 'F1', $valid);
        $this->assertTrue($result->passes());
        $this->assertSame([[], 'M-0001', '100.50'], [$result->hiddenFields(), $result->data()['mold_no'], $result->data()['amount']]);
        $extra = $this->service->validate($r2, 'F1', $valid + ['parent_id' => 5]);
        $this->assertArrayHasKey('parent_id', $extra->errors());
        $noDue = $valid;
        unset($noDue['due_date']);
        $this->assertArrayHasKey('due_date', $this->service->validate($r2, 'F1', $noDue)->errors());
        $negative = $this->service->validate($r2, 'F1', array_merge($valid, ['amount' => '-1']));
        $this->assertStringContainsString('amount_non_negative', $negative->errors()['amount'][0]);

        $this->app->make(DictionaryService::class)->disableItem($tenant->id, 'MOLD.project_status', 'designing');
        $disabled = $this->service->validate($r2, 'F1', $valid);
        $this->assertStringContainsString('disabled', $disabled->errors()['status'][0]);
        $this->assertTrue($this->service->validate($r2, 'F1', $valid, ['status' => 'designing'])->passes());
        $schemaAfterDisable = $this->service->schema($tenant->id, 'F1', $r2);
        /** @var array<string, array<string, mixed>> $fieldsAfter */
        $fieldsAfter = $schemaAfterDisable['fields'];
        $this->assertCount(5, $fieldsAfter['status']['options']);
        DB::table('tenant_'.$tenant->id.'.mold_project')->insert([
            'tenant_id' => $tenant->id, 'mold_no' => 'M-0001', 'name' => '已有项目', 'status' => 'in_progress',
        ]);
        $duplicate = $this->service->validate($r2, 'F1', array_merge($valid, ['status' => 'in_progress']));
        $this->assertStringContainsString('already exists', $duplicate->errors()['mold_no'][0]);
    }
}
