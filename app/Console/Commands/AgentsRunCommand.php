<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\FormatsJsonOutput;
use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Agent\AgentException;
use App\Domain\Agent\AgentRunner;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class AgentsRunCommand extends Command
{
    use FormatsJsonOutput;
    use ResolvesTenant;

    protected $signature = 'agents:run
        {--tenant= : Tenant id or tenant_code}
        {--agent= : Agent code}
        {--trigger=manual : Trigger type: schedule, event or manual}
        {--json : Output the run result as JSON}';

    protected $description = 'Run an installed agent for a tenant with the given trigger';

    public function handle(AgentRunner $runner): int
    {
        $tenant = $this->resolveTenantOption();

        if ($tenant === null) {
            return $this->outputError('TENANT_REQUIRED', 'Tenant not found; pass --tenant=<id|tenant_code>.');
        }

        $agent = $this->option('agent');

        if (! is_string($agent) || trim($agent) === '') {
            return $this->outputError('AGENT_REQUIRED', 'Pass --agent=<code>.');
        }

        $trigger = $this->option('trigger');
        $trigger = is_string($trigger) && trim($trigger) !== '' ? trim($trigger) : 'manual';

        if (! in_array($trigger, ['schedule', 'event', 'manual'], true)) {
            return $this->outputError('AGENT_INVALID_TRIGGER', 'trigger must be schedule, event or manual.');
        }

        try {
            $run = $runner->run((int) $tenant->id, trim($agent), $trigger, ['source' => 'cli']);
        } catch (AgentException $exception) {
            return $this->outputError($exception->errorCode, $exception->getMessage());
        } catch (Throwable) {
            return $this->outputError('AGENT_INTERNAL_ERROR', 'Unexpected error while running agent.');
        }

        $ok = $run->status === 'succeeded';
        $payload = [
            'ok' => $ok,
            'agent_run_id' => (int) $run->id,
            'agent_code' => $run->agent_code,
            'trigger_type' => $run->trigger_type,
            'status' => $run->status,
            'output' => $run->output_json,
            'error' => $run->error,
            'token_input' => (int) $run->token_input,
            'token_output' => (int) $run->token_output,
            'cost' => $run->cost,
            'prompt_version' => $run->prompt_version,
            'model' => $run->model,
        ];

        if ($this->option('json')) {
            $this->output->writeln($this->encode($payload), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line("Agent [{$run->agent_code}] run #{$run->id} trigger={$run->trigger_type} status={$run->status}");
            if ($run->error !== null) {
                $this->error($run->error);
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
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
