<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Sensitive keys redacted from B12 before_json / after_json
    |--------------------------------------------------------------------------
    |
    | Keys are matched case- and separator-insensitively as fragments of the
    | field name (phone / mobile / email are fully redacted, not masked, so
    | audit rows never carry personal data). A matching key's whole value is
    | replaced with "redacted_value", including nested arrays.
    |
    */

    'redact_keys' => [
        'password',
        'password_hash',
        'secret',
        'token',
        'access_key',
        'secret_key',
        'api_key',
        'private_key',
        'authorization',
        'cookie',
        'card_no',
        'id_card',
        'phone',
        'mobile',
        'email',
    ],

    'redacted_value' => '[REDACTED]',

];
