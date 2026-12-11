'use strict';

const pages = new Map([
    ['', []], ['index.php', []], ['login.php', ['next']], ['workspace.php', ['area']],
    ['settings.php', ['section']], ['finance.php', ['section']],
    ['reports.php', ['tab', 'period', 'from', 'to', 'kind', 'dimension', 'group_by', 'manual_view']],
]);

function eligible(url, page) {
    const filters = pages.get(page);
    return filters !== undefined && [...url.searchParams.keys()].every(key => filters.includes(key));
}

const fallback = `<!doctype html>
<html lang="fa" dir="rtl">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>پنل مدیریت · آفلاین</title>
<style>
    :root{color-scheme:light dark}
    body{font:1rem/1.8 system-ui,sans-serif;margin:0;padding:1.25rem}
    main{max-inline-size:34rem;margin:10vh auto}
    h1{line-height:1.4;margin-block:0 .5rem}
    a{display:inline-flex;align-items:center;min-block-size:44px;padding-inline:.75rem;color:LinkText}
    a:focus-visible{outline:2px solid currentColor;outline-offset:3px}
</style>
<main data-pwa-fallback>
    <h1>ارتباط با سرور برقرار نشد</h1>
    <p>اتصال اینترنت را بررسی کنید و دوباره وارد پنل مدیریت شوید.</p>
    <a href="./index.php">تلاش مجدد</a>
</main>
</html>`;

self.addEventListener('activate', event => event.waitUntil(self.clients.claim()));

self.addEventListener('fetch', event => {
    const {request} = event;
    if (request.method !== 'GET' || request.mode !== 'navigate' || request.destination !== 'document') return;
    const url = new URL(request.url);
    const scope = new URL(self.registration.scope);
    if (url.origin !== scope.origin || !url.pathname.startsWith(scope.pathname)) return;
    if (!eligible(url, url.pathname.slice(scope.pathname.length))) return;
    // Forward the original navigation. HTTP responses, including redirects and denials, pass through untouched.
    event.respondWith(fetch(request).catch(() => new Response(fallback, {
        status: 503,
        headers: {
            'Content-Type': 'text/html; charset=utf-8',
            'Cache-Control': 'no-store',
            'Content-Security-Policy': "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
        },
    })));
});
