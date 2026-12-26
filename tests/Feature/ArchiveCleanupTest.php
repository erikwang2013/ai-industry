<?php

namespace Tests\Feature;

use App\Domain\Archive\ArchiveCleanupService;
use App\Domain\DataRequest\DataRequestService;
use App\Domain\Pack\SqlNaming;
use App\Models\Attachment;
use App\Models\OperationLog;
use App\Models\PackOperationRecord;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\TenantPackBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SwitchFixtures;
use Tests\TestCase;

class ArchiveCleanupTest extends TestCase
{
    use RefreshDatabase;
    use SwitchFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->cleanupSwitchFixtures();
        parent::tearDown();
    }

    public function test_scan_preview_and_not_due_confirm_never_mutate(): void
    {
        [$tenant, $archive, $table, $ids, $admin] = $this->archiveFixture();
        $operator = $this->operatorUser($tenant);
        $endpoint = "/api/v1/admin/archives/{$archive}/cleanup";

        $this->asUser($operator)->postJson($endpoint, [])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $deniedAccess = $this->lastLog('access');
        $this->assertSame($operator->id, $deniedAccess->actor_id);

        $scan = $this->app->make(ArchiveCleanupService::class)->scan((int) $tenant->id);
        $this->assertTrue($scan['dry_run']);
        $this->assertSame($tenant->id, $scan['tenant_id']);
        $this->assertSame(180, $scan['retention_default_days']);
        $this->assertSame(1, $scan['archive_count']);
        $this->assertSame(1, $scan['candidate_count']);
        $this->assertSame(0, $scan['due_count']);
        $this->assertSame('retained', $scan['archives'][0]['status']);
        $this->assertFalse($scan['archives'][0]['due']);

        $preview = $this->asUser($admin)->postJson($endpoint, [
            'approval_id' => 123,
            'reviewer' => 'someone',
        ]);
        $preview->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.ok', true)
            ->assertJsonPath('data.dry_run', true)
            ->assertJsonPath('data.cleaned', false)
            ->assertJsonPath('data.archive_id', $archive)
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.due', false)
            ->assertJsonPath('data.schema_exists', true)
            ->assertJsonPath('data.approval_id', 123)
            ->assertJsonPath('data.reviewer', 'someone');
        $this->assertNoInternalPaths((string) $preview->getContent());
        $this->assertSame(0, OperationLog::query()->where('action', 'archive.cleanup')->count());

        $confirm = $this->asUser($admin)->postJson($endpoint, [
            'approval_id' => 123,
            'reviewer' => 'someone',
            'confirm' => true,
        ]);
        $confirm->assertStatus(409)->assertJsonPath('code', 'PACK_ARCHIVE_NOT_DUE');
        $audit = $this->lastLog('archive.cleanup');
        $this->assertSame('denied', $audit->result);
        $this->assertSame('not_due', $audit->reason);
        $this->assertSame($archive, $audit->object_id);

        $this->assertTrue($this->schemaExists($archive));
        $binding = $this->archivedBinding($tenant);
        $this->assertArrayNotHasKey('cleanup', $binding->config_snapshot ?? []);
        $this->assertSame(0, $this->cleanupSteps($tenant));
        $this->assertSame(3, (int) DB::selectOne('select count(*) as c from "'.$archive.'"."'.$table.'"')->c);

        $otherTenant = $this->wizardTenant(['status' => 'active']);
        $role = $this->makeRole($otherTenant, 'domain_admin', [
            'permissions' => ['admin' => ['archive' => ['read', 'export', 'cleanup']]],
        ]);
        $otherUser = $this->makeUser($otherTenant, ['status' => 'active']);
        $this->assignRole($otherUser, $role);
        $this->asUser($otherUser)->postJson($endpoint, ['approval_id' => 1, 'reviewer' => 'x'])
            ->assertStatus(404)->assertJsonPath('code', 'PACK_ARCHIVE_NOT_FOUND');
        $this->asUser($admin)->postJson('/api/v1/admin/archives/not_an_archive/cleanup', [
            'approval_id' => 1,
            'reviewer' => 'x',
        ])->assertStatus(404)->assertJsonPath('code', 'PACK_ARCHIVE_NOT_FOUND');
        $this->assertCount(3, $ids);
    }

    public function test_approval_dual_review_reviewer_and_proof_validation(): void
    {
        [$tenant, $archive, , , $admin] = $this->archiveFixture();
        $binding = $this->archivedBinding($tenant);
        $this->backdateArchive($binding);
        $applicant = $this->makeUser($tenant, ['status' => 'active']);
        $approver = $this->makeUser($tenant, ['status' => 'active']);
        $reviewer = $this->makeUser($tenant, ['status' => 'active']);
        $endpoint = "/api/v1/admin/archives/{$archive}/cleanup";

        $this->asUser($admin)->postJson($endpoint, ['reviewer' => $reviewer->username, 'confirm' => true])
            ->assertStatus(422)->assertJsonPath('code', 'PACK_CLEANUP_APPROVAL_REQUIRED');
        $this->asUser($admin)->postJson($endpoint, ['approval_id' => 1, 'confirm' => true])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        // Nonexistent approval.
        $this->assertCleanupError($admin, $endpoint, ['approval_id' => 999999, 'reviewer' => $reviewer->username, 'confirm' => true], 409, 'PACK_CLEANUP_APPROVAL_REQUIRED', 'approval_required');
        $this->assertStringContainsString('not found', (string) ($this->lastLog('archive.cleanup')->after_json['issue'] ?? ''));

        // Pending and wrong-type requests.
        $service = $this->app->make(DataRequestService::class);
        $pending = $service->create($applicant, [
            'request_type' => 'retention_cleanup',
            'subject_ref' => 'retention:archive:'.$archive,
            'applicant' => $applicant->username,
            'approver_id' => $approver->id,
            'note' => 'pending retention cleanup',
        ]);
        $this->assertCleanupError($admin, $endpoint, ['approval_id' => $pending['id'], 'reviewer' => $reviewer->username, 'confirm' => true], 409, 'PACK_CLEANUP_APPROVAL_REQUIRED', 'approval_required');
        $this->assertStringContainsString('completed', (string) ($this->lastLog('archive.cleanup')->after_json['issue'] ?? ''));

        $wrongType = $service->create($applicant, [
            'request_type' => 'subject_delete',
            'subject_ref' => 'retention:archive:'.$archive,
            'applicant' => $applicant->username,
            'approver_id' => $approver->id,
            'note' => 'wrong type',
        ]);
        $service->process($applicant, (int) $wrongType['id'], ['action' => 'start', 'note' => 'start']);
        $service->process($approver, (int) $wrongType['id'], ['action' => 'complete', 'result' => 'done']);
        $this->assertCleanupError($admin, $endpoint, ['approval_id' => $wrongType['id'], 'reviewer' => $reviewer->username, 'confirm' => true], 409, 'PACK_CLEANUP_APPROVAL_REQUIRED', 'approval_required');
        $this->assertStringContainsString('request_type', (string) ($this->lastLog('archive.cleanup')->after_json['issue'] ?? ''));

        // Wrong subject and wrong tenant.
        $wrongSubject = $this->createCompletedRetentionRequest($tenant, $archive, $applicant, $approver, null, 'retention:archive:archive_other_20260101T000000Z');
        $this->assertCleanupError($admin, $endpoint, ['approval_id' => $wrongSubject->id, 'reviewer' => $reviewer->username, 'confirm' => true], 409, 'PACK_CLEANUP_APPROVAL_REQUIRED', 'approval_required');
        $this->assertStringContainsString('subject_ref', (string) ($this->lastLog('archive.cleanup')->after_json['issue'] ?? ''));

        $otherTenant = $this->wizardTenant(['status' => 'active']);
        $otherApplicant = $this->makeUser($otherTenant, ['status' => 'active']);
        $otherApprover = $this->makeUser($otherTenant, ['status' => 'active']);
        $wrongTenant = $this->createCompletedRetentionRequest($otherTenant, $archive, $otherApplicant, $otherApprover);
        $this->assertCleanupError($admin, $endpoint, ['approval_id' => $wrongTenant->id, 'reviewer' => $reviewer->username, 'confirm' => true], 409, 'PACK_CLEANUP_APPROVAL_REQUIRED', 'approval_required');
        $this->assertStringContainsString('another tenant', (string) ($this->lastLog('archive.cleanup')->after_json['issue'] ?? ''));

        // One person cannot satisfy dual approval.
        $single = $this->createCompletedRetentionRequest($tenant, $archive, $applicant, $applicant);
        $this->assertCleanupError($admin, $endpoint, ['approval_id' => $single->id, 'reviewer' => $reviewer->username, 'confirm' => true], 409, 'PACK_CLEANUP_DUAL_REVIEW_REQUIRED', 'dual_approval_required');
        $this->assertSame([$applicant->id], $this->lastLog('archive.cleanup')->after_json['human_approver_ids'] ?? null);

        // Missing deletion proof attachment.
        $proofRequest = $this->createCompletedRetentionRequest($tenant, $archive, $applicant, $approver);
        $proofRequest->deletion_proof_attachment_id = 999999;
        $proofRequest->save();
        $this->assertCleanupError($admin, $endpoint, ['approval_id' => $proofRequest->id, 'reviewer' => $reviewer->username, 'confirm' => true], 409, 'PACK_CLEANUP_APPROVAL_REQUIRED', 'invalid_deletion_proof_attachment');
        $proofRequest->deletion_proof_attachment_id = null;
        $proofRequest->save();

        // Reviewer must be distinct from both human approvers.
        $valid = $this->createCompletedRetentionRequest($tenant, $archive, $applicant, $approver);
        foreach ([$applicant->username, $approver->username] as $same) {
            $this->assertCleanupError($admin, $endpoint, ['approval_id' => $valid->id, 'reviewer' => $same, 'confirm' => true], 409, 'PACK_CLEANUP_DUAL_REVIEW_REQUIRED', 'reviewer_not_distinct');
        }

        // Reviewer must be an active user in the archive tenant.
        $inactive = $this->makeUser($tenant, ['status' => 'disabled']);
        foreach (['no_such_reviewer', $inactive->username, $otherApplicant->username] as $badReviewer) {
            $this->assertCleanupError($admin, $endpoint, ['approval_id' => $valid->id, 'reviewer' => $badReviewer, 'confirm' => true], 422, 'PACK_CLEANUP_APPROVAL_REQUIRED', 'invalid_reviewer');
        }

        $this->assertTrue($this->schemaExists($archive));
        $this->assertArrayNotHasKey('cleanup', $this->archivedBinding($tenant)->config_snapshot ?? []);
        $this->assertSame(0, $this->cleanupSteps($tenant));
        $this->assertSame(3, (int) DB::selectOne('select count(*) as c from "'.$archive.'"."'.SqlNaming::physicalTable('mold_project').'"')->c);
    }

    public function test_confirmed_cleanup_snapshots_drops_schema_and_updates_metadata(): void
    {
        [$tenant, $archive, $table, $ids, $admin] = $this->archiveFixture();
        $binding = $this->backdateArchive($this->archivedBinding($tenant));
        $operationId = (int) ($binding->config_snapshot['archive_operation_id'] ?? 0);
        $applicant = $this->makeUser($tenant, ['status' => 'active']);
        $approver = $this->makeUser($tenant, ['status' => 'active']);
        $reviewer = $this->makeUser($tenant, ['status' => 'active']);
        $request = $this->createCompletedRetentionRequest($tenant, $archive, $applicant, $approver);
        $proof = $this->makeProofAttachment($tenant);
        $request->deletion_proof_attachment_id = $proof->id;
        $request->save();
        $endpoint = "/api/v1/admin/archives/{$archive}/cleanup";

        $response = $this->asUser($admin)->postJson($endpoint, [
            'approval_id' => $request->id,
            'reviewer' => $reviewer->username,
            'confirm' => true,
        ]);
        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.ok', true)
            ->assertJsonPath('data.dry_run', false)
            ->assertJsonPath('data.cleaned', true)
            ->assertJsonPath('data.archive_id', $archive)
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.schema', $archive)
            ->assertJsonPath('data.snapshot.format', 'ai-industry.archive_cleanup_snapshot.v1')
            ->assertJsonPath('data.approval_request_id', $request->id)
            ->assertJsonPath('data.approval_subject_ref', 'retention:archive:'.$archive)
            ->assertJsonPath('data.reviewer.id', $reviewer->id)
            ->assertJsonPath('data.reviewer.username', $reviewer->username);
        $this->assertNoInternalPaths((string) $response->getContent());
        $this->assertGreaterThanOrEqual(1, (int) $response->json('data.tables_removed'));
        $this->assertGreaterThanOrEqual(3, (int) $response->json('data.rows_snapshotted'));
        $approverIds = $response->json('data.human_approver_ids');
        sort($approverIds);
        $expectedIds = [$applicant->id, $approver->id];
        sort($expectedIds);
        $this->assertSame($expectedIds, $approverIds);

        $path = (string) $response->json('data.snapshot.path');
        $checksum = (string) $response->json('data.snapshot.checksum');
        $size = (int) $response->json('data.snapshot.size_bytes');
        $deletedAt = (string) $response->json('data.deleted_at');
        $this->assertStringStartsWith('archives/tenant_'.$tenant->id.'/cleanup_'.$archive.'_', $path);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $checksum);
        $this->assertTrue(Storage::disk('local')->exists($path));
        $content = (string) Storage::disk('local')->get($path);
        $this->assertSame($checksum, hash('sha256', $content));
        $this->assertSame($size, strlen($content));
        $snapshot = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('ai-industry.archive_cleanup_snapshot.v1', $snapshot['format']);
        $this->assertSame($tenant->id, $snapshot['tenant_id']);
        $this->assertSame($archive, $snapshot['archive_schema']);
        $this->assertSame($request->id, $snapshot['approval']['data_request_id']);
        $this->assertSame($reviewer->username, $snapshot['approval']['reviewer_username']);
        $this->assertTrue($snapshot['schema_exists']);
        $rows = $snapshot['tables'][$table]['rows'] ?? [];
        $this->assertCount(3, $rows);
        $this->assertSame(['MOLD-C-1', 'MOLD-C-2', 'MOLD-C-3'], array_column($rows, 'mold_no'));

        $this->assertFalse($this->schemaExists($archive));
        $binding->refresh();
        $cleanup = $binding->config_snapshot['cleanup'] ?? [];
        $this->assertSame($deletedAt, $cleanup['cleaned_at'] ?? null);
        $this->assertSame($request->id, $cleanup['approval_id'] ?? null);
        $this->assertSame($reviewer->id, $cleanup['reviewer_id'] ?? null);
        $this->assertSame($reviewer->username, $cleanup['reviewer_username'] ?? null);
        $this->assertSame($path, $cleanup['snapshot_path'] ?? null);
        $this->assertSame($checksum, $cleanup['snapshot_checksum'] ?? null);
        $this->assertSame($size, $cleanup['snapshot_size_bytes'] ?? null);
        $this->assertGreaterThanOrEqual(1, $cleanup['tables_removed'] ?? 0);
        $this->assertGreaterThanOrEqual(3, $cleanup['rows_snapshotted'] ?? 0);
        $this->assertSame($operationId, $cleanup['operation_id'] ?? null);

        $request->refresh();
        $steps = $request->steps;
        $last = $steps[count($steps) - 1] ?? [];
        $this->assertSame('cleanup', $last['action'] ?? null);
        $this->assertSame('deleted', $last['result'] ?? null);
        $this->assertSame($reviewer->id, $last['reviewer_id'] ?? null);
        $this->assertSame($checksum, $last['snapshot_checksum'] ?? null);
        $this->assertStringContainsString('schema dropped', (string) $request->result);
        $this->assertStringContainsString('snapshot_sha256='.$checksum, (string) $request->result);

        $operation = PackOperationRecord::query()->findOrFail($operationId);
        $log = is_array($operation->migration_log) ? $operation->migration_log : [];
        $lastLog = $log[count($log) - 1] ?? [];
        $this->assertSame('archive_cleanup', $lastLog['step'] ?? null);
        $this->assertSame('succeeded', $lastLog['status'] ?? null);
        $this->assertSame($archive, $lastLog['archive_schema'] ?? null);
        $this->assertSame($request->id, $lastLog['approval_request_id'] ?? null);
        $this->assertSame($checksum, $lastLog['snapshot_checksum'] ?? null);
        $report = $operation->preview_report['archive_cleanup'] ?? null;
        $this->assertIsArray($report);
        $this->assertSame($archive, $report['archive_schema'] ?? null);
        $this->assertSame($request->id, $report['approval_request_id'] ?? null);
        $this->assertSame($reviewer->id, $report['reviewer_id'] ?? null);
        $this->assertSame($checksum, $report['snapshot_checksum'] ?? null);
        $this->assertSame($deletedAt, $report['cleaned_at'] ?? null);

        $audit = $this->lastLog('archive.cleanup');
        $this->assertSame('success', $audit->result);
        $this->assertSame('archive', $audit->object_type);
        $this->assertSame($archive, $audit->object_id);
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame($tenant->id, $audit->tenant_id);
        $this->assertSame('MOLD', $audit->pack_id);
        $this->assertSame(true, $audit->before_json['schema_exists'] ?? null);
        $after = $audit->after_json ?? [];
        $this->assertSame('verified_snapshot_and_schema_dropped', $after['deletion_proof'] ?? null);
        $this->assertSame($checksum, $after['snapshot_checksum'] ?? null);
        $this->assertSame($path, $after['snapshot_path'] ?? null);
        $this->assertSame($request->id, $after['approval_request_id'] ?? null);
        $this->assertSame($reviewer->id, $after['reviewer_id'] ?? null);
        $this->assertSame($reviewer->username, $after['reviewer_username'] ?? null);
        $this->assertSame('cleaned', $after['status'] ?? null);
        $this->assertGreaterThanOrEqual(3, $after['rows_snapshotted'] ?? 0);
        $afterApprovers = $after['human_approver_ids'] ?? [];
        sort($afterApprovers);
        $this->assertSame($expectedIds, $afterApprovers);

        $list = $this->asUser($admin)->getJson("/api/v1/admin/tenants/{$tenant->id}/archives");
        $list->assertOk()
            ->assertJsonPath('data.archives.0.archive_id', $archive)
            ->assertJsonPath('data.archives.0.schema_exists', false)
            ->assertJsonPath('data.archives.0.status', 'cleaned')
            ->assertJsonPath('data.archives.0.cleaned_at', $deletedAt)
            ->assertJsonPath('data.archives.0.cleanup_approval_id', $request->id)
            ->assertJsonPath('data.archives.0.cleanup_reviewer', $reviewer->username)
            ->assertJsonPath('data.archives.0.cleanup_snapshot_checksum', $checksum);

        $scan = $this->app->make(ArchiveCleanupService::class)->scan((int) $tenant->id);
        $this->assertSame(1, $scan['archive_count']);
        $this->assertSame(0, $scan['candidate_count']);
        $this->assertSame(0, $scan['due_count']);
        $this->assertSame('cleaned', $scan['archives'][0]['status']);

        $this->asUser($admin)->postJson($endpoint, [
            'approval_id' => $request->id,
            'reviewer' => $reviewer->username,
            'confirm' => true,
        ])->assertStatus(404)->assertJsonPath('code', 'PACK_ARCHIVE_NOT_FOUND');
        $this->assertCount(3, $ids);
    }

    public function test_snapshot_failure_aborts_cleanup_without_dropping_schema(): void
    {
        [$tenant, $archive, $table, , $admin] = $this->archiveFixture();
        $binding = $this->backdateArchive($this->archivedBinding($tenant));
        $operationId = (int) ($binding->config_snapshot['archive_operation_id'] ?? 0);
        $applicant = $this->makeUser($tenant, ['status' => 'active']);
        $approver = $this->makeUser($tenant, ['status' => 'active']);
        $reviewer = $this->makeUser($tenant, ['status' => 'active']);
        $request = $this->createCompletedRetentionRequest($tenant, $archive, $applicant, $approver);
        $beforeSteps = $request->steps;
        $beforeResult = (string) $request->result;

        $disk = Storage::disk('local');
        $dir = $disk->path('archives/tenant_'.$tenant->id);
        $disk->makeDirectory('archives/tenant_'.$tenant->id);
        $this->assertTrue(chmod($dir, 0555));
        try {
            $response = $this->asUser($admin)->postJson("/api/v1/admin/archives/{$archive}/cleanup", [
                'approval_id' => $request->id,
                'reviewer' => $reviewer->username,
                'confirm' => true,
            ]);
        } finally {
            chmod($dir, 0755);
        }

        $response->assertStatus(500)->assertJsonPath('code', 'PACK_CLEANUP_FAILED');
        $this->assertStringContainsString('was not dropped', (string) $response->json('message'));
        $this->assertNoInternalPaths((string) $response->getContent());

        $this->assertTrue($this->schemaExists($archive));
        $this->assertSame(3, (int) DB::selectOne('select count(*) as c from "'.$archive.'"."'.$table.'"')->c);
        $this->assertArrayNotHasKey('cleanup', $this->archivedBinding($tenant)->config_snapshot ?? []);
        $request->refresh();
        $this->assertSame($beforeSteps, $request->steps);
        $this->assertSame($beforeResult, (string) $request->result);
        $operation = PackOperationRecord::query()->findOrFail($operationId);
        $this->assertArrayNotHasKey('archive_cleanup', (array) $operation->preview_report);
        $log = is_array($operation->migration_log) ? $operation->migration_log : [];
        $this->assertSame([], array_values(array_filter($log, static fn (mixed $e): bool => is_array($e) && ($e['step'] ?? null) === 'archive_cleanup')));
        $this->assertSame(0, count($disk->allFiles('archives')));

        $audit = $this->lastLog('archive.cleanup');
        $this->assertSame('error', $audit->result);
        $this->assertSame('snapshot_failed', $audit->reason);
        $this->assertSame('archive', $audit->object_type);
        $this->assertSame($archive, $audit->object_id);
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame($request->id, $audit->after_json['approval_request_id'] ?? null);
        $this->assertIsString($audit->after_json['error'] ?? null);
        $this->assertNoInternalPaths((string) json_encode($audit->after_json));
    }

    /**
     * @return array{0: SysTenant, 1: string, 2: string, 3: list<int>, 4: SysUser}
     */
    private function archiveFixture(): array
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishTextFixture();
        $ids = [
            $this->insertMoldRow((int) $tenant->id, 'MOLD-C-1', 'Alpha'),
            $this->insertMoldRow((int) $tenant->id, 'MOLD-C-2', 'Beta'),
            $this->insertMoldRow((int) $tenant->id, 'MOLD-C-3', 'Gamma'),
        ];
        $requester = $this->platformAdmin();
        $approver = $this->platformAdmin();
        $owner = $this->switchOwnerUser($tenant);
        $this->fullSwitchToText($tenant, $requester, $owner, $approver, 'archive-cleanup-'.bin2hex(random_bytes(4)));
        $archive = (string) $this->archivedBinding($tenant)->schema_name;

        return [$tenant->refresh(), $archive, SqlNaming::physicalTable('mold_project'), $ids, $requester];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function assertCleanupError(SysUser $admin, string $endpoint, array $payload, int $status, string $code, string $reason): void
    {
        $response = $this->asUser($admin)->postJson($endpoint, $payload);
        $response->assertStatus($status)->assertJsonPath('code', $code);
        $audit = $this->lastLog('archive.cleanup');
        $this->assertSame('denied', $audit->result);
        $this->assertSame($reason, $audit->reason);
    }

    private function makeProofAttachment(SysTenant $tenant): Attachment
    {
        return Attachment::create([
            'tenant_id' => $tenant->id,
            'business_type' => 'data_request',
            'business_id' => 1,
            'field_code' => 'deletion_proof',
            'filename' => 'deletion-proof.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 64,
            'storage_driver' => 'local',
            'storage_path' => 'attachments/deletion-proof.pdf',
            'version' => 1,
            'sha256' => str_repeat('c', 64),
            'sensitivity_level' => 'internal',
            'watermark_flag' => false,
            'uploaded_by' => 1,
            'status' => 'active',
        ]);
    }

    private function cleanupSteps(SysTenant $tenant): int
    {
        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenant->id)
            ->where('binding_status', 'archived')
            ->first();
        $operationId = is_array($binding?->config_snapshot) ? ($binding->config_snapshot['archive_operation_id'] ?? null) : null;
        if (! is_int($operationId)) {
            return 0;
        }
        $operation = PackOperationRecord::query()->find($operationId);
        if (! $operation instanceof PackOperationRecord) {
            return 0;
        }

        return count(array_filter(
            is_array($operation->migration_log) ? $operation->migration_log : [],
            static fn (mixed $entry): bool => is_array($entry) && ($entry['step'] ?? null) === 'archive_cleanup',
        ));
    }

    private function schemaExists(string $schema): bool
    {
        $row = DB::selectOne('select count(*) as c from pg_catalog.pg_namespace where nspname = ?', [$schema]);

        return (int) ($row->c ?? 0) > 0;
    }
}
