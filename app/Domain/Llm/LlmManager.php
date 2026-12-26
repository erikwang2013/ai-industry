<?php

namespace App\Domain\Llm;

use App\Domain\Feature\FeatureFlagService;
use App\Domain\Llm\Client\AnthropicClient;
use App\Domain\Llm\Client\GeminiClient;
use App\Domain\Llm\Client\LlmClientInterface;
use App\Domain\Llm\Client\OpenAiCompatibleClient;

/**
 * Unified LLM entry point: validates chat input/options, resolves the tenant
 * provider configuration and dispatches to the protocol client.
 */
class LlmManager
{
    private const ROLES = ['system', 'user', 'assistant'];

    private const OPTION_KEYS = ['model', 'temperature', 'max_tokens', 'timeout_seconds', 'system'];

    public function __construct(
        private readonly LlmConfigService $config,
    ) {}

    /**
     * @param  array<mixed>  $messages
     * @param  array<string, mixed>  $options
     */
    public function chat(int $tenantId, array $messages, array $options = [], ?string $providerId = null): LlmResponse
    {
        app(FeatureFlagService::class)->assertEnabled('llm', $tenantId);

        $normalizedMessages = $this->validateMessages($messages);
        $normalizedOptions = $this->validateOptions($options);
        $system = $normalizedOptions['system'] ?? null;
        unset($normalizedOptions['system']);

        if (is_string($system) && $system !== '') {
            array_unshift($normalizedMessages, ['role' => 'system', 'content' => $system]);
        }

        $provider = $this->config->resolveProvider($tenantId, $providerId);

        return $this->clientFor($provider['protocol'])->chat($provider, $normalizedMessages, $normalizedOptions);
    }

    /**
     * Send a minimal prompt to verify the resolved provider end to end.
     *
     * @return array{
     *     ok: bool,
     *     provider: string,
     *     protocol: string,
     *     model: string,
     *     content: string,
     *     usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int},
     *     latency_ms: int
     * }
     */
    public function test(int $tenantId, ?string $providerId = null): array
    {
        $start = hrtime(true);

        $response = $this->chat(
            $tenantId,
            [['role' => 'user', 'content' => 'ping']],
            ['max_tokens' => 16],
            $providerId,
        );

        return [
            'ok' => true,
            'provider' => $response->provider,
            'protocol' => $response->protocol,
            'model' => $response->model,
            'content' => $response->content,
            'usage' => $response->usage,
            'latency_ms' => (int) round((hrtime(true) - $start) / 1_000_000),
        ];
    }

    /**
     * @param  array<mixed>  $messages
     * @return list<array{role: string, content: string}>
     */
    private function validateMessages(array $messages): array
    {
        if ($messages === [] || ! array_is_list($messages)) {
            throw new LlmException(
                'LLM_INVALID_REQUEST',
                'messages must be a non-empty list of messages.',
                422,
                ['messages' => ['messages must be a non-empty list of messages.']],
            );
        }

        $errors = [];
        $normalized = [];

        foreach ($messages as $index => $message) {
            if (! is_array($message)) {
                $errors["messages.{$index}"][] = 'Each message must be an object with role and content.';

                continue;
            }

            $role = $message['role'] ?? null;
            $content = $message['content'] ?? null;
            $valid = true;

            if (! is_string($role) || ! in_array($role, self::ROLES, true)) {
                $errors["messages.{$index}.role"][] = 'Message role must be one of: '.implode(', ', self::ROLES).'.';
                $valid = false;
            }

            if (! is_string($content) || trim($content) === '') {
                $errors["messages.{$index}.content"][] = 'Message content must be a non-empty string.';
                $valid = false;
            }

            if ($valid) {
                $normalized[] = ['role' => $role, 'content' => $content];
            }
        }

        if ($errors !== []) {
            throw new LlmException('LLM_INVALID_REQUEST', 'Invalid chat messages.', 422, $errors);
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function validateOptions(array $options): array
    {
        $errors = [];

        foreach ($options as $key => $value) {
            if (! in_array($key, self::OPTION_KEYS, true)) {
                $errors[$key][] = 'Unknown chat option. Allowed: '.implode(', ', self::OPTION_KEYS).'.';

                continue;
            }

            if ($key === 'model' && (! is_string($value) || trim($value) === '' || strlen($value) > 128)) {
                $errors['model'][] = 'model must be a non-empty string (max 128 chars).';
            } elseif ($key === 'temperature') {
                if (! is_int($value) && ! is_float($value)) {
                    $errors['temperature'][] = 'temperature must be a number between 0 and 2.';
                } elseif (! is_finite((float) $value) || (float) $value < 0 || (float) $value > 2) {
                    $errors['temperature'][] = 'temperature must be a number between 0 and 2.';
                }
            } elseif ($key === 'max_tokens' && (! is_int($value) || $value < 1 || $value > 32768)) {
                $errors['max_tokens'][] = 'max_tokens must be an integer between 1 and 32768.';
            } elseif ($key === 'timeout_seconds' && (! is_int($value) || $value < 1 || $value > 120)) {
                $errors['timeout_seconds'][] = 'timeout_seconds must be an integer between 1 and 120.';
            } elseif ($key === 'system' && (! is_string($value) || strlen($value) > 65536)) {
                $errors['system'][] = 'system must be a string (max 65536 chars).';
            }
        }

        if ($errors !== []) {
            throw new LlmException('LLM_INVALID_REQUEST', 'Invalid chat options.', 422, $errors);
        }

        return $options;
    }

    private function clientFor(string $protocol): LlmClientInterface
    {
        return match ($protocol) {
            ProviderCatalog::PROTOCOL_OPENAI => new OpenAiCompatibleClient,
            ProviderCatalog::PROTOCOL_ANTHROPIC => new AnthropicClient,
            ProviderCatalog::PROTOCOL_GEMINI => new GeminiClient,
            default => throw new LlmException('LLM_CONFIG_INVALID', "Unsupported LLM protocol [{$protocol}].", 500),
        };
    }
}
