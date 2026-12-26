<?php

namespace Tests\Feature;

use App\Domain\Config\ConfigService;
use App\Domain\Config\ConfigValidationException;
use App\Domain\Ops\TenantUsageService;
use App\Filament\Pages\TenantUsage;
use App\Models\AgentRun;
use App\Models\Attachment;
use App\Models\NotificationOutbox;
use App\Models\OperationLog;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class TenantUsageTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'tenancy.quotas' => [
                'users' => 0,
                'roles' => 0,
                'attachments' => 0,
                'attachments_mb' => 0,
                'operation_logs' => 0,
                'notification_outbox' => 0,
                'agent_runs' => 0,
            ],
            'tenancy.quota_warn_percent' => 80.0,
        ]);
    }

    public function test_tenant_usage_page_and_cli_report_metrics_and_quotas(): void
    {
        $tenant = $this->makeTenant(['tenant_code' => 'usage_tenant', 'name' => '用量租户']);
        $other = $this->makeTenant(['tenant_code' => 'usage_other']);
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin');
        $this->makeUser($tenant);
        $this->makeUser($other);

        Attachment::create([
            'tenant_id' => $tenant->id,
            'business_type' => 'entity',
            'business_id' => 1,
            'filename' => 'a.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 1048576,
            'storage_driver' => 'local',
            'storage_path' => 'tenants/1/a.pdf',
            'version' => 1,
            'sha256' => str_repeat('a', 64),
            'sensitivity_level' => 'internal',
            'watermark_flag' => false,
            'uploaded_by' => $admin->id,
            'status' => 'active',
        ]);
        Attachment::create([
            'tenant_id' => $other->id,
            'business_type' => 'entity',
            'business_id' => 2,
            'filename' => 'other.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 5242880,
            'storage_driver' => 'local',
            'storage_path' => 'tenants/2/other.pdf',
            'version' => 1,
            'sha256' => str_repeat('b', 64),
            'sensitivity_level' => 'internal',
            'watermark_flag' => false,
            'uploaded_by' => $admin->id,
            'status' => 'active',
        ]);

        foreach (range(1, 4) as $i) {
            OperationLog::create([
                'tenant_id' => $tenant->id,
                'actor_type' => 'human',
                'actor_id' => $admin->id,
                'terminal' => 'pc',
                'action' => 'login',
                'object_type' => 'sys_user',
                'object_id' => (string) $admin->id,
                'request_id' => 'usage-req-'.$i,
                'result' => 'success',
            ]);
        }
        NotificationOutbox::create([
            'tenant_id' => $tenant->id,
            'rule_id' => 'R1',
            'dedupe_key' => 'usage-outbox-1',
            'recipient_type' => 'user',
            'recipient_id' => $admin->id,
            'channel' => 'inapp',
            'template_code' => 'T1',
            'payload' => ['title' => 'hi'],
            'status' => 'pending',
        ]);
        AgentRun::create([
            'tenant_id' => $tenant->id,
            'agent_code' => 'A1',
            'trigger_type' => 'manual',
            'trigger_source' => 'test',
            'input_summary' => ['x' => 1],
            'status' => 'succeeded',
            'token_input' => 10,
            'token_output' => 5,
            'cost' => 0,
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        $config = app(ConfigService::class);
        $config->set($tenant->id, 'tenant', null, 'quota.users', 2, $admin->id);
        $config->set($tenant->id, 'tenant', null, 'quota.attachments_mb', 2, $admin->id);
        $config->set($tenant->id, 'tenant', null, 'quota.operation_logs', 8, $admin->id);

        $usage = app(TenantUsageService::class)->usage($tenant->id);
        $this->assertSame('usage_tenant', $usage['tenant_code']);
        $this->assertSame(2, $usage['used']['users']);
        $this->assertSame(1, $usage['used']['attachments']);
        $this->assertSame(1.0, $usage['used']['attachments_mb']);
        $this->assertSame(7, $usage['used']['operation_logs']);
        $this->assertSame(1, $usage['used']['notification_outbox']);
        $this->assertSame(1, $usage['used']['agent_runs']);
        $this->assertSame('critical', $usage['status']);

        $items = collect($usage['items'])->keyBy('key');
        $this->assertSame('critical', $items['users']['status']);
        $this->assertSame(100.0, $items['users']['percent']);
        $this->assertSame('warn', $items['operation_logs']['status']);
        $this->assertSame(87.5, $items['operation_logs']['percent']);
        $this->assertSame('ok', $items['attachments_mb']['status']);

        $this->actingAs($admin, 'admin')->get('/admin/tenant-usage')
            ->assertOk()
            ->assertSee('租户用量')
            ->assertSee('用量租户')
            ->assertSee('用量与配额');

        Livewire::actingAs($admin, 'admin')
            ->test(TenantUsage::class)
            ->assertSee('用量与配额')
            ->assertSee('1 MB')
            ->assertSee('100%')
            ->call('refreshUsage')
            ->assertSet('errorMessage', null);

        $exit = Artisan::call('tenant:usage', ['--tenant' => 'usage_tenant', '--json' => true]);
        $this->assertSame(0, $exit);
        $payload = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($tenant->id, $payload['tenant_id']);
        $this->assertSame(2, $payload['used']['users']);
        $this->assertSame('critical', $payload['status']);
    }

    public function test_quota_config_validation_rejects_unknown_metric_and_negative_values(): void
    {
        $tenant = $this->makeTenant();
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin');
        $config = app(ConfigService::class);

        foreach ([['quota.unknown', 1], ['quota.users', -1], ['quota.users', 'many']] as [$key, $value]) {
            try {
                $config->set($tenant->id, 'tenant', null, $key, $value, $admin->id);
                $this->fail("Expected ConfigValidationException for {$key}");
            } catch (ConfigValidationException $exception) {
                $this->assertStringContainsString($key, $exception->getMessage());
            }
        }

        $usage = app(TenantUsageService::class)->usage($tenant->id);
        $items = collect($usage['items'])->keyBy('key');
        $this->assertSame(0, $items['users']['limit']);
        $this->assertSame('ok', $usage['status']);

        $readonly = $this->makeUser($tenant);
        $this->assertInstanceOf(SysUser::class, $readonly);
    }
}
