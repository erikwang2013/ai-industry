<?php

namespace App\Domain\Llm\Client;

use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmResponse;

/**
 * Anthropic Messages API client: POST {base_url}/v1/messages with the
 * anthropic-version header, system messages lifted into the top-level
 * "system" field and a mandatory max_tokens value.
 *
 * @phpstan-import-type ResolvedProvider from \App\Domain\Llm\LlmConfigService
 */
final class AnthropicClient extends AbstractLlmClient
{
    private const API_VERSION = '2023-06-01';

    public function chat(array $provider, array $messages, array $options): LlmResponse
    {
        $apiKey = $provider['api_key'];
        $headers = [
            'anthropic-version' => self::API_VERSION,
            'content-type' => 'application/json',
        ];

        if ($apiKey !== '') {
            $headers['x-api-key'] = $apiKey;
        }

        $systemParts = [];
        $conversation = [];

        foreach ($messages as $message) {
            if ($message['role'] === 'system') {
                $systemParts[] = $message['content'];

                continue;
            }

            $conversation[] = ['role' => $message['role'], 'content' => $message['content']];
        }

        if ($conversation === []) {
            throw new LlmException(
                'LLM_INVALID_REQUEST',
                'Anthropic requires at least one user or assistant message.',
                422,
                ['messages' => ['At least one user or assistant message is required.']],
            );
        }

        $requestedModel = $this->requestedModel($provider, $options);
        $body = [
            'model' => $requestedModel,
            'max_tokens' => $this->maxTokens($provider, $options),
            'messages' => $conversation,
        ];

        if ($systemParts !== []) {
            $body['system'] = implode("\n\n", $systemParts);
        }

        $temperature = $this->temperature($options);

        if ($temperature !== null) {
            $body['temperature'] = $temperature;
        }

        $json = $this->request(
            $this->messagesUrl($provider['base_url']),
            $headers,
            $body,
            $this->timeoutSeconds($provider, $options),
            $apiKey,
            $provider['provider_id'],
        );

        $blocks = $json['content'] ?? null;

        if (! is_array($blocks) || $blocks === []) {
            $this->invalidResponse($provider['provider_id'], 'missing content blocks');
        }

        $texts = [];

        foreach ($blocks as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $texts[] = $block['text'];
            }
        }

        $content = implode('', $texts);

        if (trim($content) === '') {
            $this->invalidResponse($provider['provider_id'], 'missing text content');
        }

        $usageRaw = is_array($json['usage'] ?? null) ? $json['usage'] : [];
        $usage = $this->normalizeUsage($usageRaw['input_tokens'] ?? null, $usageRaw['output_tokens'] ?? null);
        $model = is_string($json['model'] ?? null) && $json['model'] !== '' ? $json['model'] : $requestedModel;

        return new LlmResponse(
            provider: $provider['provider_id'],
            protocol: $provider['protocol'],
            model: $model,
            content: $content,
            usage: $usage,
        );
    }

    private function messagesUrl(string $baseUrl): string
    {
        $base = rtrim($baseUrl, '/');

        if (str_ends_with($base, '/messages')) {
            return $base;
        }

        if (str_ends_with($base, '/v1')) {
            return $base.'/messages';
        }

        return $base.'/v1/messages';
    }
}
