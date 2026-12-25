<?php

namespace Tests\Feature;

use App\Domain\Approval\ApprovalException;
use App\Domain\Flow\DomainEvent;
use App\Models\ApprovalRecord;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Support\ApprovalFixtures;
use Tests\TestCase;

require_once __DIR__.'/../Support/ApprovalSubjectStoreFake.php';
require_once __DIR__.'/../Support/ApprovalFixtures.php';

class ApprovalTransferWithdrawTest extends TestCase
{
    use ApprovalFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpApproval();
    }

    public function test_transfer_moves_pending_approval_and_records_b11_audit_and_event(): void
    {
        Event::fake([DomainEvent::class]);
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup();
        $target = $this->makeApprovalUser($tenant);
        $this->seedPending($tenant, 'change_order', 601, $submitter, $approver);

        $result = $this->service->transfer($approver, 'change_order', 601, (int) $target->id, ' delegate ', 'req-tr-1');

        $this->assertSame('pending', $result['subject']['approval_status']);
        $this->assertSame((int) $target->id, $result['subject']['approver_id']);
        $this->assertFalse($result['idempotent']);
        $record = ApprovalRecord::query()->sole();
        $this->assertSame('transfer', $record->action);
        $this->assertSame((int) $approver->id, (int) $record->approver_id);
        $this->assertSame((int) $approver->id, (int) $record->original_approver_id);
        $this->assertSame('delegate', $record->comment);
        $this->assertSame('req-tr-1', $record->request_id);
        $this->assertSame((int) $tenant->id, (int) $record->tenant_id);
        $this->assertSame((int) $approver->id, $record->related_ids['from_approver_id'] ?? null);
        $this->assertSame((int) $target->id, $record->related_ids['to_approver_id'] ?? null);
        $this->assertSame((int) $record->id, $result['record']['id'] ?? null);

        $log = $this->approvalLogs()->sole();
        $this->assertSame('approval.transfer', $log->action);
        $this->assertSame((int) $approver->id, $log->actor_id);
        $this->assertSame((int) $record->id, $log->related_approval_id);
        $this->assertSame((int) $approver->id, $log->before_json['approver_id']);
        $this->assertSame((int) $target->id, $log->after_json['approver_id']);

        Event::assertDispatchedTimes(DomainEvent::class, 1);
        Event::assertDispatched(DomainEvent::class, function (DomainEvent $event) use ($approver, $target, $record): bool {
            return $event->name() === 'approval.transferred'
                && $event->record['approver_id'] === (int) $target->id
                && $event->before['approver_id'] === (int) $approver->id
                && $event->after['approver_id'] === (int) $target->id
                && $event->context['approval_record_id'] === (int) $record->id
                && $event->context['transfer_to_user_id'] === (int) $target->id
                && $event->context['original_approver_id'] === (int) $approver->id
                && $event->context['comment'] === 'delegate'
                && $event->context['request_id'] === 'req-tr-1';
        });

        $approved = $this->service->approve($target, 'change_order', 601, 'fine');
        $this->assertSame('approved', $approved['subject']['approval_status']);
        $this->assertSame((int) $target->id, $approved['record']['approver_id'] ?? null);
    }

    public function test_transfer_replay_and_authorization(): void
    {
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup();
        $stranger = $this->makeApprovalUser($tenant);
        $target = $this->makeApprovalUser($tenant);
        $this->seedPending($tenant, 'change_order', 602, $submitter, $approver);

        $first = $this->service->transfer($approver, 'change_order', 602, (int) $target->id, null, 'req-tr-2');
        $replay = $this->service->transfer($approver, 'change_order', 602, (int) $target->id, null, 'req-tr-2');
        $this->assertTrue($replay['idempotent']);
        $this->assertSame($first['record']['id'] ?? null, $replay['record']['id'] ?? null);
        $this->assertSame((int) $target->id, $replay['subject']['approver_id']);
        $this->assertSame(1, ApprovalRecord::query()->count());
        $this->assertSame(1, $this->approvalLogs()->count());

        $this->assertApprovalError(
            ApprovalException::FORBIDDEN,
            403,
            fn () => $this->service->approve($approver, 'change_order', 602),
        );
        $this->assertApprovalError(
            ApprovalException::FORBIDDEN,
            403,
            fn () => $this->service->transfer($approver, 'change_order', 602, (int) $stranger->id),
        );
        $this->assertApprovalError(
            ApprovalException::FORBIDDEN,
            403,
            fn () => $this->service->transfer($stranger, 'change_order', 602, (int) $stranger->id),
        );
        $this->assertApprovalError(
            ApprovalException::VALIDATION_FAILED,
            422,
            fn () => $this->service->transfer($target, 'change_order', 602, (int) $stranger->id, null, 'bad id!'),
            ['request_id'],
        );
    }

    public function test_transfer_rejects_invalid_targets(): void
    {
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup();
        $otherTenant = $this->makeApprovalTenant();
        $foreign = $this->makeApprovalUser($otherTenant);
        $disabled = $this->makeApprovalUser($tenant, ['status' => 'disabled']);
        $locked = $this->makeApprovalUser($tenant, ['locked_until' => CarbonImmutable::now()->addHour()]);
        $this->seedPending($tenant, 'change_order', 603, $submitter, $approver);

        $cases = [
            [0, 'invalid'],
            [(int) $approver->id, 'self'],
            [(int) $submitter->id, 'submitter'],
            [(int) $foreign->id, 'not_found'],
            [999999, 'not_found'],
            [(int) $disabled->id, 'inactive'],
            [(int) $locked->id, 'inactive'],
        ];

        foreach ($cases as [$targetId, $reason]) {
            $exception = $this->assertApprovalError(
                ApprovalException::VALIDATION_FAILED,
                422,
                fn () => $this->service->transfer($approver, 'change_order', 603, $targetId),
                ['transfer_to_user_id'],
            );
            $this->assertSame($reason, $exception->errors['transfer_to_user_id']);
        }

        $this->assertSame((int) $approver->id, $this->store->get($tenant->id, 'change_order', 603)['approver_id']);
        $this->assertSame(0, ApprovalRecord::query()->count());
        $this->assertSame(0, $this->approvalLogs()->count());
    }

    public function test_transfer_disallowed_non_pending_and_comment_validation(): void
    {
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup('change_order', ['allow_transfer' => false]);
        $target = $this->makeApprovalUser($tenant);
        $this->seedPending($tenant, 'change_order', 604, $submitter, $approver);

        $this->assertApprovalError(
            ApprovalException::TRANSFER_NOT_ALLOWED,
            403,
            fn () => $this->service->transfer($approver, 'change_order', 604, (int) $target->id),
        );
        $this->assertApprovalError(
            ApprovalException::VALIDATION_FAILED,
            422,
            fn () => $this->service->transfer($approver, 'change_order', 604, (int) $target->id, str_repeat('c', 2001)),
            ['comment'],
        );
        $this->assertSame((int) $approver->id, $this->store->get($tenant->id, 'change_order', 604)['approver_id']);

        [$tenant2, $submitter2, $approver2] = $this->makeApprovalSetup();
        $target2 = $this->makeApprovalUser($tenant2);
        $this->seedSubject($tenant2, 'change_order', 605, $submitter2, 'approved', (int) $approver2->id);
        $notPending = $this->assertApprovalError(
            ApprovalException::NOT_PENDING,
            409,
            fn () => $this->service->transfer($approver2, 'change_order', 605, (int) $target2->id),
            ['current_status'],
        );
        $this->assertSame('approved', $notPending->errors['current_status']);
    }

    public function test_withdraw_cancels_pending_and_records_b11_audit_and_event(): void
    {
        Event::fake([DomainEvent::class]);
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup();
        $this->seedPending($tenant, 'change_order', 606, $submitter, $approver);

        $result = $this->service->withdraw($submitter, 'change_order', 606, ' changed mind ', 'req-wd-1');

        $this->assertSame('withdrawn', $result['subject']['approval_status']);
        $this->assertNotNull($result['subject']['decided_at']);
        $this->assertFalse($result['idempotent']);
        $record = ApprovalRecord::query()->sole();
        $this->assertSame('withdraw', $record->action);
        $this->assertSame((int) $submitter->id, (int) $record->approver_id);
        $this->assertNull($record->original_approver_id);
        $this->assertSame('changed mind', $record->comment);
        $this->assertSame('req-wd-1', $record->request_id);
        $this->assertSame((int) $approver->id, $record->related_ids['current_approver_id'] ?? null);
        $this->assertSame((int) $tenant->id, (int) $record->tenant_id);

        $log = $this->approvalLogs()->sole();
        $this->assertSame('approval.withdraw', $log->action);
        $this->assertSame((int) $submitter->id, $log->actor_id);
        $this->assertSame((int) $record->id, $log->related_approval_id);
        $this->assertSame('pending', $log->before_json['approval_status']);
        $this->assertSame('withdrawn', $log->after_json['approval_status']);

        Event::assertDispatchedTimes(DomainEvent::class, 1);
        Event::assertDispatched(DomainEvent::class, function (DomainEvent $event) use ($submitter, $record): bool {
            return $event->name() === 'approval.withdrawn'
                && $event->record['approval_status'] === 'withdrawn'
                && $event->before['approval_status'] === 'pending'
                && $event->after['approval_status'] === 'withdrawn'
                && $event->context['approval_record_id'] === (int) $record->id
                && $event->context['actor_id'] === (int) $submitter->id
                && $event->context['comment'] === 'changed mind'
                && $event->context['request_id'] === 'req-wd-1';
        });
    }

    public function test_withdraw_replay_idempotency_and_authorization(): void
    {
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup();
        $this->seedPending($tenant, 'change_order', 607, $submitter, $approver);

        $first = $this->service->withdraw($submitter, 'change_order', 607, null, 'req-wd-2');
        $replay = $this->service->withdraw($submitter, 'change_order', 607, null, 'req-wd-2');
        $this->assertTrue($replay['idempotent']);
        $this->assertSame($first['record']['id'] ?? null, $replay['record']['id'] ?? null);
        $this->assertSame('withdrawn', $replay['subject']['approval_status']);

        $again = $this->service->withdraw($submitter, 'change_order', 607);
        $this->assertTrue($again['idempotent']);
        $this->assertNull($again['record']);
        $this->assertSame(1, ApprovalRecord::query()->count());
        $this->assertSame(1, $this->approvalLogs()->count());

        $this->seedPending($tenant, 'change_order', 608, $submitter, $approver);
        $this->assertApprovalError(
            ApprovalException::FORBIDDEN,
            403,
            fn () => $this->service->withdraw($approver, 'change_order', 608),
        );
        $this->assertApprovalError(
            ApprovalException::VALIDATION_FAILED,
            422,
            fn () => $this->service->withdraw($submitter, 'change_order', 608, null, ''),
            ['request_id'],
        );
        $this->assertSame('pending', $this->store->get($tenant->id, 'change_order', 608)['approval_status']);
    }

    public function test_withdraw_disallowed_and_non_pending(): void
    {
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup('change_order', ['allow_withdraw' => false]);
        $this->seedPending($tenant, 'change_order', 609, $submitter, $approver);

        $this->assertApprovalError(
            ApprovalException::WITHDRAW_NOT_ALLOWED,
            403,
            fn () => $this->service->withdraw($submitter, 'change_order', 609),
        );
        $this->assertApprovalError(
            ApprovalException::VALIDATION_FAILED,
            422,
            fn () => $this->service->withdraw($submitter, 'change_order', 609, str_repeat('d', 2001)),
            ['comment'],
        );
        $this->assertSame('pending', $this->store->get($tenant->id, 'change_order', 609)['approval_status']);

        [$tenant2, $submitter2, $approver2] = $this->makeApprovalSetup();
        $this->seedSubject($tenant2, 'change_order', 610, $submitter2, 'approved', (int) $approver2->id);
        $this->seedSubject($tenant2, 'change_order', 611, $submitter2, 'rejected', (int) $approver2->id);
        $approved = $this->assertApprovalError(
            ApprovalException::NOT_PENDING,
            409,
            fn () => $this->service->withdraw($submitter2, 'change_order', 610),
            ['current_status'],
        );
        $this->assertSame('approved', $approved->errors['current_status']);
        $rejected = $this->assertApprovalError(
            ApprovalException::NOT_PENDING,
            409,
            fn () => $this->service->withdraw($submitter2, 'change_order', 611),
        );
        $this->assertSame('rejected', $rejected->errors['current_status']);
    }
}
