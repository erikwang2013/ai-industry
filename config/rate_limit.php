<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API Rate Limits
    |--------------------------------------------------------------------------
    |
    | Per-minute request budgets enforced by the named throttle limiters
    | registered in RateLimitServiceProvider: "api" buckets every API route
    | per actor and route, while "login" and "login_ip" guard the login
    | endpoint per credentials pair and per source IP respectively.
    |
    */

    'api' => [
        'per_minute' => max(1, (int) env('RATE_LIMIT_API_PER_MINUTE', 120)),
    ],

    'login' => [
        'per_minute' => max(1, (int) env('RATE_LIMIT_LOGIN_PER_MINUTE', 10)),
    ],

    'login_ip' => [
        'per_minute' => max(1, (int) env('RATE_LIMIT_LOGIN_IP_PER_MINUTE', 30)),
    ],

    'mfa' => [
        'per_minute' => max(1, (int) env('RATE_LIMIT_MFA_PER_MINUTE', 10)),
    ],

];
