<?php

namespace Tests\Feature;

use App\Models\AgentRun;
use App\Models\ApprovalRecord;
use App\Models\Attachment;
use App\Models\DataRequest;
use App\Models\DictionaryItem;
use App\Models\JobRunState;
use App\Models\OperationLog;
use App\Models\PackInstalledAsset;
use App\Models\PackInstalledDefinition;
use App\Models\PackOperationRecord;
use App\Models\PackSnapshot;
use App\Models\PartnerMaster;
use App\Models\SysConfig;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\TenantPackOverride;
use App\Models\WorkCalendar;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CoreModelB11B20Test extends TestCase
{
    use RefreshDatabase;

    public function test_approval_record_round_trip_and_pack_operation_foreign_key(): void
    {
        $tenant = SysTenant::create(['tenant_code' => 't_001', 'name' => 'Acme']);
        $approver = $this->makeUser($tenant->id, 'approver');
        $actedAt = CarbonImmutable::parse('2026-03-04T05:06:07Z');

        $approval = ApprovalRecord::create([
            'tenant_id' => $tenant->id,
            'business_type' => 'unplanned_change',
            'business_id' => 42,
            'approver_id' => $approver->id,
            'original_approver_id' => 99,
            'action' => 'approve',
            'comment' => 'Looks good',
            'request_id' => 'req-approve-1',
            'related_ids' => ['task_ids' => [1, 2]],
            'acted_at' => $actedAt,
        ]);
        $approval->refresh();

        $this->assertSame(1, $approval->step_no);
        $this->assertEquals(['task_ids' => [1, 2]], $approval->related_ids);
        $this->assertTrue($approval->acted_at->equalTo($actedAt));
        $this->assertInstanceOf(CarbonInterface::class, $approval->created_at);
        $this->assertSame($tenant->id, $approval->tenant->id);
        $this->assertSame($approver->id, $approval->approver->id);

        $operation = PackOperationRecord::create([
            'tenant_id' => $tenant->id,
            'op_type' => 'switch',
            'to_pack_id' => 'TEXT',
            'to_version' => '1.0.0',
            'status' => 'approved',
            'approval_id' => $approval->id,
            'requested_by' => $approver->id,
            'idempotency_key' => 'switch-1',
        ]);
        $operation->refresh();

        $this->assertSame($approval->id, $operation->approval->id);

        $this->assertSqlState('23503', fn () => PackOperationRecord::create([
            'tenant_id' => $tenant->id,
            'op_type' => 'switch',
            'to_pack_id' => 'TEXT',
            'to_version' => '1.0.0',
            'status' => 'pending',
            'approval_id' => 999,
            'requested_by' => $approver->id,
            'idempotency_key' => 'switch-bad-approval',
        ]));
    }

    public function test_operation_log_round_trip(): void
    {
        $tenant = SysTenant::create(['tenant_code' => 't_001', 'name' => 'Acme']);

        $log = OperationLog::create([
            'tenant_id' => $tenant->id,
            'actor_type' => 'ai_agent',
            'actor_id' => null,
            'terminal' => 'service',
            'action' => 'update',
            'object_type' => 'mold_project',
            'object_id' => '42',
            'before_json' => ['status' => 'draft'],
            'after_json' => ['status' => 'submitted'],
            'request_id' => 'req-1',
            'pack_id' => 'MOLD',
            'pack_version' => '1.0.0',
            'related_approval_id' => 5,
            'business_no' => 'M-2026-001',
            'result' => 'success',
            'ip' => '10.0.0.1',
        ]);
        $log->refresh();

        $this->assertEquals(['status' => 'draft'], $log->before_json);
        $this->assertEquals(['status' => 'submitted'], $log->after_json);
        $this->assertInstanceOf(CarbonInterface::class, $log->created_at);
        $this->assertSame($tenant->id, $log->tenant->id);
    }

    public function test_agent_run_config_calendar_and_data_request_models_round_trip(): void
    {
        $tenant = SysTenant::create(['tenant_code' => 't_001', 'name' => 'Acme']);
        $user = $this->makeUser($tenant->id, 'alice');
        $startedAt = CarbonImmutable::parse('2026-04-01T01:02:03Z');

        $run = AgentRun::create([
            'tenant_id' => $tenant->id,
            'agent_code' => 'G1',
            'trigger_type' => 'schedule',
            'trigger_source' => 'schedule:daily_0830',
            'input_summary' => ['entity' => 'delivery_task', 'ids' => [1, 2]],
            'status' => 'running',
            'started_at' => $startedAt,
        ]);
        $run->refresh();

        $this->assertSame(0, $run->token_input);
        $this->assertSame(0, $run->token_output);
        $this->assertSame('0.0000', $run->cost);
        $this->assertNull($run->output_json);
        $this->assertNull($run->finished_at);
        $this->assertEquals(['entity' => 'delivery_task', 'ids' => [1, 2]], $run->input_summary);
        $this->assertTrue($run->started_at->equalTo($startedAt));

        $finishedAt = CarbonImmutable::parse('2026-04-01T01:05:00Z');
        $run->update([
            'status' => 'succeeded',
            'output_json' => ['summary' => 'ok'],
            'token_input' => 120,
            'token_output' => 80,
            'cost' => 1.2345,
            'feedback_type' => 'accept',
            'feedback_note' => 'Helpful',
            'finished_at' => $finishedAt,
        ]);
        $run->refresh();

        $this->assertSame('1.2345', $run->cost);
        $this->assertSame(120, $run->token_input);
        $this->assertEquals(['summary' => 'ok'], $run->output_json);
        $this->assertTrue($run->finished_at->equalTo($finishedAt));

        $config = SysConfig::create([
            'tenant_id' => $tenant->id,
            'scope' => 'tenant',
            'config_key' => 'threshold.purchase_remind_days',
            'value_json' => ['days' => 3],
            'description' => 'Purchase reminder days',
            'updated_by' => $user->id,
            'effective_at' => $startedAt,
        ]);
        $config->refresh();

        $this->assertSame(1, $config->version);
        $this->assertEquals(['days' => 3], $config->value_json);
        $this->assertTrue($config->effective_at->equalTo($startedAt));
        $this->assertSame($user->id, $config->updater->id);
        $this->assertSame($tenant->id, $config->tenant->id);

        $calendar = WorkCalendar::create([
            'tenant_id' => $tenant->id,
            'date' => '2026-12-25',
            'is_workday' => true,
            'shift_code' => 'day',
            'start_time' => '08:00',
            'end_time' => '17:00',
        ]);
        $calendar->refresh();

        $this->assertSame('8.00', $calendar->available_hours);
        $this->assertTrue($calendar->is_workday);
        $this->assertSame('2026-12-25', $calendar->date->toDateString());
        $this->assertSame('08:00:00', $calendar->start_time);
        $this->assertSame('17:00:00', $calendar->end_time);
        $this->assertNull($calendar->dept_id);
        $this->assertSame($tenant->id, $calendar->tenant->id);

        $attachment = Attachment::create([
            'tenant_id' => $tenant->id,
            'business_type' => 'data_request',
            'business_id' => 1,
            'filename' => 'proof.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 100,
            'storage_driver' => 'local',
            'storage_path' => 'attachments/proof.pdf',
            'sha256' => str_repeat('c', 64),
            'sensitivity_level' => 'confidential',
            'uploaded_by' => $user->id,
            'status' => 'active',
        ]);

        $request = DataRequest::create([
            'tenant_id' => $tenant->id,
            'request_type' => 'subject_delete',
            'subject_ref' => 'customer:42',
            'applicant' => 'alice',
            'steps' => [['step' => 'received', 'at' => '2026-04-01T00:00:00Z']],
            'approver_id' => $user->id,
            'status' => 'pending',
        ]);
        $request->refresh();

        $this->assertEquals([['step' => 'received', 'at' => '2026-04-01T00:00:00Z']], $request->steps);
        $this->assertNull($request->completed_at);
        $this->assertSame($user->id, $request->approver->id);
        $this->assertSame($tenant->id, $request->tenant->id);

        $completedAt = CarbonImmutable::parse('2026-04-02T00:00:00Z');
        $request->update([
            'status' => 'completed',
            'completed_at' => $completedAt,
            'deletion_proof_attachment_id' => $attachment->id,
            'result' => 'Deleted 3 records',
        ]);
        $request->refresh();

        $this->assertTrue($request->completed_at->equalTo($completedAt));
        $this->assertSame($attachment->id, $request->deletionProofAttachment->id);
        $this->assertSame('Deleted 3 records', $request->result);
    }

    public function test_partner_job_dictionary_override_and_engine_models_round_trip(): void
    {
        $tenant = SysTenant::create(['tenant_code' => 't_001', 'name' => 'Acme']);
        $user = $this->makeUser($tenant->id, 'alice');
        $expiresAt = CarbonImmutable::parse('2026-05-06T07:08:09Z');

        $partner = PartnerMaster::create([
            'tenant_id' => $tenant->id,
            'code' => 'SUP-001',
            'type' => 'supplier',
            'name' => 'Acme Supplies',
            'category' => 'mold_base',
            'contact_name' => 'Bob',
            'contact_phone' => '13800000000',
            'contact_email' => 'bob@example.test',
            'status' => 'enabled',
            'stats' => ['on_time_rate' => 0.98],
        ]);
        $partner->refresh();

        $this->assertEquals(['on_time_rate' => 0.98], $partner->stats);
        $this->assertSame($tenant->id, $partner->tenant->id);

        $job = JobRunState::create([
            'tenant_id' => $tenant->id,
            'job_key' => 'scan.timeout',
            'run_id' => 'run-001',
            'idempotency_key' => 'operation:create_task:abc',
            'request_hash' => str_repeat('d', 64),
            'response_json' => ['id' => 10],
            'expires_at' => $expiresAt,
            'lock_owner' => 'worker-1',
            'lock_expires_at' => $expiresAt,
            'status' => 'running',
            'cursor' => ['after_id' => 100],
            'payload_summary' => ['batch' => 50],
        ]);
        $job->refresh();

        $this->assertSame(0, $job->retries);
        $this->assertFalse($job->alert_flag);
        $this->assertEquals(['id' => 10], $job->response_json);
        $this->assertEquals(['after_id' => 100], $job->cursor);
        $this->assertEquals(['batch' => 50], $job->payload_summary);
        $this->assertTrue($job->expires_at->equalTo($expiresAt));
        $this->assertSame($tenant->id, $job->tenant->id);

        $platformJob = JobRunState::create([
            'tenant_id' => null,
            'job_key' => 'pack.reconcile',
            'run_id' => 'run-platform-001',
            'status' => 'succeeded',
        ]);
        $platformJob->refresh();

        $this->assertNull($platformJob->tenant_id);
        $this->assertNull($platformJob->tenant);

        $item = DictionaryItem::create([
            'tenant_id' => $tenant->id,
            'dict_code' => 'MOLD.priority',
            'item_code' => 'high',
            'item_label' => 'High',
            'status' => 'enabled',
            'source' => 'pack',
            'pack_id' => 'MOLD',
        ]);
        $item->refresh();

        $this->assertSame(0, $item->sort);
        $this->assertSame(0, $item->referenced_count);
        $this->assertSame($tenant->id, $item->tenant->id);

        $override = TenantPackOverride::create([
            'tenant_id' => $tenant->id,
            'pack_id' => 'MOLD',
            'override_type' => 'field',
            'target_ref' => 'mold_project.priority',
            'override_json' => ['optional' => true, 'label' => 'Priority'],
            'status' => 'draft',
        ]);
        $override->refresh();

        $this->assertSame(1, $override->version);
        $this->assertEquals(['optional' => true, 'label' => 'Priority'], $override->override_json);
        $this->assertNull($override->approved_by);
        $this->assertNull($override->effective_at);
        $this->assertSame($tenant->id, $override->tenant->id);

        $override->update(['status' => 'effective', 'approved_by' => $user->id, 'effective_at' => $expiresAt]);
        $override->refresh();

        $this->assertSame($user->id, $override->approver->id);
        $this->assertTrue($override->effective_at->equalTo($expiresAt));

        $operation = PackOperationRecord::create([
            'tenant_id' => $tenant->id,
            'op_type' => 'install',
            'to_pack_id' => 'MOLD',
            'to_version' => '1.0.0',
            'status' => 'running',
            'requested_by' => $user->id,
            'idempotency_key' => 'install-mold',
        ]);

        $asset = PackInstalledAsset::create([
            'tenant_id' => $tenant->id,
            'pack_id' => 'MOLD',
            'pack_version' => '1.0.0',
            'asset_type' => 'table',
            'asset_key' => 'mold_project',
            'schema_name' => 'tenant_1',
            'checksum' => str_repeat('e', 64),
            'meta' => ['columns' => 12],
        ]);
        $asset->refresh();

        $this->assertEquals(['columns' => 12], $asset->meta);
        $this->assertInstanceOf(CarbonInterface::class, $asset->created_at);
        $this->assertSame($tenant->id, $asset->tenant->id);

        $definition = PackInstalledDefinition::create([
            'tenant_id' => $tenant->id,
            'pack_id' => 'MOLD',
            'pack_version' => '1.0.0',
            'def_type' => 'form',
            'code' => 'F1',
            'body_json' => ['sections' => [['key' => 'basic', 'fields' => ['mold_no']]]],
            'checksum' => str_repeat('f', 64),
        ]);
        $definition->refresh();

        $this->assertEquals(['sections' => [['key' => 'basic', 'fields' => ['mold_no']]]], $definition->body_json);
        $this->assertInstanceOf(CarbonInterface::class, $definition->updated_at);
        $this->assertSame($tenant->id, $definition->tenant->id);

        $snapshot = PackSnapshot::create([
            'tenant_id' => $tenant->id,
            'operation_id' => $operation->id,
            'snapshot_type' => 'schema_dump',
            'storage_path' => 'snapshots/tenant_1_20261225.dump',
            'checksum' => str_repeat('a', 64),
            'size_bytes' => 1048576,
            'expires_at' => $expiresAt,
        ]);
        $snapshot->refresh();

        $this->assertSame(1048576, $snapshot->size_bytes);
        $this->assertTrue($snapshot->expires_at->equalTo($expiresAt));
        $this->assertSame($operation->id, $snapshot->operation->id);
        $this->assertSame($tenant->id, $snapshot->tenant->id);
    }

    public function test_unique_constraints_are_enforced(): void
    {
        $tenant1 = SysTenant::create(['tenant_code' => 't_001', 'name' => 'Acme']);
        $tenant2 = SysTenant::create(['tenant_code' => 't_002', 'name' => 'Beta']);
        $user = $this->makeUser($tenant1->id, 'alice');

        $config = [
            'tenant_id' => $tenant1->id,
            'scope' => 'tenant',
            'config_key' => 'coding.main_object',
            'value_json' => ['prefix' => 'M'],
            'updated_by' => $user->id,
        ];
        SysConfig::create($config);
        SysConfig::create([...$config, 'scope' => 'pack', 'pack_id' => 'MOLD']);
        SysConfig::create([...$config, 'scope' => 'pack', 'pack_id' => null]);
        SysConfig::create([...$config, 'tenant_id' => $tenant2->id]);
        $this->assertSqlState('23505', fn () => SysConfig::create($config));
        $this->assertSqlState('23505', fn () => SysConfig::create([...$config, 'scope' => 'pack', 'pack_id' => 'MOLD']));
        $this->assertSqlState('23505', fn () => SysConfig::create([...$config, 'scope' => 'pack', 'pack_id' => null]));
        // coalesce(pack_id, '') makes NULL and '' collide for the same key.
        $this->assertSqlState('23505', fn () => SysConfig::create([...$config, 'scope' => 'pack', 'pack_id' => '']));

        $calendar = [
            'tenant_id' => $tenant1->id,
            'date' => '2026-12-25',
            'is_workday' => false,
            'shift_code' => 'day',
        ];
        WorkCalendar::create($calendar);
        WorkCalendar::create([...$calendar, 'dept_id' => 5]);
        WorkCalendar::create([...$calendar, 'equipment_id' => 7]);
        WorkCalendar::create([...$calendar, 'tenant_id' => $tenant2->id]);
        $this->assertSqlState('23505', fn () => WorkCalendar::create($calendar));
        $this->assertSqlState('23505', fn () => WorkCalendar::create([...$calendar, 'dept_id' => 5]));
        $this->assertSqlState('23505', fn () => WorkCalendar::create([...$calendar, 'equipment_id' => 7]));
        WorkCalendar::create([...$calendar, 'dept_id' => 5, 'equipment_id' => 7]);

        $partner = [
            'tenant_id' => $tenant1->id,
            'code' => 'SUP-001',
            'type' => 'supplier',
            'name' => 'Acme Supplies',
            'status' => 'enabled',
        ];
        PartnerMaster::create($partner);
        PartnerMaster::create([...$partner, 'tenant_id' => $tenant2->id]);
        $this->assertSqlState('23505', fn () => PartnerMaster::create($partner));

        $job = [
            'tenant_id' => $tenant1->id,
            'job_key' => 'scan.timeout',
            'run_id' => 'run-001',
            'idempotency_key' => 'key-1',
            'status' => 'pending',
        ];
        JobRunState::create($job);
        JobRunState::create([...$job, 'run_id' => 'run-002', 'tenant_id' => $tenant2->id]);
        JobRunState::create([...$job, 'run_id' => 'run-003', 'idempotency_key' => null]);
        JobRunState::create([...$job, 'run_id' => 'run-004', 'idempotency_key' => null]);
        $this->assertSqlState('23505', fn () => JobRunState::create([...$job, 'run_id' => 'run-001', 'tenant_id' => $tenant2->id, 'idempotency_key' => 'key-2']));
        $this->assertSqlState('23505', fn () => JobRunState::create([...$job, 'run_id' => 'run-005']));

        $item = [
            'tenant_id' => $tenant1->id,
            'dict_code' => 'MOLD.priority',
            'item_code' => 'high',
            'item_label' => 'High',
            'status' => 'enabled',
            'source' => 'base',
        ];
        DictionaryItem::create($item);
        DictionaryItem::create([...$item, 'tenant_id' => $tenant2->id]);
        DictionaryItem::create([...$item, 'item_code' => 'low', 'item_label' => 'Low']);
        $this->assertSqlState('23505', fn () => DictionaryItem::create($item));

        $definition = [
            'tenant_id' => $tenant1->id,
            'pack_id' => 'MOLD',
            'pack_version' => '1.0.0',
            'def_type' => 'form',
            'code' => 'F1',
            'body_json' => [],
            'checksum' => 'sum',
        ];
        PackInstalledDefinition::create($definition);
        PackInstalledDefinition::create([...$definition, 'tenant_id' => $tenant2->id]);
        PackInstalledDefinition::create([...$definition, 'def_type' => 'agent']);
        $this->assertSqlState('23505', fn () => PackInstalledDefinition::create($definition));
    }

    public function test_check_constraints_are_enforced(): void
    {
        $cases = [
            ['core.approval_record', [
                'tenant_id' => 1, 'business_type' => 'unplanned_change', 'business_id' => 1,
                'approver_id' => 1, 'action' => 'bogus', 'request_id' => 'r', 'acted_at' => now(),
            ]],
            ['core.operation_log', [
                'tenant_id' => 1, 'actor_type' => 'bogus', 'terminal' => 'pc', 'action' => 'create',
                'object_type' => 't', 'request_id' => 'r', 'result' => 'success',
            ]],
            ['core.operation_log', [
                'tenant_id' => 1, 'actor_type' => 'human', 'terminal' => 'bogus', 'action' => 'create',
                'object_type' => 't', 'request_id' => 'r', 'result' => 'success',
            ]],
            ['core.operation_log', [
                'tenant_id' => 1, 'actor_type' => 'human', 'terminal' => 'pc', 'action' => 'create',
                'object_type' => 't', 'request_id' => 'r', 'result' => 'bogus',
            ]],
            ['core.agent_run', [
                'tenant_id' => 1, 'agent_code' => 'G1', 'trigger_type' => 'bogus',
                'trigger_source' => 's', 'input_summary' => '[]', 'status' => 'running', 'started_at' => now(),
            ]],
            ['core.agent_run', [
                'tenant_id' => 1, 'agent_code' => 'G1', 'trigger_type' => 'schedule',
                'trigger_source' => 's', 'input_summary' => '[]', 'status' => 'bogus', 'started_at' => now(),
            ]],
            ['core.agent_run', [
                'tenant_id' => 1, 'agent_code' => 'G1', 'trigger_type' => 'schedule',
                'trigger_source' => 's', 'input_summary' => '[]', 'status' => 'running',
                'feedback_type' => 'bogus', 'started_at' => now(),
            ]],
            ['core.sys_config', [
                'tenant_id' => 1, 'scope' => 'bogus', 'config_key' => 'k', 'value_json' => '[]', 'updated_by' => 1,
            ]],
            ['core.data_request', [
                'tenant_id' => 1, 'request_type' => 'bogus', 'subject_ref' => 's', 'applicant' => 'a',
                'steps' => '[]', 'status' => 'pending',
            ]],
            ['core.data_request', [
                'tenant_id' => 1, 'request_type' => 'subject_delete', 'subject_ref' => 's', 'applicant' => 'a',
                'steps' => '[]', 'status' => 'bogus',
            ]],
            ['core.partner_master', [
                'tenant_id' => 1, 'code' => 'P1', 'type' => 'bogus', 'name' => 'P', 'status' => 'enabled',
            ]],
            ['core.partner_master', [
                'tenant_id' => 1, 'code' => 'P1', 'type' => 'supplier', 'name' => 'P', 'status' => 'bogus',
            ]],
            ['core.job_run_state', [
                'tenant_id' => 1, 'job_key' => 'j', 'run_id' => 'run-bad-status', 'status' => 'bogus',
            ]],
            ['core.dictionary_item', [
                'tenant_id' => 1, 'dict_code' => 'd', 'item_code' => 'i', 'item_label' => 'l',
                'status' => 'bogus', 'source' => 'base',
            ]],
            ['core.dictionary_item', [
                'tenant_id' => 1, 'dict_code' => 'd', 'item_code' => 'i', 'item_label' => 'l',
                'status' => 'enabled', 'source' => 'bogus',
            ]],
            ['core.tenant_pack_override', [
                'tenant_id' => 1, 'pack_id' => 'MOLD', 'override_type' => 'bogus',
                'target_ref' => 't', 'override_json' => '[]', 'status' => 'draft',
            ]],
            ['core.tenant_pack_override', [
                'tenant_id' => 1, 'pack_id' => 'MOLD', 'override_type' => 'field',
                'target_ref' => 't', 'override_json' => '[]', 'status' => 'bogus',
            ]],
            ['core.pack_installed_asset', [
                'tenant_id' => 1, 'pack_id' => 'MOLD', 'pack_version' => '1.0.0', 'asset_type' => 'bogus',
                'asset_key' => 'k', 'checksum' => 'sum',
            ]],
            ['core.pack_installed_definition', [
                'tenant_id' => 1, 'pack_id' => 'MOLD', 'pack_version' => '1.0.0', 'def_type' => 'bogus',
                'code' => 'c', 'body_json' => '[]', 'checksum' => 'sum',
            ]],
            ['core.pack_snapshot', [
                'tenant_id' => 1, 'operation_id' => 1, 'snapshot_type' => 'bogus',
                'storage_path' => 'p', 'checksum' => 'sum', 'size_bytes' => 1,
            ]],
        ];

        foreach ($cases as [$table, $row]) {
            $this->assertSqlState(
                '23514',
                fn () => DB::table($table)->insert($row),
            );
        }
    }

    private function makeUser(int $tenantId, string $username): SysUser
    {
        return SysUser::create([
            'tenant_id' => $tenantId,
            'username' => $username,
            'name' => ucfirst($username),
            'password_hash' => 'hash',
            'status' => 'active',
        ]);
    }

    /**
     * Run a write inside a savepoint and assert its PostgreSQL SQLSTATE, keeping the test transaction usable.
     */
    private function assertSqlState(string $expected, Closure $write): void
    {
        try {
            DB::transaction(static function () use ($write): void {
                $write();
            });
        } catch (QueryException $exception) {
            $this->assertSame($expected, $exception->getCode(), $exception->getMessage());

            return;
        }

        $this->fail("Expected SQLSTATE {$expected}, but the statement succeeded.");
    }
}
