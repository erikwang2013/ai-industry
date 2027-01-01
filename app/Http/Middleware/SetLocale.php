<?php

namespace App\Http\Middleware;

use App\Models\SysTenant;
use App\Models\SysUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the request locale for UI/API messages: explicit X-Locale header or
 * locale query/input, then admin session preference, authenticated user
 * preference, tenant locale, Accept-Language, and finally config app.locale
 * (English base; zh_CN translations live in lang/zh_CN.json).
 */
class SetLocale
{
    public const SUPPORTED = ['en', 'zh_CN'];

    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = strtolower(trim($value));

        if ($value === '') {
            return null;
        }

        $primary = preg_split('/[-_,;]/', $value)[0] ?? '';

        return match ($primary) {
            'zh' => 'zh_CN',
            'en' => 'en',
            default => null,
        };
    }

    public function handle(Request $request, Closure $next): Response
    {
        $locale = $this->resolve($request);
        app()->setLocale($locale);

        return $next($request);
    }

    private function resolve(Request $request): string
    {
        $explicit = $request->header('X-Locale') ?? $request->query('locale') ?? $request->input('locale');
        $normalized = self::normalize($explicit);

        if ($normalized !== null) {
            if ($request->hasSession() && ($request->query('locale') !== null || $request->input('locale') !== null)) {
                $request->session()->put('locale', $normalized);
            }

            return $normalized;
        }

        if ($request->hasSession()) {
            $sessionLocale = self::normalize($request->session()->get('locale'));

            if ($sessionLocale !== null) {
                return $sessionLocale;
            }
        }

        $user = Auth::guard('sanctum')->user() ?? Auth::guard('admin')->user();

        if (! $user instanceof SysUser) {
            $user = Auth::user();
        }

        if ($user instanceof SysUser) {
            $userLocale = self::normalize($user->locale ?? null);

            if ($userLocale !== null) {
                return $userLocale;
            }

            $tenantLocale = self::normalize(SysTenant::query()->whereKey($user->tenant_id)->value('locale'));

            if ($tenantLocale !== null) {
                return $tenantLocale;
            }
        }

        $accept = $request->is('api/*') ? $request->header('Accept-Language') : null;

        if (is_string($accept)) {
            foreach (explode(',', $accept) as $part) {
                $candidate = self::normalize(trim(explode(';', $part)[0]));

                if ($candidate !== null) {
                    return $candidate;
                }
            }
        }

        return self::normalize(config('app.locale')) ?? 'en';
    }
}
