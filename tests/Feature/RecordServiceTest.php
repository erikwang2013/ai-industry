<?php

namespace Tests\Feature;

use App\Domain\Flow\DomainEvent;
use App\Models\OperationLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/RecordServiceTestCase.php';

class RecordServiceTest extends RecordServiceTestCase
{
    public function test_create_normalizes_types_forces_system_columns_and_writes_audit_and_event(): void
    {
        Event::fake([DomainEvent::class]);

        $result = $this->service->create($this->user, 'demo_item', RecordTestKit::validData([
            'code' => 'C-0001',
            'title' => '首次',
            'qty' => 3,
            'price' => '123.45',
            'active' => 'true',
            'status' => 'draft',
            'level' => 'normal',
            'mode' => 'fast',
            'meta' => ['a' => 1],
            'secret' => 'topsecret',
            'file_id' => '9',
            'owner_ref' => '5',
        ]));

        $this->assertSame(['record', 'allowed_actions'], array_keys($result));
        $this->assertSame([], $result['allowed_actions']);
        $record = $result['record'];
        $this->assertGreaterThan(0, $record['id']);
        $this->assertSame($this->tenant->id, $record['tenant_id']);
        $this->assertSame('active', $record['record_status']);
        $this->assertSame(1, $record['version']);
        $this->assertSame((int) $this->user->id, $record['created_by']);
        $this->assertSame((int) $this->user->id, $record['updated_by']);
        $this->assertNotEmpty($record['created_at']);
        $this->assertNotEmpty($record['updated_at']);
        $this->assertSame(3, $record['qty']);
        $this->assertTrue($record['active']);
        $this->assertSame(['a' => 1], $record['meta']);
        $this->assertSame(9, $record['file_id']);
        $this->assertSame(5, $record['owner_ref']);
        $this->assertSame('123.45', $record['price']);
        $this->assertSame('topsecret', $record['secret']);
        $this->assertArrayNotHasKey('total', $record);
        $this->assertSame(1, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());

        $log = OperationLog::query()->where('action', 'record.create')->sole();
        $this->assertSame(
            ['demo_item', (string) $record['id'], 'human', (int) $this->user->id, $this->tenant->id, 'DEMO', '1.0.0', 'success'],
            [$log->object_type, $log->object_id, $log->actor_type, $log->actor_id, $log->tenant_id, $log->pack_id, $log->pack_version, $log->result],
        );
        $this->assertNull($log->before_json);
        $this->assertSame('首次', $log->after_json['title']);
        $this->assertSame('[REDACTED]', $log->after_json['secret']);

        Event::assertDispatchedTimes(DomainEvent::class, 1);
        Event::assertDispatched(DomainEvent::class, fn (DomainEvent $event): bool => $event->name() === 'demo_item.created'
            && $event->record['id'] === $record['id']
            && $event->before === []
            && $event->after['title'] === '首次'
            && $event->context['tenant_id'] === $this->tenant->id
            && $event->context['actor_type'] === 'human'
            && $event->context['actor_id'] === (int) $this->user->id);
    }

    public function test_create_accepts_required_fields_only_and_leaves_optional_fields_null(): void
    {
        $result = $this->service->create($this->user, 'demo_item', [
            'code' => 'C-MIN', 'title' => '最小', 'qty' => 1, 'status' => 'draft',
        ]);

        $record = $result['record'];
        $this->assertSame(1, $record['version']);
        $this->assertNull($record['price']);
        $this->assertNull($record['meta']);
        $this->assertNull($record['active']);
        $this->assertNull($record['closed_at']);
        $this->assertSame('draft', $record['status']);
    }

    public function test_create_on_stateful_entity_returns_allowed_actions(): void
    {
        Event::fake([DomainEvent::class]);

        $result = $this->service->create($this->user, 'mold_project', [
            'mold_no' => 'M-CREATE',
            'name' => '新品',
            'status' => 'designing',
            'amount' => '200.00',
            'production_mode' => 'internal',
            'is_frozen' => false,
        ]);

        $this->assertSame('designing', $result['record']['status']);
        $this->assertSame(1, $result['record']['version']);
        $this->assertContains('start_progress', $result['allowed_actions']);
        $this->assertNotContains('sneaky_cancel', $result['allowed_actions']);
        $this->assertNotContains('complete', $result['allowed_actions']);
    }

    public function test_update_is_partial_bumps_version_and_writes_before_after_audit_and_event(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, [
            'code' => 'C-UPD1',
            'title' => '旧标题',
            'qty' => 1,
            'price' => '20.00',
            'active' => true,
            'status' => 'draft',
            'meta' => ['a' => 1],
            'created_by' => (int) $this->user->id,
        ]);
        Event::fake([DomainEvent::class]);

        $result = $this->service->update($this->user, 'demo_item', $id, [
            'title' => '新标题', 'qty' => 5, 'active' => false, 'meta' => ['b' => 2],
        ], 1);

        $record = $result['record'];
        $this->assertSame(2, $record['version']);
        $this->assertSame('新标题', $record['title']);
        $this->assertSame(5, $record['qty']);
        $this->assertFalse($record['active']);
        $this->assertSame(['b' => 2], $record['meta']);
        $this->assertSame('C-UPD1', $record['code']);
        $this->assertSame('draft', $record['status']);
        $this->assertSame((int) $this->user->id, $record['created_by']);
        $this->assertSame((int) $this->user->id, $record['updated_by']);
        $this->assertNotEmpty($record['updated_at']);

        $log = OperationLog::query()->where('action', 'record.update')->sole();
        $this->assertSame('旧标题', $log->before_json['title']);
        $this->assertSame(1, $log->before_json['version']);
        $this->assertSame(['a' => 1], $log->before_json['meta']);
        $this->assertSame('新标题', $log->after_json['title']);
        $this->assertSame(2, $log->after_json['version']);
        $this->assertSame(['b' => 2], $log->after_json['meta']);
        $this->assertSame((string) $id, $log->object_id);

        Event::assertDispatchedTimes(DomainEvent::class, 1);
        Event::assertDispatched(DomainEvent::class, fn (DomainEvent $event): bool => $event->name() === 'demo_item.updated'
            && $event->before['title'] === '旧标题'
            && $event->after['title'] === '新标题'
            && $event->record['version'] === 2);

        $conflict = $this->expectRecordError('CONFLICT', 409, fn () => $this->service->update($this->user, 'demo_item', $id, ['title' => '过期'], 1));
        $this->assertSame(2, $conflict->currentVersion);
        $this->assertArrayHasKey('version', $conflict->errors);

        Event::assertDispatchedTimes(DomainEvent::class, 1);
        $this->assertSame(1, OperationLog::query()->where('action', 'record.update')->count());
        $row = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $id)->first();
        $this->assertSame('新标题', $row->title);
        $this->assertSame(2, (int) $row->version);
    }

    public function test_update_rejects_required_null_and_read_only_or_unknown_fields(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, ['created_by' => (int) $this->user->id]);

        $error = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->update($this->user, 'demo_item', $id, [
            'title' => null, 'version' => 9, 'total' => 10, 'unknown_field' => 'x',
        ], 1));
        foreach (['title', 'version', 'total', 'unknown_field'] as $field) {
            $this->assertArrayHasKey($field, $error->errors);
        }

        $row = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $id)->first();
        $this->assertSame('种子', $row->title);
        $this->assertSame(1, (int) $row->version);
    }

    public function test_update_missing_invalid_or_deleted_record_is_rejected(): void
    {
        $this->expectRecordError('NOT_FOUND', 404, fn () => $this->service->update($this->user, 'demo_item', 999999, ['title' => 'x'], 1));
        $error = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->update($this->user, 'demo_item', 0, ['title' => 'x'], 1));
        $this->assertArrayHasKey('id', $error->errors);

        $id = RecordTestKit::seedDemo($this->tenant, ['created_by' => (int) $this->user->id]);
        $this->service->softDelete($this->user, 'demo_item', $id, '删除', 1);
        $this->expectRecordError('NOT_FOUND', 404, fn () => $this->service->update($this->user, 'demo_item', $id, ['title' => '复活'], 2));
    }

    public function test_soft_delete_sets_status_bumps_version_and_records_audit_event(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, ['title' => '待删', 'created_by' => (int) $this->user->id]);
        Event::fake([DomainEvent::class]);

        $result = $this->service->softDelete($this->user, 'demo_item', $id, '清理数据', 1);

        $this->assertSame('cancelled', $result['record']['record_status']);
        $this->assertSame(2, $result['record']['version']);
        $this->assertSame([], $result['allowed_actions']);
        $row = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $id)->first();
        $this->assertSame('cancelled', $row->record_status);
        $this->assertSame(2, (int) $row->version);

        $log = OperationLog::query()->where('action', 'record.delete')->sole();
        $this->assertSame('active', $log->before_json['record_status']);
        $this->assertSame('cancelled', $log->after_json['record_status']);
        $this->assertSame('清理数据', $log->reason);
        $this->assertSame('success', $log->result);

        Event::assertDispatched(DomainEvent::class, fn (DomainEvent $event): bool => $event->name() === 'demo_item.deleted'
            && $event->before['record_status'] === 'active'
            && $event->after['record_status'] === 'cancelled'
            && $event->context['reason'] === '清理数据'
            && $event->context['record_status'] === 'cancelled');

        $this->expectRecordError('NOT_FOUND', 404, fn () => $this->service->softDelete($this->user, 'demo_item', $id, '重复删除', 2));
        $this->assertSame(1, OperationLog::query()->where('action', 'record.delete')->count());
    }

    public function test_soft_delete_validates_reason_status_and_expected_version_and_void_alias(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, ['created_by' => (int) $this->user->id]);

        $reasonError = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->softDelete($this->user, 'demo_item', $id, '   ', 1));
        $this->assertArrayHasKey('reason', $reasonError->errors);

        $statusError = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->softDelete($this->user, 'demo_item', $id, '原因', 1, null, 'archived'));
        $this->assertArrayHasKey('record_status', $statusError->errors);

        $conflict = $this->expectRecordError('CONFLICT', 409, fn () => $this->service->softDelete($this->user, 'demo_item', $id, '原因', 5));
        $this->assertSame(1, $conflict->currentVersion);

        $result = $this->service->void($this->user, 'demo_item', $id, '作废处理');
        $this->assertSame('voided', $result['record']['record_status']);
        $this->assertSame(2, $result['record']['version']);
        $log = OperationLog::query()->where('action', 'record.delete')->sole();
        $this->assertSame('voided', $log->after_json['record_status']);
        $this->assertSame('作废处理', $log->reason);
    }

    public function test_frozen_record_rejects_updates_unless_super_explicitly_unfreezes(): void
    {
        $id = RecordTestKit::seedMold($this->tenant, ['is_frozen' => true, 'name' => '锁定中']);

        $this->expectRecordError('RECORD_FROZEN', 423, fn () => $this->service->update($this->user, 'mold_project', $id, ['name' => '尝试修改'], 1));
        $this->expectRecordError('RECORD_FROZEN', 423, fn () => $this->service->update($this->user, 'mold_project', $id, ['is_frozen' => false], 1));
        $this->assertSame('锁定中', DB::table('tenant_'.$this->tenant->id.'.mold_project')->where('id', $id)->value('name'));

        $super = RecordTestKit::createEntityAdmin($this->tenant, ['mold_project' => ['update', 'read']], 'executive', [
            'permissions' => [
                'entities' => ['mold_project' => ['update', 'read']],
                'admin' => ['data' => ['destroy']],
            ],
        ]);
        $updated = $this->service->update($super, 'mold_project', $id, ['is_frozen' => false, 'name' => '管理员解冻更正'], 1);
        $this->assertFalse($updated['record']['is_frozen']);
        $this->assertSame('管理员解冻更正', $updated['record']['name']);
        $this->assertSame(2, (int) $updated['record']['version']);
    }
}
