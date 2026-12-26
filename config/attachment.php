<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Attachment Malware Scanner
    |--------------------------------------------------------------------------
    |
    | driver: signature (built-in EICAR/executable/embedded-PHP detector),
    | clamav (clamd INSTREAM TCP scan) or noop (development only). The service
    | fails closed on scanner errors and records a denied audit entry.
    |
    */

    'scanner' => [
        'driver' => env('ATTACHMENT_SCANNER_DRIVER', 'signature'),

        'clamav' => [
            'host' => env('CLAMAV_HOST', '127.0.0.1'),
            'port' => (int) env('CLAMAV_PORT', 3310),
            'timeout_seconds' => (float) env('CLAMAV_TIMEOUT_SECONDS', 5.0),
        ],
    ],

];
