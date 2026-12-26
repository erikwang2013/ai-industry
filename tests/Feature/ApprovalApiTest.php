<?php

namespace Tests\Feature;

use App\Domain\Audit\OperationLogger;
use App\Models\Attachment;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\SysUser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApprovalFixtures;
use Tests\Support\RecordTestKit;
use Tests\TestCase;

require_once __DIR__.'/../Support/ApprovalSubjectStoreFake.php';
require_once __DIR__.'/../Support/ApprovalFixtures.php';
require_once __DIR__.'/../Support/RecordTestKit.php';

class ApprovalApiTest extends TestCase
{
    use ApprovalFixtures;
    use RefreshDatabase;

    /** @var list<int> */
    private array $tenantIds = [];

    private SysTenant $tenant;

    private SysUser $approver;

    private SysUser $submitter;

    private SysUser $stranger;

    private SysUser $outsider;

    private SysUser $noPerm;

    private SysUser $plain;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-26 10:00:00');
        CarbonImmutable::setTestNow('2026-12-26 10:00:00');
        $this->setUpApproval();
        $this->tenant = $this->makeApprovalTenant();
        [$this->approver] = $this->makeRoleUser($this->tenant, 'R_APPROVER', [
            'permissions' => ['archetype_defaults' => false, 'actions' => ['approval.read', 'approval.approve']],
        ]);
        [$this->submitter] = $this->makeRoleUser($this->tenant, 'R_SUBMITTER', [
            'permissions' => ['archetype_defaults' => false, 'actions' => ['approval.read']],
        ]);
        [$this->stranger] = $this->makeRoleUser($this->tenant, 'R_READER', [
            'permissions' => ['archetype_defaults' => false, 'actions' => ['approval.read']],
        ]);
        [$this->noPerm] = $this->makeRoleUser($this->tenant, 'R_NONE', [
            'permissions' => ['archetype_defaults' => false],
        ]);
        $otherTenant = $this->makeApprovalTenant();
        [$this->outsider] = $this->makeRoleUser($otherTenant, 'R_OUT', [
            'permissions' => ['archetype_defaults' => false, 'actions' => ['approval.read', 'approval.approve']],
        ]);
        $this->plain = $this->makeApprovalUser($this->tenant);
        $this->setRoute($this->tenant->id, 'change_order', [
            'routes' => [['default' => true, 'approvers' => ['role:R_APPROVER'], 'fallback' => 'user:'.$this->approver->id]],
            'allow_transfer' => true,
            'allow_withdraw' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        RecordTestKit::dropTenantSchemas($this->tenantIds);
        parent::tearDown();
    }

    public function test_approval_routes_require_authentication(): void
    {
        $this->getJson('/api/v1/approvals/inbox')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->getJson('/api/v1/approvals/outbox')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->getJson('/api/v1/approvals/change_order/1')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/approvals/change_order/1/approve', [])->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/approvals/change_order/1/reject', [])->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/approvals/change_order/1/transfer', [])->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/approvals/change_order/1/withdraw', [])->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_permissions_and_request_validation(): void
    {
        $this->asUser($this->plain)->getJson('/api/v1/approvals/inbox')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $log = $this->lastLog('access', 'denied');
        $this->assertSame(['approval', null, 'no_enabled_role', (int) $this->plain->id, 'approval.read', 'approval', 'GET /api/v1/approvals/inbox'], [
            $log->object_type, $log->object_id, $log->reason, (int) $log->actor_id,
            $log->after_json['permission'] ?? null, $log->after_json['resource'] ?? null, $log->after_json['route'] ?? null,
        ]);

        $this->asUser($this->noPerm)->getJson('/api/v1/approvals/outbox')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $noPerm = $this->lastLog('access', 'denied');
        $this->assertSame(['permission_missing', 'approval.read', 'approval'], [
            $noPerm->reason, $noPerm->after_json['permission'] ?? null, $noPerm->after_json['resource'] ?? null,
        ]);
        $this->asUser($this->noPerm)->getJson('/api/v1/approvals/change_order/1')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $this->asUser($this->submitter)->postJson('/api/v1/approvals/change_order/1/approve', [])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $actionDenied = $this->lastLog('access', 'denied');
        $this->assertSame(['permission_missing', 'approval.approve', (int) $this->submitter->id], [
            $actionDenied->reason, $actionDenied->after_json['permission'] ?? null, (int) $actionDenied->actor_id,
        ]);

        $this->asUser($this->approver)->getJson('/api/v1/approvals/inbox?page=0')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['page']]);
        $this->asUser($this->approver)->getJson('/api/v1/approvals/inbox?business_type=Bad-Type')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['business_type']]);
        $this->asUser($this->approver)->getJson('/api/v1/approvals/outbox?page_size=abc')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['page_size']]);
        $this->asUser($this->approver)->getJson('/api/v1/approvals/Bad-Type/1')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonPath('errors.business_type', 'invalid');
        $this->asUser($this->approver)->getJson('/api/v1/approvals/change_order/0')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonPath('errors.business_id', 'invalid');
        $this->asUser($this->approver)->getJson('/api/v1/approvals/change_order/999')
            ->assertStatus(404)->assertJsonPath('code', 'APPROVAL_NOT_FOUND');

        $this->seedPending($this->tenant, 'change_order', 1, $this->submitter, $this->approver);
        $this->asUser($this->stranger)->getJson('/api/v1/approvals/change_order/1')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($this->approver)->getJson('/api/v1/approvals/change_order/1')->assertOk();
        $this->asUser($this->submitter)->getJson('/api/v1/approvals/change_order/1')->assertOk();

        $this->setRoute($this->tenant->id, 'no_flags', [
            'routes' => [['default' => true, 'approvers' => ['user:'.$this->approver->id]]],
            'allow_transfer' => false,
            'allow_withdraw' => false,
        ]);
        $this->seedPending($this->tenant, 'no_flags', 2, $this->submitter, $this->approver);
        $approverView = $this->data($this->asUser($this->approver)->getJson('/api/v1/approvals/no_flags/2')->assertOk());
        $this->assertSame([['approve', 'reject'], false, false], [
            $approverView['available_actions'], $approverView['allow_transfer'], $approverView['allow_withdraw'],
        ]);
        $submitterView = $this->data($this->asUser($this->submitter)->getJson('/api/v1/approvals/no_flags/2')->assertOk());
        $this->assertSame([[], false, false], [
            $submitterView['available_actions'], $submitterView['allow_transfer'], $submitterView['allow_withdraw'],
        ]);
    }

    public function test_inbox_outbox_pagination_timeout_states_and_tenant_isolation(): void
    {
        $base = ['routes' => [['default' => true, 'approvers' => ['user:'.$this->approver->id]]]];
        $this->setRoute($this->tenant->id, 'change_order', $base + ['timeout' => ['remind_after_minutes' => 60, 'escalate_after_minutes' => 300]]);
        $this->setRoute($this->tenant->id, 'leave_request', $base + ['timeout' => ['remind_after_minutes' => 60, 'escalate_after_minutes' => 120]]);
        $this->setRoute($this->tenant->id, 'plain_type', $base);

        $this->seedSubject($this->tenant, 'change_order', 1, $this->submitter, 'pending', (int) $this->approver->id, '2026-12-26T09:30:00Z');
        $this->seedSubject($this->tenant, 'change_order', 2, $this->submitter, 'pending', (int) $this->approver->id, '2026-12-26T08:00:00Z');
        $this->seedSubject($this->tenant, 'leave_request', 3, $this->submitter, 'pending', (int) $this->approver->id, '2026-12-26T07:00:00Z');
        $this->seedSubject($this->tenant, 'plain_type', 4, $this->submitter, 'pending', (int) $this->approver->id, '2026-12-26T07:00:00Z');
        $this->seedSubject($this->tenant, 'change_order', 5, $this->submitter, 'pending', (int) $this->submitter->id, '2026-12-26T09:50:00Z');
        $this->seedSubject($this->tenant, 'change_order', 6, $this->submitter, 'approved', (int) $this->approver->id, '2026-12-26T09:00:00Z', '2026-12-26T09:10:00Z');
        $this->seedSubject($this->tenant, 'leave_request', 7, $this->submitter, 'pending', (int) $this->approver->id, '2026-12-26T09:40:00Z');

        $inbox = $this->data($this->asUser($this->approver)->getJson('/api/v1/approvals/inbox')->assertOk());
        $this->assertSame([5, 1, 20], [$inbox['total'], $inbox['page'], $inbox['page_size']]);
        $items = $inbox['items'];
        $this->assertIsArray($items);
        $states = [];
        foreach ($items as $item) {
            $this->assertIsArray($item);
            $this->assertArrayHasKey('timeout_state', $item);
            $states[(string) $item['business_type'].'#'.(string) $item['business_id']] = $item['timeout_state'];
        }
        ksort($states);
        $this->assertSame([
            'change_order#1' => 'ok',
            'change_order#2' => 'remind_due',
            'leave_request#3' => 'escalate_due',
            'leave_request#7' => 'ok',
            'plain_type#4' => null,
        ], $states);

        $filtered = $this->data($this->asUser($this->approver)->getJson('/api/v1/approvals/inbox?business_type=change_order')->assertOk());
        $this->assertSame(2, $filtered['total']);
        $statusFiltered = $this->data($this->asUser($this->approver)->getJson('/api/v1/approvals/inbox?status=approved')->assertOk());
        $this->assertSame(0, $statusFiltered['total']);
        $page1 = $this->data($this->asUser($this->approver)->getJson('/api/v1/approvals/inbox?page=2&page_size=2')->assertOk());
        $this->assertSame([5, 2, 2], [$page1['total'], $page1['page'], $page1['page_size']]);
        $this->assertIsArray($page1['items']);
        $this->assertCount(2, $page1['items']);
        $clamped = $this->data($this->asUser($this->approver)->getJson('/api/v1/approvals/inbox?page_size=1000')->assertOk());
        $this->assertSame(100, $clamped['page_size']);

        $outbox = $this->data($this->asUser($this->submitter)->getJson('/api/v1/approvals/outbox')->assertOk());
        $this->assertSame([7, [], 1, 20], [$outbox['total'], $outbox['processed'], $outbox['page'], $outbox['page_size']]);
        $submitted = $outbox['items'];
        $this->assertIsArray($submitted);
        $ids = [];
        foreach ($submitted as $item) {
            $this->assertIsArray($item);
            $ids[] = $item['business_id'];
        }
        sort($ids);
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], $ids);
        $leave = $this->data($this->asUser($this->submitter)->getJson('/api/v1/approvals/outbox?business_type=leave_request')->assertOk());
        $this->assertSame(2, $leave['total']);
        $approved = $this->data($this->asUser($this->submitter)->getJson('/api/v1/approvals/outbox?status=approved')->assertOk());
        $this->assertSame(1, $approved['total']);
        $pagedOutbox = $this->data($this->asUser($this->submitter)->getJson('/api/v1/approvals/outbox?page=2&page_size=2')->assertOk());
        $this->assertSame([7, 2, 2], [$pagedOutbox['total'], $pagedOutbox['page'], $pagedOutbox['page_size']]);
        $this->assertIsArray($pagedOutbox['items']);
        $this->assertCount(2, $pagedOutbox['items']);

        $otherInbox = $this->data($this->asUser($this->outsider)->getJson('/api/v1/approvals/inbox')->assertOk());
        $this->assertSame([0, []], [$otherInbox['total'], $otherInbox['items']]);
        $this->asUser($this->outsider)->getJson('/api/v1/approvals/change_order/1')
            ->assertStatus(404)->assertJsonPath('code', 'APPROVAL_NOT_FOUND');
        $this->asUser($this->outsider)->postJson('/api/v1/approvals/change_order/1/approve', [])
            ->assertStatus(404)->assertJsonPath('code', 'APPROVAL_NOT_FOUND');
        $still = $this->data($this->asUser($this->approver)->getJson('/api/v1/approvals/change_order/1')->assertOk());
        $this->assertSame('pending', $still['subject']['approval_status']);
    }

    public function test_show_detail_actions_flags_and_enrichment(): void
    {
        RecordTestKit::installPack($this->tenant);
        $this->tenantIds[] = (int) $this->tenant->id;
        $demoId = RecordTestKit::seedDemo($this->tenant, ['title' => '演示标题', 'qty' => 2]);

        $active = Attachment::create([
            'tenant_id' => $this->tenant->id, 'business_type' => 'demo_item', 'business_id' => $demoId,
            'field_code' => 'file_id', 'filename' => 'spec.pdf', 'mime' => 'application/pdf', 'size_bytes' => 128,
            'storage_driver' => 'local', 'storage_path' => 'attachments/'.$this->tenant->id.'/demo_item/2026/12/spec.pdf',
            'version' => 1, 'sha256' => str_repeat('a', 64), 'sensitivity_level' => 'internal',
            'watermark_flag' => false, 'uploaded_by' => (int) $this->submitter->id, 'status' => 'active',
        ]);
        Attachment::create([
            'tenant_id' => $this->tenant->id, 'business_type' => 'demo_item', 'business_id' => $demoId,
            'field_code' => 'file_id', 'filename' => 'old.pdf', 'mime' => 'application/pdf', 'size_bytes' => 64,
            'storage_driver' => 'local', 'storage_path' => 'attachments/'.$this->tenant->id.'/demo_item/2026/12/old.pdf',
            'version' => 2, 'sha256' => str_repeat('b', 64), 'sensitivity_level' => 'internal',
            'watermark_flag' => false, 'uploaded_by' => (int) $this->submitter->id, 'status' => 'deleted',
        ]);
        $this->app->make(OperationLogger::class)->log(
            action: 'record.update',
            objectType: 'demo_item',
            objectId: (string) $demoId,
            before: ['title' => '旧稿', 'price' => '99.00', 'qty' => 1],
            after: ['title' => '新稿', 'price' => '88.00', 'qty' => 2],
            overrides: [
                'tenant_id' => $this->tenant->id, 'actor_type' => 'human',
                'actor_id' => (int) $this->submitter->id, 'request_id' => 'req-detail-1',
            ],
        );
        $this->setRoute($this->tenant->id, 'demo_item', [
            'routes' => [['default' => true, 'approvers' => ['role:R_APPROVER']]],
            'allow_transfer' => true,
            'allow_withdraw' => true,
        ]);
        $this->seedPending($this->tenant, 'demo_item', $demoId, $this->submitter, $this->approver);

        $approverView = $this->data($this->asUser($this->approver)->getJson('/api/v1/approvals/demo_item/'.$demoId)->assertOk());
        $this->assertSame([
            'subject', 'business_summary', 'before_after', 'attachments',
            'ai_summary', 'history', 'available_actions', 'allow_transfer', 'allow_withdraw',
        ], array_keys($approverView));
        $subject = $approverView['subject'];
        $this->assertIsArray($subject);
        $this->assertSame(['demo_item', $demoId, (int) $this->submitter->id, 'pending', (int) $this->approver->id], [
            $subject['business_type'], $subject['business_id'], $subject['submitter_id'],
            $subject['approval_status'], $subject['approver_id'],
        ]);
        $summary = $approverView['business_summary'];
        $this->assertIsArray($summary);
        $this->assertSame([$demoId, '演示标题'], [$summary['id'], $summary['title']]);
        $this->assertArrayNotHasKey('price', $summary);
        $beforeAfter = $approverView['before_after'];
        $this->assertIsArray($beforeAfter);
        $this->assertSame(['record.update', (int) $this->submitter->id, 'req-detail-1'], [
            $beforeAfter['action'], $beforeAfter['actor_id'], $beforeAfter['request_id'],
        ]);
        $before = $beforeAfter['before'];
        $after = $beforeAfter['after'];
        $this->assertIsArray($before);
        $this->assertIsArray($after);
        $this->assertSame('旧稿', $before['title']);
        $this->assertSame('新稿', $after['title']);
        $this->assertArrayNotHasKey('price', $before);
        $this->assertArrayNotHasKey('price', $after);
        $attachments = $approverView['attachments'];
        $this->assertIsArray($attachments);
        $this->assertCount(1, $attachments);
        $this->assertIsArray($attachments[0]);
        $this->assertSame([
            'attachment_id', 'field_code', 'filename', 'mime', 'size_bytes', 'sensitivity_level', 'download_url',
        ], array_keys($attachments[0]));
        $this->assertSame([
            (int) $active->id, 'file_id', 'spec.pdf', 'application/pdf', 128, 'internal',
            '/api/v1/attachments/'.$active->id.'/download',
        ], array_values($attachments[0]));
        $this->assertNull($approverView['ai_summary']);
        $this->assertSame([], $approverView['history']);
        $this->assertSame([['approve', 'reject', 'transfer'], true, true], [
            $approverView['available_actions'], $approverView['allow_transfer'], $approverView['allow_withdraw'],
        ]);

        $submitterView = $this->data($this->asUser($this->submitter)->getJson('/api/v1/approvals/demo_item/'.$demoId)->assertOk());
        $this->assertSame(['withdraw'], $submitterView['available_actions']);
        $this->asUser($this->stranger)->getJson('/api/v1/approvals/demo_item/'.$demoId)
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $this->asUser($this->approver)->postJson('/api/v1/approvals/demo_item/'.$demoId.'/approve', ['comment' => 'ok'])->assertOk();
        $afterApprove = $this->data($this->asUser($this->approver)->getJson('/api/v1/approvals/demo_item/'.$demoId)->assertOk());
        $this->assertSame([], $afterApprove['available_actions']);
        $history = $afterApprove['history'];
        $this->assertIsArray($history);
        $this->assertCount(1, $history);
        $this->assertIsArray($history[0]);
        $this->assertSame(['approve', (int) $this->approver->id, 'ok'], [
            $history[0]['action'], $history[0]['approver_id'], $history[0]['comment'],
        ]);
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('approval-api-test')->plainTextToken);
    }

    private function lastLog(string $action, string $result = 'success', ?int $tenantId = null): OperationLog
    {
        $log = OperationLog::query()
            ->where('tenant_id', $tenantId ?? $this->tenant->id)
            ->where('action', $action)
            ->where('result', $result)
            ->orderByDesc('id')
            ->first();
        $this->assertInstanceOf(OperationLog::class, $log);

        return $log;
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function data(TestResponse $response): array
    {
        $data = $response->json('data');
        $this->assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }
}
