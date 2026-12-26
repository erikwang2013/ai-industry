<?php

namespace Tests\Feature;

use App\Domain\Cache\SafeCache;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SafeCacheTest extends TestCase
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

    public function test_config_file_exposes_documented_defaults(): void
    {
        $config = require config_path('cache_safe.php');

        $this->assertNull($config['store']);
        $this->assertSame('safe_cache:', $config['prefix']);
        $this->assertSame(300, $config['default_ttl']);
        $this->assertSame(60, $config['jitter']);
        $this->assertSame(30, $config['negative_ttl']);
        $this->assertSame(300, $config['stale_ttl']);
        $this->assertSame(10, $config['lock_seconds']);
        $this->assertSame(3, $config['lock_wait_seconds']);
        $this->assertSame('safe_cache:lock:', $config['lock_prefix']);
    }

    public function test_remember_caches_value_and_hits_without_calling_loader(): void
    {
        $cache = $this->safeCache();
        $calls = 0;
        $loader = function () use (&$calls): array {
            $calls++;

            return ['id' => 1];
        };

        $this->assertSame(['id' => 1], $cache->remember('order:1', $loader, ['ttl' => 60]));
        $this->assertSame(['id' => 1], $cache->remember('order:1', $loader, ['ttl' => 60]));
        $this->assertSame(1, $calls);
        $this->assertSame(
            ['__safe_cache' => 1, 'negative' => false, 'value' => ['id' => 1]],
            $this->arrayStore()->get('safe_cache:order:1')
        );
    }

    public function test_remember_preserves_falsy_values(): void
    {
        $cache = $this->safeCache();

        foreach ([false, 0, 0.0, '', [], ['x' => null]] as $index => $value) {
            $calls = 0;
            $loader = function () use (&$calls, $value): mixed {
                $calls++;

                return $value;
            };

            $this->assertSame($value, $cache->remember('falsy:'.$index, $loader, ['ttl' => 60]));
            $this->assertSame($value, $cache->remember('falsy:'.$index, $loader, ['ttl' => 60]));
            $this->assertSame(1, $calls);
        }
    }

    public function test_remember_reloads_after_ttl_expires(): void
    {
        $cache = $this->safeCache();
        $calls = 0;
        $loader = function () use (&$calls): int {
            $calls++;

            return $calls;
        };

        $this->assertSame(1, $cache->remember('ttl', $loader, ['ttl' => 10]));
        $this->travel(9)->seconds();
        $this->assertSame(1, $cache->remember('ttl', $loader, ['ttl' => 10]));
        $this->travel(2)->seconds();
        $this->assertSame(2, $cache->remember('ttl', $loader, ['ttl' => 10]));
        $this->assertSame(2, $calls);
    }

    public function test_negative_cache_prevents_penetration_until_ttl_expires(): void
    {
        $cache = $this->safeCache();
        $calls = 0;
        $loader = function () use (&$calls): ?string {
            $calls++;

            return $calls === 1 ? null : 'value';
        };
        $options = ['ttl' => 60, 'negative_ttl' => 30];

        $this->assertNull($cache->remember('user:404', $loader, $options));
        $this->assertNull($cache->remember('user:404', $loader, $options));
        $this->assertSame(1, $calls);
        $this->assertSame(
            ['__safe_cache' => 1, 'negative' => true, 'value' => null],
            $this->arrayStore()->get('safe_cache:user:404')
        );

        $this->travel(29)->seconds();
        $this->assertNull($cache->remember('user:404', $loader, $options));
        $this->assertSame(1, $calls);

        $this->travel(2)->seconds();
        $this->assertSame('value', $cache->remember('user:404', $loader, $options));
        $this->assertSame(2, $calls);
        $this->assertSame('value', $this->arrayStore()->get('safe_cache:user:404')['value']);
    }

    public function test_negative_cache_disabled_when_negative_ttl_zero(): void
    {
        $cache = $this->safeCache();
        $calls = 0;
        $loader = function () use (&$calls): ?string {
            $calls++;

            return null;
        };

        $this->assertNull($cache->remember('no-negative', $loader, ['negative_ttl' => 0]));
        $this->assertNull($cache->remember('no-negative', $loader, ['negative_ttl' => 0]));
        $this->assertSame(2, $calls);
        $this->assertNull($this->arrayStore()->get('safe_cache:no-negative'));
    }

    public function test_forget_clears_negative_cache_and_missing_keys_return_false(): void
    {
        $cache = $this->safeCache();
        $calls = 0;
        $loader = function () use (&$calls): ?string {
            $calls++;

            return null;
        };

        $this->assertNull($cache->remember('neg-forget', $loader, ['negative_ttl' => 60]));
        $this->assertNull($cache->remember('neg-forget', $loader, ['negative_ttl' => 60]));
        $this->assertSame(1, $calls);

        $this->assertTrue($cache->forget('neg-forget'));
        $this->assertNull($this->arrayStore()->get('safe_cache:neg-forget'));
        $this->assertFalse($cache->forget('neg-forget'));

        $this->assertNull($cache->remember('neg-forget', $loader, ['negative_ttl' => 60]));
        $this->assertSame(2, $calls);
    }

    public function test_negative_write_clears_old_positive_stale_copy(): void
    {
        $cache = $this->safeCache();
        $loaderValue = 'positive';
        $loader = function () use (&$loaderValue) {
            return $loaderValue;
        };
        $options = ['ttl' => 10, 'stale_ttl' => 100, 'negative_ttl' => 30];

        $this->assertSame('positive', $cache->remember('stale-then-null', $loader, $options));
        $this->assertNotNull($this->arrayStore()->get('safe_cache:stale-then-null:stale'));

        $this->travel(11)->seconds();
        $loaderValue = null;
        $this->assertNull($cache->remember('stale-then-null', $loader, $options));

        $this->assertNull($this->arrayStore()->get('safe_cache:stale-then-null:stale'));
        $negative = $this->arrayStore()->get('safe_cache:stale-then-null');
        $this->assertIsArray($negative);
        $this->assertTrue($negative['negative']);
    }

    public function test_jitter_extends_ttl_by_injected_random_offset(): void
    {
        $cache = $this->safeCache(fn (int $max): int => 10);
        $calls = 0;
        $loader = function () use (&$calls): string {
            $calls++;

            return 'v'.$calls;
        };
        $options = ['ttl' => 100, 'jitter' => 10];

        $this->assertSame('v1', $cache->remember('jittered', $loader, $options));
        $this->travel(109)->seconds();
        $this->assertSame('v1', $cache->remember('jittered', $loader, $options));
        $this->assertSame(1, $calls);

        $this->travel(2)->seconds();
        $this->assertSame('v2', $cache->remember('jittered', $loader, $options));
        $this->assertSame(2, $calls);
    }

    public function test_jitter_zero_uses_exact_ttl_and_skips_randomizer(): void
    {
        $randomCalls = 0;
        $cache = $this->safeCache(function (int $max) use (&$randomCalls): int {
            $randomCalls++;

            return 0;
        });
        $calls = 0;
        $loader = function () use (&$calls): string {
            $calls++;

            return 'v'.$calls;
        };

        $options = ['ttl' => 100, 'jitter' => 0];
        $this->assertSame('v1', $cache->remember('exact-ttl', $loader, $options));
        $this->assertSame(0, $randomCalls);
        $this->travel(99)->seconds();
        $this->assertSame('v1', $cache->remember('exact-ttl', $loader, $options));
        $this->travel(2)->seconds();
        $this->assertSame('v2', $cache->remember('exact-ttl', $loader, $options));
        $this->assertSame(0, $randomCalls);
        $this->assertSame(2, $calls);

        $this->assertSame('v3', $cache->remember('zero-offset', $loader, ['ttl' => 100, 'jitter' => 10]));
        $this->assertSame(1, $randomCalls);
        $this->travel(99)->seconds();
        $this->assertSame('v3', $cache->remember('zero-offset', $loader, ['ttl' => 100, 'jitter' => 10]));
        $this->travel(2)->seconds();
        $this->assertSame('v4', $cache->remember('zero-offset', $loader, ['ttl' => 100, 'jitter' => 10]));
        $this->assertSame(2, $randomCalls);
        $this->assertSame(4, $calls);
    }

    public function test_jitter_is_drawn_per_write_with_configured_max(): void
    {
        $maxValues = [];
        $offsets = [5, 0, 0, 0];
        $cache = $this->safeCache(function (int $max) use (&$maxValues, &$offsets): int {
            $maxValues[] = $max;

            return (int) (array_shift($offsets) ?? 0);
        });
        $callsA = 0;
        $callsB = 0;
        $loaderA = function () use (&$callsA): string {
            $callsA++;

            return 'a'.$callsA;
        };
        $loaderB = function () use (&$callsB): string {
            $callsB++;

            return 'b'.$callsB;
        };

        $this->assertSame('a1', $cache->remember('key-a', $loaderA, ['ttl' => 10, 'jitter' => 10]));
        $this->assertSame('b1', $cache->remember('key-b', $loaderB, ['ttl' => 10, 'jitter' => 7]));
        $this->assertSame([10, 7], $maxValues);

        $this->travel(14)->seconds();
        $this->assertSame('a1', $cache->remember('key-a', $loaderA, ['ttl' => 10, 'jitter' => 10]));
        $this->assertSame('b2', $cache->remember('key-b', $loaderB, ['ttl' => 10, 'jitter' => 7]));
        $this->assertSame([10, 7, 7], $maxValues);

        $this->travel(2)->seconds();
        $this->assertSame('a2', $cache->remember('key-a', $loaderA, ['ttl' => 10, 'jitter' => 10]));
        $this->assertSame([10, 7, 7, 10], $maxValues);
        $this->assertSame(2, $callsA);
        $this->assertSame(2, $callsB);
    }

    public function test_stale_copy_is_written_but_not_used_for_normal_hits(): void
    {
        $cache = $this->safeCache();
        $store = $this->arrayStore();
        $calls = 0;
        $loader = function () use (&$calls): string {
            $calls++;

            return 'v'.$calls;
        };
        $options = ['ttl' => 10, 'stale_ttl' => 100];

        $this->assertSame('v1', $cache->remember('stale-key', $loader, $options));
        $main = $store->get('safe_cache:stale-key');
        $stale = $store->get('safe_cache:stale-key:stale');
        $this->assertSame(['__safe_cache' => 1, 'negative' => false, 'value' => 'v1'], $main);
        $this->assertSame($main, $stale);

        $this->travel(11)->seconds();
        $this->assertSame('v2', $cache->remember('stale-key', $loader, $options));
        $this->assertSame(2, $calls);
        $this->assertSame('v2', $store->get('safe_cache:stale-key:stale')['value']);
    }

    public function test_invalid_wrapper_payload_is_treated_as_miss_and_overwritten(): void
    {
        $cache = $this->safeCache();
        $store = $this->arrayStore();
        $store->put('safe_cache:legacy', ['value' => 'legacy'], 60);

        $this->assertSame('fresh', $cache->remember('legacy', fn (): string => 'fresh', ['ttl' => 60]));
        $this->assertSame(
            ['__safe_cache' => 1, 'negative' => false, 'value' => 'fresh'],
            $store->get('safe_cache:legacy')
        );

        $store->put('safe_cache:scalar', 'raw', 60);
        $this->assertSame('new', $cache->remember('scalar', fn (): string => 'new', ['ttl' => 60]));
        $this->assertSame('new', $store->get('safe_cache:scalar')['value']);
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
