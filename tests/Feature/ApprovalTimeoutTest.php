<?php

namespace Tests\Feature;

use App\Domain\Approval\ApprovalException;
use App\Domain\Flow\DomainEvent;
use App\Models\ApprovalRecord;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\ApprovalFixtures;
use Tests\TestCase;

require_once __DIR__.'/../Support/ApprovalSubjectStoreFake.php';
require_once __DIR__.'/../Support/ApprovalFixtures.php';

class ApprovalTimeoutTest extends TestCase
{
    use ApprovalFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpApproval();
    }

    public function test_remind_writes_b11_audit_and_event_once_per_day_in_tenant_timezone(): void
    {
        Event::fake([DomainEvent::class]);
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup('change_order', [
            'timeout' => ['remind_after_minutes' => 60, 'escalate_after_minutes' => 2000],
        ], ['timezone' => 'Asia/Shanghai']);
        $this->seedSubject($tenant, 'change_order', 701, $submitter, 'pending', (int) $approver->id, '2026-01-01T00:00:00+00:00');

        $early = $this->service->processTimeout($approver, 'change_order', 701, CarbonImmutable::parse('2026-01-01T00:30:00Z'));
        $this->assertFalse($early['reminded']);
        $this->assertFalse($early['escalated']);
        $this->assertSame('not_due', $early['reason']);
        $this->assertSame([], $early['records']);

        $due = CarbonImmutable::parse('2026-01-01T02:00:00Z');
        $reminded = $this->service->processTimeout($approver, 'change_order', 701, $due);
        $this->assertTrue($reminded['reminded']);
        $this->assertFalse($reminded['escalated']);
        $this->assertSame('reminded', $reminded['reason']);
        $this->assertSame('pending', $reminded['subject']['approval_status']);

        $record = ApprovalRecord::query()->sole();
        $this->assertSame('timeout_remind', $record->action);
        $this->assertSame((int) $approver->id, (int) $record->approver_id);
        $this->assertNull($record->original_approver_id);
        $this->assertSame('remind', $record->related_ids['kind'] ?? null);
        $this->assertSame('2026-01-01', $record->related_ids['date'] ?? null);
        $this->assertSame(60, $record->related_ids['threshold_minutes'] ?? null);
        $this->assertTrue(Str::isUuid($record->request_id));

        $log = $this->approvalLogs()->sole();
        $this->assertSame('approval.timeout_remind', $log->action);
        $this->assertSame((int) $approver->id, $log->actor_id);
        $this->assertSame((int) $record->id, $log->related_approval_id);
        $this->assertSame($record->request_id, $log->request_id);

        Event::assertDispatchedTimes(DomainEvent::class, 1);
        Event::assertDispatched(DomainEvent::class, function (DomainEvent $event) use ($tenant, $approver, $record): bool {
            return $event->name() === 'approval.timeout_remind'
                && $event->record['approval_status'] === 'pending'
                && $event->context['approval_record_id'] === (int) $record->id
                && $event->context['tenant_id'] === (int) $tenant->id
                && $event->context['actor_id'] === (int) $approver->id
                && $event->context['request_id'] === $record->request_id;
        });

        $sameDay = $this->service->processTimeout($approver, 'change_order', 701, CarbonImmutable::parse('2026-01-01T03:00:00Z'));
        $this->assertFalse($sameDay['reminded']);
        $this->assertSame('already_reminded_today', $sameDay['reason']);
        $this->assertSame(1, ApprovalRecord::query()->count());
        $this->assertSame(1, $this->approvalLogs()->count());

        // 2026-01-01T16:30Z is 2026-01-02 00:30 in Asia/Shanghai: next tenant-local day.
        $nextDay = $this->service->processTimeout($approver, 'change_order', 701, CarbonImmutable::parse('2026-01-01T16:30:00Z'));
        $this->assertTrue($nextDay['reminded']);
        $this->assertSame('2026-01-02', ApprovalRecord::query()->orderByDesc('id')->first()?->related_ids['date'] ?? null);
        $this->assertSame(2, ApprovalRecord::query()->count());
        $this->assertSame(2, $this->approvalLogs()->count());
    }

    public function test_escalate_reassigns_approver_once_and_supersedes_remind(): void
    {
        Event::fake([DomainEvent::class]);
        $tenant = $this->makeApprovalTenant();
        [$approver] = $this->makeRoleUser($tenant, 'R1');
        $submitter = $this->makeApprovalUser($tenant);
        $escalateTo = $this->makeApprovalUser($tenant);
        $this->setRoute($tenant->id, 'change_order', [
            'routes' => [['default' => true, 'approvers' => ['role:R1'], 'fallback' => 'user:'.$approver->id]],
            'timeout' => ['remind_after_minutes' => 60, 'escalate_after_minutes' => 120, 'escalate_to' => 'user:'.$escalateTo->id],
        ]);
        $this->seedSubject($tenant, 'change_order', 702, $submitter, 'pending', (int) $approver->id, '2026-01-01T00:00:00+00:00');

        $result = $this->service->processTimeout($approver, 'change_order', 702, CarbonImmutable::parse('2026-01-01T04:00:00Z'));
        $this->assertFalse($result['reminded']);
        $this->assertTrue($result['escalated']);
        $this->assertSame('escalated', $result['reason']);
        $this->assertSame((int) $escalateTo->id, $result['subject']['approver_id']);
        $this->assertSame((int) $escalateTo->id, $this->store->get($tenant->id, 'change_order', 702)['approver_id']);

        $record = ApprovalRecord::query()->sole();
        $this->assertSame('timeout_remind', $record->action);
        $this->assertSame((int) $escalateTo->id, (int) $record->approver_id);
        $this->assertSame((int) $approver->id, (int) $record->original_approver_id);
        $this->assertSame('escalate', $record->related_ids['kind'] ?? null);
        $this->assertSame('2026-01-01', $record->related_ids['date'] ?? null);
        $this->assertSame('user:'.$escalateTo->id, $record->related_ids['ref'] ?? null);
        $this->assertSame((int) $approver->id, $record->related_ids['from_approver_id'] ?? null);
        $this->assertSame((int) $escalateTo->id, $record->related_ids['to_approver_id'] ?? null);

        $log = $this->approvalLogs()->sole();
        $this->assertSame('approval.timeout_escalate', $log->action);
        $this->assertSame((int) $record->id, $log->related_approval_id);
        $this->assertSame((int) $approver->id, $log->before_json['approver_id']);
        $this->assertSame((int) $escalateTo->id, $log->after_json['approver_id']);

        Event::assertDispatchedTimes(DomainEvent::class, 1);
        Event::assertDispatched(DomainEvent::class, function (DomainEvent $event) use ($approver, $escalateTo, $record): bool {
            return $event->name() === 'approval.timeout_escalate'
                && $event->record['approver_id'] === (int) $escalateTo->id
                && $event->before['approver_id'] === (int) $approver->id
                && $event->after['approver_id'] === (int) $escalateTo->id
                && $event->context['approval_record_id'] === (int) $record->id
                && $event->context['escalate_to'] === 'user:'.$escalateTo->id
                && $event->context['previous_approver_id'] === (int) $approver->id
                && $event->context['escalated_to_user_id'] === (int) $escalateTo->id;
        });

        $again = $this->service->processTimeout($approver, 'change_order', 702, CarbonImmutable::parse('2026-01-01T05:00:00Z'));
        $this->assertFalse($again['reminded']);
        $this->assertFalse($again['escalated']);
        $this->assertSame('already_escalated', $again['reason']);
        $this->assertSame(1, ApprovalRecord::query()->count());
        $this->assertSame(1, $this->approvalLogs()->count());

        $approved = $this->service->approve($escalateTo, 'change_order', 702, 'escalated ok');
        $this->assertSame('approved', $approved['subject']['approval_status']);
    }

    public function test_escalate_target_resolution_excludes_submitter_and_requires_ref(): void
    {
        $tenant = $this->makeApprovalTenant();
        [$approver] = $this->makeRoleUser($tenant, 'R1');
        [$submitter, $r2] = $this->makeRoleUser($tenant, 'R2');
        $this->setRoute($tenant->id, 'change_order', [
            'routes' => [['default' => true, 'approvers' => ['role:R1'], 'fallback' => 'user:'.$approver->id]],
            'timeout' => ['escalate_after_minutes' => 10, 'escalate_to' => 'role:R2'],
        ]);
        $this->seedSubject($tenant, 'change_order', 703, $submitter, 'pending', (int) $approver->id, '2026-01-01T00:00:00+00:00');

        $onlySelf = $this->assertApprovalError(
            ApprovalException::APPROVER_UNAVAILABLE,
            422,
            fn () => $this->service->processTimeout($approver, 'change_order', 703, CarbonImmutable::parse('2026-01-01T01:00:00Z')),
            ['ref'],
        );
        $this->assertSame('role:R2', $onlySelf->errors['ref']);
        $this->assertSame((int) $approver->id, $this->store->get($tenant->id, 'change_order', 703)['approver_id']);
        $this->assertSame(0, ApprovalRecord::query()->count());

        $target = $this->makeApprovalUser($tenant);
        $target->roles()->attach($r2->id, ['tenant_id' => $tenant->id]);
        $result = $this->service->processTimeout($approver, 'change_order', 703, CarbonImmutable::parse('2026-01-01T01:00:00Z'));
        $this->assertTrue($result['escalated']);
        $this->assertSame((int) $target->id, $result['subject']['approver_id']);

        $tenant2 = $this->makeApprovalTenant();
        [$approver2] = $this->makeRoleUser($tenant2, 'R1');
        $submitter2 = $this->makeApprovalUser($tenant2);
        $this->setRoute($tenant2->id, 'change_order', [
            'routes' => [['default' => true, 'approvers' => ['role:R1']]],
            'timeout' => ['escalate_after_minutes' => 10],
        ]);
        $this->seedSubject($tenant2, 'change_order', 704, $submitter2, 'pending', (int) $approver2->id, '2026-01-01T00:00:00+00:00');
        $noRef = $this->assertApprovalError(
            ApprovalException::APPROVER_UNAVAILABLE,
            422,
            fn () => $this->service->processTimeout($approver2, 'change_order', 704, CarbonImmutable::parse('2026-01-01T01:00:00Z')),
            ['ref'],
        );
        $this->assertSame('escalate_to', $noRef->errors['ref']);
    }

    public function test_timeout_noops_for_non_pending_not_due_and_no_approver(): void
    {
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup('change_order', [
            'timeout' => ['remind_after_minutes' => 60],
        ]);
        $now = CarbonImmutable::parse('2026-01-01T02:00:00Z');

        $this->seedSubject($tenant, 'change_order', 705, $submitter, 'approved', (int) $approver->id, '2026-01-01T00:00:00+00:00', '2026-01-01T01:00:00+00:00');
        $nonPending = $this->service->processTimeout($approver, 'change_order', 705, $now);
        $this->assertSame('not_pending', $nonPending['reason']);
        $this->assertSame([], $nonPending['records']);

        $this->seedSubject($tenant, 'change_order', 706, $submitter, 'pending', (int) $approver->id, '2026-01-01T01:30:00+00:00');
        $notDue = $this->service->processTimeout($approver, 'change_order', 706, $now);
        $this->assertSame('not_due', $notDue['reason']);
        $this->assertFalse($notDue['reminded']);

        $this->seedSubject($tenant, 'change_order', 707, $submitter, 'pending', null, '2026-01-01T00:00:00+00:00');
        $noApprover = $this->service->processTimeout($approver, 'change_order', 707, $now);
        $this->assertSame('no_approver', $noApprover['reason']);
        $this->assertFalse($noApprover['reminded']);

        $this->assertApprovalError(
            ApprovalException::NOT_FOUND,
            404,
            fn () => $this->service->processTimeout($approver, 'change_order', 999, $now),
        );
        $this->assertApprovalError(
            ApprovalException::VALIDATION_FAILED,
            422,
            fn () => $this->service->processTimeout($approver, 'Bad-Type', 706, $now),
            ['business_type'],
        );
        $this->assertApprovalError(
            ApprovalException::VALIDATION_FAILED,
            422,
            fn () => $this->service->processTimeout($approver, 'change_order', 0, $now),
            ['business_id'],
        );

        $disabled = $this->makeApprovalUser($tenant, ['status' => 'disabled']);
        $this->assertApprovalError(
            ApprovalException::FORBIDDEN,
            403,
            fn () => $this->service->processTimeout($disabled, 'change_order', 706, $now),
        );
        $this->assertSame(0, ApprovalRecord::query()->count());
    }

    public function test_timeout_alias_delegates_to_process_timeout(): void
    {
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup('change_order', [
            'timeout' => ['remind_after_minutes' => 60],
        ]);
        $this->seedSubject($tenant, 'change_order', 708, $submitter, 'pending', (int) $approver->id, '2026-01-01T00:00:00+00:00');

        $result = $this->service->timeout($approver, 'change_order', 708, CarbonImmutable::parse('2026-01-01T02:00:00Z'));
        $this->assertTrue($result['reminded']);
        $this->assertSame('reminded', $result['reason']);
        $this->assertSame(1, ApprovalRecord::query()->count());
    }
}
