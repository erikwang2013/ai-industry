<?php

namespace Tests\Feature;

use App\Domain\Pack\PackInstaller;
use App\Domain\Pack\SqlNaming;
use App\Models\OperationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Command\Command;
use Tests\Support\PackUpgradeFixtures;
use Tests\TestCase;

class PackCliTest extends TestCase
{
    use PackUpgradeFixtures;
    use RefreshDatabase;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];
        $this->cleanupWizardSchemas();
        $this->cleanupPackUpgradeFixtures();
        parent::tearDown();
    }

    private function tempJson(mixed $value): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'pack-cli-');
        $this->tempFiles[] = $file;
        file_put_contents($file, is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR));

        return $file;
    }

    public function test_pack_preview_validate_install_and_upgrade_modes(): void
    {
        $exit = Artisan::call('pack:preview', ['packId' => 'MOLD', '--json' => true]);
        $payload = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertTrue($payload['ok']);
        $this->assertSame('validate', $payload['mode']);
        $this->assertTrue($payload['valid']);
        $this->assertSame('MOLD', $payload['pack_id']);
        $this->assertSame('1.0.0', $payload['version']);
        $this->assertIsInt($payload['migrations']['count']);
        $this->assertIsInt($payload['migrations']['manual_review']);
        $this->assertNoInternalPaths(Artisan::output());

        $badDir = $this->moldUpgradeFixture();
        $manifest = (string) file_get_contents($badDir.'/manifest.yaml');
        file_put_contents($badDir.'/manifest.yaml', preg_replace('/^pack_id: MOLD$/m', 'pack_id: bad', $manifest, 1));
        $exit = Artisan::call('pack:preview', ['packId' => $badDir, '--json' => true]);
        $bad = $this->decodedArtisanOutput();
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertFalse($bad['ok']);
        $this->assertSame('validate', $bad['mode']);
        $this->assertNotEmpty($bad['errors']);
        $this->assertNoInternalPaths(Artisan::output());

        $this->publishMoldFixture();
        $provisioning = $this->wizardTenant();
        $exit = Artisan::call('pack:preview', ['packId' => 'MOLD', '--tenant' => $provisioning->tenant_code, '--json' => true]);
        $install = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertTrue($install['ok']);
        $this->assertSame('install', $install['mode']);
        $this->assertSame('MOLD', $install['pack']['pack_id']);
        $this->assertSame('1.0.0', $install['pack']['version']);
        $this->assertSame('tenant_'.$provisioning->id, $install['ddl']['schema']);
        $this->assertNoInternalPaths(Artisan::output());

        $exit = Artisan::call('pack:preview', ['packId' => 'MOLD', '--tenant' => 'missing-tenant', '--json' => true]);
        $missing = $this->decodedArtisanOutput();
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('TENANT_NOT_FOUND', $missing['error_code']);

        [$active] = $this->activeMoldTenant();
        $this->publishMoldUpgradeFixture();
        $exit = Artisan::call('pack:preview', ['packId' => 'MOLD', '--tenant' => (string) $active->id, '--json' => true]);
        $upgrade = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertTrue($upgrade['ok']);
        $this->assertSame('upgrade', $upgrade['mode']);
        $this->assertSame('1.0.0', $upgrade['from_version']);
        $this->assertSame('1.1.0', $upgrade['to_version']);
        $this->assertSame(4, $upgrade['migrations']['count']);
        $this->assertNoInternalPaths(Artisan::output());

        $exit = Artisan::call('pack:preview', [
            'packId' => 'MOLD',
            '--tenant' => (string) $active->id,
            '--pack-version' => '1.0.0',
            '--json' => true,
        ]);
        $notAllowed = $this->decodedArtisanOutput();
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertFalse($notAllowed['ok']);
        $this->assertSame('PACK_UPGRADE_NOT_ALLOWED', $notAllowed['error_code']);
        $this->assertNoInternalPaths(Artisan::output());
    }

    public function test_pack_install_upgrade_and_rollback_commands(): void
    {
        $this->publishMoldFixture();
        $tenant = $this->wizardTenant();
        $paramsFile = $this->tempJson(['config' => ['threshold.scan_interval_min' => 20]]);
        $key = 'cli-install-'.bin2hex(random_bytes(4));

        $exit = Artisan::call('pack:install', [
            'packId' => 'MOLD',
            '--tenant' => $tenant->tenant_code,
            '--params-file' => $paramsFile,
            '--idempotency-key' => $key,
            '--json' => true,
        ]);
        $installed = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertTrue($installed['ok']);
        $this->assertSame('succeeded', $installed['status']);
        $this->assertSame($tenant->id, $installed['tenant_id']);
        $this->assertSame('MOLD', $installed['pack_id']);
        $this->assertSame('1.0.0', $installed['version']);
        $this->assertSame($key, $installed['idempotency_key']);
        $this->assertSame('install', $installed['operation']['op_type']);
        $this->assertNoInternalPaths(Artisan::output());

        $exit = Artisan::call('pack:install', ['packId' => 'MOLD', '--tenant' => 'no-such-tenant', '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('TENANT_NOT_FOUND', $this->decodedArtisanOutput()['error_code']);

        $badJson = $this->tempJson('{not json');
        $exit = Artisan::call('pack:install', ['packId' => 'MOLD', '--tenant' => $tenant->tenant_code, '--params-file' => $badJson, '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('PACK_PARAMS_INVALID', $this->decodedArtisanOutput()['error_code']);

        $listJson = $this->tempJson([1, 2]);
        $exit = Artisan::call('pack:install', ['packId' => 'MOLD', '--tenant' => $tenant->tenant_code, '--params-file' => $listJson, '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('PACK_PARAMS_INVALID', $this->decodedArtisanOutput()['error_code']);

        $exit = Artisan::call('pack:install', ['packId' => 'MOLD', '--tenant' => $tenant->tenant_code, '--params-file' => '/nonexistent/params.json', '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('PACK_PARAMS_INVALID', $this->decodedArtisanOutput()['error_code']);
        $this->assertNoInternalPaths(Artisan::output());

        $this->app->make(PackInstaller::class)->activate($tenant->id, 1);
        $this->publishMoldUpgradeFixture();

        $upgradeKey = 'cli-upgrade-'.bin2hex(random_bytes(4));
        $exit = Artisan::call('pack:upgrade', [
            'target' => (string) $tenant->id,
            '--to' => '1.1.0',
            '--idempotency-key' => $upgradeKey,
            '--json' => true,
        ]);
        $upgraded = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertTrue($upgraded['ok']);
        $this->assertSame('succeeded', $upgraded['status']);
        $this->assertSame($tenant->id, $upgraded['tenant_id']);
        $this->assertSame('MOLD', $upgraded['pack_id']);
        $this->assertSame('1.0.0', $upgraded['from_version']);
        $this->assertSame('1.1.0', $upgraded['version']);
        $this->assertSame($upgradeKey, $upgraded['idempotency_key']);
        $this->assertSame('upgrade', $upgraded['operation']['op_type']);
        $this->assertSame('1.1.0', $tenant->refresh()->current_pack_version);
        $opId = (int) $upgraded['operation_id'];
        $this->assertNoInternalPaths(Artisan::output());

        $exit = Artisan::call('pack:upgrade', ['target' => 'OTHER', '--tenant' => (string) $tenant->id, '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('PACK_UPGRADE_NOT_ALLOWED', $this->decodedArtisanOutput()['error_code']);

        $exit = Artisan::call('pack:upgrade', ['target' => 'missing-tenant', '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('TENANT_NOT_FOUND', $this->decodedArtisanOutput()['error_code']);

        $exit = Artisan::call('pack:rollback', ['--tenant' => $tenant->tenant_code, '--operation' => 'abc', '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('PACK_OPERATION_INVALID', $this->decodedArtisanOutput()['error_code']);

        $exit = Artisan::call('pack:rollback', ['--tenant' => $tenant->tenant_code, '--operation' => '999999', '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('PACK_NOT_FOUND', $this->decodedArtisanOutput()['error_code']);

        $exit = Artisan::call('pack:rollback', ['--operation' => (string) $opId, '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('TENANT_NOT_FOUND', $this->decodedArtisanOutput()['error_code']);

        $exit = Artisan::call('pack:rollback', ['--tenant' => $tenant->tenant_code, '--operation' => (string) $opId, '--json' => true]);
        $rolled = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertTrue($rolled['ok']);
        $this->assertSame('rolled_back', $rolled['status']);
        $this->assertSame($opId, $rolled['operation_id']);
        $this->assertSame($tenant->id, $rolled['tenant_id']);
        $this->assertSame('MOLD', $rolled['pack_id']);
        $this->assertSame('1.0.0', $rolled['version']);
        $this->assertSame('1.0.0', $tenant->refresh()->current_pack_version);
        $this->assertSame(1, OperationLog::query()->where('action', 'pack.upgrade.rollback')->count());
        $this->assertNoInternalPaths(Artisan::output());

        $exit = Artisan::call('pack:rollback', ['opId' => (string) $opId, '--tenant' => (string) $tenant->id, '--json' => true]);
        $again = $this->decodedArtisanOutput();
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertFalse($again['ok']);
        $this->assertSame('PACK_ROLLBACK_NOT_ALLOWED', $again['error_code']);
    }

    public function test_pack_drift_reconcile_and_repair_commands(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->insertMoldRow($tenant->id, 'CLI-MOLD-1', 'Cli Mold');

        $exit = Artisan::call('pack:drift', ['--tenant' => (string) $tenant->id, '--json' => true]);
        $healthy = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertTrue($healthy['ok']);
        $this->assertSame('ok', $healthy['severity']);
        $this->assertSame([], $healthy['drifts']);

        $indexName = $this->dropFirstPackIndex($tenant);
        $exit = Artisan::call('pack:drift', ['--tenant' => $tenant->tenant_code, '--json' => true]);
        $drifted = $this->decodedArtisanOutput();
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertFalse($drifted['ok']);
        $this->assertSame('warning', $drifted['severity']);
        $this->assertSame('indexes', $drifted['drifts'][0]['section'] ?? null);
        $this->assertSame('recreate_index', $drifted['drifts'][0]['action'] ?? null);
        $this->assertNoInternalPaths(Artisan::output());

        $exit = Artisan::call('pack:reconcile', ['--tenant' => (string) $tenant->id, '--json' => true]);
        $reconcile = $this->decodedArtisanOutput();
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertFalse($reconcile['ok']);
        $this->assertSame(1, $reconcile['checked']);
        $this->assertSame(1, $reconcile['drifted']);
        $this->assertSame($tenant->id, $reconcile['tenants'][0]['tenant_id']);
        $this->assertSame(['indexes'], $reconcile['tenants'][0]['drift_sections']);
        $this->assertSame(1, OperationLog::query()->where('action', 'pack.reconcile')->count());

        $exit = Artisan::call('pack:reconcile', ['--tenant' => 'missing-tenant', '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('TENANT_NOT_FOUND', $this->decodedArtisanOutput()['error_code']);

        $exit = Artisan::call('pack:repair', ['--tenant' => (string) $tenant->id, '--dry-run' => true, '--json' => true]);
        $dry = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertTrue($dry['dry_run']);
        $this->assertFalse($dry['ok']);
        $this->assertSame([], $dry['applied']);
        $this->assertSame('recreate_index', $dry['actions'][0]['type'] ?? null);
        $this->assertNull(DB::selectOne('select 1 from pg_indexes where schemaname = ? and indexname = ?', ['tenant_'.$tenant->id, $indexName]));
        $this->assertSame(0, OperationLog::query()->where('action', 'pack.repair')->count());

        $exit = Artisan::call('pack:repair', [
            '--tenant' => (string) $tenant->id,
            '--dry-run' => true,
            '--confirm' => true,
            '--json' => true,
        ]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('INVALID_ARGUMENT', $this->decodedArtisanOutput()['error_code']);

        $exit = Artisan::call('pack:repair', ['--confirm' => true, '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('TENANT_NOT_FOUND', $this->decodedArtisanOutput()['error_code']);

        $exit = Artisan::call('pack:repair', ['--tenant' => (string) $tenant->id, '--confirm' => true, '--json' => true]);
        $repaired = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertFalse($repaired['dry_run']);
        $this->assertTrue($repaired['ok']);
        $this->assertTrue($repaired['after']['ok']);
        $this->assertSame('applied', $repaired['applied'][0]['status'] ?? null);
        $this->assertNotNull(DB::selectOne('select 1 from pg_indexes where schemaname = ? and indexname = ?', ['tenant_'.$tenant->id, $indexName]));
        $this->assertSame(1, OperationLog::query()->where('action', 'pack.repair')->count());
        $this->assertNoInternalPaths(Artisan::output());

        $schema = 'tenant_'.$tenant->id;
        $table = SqlNaming::physicalTable('mold_project');
        DB::statement('alter table "'.$schema.'"."'.$table.'" drop column remark');
        $exit = Artisan::call('pack:repair', ['--tenant' => (string) $tenant->id, '--confirm' => true, '--json' => true]);
        $destructive = $this->decodedArtisanOutput();
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertFalse($destructive['ok']);
        $this->assertSame([], $destructive['applied']);
        $this->assertNotEmpty($destructive['refused']);
        $this->assertSame('critical', $destructive['after']['severity']);
        $this->assertSame('Cli Mold', DB::selectOne('select name from "'.$schema.'"."'.$table.'" where mold_no = ?', ['CLI-MOLD-1'])->name);
    }

    public function test_existing_pack_list_and_health_commands_still_work(): void
    {
        $this->publishMoldFixture();
        [$tenant] = $this->activeMoldTenant();

        $exit = Artisan::call('pack:list', ['--json' => true]);
        $list = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertSame(1, $list['count']);
        $this->assertSame('MOLD', $list['packs'][0]['pack_id']);
        $this->assertSame('1.0.0', $list['packs'][0]['version']);

        $exit = Artisan::call('pack:health', ['--tenant' => (string) $tenant->id, '--json' => true]);
        $health = $this->decodedArtisanOutput();
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertTrue($health['ok']);
        $this->assertSame('MOLD', $health['pack_id']);
        $this->assertSame('1.0.0', $health['pack_version']);

        $exit = Artisan::call('pack:health', ['--tenant' => 'missing-tenant', '--json' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame('TENANT_NOT_FOUND', $this->decodedArtisanOutput()['error_code']);
    }
}
