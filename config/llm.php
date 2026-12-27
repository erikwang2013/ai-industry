<?php

return [

    /*
    |--------------------------------------------------------------------------
    | LLM request defaults
    |--------------------------------------------------------------------------
    |
    | Per-tenant provider credentials live in B14 config (llm.providers and
    | llm.default_provider). These values bound every request unless the
    | caller overrides timeout_seconds or max_tokens through explicit options.
    |
    */

    'timeout_seconds' => max(1, min(120, (int) env('LLM_TIMEOUT_SECONDS', 30))),

    'max_tokens' => max(1, min(32768, (int) env('LLM_MAX_TOKENS', 1024))),

    /*
    |--------------------------------------------------------------------------
    | Custom endpoint network safety
    |--------------------------------------------------------------------------
    |
    | Base URLs are validated to avoid server-side requests to loopback,
    | private, link-local and cloud metadata addresses. Local catalog
    | providers (e.g. Ollama) are allowed to use loopback endpoints by default;
    | set LLM_ALLOW_PRIVATE_NETWORKS=true to explicitly allow private/custom
    | intranet endpoints.
    |
    */

    'allow_private_networks' => (bool) env('LLM_ALLOW_PRIVATE_NETWORKS', false),

    /*
    |--------------------------------------------------------------------------
    | Environment fallback
    |--------------------------------------------------------------------------
    |
    | Optional process-level provider used only when a tenant has no stored
    | llm.default_provider (and no explicit provider is requested). Leave
    | LLM_PROVIDER empty to disable the fallback.
    |
    */

    'fallback' => [
        'provider' => env('LLM_PROVIDER') ?: null,
        'protocol' => (string) (env('LLM_PROTOCOL') ?: 'openai'),
        'base_url' => env('LLM_BASE_URL') ?: null,
        'api_key' => env('LLM_API_KEY') ?: null,
        'model' => env('LLM_MODEL') ?: null,
    ],

];
