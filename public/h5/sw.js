/**
 * H5/PWA service worker.
 *
 * Caches only the static app shell under /h5/ (navigation HTML, hashed assets,
 * manifest/icons). /api/ requests and non-GET requests are never intercepted or
 * cached, so business data and credentials never live in the Cache Storage.
 */
const CACHE_NAME = 'h5-shell-v1';
const SHELL_URL = '/h5/';
const PRECACHE_URLS = [
    '/h5/',
    '/h5/manifest.webmanifest',
    '/h5/icons/icon-192.png',
    '/h5/icons/icon-512.png',
];

self.addEventListener('install', (event) => {
    event.waitUntil((async () => {
        const cache = await caches.open(CACHE_NAME);
        await Promise.allSettled(
            PRECACHE_URLS.map((url) => cache.add(new Request(url, { cache: 'reload' }))),
        );
        await self.skipWaiting();
    })());
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const keys = await caches.keys();
        await Promise.all(
            keys.filter((key) => key.startsWith('h5-') && key !== CACHE_NAME).map((key) => caches.delete(key)),
        );
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;

    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;
    if (!url.pathname.startsWith('/h5/')) return;
    if (url.pathname === '/h5/sw.js') return;

    if (request.mode === 'navigate') {
        event.respondWith((async () => {
            try {
                const response = await fetch(request);
                if (response && response.ok) {
                    const cache = await caches.open(CACHE_NAME);
                    await cache.put(SHELL_URL, response.clone());
                }
                return response;
            } catch {
                const cache = await caches.open(CACHE_NAME);
                const cached = (await cache.match(SHELL_URL)) || (await cache.match('/h5/index.html'));
                if (cached) return cached;
                return new Response('当前处于离线状态，且尚未缓存离线页面。请联网后重试。', {
                    status: 503,
                    headers: { 'Content-Type': 'text/plain; charset=utf-8' },
                });
            }
        })());
        return;
    }

    if (url.pathname.startsWith('/h5/assets/')) {
        event.respondWith((async () => {
            const cache = await caches.open(CACHE_NAME);
            const cached = await cache.match(request);
            if (cached) return cached;
            try {
                const response = await fetch(request);
                if (response && response.ok) {
                    await cache.put(request, response.clone());
                }
                return response;
            } catch {
                return new Response('', { status: 504 });
            }
        })());
        return;
    }

    event.respondWith((async () => {
        const cache = await caches.open(CACHE_NAME);
        const cached = await cache.match(request);
        const network = fetch(request)
            .then(async (response) => {
                if (response && response.ok) await cache.put(request, response.clone());
                return response;
            })
            .catch(() => null);
        return cached || (await network) || new Response('', { status: 504 });
    })());
});
