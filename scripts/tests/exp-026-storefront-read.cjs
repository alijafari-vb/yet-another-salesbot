'use strict';

const assert = require('node:assert/strict');
const { createServer } = require('node:http');
const { mkdir, readFile } = require('node:fs/promises');
const { join } = require('node:path');
const { gzipSync } = require('node:zlib');
const { chromium } = require('playwright');

const fixture = '/scripts/tests/fixtures/exp-026-storefront-read.html';
const storefront = '/app/assets/v1.3.5/storefront';
const controllerPath = `${storefront}/storefront-read-controller.js`;
const assets = ['/app/assets/css/storefront.css', controllerPath, `${storefront}/storefront-view.js`, `${storefront}/public-store-contract.js`];
const paths = [fixture, ...assets];
const contentType = { html: 'text/html', css: 'text/css', js: 'text/javascript' };
const screenshots = process.env.EXP026_STOREFRONT_SCREENSHOTS;
const brands = {
    juniper: { ref: 'juniper-demo', title: 'Juniper Studio', locale: 'en', dir: 'ltr', theme: 'light', accent: '#20776e', amount: '9,007,199,254,740,993' },
    sepidar: { ref: 'sepidar-demo', title: 'فروشگاه سپیدار', locale: 'fa', dir: 'rtl', theme: 'dark', accent: '#46a79b', amount: '۹٬۲۲۳٬۳۷۲٬۰۳۶٬۸۵۴٬۷۷۵٬۸۰۷' },
};

const frame = page => page.locator('#storefront .sf-root');
const title = page => frame(page).getByRole('heading', { level: 1 });
const requestLog = page => page.evaluate(() => window.storefrontReadFixture.requests.map(call => ({
    reference: call.reference, aborted: call.signal.aborted,
})));
const settle = (page, index, key) => page.evaluate(({ index, key }) => {
    if (key === 'reject') window.storefrontReadFixture.reject(index);
    else window.storefrontReadFixture.resolve(index, key);
}, { index, key });

async function checkNeutral(page, state, locale) {
    const view = frame(page);
    assert.equal(await view.getAttribute('data-state'), state);
    assert.equal(await view.getAttribute('aria-busy'), state === 'loading' ? 'true' : null);
    assert.equal(await view.getAttribute('lang'), locale);
    assert.equal(await view.getAttribute('dir'), locale === 'fa' ? 'rtl' : 'ltr');
    assert.equal(await view.getAttribute('data-theme'), 'light');
    assert.equal(await view.evaluate(node => node.style.getPropertyValue('--sf-accent')), '');
    assert.equal(await view.locator('.sf-mark, .sf-card, .sf-catalog, .sf-hero').count(), 0);
    assert.equal(await view.getByRole('button').count(), state === 'read-error' ? 1 : 0);
    const live = page.locator('#storefront [role="status"]');
    assert.equal(await live.getAttribute('aria-atomic'), 'true');
    assert.equal(await live.getAttribute('lang'), locale);
    assert.equal(await live.textContent(), await title(page).textContent());
}

async function select(page, key) {
    const before = (await requestLog(page)).length;
    await page.locator(`[data-store="${key}"]`).click();
    const log = await requestLog(page);
    assert.equal(log.length, before + 1);
    assert.equal(log.at(-1).reference, brands[key]?.ref ?? 'unknown-demo');
    await checkNeutral(page, 'loading', brands[key]?.locale ?? 'en');
    return before;
}

async function checkBrand(page, key) {
    const brand = brands[key];
    const view = frame(page);
    assert.equal(await view.getAttribute('data-state'), 'available');
    assert.equal(await view.getAttribute('data-theme'), brand.theme);
    assert.equal(await view.getAttribute('lang'), brand.locale);
    assert.equal(await view.getAttribute('dir'), brand.dir);
    assert.equal(await view.getAttribute('aria-busy'), null);
    assert.equal(await title(page).textContent(), brand.title);
    assert.equal(await view.evaluate(node => node.style.getPropertyValue('--sf-accent')), brand.accent);
    assert.equal(await view.getByRole('article').count(), 3);
    assert.equal((await view.locator('.sf-amount').allTextContents())[2], brand.amount);
    assert.equal(await page.locator('.sf-announcement').textContent(), brand.title);
}

async function capture(page, name) {
    if (screenshots) await frame(page).screenshot({ path: join(screenshots, `exp026-${name}.png`) });
}

async function checkLayouts(page) {
    for (const width of [320, 390, 1024, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        for (const key of Object.keys(brands)) {
            await settle(page, await select(page, key), key);
            await checkBrand(page, key);
            const layout = await page.evaluate(() => ({
                scrollWidth: document.documentElement.scrollWidth,
                rects: Array.from(document.querySelectorAll('.sf-card'), card => card.getBoundingClientRect().toJSON()),
            }));
            assert.ok(layout.scrollWidth <= width, `${width}px has no horizontal overflow`);
            assert.ok(layout.rects.every(rect => rect.left >= 0 && rect.right <= width));
            const [first, second, third] = layout.rects;
            if (width >= 1024) {
                assert.equal(first.top, third.top);
                assert.equal(first.left > second.left, key === 'sepidar');
            } else {
                assert.ok(first.top < second.top && second.top < third.top);
            }
            if (width === 390 || width === 1440) await capture(page, `${width}-${brands[key].dir}-${brands[key].theme}`);
        }
    }
}

async function checkSwitchAndRetry(page) {
    await page.setViewportSize({ width: 390, height: 850 });
    const announcement = await page.locator('.sf-announcement').elementHandle();
    const pending = await select(page, 'juniper');
    const newer = await select(page, 'sepidar');
    assert.equal((await requestLog(page))[pending].aborted, true);
    await capture(page, '390-rtl-loading');
    await settle(page, newer, 'sepidar');
    await settle(page, pending, 'juniper');
    await checkBrand(page, 'sepidar');
    assert.equal(await page.locator('[data-store="sepidar"]').evaluate(node => node === document.activeElement), true);

    const superseded = await select(page, 'juniper');
    const failed = await select(page, 'sepidar');
    await settle(page, superseded, 'reject');
    assert.equal((await requestLog(page))[superseded].aborted, true);
    await checkNeutral(page, 'loading', 'fa');
    assert.equal(await title(page).textContent(), 'در حال بارگیری فروشگاه');
    await settle(page, failed, 'reject');
    await checkNeutral(page, 'read-error', 'fa');
    assert.equal(await title(page).textContent(), 'اطلاعات فروشگاه دریافت نشد');
    assert.doesNotMatch(await page.locator('#storefront').textContent(), /fixture-private|Juniper|سپیدار/);
    assert.equal((await requestLog(page)).length, failed + 1, 'settlement never retries automatically');

    const retry = frame(page).getByRole('button', { name: 'تلاش دوباره' });
    await page.locator('[data-store="unknown"]').focus();
    await page.keyboard.press('Tab');
    assert.equal(await retry.evaluate(node => node === document.activeElement), true);
    const style = await retry.evaluate(node => {
        const { outlineStyle, outlineWidth } = getComputedStyle(node);
        return { outlineStyle, outlineWidth, height: node.getBoundingClientRect().height };
    });
    assert.equal(style.outlineStyle, 'solid');
    assert.equal(style.outlineWidth, '2px');
    assert.ok(style.height >= 44);
    await capture(page, '390-rtl-retry');
    const previousRetry = await retry.elementHandle();
    await page.keyboard.press('Enter');
    await checkNeutral(page, 'loading', 'fa');
    assert.deepEqual((await requestLog(page)).slice(failed), [
        { reference: 'sepidar-demo', aborted: true }, { reference: 'sepidar-demo', aborted: false },
    ]);
    assert.equal(await title(page).evaluate(node => node === document.activeElement), true, 'retry keeps focus inside the view');
    await previousRetry.evaluate(button => button.click());
    await previousRetry.dispose();
    assert.equal((await requestLog(page)).length, failed + 2, 'a superseded retry control cannot start a read');
    await settle(page, failed + 1, 'sepidar');
    await checkBrand(page, 'sepidar');
    assert.equal(await title(page).evaluate(node => node === document.activeElement), true);
    assert.equal(await announcement.evaluate(node => node === document.querySelector('.sf-announcement')), true);
    await announcement.dispose();

    const supersededSameStore = await select(page, 'juniper');
    const latestSameStore = await select(page, 'juniper');
    await page.evaluate(index => {
        const { requests, snapshots } = window.storefrontReadFixture;
        const old = structuredClone(snapshots.juniper);
        old.metadata.store.name = 'Old Juniper brand';
        old.metadata.store.theme.accent = '#880000';
        old.offers.items[0].name = 'Old Juniper offer';
        requests[index].resolve(old);
    }, supersededSameStore);
    await checkNeutral(page, 'loading', 'en');
    assert.equal((await requestLog(page))[supersededSameStore].aborted, true);
    await settle(page, latestSameStore, 'juniper');
    await checkBrand(page, 'juniper');
}

async function checkInvalidResponses(page) {
    const mismatch = await select(page, 'juniper');
    await settle(page, mismatch, 'sepidar');
    await checkNeutral(page, 'unavailable', 'en');
    assert.equal(await title(page).textContent(), 'Store unavailable');

    const staleCatalog = await select(page, 'juniper');
    await page.evaluate(index => {
        const { requests, snapshots } = window.storefrontReadFixture;
        requests[index].resolve({ metadata: snapshots.juniper.metadata, offers: snapshots.sepidar.offers });
    }, staleCatalog);
    assert.equal(await title(page).textContent(), 'Juniper Studio');
    assert.equal(await frame(page).getByRole('article').count(), 0);
    assert.equal(await frame(page).locator('.sf-message').textContent(), 'The sample plans are unavailable.');

    const malformed = await select(page, 'juniper');
    await page.evaluate(index => {
        const { requests, snapshots } = window.storefrontReadFixture;
        requests[index].resolve({ ...snapshots.juniper, metadata: { ...snapshots.juniper.metadata, schema_version: 2 } });
    }, malformed);
    await checkNeutral(page, 'unavailable', 'en');
    await settle(page, await select(page, 'unknown'), 'unknown');
    await checkNeutral(page, 'unavailable', 'en');
    await capture(page, '390-unavailable');

    const invalidated = await select(page, 'juniper');
    for (const reference of ['', 17, 'juniper-demo\n', 'x'.repeat(129)]) {
        await page.evaluate(ref => window.storefrontReadFixture.controller.open(ref, { locale: 'fa' }), reference);
        await checkNeutral(page, 'unavailable', 'fa');
    }
    const calls = await requestLog(page);
    assert.equal(calls.length, invalidated + 1);
    assert.equal(calls.at(-1).aborted, true);
    await settle(page, invalidated, 'juniper');
    await checkNeutral(page, 'unavailable', 'fa');

    await page.evaluate(async () => {
        const { controller, setSyncError } = window.storefrontReadFixture;
        setSyncError(true);
        await controller.open('Juniper-DEMO');
        setSyncError(false);
    });
    assert.equal((await requestLog(page)).at(-1).reference, 'Juniper-DEMO');
    await checkNeutral(page, 'read-error', 'en');
    assert.equal(await title(page).textContent(), 'The storefront could not be loaded');
}

async function checkLifecycle(page) {
    const late = await select(page, 'juniper');
    const detachedUnchanged = await page.evaluate(async index => {
        const { root, controller, resolve, requests } = window.storefrontReadFixture;
        root.remove();
        const initial = root.innerHTML;
        await controller.open('another-demo');
        resolve(index, 'juniper');
        await Promise.resolve();
        document.body.append(root);
        return root.innerHTML === initial && requests.length === index + 1;
    }, late);
    assert.equal(detachedUnchanged, true);
    await checkNeutral(page, 'loading', 'en');

    const last = await select(page, 'sepidar');
    await page.evaluate(async index => {
        const { controller, resolve } = window.storefrontReadFixture;
        controller.dispose();
        controller.dispose();
        resolve(index, 'sepidar');
        await controller.open('another-demo');
    }, last);
    assert.equal(await page.locator('#storefront > *').count(), 0);
    const log = await requestLog(page);
    assert.equal(log.length, last + 1);
    assert.equal(log.at(-1).aborted, true);
    // Eight layout reads, seven switch/retry reads, six invalid-response reads and two lifecycle reads.
    assert.equal(log.length, 23);
    return log.length;
}

async function measure(page) {
    const times = await page.evaluate(async path => {
        const { createStorefrontReadController } = await import(`${location.origin}${path}`);
        const { snapshots } = window.storefrontReadFixture;
        const mount = document.createElement('main');
        document.body.append(mount);
        const large = structuredClone(snapshots.sepidar);
        large.offers.items = Array.from({ length: 24 }, (_, i) => ({ ...large.offers.items[i % 3], name: `طرح نمونه ${i + 1}` }));
        const controller = createStorefrontReadController(mount, ref => ref === 'sepidar-demo' ? large : snapshots.juniper);
        const samples = [];
        for (let run = 0; run < 30; run++) {
            await controller.open('juniper-demo');
            const start = performance.now();
            await controller.open('sepidar-demo', { locale: 'fa' });
            mount.querySelector('.sf-grid').getBoundingClientRect();
            if (run >= 5) samples.push(performance.now() - start);
        }
        controller.dispose();
        mount.remove();
        return samples.sort((a, b) => a - b);
    }, controllerPath);
    assert.ok(times[12] <= 100, `24-card async render/layout fixture median ${times[12]} ms`);
    return { median: times[12], p95: times[23] };
}

async function run() {
    if (screenshots) await mkdir(screenshots, { recursive: true });
    const repo = join(__dirname, '../..');
    const files = new Map(await Promise.all(paths.map(async path => [path, await readFile(join(repo, path))])));
    const raw = assets.reduce((total, path) => total + files.get(path).length, 0);
    const gzip = assets.reduce((total, path) => total + gzipSync(files.get(path), { level: 9 }).length, 0);
    const controllerGzip = gzipSync(files.get(controllerPath), { level: 9 }).length;
    assert.ok(gzip <= 8192 && controllerGzip <= 2048, 'storefront and read controller gzip budgets');

    const server = createServer((request, response) => {
        const body = files.get(request.url);
        if (request.method !== 'GET' || !body) { response.writeHead(404).end(); return; }
        response.writeHead(200, { 'Content-Type': `${contentType[request.url.split('.').at(-1)]}; charset=utf-8` }).end(body);
    });
    const origin = await new Promise((resolve, reject) => {
        server.once('error', reject);
        server.listen(0, '127.0.0.1', () => resolve(`http://127.0.0.1:${server.address().port}`));
    });
    let browser;
    try {
        browser = await chromium.launch(process.env.CHROMIUM_BIN ? { executablePath: process.env.CHROMIUM_BIN } : {});
        const context = await browser.newContext({ serviceWorkers: 'block' });
        const requests = [];
        await context.route('**/*', async route => {
            const request = route.request();
            requests.push(`${request.method()} ${request.url()}`);
            const url = new URL(request.url());
            if (url.origin === origin && paths.includes(url.pathname) && request.method() === 'GET') await route.continue();
            else await route.abort();
        });
        await context.addInitScript(() => {
            const writes = [];
            for (const method of ['setItem', 'removeItem', 'clear']) {
                const original = Storage.prototype[method];
                Storage.prototype[method] = function (...args) {
                    writes.push(method);
                    return original.apply(this, args);
                };
            }
            window.fixtureStorageWrites = writes;
        });
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        page.on('websocket', socket => errors.push(socket.url()));
        await page.goto(`${origin}${fixture}`);
        await page.waitForFunction(() => window.storefrontReadFixture);
        assert.equal((await requestLog(page)).length, 0);
        await checkLayouts(page);
        await checkSwitchAndRetry(page);
        await checkInvalidResponses(page);
        const calls = await checkLifecycle(page);
        const render = await measure(page);
        assert.deepEqual(errors, []);
        assert.deepEqual(requests.sort(), paths.map(path => `GET ${origin}${path}`).sort());
        assert.deepEqual(await page.evaluate(() => window.fixtureStorageWrites), []);
        assert.equal(await page.evaluate(() => sessionStorage.length), 0);
        assert.deepEqual(await context.storageState({ indexedDB: true }), { cookies: [], origins: [] });
        console.log(`EXP-026 passed eight layouts, ${calls} injected reads, keyboard retry, neutral context switch, invalid responses and detached/disposed completion.`);
        console.log(`EXP-026 ${raw} raw / ${gzip} gzip component bytes (${controllerGzip} gzip controller), five static GETs, zero data requests or storage writes.`);
        console.log(`EXP-026 24 cards, 25 samples at 390px, read/render with forced layout: median ${render.median.toFixed(2)} ms, p95 ${render.p95.toFixed(2)} ms.`);
    } finally {
        await browser?.close();
        await new Promise(resolve => server.close(resolve));
    }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
