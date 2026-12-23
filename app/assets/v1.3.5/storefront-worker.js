const scope = new URL('./', self.location.href);
const base = new URL('../app/', scope);
const cachePrefix = 'yasb-storefront:' + scope.pathname + ':';
const cacheName = cachePrefix + graph.revision;
const publicUrls = new Set(Object.values(graph.files).map(file => new URL(file.url, base).href));
const storePages = new Set(['storefront.php', 'seller.php'].map(file => new URL(file, base).pathname));
const offlinePage = new URL(graph.files['storefront-offline.html'].url, base).href;

self.addEventListener('install', event => {
    event.waitUntil((async () => {
        // Keep the active graph available if a deploy is incomplete or a file no longer matches.
        const files = await Promise.all(Object.values(graph.files).map(async file => {
            const url = new URL(file.url, base).href;
            // A same-origin access gate can require a session even for these public bytes.
            const response = await fetch(url, {
                cache: 'reload', credentials: 'same-origin', redirect: 'error', integrity: file.integrity,
            });
            if (!response.ok) throw new Error('Public asset unavailable');
            return [url, response];
        }));
        const cache = await caches.open(cacheName);
        try {
            for (const [url, response] of files) await cache.put(url, response);
        } catch (error) {
            await caches.delete(cacheName);
            throw error;
        }
    })());
});

self.addEventListener('activate', event => {
    event.waitUntil((async () => {
        const names = await caches.keys();
        await Promise.all(names.filter(name => name.startsWith(cachePrefix) && name !== cacheName)
            .map(name => caches.delete(name)));
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', event => {
    const request = event.request;
    const url = new URL(request.url);
    if (request.method !== 'GET' || url.origin !== base.origin) return;
    if (request.mode === 'navigate' && (storePages.has(url.pathname) || (scope.pathname !== base.pathname && url.pathname.startsWith(scope.pathname)))) {
        event.respondWith(fetch(request, { cache: 'no-store' }).catch(async () => {
            const fallback = await (await caches.open(cacheName)).match(offlinePage);
            return fallback ? new Response(fallback.body, { status: 503, headers: {
                'Content-Type': 'text/html; charset=utf-8',
                'Cache-Control': 'no-store',
                'Referrer-Policy': 'no-referrer',
                'Content-Security-Policy': "default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'",
            } }) : Response.error();
        }));
    } else if (request.mode !== 'navigate' && publicUrls.has(url.href)) {
        event.respondWith((async () => (await (await caches.open(cacheName)).match(url.href)) || fetch(request))());
    }
});
