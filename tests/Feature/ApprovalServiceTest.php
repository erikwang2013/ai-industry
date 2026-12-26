<?php

namespace Tests\Feature;

use App\Domain\Approval\ApprovalException;
use App\Domain\Approval\ApprovalService;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\IdentityResolver;
use App\Domain\Audit\OperationLogger;
use App\Domain\Audit\Redactor;
use App\Domain\Flow\DomainEvent;
use App\Models\ApprovalRecord;
use App\Models\OperationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\ApprovalFixtures;
use Tests\TestCase;

require_once __DIR__.'/../Support/ApprovalSubjectStoreFake.php';
require_once __DIR__.'/../Support/ApprovalFixtures.php';

class ApprovalServiceTest extends TestCase
{
    use ApprovalFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpApproval();
    }

    public function test_submit_assigns_approver_sets_pending_audits_and_dispatches_event(): void
    {
        Event::fake([DomainEvent::class]);
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup();
        $this->seedSubject($tenant, 'change_order', 101, $submitter);

        $result = $this->service->submit($submitter, 'change_order', 101, ['change_type' => 'pause'], ' please approve ');

        $this->assertSame('pending', $result['subject']['approval_status']);
        $this->assertSame((int) $approver->id, $result['subject']['approver_id']);
        $this->assertNotNull($result['subject']['submitted_at']);
        $this->assertNull($result['subject']['decided_at']);
        $this->assertSame(1, $result['subject']['version']);
        $this->assertSame('role:R1', $result['approver_ref']);
        $this->assertSame('route', $result['approver_source']);
        $this->assertSame(0, $result['route']['route_index']);

        $log = $this->approvalLogs()->sole();
        $this->assertSame('approval.submit', $log->action);
        $this->assertSame('change_order', $log->object_type);
        $this->assertSame('101', $log->object_id);
        $this->assertSame((int) $tenant->id, $log->tenant_id);
        $this->assertSame('human', $log->actor_type);
        $this->assertSame((int) $submitter->id, $log->actor_id);
        $this->assertNull($log->related_approval_id);
        $this->assertTrue(Str::isUuid($log->request_id));
        $this->assertSame('draft', $log->before_json['approval_status']);
        $this->assertSame('pending', $log->after_json['approval_status']);
        $this->assertSame((int) $approver->id, $log->after_json['approver_id']);
        $this->assertSame(0, ApprovalRecord::query()->count());

        Event::assertDispatchedTimes(DomainEvent::class, 1);
        Event::assertDispatched(DomainEvent::class, function (DomainEvent $event) use ($tenant, $submitter, $approver, $log): bool {
            return $event->entity === 'approval'
                && $event->action === 'submitted'
                && $event->name() === 'approval.submitted'
                && $event->record['approval_status'] === 'pending'
                && $event->before['approval_status'] === 'draft'
                && $event->after['approver_id'] === (int) $approver->id
                && $event->context['tenant_id'] === (int) $tenant->id
                && $event->context['actor_id'] === (int) $submitter->id
                && $event->context['business_type'] === 'change_order'
                && $event->context['business_id'] === 101
                && $event->context['request_id'] === $log->request_id
                && $event->context['comment'] === 'please approve'
                && $event->context['approver_ref'] === 'role:R1'
                && $event->context['approver_source'] === 'route'
                && $event->context['approval_record_id'] === null;
        });
    }

    public function test_submit_conflicts_while_pending_or_approved_and_allows_resubmit_after_terminal(): void
    {
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup();
        $this->seedSubject($tenant, 'change_order', 102, $submitter);

        $this->service->submit($submitter, 'change_order', 102);
        $pending = $this->assertApprovalError(
            ApprovalException::CONFLICT,
            409,
            fn () => $this->service->submit($submitter, 'change_order', 102),
            ['current_status'],
        );
        $this->assertSame('pending', $pending->errors['current_status']);

        $this->service->reject($approver, 'change_order', 102, 'no');
        $rejected = $this->assertApprovalError(
            ApprovalException::NOT_PENDING,
            409,
            fn () => $this->service->approve($approver, 'change_order', 102),
        );
        $this->assertSame('rejected', $rejected->errors['current_status']);

        $resubmitted = $this->service->submit($submitter, 'change_order', 102);
        $this->assertSame('pending', $resubmitted['subject']['approval_status']);
        $this->assertNull($resubmitted['subject']['decided_at']);
        $this->assertSame(3, $resubmitted['subject']['version']);

        $this->service->approve($approver, 'change_order', 102);
        $approved = $this->assertApprovalError(
            ApprovalException::CONFLICT,
            409,
            fn () => $this->service->submit($submitter, 'change_order', 102),
        );
        $this->assertSame('approved', $approved->errors['current_status']);

        $this->seedSubject($tenant, 'change_order', 103, $submitter, 'withdrawn');
        $this->assertSame('pending', $this->service->submit($submitter, 'change_order', 103)['subject']['approval_status']);
    }

    public function test_submit_errors_and_inactive_submitter(): void
    {
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup();

        $missing = $this->assertApprovalError(
            ApprovalException::NOT_FOUND,
            404,
            fn () => $this->service->submit($submitter, 'change_order', 999),
            ['business_type', 'business_id'],
        );
        $this->assertSame(999, $missing->errors['business_id']);

        $this->assertApprovalError(
            ApprovalException::VALIDATION_FAILED,
            422,
            fn () => $this->service->submit($submitter, 'Bad-Type', 101),
            ['business_type'],
        );
        $this->assertApprovalError(
            ApprovalException::VALIDATION_FAILED,
            422,
            fn () => $this->service->submit($submitter, 'change_order', 0),
            ['business_id'],
        );

        $this->seedSubject($tenant, 'change_order', 104, $submitter);
        $this->assertApprovalError(
            ApprovalException::VALIDATION_FAILED,
            422,
            fn () => $this->service->submit($submitter, 'change_order', 104, [], str_repeat('x', 2001)),
            ['comment'],
        );

        $submitter->status = 'disabled';
        $submitter->save();
        $this->assertApprovalError(
            ApprovalException::FORBIDDEN,
            403,
            fn () => $this->service->submit($submitter, 'change_order', 104),
        );
    }

    public function test_submit_self_approval_unavailable_and_missing_route(): void
    {
        $tenant = $this->makeApprovalTenant(['timezone' => 'UTC']);
        [$submitter] = $this->makeRoleUser($tenant, 'R1');
        $this->setRoute($tenant->id, 'change_order', [
            'routes' => [['default' => true, 'approvers' => ['role:R1'], 'fallback' => 'user:'.$submitter->id]],
        ]);
        $this->seedSubject($tenant, 'change_order', 201, $submitter);

        $self = $this->assertApprovalError(
            ApprovalException::SELF_APPROVAL_FORBIDDEN,
            422,
            fn () => $this->service->submit($submitter, 'change_order', 201),
            ['reason'],
        );
        $this->assertSame('self_approval', $self->errors['reason']);
        $this->assertSame('draft', $this->store->get($tenant->id, 'change_order', 201)['approval_status']);
        $this->assertSame(0, $this->approvalLogs()->count());

        $this->setRoute($tenant->id, 'change_order', [
            'routes' => [['default' => true, 'approvers' => ['role:MISSING'], 'fallback' => 'user:999999']],
        ]);
        $this->assertApprovalError(
            ApprovalException::APPROVER_UNAVAILABLE,
            422,
            fn () => $this->service->submit($submitter, 'change_order', 201),
            ['ref', 'reason'],
        );

        $noRoute = $this->makeApprovalTenant();
        $orphan = $this->makeApprovalUser($noRoute);
        $this->seedSubject($noRoute, 'change_order', 202, $orphan);
        $missing = $this->assertApprovalError(
            ApprovalException::ROUTE_NOT_FOUND,
            422,
            fn () => $this->service->submit($orphan, 'change_order', 202),
            ['business_type', 'reason'],
        );
        $this->assertSame('config_missing', $missing->errors['reason']);
    }

    public function test_approve_success_writes_b11_audit_and_event(): void
    {
        Event::fake([DomainEvent::class]);
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup();
        $this->seedPending($tenant, 'change_order', 301, $submitter, $approver);

        $result = $this->service->approve($approver, 'change_order', 301, ' ok ', 'req-approve-1');

        $this->assertSame('approved', $result['subject']['approval_status']);
        $this->assertNotNull($result['subject']['decided_at']);
        $this->assertFalse($result['idempotent']);
        $this->assertNotNull($result['record']);
        $record = ApprovalRecord::query()->sole();
        $this->assertSame((int) $tenant->id, (int) $record->tenant_id);
        $this->assertSame('approve', $record->action);
        $this->assertSame((int) $approver->id, (int) $record->approver_id);
        $this->assertNull($record->original_approver_id);
        $this->assertSame('ok', $record->comment);
        $this->assertSame('req-approve-1', $record->request_id);
        $this->assertSame((int) $record->id, $result['record']['id']);
        $this->assertSame(1, $result['record']['step_no']);

        $log = $this->approvalLogs()->sole();
        $this->assertSame('approval.approve', $log->action);
        $this->assertSame((int) $record->id, $log->related_approval_id);
        $this->assertSame('req-approve-1', $log->request_id);
        $this->assertSame('human', $log->actor_type);
        $this->assertSame((int) $approver->id, $log->actor_id);
        $this->assertSame('pending', $log->before_json['approval_status']);
        $this->assertSame('approved', $log->after_json['approval_status']);

        Event::assertDispatchedTimes(DomainEvent::class, 1);
        Event::assertDispatched(DomainEvent::class, function (DomainEvent $event) use ($approver, $record): bool {
            return $event->name() === 'approval.approved'
                && $event->record['approval_status'] === 'approved'
                && $event->record['approver_id'] === (int) $approver->id
                && $event->before['approval_status'] === 'pending'
                && $event->context['approval_record_id'] === (int) $record->id
                && $event->context['request_id'] === 'req-approve-1'
                && $event->context['actor_id'] === (int) $approver->id
                && $event->context['comment'] === 'ok'
                && $event->after['approval_status'] === 'approved';
        });
    }

    public function test_non_approver_self_and_inactive_actors_cannot_decide(): void
    {
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup();
        $stranger = $this->makeApprovalUser($tenant);
        $this->seedPending($tenant, 'change_order', 302, $submitter, $approver);

        $this->assertApprovalError(
            ApprovalException::FORBIDDEN,
            403,
            fn () => $this->service->approve($stranger, 'change_order', 302),
        );
        $this->assertApprovalError(
            ApprovalException::SELF_APPROVAL_FORBIDDEN,
            422,
            fn () => $this->service->approve($submitter, 'change_order', 302),
        );
        $this->assertApprovalError(
            ApprovalException::SELF_APPROVAL_FORBIDDEN,
            422,
            fn () => $this->service->reject($submitter, 'change_order', 302, 'mine'),
        );

        $approver->status = 'disabled';
        $approver->save();
        $this->assertApprovalError(
            ApprovalException::FORBIDDEN,
            403,
            fn () => $this->service->approve($approver, 'change_order', 302),
        );
        $this->assertSame('pending', $this->store->get($tenant->id, 'change_order', 302)['approval_status']);
        $this->assertSame(0, ApprovalRecord::query()->count());
        $this->assertSame(0, $this->approvalLogs()->count());
    }

    public function test_non_pending_decisions_are_idempotent_only_for_matching_terminal_action(): void
    {
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup();
        $stranger = $this->makeApprovalUser($tenant);
        $this->seedPending($tenant, 'change_order', 303, $submitter, $approver);
        $this->service->approve($approver, 'change_order', 303);

        $again = $this->service->approve($approver, 'change_order', 303);
        $this->assertTrue($again['idempotent']);
        $this->assertNull($again['record']);
        $this->assertSame('approved', $again['subject']['approval_status']);
        $this->assertSame(1, ApprovalRecord::query()->count());
        $this->assertSame(1, $this->approvalLogs()->count());

        $this->assertApprovalError(
            ApprovalException::NOT_PENDING,
            409,
            fn () => $this->service->reject($approver, 'change_order', 303, 'late'),
            ['current_status'],
        );
        $this->assertApprovalError(
            ApprovalException::FORBIDDEN,
            403,
            fn () => $this->service->approve($stranger, 'change_order', 303),
        );

        $this->seedSubject($tenant, 'change_order', 304, $submitter, 'withdrawn', (int) $approver->id);
        $this->assertApprovalError(
            ApprovalException::NOT_PENDING,
            409,
            fn () => $this->service->approve($approver, 'change_order', 304),
        );
        $this->assertSame(1, ApprovalRecord::query()->count());
    }

    public function test_request_id_replay_is_idempotent_and_reuse_conflicts(): void
    {
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup();
        $this->seedPending($tenant, 'change_order', 305, $submitter, $approver);

        $first = $this->service->approve($approver, 'change_order', 305, null, 'req-1');
        $this->assertNotNull($first['record']);
        $this->assertFalse($first['idempotent']);

        $replay = $this->service->approve($approver, 'change_order', 305, null, 'req-1');
        $this->assertTrue($replay['idempotent']);
        $this->assertSame($first['record']['id'], $replay['record']['id'] ?? null);
        $this->assertSame(1, ApprovalRecord::query()->count());
        $this->assertSame(1, $this->approvalLogs()->count());

        $reused = $this->assertApprovalError(
            ApprovalException::CONFLICT,
            409,
            fn () => $this->service->reject($approver, 'change_order', 305, 'no', 'req-1'),
            ['request_id'],
        );
        $this->assertSame('reused', $reused->errors['request_id']);

        $this->seedSubject($tenant, 'change_order', 306, $submitter, 'pending', (int) $approver->id, now()->toIso8601String());
        $this->assertApprovalError(
            ApprovalException::CONFLICT,
            409,
            fn () => $this->service->approve($approver, 'change_order', 306, null, 'req-1'),
            ['request_id'],
        );

        $this->seedPending($tenant, 'change_order', 307, $submitter, $approver);
        foreach (['', 'bad id!', str_repeat('a', 65)] as $invalid) {
            $this->assertApprovalError(
                ApprovalException::VALIDATION_FAILED,
                422,
                fn () => $this->service->approve($approver, 'change_order', 307, null, $invalid),
                ['request_id'],
            );
        }

        $generated = $this->service->approve($approver, 'change_order', 307);
        $this->assertTrue(Str::isUuid($generated['record']['request_id'] ?? ''));
        $this->assertSame($generated['record']['request_id'], $this->approvalLogs()->orderByDesc('id')->first()?->request_id);
    }

    public function test_reject_requires_comment_and_validates_length(): void
    {
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup();
        $this->seedPending($tenant, 'change_order', 308, $submitter, $approver);

        foreach ([null, '   '] as $blank) {
            $this->assertApprovalError(
                ApprovalException::VALIDATION_FAILED,
                422,
                fn () => $this->service->reject($approver, 'change_order', 308, $blank),
                ['comment'],
            );
        }
        $this->assertApprovalError(
            ApprovalException::VALIDATION_FAILED,
            422,
            fn () => $this->service->reject($approver, 'change_order', 308, str_repeat('a', 2001)),
            ['comment'],
        );
        $this->assertApprovalError(
            ApprovalException::VALIDATION_FAILED,
            422,
            fn () => $this->service->approve($approver, 'change_order', 308, str_repeat('a', 2001)),
            ['comment'],
        );
        $this->assertSame('pending', $this->store->get($tenant->id, 'change_order', 308)['approval_status']);

        $result = $this->service->reject($approver, 'change_order', 308, str_repeat('b', 2000));
        $this->assertSame('rejected', $result['subject']['approval_status']);
        $this->assertSame('reject', $result['record']['action'] ?? null);
        $this->assertSame(2000, strlen((string) ApprovalRecord::query()->sole()->comment));
        $this->assertSame('approval.reject', $this->approvalLogs()->sole()->action);

        $again = $this->service->reject($approver, 'change_order', 308, 'again');
        $this->assertTrue($again['idempotent']);
        $this->assertNull($again['record']);
        $this->assertSame(1, ApprovalRecord::query()->count());
    }

    public function test_cross_tenant_subjects_and_actors_are_isolated(): void
    {
        [$tenantA, $submitterA, $approverA] = $this->makeApprovalSetup();
        [$tenantB, $submitterB, $approverB] = $this->makeApprovalSetup();
        $this->seedPending($tenantA, 'change_order', 402, $submitterA, $approverA);
        $this->seedSubject($tenantB, 'change_order', 401, $submitterB);

        $this->assertApprovalError(
            ApprovalException::NOT_FOUND,
            404,
            fn () => $this->service->approve($approverB, 'change_order', 402),
        );
        $this->assertApprovalError(
            ApprovalException::NOT_FOUND,
            404,
            fn () => $this->service->withdraw($submitterB, 'change_order', 402),
        );
        $this->assertApprovalError(
            ApprovalException::NOT_FOUND,
            404,
            fn () => $this->service->detail($approverB, 'change_order', 402),
        );
        $this->assertSame('pending', $this->store->get($tenantA->id, 'change_order', 402)['approval_status']);
        $this->assertSame('draft', $this->store->get($tenantB->id, 'change_order', 401)['approval_status']);

        $this->assertSame('pending', $this->service->submit($submitterB, 'change_order', 401)['subject']['approval_status']);
        $this->assertSame((int) $approverB->id, $this->store->get($tenantB->id, 'change_order', 401)['approver_id']);
        $this->assertSame((int) $approverA->id, $this->store->get($tenantA->id, 'change_order', 402)['approver_id']);
    }

    public function test_failed_audit_rolls_back_b11_subject_and_event(): void
    {
        Event::fake([DomainEvent::class]);
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup('change_order');
        $this->seedPending($tenant, 'change_order', 501, $submitter, $approver);
        $this->seedSubject($tenant, 'change_order', 502, $submitter);

        $this->app->instance(OperationLogger::class, $this->failingAuditLogger());
        $service = $this->app->make(ApprovalService::class);

        try {
            $service->approve($approver, 'change_order', 501, 'ok', 'req-fail');
            $this->fail('Expected audit failure to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('audit unavailable', $exception->getMessage());
        }
        $this->assertSame(0, ApprovalRecord::query()->count());
        $this->assertSame(0, $this->approvalLogs()->count());
        $subject = $this->store->get($tenant->id, 'change_order', 501);
        $this->assertSame('pending', $subject['approval_status']);
        $this->assertNull($subject['decided_at']);
        $this->assertSame(0, $subject['version']);

        try {
            $service->submit($submitter, 'change_order', 502);
            $this->fail('Expected audit failure to propagate.');
        } catch (RuntimeException) {
        }
        $this->assertSame('draft', $this->store->get($tenant->id, 'change_order', 502)['approval_status']);
        Event::assertNotDispatched(DomainEvent::class);
    }

    private function failingAuditLogger(): OperationLogger
    {
        return new class($this->app->make(AuditContext::class), $this->app->make(Redactor::class), $this->app->make(IdentityResolver::class)) extends OperationLogger
        {
            public function log(
                string $action,
                string $objectType,
                ?string $objectId = null,
                ?array $before = null,
                ?array $after = null,
                string $result = 'success',
                ?string $reason = null,
                ?int $relatedApprovalId = null,
                ?string $businessNo = null,
                array $overrides = [],
            ): OperationLog {
                throw new RuntimeException('audit unavailable');
            }
        };
    }
}
