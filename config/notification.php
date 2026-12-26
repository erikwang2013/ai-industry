<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Channel credentials
    |--------------------------------------------------------------------------
    |
    | External channel endpoints and secrets come from the environment. Nothing
    | here is ever written to B12 audit rows or exception messages.
    |
    */

    'channels' => [
        'wecom' => [
            'webhook_url' => env('WECOM_WEBHOOK_URL'),
            'secret' => env('WECOM_WEBHOOK_SECRET'),
            'timeout' => max(1, (int) env('WECOM_TIMEOUT_SECONDS', 5)),
        ],
        'wechat' => [
            'app_id' => env('WECHAT_APP_ID'),
            'app_secret' => env('WECHAT_APP_SECRET'),
            'template_id' => env('WECHAT_TEMPLATE_ID'),
            'api_base' => (string) env('WECHAT_API_BASE', 'https://api.weixin.qq.com'),
            'token_ttl' => max(60, (int) env('WECHAT_TOKEN_TTL', 7000)),
            'timeout' => max(1, (int) env('WECHAT_TIMEOUT_SECONDS', 5)),
        ],
        'sms' => [
            'driver' => (string) env('NOTIFICATION_SMS_DRIVER', 'http'),
            'endpoint' => env('NOTIFICATION_SMS_ENDPOINT'),
            'api_key' => env('NOTIFICATION_SMS_API_KEY'),
            'sign' => env('NOTIFICATION_SMS_SIGN'),
            'timeout' => max(1, (int) env('NOTIFICATION_SMS_TIMEOUT_SECONDS', 5)),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Delivery worker
    |--------------------------------------------------------------------------
    */

    'worker' => [
        'lease_minutes' => max(1, (int) env('NOTIFICATION_LEASE_MINUTES', 5)),
        'max_retries' => min(5, max(1, (int) env('NOTIFICATION_MAX_RETRIES', 5))),
        // attempt 1..5 failures schedule the next try at now + these minutes
        'backoff_minutes' => [1, 5, 15, 60, 240],
        'failure_threshold' => max(1, (int) env('NOTIFICATION_FAILURE_THRESHOLD', 5)),
        'escalation_window_days' => max(1, (int) env('NOTIFICATION_ESCALATION_WINDOW_DAYS', 7)),
        'batch_limit' => 100,
    ],

    'digest_time' => '08:30',

    /*
    |--------------------------------------------------------------------------
    | Per-channel render limits
    |--------------------------------------------------------------------------
    |
    | Titles and bodies are trimmed to these lengths before persisting B9.
    | SMS keeps a 70 character summary and appends the object link after it.
    |
    */

    'template_limits' => [
        'inapp' => ['title' => 255, 'body' => 10000],
        'wecom' => ['title' => 128, 'body' => 2000],
        'wechat' => ['title' => 128, 'body' => 2000],
        'smtp' => ['title' => 255, 'body' => 50000],
        'sms' => ['title' => 70, 'body' => 70],
    ],

];
