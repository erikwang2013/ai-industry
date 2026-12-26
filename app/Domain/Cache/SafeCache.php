<?php

namespace App\Domain\Cache;

use Closure;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use InvalidArgumentException;

/**
 * Cache Aside helper for any Laravel cache store, guarding against:
 *
 *  - stampede (击穿): on a miss the rebuild runs under a per-key mutex
 *    (lock_prefix . key) with a double-check inside the lock; waiters that
 *    time out return a stale copy when enabled, otherwise follow fail_open.
 *  - penetration (穿透): a loader result of null is cached as a wrapped
 *    negative entry for negative_ttl seconds (never written to stale).
 *  - avalanche (雪崩): normal writes use ttl + randomInt(jitter) and, when
 *    stale_ttl > 0, also write a stale copy (same wrapper, longer TTL) that is
 *    only read as a lock-timeout fallback.
 *
 * Values are stored as ['__safe_cache' => 1, 'negative' => bool, 'value' => mixed]
 * so a cached null / false / array is distinguishable from a miss; any other
 * payload found under a key is treated as a miss and overwritten. Cache store
 * exceptions are never swallowed.
 *
 * @phpstan-type ResolvedOptions array{
 *     store: string|null,
 *     prefix: string,
 *     ttl: int,
 *     jitter: int,
 *     negative_ttl: int,
 *     stale_ttl: int,
 *     lock_seconds: int,
 *     lock_wait_seconds: int,
 *     lock_prefix: string,
 *     fail_open: bool,
 * }
 */
class SafeCache
{
    private const WRAPPER_VERSION = 1;

    private const STALE_SUFFIX = ':stale';

    /** @var list<string> */
    private const ALLOWED_OPTIONS = [
        'ttl',
        'jitter',
        'negative_ttl',
        'stale_ttl',
        'lock_seconds',
        'lock_wait_seconds',
        'store',
        'fail_open',
    ];

    /** @var Closure(int): int */
    private readonly Closure $randomInt;

    /**
     * @param  (callable(int): int)|null  $randomInt  Returns an int in [0, $max]; injectable for deterministic tests.
     */
    public function __construct(
        private readonly Factory $cache,
        ?callable $randomInt = null,
    ) {
        /** @var Closure(int): int $random */
        $random = $randomInt === null
            ? static fn (int $max): int => random_int(0, $max)
            : Closure::fromCallable($randomInt);

        $this->randomInt = $random;
    }

    /**
     * Return the cached value for $key, invoking $loader on a miss and caching its result.
     *
     * @param  callable(): mixed  $loader
     * @param  array<string, mixed>  $options
     *
     * @phpstan-impure
     */
    public function remember(string $key, callable $loader, array $options = []): mixed
    {
        $this->assertKey($key);
        $resolved = $this->resolveOptions($options);
        $store = $this->cache->store($resolved['store']);
        $mainKey = $resolved['prefix'].$key;
        $staleKey = $mainKey.self::STALE_SUFFIX;

        $entry = $this->readEntry($store, $mainKey);

        if ($entry !== null) {
            return $this->unwrap($entry);
        }

        $lockProvider = $this->lockProvider($store);

        if ($lockProvider === null) {
            // Store without lock support: degrade to plain Cache Aside.
            $value = $loader();
            $this->write($store, $mainKey, $staleKey, $value, $resolved);

            return $value;
        }

        $lock = $lockProvider->lock($resolved['lock_prefix'].$key, $resolved['lock_seconds']);

        try {
            /** @var array{entry: array{negative: bool, value: mixed}|null, value: mixed} $result */
            $result = $lock->block($resolved['lock_wait_seconds'], function () use ($store, $mainKey, $staleKey, $loader, $resolved): array {
                // Double-check inside the lock: another caller may have rebuilt while we waited.
                $entry = $this->readEntry($store, $mainKey);

                if ($entry !== null) {
                    return ['entry' => $entry, 'value' => null];
                }

                $value = $loader();
                // A throwing loader leaves the cache untouched; block() releases the lock in its finally.
                $this->write($store, $mainKey, $staleKey, $value, $resolved);

                return ['entry' => null, 'value' => $value];
            });
        } catch (LockTimeoutException) {
            // The lock holder may have written the value just before we timed out.
            $entry = $this->readEntry($store, $mainKey);

            if ($entry !== null) {
                return $this->unwrap($entry);
            }

            if ($resolved['stale_ttl'] > 0) {
                $stale = $this->readEntry($store, $staleKey);

                if ($stale !== null && ! $stale['negative']) {
                    return $stale['value'];
                }
            }

            if (! $resolved['fail_open']) {
                throw new CacheLockTimeoutException("SafeCache lock wait timed out for key [{$key}].");
            }

            // Fail open: serve the caller without writing, so lock timeouts cannot stampede the backend.
            return $loader();
        }

        if ($result['entry'] !== null) {
            return $this->unwrap($result['entry']);
        }

        return $result['value'];
    }

    /**
     * Remove the main entry (value or negative marker) and the stale copy for $key.
     *
     * @param  array<string, mixed>  $options
     *
     * @phpstan-impure
     */
    public function forget(string $key, array $options = []): bool
    {
        $this->assertKey($key);
        $resolved = $this->resolveOptions($options);
        $store = $this->cache->store($resolved['store']);
        $mainKey = $resolved['prefix'].$key;
        $staleRemoved = $store->forget($mainKey.self::STALE_SUFFIX);
        $mainRemoved = $store->forget($mainKey);

        return $mainRemoved || $staleRemoved;
    }

    private function assertKey(string $key): void
    {
        if (trim($key) === '') {
            throw new InvalidArgumentException('SafeCache key must not be empty or whitespace.');
        }
    }

    /**
     * @param  array<string, mixed>  $options
     * @return ResolvedOptions
     */
    private function resolveOptions(array $options): array
    {
        foreach (array_keys($options) as $name) {
            if (! in_array($name, self::ALLOWED_OPTIONS, true)) {
                throw new InvalidArgumentException("Unknown SafeCache option [{$name}].");
            }
        }

        $store = array_key_exists('store', $options) ? $options['store'] : config('cache_safe.store');

        if ($store !== null && (! is_string($store) || $store === '')) {
            throw new InvalidArgumentException('SafeCache option [store] must be a non-empty string or null.');
        }

        $failOpen = array_key_exists('fail_open', $options) ? $options['fail_open'] : config('cache_safe.fail_open', true);

        if (! is_bool($failOpen)) {
            throw new InvalidArgumentException('SafeCache option [fail_open] must be a boolean.');
        }

        return [
            'store' => $store,
            'prefix' => $this->stringConfig('prefix', 'safe_cache:'),
            'ttl' => $this->intValue($options, 'ttl', config('cache_safe.default_ttl', 300), 1),
            'jitter' => $this->intValue($options, 'jitter', config('cache_safe.jitter', 60), 0),
            'negative_ttl' => $this->intValue($options, 'negative_ttl', config('cache_safe.negative_ttl', 30), 0),
            'stale_ttl' => $this->intValue($options, 'stale_ttl', config('cache_safe.stale_ttl', 300), 0),
            'lock_seconds' => $this->intValue($options, 'lock_seconds', config('cache_safe.lock_seconds', 10), 1),
            'lock_wait_seconds' => $this->intValue($options, 'lock_wait_seconds', config('cache_safe.lock_wait_seconds', 3), 0),
            'lock_prefix' => $this->stringConfig('lock_prefix', 'safe_cache:lock:'),
            'fail_open' => $failOpen,
        ];
    }

    private function stringConfig(string $name, string $default): string
    {
        $value = config('cache_safe.'.$name, $default);

        if (! is_string($value)) {
            throw new InvalidArgumentException("SafeCache config [cache_safe.{$name}] must be a string.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function intValue(array $options, string $name, mixed $configured, int $min): int
    {
        $value = array_key_exists($name, $options) ? $options[$name] : $configured;

        if (! is_int($value) || $value < $min) {
            throw new InvalidArgumentException("SafeCache option [{$name}] must be an integer >= {$min}.");
        }

        return $value;
    }

    private function lockProvider(Repository $store): ?LockProvider
    {
        if ($store instanceof LockProvider) {
            return $store;
        }

        $underlying = $store instanceof CacheRepository ? $store->getStore() : null;

        return $underlying instanceof LockProvider ? $underlying : null;
    }

    /**
     * @return array{negative: bool, value: mixed}|null
     */
    private function readEntry(Repository $store, string $key): ?array
    {
        $raw = $store->get($key);

        if (! is_array($raw) || ($raw['__safe_cache'] ?? null) !== self::WRAPPER_VERSION) {
            // Unwrapped or foreign payload (legacy/external writer): treat as a miss so it is overwritten.
            return null;
        }

        $negative = $raw['negative'] ?? null;

        if (! is_bool($negative) || ! array_key_exists('value', $raw)) {
            return null;
        }

        return ['negative' => $negative, 'value' => $raw['value']];
    }

    /**
     * @param  array{negative: bool, value: mixed}  $entry
     */
    private function unwrap(array $entry): mixed
    {
        return $entry['negative'] ? null : $entry['value'];
    }

    /**
     * @param  ResolvedOptions  $options
     */
    private function write(Repository $store, string $mainKey, string $staleKey, mixed $value, array $options): void
    {
        if ($value === null) {
            if ($options['negative_ttl'] <= 0) {
                return;
            }

            // Negative entries use the exact negative_ttl (no jitter) and never write a stale copy.
            $store->put($mainKey, [
                '__safe_cache' => self::WRAPPER_VERSION,
                'negative' => true,
                'value' => null,
            ], $options['negative_ttl']);

            if ($options['stale_ttl'] > 0) {
                // A confirmed null must not be resurrected from an older positive stale copy.
                $store->forget($staleKey);
            }

            return;
        }

        $offset = $options['jitter'] > 0 ? ($this->randomInt)($options['jitter']) : 0;
        $ttl = $options['ttl'] + $offset;
        $entry = [
            '__safe_cache' => self::WRAPPER_VERSION,
            'negative' => false,
            'value' => $value,
        ];

        $store->put($mainKey, $entry, $ttl);

        if ($options['stale_ttl'] > 0) {
            $store->put($staleKey, $entry, $ttl + $options['stale_ttl']);
        }
    }
}
