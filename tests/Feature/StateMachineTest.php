<?php

namespace Tests\Feature;

use App\Domain\Flow\DomainEvent;
use App\Domain\Flow\InvalidTransitionException;
use App\Domain\Flow\StateDefinitionNotFoundException;
use App\Models\OperationLog;
use App\Models\PackRegistry;
use App\Models\SysUser;
use App\Models\TenantPackBinding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Support\AssertThrows;
use Tests\Support\InteractsWithStateMachine;
use Tests\TestCase;

require_once __DIR__.'/../Support/InteractsWithStateMachine.php';

class StateMachineTest extends TestCase
{
    use AssertThrows, InteractsWithStateMachine;

    public function test_transition_actions_freeze_unfreeze_and_record_fields(): void
    {
        $body = $this->stateBody();
        $body['transitions'][] = [
            'code' => 'finish',
            'from' => ['in_progress'],
            'to' => 'completed',
            'actions' => ['freeze:mold_project', 'record:assembly_confirmed_at'],
        ];
        $body['transitions'][] = [
            'code' => 'unfreeze_reopen',
            'from' => ['completed'],
            'to' => 'designing',
            'guard' => 'is_frozen == true',
            'actions' => ['unfreeze:mold_project', 'record:unfreeze_record'],
        ];
        $this->definition->update(['body_json' => $body]);

        $id = $this->seedProject(['status' => 'in_progress']);
        $frozen = $this->machine->transition($this->user, 'mold_project', $id, 'finish');

        $this->assertSame('completed', $frozen['status']);
        $this->assertTrue($frozen['is_frozen']);
        $this->assertNotNull($frozen['assembly_confirmed_at']);

        $row = DB::table($this->table())->where('id', $id)->first();
        $this->assertTrue((bool) $row->is_frozen);
        $this->assertNotNull($row->assembly_confirmed_at);
        $log = OperationLog::query()->where('action', 'transition')->where('result', 'success')->orderByDesc('id')->firstOrFail();
        $this->assertTrue($log->after_json['is_frozen'] ?? false);
        $this->assertNotNull($log->after_json['assembly_confirmed_at'] ?? null);

        $reopened = $this->machine->transition($this->user, 'mold_project', $id, 'unfreeze_reopen');
        $this->assertSame('designing', $reopened['status']);
        $this->assertFalse($reopened['is_frozen']);
        $this->assertStringStartsWith('unfrozen_by=', (string) $reopened['unfreeze_record']);
        $row = DB::table($this->table())->where('id', $id)->first();
        $this->assertFalse((bool) $row->is_frozen);
        $this->assertStringStartsWith('unfrozen_by=', (string) $row->unfreeze_record);
    }

    public function test_allowed_actions_filters_by_from_wildcard_guards_and_user_context(): void
    {
        $designing = ['id' => 1, 'status' => 'designing', 'amount' => 200, 'production_mode' => 'internal', 'is_frozen' => false];

        $this->assertSame(
            ['start_progress', 'cancel'],
            $this->machine->allowedActions(self::TENANT_ID, 'mold_project', $designing),
        );
        $this->assertSame(
            ['cancel'],
            $this->machine->allowedActions(self::TENANT_ID, 'mold_project', ['is_frozen' => true] + $designing),
        );

        $inProgress = ['id' => 1, 'status' => 'in_progress', 'amount' => 50, 'production_mode' => 'internal', 'is_frozen' => false];
        $this->assertSame(
            ['submit_approval', 'cancel'],
            $this->machine->allowedActions(self::TENANT_ID, 'mold_project', $inProgress),
        );

        $rich = ['amount' => 200, 'production_mode' => 'outsourced'] + $inProgress;
        $this->assertSame(
            ['submit_approval', 'complete', 'pause', 'cancel'],
            $this->machine->allowedActions(
                self::TENANT_ID,
                'mold_project',
                (object) $rich,
                ['guards' => ['all_children_completed' => true]],
            ),
        );

        $external = ['amount' => 150, 'production_mode' => 'external'] + $inProgress;
        $this->assertNotContains(
            'pause',
            $this->machine->allowedActions(self::TENANT_ID, 'mold_project', $external),
        );
        $this->assertContains(
            'pause',
            $this->machine->allowedActions(
                self::TENANT_ID,
                'mold_project',
                $external,
                ['current_user' => ['roles' => ['R8']]],
            ),
        );

        $paused = ['status' => 'paused'] + $inProgress;
        $this->assertSame(
            ['resume', 'cancel'],
            $this->machine->allowedActions(self::TENANT_ID, 'mold_project', $paused),
        );
        $this->assertSame(
            ['approve', 'cancel'],
            $this->machine->allowedActions(self::TENANT_ID, 'mold_project', ['status' => 'pending_approval'] + $inProgress),
        );
        $completed = ['status' => 'completed', 'is_frozen' => true] + $inProgress;
        $this->assertSame(
            ['cancel', 'reopen'],
            $this->machine->allowedActions(self::TENANT_ID, 'mold_project', $completed),
        );
    }

    public function test_assert_transition_prechecks_without_writing(): void
    {
        $record = ['id' => 10, 'status' => 'designing', 'amount' => 50, 'production_mode' => 'internal', 'is_frozen' => false];

        $ok = $this->machine->assertTransition(self::TENANT_ID, 'mold_project', $record, 'start_progress');
        $this->assertTrue($ok['allowed']);
        $this->assertSame('in_progress', $ok['transition']['to']);
        $this->assertSame(['start_progress', 'cancel'], $ok['allowed_actions']);

        $frozen = $this->machine->assertTransition(self::TENANT_ID, 'mold_project', ['is_frozen' => true] + $record, 'start_progress');
        $this->assertFalse($frozen['allowed']);
        $this->assertSame('guard_failed: condition_false', $frozen['reason']);

        $unknown = $this->machine->assertTransition(self::TENANT_ID, 'mold_project', $record, 'bogus');
        $this->assertFalse($unknown['allowed']);
        $this->assertSame('unknown_action', $unknown['reason']);

        $mismatch = $this->machine->assertTransition(self::TENANT_ID, 'mold_project', $record, 'pause');
        $this->assertFalse($mismatch['allowed']);
        $this->assertSame('from_state_mismatch', $mismatch['reason']);

        $inProgress = ['status' => 'in_progress'] + $record;
        $unevaluable = $this->machine->assertTransition(self::TENANT_ID, 'mold_project', $inProgress, 'complete');
        $this->assertFalse($unevaluable['allowed']);
        $this->assertStringContainsString('guard_failed:', (string) $unevaluable['reason']);
        $this->assertStringContainsString('all_children_completed', (string) $unevaluable['reason']);

        $completable = $this->machine->assertTransition(
            self::TENANT_ID,
            'mold_project',
            $inProgress,
            'complete',
            ['guards' => ['all_children_completed' => true]],
        );
        $this->assertTrue($completable['allowed']);

        $needsApproval = $this->machine->assertTransition(self::TENANT_ID, 'mold_project', $inProgress, 'submit_approval');
        $this->assertFalse($needsApproval['allowed']);
        $this->assertSame('approval_required', $needsApproval['reason']);
        $approved = $this->machine->assertTransition(
            self::TENANT_ID,
            'mold_project',
            $inProgress,
            'submit_approval',
            ['approved' => true],
        );
        $this->assertTrue($approved['allowed']);

        $wildcardDenied = $this->machine->assertTransition(
            self::TENANT_ID,
            'mold_project',
            $record,
            'sneaky_cancel',
            ['approved' => true],
        );
        $this->assertFalse($wildcardDenied['allowed']);
        $this->assertSame('wildcard_requires_approval', $wildcardDenied['reason']);

        $this->assertSame(0, OperationLog::query()->count());
        $this->assertSame(0, DB::table($this->table())->count());
    }

    public function test_transition_updates_status_version_audits_and_dispatches_event(): void
    {
        Event::fake([DomainEvent::class]);
        $recordId = $this->seedProject(['name' => 'Original']);

        $updated = $this->machine->transition($this->user, 'mold_project', $recordId, 'start_progress', [
            'name' => 'Renamed',
            'status' => 'hacked',
            'version' => 99,
            'tenant_id' => 999,
        ]);

        $this->assertSame('in_progress', $updated['status']);
        $this->assertSame(2, $updated['version']);
        $this->assertSame('Renamed', $updated['name']);
        $this->assertSame(['submit_approval', 'pause', 'cancel'], $updated['allowed_actions']);

        $row = DB::table($this->table())->where('id', $recordId)->first();
        $this->assertNotNull($row);
        $this->assertSame('in_progress', $row->status);
        $this->assertSame(2, (int) $row->version);
        $this->assertSame('Renamed', $row->name);
        $this->assertSame((int) $this->user->id, (int) $row->updated_by);
        $this->assertNotNull($row->updated_at);

        $log = OperationLog::query()->where('action', 'transition')->where('result', 'success')->first();
        $this->assertNotNull($log);
        $this->assertSame(self::TENANT_ID, $log->tenant_id);
        $this->assertSame('human', $log->actor_type);
        $this->assertSame((int) $this->user->id, $log->actor_id);
        $this->assertSame('mold_project', $log->object_type);
        $this->assertSame((string) $recordId, $log->object_id);
        $this->assertSame('MOLD', $log->pack_id);
        $this->assertSame('1.0.0', $log->pack_version);
        $this->assertEquals(['status' => 'designing', 'version' => 1, 'name' => 'Original'], $log->before_json);
        $this->assertEquals(['status' => 'in_progress', 'version' => 2, 'name' => 'Renamed'], $log->after_json);

        Event::assertDispatchedTimes(DomainEvent::class, 1);
        Event::assertDispatched(DomainEvent::class, function (DomainEvent $event) use ($recordId): bool {
            return $event->entity === 'mold_project'
                && $event->action === 'transition'
                && $event->name() === 'mold_project.transition'
                && $event->record['id'] === $recordId
                && $event->record['status'] === 'in_progress'
                && $event->before === ['status' => 'designing', 'version' => 1, 'name' => 'Original']
                && $event->after === ['status' => 'in_progress', 'version' => 2, 'name' => 'Renamed']
                && $event->context['transition'] === 'start_progress'
                && $event->context['actor_id'] === (int) $this->user->id
                && $event->context['tenant_id'] === self::TENANT_ID;
        });
    }

    public function test_illegal_transition_throws_409_with_denied_audit_and_leaves_db_unchanged(): void
    {
        $recordId = $this->seedProject();

        /** @var InvalidTransitionException $exception */
        $exception = $this->assertThrowsAndReturn(
            InvalidTransitionException::class,
            fn () => $this->machine->transition($this->user, 'mold_project', $recordId, 'complete'),
        );

        $this->assertSame('INVALID_TRANSITION', $exception->errorCode);
        $this->assertSame(409, $exception->httpStatus);
        $this->assertSame('designing', $exception->currentStatus);
        $this->assertSame(['start_progress', 'cancel'], $exception->allowedActions);
        $this->assertSame('from_state_mismatch', $exception->reason);
        $this->assertSame(1, $exception->currentVersion);

        $response = $exception->render(Request::create('/api/v1/mold-projects/1/transitions', 'POST'));
        $this->assertSame(409, $response->getStatusCode());
        $payload = $response->getData(true);
        $this->assertSame('INVALID_TRANSITION', $payload['code']);
        $this->assertSame('designing', $payload['errors']['current_status']);
        $this->assertSame(['start_progress', 'cancel'], $payload['errors']['allowed_actions']);
        $this->assertSame('from_state_mismatch', $payload['errors']['reason']);

        $row = DB::table($this->table())->where('id', $recordId)->first();
        $this->assertNotNull($row);
        $this->assertSame('designing', $row->status);
        $this->assertSame(1, (int) $row->version);

        $denied = OperationLog::query()->where('result', 'denied')->latest('id')->first();
        $this->assertNotNull($denied);
        $this->assertSame('transition', $denied->action);
        $this->assertSame('mold_project', $denied->object_type);
        $this->assertSame((string) $recordId, $denied->object_id);
        $this->assertSame('from_state_mismatch', $denied->reason);
        $this->assertSame(self::TENANT_ID, $denied->tenant_id);
        $this->assertSame('human', $denied->actor_type);
        $this->assertSame((int) $this->user->id, $denied->actor_id);
        $this->assertSame(['status' => 'designing', 'version' => 1], $denied->before_json);

        /** @var InvalidTransitionException $unknown */
        $unknown = $this->assertThrowsAndReturn(
            InvalidTransitionException::class,
            fn () => $this->machine->transition($this->user, 'mold_project', $recordId, 'bogus_action'),
        );
        $this->assertSame('unknown_action', $unknown->reason);

        $inProgressId = $this->seedProject(['status' => 'in_progress']);
        /** @var InvalidTransitionException $guardFailure */
        $guardFailure = $this->assertThrowsAndReturn(
            InvalidTransitionException::class,
            fn () => $this->machine->transition($this->user, 'mold_project', $inProgressId, 'complete'),
        );
        $this->assertStringStartsWith('guard_failed:', $guardFailure->reason);
        $this->assertStringContainsString('all_children_completed', $guardFailure->reason);
        $this->assertSame('in_progress', DB::table($this->table())->where('id', $inProgressId)->value('status'));

        /** @var InvalidTransitionException $sneaky */
        $sneaky = $this->assertThrowsAndReturn(
            InvalidTransitionException::class,
            fn () => $this->machine->transition($this->user, 'mold_project', $recordId, 'sneaky_cancel', [], ['approved' => true]),
        );
        $this->assertSame('wildcard_requires_approval', $sneaky->reason);
        $this->assertSame('designing', DB::table($this->table())->where('id', $recordId)->value('status'));
        $this->assertGreaterThanOrEqual(4, OperationLog::query()->where('result', 'denied')->count());
    }

    public function test_requires_approval_needs_approved_context_or_matching_approval_record(): void
    {
        $recordId = $this->seedProject(['status' => 'in_progress']);

        $wrong = $this->createApprovalRecord($recordId, $recordId + 500);
        /** @var InvalidTransitionException $denied */
        $denied = $this->assertThrowsAndReturn(
            InvalidTransitionException::class,
            fn () => $this->machine->transition($this->user, 'mold_project', $recordId, 'submit_approval', [], ['approval_id' => $wrong->id]),
        );
        $this->assertSame('approval_required', $denied->reason);
        $this->assertSame('in_progress', $denied->currentStatus);
        $this->assertContains('submit_approval', $denied->allowedActions);
        $this->assertSame('in_progress', DB::table($this->table())->where('id', $recordId)->value('status'));

        $approval = $this->createApprovalRecord($recordId);
        $updated = $this->machine->transition($this->user, 'mold_project', $recordId, 'submit_approval', [], ['approval_id' => $approval->id]);
        $this->assertSame('pending_approval', $updated['status']);
        $this->assertSame(2, $updated['version']);
        $this->assertSame(['approve', 'cancel'], $updated['allowed_actions']);

        /** @var InvalidTransitionException $approveDenied */
        $approveDenied = $this->assertThrowsAndReturn(
            InvalidTransitionException::class,
            fn () => $this->machine->transition($this->user, 'mold_project', $recordId, 'approve'),
        );
        $this->assertSame('approval_required', $approveDenied->reason);
        $this->assertSame('pending_approval', DB::table($this->table())->where('id', $recordId)->value('status'));

        $approved = $this->machine->transition($this->user, 'mold_project', $recordId, 'approve', [], ['approved' => true]);
        $this->assertSame('in_progress', $approved['status']);
        $this->assertSame(3, $approved['version']);
    }

    public function test_sensitive_target_state_is_never_entered_without_approval_even_if_transition_flag_missing(): void
    {
        $body = $this->definition->body_json;
        $transitions = is_array($body['transitions'] ?? null) ? $body['transitions'] : [];
        $transitions[] = ['code' => 'escalate', 'from' => ['in_progress'], 'to' => 'pending_approval'];
        $body['transitions'] = $transitions;
        $this->definition->body_json = $body;
        $this->definition->save();

        $record = ['id' => 20, 'status' => 'in_progress', 'is_frozen' => false];
        $blocked = $this->machine->assertTransition(self::TENANT_ID, 'mold_project', $record, 'escalate');
        $this->assertFalse($blocked['allowed']);
        $this->assertSame('approval_required', $blocked['reason']);
        $allowed = $this->machine->assertTransition(self::TENANT_ID, 'mold_project', $record, 'escalate', ['approved' => true]);
        $this->assertTrue($allowed['allowed']);

        $recordId = $this->seedProject(['status' => 'in_progress']);
        /** @var InvalidTransitionException $denied */
        $denied = $this->assertThrowsAndReturn(
            InvalidTransitionException::class,
            fn () => $this->machine->transition($this->user, 'mold_project', $recordId, 'escalate'),
        );
        $this->assertSame('approval_required', $denied->reason);
        $this->assertSame('in_progress', DB::table($this->table())->where('id', $recordId)->value('status'));

        $updated = $this->machine->transition($this->user, 'mold_project', $recordId, 'escalate', [], ['approved' => true]);
        $this->assertSame('pending_approval', $updated['status']);
    }

    public function test_optimistic_lock_rejects_stale_expected_version_and_concurrent_version_bump(): void
    {
        $recordId = $this->seedProject();

        /** @var InvalidTransitionException $stale */
        $stale = $this->assertThrowsAndReturn(
            InvalidTransitionException::class,
            fn () => $this->machine->transition($this->user, 'mold_project', $recordId, 'start_progress', [], ['expected_version' => 5]),
        );
        $this->assertSame('version_conflict', $stale->reason);
        $this->assertSame('designing', $stale->currentStatus);
        $this->assertSame(1, $stale->currentVersion);
        $this->assertSame(['start_progress', 'cancel'], $stale->allowedActions);
        $row = DB::table($this->table())->where('id', $recordId)->first();
        $this->assertNotNull($row);
        $this->assertSame('designing', $row->status);
        $this->assertSame(1, (int) $row->version);

        $bump = function (array $context) use ($recordId): bool {
            DB::table($this->table())->where('id', $recordId)->update(['version' => 2]);

            return true;
        };

        /** @var InvalidTransitionException $race */
        $race = $this->assertThrowsAndReturn(
            InvalidTransitionException::class,
            fn () => $this->machine->transition(
                $this->user,
                'mold_project',
                $recordId,
                'race',
                [],
                ['guards' => ['race_guard' => $bump], 'expected_version' => 1],
            ),
        );
        $this->assertSame('version_conflict', $race->reason);

        $row = DB::table($this->table())->where('id', $recordId)->first();
        $this->assertNotNull($row);
        $this->assertSame('designing', $row->status);
        $this->assertSame(1, (int) $row->version);

        $logs = OperationLog::query()->where('result', 'denied')->orderBy('id')->get();
        $this->assertGreaterThanOrEqual(2, $logs->count());
        $this->assertSame('version_conflict', $logs->last()?->reason);
    }

    public function test_unknown_entity_missing_table_cross_tenant_and_invalid_identifiers_are_rejected(): void
    {
        /** @var StateDefinitionNotFoundException $missing */
        $missing = $this->assertThrowsAndReturn(
            StateDefinitionNotFoundException::class,
            fn () => $this->machine->transition($this->user, 'ghost_entity', 1, 'start_progress'),
        );
        $this->assertSame('STATE_DEFINITION_NOT_FOUND', $missing->errorCode);
        $this->assertSame(404, $missing->httpStatus);
        $this->assertSame(self::TENANT_ID, $missing->tenantId);
        $this->assertSame('ghost_entity', $missing->entityKey);
        $this->assertThrowsAndReturn(
            StateDefinitionNotFoundException::class,
            fn () => $this->machine->allowedActions(self::TENANT_ID, 'ghost_entity', ['status' => 'designing']),
        );
        $this->assertSame(
            'state_definition_not_found',
            OperationLog::query()->where('object_type', 'ghost_entity')->value('reason'),
        );

        $this->installStateDefinition('ghost_table', [
            'main_entity' => 'ghost_table',
            'status_field' => 'status',
            'states' => [],
            'transitions' => [],
        ]);
        /** @var InvalidTransitionException $noTable */
        $noTable = $this->assertThrowsAndReturn(
            InvalidTransitionException::class,
            fn () => $this->machine->transition($this->user, 'ghost_table', 1, 'start_progress'),
        );
        $this->assertSame('table_not_found', $noTable->reason);
        $this->assertSame(
            'table_not_found',
            OperationLog::query()->where('object_type', 'ghost_table')->value('reason'),
        );

        $foreignId = $this->seedProject(['tenant_id' => self::OTHER_TENANT_ID]);
        /** @var InvalidTransitionException $crossTenant */
        $crossTenant = $this->assertThrowsAndReturn(
            InvalidTransitionException::class,
            fn () => $this->machine->transition($this->user, 'mold_project', $foreignId, 'start_progress'),
        );
        $this->assertSame('record_not_found', $crossTenant->reason);
        $foreign = DB::table($this->table())->where('id', $foreignId)->first();
        $this->assertNotNull($foreign);
        $this->assertSame(self::OTHER_TENANT_ID, (int) $foreign->tenant_id);
        $this->assertSame('designing', $foreign->status);
        $this->assertSame(1, (int) $foreign->version);

        $zeroUser = SysUser::create([
            'tenant_id' => 0,
            'username' => 'zero_'.Str::lower(Str::random(8)),
            'name' => 'Zero Tenant',
            'password_hash' => 'x',
            'status' => 'active',
        ]);
        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => $this->machine->transition($zeroUser, 'mold_project', 1, 'start_progress'),
        );

        $this->installStateDefinition('bad-key', ['status_field' => 'status', 'states' => [], 'transitions' => []]);
        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => $this->machine->transition($this->user, 'bad-key', 1, 'start_progress'),
        );
    }

    public function test_table_resolution_falls_back_to_pack_registry_manifest(): void
    {
        $recordId = $this->seedProject();
        $body = $this->stateBody();
        $body['main_entity'] = 'mold_by_manifest';
        $this->installStateDefinition('mold_by_manifest', $body, 'MOLD_ALT', '9.9.9');

        PackRegistry::create([
            'pack_id' => 'MOLD_ALT',
            'version' => '9.9.9',
            'name' => 'Mold Alt',
            'core_version_range' => '^2.0',
            'manifest' => [
                'files' => [
                    'entities' => [
                        'entities' => [
                            ['key' => 'mold_by_manifest', 'table_name' => 'mold_project'],
                        ],
                    ],
                ],
            ],
            'manifest_checksum' => str_repeat('a', 64),
            'status' => 'published',
            'counts' => [],
        ]);
        TenantPackBinding::create([
            'tenant_id' => self::TENANT_ID,
            'pack_id' => 'MOLD_ALT',
            'pack_version' => '9.9.9',
            'binding_status' => 'active',
            'schema_name' => $this->schema,
            'installed_at' => now(),
            'activated_at' => now(),
        ]);

        $updated = $this->machine->transition($this->user, 'mold_by_manifest', $recordId, 'start_progress');
        $this->assertSame('in_progress', $updated['status']);
        $this->assertSame(2, $updated['version']);
        $this->assertSame('in_progress', DB::table($this->table())->where('id', $recordId)->value('status'));
    }
}
