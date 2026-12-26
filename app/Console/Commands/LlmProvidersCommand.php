<?php

namespace App\Console\Commands;

use App\Domain\Llm\ProviderCatalog;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

class LlmProvidersCommand extends Command
{
    protected $signature = 'llm:providers
        {--json : Output the provider catalogue as JSON}';

    protected $description = 'List built-in LLM providers, protocols and sample models';

    public function handle(): int
    {
        $providers = ProviderCatalog::all();
        $protocols = ProviderCatalog::protocols();

        if ($this->option('json')) {
            $this->output->writeln($this->encode([
                'providers' => $providers,
                'protocols' => $protocols,
            ]), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        $rows = [];

        foreach ($providers as $provider) {
            $rows[] = [
                $provider['id'],
                $provider['name'],
                $provider['category'],
                $provider['protocol'],
                $provider['default_model'],
                $provider['default_base_url'],
                $provider['requires_api_key'] ? 'yes' : 'no',
            ];
        }

        $this->table(
            ['ID', 'Name', 'Category', 'Protocol', 'Default model', 'Base URL', 'Key required'],
            $rows,
        );
        $this->line('Protocols: '.implode(', ', $protocols));

        return self::SUCCESS;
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
