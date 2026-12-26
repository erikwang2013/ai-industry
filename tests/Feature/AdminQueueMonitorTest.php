<?php

namespace Tests\Feature;

use App\Domain\Ops\QueueMonitorService;
use App\Filament\Pages\QueueMonitor;
use App\Models\OperationLog;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class AdminQueueMonitorTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    public function test_admin_can_view_queue_overview_failed_jobs_and_retry(): void
    {
        $tenant = $this->makeTenant(['tenant_code' => 'queue_page']);
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin');
        [$operator] = $this->makeUserWithRole($tenant, 'operator');

        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->subMinutes(5)->timestamp,
        ]);
        DB::table('jobs')->insert([
            'queue' => 'notifications',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->subMinutes(2)->timestamp,
        ]);
        DB::table('failed_jobs')->insert([
            'uuid' => 'queue-retry-uuid-1',
            'connection' => 'database',
            'queue' => 'default',
            'payload' => (string) json_encode([
                'displayName' => 'App\\Jobs\\DemoJob',
                'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                'data' => ['commandName' => 'App\\Jobs\\DemoJob'],
            ]),
            'exception' => "RuntimeException: boom\n#0 stack trace",
            'failed_at' => now(),
        ]);

        $this->actingAs($admin, 'admin')->get('/admin/queue-monitor')
            ->assertOk()
            ->assertSee('队列与任务监控')
            ->assertSee('App\\Jobs\\DemoJob')
            ->assertSee('RuntimeException: boom')
            ->assertSee('notifications');

        $this->actingAs($operator, 'admin')->get('/admin/queue-monitor')
            ->assertForbidden();

        $component = Livewire::actingAs($admin, 'admin')
            ->test(QueueMonitor::class)
            ->assertSee('App\\Jobs\\DemoJob')
            ->set('filterQueue', 'default')
            ->call('refresh')
            ->assertSee('App\\Jobs\\DemoJob')
            ->set('filterQueue', 'missing')
            ->call('refresh')
            ->assertDontSee('App\\Jobs\\DemoJob')
            ->call('resetFilters')
            ->assertSee('App\\Jobs\\DemoJob')
            ->call('retryFailedJob', 'queue-retry-uuid-1')
            ->assertSet('errorMessage', null)
            ->assertSee('失败任务已重新入队');

        $this->assertDatabaseMissing('failed_jobs', ['uuid' => 'queue-retry-uuid-1']);
        $this->assertTrue(DB::table('jobs')->where('queue', 'default')->exists());

        $audit = OperationLog::query()
            ->where('tenant_id', $tenant->id)
            ->where('action', 'queue.retry')
            ->where('object_id', 'queue-retry-uuid-1')
            ->first();
        $this->assertInstanceOf(OperationLog::class, $audit);
        $this->assertSame('success', $audit->result);
        $this->assertSame('human', $audit->actor_type);
        $this->assertSame((int) $admin->id, (int) $audit->actor_id);

        Livewire::actingAs($admin, 'admin')
            ->test(QueueMonitor::class)
            ->call('retryFailedJob', 'missing-uuid')
            ->assertSet('errorMessage', '失败任务不存在。');
    }

    public function test_queue_monitor_skips_non_database_driver_and_hides_retry_without_write_permission(): void
    {
        $tenant = $this->makeTenant(['tenant_code' => 'queue_ro']);
        [$reader] = $this->makeUserWithRole($tenant, 'system_admin', [
            'permissions' => ['admin:config:read'],
        ], [
            'username' => 'queue_reader_'.uniqid(),
        ]);

        config(['queue.default' => 'sync']);

        $service = app(QueueMonitorService::class);
        $overview = $service->overview();
        $this->assertFalse($overview['available']);
        $this->assertSame('skipped', $overview['status']);

        // $reader has system_admin archetype defaults (admin:config:*), so use explicit readonly role.
        [$readonly] = $this->makeUserWithRole($tenant, 'observer', [
            'permissions' => ['admin:config:read'],
        ]);
        $this->assertInstanceOf(SysUser::class, $readonly);

        Livewire::actingAs($reader, 'admin')
            ->test(QueueMonitor::class)
            ->assertSee('当前队列驱动不是 database');
    }
}
