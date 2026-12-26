<?php

namespace Tests\Feature;

use App\Domain\Cache\SafeCache;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Tests\TestCase;

class SafeCacheOptionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache_safe.store' => 'array',
            'cache_safe.jitter' => 0,
            'cache_safe.stale_ttl' => 0,
            'cache_safe.lock_wait_seconds' => 0,
        ]);

        $store = $this->arrayStore();
        $store->flush();
        $store->locks = [];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_forget_removes_main_and_stale_entries_and_isolates_keys(): void
    {
        $cache = $this->safeCache();
        $store = $this->arrayStore();
        $calls = 0;
        $loader = function () use (&$calls): string {
            $calls++;

            return 'v'.$calls;
        };
        $options = ['ttl' => 60, 'stale_ttl' => 120];

        $this->assertSame('v1', $cache->remember('forget-me', $loader, $options));
        $this->assertNotNull($store->get('safe_cache:forget-me'));
        $this->assertNotNull($store->get('safe_cache:forget-me:stale'));
        $this->assertSame('other', $cache->remember('keep-me', fn (): string => 'other', $options));

        $this->assertTrue($cache->forget('forget-me', $options));
        $this->assertNull($store->get('safe_cache:forget-me'));
        $this->assertNull($store->get('safe_cache:forget-me:stale'));
        $this->assertFalse($cache->forget('forget-me', $options));
        $this->assertFalse($cache->forget('never-existed'));

        $this->assertSame('other', $cache->remember('keep-me', fn (): string => 'reloaded', $options));
        $this->assertSame('v2', $cache->remember('forget-me', $loader, $options));
        $this->assertSame(2, $calls);
    }

    public function test_prefix_isolation_and_raw_key_layout(): void
    {
        $cache = $this->safeCache();
        $calls = 0;
        $loader = function () use (&$calls): string {
            $calls++;

            return 'v'.$calls;
        };

        $this->assertSame('v1', $cache->remember('item', $loader, ['ttl' => 60]));
        $this->assertNotNull($this->arrayStore()->get('safe_cache:item'));

        config(['cache_safe.prefix' => 'tenant_b:']);

        $this->assertSame('v2', $cache->remember('item', $loader, ['ttl' => 60]));
        $this->assertNotNull($this->arrayStore()->get('tenant_b:item'));
        $this->assertSame(2, $calls);
    }

    public function test_store_option_and_store_config_resolve_through_factory(): void
    {
        config(['cache.stores.array2' => ['driver' => 'array', 'serialize' => false]]);

        $cache = $this->safeCache();
        $calls = 0;
        $loader = function () use (&$calls): string {
            $calls++;

            return 'v'.$calls;
        };

        $this->assertSame('v1', $cache->remember('store-key', $loader, ['ttl' => 60]));
        $this->assertNotNull($this->arrayStore()->get('safe_cache:store-key'));

        $this->assertSame('v2', $cache->remember('store-key', $loader, ['ttl' => 60, 'store' => 'array2']));
        $this->assertNotNull($this->arrayStore('array2')->get('safe_cache:store-key'));
        $this->assertSame(2, $calls);

        config(['cache_safe.store' => 'array2']);
        $this->assertSame('v2', $cache->remember('store-key', $loader, ['ttl' => 60]));
        $this->assertSame(2, $calls);

        config(['cache_safe.store' => 'array']);
        $this->assertTrue($cache->forget('store-key', ['store' => 'array2']));
        $this->assertNull($this->arrayStore('array2')->get('safe_cache:store-key'));
        $this->assertNotNull($this->arrayStore()->get('safe_cache:store-key'));
        $this->assertSame('v1', $cache->remember('store-key', $loader, ['ttl' => 60]));

        config(['cache_safe.store' => 'array2']);
        $this->assertSame('v3', $cache->remember('store-key', $loader, ['ttl' => 60]));
        $this->assertSame(3, $calls);
    }

    public function test_options_override_config_and_config_defaults_are_applied(): void
    {
        $cache = $this->safeCache();
        $calls = 0;
        $loader = function () use (&$calls): string {
            $calls++;

            return 'v'.$calls;
        };

        $this->assertSame('v1', $cache->remember('override-ttl', $loader, ['ttl' => 5]));
        $this->travel(6)->seconds();
        $this->assertSame('v2', $cache->remember('override-ttl', $loader, ['ttl' => 5]));
        $this->assertSame(2, $calls);

        $nullCalls = 0;
        $nullLoader = function () use (&$nullCalls): ?string {
            $nullCalls++;

            return null;
        };
        $this->assertNull($cache->remember('override-neg', $nullLoader, ['negative_ttl' => 0]));
        $this->assertNull($cache->remember('override-neg', $nullLoader, ['negative_ttl' => 0]));
        $this->assertSame(2, $nullCalls);
        $this->assertNull($this->arrayStore()->get('safe_cache:override-neg'));

        $this->assertSame('v3', $cache->remember('override-stale', $loader, ['ttl' => 60, 'stale_ttl' => 120]));
        $this->assertNotNull($this->arrayStore()->get('safe_cache:override-stale:stale'));

        config(['cache_safe.default_ttl' => 5]);
        $this->assertSame('v4', $cache->remember('config-ttl', $loader));
        $this->travel(4)->seconds();
        $this->assertSame('v4', $cache->remember('config-ttl', $loader));
        $this->travel(2)->seconds();
        $this->assertSame('v5', $cache->remember('config-ttl', $loader));

        config(['cache_safe.negative_ttl' => 10]);
        $configNullCalls = 0;
        $configNullLoader = function () use (&$configNullCalls): ?string {
            $configNullCalls++;

            return null;
        };
        $this->assertNull($cache->remember('config-neg', $configNullLoader));
        $this->travel(9)->seconds();
        $this->assertNull($cache->remember('config-neg', $configNullLoader));
        $this->assertSame(1, $configNullCalls);
        $this->travel(2)->seconds();
        $this->assertNull($cache->remember('config-neg', $configNullLoader));
        $this->assertSame(2, $configNullCalls);
    }

    public function test_validation_rejects_invalid_keys_options_and_values(): void
    {
        $cache = $this->safeCache();
        $calls = 0;
        $loader = function () use (&$calls): string {
            $calls++;

            return 'value';
        };

        foreach (['', '   ', "\t\n"] as $key) {
            $this->assertInvalidArgument(fn () => $cache->remember($key, $loader));
            $this->assertInvalidArgument(fn () => $cache->forget($key));
        }

        $invalidOptions = [
            ['unknown' => 1],
            [0 => 'value'],
            ['ttl' => 0],
            ['ttl' => -1],
            ['ttl' => '60'],
            ['ttl' => 1.5],
            ['ttl' => null],
            ['jitter' => -1],
            ['jitter' => '10'],
            ['negative_ttl' => -1],
            ['stale_ttl' => -1],
            ['lock_seconds' => 0],
            ['lock_seconds' => -1],
            ['lock_wait_seconds' => -1],
            ['fail_open' => 1],
            ['fail_open' => 'yes'],
            ['fail_open' => null],
            ['store' => ''],
            ['store' => 123],
            ['store' => ['array']],
        ];

        foreach ($invalidOptions as $options) {
            $this->assertInvalidArgument(fn () => $cache->remember('valid-key', $loader, $options));
            $this->assertInvalidArgument(fn () => $cache->forget('valid-key', $options));
        }

        $this->assertSame(0, $calls);
        $this->assertNull($this->arrayStore()->get('safe_cache:valid-key'));

        config(['cache_safe.prefix' => 123]);
        $this->assertInvalidArgument(fn () => $cache->remember('config-prefix', $loader));
        config(['cache_safe.prefix' => 'safe_cache:', 'cache_safe.jitter' => 'abc']);
        $this->assertInvalidArgument(fn () => $cache->remember('config-jitter', $loader));
        config(['cache_safe.jitter' => 0, 'cache_safe.store' => 123]);
        $this->assertInvalidArgument(fn () => $cache->remember('config-store', $loader));
        $this->assertSame(0, $calls);
    }

    public function test_container_resolves_safe_cache(): void
    {
        $cache = $this->app->make(SafeCache::class);

        $this->assertInstanceOf(SafeCache::class, $cache);
        $this->assertSame('cached', $cache->remember('container', fn (): string => 'cached', ['ttl' => 60]));
        $this->assertSame('cached', $cache->remember('container', fn (): string => 'reloaded', ['ttl' => 60]));
    }

    private function arrayStore(string $name = 'array'): ArrayStore
    {
        $repository = Cache::store($name);
        assert($repository instanceof CacheRepository);
        $store = $repository->getStore();
        assert($store instanceof ArrayStore);

        return $store;
    }

    /**
     * @param  (callable(int): int)|null  $randomInt
     */
    private function safeCache(?callable $randomInt = null): SafeCache
    {
        return new SafeCache($this->app->make(Factory::class), $randomInt);
    }

    private function assertInvalidArgument(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }
}
