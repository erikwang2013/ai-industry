<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\FormatsJsonOutput;
use App\Domain\Agent\AgentEvalService;
use App\Domain\Agent\AgentException;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class AgentEvalCommand extends Command
{
    use FormatsJsonOutput;

    protected $signature = 'agent:eval
        {--suite=all : Suite to run: all, definitions or redteam}
        {--json : Output the evaluation result as JSON}';

    protected $aliases = ['prompt:eval'];

    protected $description = 'Validate agent prompt/schema definitions and run red-team evaluation baselines';

    public function handle(AgentEvalService $evaluator): int
    {
        $suite = $this->option('suite');
        $suite = is_string($suite) && trim($suite) !== '' ? trim($suite) : 'all';

        try {
            $result = $evaluator->run($suite);
        } catch (AgentException $exception) {
            return $this->outputError($exception->errorCode, $exception->getMessage());
        } catch (Throwable) {
            return $this->outputError('AGENT_EVAL_FAILED', 'Unexpected error while running agent evaluation.');
        }

        if ($this->option('json')) {
            $this->output->writeln($this->encode($result), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line('Agent eval '.($result['ok'] ? 'passed' : 'failed').": {$result['passed']} passed, {$result['failed']} failed (suite={$result['suite']})");

            foreach ($result['checks'] as $check) {
                if ($check['ok']) {
                    continue;
                }

                $message = is_string($check['message']) && $check['message'] !== '' ? ' - '.$check['message'] : '';
                $this->line("FAIL [{$check['suite']}] {$check['name']}{$message}");
            }
        }

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }

    private function outputError(string $errorCode, string $message): int
    {
        if ($this->option('json')) {
            $this->output->writeln($this->encode([
                'ok' => false,
                'error_code' => $errorCode,
                'message' => $message,
            ]), OutputInterface::OUTPUT_RAW);

            return self::FAILURE;
        }

        return $this->failOutput($errorCode, $message);
    }
}
