<?php

namespace App\Domain\Llm\Client;

use App\Domain\Llm\LlmResponse;

/**
 * @phpstan-import-type ResolvedProvider from \App\Domain\Llm\LlmConfigService
 */
interface LlmClientInterface
{
    /**
     * @param  ResolvedProvider  $provider
     * @param  list<array{role: string, content: string}>  $messages
     * @param  array<string, mixed>  $options
     */
    public function chat(array $provider, array $messages, array $options): LlmResponse;
}
