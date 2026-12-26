<?php

namespace Tests\Feature;

use App\Domain\Config\ConfigService;
use App\Domain\Retention\RetentionException;
use App\Domain\Retention\RetentionService;
use App\Models\DataRequest;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

class RetentionTest extends RecordServiceTestCase
{
    private RetentionService $retention;

    private ConfigService $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->retention = $this->app->make(RetentionService::class);
        $this->config = $this->app->make(ConfigService::class);
    }

    public function test_scan_counts_due_items_per_category_creates_cleanup_requests_and_is_idempotent(): void
    {
        $this->configureAll($this->tenant, 30);
        $old = now()->subDays(60);
        $fresh = now()->subDays(1);

        $this->seedLog($this->tenant, $old);
        $this->seedLog($this->tenant, $fresh);
        $this->seedAttachment($this->tenant, $old);
        $this->seedAttachment($this->tenant, $fresh);
        RecordTestKit::seedDemo($this->tenant, ['created_at' => $old, 'updated_at' => $old]);
        RecordTestKit::seedDemo($this->tenant, ['created_at' => $fresh, 'updated_at' => $fresh]);
        $this->seedArchivedBinding($this->tenant, $old, 'archive_old');
        $this->seedArchivedBinding($this->tenant, $fresh, 'archive_fresh');
        $this->seedSnapshot($this->tenant, $old);
        $this->seedSnapshot($this->tenant, $fresh);
        $this->seedAgentRun($this->tenant, $old);
        $this->seedAgentRun($this->tenant, $fresh);

        $report = $this->retention->scan($this->tenant->id);

        $this->assertSame(1, $report['tenant_count']);
        $tenantReport = $report['tenants'][0];
        $this->assertSame($this->tenant->id, $tenantReport['tenant_id']);
        $this->assertSame($this->tenant->tenant_code, $tenantReport['tenant_code']);
        $this->assertNull($tenantReport['requests_skipped']);
        $expected = ['log' => 1, 'attachment' => 1, 'business' => 1, 'archive' => 2, 'llm_log' => 1];

        foreach ($expected as $category => $due) {
            $info = $tenantReport['categories'][$category];
            $this->assertTrue($info['configured'], $category);
            $this->assertSame(30, $info['retention_days'], $category);
            $this->assertSame($due, $info['due_count'], $category);
            $this->assertNotEmpty($info['cutoff'], $category);
        }

        $this->assertSame('core.operation_log', $tenantReport['categories']['log']['detail']['table']);
        $this->assertSame(1, $tenantReport['categories']['business']['detail']['entities']['demo_item'] ?? null);
        $this->assertSame(1, $tenantReport['categories']['archive']['detail']['archived_bindings'] ?? null);
        $this->assertSame(1, $tenantReport['categories']['archive']['detail']['expired_snapshots'] ?? null);
        $this->assertCount(5, $report['created_request_ids']);
        $this->assertSame(5, $report['created_count']);
        $this->assertSame($report['created_request_ids'], array_column($tenantReport['created_requests'], 'id'));

        $requests = DataRequest::query()->orderBy('id')->get();
        $this->assertCount(5, $requests);
        $subjects = [];

        foreach ($requests as $request) {
            $this->assertSame($this->tenant->id, (int) $request->tenant_id);
            $this->assertSame('retention_cleanup', $request->request_type);
            $this->assertSame('system:retention', $request->applicant);
            $this->assertSame('pending', $request->status);
            $this->assertStringStartsWith('retention:', $request->subject_ref);
            $this->assertSame('system', $request->steps[0]['actor_type']);
            $this->assertNull($request->steps[0]['actor_id']);
            $this->assertSame('pending', $request->steps[0]['status_to']);
            $subjects[] = $request->subject_ref;
        }

        sort($subjects);
        $this->assertSame([
            'retention:archive',
            'retention:attachment',
            'retention:business',
            'retention:llm_log',
            'retention:log',
        ], $subjects);

        $audit = OperationLog::query()->where('action', 'retention.scan')->orderBy('id')->get();
        $this->assertCount(1, $audit);
        $log = $audit[0];
        $this->assertSame('system', $log->actor_type);
        $this->assertNull($log->actor_id);
        $this->assertSame($this->tenant->id, $log->tenant_id);
        $this->assertSame('retention', $log->object_type);
        $this->assertSame((string) $this->tenant->id, $log->object_id);
        $this->assertSame('success', $log->result);
        $this->assertSame($report['created_request_ids'], $log->after_json['created_request_ids'] ?? null);
        $this->assertEquals($expected, array_map(
            static fn (array $c): int => $c['due_count'],
            $log->after_json['categories'] ?? [],
        ));

        $second = $this->retention->scan($this->tenant->id);
        $this->assertSame(0, $second['created_count']);
        $this->assertSame([], $second['created_request_ids']);
        $secondReport = $second['tenants'][0];
        $this->assertCount(5, $secondReport['existing_requests']);
        $this->assertSame([], $secondReport['created_requests']);
        $this->assertSame(5, DataRequest::query()->count());
        $this->assertSame(2, OperationLog::query()->where('action', 'retention.scan')->count());
    }

    public function test_scan_does_not_auto_delete_business_data_and_ignores_unconfigured_or_zero_days(): void
    {
        $old = now()->subDays(90);
        $demoId = RecordTestKit::seedDemo($this->tenant, ['created_at' => $old, 'updated_at' => $old]);
        $this->seedLog($this->tenant, $old);
        $this->config->set($this->tenant->id, ConfigService::SCOPE_TENANT, null, 'retention.log_days', 0, $this->user->id);

        $report = $this->retention->scan($this->tenant->id);
        $tenantReport = $report['tenants'][0];
        $this->assertFalse($tenantReport['categories']['log']['configured']);
        $this->assertNull($tenantReport['categories']['log']['retention_days']);
        $this->assertSame(0, $tenantReport['categories']['log']['due_count']);
        $this->assertFalse($tenantReport['categories']['business']['configured']);
        $this->assertSame(0, $report['created_count']);
        $this->assertSame(0, DataRequest::query()->count());
        $this->assertTrue(DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $demoId)->exists());
        $this->assertSame(1, DB::table('core.operation_log')->where('id', '>', 0)->where('tenant_id', $this->tenant->id)->where('created_at', '<', now()->subDays(89))->count());
    }

    public function test_configured_category_with_nothing_due_creates_no_request(): void
    {
        $this->config->set($this->tenant->id, ConfigService::SCOPE_TENANT, null, 'retention.log_days', 30, $this->user->id);
        $this->config->set($this->tenant->id, ConfigService::SCOPE_TENANT, null, 'retention.attachment_days', 30, $this->user->id);
        $this->seedLog($this->tenant, now()->subDays(2));

        $report = $this->retention->scan($this->tenant->id);
        $categories = $report['tenants'][0]['categories'];
        $this->assertTrue($categories['log']['configured']);
        $this->assertSame(0, $categories['log']['due_count']);
        $this->assertTrue($categories['attachment']['configured']);
        $this->assertSame(0, $categories['attachment']['due_count']);
        $this->assertSame(0, $report['created_count']);
        $this->assertSame(0, DataRequest::query()->count());
    }

    public function test_scan_without_tenant_isolates_each_tenant_and_tenant_filter_limits_scope(): void
    {
        $tenantB = $this->createSecondTenant();
        $userB = RecordTestKit::createEntityAdmin($tenantB);
        $old = now()->subDays(60);

        $this->config->set($this->tenant->id, ConfigService::SCOPE_TENANT, null, 'retention.log_days', 30, $this->user->id);
        $this->config->set($this->tenant->id, ConfigService::SCOPE_TENANT, null, 'retention.attachment_days', 30, $this->user->id);
        $this->config->set($tenantB->id, ConfigService::SCOPE_TENANT, null, 'retention.log_days', 30, $userB->id);
        $this->seedLog($this->tenant, $old);
        $this->seedLog($this->tenant, $old);
        $this->seedLog($tenantB, $old);
        $this->seedAttachment($tenantB, $old);

        $single = $this->retention->scan($this->tenant->id);
        $this->assertSame(1, $single['tenant_count']);
        $this->assertSame(1, $single['created_count']);
        $this->assertSame(0, DataRequest::query()->where('tenant_id', $tenantB->id)->count());

        $all = $this->retention->scan();
        $reports = [];

        foreach ($all['tenants'] as $item) {
            $reports[$item['tenant_id']] = $item;
        }

        $this->assertArrayHasKey($this->tenant->id, $reports);
        $this->assertArrayHasKey($tenantB->id, $reports);
        $this->assertSame([], $reports[$this->tenant->id]['created_requests']);
        $this->assertSame(1, count($reports[$tenantB->id]['created_requests']));
        $this->assertSame('retention:log', $reports[$tenantB->id]['created_requests'][0]['subject_ref']);
        $this->assertSame(0, $reports[$tenantB->id]['categories']['attachment']['due_count']);
        $this->assertFalse($reports[$tenantB->id]['categories']['attachment']['configured']);

        $bRequests = DataRequest::query()->where('tenant_id', $tenantB->id)->get();
        $this->assertCount(1, $bRequests);
        $this->assertSame($tenantB->id, (int) $bRequests[0]->tenant_id);
        $this->assertSame('retention:log', $bRequests[0]->subject_ref);

        $aIds = DataRequest::query()->where('tenant_id', $this->tenant->id)->pluck('id')->all();
        $bIds = DataRequest::query()->where('tenant_id', $tenantB->id)->pluck('id')->all();
        $this->assertSame([], array_intersect($aIds, $bIds));
    }

    public function test_summary_and_unknown_tenant_errors(): void
    {
        $this->config->set($this->tenant->id, ConfigService::SCOPE_TENANT, null, 'retention.log_days', 10, $this->user->id);
        $this->seedLog($this->tenant, now()->subDays(30));

        $report = $this->retention->scan($this->tenant->id);
        $summary = $this->retention->summary($this->tenant->id);
        $this->assertSame($this->tenant->id, $summary['tenant_id']);
        $this->assertTrue($summary['categories']['log']['configured']);
        $this->assertSame(10, $summary['categories']['log']['retention_days']);
        $this->assertSame(1, $summary['categories']['log']['due_count']);
        $this->assertSame($report['created_request_ids'], array_column($summary['open_requests'], 'id'));
        $this->assertSame('retention:log', $summary['open_requests'][0]['subject_ref']);
        $this->assertSame('pending', $summary['open_requests'][0]['status']);
        $this->assertNotEmpty($summary['generated_at']);

        try {
            $this->retention->summary(999999);
            $this->fail('Expected RetentionException was not thrown.');
        } catch (RetentionException $exception) {
            $this->assertSame(['RETENTION_TENANT_NOT_FOUND', 404], [$exception->errorCode, $exception->httpStatus]);
        }

        try {
            $this->retention->scan(999999);
            $this->fail('Expected RetentionException was not thrown.');
        } catch (RetentionException $exception) {
            $this->assertSame(['RETENTION_TENANT_NOT_FOUND', 404], [$exception->errorCode, $exception->httpStatus]);
        }
    }

    public function test_artisan_command_supports_tenant_option_and_json_output(): void
    {
        $this->config->set($this->tenant->id, ConfigService::SCOPE_TENANT, null, 'retention.log_days', 30, $this->user->id);
        $this->seedLog($this->tenant, now()->subDays(60));

        $exit = Artisan::call('retention:scan', ['--tenant' => $this->tenant->tenant_code, '--json' => true]);
        $this->assertSame(0, $exit);
        $payload = json_decode(trim(Artisan::output()), true);
        $this->assertIsArray($payload);
        $this->assertSame(1, $payload['tenant_count'] ?? null);
        $this->assertSame(1, $payload['created_count'] ?? null);
        $this->assertSame($this->tenant->id, $payload['tenants'][0]['tenant_id'] ?? null);
        $this->assertSame(1, $payload['tenants'][0]['categories']['log']['due_count'] ?? null);

        $exitHuman = Artisan::call('retention:scan', ['--tenant' => (string) $this->tenant->id]);
        $humanOut = Artisan::output();
        $this->assertSame(0, $exitHuman);
        $this->assertStringContainsString($this->tenant->tenant_code, $humanOut);
        $this->assertStringContainsString('existing request', $humanOut);

        $exitMissing = Artisan::call('retention:scan', ['--tenant' => 'NO_SUCH_TENANT', '--json' => true]);
        $this->assertSame(1, $exitMissing);
        $error = json_decode(trim(Artisan::output()), true);
        $this->assertIsArray($error);
        $this->assertSame('RETENTION_TENANT_NOT_FOUND', $error['error_code'] ?? null);
    }

    private function configureAll(SysTenant $tenant, int $days): void
    {
        $updater = $tenant->id === $this->tenant->id ? $this->user->id : null;

        foreach (['retention.log_days', 'retention.attachment_days', 'retention.business_days', 'retention.archive_days', 'retention.llm_log_days'] as $key) {
            $this->config->set($tenant->id, ConfigService::SCOPE_TENANT, null, $key, $days, $updater);
        }
    }

    private function seedLog(SysTenant $tenant, \DateTimeInterface $createdAt): void
    {
        DB::table('core.operation_log')->insert([
            'tenant_id' => $tenant->id,
            'actor_type' => 'system',
            'actor_id' => null,
            'terminal' => 'api',
            'action' => 'retention.test',
            'object_type' => 'test',
            'object_id' => '1',
            'request_id' => 'ret-'.bin2hex(random_bytes(4)),
            'result' => 'success',
            'created_at' => $createdAt,
        ]);
    }

    private function seedAttachment(SysTenant $tenant, \DateTimeInterface $createdAt): void
    {
        DB::table('core.attachment')->insert([
            'tenant_id' => $tenant->id,
            'business_type' => 'data_request',
            'business_id' => 1,
            'field_code' => 'proof',
            'filename' => 'old.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 10,
            'storage_driver' => 'local',
            'storage_path' => 'attachments/old.pdf',
            'version' => 1,
            'sha256' => str_repeat('b', 64),
            'sensitivity_level' => 'internal',
            'watermark_flag' => false,
            'uploaded_by' => $this->user->id,
            'status' => 'active',
            'created_at' => $createdAt,
        ]);
    }

    private function seedArchivedBinding(SysTenant $tenant, \DateTimeInterface $archivedAt, string $suffix): void
    {
        TenantPackBinding::create([
            'tenant_id' => $tenant->id,
            'pack_id' => 'DEMO',
            'pack_version' => '1.0.0',
            'binding_status' => 'archived',
            'schema_name' => 'tenant_'.$tenant->id.'_'.$suffix,
            'installed_at' => $archivedAt,
            'activated_at' => $archivedAt,
            'archived_at' => $archivedAt,
        ]);
    }

    private function seedSnapshot(SysTenant $tenant, \DateTimeInterface $createdAt): void
    {
        DB::table('core.pack_snapshot')->insert([
            'tenant_id' => $tenant->id,
            'operation_id' => 1,
            'snapshot_type' => 'json_export',
            'storage_path' => 'snapshots/'.bin2hex(random_bytes(4)).'.json',
            'checksum' => str_repeat('c', 64),
            'size_bytes' => 10,
            'expires_at' => null,
            'created_at' => $createdAt,
        ]);
    }

    private function seedAgentRun(SysTenant $tenant, \DateTimeInterface $createdAt): void
    {
        DB::table('core.agent_run')->insert([
            'tenant_id' => $tenant->id,
            'agent_code' => 'retention_test',
            'trigger_type' => 'manual',
            'trigger_source' => 'test',
            'input_summary' => json_encode(['q' => 'x']),
            'status' => 'succeeded',
            'token_input' => 0,
            'token_output' => 0,
            'cost' => 0,
            'started_at' => $createdAt,
            'created_at' => $createdAt,
        ]);
    }
}
