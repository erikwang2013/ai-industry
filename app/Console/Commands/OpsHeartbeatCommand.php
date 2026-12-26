<?php

namespace App\Console\Commands;

use App\Domain\Ops\OpsHealthService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Console\Output\OutputInterface;

class OpsHeartbeatCommand extends Command
{
    protected $signature = 'ops:heartbeat
        {--json : Output JSON}';

    protected $description = 'Record a scheduler heartbeat for ops:health-report and /metrics';

    public function handle(): int
    {
        $timestamp = now()->getTimestamp();
        Cache::put(OpsHealthService::HEARTBEAT_CACHE_KEY, $timestamp, now()->addHours(24));

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode([
                'heartbeat_at' => $timestamp,
                'cache_key' => OpsHealthService::HEARTBEAT_CACHE_KEY,
            ], JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line('Scheduler heartbeat recorded at '.now()->toIso8601String());
        }

        return self::SUCCESS;
    }
}
