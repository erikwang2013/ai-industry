<?php

use App\Http\Controllers\Api\Definitions;

/*
|--------------------------------------------------------------------------
| API documentation (erikwang2013/apidoc-php)
|--------------------------------------------------------------------------
| Documentation endpoints are served under /apidoc. Production must either
| enable APIDOC_AUTH_ENABLE with a strong APIDOC_PASSWORD and
| APIDOC_SECRET_KEY over HTTPS, or block /apidoc at the gateway.
*/

return [
    'title' => 'AI Industry API',
    'desc' => 'HTTP API documentation for AI Industry.',
    'apps' => [
        [
            'title' => 'API v1',
            'path' => 'app/Http/Controllers/Api/V1',
            'key' => 'v1',
        ],
    ],
    'definitions' => Definitions::class,
    'auto_url' => [
        'letter_rule' => 'lcfirst',
        'prefix' => '',
        'filter_keys' => ['App', 'Http', 'Controllers'],
    ],
    'auto_register_routes' => false,
    'cache' => [
        'enable' => false,
    ],
    'auth' => [
        'enable' => (bool) env('APIDOC_AUTH_ENABLE', false),
        'password' => (string) env('APIDOC_PASSWORD', ''),
        'secret_key' => (string) env('APIDOC_SECRET_KEY', ''),
        'expire' => 24 * 60 * 60,
        'login_rate_limit' => 20,
        'require_https' => (bool) env('APIDOC_REQUIRE_HTTPS', true),
        'trust_proxy' => (bool) env('APIDOC_TRUST_PROXY', false),
    ],
    'params' => [],
    'responses' => [
        'success' => [
            ['name' => 'code', 'desc' => 'Business code (0 = success)', 'type' => 'int', 'require' => 1],
            ['name' => 'message', 'desc' => 'Business message', 'type' => 'string', 'require' => 1],
            ['name' => 'data', 'desc' => 'Business data', 'main' => true, 'type' => 'object', 'require' => 1],
            ['name' => 'request_id', 'desc' => 'Request trace ID', 'type' => 'string', 'require' => 0],
        ],
        'error' => [
            ['name' => 'code', 'desc' => 'Business error code', 'type' => 'string', 'require' => 1],
            ['name' => 'message', 'desc' => 'Business error message', 'type' => 'string', 'require' => 1],
            ['name' => 'errors', 'desc' => 'Validation errors keyed by field', 'type' => 'object', 'require' => 0],
            ['name' => 'request_id', 'desc' => 'Request trace ID', 'type' => 'string', 'require' => 0],
        ],
    ],
    'responses_status' => [
        ['name' => '200', 'desc' => 'Success'],
        ['name' => '401', 'desc' => 'Unauthenticated', 'contentType' => ''],
    ],
    'route_prefix' => '/apidoc',
    'default_author' => '',
    'default_method' => 'GET',
    'allowCrossDomain' => false,
    'cors_origins' => [],
    'ignored_methods' => [],
    'database' => [],
    'docs' => [],
    'generator' => [],
    'ui_generator' => [],
    'code_template' => [],
    'share' => [
        'enable' => false,
        'actions' => [],
    ],
];
