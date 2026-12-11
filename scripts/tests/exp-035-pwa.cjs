'use strict';

const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {once} = require('node:events');
const {createServer} = require('node:http');
const {readFileSync} = require('node:fs');
const {copyFile, mkdir, mkdtemp, rm, symlink} = require('node:fs/promises');
const {tmpdir} = require('node:os');
const {extname, join} = require('node:path');
const {runInNewContext} = require('node:vm');
const {gzipSync} = require('node:zlib');
const {chromium} = require('playwright');

const media = {'.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.woff2': 'font/woff2',
    '.webmanifest': 'application/manifest+json'};
const assets = ['manifest.webmanifest', 'pwa.js', 'sw.js', 'pwa-icon.svg'];
const installButton = page => page.locator('[data-pwa-install]');

function workerPolicy(source, surface) {
    const listeners = new Map();
    const requests = [];
    const scope = `https://fixture.invalid/deploy/${surface}/`;
    let response = new Response('synthetic authorization denial', {status: 403});
    runInNewContext(readFileSync(join(source, surface, 'sw.js'), 'utf8'), {
        Response, URL, self: {registration: {scope}, addEventListener: (name, fn) => listeners.set(name, fn)},
        fetch: async request => {
            requests.push(request);
            if (!response) throw new TypeError('Fixture transport failure');
            return response;
        },
        // The worker has no CacheStorage, background sync or storage dependency.
    });
    assert.deepEqual([...listeners.keys()], ['activate', 'fetch']);
    function emitted(url, extra = {}) {
        const request = {url: new URL(url, scope).href, mode: 'navigate', method: 'GET', destination: 'document',
            credentials: 'include', redirect: 'manual', ...extra};
        let result;
        listeners.get('fetch')({request, respondWith: value => { result = value; }});
        if (result) assert.equal(requests.at(-1), request, 'Send the original Request object');
        return result;
    }
    for (const [url, extra] of [
        ['index.php', {method: 'POST'}], ['index.php', {method: 'HEAD'}], ['index.php', {mode: 'cors', destination: ''}],
        ['index.php', {destination: 'iframe'}], ['../api/miniapp.php'], ['../../outside/'], ['https://foreign.invalid/index.php'],
        ['index.php?ajax=search'], ['index.php?action=write'], ['reports.php?download=csv'], ['logout.php'], ['sw.js'],
    ]) assert.equal(emitted(url, extra), undefined, `${surface} must bypass ${url}`);
    assert.equal(requests.length, 0);
    return (async () => {
        assert.equal(await emitted('index.php'), response);
        response = new Response(null, {status: 303, headers: {Location: 'login.php?next=index.php'}});
        assert.equal(await emitted('index.php'), response);
        response = new Response('server unavailable', {status: 503});
        assert.equal(await emitted('index.php'), response);
        response = null;
        const offline = await emitted('index.php');
        assert.equal(offline.status, 503);
        assert.equal(offline.headers.get('Cache-Control'), 'no-store');
        assert.match(await offline.text(), /data-pwa-fallback/);
    })();
}

async function customerFixture(source, proof) {
    const root = await mkdtemp(join(tmpdir(), 'yasb-exp035-'));
    const trace = [];
    const pages = new Map();
    let expired = false;
    const server = createServer(async (req, res) => {
        const url = new URL(req.url, 'http://localhost');
        const path = url.pathname.replace(/^\/shop\//, '/');
        trace.push({method: req.method, path: url.pathname, action: url.searchParams.get('actions')});
        if (path === '/api/verify.php' || path === '/api/miniapp.php') {
            res.setHeader('Content-Type', 'application/json');
            res.setHeader('Cache-Control', 'no-store');
            if (path === '/api/verify.php') {
                let raw = '';
                for await (const chunk of req) raw += chunk;
                const valid = req.method === 'POST' && req.headers['x-telegram-init-data'] === proof && JSON.parse(raw).initData === proof;
                res.statusCode = valid && !expired ? 200 : 401;
                res.end(JSON.stringify(valid && !expired ? {status: true, token: 'fixture-private-bearer'} : {status: false}));
                return;
            }
            if (req.headers.authorization !== 'Bearer fixture-private-bearer') {
                res.statusCode = 401;
                res.end('{"status":false}');
                return;
            }
            const action = url.searchParams.get('actions');
            const obj = action === 'user_info' ? {balance: 45000, group_type: 'fixture-private-profile'}
                : action === 'pending_payments' ? {pending: []} : [];
            res.end(JSON.stringify({status: true, obj}));
            return;
        }
        const scope = url.pathname.startsWith('/shop/') ? '/shop/app/' : '/app/';
        if (path === '/app/' || path === '/app/index.php') {
            res.setHeader('Content-Type', 'text/html; charset=utf-8');
            res.setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            res.end(pages.get(scope));
            return;
        }
        if (path === '/panel/' || path === '/outside.php') {
            res.setHeader('Content-Type', 'text/html; charset=utf-8');
            res.end('<!doctype html><title>Fixture sibling</title><p>Fixture sibling</p>');
            return;
        }
        if ((path.startsWith('/app/') && !path.includes('/../')) || assets.includes(path.slice('/panel/'.length)) && path.startsWith('/panel/')) {
            try {
                const data = readFileSync(join(source, path));
                res.setHeader('Content-Type', media[extname(path)] || 'application/octet-stream');
                res.end(data);
                return;
            } catch (error) {
                if (error.code !== 'ENOENT') throw error;
            }
        }
        res.writeHead(404).end();
    });
    try {
        await mkdir(join(root, 'app'));
        await Promise.all(['assets', 'js'].map(path => symlink(join(source, 'app', path), join(root, 'app', path))));
        await copyFile(join(source, 'app', 'index.php'), join(root, 'app', 'index.php'));
        for (const scope of ['/app/', '/shop/app/']) {
            const command = 'require $argv[1]; $_SERVER["SCRIPT_NAME"] = $argv[2]; require $argv[3];';
            pages.set(scope, execFileSync(process.env.FAOXIMA_PHP || 'php', ['-r', command,
                join(source, 'src/bootstrap.php'), scope + 'index.php', join(root, 'app', 'index.php')], {encoding: 'utf8'}));
        }
        server.listen(0, '127.0.0.1');
        await once(server, 'listening');
        return {
            origin: `http://127.0.0.1:${server.address().port}`, trace, expire: () => { expired = true; },
            dispose: async () => {
                await new Promise(resolve => server.close(resolve));
                await rm(root, {recursive: true, force: true});
            },
        };
    } catch (error) {
        await rm(root, {recursive: true, force: true});
        throw error;
    }
}

async function controlled(page, script) {
    await page.waitForFunction(path => navigator.serviceWorker.controller?.scriptURL === new URL(path, location.origin).href, script, {timeout: 10000})
        .catch(error => { throw new Error(`Missing ${script} control at ${new URL(page.url()).pathname}`, {cause: error}); });
}

async function manifestEvidence(page, scope, start, native = false) {
    const manifestLink = page.locator('head link[rel="manifest"]');
    assert.equal(await manifestLink.count(), 1);
    const manifestUrl = new URL(await manifestLink.getAttribute('href'), page.url());
    assert.equal(manifestUrl.pathname, `${scope}manifest.webmanifest`);
    const reply = await page.request.get(manifestUrl.href);
    assert.match(reply.headers()['content-type'], /application\/manifest\+json/);
    const manifest = await reply.json();
    // Omit an explicit id so Chromium derives the effective identity from the resolved start URL.
    assert.equal(manifest.id, undefined);
    assert.equal(new URL(manifest.scope, manifestUrl).pathname, scope);
    assert.equal(new URL(manifest.start_url, manifestUrl).pathname, start);
    assert.equal(manifest.display, 'standalone');
    assert.equal(manifest.lang, 'fa');
    assert.equal(manifest.dir, 'rtl');
    assert.equal(manifest.icons[0].src, 'pwa-icon.svg');
    const identity = new URL(start, manifestUrl).href;
    const cdp = await page.context().newCDPSession(page);
    try {
        const parsed = await cdp.send('Page.getAppManifest', {manifestId: identity});
        assert.equal(parsed.url, manifestUrl.href);
        assert.deepEqual(parsed.errors.filter(error => error.critical), []);
        const installability = await cdp.send('Page.getInstallabilityErrors');
        const failures = installability.installabilityErrors.filter(error => native || error.errorId !== 'in-incognito');
        assert.deepEqual(failures, [], `${scope} Chromium must accept the manifest and SVG icon`);
        const size = await page.evaluate(async url => {
            const icon = new Image();
            icon.src = url;
            await icon.decode();
            return [icon.naturalWidth, icon.naturalHeight];
        }, new URL(manifest.icons[0].src, manifestUrl).href);
        assert.deepEqual(size, [512, 512]);
        if (native) {
            try {
                await cdp.send('PWA.install', {manifestId: identity, installUrlOrBundleUrl: page.url()});
            } catch (error) {
                console.log(`EXP-035 native installation ${scope}: ${error.message}`);
                return manifest;
            }
            try {
                await cdp.send('PWA.getOsAppState', {manifestId: identity});
                console.log(`EXP-035 native installation and OS state verified for ${scope}`);
            } finally { await cdp.send('PWA.uninstall', {manifestId: identity}); }
        }
    } finally { await cdp.detach(); }
    return manifest;
}

async function nativeInstallation(origin, scope, start) {
    if (process.env.EXP035_NATIVE_INSTALL !== '1') return;
    const profile = await mkdtemp(join(tmpdir(), 'yasb-exp035-desktop-'));
    let context;
    try {
        context = await chromium.launchPersistentContext(profile, {
            executablePath: process.env.CHROMIUM_BIN || undefined,
            env: {...process.env, XDG_CONFIG_HOME: join(profile, 'config'), XDG_DATA_HOME: join(profile, 'data')},
        });
        await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
        const page = context.pages()[0];
        await page.goto(origin + start);
        await controlled(page, scope + 'sw.js');
        await manifestEvidence(page, scope, start, true);
    } finally {
        if (context) await context.close();
        await rm(profile, {recursive: true, force: true});
    }
}

async function keyboardPrompt(page) {
    const dispatch = () => {
        const event = new Event('beforeinstallprompt', {cancelable: true});
        event.prompt = async () => { window.promptInvocations = (window.promptInvocations || 0) + 1; };
        return !window.dispatchEvent(event);
    };
    assert.equal(await page.evaluate(dispatch), true);
    assert.equal(await page.evaluate(() => window.promptInvocations), undefined, 'Never prompt without an explicit user gesture');
    const button = installButton(page);
    await button.focus();
    assert.ok(await button.evaluate(element => element === document.activeElement));
    assert.ok((await button.boundingBox()).height >= 44);
    await button.press('Enter');
    await button.waitFor({state: 'hidden'});
    assert.equal(await page.evaluate(() => window.promptInvocations), 1);
    assert.equal(await page.evaluate(dispatch), true);
    assert.equal(await button.isVisible(), false);
}

async function offlineEvidence(page, path, screen, reconnect) {
    const context = page.context();
    await context.setOffline(true);
    await page.locator('[data-pwa-offline]').waitFor();
    assert.equal(await installButton(page).isVisible(), false);
    const response = await page.goto(path);
    assert.equal(response.status(), 503);
    assert.ok(response.fromServiceWorker());
    assert.equal(response.headers()['cache-control'], 'no-store');
    assert.match(response.headers()['content-security-policy'], /default-src 'none'/);
    const main = page.locator('[data-pwa-fallback]');
    await main.getByRole('heading', {name: 'ارتباط با سرور برقرار نشد'}).waitFor();
    assert.match(await main.innerText(), screen);
    assert.equal(await page.locator('form, script, #app, #main-content').count(), 0);
    assert.doesNotMatch(await page.content(), /fixture-private|fixture-owner|_csrf/);
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
    const retry = main.getByRole('link', {name: 'تلاش مجدد'});
    await page.keyboard.press('Tab');
    assert.ok(await retry.evaluate(element => element === document.activeElement));
    if (process.env.EXP035_SCREENSHOTS) {
        await mkdir(process.env.EXP035_SCREENSHOTS, {recursive: true});
        await page.screenshot({path: join(process.env.EXP035_SCREENSHOTS,
            `offline-${/پنل/.test(screen.source) ? 'admin' : 'customer'}-${page.viewportSize().width}.png`)});
    }
    await context.setOffline(false);
    await retry.press('Enter');
    await reconnect();
    assert.equal(await page.locator('[data-pwa-fallback]').count(), 0);
    assert.deepEqual(await page.evaluate(() => caches.keys()), []);
}

async function startupTrace(browser, fixture, candidate) {
    const page = await browser.newPage();
    const offset = fixture.trace.length;
    await page.route('**/*', route => new URL(route.request().url()).origin === fixture.origin ? route.continue() : route.abort());
    try {
        await page.goto(`${fixture.origin}/app/`);
        await page.locator('#retry-btn').waitFor();
        if (candidate) {
            await controlled(page, '/app/sw.js');
            await manifestEvidence(page, '/app/', '/app/');
        }
        await page.waitForLoadState('networkidle');
        return fixture.trace.slice(offset).map(({method, path, action}) => [method, path, action]);
    } finally { await page.context().close(); }
}

async function checkBaseline(browser, candidate, proof) {
    const baseline = await customerFixture(process.env.EXP035_PWA_BASE, proof);
    try {
        const [before, after] = await Promise.all([startupTrace(browser, baseline, false), startupTrace(browser, candidate, true)]);
        const newPaths = assets.map(path => `/app/${path}`);
        assert.deepEqual(after.filter(([, path]) => !newPaths.includes(path)).sort(), before.sort());
        assert.deepEqual([...new Set(after.filter(([, path]) => newPaths.includes(path)).map(([, path]) => path))].sort(), newPaths.sort());
        console.log(`EXP-035 baseline cold customer shell: ${before.length} unchanged requests plus four distinct static PWA resources.`);
    } finally { await baseline.dispose(); }
}

async function testCustomerPwa(browser, source, proof) {
    await Promise.all(['app', 'panel'].map(surface => workerPolicy(source, surface)));
    const fixture = await customerFixture(source, proof);
    try {
        if (process.env.EXP035_PWA_BASE) await checkBaseline(browser, fixture, proof);
        for (const [scope, width, colorScheme] of [['/app/', 320, 'dark'], ['/shop/app/', 1280, 'light']]) {
            await nativeInstallation(fixture.origin, scope, scope);
            const base = fixture.origin + scope;
            const page = await browser.newPage({viewport: {width, height: 900}, colorScheme});
            await page.route('**/*', route => new URL(route.request().url()).origin === fixture.origin ? route.continue() : route.abort());
            try {
                const initial = await page.goto(base);
                assert.match(initial.headers()['cache-control'], /no-store/);
                await controlled(page, scope + 'sw.js');
                await page.locator('#retry-btn').waitFor();
                assert.match(await page.locator('#view pre').textContent(), /NO_INIT_DATA/);
                const manifest = await manifestEvidence(page, scope, scope);
                assert.match(manifest.name, /سرویس‌های من/);
                const api = page.waitForResponse(reply => reply.url().endsWith('/api/miniapp.php?actions=user_info'));
                await page.evaluate(() => fetch(new URL(window.__APP_CONFIG__.apiUrl + '/miniapp.php?actions=user_info', location.href)));
                const apiResponse = await api;
                assert.equal(apiResponse.status(), 401);
                assert.equal(apiResponse.fromServiceWorker(), false);
                await keyboardPrompt(page);
                await offlineEvidence(page, base + 'index.php', /فاکسیما/, () => page.locator('#retry-btn').waitFor());
                assert.match(await page.locator('#view pre').textContent(), /NO_INIT_DATA/);
                assert.equal(fixture.trace.some(entry => entry.path.endsWith('/verify.php')), false);

                if (scope === '/app/') {
                    // Same origin, separate directory owners. The customer never dispatches the panel worker's response.
                    await page.evaluate(() => navigator.serviceWorker.register('/panel/sw.js'));
                    await page.waitForFunction(async () => (await navigator.serviceWorker.getRegistrations()).some(registration =>
                        registration.scope.endsWith('/panel/') && registration.active?.state === 'activated'));
                    await page.goto(fixture.origin + '/panel/');
                    await controlled(page, '/panel/sw.js');
                    assert.equal(await page.evaluate(async () => (await navigator.serviceWorker.getRegistrations()).length), 2);
                    await page.goto(fixture.origin + '/outside.php');
                    assert.equal(await page.evaluate(() => navigator.serviceWorker.controller), null);
                    await page.goto(base);
                    await controlled(page, scope + 'sw.js');
                    await page.evaluate(async () => {
                        await caches.open('fixture-sibling-cache');
                        localStorage.setItem('faoxima.initData', 'fixture-stale-proof');
                        localStorage.setItem('faoxima.initDataUnsafe', 'fixture-stale-identity');
                        window.__hardReload();
                    });
                    await page.waitForURL(url => url.searchParams.has('_r'));
                    await controlled(page, scope + 'sw.js');
                    assert.equal(await page.evaluate(async () => (await navigator.serviceWorker.getRegistrations()).length), 2);
                    assert.deepEqual(await page.evaluate(() => caches.keys()), ['fixture-sibling-cache']);
                    assert.deepEqual(await page.evaluate(() => ['faoxima.initData', 'faoxima.initDataUnsafe']
                        .map(key => localStorage.getItem(key))), [null, null]);
                }
            } finally { await page.context().close(); }
        }

        const installed = await browser.newPage();
        await installed.route('**/*', route => new URL(route.request().url()).origin === fixture.origin ? route.continue() : route.abort());
        try {
            const base = `${fixture.origin}/shop/app/`;
            await installed.goto(base);
            await controlled(installed, '/shop/app/sw.js');
            const release = await installed.goto(`${base}index.php#tgWebAppData=${encodeURIComponent(proof)}`);
            assert.ok(release.fromServiceWorker());
            await installed.waitForFunction(() => sessionStorage.getItem('faoxima.token') === 'fixture-private-bearer');
            await installed.evaluate(() => { location.hash = '#/account'; });
            await installed.getByText('fixture-private-profile').waitFor();
            assert.deepEqual(await installed.evaluate(() => caches.keys()), []);
            // A previously authenticated page can go offline without returning its old private HTML or data.
            await offlineEvidence(installed, base + 'index.php?view=services', /فاکسیما/, () => installed.locator('#app').waitFor());
        } finally { await installed.context().close(); }

        const page = await browser.newPage();
        const traceOffset = fixture.trace.length;
        await page.route('**/*', route => new URL(route.request().url()).origin === fixture.origin ? route.continue() : route.abort());
        try {
            const base = `${fixture.origin}/shop/app/`;
            await page.goto(`${base}#tgWebAppData=${encodeURIComponent(proof)}`);
            await page.waitForFunction(() => sessionStorage.getItem('faoxima.token') === 'fixture-private-bearer');
            await page.evaluate(() => { location.hash = '#/account'; });
            await page.locator('.account-wallet').waitFor();
            assert.match(await page.locator('.account-wallet').innerText(), /45,000/);
            assert.equal(await page.evaluate(async () => (await navigator.serviceWorker.getRegistrations()).length), 0,
                'Telegram launches keep the existing auth flow and suppress registration and prompting');
            assert.equal(await installButton(page).isVisible(), false);
            assert.deepEqual(await page.evaluate(() => caches.keys()), []);
            fixture.expire();
            await page.reload();
            await page.locator('#retry-btn').waitFor();
            assert.equal(await page.locator('.account-wallet').count(), 0);
            assert.deepEqual(fixture.trace.slice(traceOffset).filter(entry => entry.path.endsWith('/verify.php'))
                .map(entry => [entry.method, entry.path]), [['POST', '/shop/api/verify.php'], ['POST', '/shop/api/verify.php']]);
        } finally { await page.context().close(); }
        for (const surface of ['app', 'panel']) {
            const files = assets.map(path => readFileSync(join(source, surface, path)));
            console.log(`EXP-035 ${surface} four static resources: ${files.reduce((sum, file) => sum + file.length, 0)} raw / ${files.reduce((sum, file) => sum + gzipSync(file).length, 0)} gzip bytes.`);
        }
        console.log(`EXP-035 Chromium ${browser.version()} customer: root and nested installability, keyboard, scope isolation, offline/reconnect and existing Telegram auth passed.`);
    } finally { await fixture.dispose(); }
}

async function testAdminPwa(browser, root) {
    for (const [nested, width, colorScheme] of [[false, 390, 'light'], [true, 1280, 'dark']]) {
        const base = nested ? new URL('/shop/panel/', root).href : root;
        const scope = new URL(base).pathname;
        await nativeInstallation(new URL(base).origin, scope, scope + 'index.php');
        const page = await browser.newPage({baseURL: base, viewport: {width, height: 900}, colorScheme});
        await page.route('**/*', route => new URL(route.request().url()).origin === new URL(base).origin ? route.continue() : route.abort());
        await page.addInitScript(theme => localStorage.setItem('faoxima_theme', theme), colorScheme);
        const loginForm = page.locator('form[method="post"]').filter({has: page.locator('#loginUsername')});
        const index = page.locator('#main-content');
        try {
            const anonymous = await page.goto('workspace.php');
            assert.equal(anonymous.status(), 200);
            assert.equal(new URL(page.url()).pathname, scope + 'login.php');
            assert.equal(new URL(page.url()).searchParams.get('next'), 'workspace.php');
            assert.match(anonymous.headers()['cache-control'], /no-store/);
            assert.match(anonymous.headers()['content-security-policy'], /form-action 'self'/);
            await loginForm.waitFor();
            const loginContract = await loginForm.evaluate(form => ({method: form.method, action: form.getAttribute('action'),
                fields: [...form.elements].map(element => [element.name, element.type]).filter(([name]) => name)}));
            assert.deepEqual(loginContract, {method: 'post', action: null,
                fields: [['_csrf', 'hidden'], ['username', 'text'], ['password', 'password'], ['login', 'submit']]});
            await controlled(page, scope + 'sw.js');
            const anonymousManifest = await manifestEvidence(page, scope, scope + 'index.php');
            assert.match(anonymousManifest.name, /پنل مدیریت/);
            await keyboardPrompt(page);

            // Actual navigation POST to the login page continues to the original CSRF guard.
            const rejected = page.waitForResponse(response => response.request().method() === 'POST');
            await loginForm.evaluate(form => { form.elements._csrf.value = 'fixture-invalid'; form.submit(); });
            const invalid = await rejected;
            assert.equal(invalid.status(), 403);
            assert.equal(invalid.fromServiceWorker(), false);
            await page.getByText('توکن CSRF اشتباه است', {exact: false}).waitFor();

            await page.goto('fixture_login.php?role=owner');
            await index.waitFor();
            await controlled(page, scope + 'sw.js');
            await manifestEvidence(page, scope, scope + 'index.php');
            assert.deepEqual(await page.evaluate(() => caches.keys()), []);
            await offlineEvidence(page, 'workspace.php?area=finance', /پنل مدیریت/, () => index.waitFor());
            const on = await page.goto('workspace.php');
            assert.equal(on.status(), 200);
            assert.ok(on.fromServiceWorker());
            assert.match(on.headers()['cache-control'], /no-store/);
            assert.match(on.headers()['content-security-policy'], /frame-ancestors 'none'/);

            const logout = page.locator('form[action="logout.php"]');
            const signedOut = page.waitForRequest(request => request.url().endsWith('/logout.php') && request.method() === 'POST');
            await logout.evaluate(form => form.requestSubmit());
            const exit = await signedOut;
            assert.ok(new URLSearchParams(exit.postData()).has('_csrf'));
            await loginForm.waitFor();
            assert.equal(new URL(page.url()).pathname, scope + 'login.php');
            await page.goto('workspace.php');
            await loginForm.waitFor();

            await page.goto('fixture_login.php?role=support');
            const denied = await page.goto('finance.php?section=limits');
            assert.equal(denied.status(), 403);
            assert.ok(denied.fromServiceWorker());
            assert.equal(await page.locator('[data-pwa-fallback]').count(), 0);
            await page.goto('fixture_expire.php');
            await page.waitForURL(url => url.pathname === scope + 'login.php');
            assert.equal(new URL(page.url()).searchParams.get('next'), 'workspace.php');
            await loginForm.waitFor();
            assert.deepEqual(await page.evaluate(() => caches.keys()), []);
        } finally { await page.context().close(); }
    }
    console.log(`EXP-035 Chromium ${browser.version()} admin: root and nested installability, forms, keyboard, role denial, expiry, logout and offline/reconnect passed.`);
}

module.exports = {testCustomerPwa, testAdminPwa};
