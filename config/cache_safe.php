<?php

return [

    /*
    |--------------------------------------------------------------------------
    | SafeCache Configuration
    |--------------------------------------------------------------------------
    |
    | Cache Aside helper with guards against cache stampede (per-key mutex +
    | double-check rebuild), penetration (short negative cache for null
    | results) and avalanche (TTL jitter + optional stale fallback). Works with
    | any Laravel cache store; stores implementing LockProvider (array, file,
    | database, redis) get the rebuild mutex. All TTL values are in seconds.
    |
    */

    // Cache store name; null uses the default cache store.
    'store' => env('CACHE_SAFE_STORE'),

    // Key prefix for cached entries and stale copies.
    'prefix' => (string) env('CACHE_SAFE_PREFIX', 'safe_cache:'),

    // TTL of a normal cached value before jitter (must be >= 1).
    'default_ttl' => (int) env('CACHE_SAFE_DEFAULT_TTL', 300),

    // Random 0..jitter seconds added to every normal write TTL to spread expirations.
    'jitter' => (int) env('CACHE_SAFE_JITTER', 60),

    // TTL of the wrapped null marker (anti-penetration); 0 disables negative caching.
    'negative_ttl' => (int) env('CACHE_SAFE_NEGATIVE_TTL', 30),

    // Extra lifetime of the stale copy used as fallback when a rebuild lock wait times out; 0 disables stale fallback.
    'stale_ttl' => (int) env('CACHE_SAFE_STALE_TTL', 300),

    // Lifetime of the per-key rebuild mutex lock (must be >= 1).
    'lock_seconds' => (int) env('CACHE_SAFE_LOCK_SECONDS', 10),

    // Maximum seconds to wait for the rebuild mutex before falling back (stale / fail_open / exception).
    'lock_wait_seconds' => (int) env('CACHE_SAFE_LOCK_WAIT_SECONDS', 3),

    // Prefix for mutex lock names; the lock name is lock_prefix . key.
    'lock_prefix' => (string) env('CACHE_SAFE_LOCK_PREFIX', 'safe_cache:lock:'),

];
