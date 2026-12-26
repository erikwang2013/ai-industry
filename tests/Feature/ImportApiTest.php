<?php

namespace Tests\Feature;

use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

class ImportApiTest extends RecordServiceTestCase
{
    public function test_import_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/import/template?entity=demo_item')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/import/preview', ['entity' => 'demo_item', 'csv' => "code\nX1"])
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/import/commit', ['entity' => 'demo_item'])
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_rbac_denies_non_admin_roles_and_audits_each_permission(): void
    {
        $executive = RecordTestKit::createUserWithRole($this->tenant, 'executive')[0];
        $operator = RecordTestKit::createUserWithRole($this->tenant, 'operator')[0];

        $this->asUser($executive)->getJson('/api/v1/import/template?entity=demo_item')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($executive)->postJson('/api/v1/import/preview', ['entity' => 'demo_item', 'csv' => "code\nX1"])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($operator)->postJson('/api/v1/import/commit', ['entity' => 'demo_item'])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($this->user)->getJson('/api/v1/import/template?entity=demo_item')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->get();
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $executive->id
            && ($log->after_json['permission'] ?? null) === 'admin:import:read'));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $executive->id
            && ($log->after_json['permission'] ?? null) === 'admin:import:preview'));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $operator->id
            && ($log->after_json['permission'] ?? null) === 'admin:import:commit'));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $this->user->id
            && ($log->after_json['permission'] ?? null) === 'admin:import:read'));
    }

    public function test_system_admin_downloads_csv_template_and_validation_errors_use_envelope(): void
    {
        $admin = $this->systemAdmin($this->tenant);

        $response = $this->asUser($admin)->get('/api/v1/import/template?entity=demo_item');
        $response->assertOk();
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $response->assertHeader('content-disposition', 'attachment; filename="demo_item_import_template.csv"');
        $content = (string) $response->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $header = strtok(substr($content, 3), "\n");
        $headers = explode(',', trim((string) $header));
        $this->assertContains('code*', $headers);
        $this->assertContains('title*', $headers);
        $this->assertContains('qty*', $headers);
        $this->assertContains('status*', $headers);
        $this->assertNotContains('total', $headers);

        $this->asUser($admin)->getJson('/api/v1/import/template')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonPath('errors.entity.0', 'The entity field is required.');
        $this->asUser($admin)->getJson('/api/v1/import/template?entity=unknown_entity')
            ->assertStatus(404)->assertJsonPath('code', 'ENTITY_NOT_FOUND');
        $this->asUser($admin)->postJson('/api/v1/import/preview', ['entity' => 'demo_item'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
    }

    public function test_preview_supports_json_and_multipart_csv_and_rejects_xlsx(): void
    {
        $admin = $this->systemAdmin($this->tenant);
        $csv = $this->csv(['code', 'title', 'qty', 'status'], [['API-P1', '接口一', '1', 'draft']]);

        $json = $this->asUser($admin)->postJson('/api/v1/import/preview', ['entity' => 'demo_item', 'csv' => $csv]);
        $json->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.entity', 'demo_item')
            ->assertJsonPath('data.total_rows', 1)
            ->assertJsonPath('data.valid_rows', 1)
            ->assertJsonPath('data.can_commit', true)
            ->assertJsonPath('data.errors', []);
        $this->assertNotEmpty($json->json('data.batch_token'));

        $file = UploadedFile::fake()->createWithContent('items.csv', $csv);
        $multipart = $this->asUser($admin)->withHeaders(['Accept' => 'application/json'])
            ->post('/api/v1/import/preview', ['entity' => 'demo_item', 'file' => $file]);
        $multipart->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.total_rows', 1)
            ->assertJsonPath('data.valid_rows', 1)
            ->assertJsonPath('data.preview.0.data.code', 'API-P1');

        $xlsx = UploadedFile::fake()->createWithContent('items.xlsx', "PK\x03\x04fake-xlsx");
        $this->asUser($admin)->withHeaders(['Accept' => 'application/json'])
            ->post('/api/v1/import/preview', ['entity' => 'demo_item', 'file' => $xlsx])
            ->assertStatus(422)->assertJsonPath('code', 'IMPORT_FORMAT_UNSUPPORTED')
            ->assertJsonPath('message', 'Only UTF-8 CSV files are supported; XLSX/XLS files are not supported. Save the sheet as CSV and upload it again.');

        $badFilename = $this->asUser($admin)->postJson('/api/v1/import/preview', [
            'entity' => 'demo_item',
            'csv' => $csv,
            'filename' => 'items.xls',
        ]);
        $badFilename->assertStatus(422)->assertJsonPath('code', 'IMPORT_FORMAT_UNSUPPORTED');

        $invalid = $this->asUser($admin)->postJson('/api/v1/import/preview', [
            'entity' => 'demo_item',
            'csv' => $this->csv(['code', 'title', 'qty', 'status'], [['API-P2', '', 'bad', 'legacy']]),
        ]);
        $invalid->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.can_commit', false)
            ->assertJsonPath('data.invalid_rows', 1)
            ->assertJsonPath('data.batch_token', null);
        $this->assertNotEmpty($invalid->json('data.errors'));
    }

    public function test_commit_with_token_upload_or_direct_json_writes_rows_in_tenant(): void
    {
        $admin = $this->systemAdmin($this->tenant);
        $csv = $this->csv(['code', 'title', 'qty', 'status', 'meta'], [
            ['API-C1', '令牌甲', '2', 'draft', '{"k":1}'],
            ['API-C2', '令牌乙', '3', 'done', ''],
        ]);

        $token = $this->asUser($admin)->postJson('/api/v1/import/preview', ['entity' => 'demo_item', 'csv' => $csv])
            ->assertOk()->json('data.batch_token');
        $tokenCommit = $this->asUser($admin)->postJson('/api/v1/import/commit', ['batch_token' => $token]);
        $tokenCommit->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.entity', 'demo_item')
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.imported', 2)
            ->assertJsonPath('data.failed', 0)
            ->assertJsonPath('data.errors', []);

        $row = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('code', 'API-C1')->first();
        $this->assertNotNull($row);
        $this->assertSame('令牌甲', $row->title);
        $this->assertSame(2, (int) $row->qty);
        $this->assertSame($admin->id, (int) $row->created_by);
        $this->assertSame($admin->id, (int) $row->updated_by);
        $this->assertSame($this->tenant->id, (int) $row->tenant_id);

        $uploadCsv = $this->csv(['code', 'title', 'qty', 'status'], [['API-C3', '上传丙', '1', 'paused']]);
        $file = UploadedFile::fake()->createWithContent('more.csv', $uploadCsv);
        $this->asUser($admin)->withHeaders(['Accept' => 'application/json'])
            ->post('/api/v1/import/commit', ['entity' => 'demo_item', 'file' => $file])
            ->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.imported', 1);

        $directCsv = $this->csv(['code', 'title', 'qty', 'status'], [['API-C4', '直接丁', '4', 'draft']]);
        $direct = $this->asUser($admin)->postJson('/api/v1/import/commit', ['entity' => 'demo_item', 'csv' => $directCsv]);
        $direct->assertOk()->assertJsonPath('data.imported', 1);
        $this->assertSame(4, $this->demoCount($this->tenant));

        $commitLog = OperationLog::query()->where('action', 'import.commit')->where('result', 'success')->firstOrFail();
        $this->assertSame('human', $commitLog->actor_type);
        $this->assertSame($admin->id, $commitLog->actor_id);
        $this->assertSame($this->tenant->id, $commitLog->tenant_id);
        $this->assertSame('DEMO', $commitLog->pack_id);

        $recordLog = OperationLog::query()->where('action', 'record.create')->where('object_type', 'demo_item')->firstOrFail();
        $this->assertSame('human', $recordLog->actor_type);
        $this->assertSame($admin->id, $recordLog->actor_id);
        $this->assertSame($this->tenant->id, $recordLog->tenant_id);
    }

    public function test_commit_validation_failure_returns_batch_report_and_writes_nothing(): void
    {
        $admin = $this->systemAdmin($this->tenant);
        $badCsv = $this->csv(['code', 'title', 'qty', 'status'], [
            ['API-V1', '失败', '5', 'draft'],
            ['API-V2', '坏状态', '1', 'legacy'],
        ]);

        $response = $this->asUser($admin)->postJson('/api/v1/import/commit', ['entity' => 'demo_item', 'csv' => $badCsv]);
        $response->assertStatus(422)->assertJsonPath('code', 'IMPORT_VALIDATION_FAILED');
        $batchId = $response->json('errors.batch_id');
        $this->assertIsString($batchId);
        $this->assertNotEmpty($batchId);
        $this->assertSame('demo_item', $response->json('errors.entity'));
        $this->assertSame(2, $response->json('errors.counts.total'));
        $this->assertSame(0, $response->json('errors.counts.imported'));
        $this->assertSame(2, $response->json('errors.counts.failed'));
        $errors = $response->json('errors.rows');
        $this->assertIsArray($errors);
        $this->assertSame(3, $errors[0]['row'] ?? null);
        $this->assertSame('status', $errors[0]['field'] ?? null);
        $this->assertSame(0, $this->demoCount($this->tenant));

        $errorLog = OperationLog::query()->where('action', 'import.commit')->where('result', 'error')->firstOrFail();
        $this->assertSame('validation_failed', $errorLog->reason);
        $this->assertSame($batchId, $errorLog->object_id);
        $this->assertSame($admin->id, $errorLog->actor_id);
    }

    public function test_commit_idempotency_header_replays_and_rejects_mismatch(): void
    {
        $admin = $this->systemAdmin($this->tenant);
        $csv = $this->csv(['code', 'title', 'qty', 'status'], [['API-I1', '幂等', '1', 'draft']]);

        $first = $this->asUser($admin)->withHeaders(['Idempotency-Key' => 'api-import-key-1'])
            ->postJson('/api/v1/import/commit', ['entity' => 'demo_item', 'csv' => $csv]);

        $second = $this->asUser($admin)->withHeaders(['Idempotency-Key' => 'api-import-key-1'])
            ->postJson('/api/v1/import/commit', ['entity' => 'demo_item', 'csv' => $csv]);

        $this->assertSame($first->json('data.batch_id'), $second->json('data.batch_id'));
        $this->assertSame(1, $this->demoCount($this->tenant));

        $other = $this->csv(['code', 'title', 'qty', 'status'], [['API-I2', '不同', '1', 'draft']]);
        $this->asUser($admin)->withHeaders(['Idempotency-Key' => 'api-import-key-1'])
            ->postJson('/api/v1/import/commit', ['entity' => 'demo_item', 'csv' => $other])
            ->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');
        $this->assertSame(1, $this->demoCount($this->tenant));
    }

    public function test_token_from_another_tenant_or_user_is_forbidden_and_audited(): void
    {
        $admin = $this->systemAdmin($this->tenant);
        $csv = $this->csv(['code', 'title', 'qty', 'status'], [['API-T1', '越权', '1', 'draft']]);
        $token = $this->asUser($admin)->postJson('/api/v1/import/preview', ['entity' => 'demo_item', 'csv' => $csv])
            ->assertOk()->json('data.batch_token');

        $otherUser = RecordTestKit::createUserWithRole($this->tenant, 'system_admin')[0];
        $this->asUser($otherUser)->postJson('/api/v1/import/commit', ['batch_token' => $token])
            ->assertStatus(403)->assertJsonPath('code', 'IMPORT_TOKEN_FORBIDDEN');
        $this->assertSame(0, $this->demoCount($this->tenant));

        $tenantB = $this->createSecondTenant();
        $adminB = $this->systemAdmin($tenantB);
        $this->asUser($adminB)->postJson('/api/v1/import/commit', ['batch_token' => $token])
            ->assertStatus(403)->assertJsonPath('code', 'IMPORT_TOKEN_FORBIDDEN');
        $this->assertSame(0, $this->demoCount($tenantB));

        $denied = OperationLog::query()->where('action', 'import.commit')->where('result', 'denied')->get();
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $otherUser->id
            && $log->reason === 'token_actor_mismatch'
            && $log->tenant_id === $this->tenant->id));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $adminB->id
            && $log->reason === 'token_actor_mismatch'
            && $log->tenant_id === $tenantB->id));
    }

    public function test_direct_commit_only_touches_the_callers_tenant(): void
    {
        $tenantB = $this->createSecondTenant();
        $adminA = $this->systemAdmin($this->tenant);
        $adminB = $this->systemAdmin($tenantB);

        $csvA = $this->csv(['code', 'title', 'qty', 'status'], [['API-S1', '甲租户', '1', 'draft']]);
        $csvB = $this->csv(['code', 'title', 'qty', 'status'], [
            ['API-S1', '乙租户', '1', 'draft'],
            ['API-S2', '乙租户二', '2', 'done'],
        ]);

        $this->asUser($adminA)->postJson('/api/v1/import/commit', ['entity' => 'demo_item', 'csv' => $csvA])
            ->assertOk()->assertJsonPath('data.imported', 1);
        $this->asUser($adminB)->postJson('/api/v1/import/commit', ['entity' => 'demo_item', 'csv' => $csvB])
            ->assertOk()->assertJsonPath('data.imported', 2);

        $this->assertSame(1, $this->demoCount($this->tenant));
        $this->assertSame(2, $this->demoCount($tenantB));
        $this->assertSame('甲租户', DB::table('tenant_'.$this->tenant->id.'.demo_item')->value('title'));
        $this->assertSame('乙租户', DB::table('tenant_'.$tenantB->id.'.demo_item')->where('code', 'API-S1')->value('title'));
    }

    private function systemAdmin(SysTenant $tenant): SysUser
    {
        return RecordTestKit::createUserWithRole($tenant, 'system_admin')[0];
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     */
    private function csv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    private function demoCount(?SysTenant $tenant = null): int
    {
        $tenant ??= $this->tenant;

        return (int) DB::table('tenant_'.$tenant->id.'.demo_item')->count();
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('import-api-test')->plainTextToken);
    }
}
