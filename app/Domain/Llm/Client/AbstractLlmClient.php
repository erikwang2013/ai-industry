<?php

namespace App\Domain\Llm\Client;

use App\Domain\Llm\LlmException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use JsonException;

/**
 * Shared HTTP transport for LLM protocol clients: timeout handling, error
 * normalization and API key redaction. Always goes through the Laravel HTTP
 * client facade so tests can stub responses with Http::fake().
 *
 * @phpstan-import-type ResolvedProvider from \App\Domain\Llm\LlmConfigService
 */
abstract class AbstractLlmClient implements LlmClientInterface
{
    /**
     * @param  ResolvedProvider  $provider
     * @param  array<string, mixed>  $options
     */
    protected function requestedModel(array $provider, array $options): string
    {
        $model = $options['model'] ?? null;

        return is_string($model) && trim($model) !== '' ? trim($model) : $provider['model'];
    }

    /**
     * @param  ResolvedProvider  $provider
     * @param  array<string, mixed>  $options
     */
    protected function timeoutSeconds(array $provider, array $options): int
    {
        $timeout = $options['timeout_seconds'] ?? null;

        return is_int($timeout) && $timeout > 0 ? $timeout : $provider['timeout_seconds'];
    }

    /**
     * @param  ResolvedProvider  $provider
     * @param  array<string, mixed>  $options
     */
    protected function maxTokens(array $provider, array $options): int
    {
        $maxTokens = $options['max_tokens'] ?? null;

        return is_int($maxTokens) && $maxTokens > 0 ? $maxTokens : $provider['max_tokens'];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function temperature(array $options): ?float
    {
        $temperature = $options['temperature'] ?? null;

        return is_int($temperature) || is_float($temperature) ? (float) $temperature : null;
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $body
     * @return array<mixed>
     */
    protected function request(
        string $url,
        array $headers,
        array $body,
        int $timeout,
        string $apiKey,
        string $providerId,
    ): array {
        try {
            $response = Http::withHeaders($headers)
                ->timeout($timeout)
                ->acceptJson()
                ->withOptions(['allow_redirects' => false])
                ->post($url, $body);
        } catch (ConnectionException $exception) {
            $message = $this->redact($exception->getMessage(), $apiKey);

            throw new LlmException(
                'LLM_PROVIDER_UNREACHABLE',
                "LLM provider [{$providerId}] is unreachable: ".mb_substr($message, 0, 300),
                502,
            );
        }

        if (! $response->successful()) {
            $this->failFromResponse($response, $apiKey, $providerId);
        }

        try {
            $decoded = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new LlmException(
                'LLM_INVALID_RESPONSE',
                "LLM provider [{$providerId}] returned a non-JSON response.",
                502,
            );
        }

        if (! is_array($decoded)) {
            throw new LlmException(
                'LLM_INVALID_RESPONSE',
                "LLM provider [{$providerId}] returned an unexpected response shape.",
                502,
            );
        }

        return $decoded;
    }

    protected function invalidResponse(string $providerId, string $detail): never
    {
        throw new LlmException(
            'LLM_INVALID_RESPONSE',
            "LLM provider [{$providerId}] returned an invalid response: {$detail}.",
            502,
        );
    }

    /**
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int}
     */
    protected function normalizeUsage(mixed $prompt, mixed $completion, mixed $total = null): array
    {
        $promptTokens = is_numeric($prompt) ? (int) $prompt : 0;
        $completionTokens = is_numeric($completion) ? (int) $completion : 0;
        $totalTokens = is_numeric($total) ? (int) $total : $promptTokens + $completionTokens;

        return [
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $totalTokens,
        ];
    }

    protected function redact(string $text, string $apiKey): string
    {
        if ($apiKey !== '') {
            $text = str_replace($apiKey, '[REDACTED]', $text);
        }

        return trim($text);
    }

    private function failFromResponse(Response $response, string $apiKey, string $providerId): never
    {
        $status = $response->status();
        $detail = '';

        try {
            $decoded = $response->json();
        } catch (\Throwable) {
            $decoded = null;
        }

        if (is_array($decoded)) {
            $error = $decoded['error'] ?? null;

            if (is_array($error) && is_string($error['message'] ?? null)) {
                $detail = $error['message'];
            } elseif (is_string($error)) {
                $detail = $error;
            } elseif (is_string($decoded['message'] ?? null)) {
                $detail = $decoded['message'];
            }
        }

        if (trim($detail) === '') {
            $detail = $response->body();
        }

        if (trim($detail) === '') {
            $detail = 'Unknown provider error';
        }

        $detail = $this->redact(mb_substr($detail, 0, 300), $apiKey);

        throw new LlmException(
            'LLM_PROVIDER_ERROR',
            "LLM provider [{$providerId}] returned HTTP {$status}: {$detail}",
            502,
        );
    }
}
