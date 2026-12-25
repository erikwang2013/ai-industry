<?php

namespace Tests\Feature;

use App\Models\OperationLog;
use Illuminate\Support\Facades\DB;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/RecordServiceTestCase.php';

class RecordServiceTestValidationTest extends RecordServiceTestCase
{
    public function test_create_rejects_missing_required_fields_without_writes_or_audit(): void
    {
        $data = RecordTestKit::validData(['status' => '']);
        unset($data['title'], $data['qty']);

        $error = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->create($this->user, 'demo_item', $data));

        foreach (['title', 'qty', 'status'] as $field) {
            $this->assertArrayHasKey($field, $error->errors);
        }
        $this->assertSame(0, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
        $this->assertSame(0, OperationLog::query()->where('action', 'record.create')->count());
    }

    public function test_create_rejects_system_computed_unknown_and_malformed_fields(): void
    {
        $error = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->create($this->user, 'demo_item', RecordTestKit::validData([
            'id' => 1,
            'tenant_id' => 999,
            'record_status' => 'deleted',
            'version' => 9,
            'created_at' => '2026-01-01 00:00:00',
            'created_by' => 1,
            'updated_at' => '2026-01-01 00:00:00',
            'updated_by' => 1,
            'total' => 10,
            'unknown_field' => 'x',
            'bad key!' => 'x',
        ])));

        foreach (['id', 'tenant_id', 'record_status', 'version', 'created_at', 'created_by', 'updated_at', 'updated_by', 'total', 'unknown_field', '__form'] as $field) {
            $this->assertArrayHasKey($field, $error->errors);
        }
        $this->assertSame(0, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
    }

    public function test_create_rejects_invalid_types_enums_and_special_columns_aggregated(): void
    {
        $error = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->create($this->user, 'demo_item', RecordTestKit::validData([
            'qty' => 'abc',
            'active' => 'yes',
            'start_date' => '2026-02-30',
            'closed_at' => '2026-01-01T25:00:00Z',
            'owner_ref' => 0,
            'file_id' => [1, 2],
            'meta' => 'x',
            'level' => 'urgent',
            'status' => 'missing',
            'price' => '12345.67',
        ])));

        foreach (['qty', 'active', 'start_date', 'closed_at', 'owner_ref', 'file_id', 'meta', 'level', 'status', 'price'] as $field) {
            $this->assertArrayHasKey($field, $error->errors);
        }
        $this->assertSame(0, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
    }

    public function test_create_rejects_failed_entity_validation_expressions(): void
    {
        $error = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->create($this->user, 'demo_item', RecordTestKit::validData([
            'price' => '-1',
            'plan_start' => '2026-03-10',
            'plan_finish' => '2026-03-01',
        ])));

        $this->assertArrayHasKey('price', $error->errors);
        $this->assertArrayHasKey('plan_finish', $error->errors);
        $this->assertSame(0, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
    }

    public function test_dictionary_enum_handles_disabled_values_and_historical_records(): void
    {
        $error = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->create($this->user, 'demo_item', RecordTestKit::validData([
            'status' => 'legacy',
        ])));
        $this->assertArrayHasKey('status', $error->errors);

        $legacyId = RecordTestKit::seedDemo($this->tenant, ['status' => 'legacy', 'title' => '旧数据', 'created_by' => (int) $this->user->id]);
        $updated = $this->service->update($this->user, 'demo_item', $legacyId, ['title' => '改名'], 1);
        $this->assertSame('legacy', $updated['record']['status']);
        $this->assertSame(2, $updated['record']['version']);

        $draftId = RecordTestKit::seedDemo($this->tenant, ['status' => 'draft', 'created_by' => (int) $this->user->id]);
        $error = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->update($this->user, 'demo_item', $draftId, ['status' => 'legacy'], 1));
        $this->assertArrayHasKey('status', $error->errors);
    }

    public function test_unique_fields_are_tenant_isolated_and_updates_exclude_self(): void
    {
        $otherTenant = $this->createSecondTenant();
        $otherUser = RecordTestKit::createEntityAdmin($otherTenant);
        $this->service->create($otherUser, 'demo_item', RecordTestKit::validData(['code' => 'C-UNIQ']));

        $first = $this->service->create($this->user, 'demo_item', RecordTestKit::validData(['code' => 'C-UNIQ']));
        $firstId = $first['record']['id'];

        $duplicate = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->create($this->user, 'demo_item', RecordTestKit::validData(['code' => 'C-UNIQ'])));
        $this->assertArrayHasKey('code', $duplicate->errors);
        $this->assertSame(1, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());

        $same = $this->service->update($this->user, 'demo_item', $firstId, ['code' => 'C-UNIQ', 'title' => '保留编码'], 1);
        $this->assertSame('C-UNIQ', $same['record']['code']);
        $this->assertSame(2, $same['record']['version']);

        $secondId = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-TWO', 'created_by' => (int) $this->user->id]);
        $conflict = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->update($this->user, 'demo_item', $firstId, ['code' => 'C-TWO'], 2));
        $this->assertArrayHasKey('code', $conflict->errors);
        $row = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $secondId)->first();
        $this->assertSame('C-TWO', $row->code);
    }

    public function test_composite_unique_keys_apply_on_create_and_update(): void
    {
        $a = $this->service->create($this->user, 'demo_item', RecordTestKit::validData(['mode' => 'fast', 'reason' => 'one']));
        $bError = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->create($this->user, 'demo_item', RecordTestKit::validData(['mode' => 'fast', 'reason' => 'one'])));
        $this->assertArrayHasKey('mode', $bError->errors);

        $c = $this->service->create($this->user, 'demo_item', RecordTestKit::validData(['mode' => 'fast', 'reason' => 'two']));
        $this->service->create($this->user, 'demo_item', RecordTestKit::validData(['mode' => 'slow', 'reason' => 'one']));

        $same = $this->service->update($this->user, 'demo_item', $a['record']['id'], ['mode' => 'fast', 'reason' => 'one'], 1);
        $this->assertSame(2, $same['record']['version']);

        $cError = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->update($this->user, 'demo_item', $c['record']['id'], ['reason' => 'one'], 1));
        $this->assertArrayHasKey('reason', $cError->errors);
    }
}
