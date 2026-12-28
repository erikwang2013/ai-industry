<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing (CORS)
|--------------------------------------------------------------------------
|
| Needed when the H5/PWA client or a browser integration calls the API from a
| different origin (H5_API_BASE_URL set to an absolute URL). Set
| CORS_ALLOWED_ORIGINS to a comma-separated list of exact origins, e.g.
| "https://app.example.com,https://admin.example.com". Empty means no
| cross-origin browser access is allowed (same-origin requests still work).
|
*/

$origins = array_values(array_filter(array_map(
    static fn (string $origin): string => trim($origin),
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', '')),
), static fn (string $origin): bool => $origin !== ''));

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => $origins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
