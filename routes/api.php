<?php

use Illuminate\Support\Facades\Route;

// Versioned API routing; each version lives in routes/api/<version>.php.
Route::middleware(['throttle:api', 'api-signature', 'api-encrypt'])
    ->prefix('v1')
    ->group(base_path('routes/api/v1.php'));
