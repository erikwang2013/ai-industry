<?php

use Erikwang2013\Encryptable\Support\PreviousKeysParser;

/**
 * Shared plugin-layout main configuration for multiple frameworks: top-level {@code key} / {@code cipher}.
 *
 * - Webman: placed at {@code config/plugin/{vendor}/{package}/app.php}, read via {@code config('plugin.{vendor}.{package}.app.*')}.
 * - Laravel / Lumen / ThinkPHP: same path; merged or injected into {@code encryptable.*} by this package at boot.
 *
 * @see https://webman.workerman.net/doc/en/plugin/create.html
 */
return [
    'key' => env('ENCRYPTION_KEY'),
    'cipher' => env('ENCRYPTION_CIPHER', 'aes-256-gcm'),
    'previous_keys' => PreviousKeysParser::parse(env('ENCRYPTION_PREVIOUS_KEYS')),
];
