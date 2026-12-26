<?php

namespace App\Domain\Llm\Client;

use App\Domain\Llm\LlmResponse;

/**
 * OpenAI-compatible chat completions client (OpenAI, DeepSeek, Qwen, Zhipu,
 * Moonshot, Doubao, Hunyuan, Qianfan, MiniMax, SiliconFlow, Spark, Baichuan,
 * StepFun, 01.AI, OpenRouter, xAI, Mistral, Ollama and custom endpoints).
 *
 * @phpstan-import-type ResolvedProvider from \App\Domain\Llm\LlmConfigService
 */
final class OpenAiCompatibleClient extends AbstractLlmClient
{
    public function chat(array $provider, array $messages, array $options): LlmResponse
    {
        $apiKey = $provider['api_key'];
        $headers = ['Content-Type' => 'application/json'];

        if ($apiKey !== '') {
            $headers['Authorization'] = 'Bearer '.$apiKey;
        }

        $payloadMessages = [];

        foreach ($messages as $message) {
            $payloadMessages[] = ['role' => $message['role'], 'content' => $message['content']];
        }

        $requestedModel = $this->requestedModel($provider, $options);
        $body = [
            'model' => $requestedModel,
            'messages' => $payloadMessages,
            'stream' => false,
            'max_tokens' => $this->maxTokens($provider, $options),
        ];

        $temperature = $this->temperature($options);

        if ($temperature !== null) {
            $body['temperature'] = $temperature;
        }

        $json = $this->request(
            $this->chatUrl($provider['base_url']),
            $headers,
            $body,
            $this->timeoutSeconds($provider, $options),
            $apiKey,
            $provider['provider_id'],
        );

        $choices = $json['choices'] ?? null;

        if (! is_array($choices) || ! is_array($choices[0] ?? null)) {
            $this->invalidResponse($provider['provider_id'], 'missing choices');
        }

        $message = $choices[0]['message'] ?? null;

        if (! is_array($message)) {
            $this->invalidResponse($provider['provider_id'], 'missing message');
        }

        $content = $this->extractContent($message['content'] ?? null);

        if ($content === null) {
            $this->invalidResponse($provider['provider_id'], 'missing message content');
        }

        if (trim($content) === '') {
            $this->invalidResponse($provider['provider_id'], 'empty message content');
        }

        $usageRaw = is_array($json['usage'] ?? null) ? $json['usage'] : [];
        $usage = $this->normalizeUsage(
            $usageRaw['prompt_tokens'] ?? null,
            $usageRaw['completion_tokens'] ?? null,
            $usageRaw['total_tokens'] ?? null,
        );

        $model = is_string($json['model'] ?? null) && $json['model'] !== '' ? $json['model'] : $requestedModel;

        return new LlmResponse(
            provider: $provider['provider_id'],
            protocol: $provider['protocol'],
            model: $model,
            content: $content,
            usage: $usage,
        );
    }

    private function chatUrl(string $baseUrl): string
    {
        $base = rtrim($baseUrl, '/');

        if (str_ends_with($base, '/chat/completions')) {
            return $base;
        }

        return $base.'/chat/completions';
    }

    private function extractContent(mixed $raw): ?string
    {
        if (is_string($raw)) {
            return $raw;
        }

        if (! is_array($raw)) {
            return null;
        }

        $parts = [];

        foreach ($raw as $part) {
            if (is_array($part) && is_string($part['text'] ?? null)) {
                $parts[] = $part['text'];
            } elseif (is_string($part)) {
                $parts[] = $part;
            }
        }

        return implode('', $parts);
    }
}
