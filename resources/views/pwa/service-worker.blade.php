@php
    $cache = 'papyrus-shell-'.$version.'-'.$build;
@endphp
const CACHE = @json($cache);
const OFFLINE = '/offline.html';
const PRECACHE = [
    OFFLINE,
    '/manifest.webmanifest',
    '/icon-192.png',
    '/icon-256.png',
    '/icon-512.png',
    '/icon-maskable-512.png',
    '/apple-touch-icon.png',
    '/favicon.svg',
];
const PRECACHE_PATHS = new Set(
    PRECACHE.map((url) => new URL(url, self.location.origin).pathname),
);

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE)
            .then((cache) => cache.addAll(PRECACHE))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(
                keys
                    .filter((key) => key.startsWith('papyrus-shell-') && key !== CACHE)
                    .map((key) => caches.delete(key)),
            ))
            .then(() => self.clients.claim()),
    );
});

async function cacheFirst(request) {
    const cached = await caches.match(request);

    if (cached) {
        return cached;
    }

    const response = await fetch(request);

    if (response.ok) {
        const cache = await caches.open(CACHE);
        cache.put(request, response.clone());
    }

    return response;
}

self.addEventListener('fetch', (event) => {
    const request = event.request;

    if (request.method !== 'GET') {
        return;
    }

    if (request.mode === 'navigate') {
        event.respondWith(
            fetch(request).catch(() => caches.match(OFFLINE).then((cached) => cached || new Response(
                'Papyrus is offline.',
                {
                    status: 503,
                    headers: { 'Content-Type': 'text/plain; charset=utf-8' },
                },
            ))),
        );

        return;
    }

    const url = new URL(request.url);

    if (url.origin !== self.location.origin) {
        return;
    }

    if (url.pathname.startsWith('/build/') || PRECACHE_PATHS.has(url.pathname)) {
        event.respondWith(cacheFirst(request));
    }
});
