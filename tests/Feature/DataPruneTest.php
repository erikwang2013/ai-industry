<?php

namespace Tests\Feature;

use App\Models\AgentRun;
use App\Models\JobRunState;
use App\Models\NotificationOutbox;
use App\Models\OperationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class DataPruneTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    public function test_prune_dry_run_then_confirm_deletes_only_expired_terminal_rows(): void
    {
        $tenant = $this->makeTenant();
        $now = now();

        $oldSent = $this->outbox($tenant->id, 'old-sent', 'sent', $now->copy()->subDays(200));
        $oldPending = $this->outbox($tenant->id, 'old-pending', 'pending', $now->copy()->subDays(200));
        $newSent = $this->outbox($tenant->id, 'new-sent', 'sent', $now->copy()->subDays(10));

        $oldRun = $this->agentRun($tenant->id, 'old-run', 'succeeded', $now->copy()->subDays(400));
        $oldRunning = $this->agentRun($tenant->id, 'old-running', 'running', $now->copy()->subDays(400));

        $oldJob = $this->jobState('old-job', 'succeeded', $now->copy()->subDays(120));
        $oldJobPending = $this->jobState('old-job-pending', 'pending', $now->copy()->subDays(120));

        $dry = Artisan::call('maintenance:prune', ['--json' => true]);
        $this->assertSame(0, $dry);
        $dryReport = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($dryReport['confirm']);
        $this->assertSame(3, $dryReport['total_candidates']);
        $this->assertSame(0, $dryReport['total_deleted']);
        $this->assertTrue(NotificationOutbox::query()->whereKey($oldSent->id)->exists());
        $this->assertTrue(AgentRun::query()->whereKey($oldRun->id)->exists());
        $this->assertTrue(JobRunState::query()->whereKey($oldJob->id)->exists());

        $exit = Artisan::call('maintenance:prune', ['--confirm' => true, '--json' => true]);
        $this->assertSame(0, $exit);
        $report = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($report['confirm']);
        $this->assertSame(3, $report['total_deleted']);

        $this->assertDatabaseMissing('notification_outbox', ['id' => $oldSent->id]);
        $this->assertDatabaseHas('notification_outbox', ['id' => $oldPending->id]);
        $this->assertDatabaseHas('notification_outbox', ['id' => $newSent->id]);
        $this->assertDatabaseMissing('agent_run', ['id' => $oldRun->id]);
        $this->assertDatabaseHas('agent_run', ['id' => $oldRunning->id]);
        $this->assertDatabaseMissing('job_run_state', ['id' => $oldJob->id]);
        $this->assertDatabaseHas('job_run_state', ['id' => $oldJobPending->id]);

        $this->assertTrue(OperationLog::query()
            ->where('action', 'maintenance.prune')
            ->where('result', 'success')
            ->exists());
    }

    public function test_prune_can_target_one_table_and_rejects_unknown_tables(): void
    {
        $tenant = $this->makeTenant();
        $this->outbox($tenant->id, 'old-sent', 'sent', now()->subDays(200));
        $this->agentRun($tenant->id, 'old-run', 'failed', now()->subDays(400));

        $exit = Artisan::call('maintenance:prune', ['--table' => 'notification_outbox', '--confirm' => true, '--json' => true]);
        $this->assertSame(0, $exit);
        $report = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(1, $report['tables']);
        $this->assertSame(1, $report['total_deleted']);
        $this->assertSame(1, AgentRun::query()->count());

        $this->assertSame(2, Artisan::call('maintenance:prune', ['--table' => 'operation_log', '--json' => true]));
        $payload = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('INVALID_TABLE', $payload['error_code'] ?? null);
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
            'payload' => ['title' => 'demo'],
            'status' => $status,
        ]);
        $row->created_at = $createdAt;
        $row->updated_at = $createdAt;
        $row->save();

        return $row;
    }

    private function agentRun(int $tenantId, string $triggerSource, string $status, Carbon $createdAt): AgentRun
    {
        $run = new AgentRun([
            'tenant_id' => $tenantId,
            'agent_code' => 'A1',
            'trigger_type' => 'manual',
            'trigger_source' => $triggerSource,
            'input_summary' => ['input' => 'demo'],
            'status' => $status,
            'started_at' => $createdAt,
        ]);
        $run->created_at = $createdAt;
        $run->save();

        return $run;
    }

    private function jobState(string $runId, string $status, Carbon $updatedAt): JobRunState
    {
        $state = new JobRunState([
            'job_key' => 'JobKey',
            'run_id' => $runId,
            'status' => $status,
        ]);
        $state->created_at = $updatedAt;
        $state->updated_at = $updatedAt;
        $state->save();

        return $state;
    }
}
