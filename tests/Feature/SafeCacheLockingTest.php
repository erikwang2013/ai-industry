<?php

namespace Tests\Feature;

use App\Domain\Cache\CacheLockTimeoutException;
use App\Domain\Cache\SafeCache;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Repository as RepositoryContract;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\TestCase;

class SafeCacheLockingTest extends TestCase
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

    public function test_contended_lock_fail_open_calls_loader_without_writing_cache(): void
    {
        $cache = $this->safeCache();
        $store = $this->arrayStore();
        $calls = 0;
        $loader = function () use (&$calls): string {
            $calls++;

            return 'fresh';
        };
        $options = ['ttl' => 60, 'stale_ttl' => 60, 'lock_wait_seconds' => 0, 'fail_open' => true];

        $held = $store->lock('safe_cache:lock:hot', 10);
        $this->assertTrue($held->get());

        try {
            $this->assertSame('fresh', $cache->remember('hot', $loader, $options));
            $this->assertSame(1, $calls);
            $this->assertNull($store->get('safe_cache:hot'));
            $this->assertNull($store->get('safe_cache:hot:stale'));
        } finally {
            $held->release();
        }

        $this->assertSame('fresh', $cache->remember('hot', $loader, $options));
        $this->assertSame(2, $calls);
        $this->assertNotNull($store->get('safe_cache:hot'));
        $this->assertNotNull($store->get('safe_cache:hot:stale'));

        $nullCalls = 0;
        $nullLoader = function () use (&$nullCalls): ?string {
            $nullCalls++;

            return null;
        };
        $heldNull = $store->lock('safe_cache:lock:hot-null', 10);
        $this->assertTrue($heldNull->get());

        try {
            $this->assertNull($cache->remember('hot-null', $nullLoader, $options + ['negative_ttl' => 60]));
            $this->assertSame(1, $nullCalls);
            $this->assertNull($store->get('safe_cache:hot-null'));
        } finally {
            $heldNull->release();
        }
    }

    public function test_contended_lock_fail_closed_throws_cache_lock_timeout_exception(): void
    {
        $cache = $this->safeCache();
        $store = $this->arrayStore();
        $calls = 0;
        $held = $store->lock('safe_cache:lock:closed', 10);
        $this->assertTrue($held->get());

        try {
            $cache->remember('closed', function () use (&$calls): string {
                $calls++;

                return 'value';
            }, ['fail_open' => false]);
            $this->fail('Expected CacheLockTimeoutException');
        } catch (CacheLockTimeoutException $exception) {
            $this->assertStringContainsString('closed', $exception->getMessage());
        } finally {
            $held->release();
        }

        $this->assertSame(0, $calls);
        $this->assertNull($store->get('safe_cache:closed'));
    }

    public function test_contended_lock_returns_stale_copy_when_configured(): void
    {
        $cache = $this->safeCache();
        $store = $this->arrayStore();
        $calls = 0;
        $loader = function () use (&$calls): string {
            $calls++;

            return 'v'.$calls;
        };
        $options = ['ttl' => 60, 'stale_ttl' => 120, 'lock_wait_seconds' => 0];

        $this->assertSame('v1', $cache->remember('hot-stale', $loader, $options));
        $this->assertTrue($store->forget('safe_cache:hot-stale'));

        $held = $store->lock('safe_cache:lock:hot-stale', 10);
        $this->assertTrue($held->get());

        try {
            $this->assertSame('v1', $cache->remember('hot-stale', $loader, $options));
            $this->assertSame(1, $calls);
        } finally {
            $held->release();
        }

        $this->assertSame('v2', $cache->remember('hot-stale', $loader, $options));
        $this->assertSame(2, $calls);
        $this->assertSame('v2', $store->get('safe_cache:hot-stale')['value']);
        $this->assertSame('v2', $store->get('safe_cache:hot-stale:stale')['value']);
    }

    public function test_stale_fallback_disabled_when_stale_ttl_option_is_zero(): void
    {
        config(['cache_safe.stale_ttl' => 60]);

        $cache = $this->safeCache();
        $store = $this->arrayStore();
        $calls = 0;
        $loader = function () use (&$calls): string {
            $calls++;

            return 'v'.$calls;
        };

        $this->assertSame('v1', $cache->remember('stale-off', $loader, ['ttl' => 60]));
        $this->assertTrue($store->forget('safe_cache:stale-off'));

        $held = $store->lock('safe_cache:lock:stale-off', 10);
        $this->assertTrue($held->get());

        try {
            $this->assertSame('v2', $cache->remember('stale-off', $loader, ['ttl' => 60, 'stale_ttl' => 0]));
            $this->assertSame(2, $calls);
        } finally {
            $held->release();
        }
    }

    public function test_double_check_inside_lock_returns_value_written_while_waiting(): void
    {
        $arrayStore = $this->arrayStore();
        $arrayStore->put('safe_cache:raced', ['__safe_cache' => 1, 'negative' => false, 'value' => 'already-rebuilt'], 60);

        // First get simulates the initial miss; the read inside the lock sees the rebuilt value.
        $repository = new class($arrayStore) extends CacheRepository
        {
            public int $gets = 0;

            /**
             * @param  \UnitEnum|array<int|string, mixed>|string  $key
             * @param  mixed  $default
             */
            public function get($key, $default = null): mixed
            {
                $this->gets++;

                if ($this->gets === 1) {
                    return null;
                }

                return parent::get($key, $default);
            }
        };
        $factory = new class($repository) implements Factory
        {
            public function __construct(private readonly RepositoryContract $repository) {}

            public function store($name = null): RepositoryContract
            {
                return $this->repository;
            }
        };
        $cache = new SafeCache($factory);
        $calls = 0;
        $value = $cache->remember('raced', function () use (&$calls): string {
            $calls++;

            return 'loaded';
        }, ['lock_wait_seconds' => 0]);

        $this->assertSame('already-rebuilt', $value);
        $this->assertSame(0, $calls);
        $this->assertSame(2, $repository->gets);

        $probe = $arrayStore->lock('safe_cache:lock:raced', 10);
        $this->assertTrue($probe->get());
        $probe->release();
    }

    public function test_loader_exception_releases_lock_and_writes_nothing(): void
    {
        $cache = $this->safeCache();
        $store = $this->arrayStore();
        $calls = 0;

        try {
            $cache->remember('boom', function () use (&$calls): string {
                $calls++;

                throw new RuntimeException('db down');
            }, ['ttl' => 60, 'stale_ttl' => 60, 'negative_ttl' => 30]);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException $exception) {
            $this->assertSame('db down', $exception->getMessage());
        }

        $this->assertSame(1, $calls);
        $this->assertNull($store->get('safe_cache:boom'));
        $this->assertNull($store->get('safe_cache:boom:stale'));

        $probe = $store->lock('safe_cache:lock:boom', 10);
        $this->assertTrue($probe->get());
        $probe->release();

        $this->assertSame('ok', $cache->remember('boom', fn (): string => 'ok', ['ttl' => 60]));
    }

    public function test_store_without_lock_provider_degrades_to_direct_load_and_store(): void
    {
        $plainStore = new class($this->arrayStore()) implements Store
        {
            public function __construct(private readonly ArrayStore $inner) {}

            public function get($key)
            {
                return $this->inner->get($key);
            }

            /**
             * @param  array<int, string>  $keys
             * @return array<string, mixed>
             */
            public function many(array $keys)
            {
                return $this->inner->many($keys);
            }

            public function put($key, $value, $seconds)
            {
                return $this->inner->put($key, $value, $seconds);
            }

            /**
             * @param  array<string, mixed>  $values
             */
            public function putMany(array $values, $seconds)
            {
                return $this->inner->putMany($values, $seconds);
            }

            /**
             * @return int
             */
            public function increment($key, $value = 1)
            {
                return $this->inner->increment($key, $value);
            }

            /**
             * @return int
             */
            public function decrement($key, $value = 1)
            {
                return $this->inner->decrement($key, $value);
            }

            public function forever($key, $value)
            {
                return $this->inner->forever($key, $value);
            }

            public function touch($key, $seconds)
            {
                return $this->inner->touch($key, $seconds);
            }

            public function forget($key)
            {
                return $this->inner->forget($key);
            }

            public function flush()
            {
                return $this->inner->flush();
            }

            public function getPrefix()
            {
                return $this->inner->getPrefix();
            }
        };
        $repository = new CacheRepository($plainStore);
        $factory = new class($repository) implements Factory
        {
            public function __construct(private readonly RepositoryContract $repository) {}

            public function store($name = null): RepositoryContract
            {
                return $this->repository;
            }
        };
        $cache = new SafeCache($factory);
        $calls = 0;
        $loader = function () use (&$calls): string {
            $calls++;

            return 'v'.$calls;
        };

        // The held ArrayStore lock is ignored because the wrapped store exposes no lock support.
        $held = $this->arrayStore()->lock('safe_cache:lock:plain', 10);
        $this->assertTrue($held->get());

        try {
            $this->assertSame('v1', $cache->remember('plain', $loader, ['ttl' => 60, 'stale_ttl' => 60]));
            $this->assertSame('v1', $cache->remember('plain', $loader, ['ttl' => 60, 'stale_ttl' => 60]));
            $this->assertSame(1, $calls);
        } finally {
            $held->release();
        }

        $this->assertNotNull($this->arrayStore()->get('safe_cache:plain'));
        $this->assertNotNull($this->arrayStore()->get('safe_cache:plain:stale'));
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
}
