<?php

namespace App\Domain\Llm\Client;

use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmResponse;

/**
 * Google Gemini generateContent client: POST
 * {base_url}/v1beta/models/{model}:generateContent with the key sent in the
 * x-goog-api-key header (never in the query string).
 *
 * @phpstan-import-type ResolvedProvider from \App\Domain\Llm\LlmConfigService
 */
final class GeminiClient extends AbstractLlmClient
{
    public function chat(array $provider, array $messages, array $options): LlmResponse
    {
        $apiKey = $provider['api_key'];
        $headers = ['Content-Type' => 'application/json'];

        if ($apiKey !== '') {
            $headers['x-goog-api-key'] = $apiKey;
        }

        $systemParts = [];
        $contents = [];

        foreach ($messages as $message) {
            if ($message['role'] === 'system') {
                $systemParts[] = $message['content'];

                continue;
            }

            $contents[] = [
                'role' => $message['role'] === 'assistant' ? 'model' : 'user',
                'parts' => [['text' => $message['content']]],
            ];
        }

        if ($contents === []) {
            throw new LlmException(
                'LLM_INVALID_REQUEST',
                'Gemini requires at least one user or assistant message.',
                422,
                ['messages' => ['At least one user or assistant message is required.']],
            );
        }

        $requestedModel = $this->requestedModel($provider, $options);
        $body = ['contents' => $contents];

        if ($systemParts !== []) {
            $body['systemInstruction'] = ['parts' => [['text' => implode("\n\n", $systemParts)]]];
        }

        $generationConfig = ['maxOutputTokens' => $this->maxTokens($provider, $options)];
        $temperature = $this->temperature($options);

        if ($temperature !== null) {
            $generationConfig['temperature'] = $temperature;
        }

        $body['generationConfig'] = $generationConfig;

        $json = $this->request(
            $this->generateUrl($provider['base_url'], $requestedModel),
            $headers,
            $body,
            $this->timeoutSeconds($provider, $options),
            $apiKey,
            $provider['provider_id'],
        );

        $candidates = $json['candidates'] ?? null;

        if (! is_array($candidates) || ! is_array($candidates[0] ?? null)) {
            $this->invalidResponse($provider['provider_id'], 'missing candidates');
        }

        $contentNode = $candidates[0]['content'] ?? null;
        $parts = is_array($contentNode) ? ($contentNode['parts'] ?? null) : null;

        if (! is_array($parts)) {
            $this->invalidResponse($provider['provider_id'], 'missing content parts');
        }

        $texts = [];

        foreach ($parts as $part) {
            if (is_array($part) && is_string($part['text'] ?? null)) {
                $texts[] = $part['text'];
            }
        }

        $content = implode('', $texts);

        if (trim($content) === '') {
            $this->invalidResponse($provider['provider_id'], 'missing text content');
        }

        $usageRaw = is_array($json['usageMetadata'] ?? null) ? $json['usageMetadata'] : [];
        $usage = $this->normalizeUsage(
            $usageRaw['promptTokenCount'] ?? null,
            $usageRaw['candidatesTokenCount'] ?? null,
            $usageRaw['totalTokenCount'] ?? null,
        );

        $model = is_string($json['modelVersion'] ?? null) && $json['modelVersion'] !== ''
            ? $json['modelVersion']
            : $requestedModel;

        return new LlmResponse(
            provider: $provider['provider_id'],
            protocol: $provider['protocol'],
            model: $model,
            content: $content,
            usage: $usage,
        );
    }

    private function generateUrl(string $baseUrl, string $model): string
    {
        $base = rtrim($baseUrl, '/');
        $encoded = rawurlencode($model);

        if (str_ends_with($base, ':generateContent')) {
            return $base;
        }

        if (str_ends_with($base, '/v1beta') || str_ends_with($base, '/v1')) {
            return $base.'/models/'.$encoded.':generateContent';
        }

        return $base.'/v1beta/models/'.$encoded.':generateContent';
    }
}
