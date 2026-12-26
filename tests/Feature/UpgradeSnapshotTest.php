<?php

namespace Tests\Feature;

use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackSnapshotService;
use App\Domain\Pack\SqlNaming;
use App\Domain\Pack\TenantOverrideService;
use App\Models\DictionaryItem;
use App\Models\OperationLog;
use App\Models\PackInstalledAsset;
use App\Models\PackInstalledDefinition;
use App\Models\PackSnapshot;
use App\Models\TenantPackBinding;
use App\Models\TenantPackOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PackUpgradeFixtures;
use Tests\TestCase;

class UpgradeSnapshotTest extends TestCase
{
    use PackUpgradeFixtures;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->cleanupWizardSchemas();
        $this->cleanupPackUpgradeFixtures();
        parent::tearDown();
    }

    public function test_create_list_verify_and_payload_format(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->insertMoldRow($tenant->id, 'SNAP-1', 'Snapshot Mold');
        $override = $this->app->make(TenantOverrideService::class)->create($tenant->id, [
            'override_type' => 'field',
            'target_ref' => 'mold_project.priority',
            'override_json' => ['label' => '优先级'],
        ], 1);
        $service = $this->app->make(PackSnapshotService::class);

        $snapshot = $service->create($tenant->id, 42);

        $this->assertSame($tenant->id, $snapshot->tenant_id);
        $this->assertSame(42, $snapshot->operation_id);
        $this->assertSame('json_export', $snapshot->snapshot_type);
        $this->assertMatchesRegularExpression('#^pack-snapshots/tenant_'.$tenant->id.'/op_42_[A-Za-z0-9]+\.json$#', $snapshot->storage_path);
        $this->assertTrue(Storage::disk('local')->exists($snapshot->storage_path));
        $fullPath = Storage::disk('local')->path($snapshot->storage_path);
        $this->assertSame(hash_file('sha256', $fullPath), $snapshot->checksum);
        $this->assertSame(filesize($fullPath), $snapshot->size_bytes);

        $payload = json_decode((string) file_get_contents($fullPath), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('ai-industry.pack_snapshot.v1', $payload['format']);
        $this->assertSame($tenant->id, $payload['tenant_id']);
        $this->assertSame(42, $payload['operation_id']);
        $this->assertSame('MOLD', $payload['pack_id']);
        $this->assertSame('1.0.0', $payload['pack_version']);
        $this->assertSame('tenant_'.$tenant->id, $payload['schema']);
        $this->assertSame('active', $payload['tenant']['status']);
        $this->assertTrue($payload['schema_exists']);
        foreach (['bindings', 'assets', 'definitions', 'roles', 'dictionaries', 'configs', 'overrides'] as $key) {
            $this->assertArrayHasKey($key, $payload);
        }
        $this->assertCount(1, $payload['bindings']);
        $this->assertNotEmpty($payload['assets']);
        $this->assertNotEmpty($payload['definitions']);
        $this->assertNotEmpty($payload['roles']);
        $this->assertNotEmpty($payload['dictionaries']);
        $this->assertNotEmpty($payload['configs']);
        $this->assertCount(1, $payload['overrides']);
        $this->assertSame('field', $payload['overrides'][0]['override_type']);
        $this->assertSame('mold_project.priority', $payload['overrides'][0]['target_ref']);
        $this->assertSame($override->id, TenantPackOverride::query()->where('tenant_id', $tenant->id)->value('id'));

        $table = SqlNaming::physicalTable('mold_project');
        $this->assertArrayHasKey($table, $payload['tables']);
        $this->assertArrayHasKey('columns', $payload['tables'][$table]);
        $this->assertArrayHasKey('rows', $payload['tables'][$table]);
        $this->assertArrayHasKey('indexes', $payload['tables'][$table]);
        $this->assertArrayHasKey('constraints', $payload['tables'][$table]);
        $this->assertCount(1, $payload['tables'][$table]['rows']);

        $this->assertTrue($service->verify($snapshot->id));
        $this->assertTrue($service->verify($snapshot));
        $listed = $service->list($tenant->id);
        $this->assertCount(1, $listed);
        $this->assertSame($snapshot->id, $listed[0]['id']);
        $this->assertSame($snapshot->checksum, $listed[0]['checksum']);

        $same = $service->recordSnapshot($tenant->id, 42, $snapshot->storage_path, $snapshot->checksum, (int) $snapshot->size_bytes);
        $this->assertSame($snapshot->id, $same->id);
        $this->assertSame(1, PackSnapshot::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_restore_recovers_schema_data_and_metadata(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $rowId = $this->insertMoldRow($tenant->id, 'SNAP-RESTORE', 'Original');
        $this->app->make(TenantOverrideService::class)->create($tenant->id, [
            'override_type' => 'field',
            'target_ref' => 'mold_project.priority',
            'override_json' => ['label' => '原始'],
        ], 1);
        $service = $this->app->make(PackSnapshotService::class);
        $snapshot = $service->create($tenant->id, 77);

        $schema = 'tenant_'.$tenant->id;
        $table = SqlNaming::physicalTable('mold_project');
        DB::statement('alter table "'.$schema.'"."'.$table.'" add column extra_col text');
        DB::statement('update "'.$schema.'"."'.$table.'" set name = ? where id = ?', ['Changed', $rowId]);
        TenantPackOverride::query()->where('tenant_id', $tenant->id)->delete();

        // Insert a different override after snapshot to ensure restore removes it.
        $this->app->make(TenantOverrideService::class)->create($tenant->id, [
            'override_type' => 'field',
            'target_ref' => 'mold_project.priority',
            'override_json' => ['label' => 'After'],
        ], 1);

        PackInstalledAsset::query()->where('tenant_id', $tenant->id)->delete();
        PackInstalledDefinition::query()->where('tenant_id', $tenant->id)->delete();
        DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->update(['item_label' => 'tampered']);

        $result = $service->restore($snapshot->id, 5);

        $this->assertTrue($result['ok']);
        $this->assertSame($snapshot->id, $result['snapshot_id']);
        $this->assertSame($tenant->id, $result['tenant_id']);
        $this->assertSame(77, $result['operation_id']);
        $this->assertSame('MOLD', $result['pack_id']);
        $this->assertSame('1.0.0', $result['pack_version']);
        $this->assertSame($snapshot->checksum, $result['checksum']);
        $this->assertGreaterThanOrEqual(1, $result['restored_tables']);
        $this->assertGreaterThanOrEqual(1, $result['restored_rows']);

        $columns = array_column(DB::select('select column_name from information_schema.columns where table_schema = ? and table_name = ?', [$schema, $table]), 'column_name');
        $this->assertNotContains('extra_col', $columns);
        $this->assertSame('Original', DB::selectOne('select name from "'.$schema.'"."'.$table.'" where id = ?', [$rowId])->name);
        $this->assertGreaterThan(0, PackInstalledAsset::query()->where('tenant_id', $tenant->id)->count());
        $this->assertGreaterThan(0, PackInstalledDefinition::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame('设计中', DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'designing')->value('item_label'));
        $this->assertSame(1, TenantPackOverride::query()->where('tenant_id', $tenant->id)->count());
        $restoredOverride = TenantPackOverride::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('mold_project.priority', $restoredOverride->target_ref);
        $this->assertSame('原始', $restoredOverride->override_json['label'] ?? null);

        $log = OperationLog::query()->where('action', 'pack.snapshot.restore')->orderByDesc('id')->firstOrFail();
        $this->assertSame((string) $snapshot->id, $log->object_id);
        $this->assertSame($tenant->id, $log->tenant_id);
        $this->assertSame(5, $log->actor_id);
    }

    public function test_verify_and_restore_detect_checksum_tampering_and_missing_file(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $service = $this->app->make(PackSnapshotService::class);
        $snapshot = $service->create($tenant->id, 1);
        $path = Storage::disk('local')->path($snapshot->storage_path);

        file_put_contents($path, (string) file_get_contents($path).' ');

        $this->assertFalse($service->verify($snapshot->id));
        try {
            $service->restore($snapshot->id, 1);
            $this->fail('Expected checksum mismatch');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_SNAPSHOT_CHECKSUM_MISMATCH, $error->errorCode);
            $this->assertSame(409, $error->httpStatus);
        }

        Storage::disk('local')->delete($snapshot->storage_path);
        $this->assertFalse($service->verify($snapshot->id));
        try {
            $service->restore($snapshot->id, 1);
            $this->fail('Expected snapshot file missing');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_SNAPSHOT_NOT_FOUND, $error->errorCode);
            $this->assertSame(404, $error->httpStatus);
        }

        try {
            $service->find(999999);
            $this->fail('Expected snapshot row missing');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_SNAPSHOT_NOT_FOUND, $error->errorCode);
        }
    }

    public function test_create_and_record_reject_invalid_tenant_type_and_unsafe_paths(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $service = $this->app->make(PackSnapshotService::class);

        try {
            $service->create($tenant->id, 1, 'file_archive_evil');
            $this->fail('Expected invalid snapshot type');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_SNAPSHOT_INVALID, $error->errorCode);
            $this->assertSame(422, $error->httpStatus);
        }

        try {
            $service->create(999999, 1);
            $this->fail('Expected tenant not found');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_NOT_FOUND, $error->errorCode);
            $this->assertSame(404, $error->httpStatus);
        }

        $badPaths = [
            'pack-snapshots/tenant_'.$tenant->id.'/../evil.json',
            'pack-snapshots/tenant_999/op_1_a.json',
            '/pack-snapshots/tenant_'.$tenant->id.'/op_1_a.json',
            'pack-snapshots\\tenant_'.$tenant->id.'\\op_1_a.json',
            'pack-snapshots/tenant_'.$tenant->id.'/op_1_a.txt',
            '',
        ];
        foreach ($badPaths as $path) {
            try {
                $service->recordSnapshot($tenant->id, 1, $path, 'abc', 3);
                $this->fail('Expected unsafe path rejection for '.$path);
            } catch (PackInstallException $error) {
                $this->assertSame(PackInstallException::PACK_SNAPSHOT_INVALID, $error->errorCode);
            }
        }

        $this->assertSame(0, PackSnapshot::query()->count());
        $binding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('MOLD', $binding->pack_id);
    }
}
