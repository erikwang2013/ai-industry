<?php

namespace Tests\Feature;

use App\Domain\Config\ConfigService;
use App\Domain\Flow\DomainEvent;
use App\Domain\Record\RecordIdempotency;
use App\Models\JobRunState;
use App\Models\OperationLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/RecordServiceTestCase.php';

class RecordServiceTestIdempotencyTest extends RecordServiceTestCase
{
    public function test_create_with_key_replays_identical_response_without_duplicate_side_effects(): void
    {
        Event::fake([DomainEvent::class]);
        $data = RecordTestKit::validData(['code' => 'C-IDEM1']);

        $first = $this->service->create($this->user, 'demo_item', $data, 'create-replay-1');
        $second = $this->service->create($this->user, 'demo_item', $data, 'create-replay-1');

        $this->assertSame($first, $second);
        $this->assertSame(1, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'record.create')->count());
        Event::assertDispatchedTimes(DomainEvent::class, 1);

        $row = JobRunState::query()->where('idempotency_key', 'operation:record.create:create-replay-1')->sole();
        $this->assertSame([$this->tenant->id, 'record.create', 'succeeded', 0], [$row->tenant_id, $row->job_key, $row->status, $row->retries]);
        $this->assertSame($first, $row->response_json);
        $this->assertSame(64, strlen((string) $row->request_hash));
        $this->assertNotEmpty($row->run_id);
        $this->assertNotNull($row->expires_at);
        $this->assertLessThan(120, abs($row->expires_at->getTimestamp() - now()->addDay()->getTimestamp()));
    }

    public function test_idempotency_ttl_honors_tenant_threshold_config(): void
    {
        $config = $this->app->make(ConfigService::class);
        $config->set($this->tenant->id, ConfigService::SCOPE_TENANT, null, 'threshold.idempotency_ttl_hours', 2);

        $this->service->create($this->user, 'demo_item', RecordTestKit::validData(['code' => 'C-TTL']), 'ttl-key');

        $row = JobRunState::query()->where('idempotency_key', 'operation:record.create:ttl-key')->sole();
        $this->assertNotNull($row->expires_at);
        $this->assertLessThan(120, abs($row->expires_at->getTimestamp() - now()->addHours(2)->getTimestamp()));
    }

    public function test_same_key_with_different_request_is_rejected_without_side_effects(): void
    {
        Event::fake([DomainEvent::class]);
        $first = $this->service->create($this->user, 'demo_item', RecordTestKit::validData(['code' => 'C-MIS1']), 'mismatch-key');

        $this->expectRecordError('IDEMPOTENCY_MISMATCH', 422, fn () => $this->service->create(
            $this->user,
            'demo_item',
            RecordTestKit::validData(['code' => 'C-MIS2']),
            'mismatch-key',
        ));

        $this->assertSame(1, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'record.create')->count());
        Event::assertDispatchedTimes(DomainEvent::class, 1);
        $row = JobRunState::query()->where('idempotency_key', 'operation:record.create:mismatch-key')->sole();
        $this->assertSame('succeeded', $row->status);
        $this->assertSame($first['record']['id'], $row->response_json['record']['id']);
    }

    public function test_running_unexpired_key_returns_in_progress_conflict(): void
    {
        $this->seedJobRow('operation:record.create:running-key', [
            'status' => 'running',
            'request_hash' => str_repeat('0', 64),
            'expires_at' => now()->addHour(),
        ]);

        $this->expectRecordError('IDEMPOTENCY_IN_PROGRESS', 409, fn () => $this->service->create(
            $this->user,
            'demo_item',
            RecordTestKit::validData(['code' => 'C-RUN']),
            'running-key',
        ));

        $this->assertSame(0, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
        $this->assertSame(0, OperationLog::query()->where('action', 'record.create')->count());
        $row = JobRunState::query()->where('idempotency_key', 'operation:record.create:running-key')->sole();
        $this->assertSame('running', $row->status);
        $this->assertNull($row->response_json);
    }

    public function test_expired_running_key_is_reclaimed_and_executed(): void
    {
        $this->seedJobRow('operation:record.create:expired-run', [
            'status' => 'running',
            'request_hash' => str_repeat('a', 64),
            'expires_at' => now()->subMinute(),
        ]);

        $result = $this->service->create($this->user, 'demo_item', RecordTestKit::validData(['code' => 'C-RECLAIM']), 'expired-run');

        $this->assertSame(1, $result['record']['version']);
        $row = JobRunState::query()->where('idempotency_key', 'operation:record.create:expired-run')->sole();
        $this->assertSame('succeeded', $row->status);
        $this->assertSame(0, $row->retries);
        $this->assertSame($result, $row->response_json);
    }

    public function test_failed_key_with_same_request_retries_and_increments_retries(): void
    {
        Event::fake([DomainEvent::class]);
        $data = RecordTestKit::validData(['code' => 'C-RETRY']);
        $hash = RecordIdempotency::hash(['operation' => 'record.create', 'entity' => 'demo_item', 'data' => $data]);
        $oldRunId = (string) Str::uuid();
        $this->seedJobRow('operation:record.create:failed-key', [
            'run_id' => $oldRunId,
            'status' => 'failed',
            'request_hash' => $hash,
            'retries' => 2,
            'error' => 'previous failure',
        ]);

        $result = $this->service->create($this->user, 'demo_item', $data, 'failed-key');

        $this->assertSame(1, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'record.create')->count());
        Event::assertDispatchedTimes(DomainEvent::class, 1);
        $row = JobRunState::query()->where('idempotency_key', 'operation:record.create:failed-key')->sole();
        $this->assertSame('succeeded', $row->status);
        $this->assertSame(3, $row->retries);
        $this->assertNull($row->error);
        $this->assertNotSame($oldRunId, $row->run_id);
        $this->assertSame($result, $row->response_json);
    }

    public function test_failed_key_with_different_request_is_rejected(): void
    {
        $this->seedJobRow('operation:record.create:failed-mismatch', [
            'status' => 'failed',
            'request_hash' => str_repeat('b', 64),
            'retries' => 1,
            'error' => 'previous failure',
        ]);

        $this->expectRecordError('IDEMPOTENCY_MISMATCH', 422, fn () => $this->service->create(
            $this->user,
            'demo_item',
            RecordTestKit::validData(['code' => 'C-FMIS']),
            'failed-mismatch',
        ));

        $this->assertSame(0, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
        $row = JobRunState::query()->where('idempotency_key', 'operation:record.create:failed-mismatch')->sole();
        $this->assertSame(['failed', 1, 'previous failure'], [$row->status, $row->retries, $row->error]);
    }

    public function test_expired_key_is_overwritten_and_request_reexecuted(): void
    {
        Event::fake([DomainEvent::class]);
        $id = RecordTestKit::seedDemo($this->tenant, ['title' => '初始', 'created_by' => (int) $this->user->id]);

        $first = $this->service->update($this->user, 'demo_item', $id, ['title' => '第一次'], 1, 'expired-key');
        $row = JobRunState::query()->where('idempotency_key', 'operation:record.update:expired-key')->sole();
        $firstHash = $row->request_hash;
        $row->forceFill(['expires_at' => now()->subMinute()])->save();

        $second = $this->service->update($this->user, 'demo_item', $id, ['title' => '第二次'], 2, 'expired-key');

        $this->assertSame(3, $second['record']['version']);
        $this->assertSame('第二次', $second['record']['title']);
        $this->assertSame(1, JobRunState::query()->where('idempotency_key', 'operation:record.update:expired-key')->count());
        $fresh = JobRunState::query()->where('idempotency_key', 'operation:record.update:expired-key')->sole();
        $this->assertSame('succeeded', $fresh->status);
        $this->assertSame(0, $fresh->retries);
        $this->assertNotSame($firstHash, $fresh->request_hash);
        $this->assertTrue($fresh->expires_at->isFuture());
        $this->assertSame($second, $fresh->response_json);
        $this->assertSame(2, OperationLog::query()->where('action', 'record.update')->count());
        Event::assertDispatchedTimes(DomainEvent::class, 2);
        $this->assertSame(3, (int) DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $id)->value('version'));
        $this->assertNotSame($first['record']['version'], $second['record']['version']);
    }

    public function test_update_and_delete_replay_same_response_and_skip_duplicate_writes(): void
    {
        Event::fake([DomainEvent::class]);
        $id = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-REP', 'title' => '旧', 'created_by' => (int) $this->user->id]);

        $u1 = $this->service->update($this->user, 'demo_item', $id, ['title' => '新'], 1, 'update-replay');
        $u2 = $this->service->update($this->user, 'demo_item', $id, ['title' => '新'], 1, 'update-replay');
        $this->assertSame($u1, $u2);
        $this->assertSame(2, $u1['record']['version']);
        $this->assertSame(1, OperationLog::query()->where('action', 'record.update')->count());
        Event::assertDispatchedTimes(DomainEvent::class, 1);

        $this->expectRecordError('IDEMPOTENCY_MISMATCH', 422, fn () => $this->service->update($this->user, 'demo_item', $id, ['title' => '改'], 2, 'update-replay'));

        $d1 = $this->service->softDelete($this->user, 'demo_item', $id, '清理', 2, 'delete-replay');
        $d2 = $this->service->softDelete($this->user, 'demo_item', $id, '清理', 2, 'delete-replay');
        $this->assertSame($d1, $d2);
        $this->assertSame(['cancelled', 3], [$d2['record']['record_status'], $d2['record']['version']]);
        $this->assertSame(1, OperationLog::query()->where('action', 'record.delete')->count());
        Event::assertDispatchedTimes(DomainEvent::class, 2);

        $this->expectRecordError('NOT_FOUND', 404, fn () => $this->service->softDelete($this->user, 'demo_item', $id, '再次删除', 3, 'delete-new-key'));
        $this->assertSame(0, JobRunState::query()->where('idempotency_key', 'operation:record.delete:delete-new-key')->count());
    }

    public function test_state_transition_action_replays_without_version_conflict_or_duplicate_transition(): void
    {
        Event::fake([DomainEvent::class]);
        $id = RecordTestKit::seedMold($this->tenant, ['mold_no' => 'M-ACTREP', 'created_by' => (int) $this->user->id]);

        $first = $this->service->action($this->user, 'mold_project', $id, 'start_progress', ['name' => '重放'], 1, 'action-replay');
        $second = $this->service->action($this->user, 'mold_project', $id, 'start_progress', ['name' => '重放'], 1, 'action-replay');

        $this->assertSame($first, $second);
        $this->assertSame(['in_progress', 2, '重放'], [$second['record']['status'], $second['record']['version'], $second['record']['name']]);
        $this->assertSame(1, OperationLog::query()->where('action', 'transition')->where('result', 'success')->count());
        Event::assertDispatchedTimes(DomainEvent::class, 1);
        $row = JobRunState::query()->where('idempotency_key', 'operation:record.action:action-replay')->sole();
        $this->assertSame('succeeded', $row->status);
        $this->assertSame($first, $row->response_json);

        $this->expectRecordError('IDEMPOTENCY_MISMATCH', 422, fn () => $this->service->action($this->user, 'mold_project', $id, 'start_progress', ['name' => '不同'], 1, 'action-replay'));
    }

    public function test_no_key_performs_normal_writes_without_job_state(): void
    {
        Event::fake([DomainEvent::class]);

        $this->service->create($this->user, 'demo_item', RecordTestKit::validData(['code' => 'C-NOKEY1']));
        $this->service->create($this->user, 'demo_item', RecordTestKit::validData(['code' => 'C-NOKEY2']));
        $this->service->create($this->user, 'demo_item', RecordTestKit::validData(['code' => 'C-EMPTYKEY']), '');

        $this->assertSame(3, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
        $this->assertSame(0, JobRunState::query()->count());
        Event::assertDispatchedTimes(DomainEvent::class, 3);
    }

    public function test_invalid_idempotency_keys_are_rejected_without_writes(): void
    {
        foreach (['   ', str_repeat('k', 129), "bad\nkey"] as $key) {
            $error = $this->expectRecordError('IDEMPOTENCY_KEY_INVALID', 422, fn () => $this->service->create(
                $this->user,
                'demo_item',
                RecordTestKit::validData(['code' => 'C-BADKEY']),
                $key,
            ));
            $this->assertSame([], $error->errors);
        }

        $this->assertSame(0, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
        $this->assertSame(0, JobRunState::query()->count());
        $this->assertSame(0, OperationLog::query()->where('action', 'record.create')->count());

        $maxKey = str_repeat('m', 128);
        $this->service->create($this->user, 'demo_item', RecordTestKit::validData(['code' => 'C-MAXKEY']), $maxKey);
        $this->assertSame(1, JobRunState::query()->where('idempotency_key', 'operation:record.create:'.$maxKey)->count());
    }

    public function test_event_listener_failure_rolls_back_business_audit_and_idempotency_state(): void
    {
        $shouldFail = true;
        Event::listen(DomainEvent::class, function () use (&$shouldFail): void {
            if ($shouldFail) {
                $shouldFail = false;
                throw new RuntimeException('listener boom');
            }
        });
        $data = RecordTestKit::validData(['code' => 'C-EVFAIL']);
        $thrown = null;

        try {
            $this->service->create($this->user, 'demo_item', $data, 'rollback-event-key');
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $thrown);
        $this->assertSame('listener boom', $thrown->getMessage());
        $this->assertSame(0, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
        $this->assertSame(0, OperationLog::query()->where('action', 'record.create')->count());
        $this->assertSame(0, JobRunState::query()->where('idempotency_key', 'operation:record.create:rollback-event-key')->count());

        $result = $this->service->create($this->user, 'demo_item', $data, 'rollback-event-key');

        $this->assertSame(1, $result['record']['version']);
        $this->assertSame(1, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'record.create')->count());
        $row = JobRunState::query()->where('idempotency_key', 'operation:record.create:rollback-event-key')->sole();
        $this->assertSame('succeeded', $row->status);
        $this->assertSame($result, $row->response_json);
    }

    public function test_validation_failure_with_key_leaves_no_job_state_and_key_can_be_reused(): void
    {
        RecordTestKit::seedDemo($this->tenant, ['code' => 'C-DUP', 'created_by' => (int) $this->user->id]);

        $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->create(
            $this->user,
            'demo_item',
            RecordTestKit::validData(['code' => 'C-DUP']),
            'rollback-validation-key',
        ));

        $this->assertSame(0, JobRunState::query()->where('idempotency_key', 'operation:record.create:rollback-validation-key')->count());
        $this->assertSame(0, OperationLog::query()->where('action', 'record.create')->count());

        $result = $this->service->create($this->user, 'demo_item', RecordTestKit::validData(['code' => 'C-OK']), 'rollback-validation-key');

        $this->assertSame(1, $result['record']['version']);
        $this->assertSame(2, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'record.create')->count());
        $row = JobRunState::query()->where('idempotency_key', 'operation:record.create:rollback-validation-key')->sole();
        $this->assertSame('succeeded', $row->status);
    }

    public function test_custom_action_handler_failure_rolls_back_handler_writes_audit_and_job_state(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-HFAIL', 'note' => null, 'created_by' => (int) $this->user->id]);
        $this->service->registerActionHandler('demo_item', 'boom', function (array $record): array {
            DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $record['id'])->update(['note' => 'partial']);

            throw new RuntimeException('handler boom');
        });
        $thrown = null;

        try {
            $this->service->action($this->user, 'demo_item', $id, 'boom', [], 1, 'rollback-action-key');
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $thrown);
        $this->assertSame('handler boom', $thrown->getMessage());
        $row = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $id)->first();
        $this->assertNull($row->note);
        $this->assertSame(1, (int) $row->version);
        $this->assertSame(0, OperationLog::query()->where('action', 'record.action')->count());
        $this->assertSame(0, JobRunState::query()->where('idempotency_key', 'operation:record.action:rollback-action-key')->count());
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function seedJobRow(string $storageKey, array $overrides = []): JobRunState
    {
        return JobRunState::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'job_key' => 'record.create',
            'run_id' => (string) Str::uuid(),
            'idempotency_key' => $storageKey,
            'request_hash' => null,
            'response_json' => null,
            'expires_at' => now()->addHour(),
            'status' => 'running',
            'retries' => 0,
            'last_run_at' => now(),
            'error' => null,
        ], $overrides));
    }
}
