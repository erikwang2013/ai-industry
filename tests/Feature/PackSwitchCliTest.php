<?php

namespace Tests\Feature;

use App\Domain\Pack\SqlNaming;
use App\Models\PackOperationRecord;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Command\Command;
use Tests\Support\SwitchFixtures;
use Tests\TestCase;

class PackSwitchCliTest extends TestCase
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

    public function test_pack_switch_command_create_replay_human_and_errors(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishTextFixture();

        $exit = Artisan::call('pack:switch', ['target' => 'TEXT', '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('TENANT_NOT_FOUND', $this->decodedArtisanOutput()['error_code']);

        $exit = Artisan::call('pack:switch', ['target' => 'TEXT', '--tenant' => 'missing-tenant', '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('TENANT_NOT_FOUND', $this->decodedArtisanOutput()['error_code']);

        $exit = Artisan::call('pack:switch', ['--tenant' => (string) $tenant->id, '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $missingTarget = $this->decodedArtisanOutput();
        $this->assertFalse($missingTarget['ok']);
        $this->assertSame('PACK_SWITCH_NOT_ALLOWED', $missingTarget['error_code']);

        $exit = Artisan::call('pack:switch', ['target' => 'NOPE', '--tenant' => (string) $tenant->id, '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('PACK_NOT_FOUND', $this->decodedArtisanOutput()['error_code']);

        $exit = Artisan::call('pack:switch', [
            'target' => 'TEXT',
            '--tenant' => (string) $tenant->id,
            '--pack-version' => '9.9.9',
            '--json' => true,
        ]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('PACK_NOT_FOUND', $this->decodedArtisanOutput()['error_code']);

        $exit = Artisan::call('pack:switch', [
            'target' => 'MOLD',
            '--tenant' => (string) $tenant->id,
            '--pack-version' => '1.0.0',
            '--json' => true,
        ]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('PACK_SWITCH_NOT_ALLOWED', $this->decodedArtisanOutput()['error_code']);
        $this->assertNoInternalPaths(Artisan::output());
        $this->assertSame(0, PackOperationRecord::query()->where('op_type', 'switch')->count());

        $key = 'cli-switch-'.bin2hex(random_bytes(4));
        $args = [
            'target' => 'TEXT',
            '--tenant' => $tenant->tenant_code,
            '--pack-version' => '1.0.0',
            '--idempotency-key' => $key,
            '--reason' => 'CLI controlled switch',
            '--json' => true,
        ];
        $exit = Artisan::call('pack:switch', $args);
        $created = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertTrue($created['ok']);
        $this->assertSame('pending', $created['status']);
        $this->assertSame($tenant->id, $created['tenant_id']);
        $this->assertSame('MOLD', $created['from_pack_id']);
        $this->assertSame('1.0.0', $created['from_version']);
        $this->assertSame('TEXT', $created['to_pack_id']);
        $this->assertSame('1.0.0', $created['to_version']);
        $this->assertSame('TEXT', $created['pack_id']);
        $this->assertSame('1.0.0', $created['version']);
        $this->assertSame($key, $created['idempotency_key']);
        $this->assertTrue($created['approval_required']);
        $this->assertFalse($created['replayed']);
        $this->assertSame($created['operation_id'], $created['operation']['id']);
        $this->assertSame('switch', $created['operation']['op_type']);
        $this->assertSame('pending', $created['operation']['status']);
        $this->assertSame(0, $created['operation']['requested_by']);
        $this->assertNoInternalPaths(Artisan::output());
        $operationId = (int) $created['operation_id'];
        $this->assertSame(1, PackOperationRecord::query()->where('op_type', 'switch')->count());

        $exit = Artisan::call('pack:switch', $args);
        $replayed = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertTrue($replayed['ok']);
        $this->assertTrue($replayed['replayed']);
        $this->assertSame($operationId, $replayed['operation_id']);
        $this->assertSame($key, $replayed['idempotency_key']);
        $this->assertSame(1, PackOperationRecord::query()->where('op_type', 'switch')->count());

        $exit = Artisan::call('pack:switch', [
            'target' => 'MOLD',
            '--tenant' => $tenant->tenant_code,
            '--pack-version' => '1.0.0',
            '--idempotency-key' => $key,
            '--json' => true,
        ]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('IDEMPOTENCY_CONFLICT', $this->decodedArtisanOutput()['error_code']);

        $exit = Artisan::call('pack:switch', [
            'target' => 'TEXT',
            '--tenant' => (string) $tenant->id,
            '--pack-version' => '1.0.0',
            '--idempotency-key' => $key,
        ]);
        $this->assertSame(Command::SUCCESS, $exit);
        $human = Artisan::output();
        $this->assertStringContainsString(
            "Pack switch pending: operation #{$operationId} tenant #{$tenant->id} MOLD v1.0.0 -> TEXT v1.0.0 (dual approval required)",
            $human,
        );
        $this->assertNoInternalPaths($human);
    }

    public function test_pack_cleanup_archives_dry_run_guardrails_and_confirm_json(): void
    {
        [$tenant, $archive] = $this->archiveFixture();
        $binding = $this->archivedBinding($tenant);
        $tenantArg = (string) $tenant->id;

        $exit = Artisan::call('pack:cleanup-archives', ['--tenant' => $tenantArg, '--json' => true]);
        $scan = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertTrue($scan['ok']);
        $this->assertTrue($scan['dry_run']);
        $this->assertFalse($scan['cleaned']);
        $this->assertSame(0, $scan['cleaned_count']);
        $this->assertSame($tenant->id, $scan['tenant_id']);
        $this->assertSame(1, $scan['archive_count']);
        $this->assertSame(0, $scan['due_count']);
        $this->assertSame($archive, $scan['archives'][0]['archive_id']);
        $this->assertSame('retained', $scan['archives'][0]['status']);
        $this->assertNoInternalPaths(Artisan::output());

        $exit = Artisan::call('pack:cleanup-archives', ['--tenant' => $tenantArg]);
        $this->assertSame(Command::SUCCESS, $exit);
        $human = Artisan::output();
        $this->assertStringContainsString('Archive retention scan: 1 archive(s), 0 due for cleanup (dry-run).', $human);
        $this->assertStringContainsString($archive.' tenant #'.$tenant->id.' status=retained', $human);
        $this->assertNoInternalPaths($human);

        // --dry-run wins over --confirm, so no approval is required.
        $exit = Artisan::call('pack:cleanup-archives', [
            '--tenant' => $tenantArg,
            '--confirm' => true,
            '--dry-run' => true,
            '--json' => true,
        ]);
        $override = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertTrue($override['dry_run']);
        $this->assertFalse($override['cleaned']);

        $exit = Artisan::call('pack:cleanup-archives', ['--tenant' => 'missing-tenant', '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('TENANT_NOT_FOUND', $this->decodedArtisanOutput()['error_code']);

        foreach ([
            ['--tenant' => $tenantArg, '--confirm' => true, '--reviewer' => 'someone', '--json' => true],
            ['--tenant' => $tenantArg, '--confirm' => true, '--approval' => '1', '--json' => true],
            ['--tenant' => $tenantArg, '--confirm' => true, '--approval' => 'abc', '--reviewer' => 'someone', '--json' => true],
        ] as $confirmArgs) {
            $exit = Artisan::call('pack:cleanup-archives', $confirmArgs);
            $this->assertSame(Command::FAILURE, $exit);
            $error = $this->decodedArtisanOutput();
            $this->assertFalse($error['ok']);
            $this->assertSame('PACK_CLEANUP_APPROVAL_REQUIRED', $error['error_code']);
            $this->assertNoInternalPaths(Artisan::output());
        }

        $exit = Artisan::call('pack:cleanup-archives', [
            '--tenant' => $tenantArg,
            '--confirm' => true,
            '--approval' => '1',
            '--reviewer' => 'someone',
            '--json' => true,
        ]);
        $this->assertSame(Command::FAILURE, $exit);
        $notDue = $this->decodedArtisanOutput();
        $this->assertFalse($notDue['ok']);
        $this->assertSame('PACK_ARCHIVE_NOT_DUE', $notDue['error_code']);

        $applicant = $this->makeUser($tenant, ['status' => 'active']);
        $approver = $this->makeUser($tenant, ['status' => 'active']);
        $reviewer = $this->makeUser($tenant, ['status' => 'active']);
        $this->backdateArchive($binding);
        $request = $this->createCompletedRetentionRequest($tenant, $archive, $applicant, $approver);

        $exit = Artisan::call('pack:cleanup-archives', [
            '--tenant' => $tenantArg,
            '--confirm' => true,
            '--approval' => (string) $request->id,
            '--reviewer' => $applicant->username,
            '--json' => true,
        ]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('PACK_CLEANUP_DUAL_REVIEW_REQUIRED', $this->decodedArtisanOutput()['error_code']);
        $this->assertTrue($this->schemaExists($archive));

        $exit = Artisan::call('pack:cleanup-archives', [
            '--tenant' => $tenantArg,
            '--confirm' => true,
            '--approval' => (string) $request->id,
            '--reviewer' => $reviewer->username,
            '--json' => true,
        ]);
        $cleaned = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertTrue($cleaned['ok']);
        $this->assertFalse($cleaned['dry_run']);
        $this->assertTrue($cleaned['cleaned']);
        $this->assertSame(1, $cleaned['due_count']);
        $this->assertSame(1, $cleaned['cleaned_count']);
        $this->assertSame($tenant->id, $cleaned['tenant_id']);
        $this->assertIsString($cleaned['scanned_at']);
        $item = $cleaned['cleaned_archives'][0];
        $this->assertTrue($item['cleaned']);
        $this->assertSame($archive, $item['archive_id']);
        $this->assertSame($tenant->id, $item['tenant_id']);
        $this->assertSame($request->id, $item['approval_request_id']);
        $this->assertSame($reviewer->id, $item['reviewer']['id']);
        $this->assertSame($reviewer->username, $item['reviewer']['username']);
        $this->assertGreaterThanOrEqual(1, $item['tables_removed']);
        $this->assertGreaterThanOrEqual(3, $item['rows_snapshotted']);
        $this->assertSame('ai-industry.archive_cleanup_snapshot.v1', $item['snapshot']['format']);
        $checksum = (string) $item['snapshot']['checksum'];
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $checksum);
        $this->assertTrue(Storage::disk('local')->exists($item['snapshot']['path']));
        $this->assertSame($checksum, hash('sha256', (string) Storage::disk('local')->get($item['snapshot']['path'])));
        $this->assertNoInternalPaths(Artisan::output());

        $this->assertFalse($this->schemaExists($archive));
        $this->assertTrue($this->schemaExists('tenant_'.$tenant->id));
        $binding->refresh();
        $this->assertSame($checksum, $binding->config_snapshot['cleanup']['snapshot_checksum'] ?? null);
        $audit = $this->lastLog('archive.cleanup');
        $this->assertSame('success', $audit->result);
        $this->assertSame('verified_snapshot_and_schema_dropped', $audit->after_json['deletion_proof'] ?? null);
        $this->assertSame($checksum, $audit->after_json['snapshot_checksum'] ?? null);
        $this->assertSame($reviewer->id, $audit->actor_id);
        $operation = PackOperationRecord::query()->findOrFail((int) $binding->config_snapshot['archive_operation_id']);
        $log = is_array($operation->migration_log) ? $operation->migration_log : [];
        $last = $log[count($log) - 1] ?? [];
        $this->assertSame('archive_cleanup', $last['step'] ?? null);
        $this->assertSame('succeeded', $last['status'] ?? null);

        $exit = Artisan::call('pack:cleanup-archives', [
            '--tenant' => $tenantArg,
            '--confirm' => true,
            '--approval' => (string) $request->id,
            '--reviewer' => $reviewer->username,
            '--json' => true,
        ]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('PACK_ARCHIVE_NOT_DUE', $this->decodedArtisanOutput()['error_code']);
    }

    public function test_pack_archive_status_and_human_cleanup_success(): void
    {
        [$tenant, $archive] = $this->archiveFixture();
        $binding = $this->archivedBinding($tenant);
        $emptyTenant = $this->wizardTenant(['status' => 'active']);

        $exit = Artisan::call('pack:archive-status', ['--tenant' => $tenant->tenant_code, '--json' => true]);
        $status = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertTrue($status['ok']);
        $this->assertTrue($status['dry_run']);
        $this->assertSame($tenant->id, $status['tenant_id']);
        $this->assertSame(1, $status['archive_count']);
        $this->assertSame(0, $status['due_count']);
        $entry = $status['archives'][0];
        $this->assertSame($archive, $entry['archive_id']);
        $this->assertSame($archive, $entry['schema']);
        $this->assertSame($tenant->id, $entry['tenant_id']);
        $this->assertSame('MOLD', $entry['pack_id']);
        $this->assertSame('1.0.0', $entry['pack_version']);
        $this->assertSame(180, $entry['retention_days']);
        $this->assertFalse($entry['due']);
        $this->assertTrue($entry['schema_exists']);
        $this->assertSame('retained', $entry['status']);
        $this->assertFalse($entry['orphan']);
        $this->assertIsString($entry['expires_at']);
        $this->assertNoInternalPaths(Artisan::output());

        $exit = Artisan::call('pack:archive-status', ['--tenant' => (string) $tenant->id]);
        $this->assertSame(Command::SUCCESS, $exit);
        $human = Artisan::output();
        $this->assertStringContainsString('Archive status: 1 archive(s), 0 due.', $human);
        $this->assertStringContainsString($archive.' tenant #'.$tenant->id.' pack=MOLD v1.0.0 status=retained', $human);
        $this->assertNoInternalPaths($human);

        $exit = Artisan::call('pack:archive-status', ['--tenant' => 'missing-tenant', '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('TENANT_NOT_FOUND', $this->decodedArtisanOutput()['error_code']);

        $exit = Artisan::call('pack:archive-status', ['--tenant' => $emptyTenant->tenant_code, '--json' => true]);
        $empty = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertSame(0, $empty['archive_count']);
        $this->assertSame(0, $empty['due_count']);
        $this->assertSame([], $empty['archives']);

        $this->backdateArchive($binding);
        $exit = Artisan::call('pack:archive-status', ['--tenant' => (string) $tenant->id, '--json' => true]);
        $due = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertSame(1, $due['due_count']);
        $this->assertSame('due', $due['archives'][0]['status']);
        $this->assertTrue($due['archives'][0]['due']);

        $exit = Artisan::call('pack:archive-status', ['--json' => true]);
        $all = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertNull($all['tenant_id']);
        $this->assertSame(1, $all['archive_count']);
        $this->assertSame(1, $all['due_count']);
        $this->assertSame($archive, $all['archives'][0]['archive_id']);

        $exit = Artisan::call('pack:archive-status', ['--tenant' => (string) $tenant->id]);
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('Archive status: 1 archive(s), 1 due.', Artisan::output());

        $applicant = $this->makeUser($tenant, ['status' => 'active']);
        $approver = $this->makeUser($tenant, ['status' => 'active']);
        $reviewer = $this->makeUser($tenant, ['status' => 'active']);
        $request = $this->createCompletedRetentionRequest($tenant, $archive, $applicant, $approver);
        $exit = Artisan::call('pack:cleanup-archives', [
            '--tenant' => (string) $tenant->id,
            '--confirm' => true,
            '--approval' => (string) $request->id,
            '--reviewer' => $reviewer->username,
        ]);
        $this->assertSame(Command::SUCCESS, $exit);
        $output = Artisan::output();
        $this->assertStringContainsString('Archive cleaned: '.$archive.' (tenant #'.$tenant->id.') tables_removed=', $output);
        $this->assertStringContainsString('snapshot_sha256=', $output);
        $this->assertNoInternalPaths($output);
        $this->assertFalse($this->schemaExists($archive));
        $this->assertTrue($this->schemaExists('tenant_'.$tenant->id));
        $binding->refresh();
        $cleanup = $binding->config_snapshot['cleanup'] ?? [];
        $this->assertSame($cleanup['snapshot_checksum'] ?? null, hash('sha256', (string) Storage::disk('local')->get((string) ($cleanup['snapshot_path'] ?? ''))));
    }

    /**
     * @return array{0: SysTenant, 1: string, 2: string, 3: SysUser}
     */
    private function archiveFixture(): array
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishTextFixture();
        $table = SqlNaming::physicalTable('mold_project');
        $this->insertMoldRow((int) $tenant->id, 'MOLD-CLI-1', 'Alpha');
        $this->insertMoldRow((int) $tenant->id, 'MOLD-CLI-2', 'Beta');
        $this->insertMoldRow((int) $tenant->id, 'MOLD-CLI-3', 'Gamma');
        $requester = $this->platformAdmin();
        $approver = $this->platformAdmin();
        $owner = $this->switchOwnerUser($tenant);
        $this->fullSwitchToText($tenant, $requester, $owner, $approver, 'archive-cli-'.bin2hex(random_bytes(4)));
        $archive = (string) $this->archivedBinding($tenant)->schema_name;

        return [$tenant->refresh(), $archive, $table, $requester];
    }

    private function schemaExists(string $schema): bool
    {
        $row = DB::selectOne('select count(*) as c from pg_catalog.pg_namespace where nspname = ?', [$schema]);

        return (int) ($row->c ?? 0) > 0;
    }
}
