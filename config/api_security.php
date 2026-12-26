<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API Request Signing
    |--------------------------------------------------------------------------
    |
    | When enabled, every /api/v1 request must carry a timestamp, nonce and
    | HMAC-SHA256 signature over the raw request body. The secret must be at
    | least 16 characters, otherwise requests fail closed with a 500 error.
    |
    */

    'signature' => [
        'enabled' => (bool) env('API_SIGNATURE_ENABLED', false),
        'secret' => (string) env('API_SIGNATURE_SECRET', ''),
        'timestamp_header' => (string) env('API_SIGNATURE_TIMESTAMP_HEADER', 'X-Timestamp'),
        'nonce_header' => (string) env('API_SIGNATURE_NONCE_HEADER', 'X-Nonce'),
        'signature_header' => (string) env('API_SIGNATURE_SIGNATURE_HEADER', 'X-Signature'),
        'tolerance_seconds' => max(1, (int) env('API_SIGNATURE_TOLERANCE_SECONDS', 300)),
        'nonce_ttl_seconds' => max(1, (int) env('API_SIGNATURE_NONCE_TTL_SECONDS', 600)),
        'nonce_prefix' => 'api:nonce:',
    ],

    /*
    |--------------------------------------------------------------------------
    | API Payload Encryption
    |--------------------------------------------------------------------------
    |
    | When enabled, requests carrying the header with value "1" or "true"
    | (or every API request when "force" is on) send their JSON body encrypted
    | with the configured cipher and receive an encrypted JSON response. The
    | key must resolve to exactly 32 bytes: "base64:"-prefixed base64, 64-char
    | hex, plain base64, or a raw 32-byte string.
    |
    */

    'encryption' => [
        'enabled' => (bool) env('API_PAYLOAD_ENCRYPTION_ENABLED', false),
        'force' => (bool) env('API_PAYLOAD_ENCRYPTION_FORCE', false),
        'key' => (string) env('API_PAYLOAD_KEY', ''),
        'cipher' => (string) env('API_PAYLOAD_CIPHER', 'aes-256-gcm'),
        'header' => (string) env('API_PAYLOAD_ENCRYPTION_HEADER', 'X-Payload-Encrypted'),
    ],

];
