'use strict';

const assert = require('node:assert/strict');
const { createServer } = require('node:http');
const { mkdir, readFile } = require('node:fs/promises');
const { join } = require('node:path');
const { gzipSync } = require('node:zlib');
const { chromium } = require('playwright');

const fixture = '/scripts/tests/fixtures/exp-025-storefront.html';
const stylesheet = '/app/assets/css/storefront.css';
const moduleDirectory = '/app/assets/v1.3.5/storefront';
const assets = [stylesheet, `${moduleDirectory}/storefront-view.js`, `${moduleDirectory}/public-store-contract.js`];
const paths = [fixture, ...assets];
const repo = join(__dirname, '../..');
const screenshots = process.env.EXP025_STOREFRONT_SCREENSHOTS;
const types = { html: 'text/html', css: 'text/css', js: 'text/javascript' };

async function contrastSamples(page) {
    return page.evaluate(() => {
        function luminance(color) {
            const channels = color.match(/\d+/g).slice(0, 3).map(value => value / 255);
            return channels.map(value => value <= .04045 ? value / 12.92 : ((value + .055) / 1.055) ** 2.4)
                .reduce((sum, value, i) => sum + value * [.2126, .7152, .0722][i], 0);
        }
        function contrast(a, b) {
            const values = [luminance(a), luminance(b)].sort((first, second) => first - second);
            return (values[1] + .05) / (values[0] + .05);
        }
        const style = selector => getComputedStyle(document.querySelector(selector));
        const textPairs = [['.sf-hero h1', '.sf-hero'], ['.sf-short-label', '.sf-hero'], ['.sf-demo', '.sf-hero'],
            ['.sf-intro', '.sf-root'], ['.sf-label', '.sf-card'], ['.sf-description', '.sf-card'],
            ['.sf-price', '.sf-card'], ['.sf-currency', '.sf-card'], ['.sf-details summary', '.sf-card']];
        return {
            text: Math.min(...textPairs.map(([front, back]) => contrast(style(front).color, style(back).backgroundColor))),
            focus: contrast(style('.sf-details summary').outlineColor, style('.sf-card').backgroundColor),
            outline: style('.sf-details summary').outlineStyle,
        };
    });
}

async function checkLayouts(page) {
    let minText = Infinity;
    let minFocus = Infinity;
    for (const width of [320, 390, 1024, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        for (const key of ['juniper', 'sepidar']) {
            const rtl = key === 'sepidar';
            for (const mode of ['light', 'dark']) {
                await page.evaluate(({ key, mode }) => {
                    const data = structuredClone(window.storefrontFixture.snapshots[key]);
                    data.metadata.store.theme.mode = mode;
                    window.storefrontFixture.render(data);
                }, { key, mode });
                const frame = page.locator('.sf-root');
                assert.equal(await frame.getAttribute('lang'), rtl ? 'fa' : 'en');
                assert.equal(await frame.getAttribute('dir'), rtl ? 'rtl' : 'ltr');
                assert.equal(await frame.getAttribute('data-theme'), mode);
                assert.equal(await page.getByRole('heading', { level: 1 }).textContent(), rtl ? 'فروشگاه سپیدار' : 'Juniper Studio');
                assert.equal(await page.getByRole('region', { name: rtl ? 'طرح‌ها' : 'Plans' }).count(), 1);
                assert.equal(await frame.getByRole('list').getByRole('listitem').count(), 3);
                assert.equal(await page.getByRole('article').count(), 3);
                const prices = await page.locator('.sf-amount').allTextContents();
                assert.equal(prices[2], rtl ? '۹٬۲۲۳٬۳۷۲٬۰۳۶٬۸۵۴٬۷۷۵٬۸۰۷' : '9,007,199,254,740,993');
                assert.equal(await page.locator('.sf-currency').first().textContent(), rtl ? 'ریال' : 'IRR');
                assert.equal(await frame.getByRole('button', { name: /buy|خرید/i }).count(), 0);
                assert.equal(await frame.locator('a, input, form').count(), 0);

                await page.locator('[data-store="unavailable"]').focus();
                await page.keyboard.press('Tab');
                const summary = page.locator('.sf-details summary').first();
                assert.equal(await summary.getAttribute('aria-label'), rtl ? 'جزئیات طرح — دفتر شروع' : 'Plan details — Field Notes');
                assert.equal(await summary.evaluate(node => node === document.activeElement), true, 'summary is reached by Tab');
                const ratios = await contrastSamples(page);
                assert.ok(ratios.text >= 4.5, `text contrast: ${ratios.text}`);
                assert.ok(ratios.focus >= 3, `focus contrast: ${ratios.focus}`);
                assert.equal(ratios.outline, 'solid');
                minText = Math.min(minText, ratios.text);
                minFocus = Math.min(minFocus, ratios.focus);
                const layout = await page.evaluate(() => ({
                    scrollWidth: document.documentElement.scrollWidth,
                    cards: Array.from(document.querySelectorAll('.sf-card'), node => node.getBoundingClientRect().toJSON()),
                    summaryHeight: document.querySelector('.sf-details summary').getBoundingClientRect().height,
                }));
                assert.ok(layout.scrollWidth <= width);
                assert.ok(layout.cards.every(card => card.left >= 0 && card.right <= width));
                assert.ok(layout.summaryHeight >= 44);
                const [first, second, third] = layout.cards;
                if (width >= 1024) {
                    assert.equal(first.top, third.top);
                    assert.equal(first.left > second.left, rtl);
                } else {
                    assert.ok(first.top < second.top && second.top < third.top);
                }
                await page.keyboard.press('Enter');
                assert.equal(await page.locator('.sf-details[open]').count(), 1);
                assert.ok(await summary.locator('..').locator('p').isVisible());
                await page.keyboard.press('Space');
                assert.equal(await page.locator('.sf-details[open]').count(), 0);
                if (screenshots && (width === 390 || width === 1440)) {
                    await page.locator('.sf-root').screenshot({ path: join(screenshots, `exp025-${width}-${rtl ? 'rtl' : 'ltr'}-${mode}.png`) });
                }
            }
        }
    }
    return { minText, minFocus };
}

async function checkStoreSwitch(page) {
    const title = page.getByRole('heading', { level: 1 });
    const frame = page.locator('.sf-root');
    await page.locator('[data-store="sepidar"]').click();
    await page.locator('.sf-details summary').first().focus();
    await page.keyboard.press('Enter');
    await page.evaluate(() => {
        const { snapshots, render } = window.storefrontFixture;
        render({ ...snapshots.juniper, metadata: snapshots.sepidar.metadata });
    });
    assert.equal(await title.textContent(), 'Store unavailable');
    assert.equal(await title.evaluate(node => node === document.activeElement), true);
    assert.equal(await frame.getAttribute('data-state'), 'unavailable');
    assert.equal(await frame.getAttribute('data-theme'), 'light');
    assert.equal(await frame.evaluate(node => node.style.getPropertyValue('--sf-accent')), '');
    assert.equal(await page.locator('.sf-mark, .sf-card, .sf-catalog, details').count(), 0);
    assert.doesNotMatch(await frame.textContent(), /سپیدار|Juniper|دفتر شروع/);
    if (screenshots) await frame.screenshot({ path: join(screenshots, 'exp025-unavailable.png') });
    await page.locator('[data-store="juniper"]').click();
    assert.equal(await title.textContent(), 'Juniper Studio');
    assert.equal(await page.getByRole('article').count(), 3);
    await page.evaluate(() => {
        const { snapshots, render } = window.storefrontFixture;
        const next = structuredClone(snapshots.juniper);
        next.metadata.store.name = 'Juniper Studio New';
        next.metadata.store.brand_revision = 'r2';
        render(next);
    });
    assert.equal(await title.textContent(), 'Juniper Studio New');
    assert.equal(await page.locator('.sf-card').count(), 0, 'old catalog is cleared for a new revision of the same store');
    await page.locator('[data-store="unavailable"]').click();
    assert.equal(await page.locator('.sf-hero, .sf-card').count(), 0);
    assert.equal(await title.textContent(), 'Store unavailable');
    assert.equal(await page.locator('[data-store="unavailable"]').getAttribute('aria-pressed'), 'true');
}

async function checkContracts(page, approvedEnvelopes, sharedCases) {
    return page.evaluate(async ({ approvedEnvelopes: [envelope, unavailable], sharedCases }) => {
        const { snapshots, render } = window.storefrontFixture;
        const { readPublicStore, readDisplayOffers } = await import(`${location.origin}/app/assets/v1.3.5/storefront/public-store-contract.js`);
        const root = document.querySelector('#storefront');
        const source = snapshots.juniper;
        const require = (condition, name) => { if (!condition) throw new Error(name); };
        require(readPublicStore(envelope, 'opaque-demo')?.name === 'Demo', 'accepted example');
        require(readPublicStore(unavailable, 'opaque-demo') === null, 'accepted neutral example');
        const badMetadata = [
            input => { input.metadata.schema_version = 2; }, input => { input.metadata.schema_version = '1'; },
            input => { input.metadata.store = null; }, input => { input.metadata.state = 'draft'; },
            input => { input.metadata.store.schema_version = 1; }, input => { input.metadata.state = 'unavailable'; },
            input => { input.metadata.internal_id = 'private'; }, input => { input.expectedReference = undefined; },
            input => { input.expectedReference = 'JUNIPER-DEMO'; }, input => { input.expectedReference += '\n'; input.metadata.store.store_id += '\n'; },
            input => { input.metadata.store.locale = 'es'; }, input => { input.metadata.store.direction = 'rtl'; },
            input => { input.metadata.store.brand_revision = ''; }, input => { input.metadata.store.brand_revision = 'r\n'; },
            input => { input.metadata.store.logo.kind = 'url'; }, input => { input.metadata.store.logo.mark = 'x'.repeat(33); },
            input => { input.metadata.store.logo.url = 'https://example.invalid'; },
            input => { input.metadata.store.support = { url: 'https://example.invalid' }; },
            input => { input.metadata.store.theme.mode = 'auto'; }, input => { input.metadata.store.theme.accent = 'url(https://example.invalid)'; },
            input => { input.metadata.store.theme.accent = '#123456\n'; }, input => { input.metadata.store.name = '\u2002\u00a0'; },
            input => { input.metadata.store.name = 'س'.repeat(129); }, input => { input.metadata.store.name = '\ud800'; },
            input => { input.metadata.store.short_label = '\u0000Text'; }, input => { delete input.metadata.store.short_label; },
            input => { input.metadata.store.short_label = 'آ'.repeat(65); },
            input => { input.metadata.store.logo.mark = 'ی'.repeat(17); },
            input => { input.metadata.store.name = '<b>fixture</b>'; },
            input => { input.metadata.store.name = 'Open HTTPS://fixture.invalid'; },
            input => { input.metadata.store.short_label = '//fixture.invalid'; },
            input => { input.metadata.store.logo.mark = 'tel:123'; },
            input => { input.metadata.store.short_label = 'راهنما: tel:123'; },
            input => { input.metadata.store.logo.mark = 'ناحیهTEL:123'; },
            ...['http', 'https', 'ftp', 'file', 'mailto', 'data', 'javascript', 'tel', 'tg', 'vbscript'].map(scheme => (
                input => { input.metadata.store.name = `Fixture (${scheme.toUpperCase()}:example)`; }
            )),
        ];
        for (const [i, mutate] of badMetadata.entries()) {
            render(source);
            const input = structuredClone(source);
            mutate(input);
            render(input);
            require(root.querySelector('.sf-root').dataset.state === 'unavailable', `reject metadata ${i}`);
            require(root.querySelector('h1').textContent === 'Store unavailable', `neutral message ${i}`);
            require(!root.querySelector('.sf-hero, .sf-card, .sf-mark'), `clear stale metadata ${i}`);
            require(!root.querySelector('.sf-root').style.getPropertyValue('--sf-accent'), `clear stale accent ${i}`);
        }
        render({ expectedReference: 'unknown', metadata: { schema_version: 1, state: 'unavailable', store: null }, locale: 'fa' });
        require(root.querySelector('h1').textContent === 'فروشگاه در دسترس نیست', 'independent fallback locale');

        const fa = structuredClone(snapshots.sepidar);
        fa.metadata.store.name = 'آ'.repeat(128);
        fa.metadata.store.short_label = 'آ'.repeat(64);
        fa.metadata.store.logo.mark = 'ی'.repeat(16);
        render(fa);
        require(root.querySelector('h1').textContent === fa.metadata.store.name, 'Persian name at the UTF-8 byte limit');
        require(root.querySelector('.sf-short-label').textContent === fa.metadata.store.short_label, 'Persian label at the UTF-8 byte limit');
        require(root.querySelector('.sf-mark').textContent === fa.metadata.store.logo.mark, 'Persian mark at the UTF-8 byte limit');
        require(root.querySelectorAll('.sf-card').length === 3, 'valid boundary brand retains its bound catalog');

        const invalidAmounts = [9007199254740993, null, '', '-0', '00', '01', '+1', '1.0', '1e2', '۱', '1\n', ' 1',
            '9223372036854775808', '-9223372036854775808', '90071992547409930000'];
        const badOffers = [
            ...invalidAmounts.map(value => input => { input.offers.items[1].price.amount_minor = value; }),
            input => { input.offers.items[1].price.currency = 'IRT'; },
            input => { input.offers.items[1].price.currency_spec_version = '1'; },
            input => { input.offers.items[1].price.currency_spec_version = 2; },
            input => { input.offers.items[1].price.display_price = '1'; },
            input => { input.offers.items[1].url = 'https://example.invalid'; },
            input => { input.offers.items[1].description = '\t'; },
            input => { input.offers.items[1].details = ''; },
            input => { input.offers.items[1] = null; }, input => { input.offers.items = {}; },
            input => { input.offers.items = new Array(1); }, input => { input.offers = snapshots.sepidar.offers; },
            input => { input.offers.brand_revision = 'r0'; }, input => { delete input.offers; },
        ];
        for (const [i, mutate] of badOffers.entries()) {
            render(source);
            const input = structuredClone(source);
            mutate(input);
            render(input);
            require(root.querySelector('h1').textContent === 'Juniper Studio', `brand survives invalid offer batch ${i}`);
            require(!root.querySelector('.sf-card'), `reject entire malformed or stale batch ${i}`);
            require(root.querySelector('.sf-message').textContent === 'The sample plans are unavailable.', `invalid batch message ${i}`);
        }
        const noOffers = structuredClone(source);
        noOffers.offers.items = [];
        render(noOffers);
        require(root.querySelector('.sf-message').textContent === 'There are no sample plans for this store.', 'valid empty batch');

        const exact = structuredClone(source);
        exact.metadata.store.name = 'Hotel: Atlas & Co. / Studio';
        exact.metadata.store.short_label = null;
        exact.metadata.store.brand_revision = exact.offers.brand_revision = 'R'.repeat(128);
        exact.offers.items[0].name = '<svg onload=alert(1)>';
        exact.offers.items[0].price.amount_minor = '-9223372036854775807';
        exact.offers.items[1].price.amount_minor = '0';
        exact.offers.items[2].price.amount_minor = '9223372036854775807';
        render(exact);
        require(root.querySelector('h1').textContent === exact.metadata.store.name, 'English brand punctuation is preserved');
        require(root.querySelector('h3').textContent === exact.offers.items[0].name, 'offer markup rendered as text');
        require(!root.querySelector('img, svg, script, .sf-short-label'), 'no HTML or null short label');
        const output = [...root.querySelectorAll('.sf-amount')].map(node => node.textContent);
        require(JSON.stringify(output) === JSON.stringify(['-9,223,372,036,854,775,807', '0', '9,223,372,036,854,775,807']), 'exact signed boundary and zero');

        const mount = document.createElement('div');
        document.body.append(mount);
        const { renderStorefront } = await import(`${location.origin}/app/assets/v1.3.5/storefront/storefront-view.js`);
        renderStorefront(mount, snapshots.sepidar);
        require(root.querySelector('h1').textContent === exact.metadata.store.name, 'mounts render independently');
        require(mount.querySelector('h1').textContent === 'فروشگاه سپیدار', 'second mount');
        mount.remove();

        if (sharedCases) {
            for (const [i, [metadata, valid]] of sharedCases.StorePublicEnvelope.entries()) {
                const store = readPublicStore(metadata, metadata.store?.store_id ?? 'opaque-demo');
                require(Boolean(store) === (valid && metadata.state === 'available'), `shared StorePublic case ${i + 1}`);
            }
            const batch = structuredClone(source.offers);
            batch.items = [batch.items[0]];
            for (const [i, [money, valid]] of sharedCases.Money.entries()) {
                batch.items[0].price = money;
                require(Boolean(readDisplayOffers(batch, source.metadata.store)) === valid, `shared Money case ${i + 1}`);
            }
        }
        return { rejectedMetadata: badMetadata.length, rejectedCatalogs: badOffers.length };
    }, { approvedEnvelopes, sharedCases });
}

async function measure(page) {
    await page.setViewportSize({ width: 390, height: 900 });
    const times = await page.evaluate(() => {
        const { snapshots, render } = window.storefrontFixture;
        const input = structuredClone(snapshots.sepidar);
        input.offers.items = Array.from({ length: 24 }, (_, i) => ({ ...input.offers.items[i % 3], name: `طرح نمونه ${i + 1}` }));
        const baseline = snapshots.juniper;
        for (let i = 0; i < 5; i++) render(input);
        return Array.from({ length: 25 }, () => {
            render(baseline);
            const start = performance.now();
            render(input);
            document.querySelector('.sf-grid').getBoundingClientRect();
            return performance.now() - start;
        }).sort((a, b) => a - b);
    });
    assert.ok(times[12] <= 100, `24-card render/layout fixture median ${times[12]} ms`);
    return { median: times[12], p95: times[23] };
}

async function run() {
    if (screenshots) await mkdir(screenshots, { recursive: true });
    const files = new Map(await Promise.all(paths.map(async path => [path, await readFile(join(repo, path))])));
    const decision = await readFile(join(repo, 'docs/coordination/decisions/accepted/ARCHITECTURE-001.md'), 'utf8');
    const approval = decision.match(/envelope exactly (\{[^\n]+?\}) or neutral (\{[^\n]+?\})\./);
    assert.ok(approval, 'accepted metadata example is present');
    const approvedEnvelopes = approval.slice(1).map(example => JSON.parse(example));
    const sharedCases = process.env.EXP025_SHARED_CASES
        ? JSON.parse(await readFile(process.env.EXP025_SHARED_CASES, 'utf8')) : null;
    const raw = assets.reduce((total, path) => total + files.get(path).length, 0);
    const gzip = assets.reduce((total, path) => total + gzipSync(files.get(path), { level: 9 }).length, 0);
    assert.ok(gzip <= 8192, `standalone component gzip budget exceeded: ${gzip}`);

    const server = createServer((request, response) => {
        const body = files.get(request.url);
        if (request.method !== 'GET' || !body) { response.writeHead(404).end(); return; }
        response.writeHead(200, { 'Content-Type': `${types[request.url.split('.').at(-1)]}; charset=utf-8` }).end(body);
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
            const url = new URL(route.request().url());
            requests.push(`${url.origin}${url.pathname}`);
            if (url.origin === origin && paths.includes(url.pathname) && route.request().method() === 'GET') await route.continue();
            else await route.abort();
        });
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        page.on('websocket', socket => errors.push(socket.url()));
        await page.goto(`${origin}${fixture}`);
        await page.getByRole('heading', { level: 1, name: 'Juniper Studio' }).waitFor();
        const counts = await checkContracts(page, approvedEnvelopes, sharedCases);
        const contrast = await checkLayouts(page);
        await checkStoreSwitch(page);
        const render = await measure(page);
        assert.deepEqual(errors, []);
        assert.deepEqual(requests.sort(), paths.map(path => `${origin}${path}`).sort());
        const storage = await context.storageState({ indexedDB: true });
        assert.deepEqual(storage.cookies, []);
        assert.deepEqual(storage.origins, []);
        assert.equal(await page.evaluate(() => sessionStorage.length), 0);
        console.log(`EXP-025 passed 16 layouts, keyboard and stale state, ${counts.rejectedMetadata} rejected metadata and ${counts.rejectedCatalogs} rejected catalog inputs.`);
        if (sharedCases) console.log(`EXP-025 shared REL-025 fixtures passed: ${sharedCases.StorePublicEnvelope.length} StorePublic and ${sharedCases.Money.length} Money.`);
        console.log(`EXP-025 ${raw} raw / ${gzip} gzip component bytes, 4 static requests, 0 runtime data requests. Minimum text ${contrast.minText.toFixed(2)}:1, focus ${contrast.minFocus.toFixed(2)}:1.`);
        console.log(`EXP-025 24 cards, 25 samples at 390px, render with forced layout: median ${render.median.toFixed(2)} ms, p95 ${render.p95.toFixed(2)} ms.`);
    } finally {
        await browser?.close();
        await new Promise(resolve => server.close(resolve));
    }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
