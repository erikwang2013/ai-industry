<?php

namespace Tests\Feature;

use App\Domain\Archive\ArchiveException;
use App\Domain\Archive\ArchiveExportService;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;
use ZipArchive;

class ArchiveExportTest extends RecordServiceTestCase
{
    private ArchiveExportService $archives;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->archives = $this->app->make(ArchiveExportService::class);
    }

    public function test_export_creates_manifest_ndjson_package_with_masking_checksum_and_audit(): void
    {
        RecordTestKit::seedDemo($this->tenant, [
            'code' => 'ARCH-1',
            'title' => '归档行',
            'qty' => 2,
            'active' => true,
            'status' => 'draft',
            'meta' => ['k' => 'v'],
            'secret' => 'top-secret',
        ]);
        RecordTestKit::seedMold($this->tenant, [
            'mold_no' => 'ARCH-M1',
            'name' => '归档模具',
            'amount' => '200.00',
            'is_frozen' => false,
        ]);
        $admin = $this->systemAdmin($this->tenant);

        $result = $this->archives->export($admin);

        $this->assertSame($this->tenant->id, $result['tenant_id']);
        $this->assertSame('local', $result['disk']);
        $this->assertSame($this->expectFormat(), $result['format']);
        $this->assertStringStartsWith('archives/tenant_'.$this->tenant->id.'/', $result['path']);
        $this->assertStringEndsWith('.'.$result['format'], $result['path']);
        $this->assertTrue($result['mask_sensitive']);
        $this->assertSame(['entities' => 2, 'rows' => 2, 'per_entity' => ['demo_item' => 1, 'mold_project' => 1]], $result['counts']);

        $bytes = Storage::disk('local')->get($result['path']);
        $this->assertIsString($bytes);
        $this->assertSame(hash('sha256', $bytes), $result['checksum']);
        $this->assertSame(strlen($bytes), $result['size_bytes']);

        $package = $this->readPackage($result);
        $manifest = $package['manifest'];
        $this->assertSame($result['export_id'], $manifest['export_id']);
        $this->assertSame($this->tenant->id, $manifest['tenant_id']);
        $this->assertSame($this->tenant->tenant_code, $manifest['tenant_code']);
        $this->assertSame($admin->id, $manifest['generated_by']);
        $this->assertSame('ndjson', $manifest['format']);
        $this->assertTrue($manifest['mask_sensitive']);
        $this->assertSame($result['counts'], $manifest['counts']);
        $this->assertCount(2, $manifest['entities']);
        $byKey = [];

        foreach ($manifest['entities'] as $entity) {
            $byKey[$entity['key']] = $entity;
        }

        $this->assertArrayHasKey('demo_item', $byKey);
        $this->assertArrayHasKey('mold_project', $byKey);
        $demoColumns = $byKey['demo_item']['columns'];
        $this->assertContains('id', $demoColumns);
        $this->assertContains('tenant_id', $demoColumns);
        $this->assertContains('record_status', $demoColumns);
        $this->assertContains('version', $demoColumns);
        $this->assertContains('created_at', $demoColumns);
        $this->assertContains('created_by', $demoColumns);
        $this->assertContains('code', $demoColumns);
        $this->assertContains('secret', $demoColumns);
        $this->assertNotContains('total', $demoColumns);

        $demoRow = $package['data']['demo_item'][0];
        $this->assertSame('ARCH-1', $demoRow['code']);
        $this->assertSame(2, $demoRow['qty']);
        $this->assertTrue($demoRow['active']);
        $this->assertSame(['k' => 'v'], $demoRow['meta']);
        $this->assertSame('[REDACTED]', $demoRow['secret']);
        $this->assertArrayNotHasKey('total', $demoRow);

        $moldRow = $package['data']['mold_project'][0];
        $this->assertSame('ARCH-M1', $moldRow['mold_no']);
        $this->assertSame('归档模具', $moldRow['name']);
        $this->assertFalse($moldRow['is_frozen']);

        $audit = OperationLog::query()->where('action', 'export')->where('object_type', 'archive')->firstOrFail();
        $this->assertSame($result['export_id'], $audit->object_id);
        $this->assertSame('human', $audit->actor_type);
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame($this->tenant->id, $audit->tenant_id);
        $this->assertSame('success', $audit->result);
        $this->assertSame($result['checksum'], $audit->after_json['checksum'] ?? null);
        $this->assertSame($result['path'], $audit->after_json['path'] ?? null);
        $this->assertEquals($result['counts'], $audit->after_json['counts'] ?? null);
    }

    public function test_mask_sensitive_false_and_field_trimming(): void
    {
        RecordTestKit::seedDemo($this->tenant, [
            'code' => 'ARCH-2',
            'title' => '裁剪',
            'qty' => 5,
            'secret' => 'plain-secret',
        ]);
        RecordTestKit::seedMold($this->tenant);
        $admin = $this->systemAdmin($this->tenant);

        $unmasked = $this->archives->export($admin, ['mask_sensitive' => false]);
        $this->assertFalse($unmasked['mask_sensitive']);
        $unmaskedPackage = $this->readPackage($unmasked);
        $this->assertFalse($unmaskedPackage['manifest']['mask_sensitive']);
        $this->assertSame('plain-secret', $unmaskedPackage['data']['demo_item'][0]['secret']);

        $trimmed = $this->archives->export($admin, [
            'entities' => ['demo_item'],
            'fields' => ['demo_item' => ['code', 'title']],
        ]);
        $this->assertSame(['entities' => 1, 'rows' => 1, 'per_entity' => ['demo_item' => 1]], $trimmed['counts']);
        $package = $this->readPackage($trimmed);
        $manifestEntity = $package['manifest']['entities'][0];
        $this->assertSame('demo_item', $manifestEntity['key']);
        $columns = $manifestEntity['columns'];
        $this->assertContains('code', $columns);
        $this->assertContains('title', $columns);
        $this->assertContains('id', $columns);
        $this->assertContains('tenant_id', $columns);
        $this->assertContains('record_status', $columns);
        $this->assertNotContains('qty', $columns);
        $this->assertNotContains('secret', $columns);
        $this->assertNotContains('total', $columns);
        $row = $package['data']['demo_item'][0];
        $this->assertSame($columns, array_keys($row));
        $this->assertSame('裁剪', $row['title']);
        $this->assertArrayNotHasKey('qty', $row);
    }

    public function test_export_validates_options_entities_and_fields(): void
    {
        $admin = $this->systemAdmin($this->tenant);

        $error = $this->expectError('ARCHIVE_VALIDATION_FAILED', 422, fn () => $this->archives->export($admin, ['entities' => ['nope']]));
        $this->assertArrayHasKey('entities', $error->errors);
        $error = $this->expectError('ARCHIVE_VALIDATION_FAILED', 422, fn () => $this->archives->export($admin, ['entities' => []]));
        $this->assertArrayHasKey('entities', $error->errors);
        $error = $this->expectError('ARCHIVE_VALIDATION_FAILED', 422, fn () => $this->archives->export($admin, ['entities' => 'demo_item']));
        $this->assertArrayHasKey('entities', $error->errors);
        $error = $this->expectError('ARCHIVE_VALIDATION_FAILED', 422, fn () => $this->archives->export($admin, [
            'entities' => ['demo_item'],
            'fields' => ['mold_project' => ['name']],
        ]));
        $this->assertArrayHasKey('fields', $error->errors);
        $error = $this->expectError('ARCHIVE_VALIDATION_FAILED', 422, fn () => $this->archives->export($admin, [
            'fields' => ['demo_item' => ['nope']],
        ]));
        $this->assertArrayHasKey('fields.demo_item', $error->errors);
        $error = $this->expectError('ARCHIVE_VALIDATION_FAILED', 422, fn () => $this->archives->export($admin, [
            'fields' => ['demo_item' => ['total']],
        ]));
        $this->assertArrayHasKey('fields.demo_item', $error->errors);
        $error = $this->expectError('ARCHIVE_VALIDATION_FAILED', 422, fn () => $this->archives->export($admin, ['mask_sensitive' => 'yes']));
        $this->assertArrayHasKey('mask_sensitive', $error->errors);
        $error = $this->expectError('ARCHIVE_VALIDATION_FAILED', 422, fn () => $this->archives->export($admin, ['fields' => ['demo_item' => 'code']]));
        $this->assertArrayHasKey('fields.demo_item', $error->errors);

        $this->assertSame(0, OperationLog::query()->where('action', 'export')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_export_is_tenant_isolated(): void
    {
        $tenantB = $this->createSecondTenant();
        RecordTestKit::seedDemo($this->tenant, ['code' => 'A-ONLY']);
        RecordTestKit::seedDemo($tenantB, ['code' => 'B-ONLY']);
        $adminA = $this->systemAdmin($this->tenant);
        $adminB = $this->systemAdmin($tenantB);

        $exportA = $this->archives->export($adminA);
        $exportB = $this->archives->export($adminB);
        $this->assertNotSame($exportA['export_id'], $exportB['export_id']);
        $this->assertStringContainsString('tenant_'.$this->tenant->id.'/', $exportA['path']);
        $this->assertStringContainsString('tenant_'.$tenantB->id.'/', $exportB['path']);

        $packageA = $this->readPackage($exportA);
        $packageB = $this->readPackage($exportB);
        $this->assertSame('A-ONLY', $packageA['data']['demo_item'][0]['code']);
        $this->assertSame('B-ONLY', $packageB['data']['demo_item'][0]['code']);
        $this->assertCount(1, $packageA['data']['demo_item']);
        $this->assertCount(1, $packageB['data']['demo_item']);

        $logs = OperationLog::query()->where('action', 'export')->where('object_type', 'archive')->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame($this->tenant->id, $logs[0]->tenant_id);
        $this->assertSame($adminA->id, $logs[0]->actor_id);
        $this->assertSame($tenantB->id, $logs[1]->tenant_id);
        $this->assertSame($adminB->id, $logs[1]->actor_id);
    }

    public function test_export_api_authorizes_system_admin_and_audits_denials(): void
    {
        RecordTestKit::seedDemo($this->tenant, ['code' => 'API-ARCH']);
        $admin = $this->systemAdmin($this->tenant);
        $executive = RecordTestKit::createUserWithRole($this->tenant, 'executive')[0];
        $operator = RecordTestKit::createUserWithRole($this->tenant, 'operator')[0];
        $domainAdmin = $this->user;

        $this->asUser($executive)->postJson('/api/v1/admin/archives/export')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($operator)->postJson('/api/v1/admin/archives/export')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($domainAdmin)->postJson('/api/v1/admin/archives/export')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $response = $this->asUser($admin)->postJson('/api/v1/admin/archives/export', [
            'entities' => ['demo_item'],
            'fields' => ['demo_item' => ['code']],
            'mask_sensitive' => false,
        ]);
        $response->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.tenant_id', $this->tenant->id)
            ->assertJsonPath('data.mask_sensitive', false)
            ->assertJsonPath('data.counts.entities', 1)
            ->assertJsonPath('data.counts.rows', 1);
        $path = $response->json('data.path');
        $this->assertIsString($path);
        $this->assertTrue(Storage::disk('local')->exists($path));
        $checksum = $response->json('data.checksum');
        $this->assertSame(hash('sha256', (string) Storage::disk('local')->get($path)), $checksum);

        $audit = OperationLog::query()->where('action', 'export')->where('object_type', 'archive')->firstOrFail();
        $this->assertSame($response->json('data.export_id'), $audit->object_id);
        $this->assertSame($admin->id, $audit->actor_id);

        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->get();
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $executive->id
            && ($log->after_json['permission'] ?? null) === 'admin:export:archive'));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $operator->id
            && ($log->after_json['permission'] ?? null) === 'admin:export:archive'));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $domainAdmin->id
            && ($log->after_json['permission'] ?? null) === 'admin:export:archive'));

        $this->asUser($admin)->postJson('/api/v1/admin/archives/export', ['entities' => ['nope']])
            ->assertStatus(422)->assertJsonPath('code', 'ARCHIVE_VALIDATION_FAILED')
            ->assertJsonStructure(['errors' => ['entities']]);
        $this->asUser($admin)->postJson('/api/v1/admin/archives/export', ['entities' => 'demo_item'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/archives/export', ['mask_sensitive' => 'maybe'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
    }

    public function test_export_api_requires_authentication(): void
    {
        $this->postJson('/api/v1/admin/archives/export')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    private function systemAdmin(SysTenant $tenant): SysUser
    {
        return RecordTestKit::createUserWithRole($tenant, 'system_admin')[0];
    }

    private function expectFormat(): string
    {
        return class_exists(ZipArchive::class) ? 'zip' : 'json';
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array{manifest: array<string, mixed>, data: array<string, list<array<string, mixed>>>}
     */
    private function readPackage(array $result): array
    {
        $path = (string) $result['path'];
        $bytes = (string) Storage::disk('local')->get($path);

        if ($result['format'] === 'zip') {
            $tmp = tempnam(sys_get_temp_dir(), 'archive_test_');
            $this->assertIsString($tmp);
            file_put_contents($tmp, $bytes);
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($tmp) === true);
            $manifestRaw = $zip->getFromName('manifest.json');
            $this->assertIsString($manifestRaw);
            $manifest = json_decode($manifestRaw, true);
            $this->assertIsArray($manifest);
            $data = [];

            foreach ($manifest['entities'] as $entity) {
                $this->assertIsArray($entity);
                $key = (string) $entity['key'];
                $ndjson = $zip->getFromName('data/'.$key.'.ndjson');
                $this->assertIsString($ndjson);
                $data[$key] = $this->decodeNdjson($ndjson);
            }

            $zip->close();
            @unlink($tmp);

            return ['manifest' => $manifest, 'data' => $data];
        }

        $bundle = json_decode($bytes, true);
        $this->assertIsArray($bundle);
        $this->assertIsArray($bundle['manifest']);
        $this->assertIsArray($bundle['data']);
        $data = [];

        foreach ($bundle['data'] as $entry) {
            $this->assertIsArray($entry);
            $data[(string) $entry['key']] = $this->decodeNdjson((string) $entry['ndjson']);
        }

        return ['manifest' => $bundle['manifest'], 'data' => $data];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function decodeNdjson(string $ndjson): array
    {
        $rows = [];

        foreach (explode("\n", trim($ndjson)) as $line) {
            if ($line === '') {
                continue;
            }

            $decoded = json_decode($line, true);
            $this->assertIsArray($decoded);
            $rows[] = $decoded;
        }

        return $rows;
    }

    private function expectError(string $code, int $status, callable $callback): ArchiveException
    {
        try {
            $callback();
        } catch (ArchiveException $exception) {
            $this->assertSame([$code, $status], [$exception->errorCode, $exception->httpStatus], $exception->getMessage());

            return $exception;
        }

        $this->fail("Expected ArchiveException [{$code}] was not thrown.");
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('archive-export-test')->plainTextToken);
    }
}
