<?php

namespace App\Domain\Agent;

use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmManager;

/**
 * Thin wrapper around LlmManager::chat() that retries transient provider
 * failures (timeouts, connection errors, 5xx/invalid responses) with
 * exponential backoff and returns normalized usage.
 */
final class AgentModelClient
{
    private const RETRYABLE_CODES = [
        'LLM_PROVIDER_UNREACHABLE',
        'LLM_PROVIDER_ERROR',
        'LLM_INVALID_RESPONSE',
        'LLM_TIMEOUT',
    ];

    public function __construct(
        private readonly LlmManager $llm,
        private readonly AgentSleeper $sleeper,
        private readonly AgentPromptBuilder $prompt,
    ) {}

    /**
     * @param  list<array{role: string, content: string}>  $messages
     * @param  array<string, mixed>  $options
     * @return array{ok: true, content: string, model: string, provider: string, usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int}}
     *                                                                                                                                                        |array{ok: false, error_code: string, error_message: string}
     */
    public function chat(int $tenantId, array $messages, array $options): array
    {
        $retry = max(0, min(5, (int) config('agent.retry', 2)));
        $backoffMs = max(0, (int) config('agent.retry_backoff_ms', 100));
        $lastCode = 'LLM_PROVIDER_ERROR';
        $lastMessage = 'LLM request failed.';

        for ($attempt = 0; $attempt <= $retry; $attempt++) {
            try {
                $response = $this->llm->chat($tenantId, $messages, $options);

                return [
                    'ok' => true,
                    'content' => $response->content,
                    'model' => $response->model,
                    'provider' => $response->provider,
                    'usage' => $response->usage,
                ];
            } catch (LlmException $exception) {
                $lastCode = $exception->errorCode;
                $lastMessage = $this->prompt->sanitizeError($exception->getMessage());

                if (! $this->isRetryable($exception) || $attempt >= $retry) {
                    break;
                }

                $this->sleeper->sleepMicroseconds($backoffMs * (2 ** $attempt) * 1000);
            } catch (\Throwable $exception) {
                $lastCode = 'LLM_PROVIDER_ERROR';
                $lastMessage = $this->prompt->sanitizeError($exception->getMessage());

                if ($attempt >= $retry) {
                    break;
                }

                $this->sleeper->sleepMicroseconds($backoffMs * (2 ** $attempt) * 1000);
            }
        }

        return [
            'ok' => false,
            'error_code' => $this->safeCode($lastCode),
            'error_message' => $lastMessage,
        ];
    }

    private function isRetryable(LlmException $exception): bool
    {
        if ($exception->httpStatus >= 500) {
            return true;
        }

        return in_array($exception->errorCode, self::RETRYABLE_CODES, true);
    }

    private function safeCode(string $code): string
    {
        return preg_match('/^[A-Z][A-Z0-9_]{1,63}$/', $code) === 1 ? $code : 'LLM_ERROR';
    }
}
