<?php

namespace Tests\Feature;

use App\Domain\Flow\DomainEvent;
use App\Domain\Flow\InvalidTransitionException;
use App\Domain\Record\EntitySchema;
use App\Domain\Record\RecordActionRegistry;
use App\Domain\Record\RecordService;
use App\Domain\Record\WriteContext;
use App\Models\OperationLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/RecordServiceTestCase.php';

class RecordServiceTestActionsTest extends RecordServiceTestCase
{
    public function test_state_transition_delegates_to_state_machine_without_double_version_audit_or_event(): void
    {
        Event::fake([DomainEvent::class]);
        $created = $this->service->create($this->user, 'mold_project', [
            'mold_no' => 'M-STA1',
            'name' => '原始模具',
            'status' => 'designing',
            'amount' => '200.00',
            'production_mode' => 'internal',
            'is_frozen' => false,
        ]);
        $id = $created['record']['id'];
        $this->assertContains('start_progress', $created['allowed_actions']);
        Event::assertDispatchedTimes(DomainEvent::class, 1);

        $result = $this->service->action($this->user, 'mold_project', $id, 'start_progress', ['name' => '改名模具'], 1);

        $record = $result['record'];
        $this->assertSame('in_progress', $record['status']);
        $this->assertSame(2, $record['version']);
        $this->assertSame('改名模具', $record['name']);
        $this->assertContains('submit_approval', $result['allowed_actions']);
        $this->assertContains('pause', $result['allowed_actions']);
        $this->assertNotContains('start_progress', $result['allowed_actions']);

        $transitionLog = OperationLog::query()->where('action', 'transition')->sole();
        $this->assertSame('success', $transitionLog->result);
        $this->assertSame(['designing', 1, '原始模具'], [$transitionLog->before_json['status'], $transitionLog->before_json['version'], $transitionLog->before_json['name']]);
        $this->assertSame(['in_progress', 2, '改名模具'], [$transitionLog->after_json['status'], $transitionLog->after_json['version'], $transitionLog->after_json['name']]);
        $this->assertSame(['human', (int) $this->user->id, 'DEMO', '1.0.0'], [$transitionLog->actor_type, $transitionLog->actor_id, $transitionLog->pack_id, $transitionLog->pack_version]);
        $this->assertSame(0, OperationLog::query()->where('action', 'record.action')->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'record.create')->count());

        Event::assertDispatchedTimes(DomainEvent::class, 2);
        Event::assertDispatched(DomainEvent::class, fn (DomainEvent $event): bool => $event->name() === 'mold_project.transition'
            && $event->record['status'] === 'in_progress'
            && $event->before['name'] === '原始模具'
            && $event->after['name'] === '改名模具'
            && $event->context['tenant_id'] === $this->tenant->id
            && $event->context['actor_type'] === 'human'
            && $event->context['actor_id'] === (int) $this->user->id);

        $row = DB::table('tenant_'.$this->tenant->id.'.mold_project')->where('id', $id)->first();
        $this->assertSame('in_progress', $row->status);
        $this->assertSame(2, (int) $row->version);
        $this->assertSame((int) $this->user->id, (int) $row->updated_by);
    }

    public function test_illegal_state_actions_roll_back_and_persist_denied_audit_without_events(): void
    {
        Event::fake([DomainEvent::class]);
        $designingId = RecordTestKit::seedMold($this->tenant, ['mold_no' => 'M-DENY1', 'created_by' => (int) $this->user->id]);

        $fromMismatch = $this->expectTransitionError(fn () => $this->service->action($this->user, 'mold_project', $designingId, 'complete', [], 1), 'from_state_mismatch');
        $this->assertSame('designing', $fromMismatch->currentStatus);
        $this->assertSame(1, $fromMismatch->currentVersion);

        $unknown = $this->expectTransitionError(fn () => $this->service->action($this->user, 'mold_project', $designingId, 'bogus_action'), 'unknown_action');
        $this->assertSame('designing', $unknown->currentStatus);

        $inProgressId = RecordTestKit::seedMold($this->tenant, ['mold_no' => 'M-DENY2', 'status' => 'in_progress', 'created_by' => (int) $this->user->id]);
        $guardFailed = $this->expectTransitionError(fn () => $this->service->action($this->user, 'mold_project', $inProgressId, 'complete'), 'guard_failed:');
        $this->assertSame('in_progress', $guardFailed->currentStatus);

        $staleId = RecordTestKit::seedMold($this->tenant, ['mold_no' => 'M-DENY3', 'status' => 'in_progress', 'version' => 2, 'created_by' => (int) $this->user->id]);
        $versionConflict = $this->expectTransitionError(fn () => $this->service->action($this->user, 'mold_project', $staleId, 'pause', [], 1), 'version_conflict');
        $this->assertSame(2, $versionConflict->currentVersion);

        $denied = OperationLog::query()->where('action', 'transition')->where('result', 'denied')->orderBy('id')->get();
        $this->assertCount(4, $denied);
        $reasons = $denied->pluck('reason')->all();
        $this->assertSame(['from_state_mismatch', 'unknown_action'], array_slice($reasons, 0, 2));
        $this->assertStringStartsWith('guard_failed:', (string) $reasons[2]);
        $this->assertSame($guardFailed->reason, $reasons[2]);
        $this->assertSame('version_conflict', $reasons[3]);
        $this->assertSame('designing', $denied[0]->before_json['status']);
        $this->assertSame(1, $denied[0]->before_json['version']);
        $this->assertSame((string) $designingId, $denied[0]->object_id);
        $this->assertSame('mold_project', $denied[0]->object_type);
        $this->assertSame('DEMO', $denied[0]->pack_id);
        $this->assertSame(0, OperationLog::query()->where('result', 'success')->where('action', 'transition')->count());
        Event::assertNotDispatched(DomainEvent::class);

        foreach ([$designingId, $inProgressId, $staleId] as $id) {
            $row = DB::table('tenant_'.$this->tenant->id.'.mold_project')->where('id', $id)->first();
            $this->assertSame('active', $row->record_status);
            $this->assertNotSame('completed', $row->status);
        }

        $ok = $this->service->action($this->user, 'mold_project', $staleId, 'pause', [], 2);
        $this->assertSame('paused', $ok['record']['status']);
        $this->assertSame(3, $ok['record']['version']);
        $this->assertContains('resume', $ok['allowed_actions']);
        $this->assertSame(1, OperationLog::query()->where('action', 'transition')->where('result', 'success')->count());
        Event::assertDispatchedTimes(DomainEvent::class, 1);
    }

    public function test_custom_action_handler_updates_data_writes_audit_event_and_returns_result(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, [
            'code' => 'C-ACT1', 'title' => '动作', 'note' => null, 'active' => true, 'created_by' => (int) $this->user->id,
        ]);
        Event::fake([DomainEvent::class]);
        $calls = 0;
        $seen = [];
        $this->service->registerActionHandler('demo_item', 'archive', function (
            array $record,
            array $payload,
            WriteContext $ctx,
            EntitySchema $schema,
            array $context,
        ) use (&$calls, &$seen): array {
            $calls++;
            $seen = [$record['id'], $payload, $context, $schema->entityKey, $ctx->tenantId];

            return [
                'data' => ['note' => 'archived:'.($payload['reason'] ?? ''), 'active' => false],
                'result' => ['ok' => true, 'id' => $record['id']],
            ];
        });

        $result = $this->service->action($this->user, 'demo_item', $id, 'archive', ['reason' => '归档'], 1);

        $this->assertSame(1, $calls);
        $this->assertSame([$id, ['reason' => '归档'], [], 'demo_item', $this->tenant->id], $seen);
        $this->assertSame('archived:归档', $result['record']['note']);
        $this->assertFalse($result['record']['active']);
        $this->assertSame(2, $result['record']['version']);
        $this->assertSame(['ok' => true, 'id' => $id], $result['result']);
        $this->assertSame([], $result['allowed_actions']);

        $row = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $id)->first();
        $this->assertSame('archived:归档', $row->note);
        $this->assertNull($row->reason);

        $log = OperationLog::query()->where('action', 'record.action')->sole();
        $this->assertSame('success', $log->result);
        $this->assertNull($log->before_json['note']);
        $this->assertSame('archived:归档', $log->after_json['note']);
        $this->assertSame(2, $log->after_json['version']);

        Event::assertDispatchedTimes(DomainEvent::class, 1);
        Event::assertDispatched(DomainEvent::class, fn (DomainEvent $event): bool => $event->name() === 'demo_item.action'
            && $event->record['id'] === $id
            && $event->before['note'] === null
            && $event->after['note'] === 'archived:归档'
            && $event->context['action_code'] === 'archive'
            && $event->context['payload'] === ['reason' => '归档']);
    }

    public function test_custom_action_validates_payload_and_version_and_requires_registered_handler(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, ['created_by' => (int) $this->user->id]);
        $calls = 0;
        $this->service->registerActionHandler('demo_item', 'archive', function (array $record) use (&$calls): array {
            $calls++;

            return ['data' => ['note' => 'done'], 'result' => ['id' => $record['id']]];
        });
        $this->service->registerActionHandler('demo_item', 'ping', fn (): array => ['pong' => true]);

        $payloadError = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->action($this->user, 'demo_item', $id, 'archive', ['version' => 99, 'unknown_field' => 'x'], 1));
        $this->assertArrayHasKey('version', $payloadError->errors);
        $this->assertArrayHasKey('unknown_field', $payloadError->errors);
        $this->assertSame(0, $calls);

        $first = $this->service->action($this->user, 'demo_item', $id, 'archive', [], 1);
        $this->assertSame(2, $first['record']['version']);
        $this->assertSame(1, $calls);

        $conflict = $this->expectRecordError('CONFLICT', 409, fn () => $this->service->action($this->user, 'demo_item', $id, 'archive', [], 1));
        $this->assertSame(2, $conflict->currentVersion);
        $this->assertSame(1, $calls);

        $ping = $this->service->action($this->user, 'demo_item', $id, 'ping', [], 2);
        $this->assertSame(['pong' => true], $ping['result']);
        $this->assertSame(2, $ping['record']['version']);
        $this->assertSame('done', $ping['record']['note']);

        $this->expectRecordError('ACTION_UNSUPPORTED', 409, fn () => $this->service->action($this->user, 'demo_item', $id, 'explode'));
        $badAction = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->action($this->user, 'demo_item', $id, 'Bad Action;'));
        $this->assertArrayHasKey('action', $badAction->errors);
    }

    public function test_action_handler_registered_through_container_registry_is_shared_with_service(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-SHARED', 'note' => null, 'created_by' => (int) $this->user->id]);
        $this->app->make(RecordActionRegistry::class)->register('demo_item', 'touch', function (array $record): array {
            return ['data' => ['note' => 'touched:'.$record['code']], 'result' => ['ok' => true]];
        });
        $service = $this->app->make(RecordService::class);

        $result = $service->action($this->user, 'demo_item', $id, 'touch', [], 1);

        $this->assertSame('touched:C-SHARED', $result['record']['note']);
        $this->assertSame(2, $result['record']['version']);
        $this->assertSame(['ok' => true], $result['result']);
    }

    private function expectTransitionError(callable $callback, string $reason): InvalidTransitionException
    {
        try {
            $callback();
        } catch (InvalidTransitionException $exception) {
            $this->assertSame(['INVALID_TRANSITION', 409], [$exception->errorCode, $exception->httpStatus]);

            if (str_ends_with($reason, ':')) {
                $this->assertStringStartsWith($reason, $exception->reason);
            } else {
                $this->assertSame($reason, $exception->reason);
            }

            return $exception;
        }

        $this->fail("Expected InvalidTransitionException [{$reason}] was not thrown.");
    }
}
