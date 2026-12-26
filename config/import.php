<?php

return [

    'max_bytes' => (int) env('IMPORT_MAX_BYTES', 5 * 1024 * 1024),

    'max_rows' => (int) env('IMPORT_MAX_ROWS', 5000),

    'token_ttl_minutes' => (int) env('IMPORT_TOKEN_TTL_MINUTES', 15),

    'preview_rows' => (int) env('IMPORT_PREVIEW_ROWS', 5),

];
