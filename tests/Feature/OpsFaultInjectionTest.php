<?php

namespace Tests\Feature;

use App\Domain\Ops\OpsHealthService;
use App\Models\NotificationOutbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class OpsFaultInjectionTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ops.metrics_token' => 'fault-token',
            'ops.heartbeat_required' => false,
            'ops.backup_required' => false,
            'ops.drill_required' => false,
            'ops.thresholds.queue_backlog' => 500,
            'ops.thresholds.outbox_backlog' => 500,
            'attachment.scanner.driver' => 'signature',
        ]);
        Cache::forget(OpsHealthService::HEARTBEAT_CACHE_KEY);
    }

    public function test_outbox_backlog_and_failed_jobs_trigger_warnings_without_exiting_critical(): void
    {
        $tenant = $this->makeTenant();
        config([
            'ops.thresholds.outbox_backlog' => 1,
            'ops.thresholds.outbox_oldest_seconds' => 999999,
            'ops.thresholds.failed_jobs' => 0,
        ]);

        $this->outbox($tenant->id, 'pending-1', 'pending', now()->subMinutes(30));
        $this->outbox($tenant->id, 'pending-2', 'pending', now()->subMinutes(20));

        DB::table('failed_jobs')->insert([
            'uuid' => 'fault-uuid-1',
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'Simulated failure',
            'failed_at' => now(),
        ]);

        $exit = Artisan::call('ops:health-report', ['--json' => true, '--fail-on' => 'critical']);
        $this->assertSame(0, $exit);
        $report = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('warn', $report['checks']['outbox']['status']);
        $this->assertSame(2, $report['metrics']['outbox_pending']);
        $this->assertGreaterThan(0, $report['metrics']['outbox_oldest_seconds']);
        $this->assertSame('warn', $report['checks']['queue']['status']);
        $this->assertSame(1, $report['metrics']['failed_jobs_24h']);
        $this->assertSame('warn', $report['status']);
        $this->assertTrue($report['healthy']);
    }

    public function test_backup_freshness_fault_injection_missing_and_stale_batches(): void
    {
        $dir = sys_get_temp_dir().'/ai-industry-backup-fault-'.uniqid();
        mkdir($dir, 0700, true);

        try {
            config([
                'ops.backup_required' => true,
                'ops.backup_dir' => $dir,
                'ops.thresholds.backup_age_hours' => 36,
            ]);
            $service = $this->app->make(OpsHealthService::class);

            $missing = $service->report();
            $this->assertSame('warn', $missing['checks']['backup']['status']);
            $this->assertSame(-1, $missing['metrics']['backup_age_seconds']);

            $batch = $dir.'/backup_20261227T000000Z';
            mkdir($batch, 0700, true);
            $fresh = $service->report();
            $this->assertSame('ok', $fresh['checks']['backup']['status']);
            $this->assertGreaterThanOrEqual(0, $fresh['metrics']['backup_age_seconds']);

            touch($batch, time() - 3 * 86400);
            clearstatcache(true, $batch);
            $stale = $service->report();
            $this->assertSame('warn', $stale['checks']['backup']['status']);
            $this->assertGreaterThan(36 * 3600, $stale['metrics']['backup_age_seconds']);
        } finally {
            if (is_dir($dir.'/backup_20261227T000000Z')) {
                @rmdir($dir.'/backup_20261227T000000Z');
            }
            @rmdir($dir);
        }
    }

    private function outbox(int $tenantId, string $dedupe, string $status, Carbon $createdAt): NotificationOutbox
    {
        $row = new NotificationOutbox([
            'tenant_id' => $tenantId,
            'rule_id' => 'R1',
            'dedupe_key' => $dedupe,
            'recipient_type' => 'user',
            'recipient_id' => 1,
            'channel' => 'inapp',
            'template_code' => 'T1',
            'payload' => ['title' => 'fault'],
            'status' => $status,
        ]);
        $row->created_at = $createdAt;
        $row->updated_at = $createdAt;
        $row->save();

        return $row;
    }
}
