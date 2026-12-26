<?php

namespace Tests\Feature;

use App\Domain\Approval\ApprovalException;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ApprovalFixtures;
use Tests\TestCase;

require_once __DIR__.'/../Support/ApprovalSubjectStoreFake.php';
require_once __DIR__.'/../Support/ApprovalFixtures.php';

class ApprovalQueryTest extends TestCase
{
    use ApprovalFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpApproval();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_inbox_lists_pending_for_approver_with_timeout_state_and_filters(): void
    {
        $tenant = $this->makeApprovalTenant(['timezone' => 'UTC']);
        $approver = $this->makeApprovalUser($tenant);
        $other = $this->makeApprovalUser($tenant);
        $route = ['routes' => [['default' => true, 'approvers' => ['user:'.$approver->id]]]];
        $this->setRoute($tenant->id, 'type_a', $route + ['timeout' => ['remind_after_minutes' => 60, 'escalate_after_minutes' => 300]]);
        $this->setRoute($tenant->id, 'type_b', $route + ['timeout' => ['remind_after_minutes' => 60, 'escalate_after_minutes' => 120]]);
        $this->setRoute($tenant->id, 'type_c', $route);

        $this->seedSubject($tenant, 'type_a', 1, $other, 'pending', (int) $approver->id, '2026-01-01T02:30:00+00:00');
        $this->seedSubject($tenant, 'type_a', 2, $other, 'pending', (int) $approver->id, '2026-01-01T01:00:00+00:00');
        $this->seedSubject($tenant, 'type_b', 1, $other, 'pending', (int) $approver->id, '2026-01-01T00:00:00+00:00');
        $this->seedSubject($tenant, 'type_c', 1, $other, 'pending', (int) $approver->id, '2026-01-01T00:00:00+00:00');
        $this->seedSubject($tenant, 'type_a', 3, $other, 'pending', (int) $other->id, '2026-01-01T00:00:00+00:00');
        $this->seedSubject($tenant, 'type_a', 4, $other, 'approved', (int) $approver->id, '2026-01-01T00:00:00+00:00', '2026-01-01T01:00:00+00:00');

        CarbonImmutable::setTestNow('2026-01-01T03:00:00Z');
        $items = $this->service->inbox($approver);
        $this->assertCount(4, $items);

        $indexed = [];
        foreach ($items as $item) {
            $indexed[$item['business_type'].'#'.$item['business_id']] = $item['timeout_state'];
        }
        $this->assertSame('ok', $indexed['type_a#1']);
        $this->assertSame('remind_due', $indexed['type_a#2']);
        $this->assertSame('escalate_due', $indexed['type_b#1']);
        $this->assertArrayHasKey('type_c#1', $indexed);
        $this->assertNull($indexed['type_c#1']);

        $this->assertCount(2, $this->service->inbox($approver, ['business_type' => 'type_a']));
        $this->assertCount(4, $this->service->inbox($approver, ['status' => 'pending']));
        $this->assertCount(0, $this->service->inbox($approver, ['status' => 'approved']));
        $this->assertCount(2, $this->service->inbox($approver, ['limit' => 2]));

        $approver->status = 'disabled';
        $approver->save();
        $this->assertApprovalError(
            ApprovalException::FORBIDDEN,
            403,
            fn () => $this->service->inbox($approver),
        );
    }

    public function test_outbox_combines_submitted_and_processed_actions_with_filters(): void
    {
        $tenant = $this->makeApprovalTenant();
        [$approver] = $this->makeRoleUser($tenant, 'R1');
        $submitter = $this->makeApprovalUser($tenant);
        $target = $this->makeApprovalUser($tenant);
        $routes = ['routes' => [['default' => true, 'approvers' => ['role:R1'], 'fallback' => 'user:'.$approver->id]]];
        $this->setRoute($tenant->id, 'change_order', $routes + ['timeout' => ['remind_after_minutes' => 1]]);
        $this->setRoute($tenant->id, 'leave_request', $routes);

        foreach ([801, 802, 803] as $id) {
            $this->seedSubject($tenant, 'change_order', $id, $submitter);
            $this->service->submit($submitter, 'change_order', $id);
        }
        $this->seedSubject($tenant, 'leave_request', 805, $submitter);
        $this->service->submit($submitter, 'leave_request', 805);

        $this->service->approve($approver, 'change_order', 801, 'yes');
        $this->service->reject($approver, 'change_order', 802, 'no');
        $this->service->transfer($approver, 'change_order', 803, (int) $target->id);

        $this->seedSubject($tenant, 'change_order', 804, $submitter, 'pending', (int) $approver->id, '2020-01-01T00:00:00+00:00');
        $this->service->processTimeout($approver, 'change_order', 804);

        $submitterOutbox = $this->service->outbox($submitter);
        $this->assertEqualsCanonicalizing([801, 802, 803, 804, 805], array_column($submitterOutbox['submitted'], 'business_id'));
        $this->assertSame([], $submitterOutbox['processed']);
        $this->assertEqualsCanonicalizing(
            [805],
            array_column($this->service->outbox($submitter, ['business_type' => 'leave_request'])['submitted'], 'business_id'),
        );
        $this->assertCount(1, $this->service->outbox($submitter, ['limit' => 1])['submitted']);

        $approverOutbox = $this->service->outbox($approver);
        $this->assertSame([], $approverOutbox['submitted']);
        $this->assertEqualsCanonicalizing(
            ['approve', 'reject', 'transfer'],
            array_column($approverOutbox['processed'], 'action'),
        );
        $this->assertCount(3, $approverOutbox['processed']);
        $this->assertSame([], $this->service->outbox($approver, ['business_type' => 'leave_request'])['processed']);
        $this->assertCount(1, $this->service->outbox($approver, ['limit' => 1])['processed']);

        $sample = $approverOutbox['processed'][0];
        $this->assertArrayHasKey('id', $sample);
        $this->assertArrayHasKey('request_id', $sample);
        $this->assertArrayHasKey('acted_at', $sample);

        $other = $this->makeApprovalUser($tenant);
        $this->assertSame([], $this->service->outbox($other)['submitted']);
        $this->assertSame([], $this->service->outbox($other)['processed']);
    }

    public function test_detail_returns_subject_history_and_available_actions(): void
    {
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup();
        $stranger = $this->makeApprovalUser($tenant);
        $this->seedPending($tenant, 'change_order', 901, $submitter, $approver);

        $asApprover = $this->service->detail($approver, 'change_order', 901);
        $this->assertSame('pending', $asApprover['subject']['approval_status']);
        $this->assertSame([], $asApprover['history']);
        $this->assertSame(['approve', 'reject', 'transfer'], $asApprover['available_actions']);
        $this->assertTrue($asApprover['allow_transfer']);
        $this->assertTrue($asApprover['allow_withdraw']);

        $asSubmitter = $this->service->detail($submitter, 'change_order', 901);
        $this->assertSame(['withdraw'], $asSubmitter['available_actions']);

        $this->assertApprovalError(
            ApprovalException::FORBIDDEN,
            403,
            fn () => $this->service->detail($stranger, 'change_order', 901),
        );

        $this->service->approve($approver, 'change_order', 901, 'ok');
        $afterApprove = $this->service->detail($submitter, 'change_order', 901);
        $this->assertSame([], $afterApprove['available_actions']);
        $this->assertCount(1, $afterApprove['history']);
        $this->assertSame('approve', $afterApprove['history'][0]['action']);
        $this->assertSame((int) $approver->id, $afterApprove['history'][0]['approver_id']);
        $this->assertSame('ok', $afterApprove['history'][0]['comment']);
    }

    public function test_detail_after_transfer_and_disabled_flags(): void
    {
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup();
        $target = $this->makeApprovalUser($tenant);
        $this->seedPending($tenant, 'change_order', 902, $submitter, $approver);
        $this->service->transfer($approver, 'change_order', 902, (int) $target->id);

        $old = $this->service->detail($approver, 'change_order', 902);
        $this->assertSame([], $old['available_actions']);
        $this->assertSame(['transfer'], array_column($old['history'], 'action'));

        $new = $this->service->detail($target, 'change_order', 902);
        $this->assertSame(['approve', 'reject', 'transfer'], $new['available_actions']);
        $this->service->approve($target, 'change_order', 902);
        $history = $this->service->detail($target, 'change_order', 902)['history'];
        $this->assertSame(['transfer', 'approve'], array_column($history, 'action'));

        [$tenant2, $submitter2, $approver2] = $this->makeApprovalSetup('change_order', [
            'allow_transfer' => false,
            'allow_withdraw' => false,
        ]);
        $this->seedPending($tenant2, 'change_order', 903, $submitter2, $approver2);
        $restricted = $this->service->detail($approver2, 'change_order', 903);
        $this->assertSame(['approve', 'reject'], $restricted['available_actions']);
        $this->assertFalse($restricted['allow_transfer']);
        $this->assertFalse($restricted['allow_withdraw']);
        $this->assertSame([], $this->service->detail($submitter2, 'change_order', 903)['available_actions']);

        $noRoute = $this->makeApprovalTenant();
        $user = $this->makeApprovalUser($noRoute);
        $orphanApprover = $this->makeApprovalUser($noRoute);
        $this->seedSubject($noRoute, 'change_order', 904, $user, 'pending', (int) $orphanApprover->id, '2026-01-01T00:00:00+00:00');
        $orphan = $this->service->detail($orphanApprover, 'change_order', 904);
        $this->assertSame(['approve', 'reject'], $orphan['available_actions']);
        $this->assertFalse($orphan['allow_transfer']);
        $this->assertFalse($orphan['allow_withdraw']);
        $this->assertSame([], $this->service->detail($user, 'change_order', 904)['available_actions']);
    }

    public function test_detail_validates_input_and_subject_existence(): void
    {
        [$tenant, $submitter, $approver] = $this->makeApprovalSetup();

        $this->assertApprovalError(
            ApprovalException::NOT_FOUND,
            404,
            fn () => $this->service->detail($approver, 'change_order', 999),
        );
        $this->assertApprovalError(
            ApprovalException::VALIDATION_FAILED,
            422,
            fn () => $this->service->detail($approver, 'Bad-Type', 1),
            ['business_type'],
        );
        $this->assertApprovalError(
            ApprovalException::VALIDATION_FAILED,
            422,
            fn () => $this->service->detail($approver, 'change_order', 0),
            ['business_id'],
        );

        $this->seedPending($tenant, 'change_order', 905, $submitter, $approver);
        $submitter->status = 'disabled';
        $submitter->save();
        $this->assertApprovalError(
            ApprovalException::FORBIDDEN,
            403,
            fn () => $this->service->detail($submitter, 'change_order', 905),
        );
    }
}
