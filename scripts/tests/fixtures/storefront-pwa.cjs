const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { expect } = require('playwright/test');
const { exerciseBotRename } = require('./storefront-rename.cjs');

const cachePrefix = 'yasb-storefront:';
const screens = process.env.YASB_PWA_SCREENSHOTS;
const samples = Number(process.env.YASB_PWA_SAMPLES || 10);
assert.ok(Number.isInteger(samples) && samples >= 5 && samples <= 30, 'Use 5–30 cold/warm runs per case');

async function cacheInventory(page) {
    return page.evaluate(async prefix => {
        const names = (await caches.keys()).filter(name => name.startsWith(prefix));
        return Promise.all(names.map(async name => ({ name,
            urls: (await (await caches.open(name)).keys()).map(request => request.url).sort(),
        })));
    }, cachePrefix);
}

async function ready(page, url, brand) {
    const response = await page.goto(url, { waitUntil: 'domcontentloaded' });
    assert.equal(response.status(), 200);
    assert.match(response.headers()['cache-control'], /(?:^|,)\s*no-store(?:,|$)/);
    await expect(page.getByRole('heading', { name: brand })).toBeVisible();
    await expect(page.locator('#seller-content')).toHaveAttribute('aria-busy', 'false');
    return Math.round(await page.evaluate(() => performance.getEntriesByName('yasb-storefront-ready').at(-1).startTime));
}

async function controller(page) {
    await page.waitForFunction(() => !!navigator.serviceWorker.controller);
}

function distribution(values) {
    const ordered = values.toSorted((a, b) => a - b);
    return Object.fromEntries([50, 95].map(percentile =>
        ['p' + percentile, ordered[Math.ceil(ordered.length * percentile / 100) - 1]]));
}

async function updateState(page) {
    return page.evaluate(async () => {
        const registration = await navigator.serviceWorker.getRegistration();
        return new Promise((resolve, reject) => {
            const timeout = setTimeout(() => reject(new Error('Worker update did not settle')), 12000);
            registration.addEventListener('updatefound', () => {
                const worker = registration.installing;
                worker.addEventListener('statechange', () => {
                    if (['installed', 'activated', 'redundant'].includes(worker.state)) {
                        clearTimeout(timeout);
                        resolve(worker.state);
                    }
                });
            }, { once: true });
            registration.update().catch(error => {
                clearTimeout(timeout);
                reject(error);
            });
        });
    });
}

async function exerciseStorefrontPwa({ browser, origin, shops, key, root, customer, initData, sales, tgOrder, miniAppUrl,
    setAssetUnavailable, withCatalog, notices }) {
    const webUrl = seller => origin + '/app/storefront.php?channel=' + seller;
    const brand = seller => shops[seller].brand.name;
    const contextOptions = { ignoreHTTPSErrors: true, viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true };
    const login = async (context, seller) => {
        const response = await context.request.post(origin + '/api/storefront.php?channel=' + seller + '&session=start', {
            headers: { Origin: origin, 'X-Fixture-Web-Login': seller + ':' + key }, data: {},
        });
        assert.equal(response.status(), 200);
        assert.match(response.headers()['cache-control'], /no-store/);
    };
    const observations = {};
    for (const [seller, shop] of Object.entries(shops)) {
        observations[seller] = {};
        for (const mode of ['web', 'webview']) {
            const cold = [], warm = [];
            for (let index = 0; index < samples; index++) {
                const context = await browser.newContext(contextOptions);
                try {
                    if (mode === 'web') await login(context, seller);
                    const url = mode === 'web' ? webUrl(seller) : miniAppUrl(origin, seller, initData(shop.botToken));
                    const first = await context.newPage();
                    cold.push(await ready(first, url, brand(seller)));
                    await controller(first);
                    await first.close();
                    const second = await context.newPage();
                    const stylesheet = second.waitForResponse(response => response.url().includes('/seller-store.css?'));
                    const themeIcons = second.waitForResponse(response => response.url().includes('/edit-theme-icons.js?'));
                    warm.push(await ready(second, url, brand(seller)));
                    assert.equal((await stylesheet).fromServiceWorker(), true, 'Warm start uses the installed public graph');
                    assert.equal((await themeIcons).fromServiceWorker(), true, 'The dynamic theme asset also comes from the same graph');
                } finally {
                    await context.close();
                }
            }
            observations[seller][mode] = { samples, coldMs: distribution(cold), warmMs: distribution(warm) };
        }
    }

    const installer = await browser.newBrowserCDPSession();
    const installed = [];
    const launchInstalled = async () => {
        for (const manifestId of installed) {
            const { targetId } = await installer.send('PWA.launch', { manifestId });
            try {
                await expect.poll(async () => (await installer.send('Target.getTargetInfo', { targetId })).targetInfo.url)
                    .toBe(manifestId);
            } finally {
                await installer.send('Target.closeTarget', { targetId });
            }
        }
    };

    const context = await browser.newContext(contextOptions);
    const asset = path.join(root, 'app/assets/css/seller-store.css');
    const original = fs.readFileSync(asset);
    try {
        for (const seller of Object.keys(shops)) {
            const manifestId = webUrl(seller);
            const inspection = await browser.newContext(contextOptions);
            try {
                const page = await inspection.newPage();
                await page.goto(manifestId);
                await controller(page);
                const devtools = await inspection.newCDPSession(page);
                const manifest = await devtools.send('Page.getAppManifest');
                assert.deepEqual(manifest.errors, []);
                assert.equal(manifest.parsed?.scope, origin + '/app/storefront.php');
                const { installabilityErrors } = await devtools.send('Page.getInstallabilityErrors');
                assert.deepEqual(installabilityErrors.filter(error => error.errorId !== 'in-incognito'), []);
                await devtools.detach();
            } finally {
                await inspection.close();
            }
            await installer.send('PWA.install', { manifestId, installUrlOrBundleUrl: manifestId });
            installed.push(manifestId);
        }
        await launchInstalled();
        await login(context, 'alpha');
        await login(context, 'beta');
        let page = await context.newPage();
        await ready(page, webUrl('alpha'), brand('alpha'));
        await controller(page);
        const [initial] = await cacheInventory(page);
        assert.ok(initial && initial.urls.length >= 12, 'A complete public graph is available');
        await page.evaluate(() => caches.open('fixture-unrelated'));

        for (const [index, seller] of Object.keys(shops).entries()) {
            const manifestUrl = origin + '/app/storefront-manifest.php?channel=' + seller;
            const manifest = await (await context.request.get(manifestUrl)).json();
            assert.equal(new URL(manifest.id, manifestUrl).href, webUrl(seller));
            assert.equal(new URL(manifest.start_url, manifestUrl).href, webUrl(seller));
            assert.equal(manifest.name, brand(seller));
            assert.equal(manifest.display, 'standalone');
            for (const width of [320, 390, 768, 1440]) {
                await page.setViewportSize({ width, height: 844 });
                await ready(page, webUrl(seller), brand(seller));
                assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
                const orders = page.locator('button[data-section="orders"], .home-action-grid a[href="#/orders"]');
                assert.ok((await orders.boundingBox()).height >= 44);
            }
            await page.locator('button[data-section="orders"], .home-action-grid a[href="#/orders"]').click();
            await page.locator('button[data-invoice="' + sales[index] + '"]').click();
            await expect(page.getByRole('button', { name: 'کپی لینک اشتراک' })).toBeVisible();
            const privateLink = await page.locator('input[readonly]').inputValue();
            const serialized = await page.evaluate(async name => {
                const cache = await caches.open(name);
                const requests = await cache.keys();
                return (await Promise.all(requests.map(async request => [request.url, await (await cache.match(request)).text()]))).flat().join('\n');
            }, initial.name);
            assert.ok(!serialized.includes(privateLink) && !serialized.includes(sales[index]) && !serialized.includes(tgOrder[seller]));
            assert.ok(initial.urls.every(url => !/\/api\/|seller\.php|storefront\.php/.test(url)));
            await page.setViewportSize({ width: 390, height: 844 });
            await page.emulateMedia({ colorScheme: index === 0 ? 'dark' : 'light' });
            await context.setOffline(true);
            await expect(page.getByRole('heading', { name: 'ارتباط با فروشگاه قطع است' })).toBeVisible();
            await expect(page.locator('input[readonly]')).toHaveCount(0);
            assert.equal((await page.reload({ waitUntil: 'domcontentloaded' })).status(), 503);
            await expect(page.getByRole('heading', { name: 'ارتباط با فروشگاه قطع است' })).toBeVisible();
            await expect(page.locator('input[readonly]')).toHaveCount(0);
            if (screens) {
                await page.screenshot({ path: path.join(screens, seller + '-offline-390.png'), animations: 'disabled' });
            }
            await context.setOffline(false);
            await page.getByRole('button', { name: 'تلاش دوباره' }).click();
            await expect(page.getByRole('heading', { name: brand(seller) })).toBeVisible();

            const mini = await context.newPage();
            const proof = initData(shops[seller].botToken);
            await ready(mini, miniAppUrl(origin, seller, proof), brand(seller));
            await context.setOffline(true);
            assert.equal((await mini.reload({ waitUntil: 'domcontentloaded' })).status(), 503);
            await expect(mini.getByRole('heading', { name: 'ارتباط با فروشگاه قطع است' })).toBeVisible();
            await context.setOffline(false);
            await mini.getByRole('button', { name: 'تلاش دوباره' }).click();
            await expect(mini.getByRole('heading', { name: brand(seller) })).toBeVisible();
            const stale = initData(shops[seller].botToken, null, undefined, Math.floor(Date.now() / 1000) - 7200);
            await mini.goto(miniAppUrl(origin, seller, stale));
            await expect(mini.getByRole('heading', { name: 'فروشگاه در دسترس نیست' })).toBeVisible();
            await expect(mini.getByRole('heading', { name: brand(seller) })).toHaveCount(0);
            await mini.close();
        }

        const expanded = Buffer.concat([original, Buffer.from('\n.seller-store { --pwa-fixture-release: 2; }\n')]);
        fs.writeFileSync(asset, expanded);
        setAssetUnavailable(true);
        assert.equal(await updateState(page), 'redundant', 'A broken deployment must not activate a partial cache');
        assert.deepEqual(await cacheInventory(page), [initial]);
        setAssetUnavailable(false);
        assert.equal(await updateState(page), 'installed', 'The complete graph waits for the current client to close');
        await page.close();
        page = await context.newPage();
        await ready(page, webUrl('alpha'), brand('alpha'));
        await expect.poll(async () => (await cacheInventory(page)).map(cache => cache.name))
            .not.toContain(initial.name);
        const [updated] = await cacheInventory(page);
        assert.ok(updated && updated.name !== initial.name);
        assert.equal(await page.locator('.seller-store').evaluate(element =>
            getComputedStyle(element).getPropertyValue('--pwa-fixture-release').trim()), '2');

        fs.writeFileSync(asset, original);
        assert.equal(await updateState(page), 'installed', 'The previous complete release can be reinstalled');
        await page.close();
        page = await context.newPage();
        await ready(page, webUrl('beta'), brand('beta'));
        await expect.poll(() => cacheInventory(page)).toEqual([initial]);
        assert.equal(await page.evaluate(async () => (await caches.keys()).includes('fixture-unrelated')), true);
        await exerciseBotRename({ page, context, origin, shops, customer, initData, sales, tgOrder, webUrl, miniAppUrl,
            cacheInventory, withCatalog, notices, launchInstalled });
    } finally {
        setAssetUnavailable(false);
        fs.writeFileSync(asset, original);
        await context.close();
        try {
            for (const manifestId of installed) await installer.send('PWA.uninstall', { manifestId });
        } finally {
            await installer.detach();
        }
    }
    console.log('Storefront PWA: two Chromium installations and launches, public-only cache, offline recovery, failed install, upgrade and rollback passed.');
    console.log('Storefront mobile readiness, Chromium loopback HTTPS (no throttling): ' + JSON.stringify(observations));
}

module.exports = { exerciseStorefrontPwa };
