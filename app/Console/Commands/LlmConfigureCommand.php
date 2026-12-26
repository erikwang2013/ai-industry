<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Llm\LlmConfigService;
use App\Domain\Llm\LlmException;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class LlmConfigureCommand extends Command
{
    use ResolvesTenant;

    protected $signature = 'llm:configure
        {--tenant= : Tenant id or tenant_code}
        {--provider= : Provider id to configure}
        {--base-url= : Override the provider API base URL}
        {--api-key= : Provider API key; stored encrypted, omit to keep the existing key}
        {--model= : Override the model id}
        {--protocol= : Protocol (openai, anthropic, gemini)}
        {--default : Set this provider as the tenant default}
        {--disable : Disable this provider}
        {--json : Output the masked configuration as JSON}';

    protected $description = 'Configure a tenant LLM provider (API key is encrypted at rest and never printed)';

    public function handle(LlmConfigService $config): int
    {
        $tenant = $this->resolveTenantOption();

        if ($tenant === null) {
            return $this->failOutput('LLM_CONFIG_INVALID', 'Tenant not found; pass --tenant=<id|tenant_code>.');
        }

        $providerId = $this->stringOption('provider');

        if ($providerId === null) {
            return $this->failOutput('LLM_CONFIG_INVALID', 'Provider id is required; pass --provider=<id>.');
        }

        $entry = [];

        foreach (['protocol', 'base_url', 'model'] as $field) {
            $value = $this->stringOption($field === 'base_url' ? 'base-url' : $field);

            if ($value !== null) {
                $entry[$field] = $value;
            }
        }

        $apiKey = $this->stringOption('api-key');

        if ($apiKey !== null) {
            $entry['api_key'] = $apiKey;
        }

        $disable = (bool) $this->option('disable');
        $entry['enabled'] = ! $disable;

        $tenantId = (int) $tenant->id;
        $input = ['providers' => [$providerId => $entry]];

        try {
            if ($this->option('default')) {
                $input['default_provider'] = $providerId;
            } elseif ($disable) {
                $current = $config->getConfig($tenantId);

                if ($current['default_provider'] === $providerId) {
                    $input['default_provider'] = null;
                }
            }

            $result = $config->saveConfig($tenantId, $input);
        } catch (LlmException $exception) {
            return $this->failOutput($exception->errorCode, $exception->getMessage());
        } catch (Throwable) {
            return $this->failOutput('LLM_CONFIG_INVALID', 'Unexpected error while saving LLM configuration.');
        }

        if ($this->option('json')) {
            $this->output->writeln($this->encode($result), OutputInterface::OUTPUT_RAW);
        } else {
            $this->outputHuman((string) $tenant->tenant_code, $result);
        }

        return self::SUCCESS;
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function outputHuman(string $tenantCode, array $result): void
    {
        $this->info(OutputFormatter::escape("LLM config updated for tenant [{$tenantCode}]."));
        $default = $result['default_provider'] ?? null;
        $this->line('Default provider: '.(is_string($default) && $default !== '' ? $default : '(none)'));

        $providers = is_array($result['providers'] ?? null) ? $result['providers'] : [];

        foreach ($providers as $id => $provider) {
            if (! is_array($provider)) {
                continue;
            }

            $this->line(OutputFormatter::escape(sprintf(
                '- %s [%s] model=%s base_url=%s enabled=%s api_key=%s',
                (string) $id,
                (string) ($provider['protocol'] ?? ''),
                (string) ($provider['model'] ?? ''),
                (string) ($provider['base_url'] ?? ''),
                ! empty($provider['enabled']) ? 'yes' : 'no',
                is_string($provider['api_key_masked'] ?? null) ? $provider['api_key_masked'] : '(none)',
            )));
        }
    }

    private function failOutput(string $errorCode, string $message): int
    {
        if ($this->option('json')) {
            $this->output->writeln($this->encode([
                'ok' => false,
                'error_code' => $errorCode,
                'message' => $message,
            ]), OutputInterface::OUTPUT_RAW);
        } else {
            $this->error(OutputFormatter::escape("LLM configuration failed [{$errorCode}]: {$message}"));
        }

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
