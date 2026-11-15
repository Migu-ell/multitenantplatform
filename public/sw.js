const CACHE_VERSION = 'v4';
const CACHE_PREFIX = 'magjp-pos-';
const STATIC_CACHE = `${CACHE_PREFIX}static-${CACHE_VERSION}`;
const SHELL_CACHE = `${CACHE_PREFIX}shell-${CACHE_VERSION}`;
const GENERIC_SHELL = [
    '/offline.html',
    '/build/offline-pos.html',
    '/manifest.webmanifest',
    '/icons/magjp.svg',
];

async function primeOfflineShell() {
    const shell = await caches.open(SHELL_CACHE);
    await shell.addAll(GENERIC_SHELL);
    const response = await shell.match('/build/offline-pos.html');
    const html = await response.text();
    const assets = [...html.matchAll(/(?:src|href)="(\/build\/assets\/[^"<>]+)"/g)]
        .map((match) => match[1]);
    await (await caches.open(STATIC_CACHE)).addAll([...new Set(assets)]);
}

function isSameOrigin(url) {
    return url.origin === self.location.origin;
}

function isStaticAsset(url) {
    return url.pathname.startsWith('/build/assets/');
}

function isGenericShellAsset(url) {
    return GENERIC_SHELL.includes(url.pathname);
}

function isSensitiveRequest(url) {
    return url.pathname === '/auth/page-session'
        || url.pathname.startsWith('/sales/offline-')
        || url.pathname === '/logout'
        || url.pathname === '/login'
        || url.pathname.startsWith('/forgot-password')
        || url.pathname.startsWith('/reset-password')
        || url.pathname.startsWith('/profile');
}

async function cacheFirst(request, cacheName) {
    const cache = await caches.open(cacheName);
    const cached = await cache.match(request);

    if (cached) {
        return cached;
    }

    const response = await fetch(request);
    if (response.ok && response.type === 'basic') {
        await cache.put(request, response.clone());
    }

    return response;
}

self.addEventListener('install', (event) => {
    event.waitUntil(
        primeOfflineShell()
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const names = await caches.keys();
        await Promise.all(
            names
                .filter((name) => name.startsWith(CACHE_PREFIX))
                .filter((name) => ![STATIC_CACHE, SHELL_CACHE].includes(name))
                .map((name) => caches.delete(name)),
        );
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', (event) => {
    const { request } = event;
    const url = new URL(request.url);

    if (request.method !== 'GET' || !isSameOrigin(url) || isSensitiveRequest(url)) {
        return;
    }

    if (request.mode === 'navigate') {
        event.respondWith((async () => {
            try {
                return await fetch(request);
            } catch {
                if (url.pathname === '/sales/create' || url.pathname === '/build/offline-pos.html') {
                    const shell = await caches.match('/build/offline-pos.html');
                    if (shell) {
                        return shell;
                    }
                }
                return (await caches.match('/offline.html'))
                    ?? new Response('CESSNET is offline. Reconnect and try again.', {
                        status: 503,
                        headers: { 'Content-Type': 'text/plain; charset=utf-8' },
                    });
            }
        })());
        return;
    }

    if (isStaticAsset(url)) {
        event.respondWith(cacheFirst(request, STATIC_CACHE));
        return;
    }

    if (isGenericShellAsset(url)) {
        event.respondWith(cacheFirst(request, SHELL_CACHE));
    }
});

self.addEventListener('message', (event) => {
    if (event.data?.type === 'PRIME_STATIC_ASSETS') {
        const assets = Array.isArray(event.data.assets)
            ? event.data.assets
                .map((value) => new URL(value, self.location.origin))
                .filter((url) => isSameOrigin(url) && isStaticAsset(url))
                .map((url) => url.href)
            : [];

        event.waitUntil(Promise.all([
            primeOfflineShell(),
            caches.open(STATIC_CACHE).then((cache) => cache.addAll(assets)),
        ]));
    }

    if (event.data?.type === 'PURGE_PWA_CACHES') {
        event.waitUntil(
            caches.keys().then((names) => Promise.all(
                names
                    .filter((name) => name.startsWith(CACHE_PREFIX))
                    .map((name) => caches.delete(name)),
            )),
        );
    }
});
