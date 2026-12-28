<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Defines the named rate limiters used by the API routes.
 *
 * Throttle middleware runs before auth:sanctum, so the "api" limiter resolves
 * the actor through the sanctum guard directly; anonymous requests fall back
 * to their source IP.
 */
class RateLimitServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request): Limit {
            $identifier = Auth::guard('sanctum')->user()?->getAuthIdentifier();
            $actor = is_int($identifier) || is_string($identifier)
                ? 'user:'.$identifier
                : 'ip:'.($request->ip() ?? '');
            $route = $request->route()?->getName()
                ?? strtoupper($request->method()).':'.$request->path();

            return Limit::perMinute(max(1, (int) config('rate_limit.api.per_minute', 120)))
                ->by('api:'.$actor.':'.$route);
        });

        RateLimiter::for('login', function (Request $request): Limit {
            $username = $request->input('username');
            $tenant = $request->input('tenant_code');

            $key = 'login:'.($request->ip() ?? '')
                .':'.(is_string($username) ? strtolower($username) : '')
                .':'.(is_string($tenant) ? $tenant : '');

            return Limit::perMinute(max(1, (int) config('rate_limit.login.per_minute', 10)))
                ->by($key);
        });

        $loginIp = static function (Request $request): Limit {
            return Limit::perMinute(max(1, (int) config('rate_limit.login_ip.per_minute', 30)))
                ->by('login-ip:'.($request->ip() ?? ''));
        };

        // Route middleware uses throttle:login-ip while the config/limiter name is login_ip.
        RateLimiter::for('login_ip', $loginIp);
        RateLimiter::for('login-ip', $loginIp);

        RateLimiter::for('mfa', function (Request $request): Limit {
            $identifier = Auth::guard('sanctum')->user()?->getAuthIdentifier();
            $actor = is_int($identifier) || is_string($identifier)
                ? 'user:'.$identifier
                : 'ip:'.($request->ip() ?? '');

            return Limit::perMinute(max(1, (int) config('rate_limit.mfa.per_minute', 10)))
                ->by('mfa:'.$actor);
        });
    }
}
