<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmManager;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class LlmTestCommand extends Command
{
    use ResolvesTenant;

    protected $signature = 'llm:test
        {--tenant= : Tenant id or tenant_code}
        {--provider= : Provider id to test; defaults to the tenant default provider}';

    protected $description = 'Send a ping prompt to the configured LLM provider and print the result';

    public function handle(LlmManager $manager): int
    {
        $tenant = $this->resolveTenantOption();

        if ($tenant === null) {
            return $this->failOutput('LLM_NOT_CONFIGURED', 'Tenant not found; pass --tenant=<id|tenant_code>.');
        }

        $provider = $this->option('provider');
        $provider = is_string($provider) && trim($provider) !== '' ? trim($provider) : null;

        try {
            $result = $manager->test((int) $tenant->id, $provider);
        } catch (LlmException $exception) {
            return $this->failOutput($exception->errorCode, $exception->getMessage());
        } catch (Throwable) {
            return $this->failOutput('LLM_PROVIDER_ERROR', 'Unexpected error while testing LLM provider.');
        }

        $this->output->writeln($this->encode($result), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }

    private function failOutput(string $errorCode, string $message): int
    {
        $this->error(OutputFormatter::escape("LLM test failed [{$errorCode}]: {$message}"));

        return self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function encode(array $payload): string
    {
        return (string) json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT,
        );
    }
}
