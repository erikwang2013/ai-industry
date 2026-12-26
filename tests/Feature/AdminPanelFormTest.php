<?php

namespace Tests\Feature;

use App\Domain\Query\QueryService;
use App\Domain\Record\RecordService;
use App\Domain\Record\WriteContext;
use App\Filament\Pages\EntityForm;
use App\Models\Attachment;
use App\Models\OperationLog;
use App\Models\PackInstalledDefinition;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\FilamentEntityFixtures;
use Tests\TestCase;

class AdminPanelFormTest extends TestCase
{
    use FilamentEntityFixtures;
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.default' => 'local', 'filesystems.object_storage_disk' => 'oss']);
        Storage::fake('local');
        Storage::fake('oss');
        Storage::fake('minio');
    }

    protected function tearDown(): void
    {
        $this->cleanupWizardSchemas();
        parent::tearDown();
    }

    public function test_form_renders_sections_fields_and_dictionary_labels(): void
    {
        ['tenant' => $tenant, 'admin' => $admin] = $this->moldEntityFixture();
        $id = $this->moldRecord($tenant, (int) $admin->id, ['mold_no' => 'M-FORM-EDIT', 'name' => '已有模具']);

        $this->actingAs($admin, 'admin')
            ->get('/admin/entities/form?entity=mold_project')
            ->assertOk()
            ->assertSee('表单 F1')
            ->assertSee('基本信息')
            ->assertSee('其他')
            ->assertSee('mold_no')
            ->assertSee('due_date')
            ->assertSee('设计中')
            ->assertSee('加工中');

        $this->actingAs($admin, 'admin')
            ->get('/admin/entities/form?entity=mold_project&recordId='.$id)
            ->assertOk()
            ->assertSee('编辑 mold_project')
            ->assertSee('v1');

        Livewire::withQueryParams(['entity' => 'mold_project', 'recordId' => (string) $id])
            ->test(EntityForm::class)
            ->assertSet('data.name', '已有模具')
            ->assertSet('data.mold_no', 'M-FORM-EDIT')
            ->assertSet('version', 1);
    }

    public function test_form_creates_record_and_exposes_allowed_actions(): void
    {
        ['tenant' => $tenant, 'admin' => $admin] = $this->moldEntityFixture();
        $this->actingAs($admin, 'admin');

        $component = Livewire::withQueryParams(['entity' => 'mold_project'])->test(EntityForm::class);
        $initialKey = (string) $component->get('idempotencyKey');
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $initialKey);

        $component
            ->set('data.mold_no', 'M-FORM-1')
            ->set('data.name', '表单新建模具')
            ->set('data.status', 'designing')
            ->set('data.priority', 'high')
            ->set('data.due_date', '2026-12-31')
            ->set('data.amount', '100.50')
            ->set('data.remark', '第一条备注')
            ->call('submitForm', 'save')
            ->assertSet('fieldErrors', [])
            ->assertSee('保存成功');

        $recordId = (int) $component->get('recordId');
        $this->assertGreaterThan(0, $recordId);
        $this->assertNotSame($initialKey, (string) $component->get('idempotencyKey'));
        $this->assertSame(1, (int) $component->get('version'));
        $this->assertContains('start_progress', (array) $component->get('transitions'));
        $component->assertSee('start_progress');

        $record = app(QueryService::class)->findOne($tenant->id, 'mold_project', $recordId, [
            'user' => $admin,
            'authorize' => true,
        ])['record'];
        $this->assertSame(['M-FORM-1', '表单新建模具', 'designing', 'high', '第一条备注'], [
            $record['mold_no'],
            $record['name'],
            $record['status'],
            $record['priority'],
            $record['remark'],
        ]);
        $this->assertEquals(100.5, (float) $record['amount']);
        $this->assertSame(1, (int) $record['version']);

        $log = OperationLog::query()
            ->where('tenant_id', $tenant->id)
            ->where('object_type', 'mold_project')
            ->where('object_id', (string) $recordId)
            ->where('action', 'record.create')
            ->first();
        $this->assertNotNull($log);
    }

    public function test_form_maps_validation_errors_to_fields(): void
    {
        ['tenant' => $tenant, 'admin' => $admin] = $this->moldEntityFixture();
        $this->actingAs($admin, 'admin');

        $component = Livewire::withQueryParams(['entity' => 'mold_project'])->test(EntityForm::class);
        $component->call('submitForm', 'save');

        $errors = (array) $component->get('fieldErrors');
        foreach (['mold_no', 'name', 'status', 'due_date'] as $field) {
            $this->assertArrayHasKey($field, $errors, 'Missing validation error for '.$field);
        }
        $this->assertNotEmpty($component->get('errorMessage'));
        $this->assertSame(0, $this->recordCount($tenant, $admin));

        $component
            ->set('data.mold_no', 'M-FORM-BAD')
            ->set('data.name', '非法金额模具')
            ->set('data.status', 'bogus_status')
            ->set('data.due_date', '2026-12-31')
            ->set('data.amount', '-5')
            ->call('submitForm', 'save');

        $errors = (array) $component->get('fieldErrors');
        $this->assertArrayHasKey('amount', $errors);
        $this->assertArrayHasKey('status', $errors);
        $this->assertSame(0, $this->recordCount($tenant, $admin));

        $component
            ->set('data.status', 'designing')
            ->set('data.amount', '-5')
            ->call('submitForm', 'save');
        $errors = (array) $component->get('fieldErrors');
        $this->assertArrayHasKey('amount', $errors);
        $this->assertSame(0, $this->recordCount($tenant, $admin));
    }

    public function test_form_update_uses_optimistic_version_lock(): void
    {
        ['tenant' => $tenant, 'admin' => $admin] = $this->moldEntityFixture();
        $id = $this->moldRecord($tenant, (int) $admin->id, ['mold_no' => 'M-FORM-LOCK', 'name' => '初始名称']);
        $this->actingAs($admin, 'admin');

        $component = Livewire::withQueryParams(['entity' => 'mold_project', 'recordId' => (string) $id])
            ->test(EntityForm::class);
        $this->assertSame(1, (int) $component->get('version'));

        $component
            ->set('data.name', '第一次更新')
            ->call('submitForm', 'save')
            ->assertSet('fieldErrors', [])
            ->assertSee('保存成功');

        $this->assertSame(2, (int) $component->get('version'));
        $this->assertSame('第一次更新', $this->currentRecord($tenant, $admin, $id)['name']);

        app(RecordService::class)->update(
            WriteContext::system($tenant->id, 'system', (int) $admin->id),
            'mold_project',
            $id,
            ['name' => '并发修改'],
            2,
        );

        $component
            ->set('data.name', '覆盖尝试')
            ->call('submitForm', 'save');

        $errors = (array) $component->get('fieldErrors');
        $this->assertArrayHasKey('__form', $errors);
        $this->assertNotEmpty($component->get('errorMessage'));

        $record = $this->currentRecord($tenant, $admin, $id);
        $this->assertSame('并发修改', $record['name']);
        $this->assertSame(3, (int) $record['version']);
    }

    public function test_form_actions_and_writes_respect_permissions(): void
    {
        ['tenant' => $tenant, 'admin' => $admin, 'operator' => $operator] = $this->moldEntityFixture();

        $this->actingAs($operator, 'admin');
        $operatorComponent = Livewire::withQueryParams(['entity' => 'mold_project'])->test(EntityForm::class);
        $operatorActions = array_column((array) $operatorComponent->get('formActions'), 'code');
        $this->assertContains('submit', $operatorActions);
        $this->assertNotContains('save', $operatorActions);

        $operatorComponent
            ->call('submitForm', 'save');
        $errors = (array) $operatorComponent->get('fieldErrors');
        $this->assertArrayHasKey('__form', $errors);
        $this->assertStringContainsString('无权执行', implode(' ', $errors['__form']));

        $operatorComponent
            ->set('data.mold_no', 'M-OP-DENIED')
            ->set('data.name', '操作工无权写入')
            ->set('data.status', 'designing')
            ->set('data.due_date', '2026-12-31')
            ->call('submitForm', 'submit');
        $errors = (array) $operatorComponent->get('fieldErrors');
        $this->assertArrayHasKey('__form', $errors);
        $this->assertSame(0, $this->recordCount($tenant, $admin));

        $this->actingAs($admin, 'admin');
        $adminComponent = Livewire::withQueryParams(['entity' => 'mold_project'])->test(EntityForm::class);
        $adminActions = array_column((array) $adminComponent->get('formActions'), 'code');
        $this->assertContains('submit', $adminActions);
        $this->assertContains('save', $adminActions);

        [$outsider] = $this->makeUserWithRole($tenant, 'domain_admin', [
            'role_code' => 'R3',
            'permissions' => ['entities' => ['mold_project' => ['read']], 'forms' => []],
        ]);

        $this->actingAs($outsider, 'admin')
            ->get('/admin/entities/form?entity=mold_project')
            ->assertForbidden();
    }

    public function test_transition_action_modal_executes_and_reports_errors(): void
    {
        ['tenant' => $tenant, 'admin' => $admin] = $this->moldEntityFixture();
        $id = $this->moldRecord($tenant, (int) $admin->id, ['mold_no' => 'M-FORM-ACT', 'name' => '流转模具']);
        $this->actingAs($admin, 'admin');

        $component = Livewire::withQueryParams(['entity' => 'mold_project', 'recordId' => (string) $id])
            ->test(EntityForm::class);
        $this->assertContains('start_progress', (array) $component->get('transitions'));

        $component
            ->call('openActionModal', 'start_progress')
            ->set('modalPayload', 'not-json')
            ->call('confirmAction')
            ->assertSet('modalError', '操作参数必须是 JSON 对象。');
        $this->assertSame('designing', $this->currentRecord($tenant, $admin, $id)['status']);

        $component
            ->call('openActionModal', 'start_progress')
            ->set('modalPayload', '{"unknown_field":"x"}')
            ->call('confirmAction');
        $this->assertNotEmpty($component->get('modalError'));
        $errors = (array) $component->get('fieldErrors');
        $this->assertArrayHasKey('__form', $errors);
        $this->assertSame('designing', $this->currentRecord($tenant, $admin, $id)['status']);

        $component
            ->call('closeActionModal')
            ->call('openActionModal', 'start_progress')
            ->call('confirmAction')
            ->assertSet('modalAction', '')
            ->assertSet('fieldErrors', [])
            ->assertSee('操作已执行');

        $record = $this->currentRecord($tenant, $admin, $id);
        $this->assertSame('in_progress', $record['status']);
        $this->assertSame(2, (int) $record['version']);
        $this->assertContains('submit_approval', (array) $component->get('transitions'));
        $this->assertSame(2, (int) $component->get('version'));

        $component
            ->call('openActionModal', 'start_progress')
            ->call('confirmAction');
        $this->assertNotEmpty($component->get('modalError'));
        $errors = (array) $component->get('fieldErrors');
        $this->assertArrayHasKey('__form', $errors);
        $this->assertSame('in_progress', $this->currentRecord($tenant, $admin, $id)['status']);
        $this->assertSame(2, (int) $this->currentRecord($tenant, $admin, $id)['version']);
    }

    public function test_attachment_upload_is_stored_and_associated_after_save(): void
    {
        ['tenant' => $tenant, 'admin' => $admin] = $this->moldEntityFixture();
        $this->patchMoldForm(static function (array $body): array {
            $body['sections'][1]['fields'][] = 'attachments';
            $body['fields'] = array_merge(is_array($body['fields'] ?? null) ? $body['fields'] : [], [
                'attachments' => ['label' => '附件'],
            ]);

            return $body;
        });
        $this->actingAs($admin, 'admin');

        $component = Livewire::withQueryParams(['entity' => 'mold_project'])->test(EntityForm::class);
        $component
            ->assertSee('wire:model="uploads.attachments"', false)
            ->set('data.mold_no', 'M-FORM-ATT')
            ->set('data.name', '带附件模具')
            ->set('data.status', 'designing')
            ->set('data.due_date', '2026-12-31')
            ->set('uploads.attachments', UploadedFile::fake()->createWithContent('drawing.pdf', self::PDF))
            ->call('submitForm', 'save')
            ->assertSet('fieldErrors', [])
            ->assertSee('保存成功')
            ->assertSee('drawing.pdf');

        $recordId = (int) $component->get('recordId');
        $this->assertGreaterThan(0, $recordId);
        $attachment = Attachment::query()
            ->where('tenant_id', $tenant->id)
            ->where('business_type', 'mold_project')
            ->where('business_id', $recordId)
            ->where('field_code', 'attachments')
            ->sole();
        $this->assertSame(['drawing.pdf', 'application/pdf', (int) $admin->id, 'active'], [
            $attachment->filename,
            $attachment->mime,
            (int) $attachment->uploaded_by,
            $attachment->status,
        ]);
        $this->assertSame(strlen(self::PDF), (int) $attachment->size_bytes);
        $this->assertTrue(Storage::disk('local')->exists($attachment->storage_path));

        $component
            ->set('data.mold_no', 'M-FORM-ATT-BAD')
            ->set('data.name', '非法附件模具')
            ->set('uploads.attachments', UploadedFile::fake()->createWithContent('shell.php', self::PDF))
            ->call('submitForm', 'save');
        $this->assertSame('记录已保存，但部分附件上传失败。', $component->get('errorMessage'));
        $errors = (array) $component->get('fieldErrors');
        $this->assertArrayHasKey('attachments', $errors);
        $this->assertSame(1, Attachment::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_conditional_visibility_reacts_to_values_and_drops_hidden_input(): void
    {
        ['tenant' => $tenant, 'admin' => $admin] = $this->moldEntityFixture();
        $this->patchMoldForm(static function (array $body): array {
            $body['fields'] = array_merge(is_array($body['fields'] ?? null) ? $body['fields'] : [], [
                'remark' => ['visible_when' => ['field' => 'priority', 'op' => 'eq', 'value' => 'high']],
            ]);

            return $body;
        });
        $this->actingAs($admin, 'admin');

        $component = Livewire::withQueryParams(['entity' => 'mold_project'])->test(EntityForm::class);
        $component->assertDontSee('wire:model="data.remark"', false);

        $component
            ->set('data.priority', 'high')
            ->assertSee('wire:model="data.remark"', false)
            ->set('data.mold_no', 'M-FORM-VIS')
            ->set('data.name', '条件可见模具')
            ->set('data.status', 'designing')
            ->set('data.due_date', '2026-12-31')
            ->set('data.remark', '隐藏时的值')
            ->set('data.priority', 'low')
            ->call('submitForm', 'save')
            ->assertSet('fieldErrors', []);

        $recordId = (int) $component->get('recordId');
        $this->assertGreaterThan(0, $recordId);
        $record = $this->currentRecord($tenant, $admin, $recordId);
        $this->assertSame('low', $record['priority']);
        $this->assertNull($record['remark']);
    }

    /**
     * @return array<string, mixed>
     */
    private function currentRecord(SysTenant $tenant, SysUser $admin, int $id): array
    {
        return app(QueryService::class)->findOne($tenant->id, 'mold_project', $id, [
            'user' => $admin,
            'authorize' => true,
        ])['record'];
    }

    private function recordCount(SysTenant $tenant, SysUser $admin): int
    {
        return app(QueryService::class)->records($tenant->id, 'mold_project', ['limit' => 200], [
            'user' => $admin,
            'authorize' => true,
        ])['total'];
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutator
     */
    private function patchMoldForm(callable $mutator): void
    {
        $definition = PackInstalledDefinition::query()
            ->where('def_type', 'form')
            ->where('code', 'F1')
            ->firstOrFail();
        $definition->body_json = $mutator((array) $definition->body_json);
        $definition->save();
    }
}
