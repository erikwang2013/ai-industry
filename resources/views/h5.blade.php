@php
    $manifestPath = public_path('h5/.vite/manifest.json');
    $manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : null;

    $entryKey = null;
    if (is_array($manifest)) {
        foreach ($manifest as $key => $chunk) {
            if (is_array($chunk) && ! empty($chunk['isEntry'])) {
                $entryKey = (string) $key;
                break;
            }
        }
    }

    $h5Scripts = [];
    $h5Styles = [];
    if (is_array($manifest) && $entryKey !== null) {
        $seen = [];
        $collect = function (string $key) use (&$collect, &$seen, &$h5Scripts, &$h5Styles, $manifest): void {
            if (isset($seen[$key]) || ! isset($manifest[$key]) || ! is_array($manifest[$key])) {
                return;
            }
            $seen[$key] = true;
            $chunk = $manifest[$key];
            foreach ($chunk['imports'] ?? [] as $import) {
                if (is_string($import)) {
                    $collect($import);
                }
            }
            foreach ($chunk['css'] ?? [] as $css) {
                if (is_string($css) && ! in_array($css, $h5Styles, true)) {
                    $h5Styles[] = $css;
                }
            }
            if (! empty($chunk['file']) && is_string($chunk['file'])) {
                $h5Scripts[] = $chunk['file'];
            }
        };
        $collect($entryKey);
    }
@endphp
<!DOCTYPE html>
<html lang="zh-CN">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="theme-color" content="#2563eb">
        <meta name="description" content="{{ __('AI Industry mobile workbench: on-site scanning, dynamic forms, approvals and notifications') }}">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">
        <meta name="apple-mobile-web-app-title" content="{{ __('AI Industry') }}">
        <meta name="format-detection" content="telephone=no">
        <title>{{ __('AI Industry · Mobile Workbench') }}</title>
        <link rel="manifest" href="/h5/manifest.webmanifest">
        <link rel="icon" type="image/svg+xml" href="/h5/icons/icon.svg">
        <link rel="apple-touch-icon" href="/h5/icons/icon-192.png">
        @foreach ($h5Styles as $style)
            <link rel="stylesheet" href="/h5/{{ ltrim($style, '/') }}">
        @endforeach
        <script>
            window.__H5_CONFIG__ = {
                apiBaseUrl: @json(config('app.h5_api_base_url', '/api/v1')),
                version: @json(config('app.version', '1.0.0') ?? '1.0.0'),
                submitStyle: 'flat'
            };
        </script>
        <style>
            .h5-boot { min-height: 100vh; min-height: 100dvh; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 12px; padding: 24px; box-sizing: border-box; background: #f3f5f9; color: #475569; font-family: -apple-system, BlinkMacSystemFont, 'PingFang SC', 'Microsoft YaHei', sans-serif; text-align: center; font-size: 14px; line-height: 1.6; }
            .h5-boot__logo { width: 56px; height: 56px; border-radius: 16px; background: linear-gradient(135deg, #2563eb, #3b82f6); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 26px; font-weight: 700; }
            .h5-boot__spinner { width: 22px; height: 22px; border: 2px solid #cbd5e1; border-top-color: #2563eb; border-radius: 50%; animation: h5-spin .8s linear infinite; }
            .h5-boot p { margin: 0; }
            @keyframes h5-spin { to { transform: rotate(360deg); } }
            @media (prefers-reduced-motion: reduce) { .h5-boot__spinner { animation: none; } }
        </style>
    </head>
    <body>
        <div id="app">
            @if ($entryKey !== null)
                <div class="h5-boot" role="status">
                    <div class="h5-boot__logo" aria-hidden="true">{{ __('AI') }}</div>
                    <div class="h5-boot__spinner" aria-hidden="true"></div>
                    <p>{{ __('Loading mobile workbench…') }}</p>
                </div>
            @else
                <div class="h5-boot" role="alert">
                    <div class="h5-boot__logo" aria-hidden="true">{{ __('AI') }}</div>
                    <p>{{ __('H5 frontend assets are not built yet. Run this in the project root:') }} <code>npm run build:h5</code> {{ __(' then refresh the page.') }}</p>
                </div>
            @endif
        </div>
        <noscript>{{ __('Please enable JavaScript to use the mobile workbench.') }}</noscript>

        @if ($entryKey !== null)
            @foreach ($h5Scripts as $script)
                <script type="module" src="/h5/{{ ltrim($script, '/') }}"></script>
            @endforeach
        @endif
    </body>
</html>
