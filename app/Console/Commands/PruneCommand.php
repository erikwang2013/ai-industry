<?php

namespace App\Console\Commands;

use App\Domain\Audit\OperationLogger;
use App\Domain\Ops\DataRetentionService;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Symfony\Component\Console\Output\OutputInterface;

class PruneCommand extends Command
{
    protected $signature = 'maintenance:prune
        {--table= : Limit cleanup to one table (notification_outbox|agent_run|job_run_state)}
        {--confirm : Actually delete terminal rows (default is dry-run)}
        {--chunk=1000 : Delete batch size (1..5000)}
        {--json : Output JSON}';

    protected $description = 'Dry-run or prune terminal rows in high-growth operational tables past their retention window';

    public function handle(DataRetentionService $retention, OperationLogger $logger): int
    {
        $table = $this->option('table');
        $table = is_string($table) && trim($table) !== '' ? trim($table) : null;
        $confirm = (bool) $this->option('confirm');

        try {
            $report = $retention->run($confirm, $table, (int) $this->option('chunk'));
        } catch (InvalidArgumentException $exception) {
            if ($this->option('json')) {
                $this->output->writeln((string) json_encode([
                    'error_code' => 'INVALID_TABLE',
                    'message' => $exception->getMessage(),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
            } else {
                $this->error($exception->getMessage());
            }

            return self::INVALID;
        }

        if ($confirm) {
            $logger->log(
                action: 'maintenance.prune',
                objectType: 'operations',
                after: [
                    'tables' => array_map(static fn (array $item): array => [
                        'table' => $item['table'],
                        'deleted' => $item['deleted'],
                        'retention_days' => $item['retention_days'],
                    ], $report['tables']),
                    'total_deleted' => $report['total_deleted'],
                ],
                overrides: ['tenant_id' => 0, 'actor_type' => 'system', 'actor_id' => null, 'terminal' => 'service'],
            );
        }

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        $this->line('Retention prune '.($confirm ? 'executed' : 'dry-run').' at '.$report['generated_at']);
        $this->table(
            ['Table', 'Statuses', 'Timestamp', 'Retention days', 'Cutoff', 'Candidates', 'Deleted'],
            array_map(static fn (array $item): array => [
                $item['table'],
                implode(', ', $item['statuses']),
                $item['timestamp_column'],
                $item['retention_days'],
                $item['cutoff'],
                $item['candidates'],
                $item['deleted'],
            ], $report['tables']),
        );
        $this->line(sprintf('Candidates: %d; deleted: %d', $report['total_candidates'], $report['total_deleted']));

        return self::SUCCESS;
    }
}
