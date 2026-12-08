'use strict';
const CACHE_NAME = 'bubu-data-static-v4';
const STATIC_PATHS = [
    '/assets/brand/icons/sprite.svg',
    '/assets/brand/logos/brand-mark-color.svg',
    '/assets/brand/favicon/favicon.svg',
    '/assets/brand/favicon/apple-touch-icon.png',
    '/assets/brand/favicon/android-chrome-192.png',
    '/assets/brand/favicon/android-chrome-512.png',
    '/manifest.json',
];
self.addEventListener('install', (event) => {
    event.waitUntil(
        caches
            .open(CACHE_NAME)
            .then((cache) => cache.addAll(STATIC_PATHS))
            .then(() => self.skipWaiting()),
    );
});
self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) =>
                Promise.all(
                    keys
                        .filter((key) => key.startsWith('bubu-data-') && key !== CACHE_NAME)
                        .map((key) => caches.delete(key)),
                ),
            )
            .then(() => self.clients.claim()),
    );
});
self.addEventListener('fetch', (event) => {
    const request = event.request,
        url = new URL(request.url);
    // Only explicitly listed public assets enter Cache Storage; all application requests use the network.
    if (
        request.method !== 'GET' ||
        url.origin !== self.location.origin ||
        !STATIC_PATHS.includes(url.pathname + url.search)
    )
        return;
    event.respondWith(
        caches.open(CACHE_NAME).then(async (cache) => {
            const cached = await cache.match(request);
            if (cached) return cached;
            const response = await fetch(request);
            if (response.ok && response.type === 'basic')
                await cache.put(request, response.clone());
            return response;
        }),
    );
});
