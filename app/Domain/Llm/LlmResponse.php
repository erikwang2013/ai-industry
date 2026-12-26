<?php

namespace App\Domain\Llm;

/**
 * Normalized chat completion across LLM protocols.
 */
final class LlmResponse
{
    /**
     * @param  array{prompt_tokens: int, completion_tokens: int, total_tokens: int}  $usage
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $protocol,
        public readonly string $model,
        public readonly string $content,
        public readonly array $usage,
    ) {}

    /**
     * @return array{
     *     provider: string,
     *     protocol: string,
     *     model: string,
     *     content: string,
     *     usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int}
     * }
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'protocol' => $this->protocol,
            'model' => $this->model,
            'content' => $this->content,
            'usage' => $this->usage,
        ];
    }
}
