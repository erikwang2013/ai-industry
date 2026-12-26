<?php

namespace Tests\Feature;

use App\Domain\Ops\OpsHealthService;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class OpsHealthTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ops.metrics_token' => 'test-metrics-token',
            'ops.heartbeat_required' => true,
            'ops.backup_required' => false,
            'ops.thresholds.queue_backlog' => 500,
            'ops.thresholds.failed_jobs' => 10,
            'attachment.scanner.driver' => 'signature',
        ]);
        Cache::flush();
    }

    public function test_report_aggregates_checks_and_metrics_without_external_calls(): void
    {
        Artisan::call('ops:heartbeat');
        $this->assertSame(0, Artisan::call('ops:heartbeat', ['--json' => true]));
        $this->assertNotEmpty(trim(Artisan::output()));

        $report = $this->app->make(OpsHealthService::class)->report();

        $this->assertContains($report['status'], ['ok', 'warn']);
        $this->assertTrue($report['healthy']);
        $this->assertSame(config('app.version'), $report['version']);
        foreach (['database', 'queue', 'outbox', 'scheduler', 'backup', 'restore_drill', 'partitions', 'disk', 'attachment_scanner'] as $key) {
            $this->assertArrayHasKey($key, $report['checks']);
        }
        $this->assertSame('ok', $report['checks']['database']['status']);
        $this->assertSame('ok', $report['checks']['scheduler']['status']);
        $this->assertSame('skipped', $report['checks']['backup']['status']);
        $this->assertSame('ok', $report['checks']['attachment_scanner']['status']);
        $this->assertArrayHasKey('queue_pending', $report['metrics']);
        $this->assertArrayHasKey('outbox_pending', $report['metrics']);
        $this->assertArrayHasKey('heartbeat_age_seconds', $report['metrics']);
    }

    public function test_queue_backlog_threshold_warns_and_report_command_exit_policy(): void
    {
        config(['ops.thresholds.queue_backlog' => 0, 'ops.thresholds.queue_oldest_seconds' => 999999]);
        Cache::forget(OpsHealthService::HEARTBEAT_CACHE_KEY);
        config(['ops.heartbeat_required' => false]);

        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->getTimestamp(),
            'created_at' => now()->getTimestamp(),
        ]);

        $exit = Artisan::call('ops:health-report', ['--json' => true, '--fail-on' => 'never']);
        $this->assertSame(0, $exit);
        $report = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('warn', $report['checks']['queue']['status']);
        $this->assertSame('skipped', $report['checks']['scheduler']['status']);
        $this->assertSame(1, $report['metrics']['queue_pending']);

        $this->assertSame(1, Artisan::call('ops:health-report', ['--fail-on' => 'warn']));
        $this->assertSame(0, Artisan::call('ops:health-report', ['--fail-on' => 'critical']));
        $this->assertSame(2, Artisan::call('ops:health-report', ['--fail-on' => 'invalid']));
    }

    public function test_metrics_endpoint_requires_token_and_supports_json_and_prometheus(): void
    {
        Cache::put(OpsHealthService::HEARTBEAT_CACHE_KEY, now()->getTimestamp(), now()->addHour());

        $this->get('/metrics')->assertStatus(403);
        $this->withToken('wrong')->get('/metrics')->assertStatus(403);

        $json = $this->withToken('test-metrics-token')->getJson('/metrics');
        $json->assertOk()
            ->assertJsonPath('checks.database.status', 'ok')
            ->assertJsonStructure(['status', 'healthy', 'checks' => ['queue', 'outbox', 'scheduler'], 'metrics']);

        $text = $this->withHeaders(['X-Metrics-Token' => 'test-metrics-token'])->get('/metrics');
        $text->assertOk();
        $this->assertStringContainsString('text/plain', (string) $text->headers->get('Content-Type'));
        $this->assertStringContainsString('ai_industry_up ', (string) $text->getContent());
        $this->assertStringContainsString('ai_industry_check_status{check="database"}', (string) $text->getContent());
        $this->assertStringContainsString('ai_industry_queue_pending ', (string) $text->getContent());
    }

    public function test_metrics_endpoint_is_disabled_when_token_is_empty(): void
    {
        config(['ops.metrics_token' => '']);

        $this->get('/metrics')->assertStatus(403);
    }

    public function test_admin_ops_health_api_requires_admin_config_permission(): void
    {
        $tenant = $this->makeTenant();
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin', [], ['password_hash' => 'hash']);
        [$operator] = $this->makeUserWithRole($tenant, 'operator', [], ['password_hash' => 'hash']);
        Cache::put(OpsHealthService::HEARTBEAT_CACHE_KEY, now()->getTimestamp(), now()->addHour());

        $this->asUser($admin)->getJson('/api/v1/admin/ops/health')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.checks.database.status', 'ok');

        $this->asUser($operator)->getJson('/api/v1/admin/ops/health')
            ->assertStatus(403)
            ->assertJsonPath('code', 'FORBIDDEN');
    }

    public function test_filament_ops_health_page_renders_for_admin(): void
    {
        $tenant = $this->makeTenant();
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin');
        [$operator] = $this->makeUserWithRole($tenant, 'operator');
        Cache::put(OpsHealthService::HEARTBEAT_CACHE_KEY, now()->getTimestamp(), now()->addHour());

        $this->actingAs($admin, 'admin')
            ->get('/admin/ops-health')
            ->assertOk()
            ->assertSee('运维健康')
            ->assertSee('database')
            ->assertSee('queue_pending');

        $this->actingAs($operator, 'admin')
            ->get('/admin/ops-health')
            ->assertForbidden();
    }

    public function test_restore_drill_report_freshness_and_failure_are_checked(): void
    {
        $dir = sys_get_temp_dir().'/ai-industry-drills-'.uniqid();
        mkdir($dir, 0700, true);

        try {
            config([
                'ops.drill_required' => true,
                'ops.drill_report_dir' => $dir,
                'ops.drill_max_age_hours' => 192,
            ]);
            Cache::put(OpsHealthService::HEARTBEAT_CACHE_KEY, now()->getTimestamp(), now()->addHour());
            $service = $this->app->make(OpsHealthService::class);

            $missing = $service->report();
            $this->assertSame('warn', $missing['checks']['restore_drill']['status']);
            $this->assertSame(-1, $missing['metrics']['restore_drill_success']);

            file_put_contents($dir.'/drill-ok.json', json_encode([
                'success' => true,
                'finished_at' => now()->toIso8601String(),
            ], JSON_THROW_ON_ERROR));
            $ok = $service->report();
            $this->assertSame('ok', $ok['checks']['restore_drill']['status']);
            $this->assertSame(1, $ok['metrics']['restore_drill_success']);

            sleep(1);
            file_put_contents($dir.'/drill-failed.json', json_encode([
                'success' => false,
                'finished_at' => now()->toIso8601String(),
            ], JSON_THROW_ON_ERROR));
            $failed = $service->report();
            $this->assertSame('warn', $failed['checks']['restore_drill']['status']);
            $this->assertSame(0, $failed['metrics']['restore_drill_success']);
        } finally {
            foreach (glob($dir.'/*.json') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    public function test_lifecycle_report_command_lists_high_growth_tables(): void
    {
        $exit = Artisan::call('maintenance:lifecycle-report', ['--json' => true, '--fail-on' => 'never']);
        $this->assertSame(0, $exit);
        $report = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($report);
        $this->assertIsArray($report['tables'] ?? null);

        $this->assertSame('ok', $report['status']);
        $this->assertSame(1024, $report['warn_table_mb']);

        $tables = [];
        $operationLog = null;

        foreach ($report['tables'] as $item) {
            if (! is_array($item)) {
                continue;
            }

            $table = $item['table'] ?? null;

            if (is_string($table)) {
                $tables[] = $table;

                if ($table === 'core.operation_log') {
                    $operationLog = $item;
                }
            }
        }

        $this->assertContains('core.operation_log', $tables);
        $this->assertContains('core.agent_run', $tables);
        $this->assertContains('core.notification_outbox', $tables);
        $this->assertIsArray($operationLog);
        $this->assertTrue($operationLog['exists']);
        $this->assertTrue($operationLog['partitioned']);
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('ops-test')->plainTextToken);
    }
}
