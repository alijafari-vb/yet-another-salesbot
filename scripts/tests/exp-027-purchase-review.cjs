'use strict';

const assert = require('node:assert/strict');
const { createServer } = require('node:http');
const { mkdir, readFile, writeFile } = require('node:fs/promises');
const { join } = require('node:path');
const { gzipSync } = require('node:zlib');
const { chromium } = require('playwright');

const apiPath = '/api/miniapp.php';
const reviewActions = new Set(['countries', 'categories', 'time_ranges', 'services', 'custom_price', 'purchase',
    'checkout_confirm', 'checkout_cancel', 'payment_methods', 'payment_init']);
const screenshots = process.env.EXP027_PURCHASE_SCREENSHOTS;
const summary = page => page.getByRole('heading', { name: 'خلاصهٔ سفارش', exact: true });
const proceed = page => page.locator('#do-purchase');
const quote = (price, extra = {}) => ({ price, price_per_gb: 10000, traffic_min: 1, traffic_max: 20,
    time_min: 7, time_max: 30, duration_pricing: false, ip_limit: 2, ...extra });

function reply(route, status, json) {
    return route.fulfill({ status, json });
}

async function phase(page, name) {
    await page.locator(`.purchase-review-action[data-phase="${name}"]`).waitFor({ state: 'attached' });
}

async function capture(page, name) {
    if (screenshots) await page.screenshot({ path: join(screenshots, `exp027-${name}.png`), animations: 'disabled', fullPage: true });
}

async function withBuyPage(browser, origin, handler, exercise) {
    const page = await browser.newPage({ viewport: { width: 390, height: 900 }, reducedMotion: 'reduce' });
    const trace = [];
    const errors = [];
    const outside = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin === origin) return route.continue();
        outside.push(url.origin);
        return route.abort();
    });
    await page.route('**/api/miniapp.php?*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        const query = Object.fromEntries(url.searchParams);
        if (reviewActions.has(query.actions)) {
            const method = request.method();
            const body = request.postDataJSON();
            assert.equal(url.pathname, apiPath);
            assert.equal(request.headers().authorization, 'Bearer buyer');
            trace.push({ method, query, body });
            if (query.actions === 'countries') return reply(route, 200, { status: true, obj: [
                { id: 'rb', name: 'ربکا', is_username: true, is_username_required: true, is_note: true, is_custom: true },
            ] });
            if (query.actions === 'services') return reply(route, 200, { status: true, obj: [
                { id: 'offer', name: 'طرح نمونه / Horizon', traffic_gb: 20, time_days: 60, price: 50000,
                    symbolic_limit_enabled: true, symbolic_limit_users: 2, hwid_limit_supported: true,
                    hwid_limit: 3, fx_quote: 'review-fixed-quote' },
            ] });
            const response = handler(query, body);
            if (response) return reply(route, ...(await response));
        }
        return route.continue();
    });
    try {
        await page.goto(`${origin}/?purchase-review=1#/buy`);
        await page.locator('[data-id="offer"]').waitFor();
        await page.evaluate(() => {
            const messages = [];
            const pending = [];
            window.Telegram.WebApp.showConfirm = (message, answer) => { messages.push(message); pending.push(answer); };
            window.reviewConfirm = { messages, pending };
        });
        await exercise(page, trace);
        assert.deepEqual(errors, []);
        assert.deepEqual(outside, []);
        return trace.map(entry => ({ ...entry, body: entry.body?.operation_id ? { ...entry.body, operation_id: '<operation>' } : entry.body }));
    } finally {
        await page.close();
    }
}

async function answer(page, count, value) {
    await page.waitForFunction(count => window.reviewConfirm.messages.length === count, count);
    const messages = await page.evaluate(value => {
        window.reviewConfirm.pending.shift()(value);
        return window.reviewConfirm.messages.slice();
    }, value);
    return messages.at(-1);
}

const actions = trace => trace.map(entry => entry.query.actions);
const purchaseBodies = trace => trace.filter(entry => entry.query.actions === 'purchase').map(entry => entry.body);

async function fillDetails(page) {
    await page.locator('#custom-username').fill(' blue-fox ');
    await page.locator('#custom-note').fill(' fixture note ');
    await page.locator('#buy-discount').fill(' SAVE10 ');
}

async function checkLayouts(page) {
    for (const width of [320, 390, 1024, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        for (const dir of ['rtl', 'ltr']) {
            for (const mode of ['light', 'dark']) {
                await page.evaluate(async ({ dir, mode }) => {
                    const { applyMode } = await import('/v1.3.5/theme.js?v=0.0.52');
                    document.documentElement.dir = dir;
                    applyMode(mode);
                    await document.fonts.ready;
                }, { dir, mode });
                const layout = await page.evaluate(() => {
                    const card = document.querySelector('.purchase-review');
                    const rect = card.getBoundingClientRect();
                    const body = card.querySelector('.purchase-review-body');
                    const estimate = card.querySelector('.purchase-review-estimate');
                    return { overflow: document.documentElement.scrollWidth > innerWidth, left: rect.left, right: rect.right,
                        inline: estimate.getBoundingClientRect().top < body.querySelector('dl').getBoundingClientRect().bottom,
                        theme: document.documentElement.dataset.theme, dir: getComputedStyle(card).direction };
                });
                assert.deepEqual([layout.overflow, layout.theme, layout.dir], [false, mode, dir]);
                assert.ok(layout.left >= 0 && layout.right <= width);
                assert.equal(layout.inline, width >= 1024, 'desktop estimate occupies its own column');
                assert.equal(await page.locator('#buy-price').textContent(), '50,000 تومان');
                if ((width === 390 || width === 1440) && dir === 'rtl') await capture(page, `${width}-${dir}-${mode}-review`);
            }
        }
    }
}

async function fixedJourney(browser, origin, baseline) {
    let purchases = 0;
    let markFirstPurchase;
    const firstPurchaseIntercepted = new Promise(resolve => { markFirstPurchase = resolve; });
    let releasePurchase;
    const firstPurchase = new Promise(resolve => {
        releasePurchase = () => resolve([409, { status: false, msg: 'قیمت تغییر کرد',
            obj: { code: 'price_changed', price: 57000, fx_quote: 'review-repriced-quote' } }]);
    });
    const checkout = { checkout_id: 'fixture-checkout', can_use_wallet: true, balance: 5000, final_price: 57000,
        use_wallet: { wallet_amount: 5000, external_amount: 52000 }, no_wallet: { wallet_amount: 0, external_amount: 57000 } };
    return withBuyPage(browser, origin, query => {
        if (query.actions === 'purchase' && ++purchases === 1) {
            markFirstPurchase();
            return firstPurchase;
        }
        if (query.actions === 'purchase') return [200, { status: true, requires_payment: true, requires_wallet_choice: true,
            username: 'blue-fox', price: 57000, balance: 5000, checkout }];
        if (query.actions === 'checkout_confirm') return [200, { status: true, obj: { checkout: {
            ...checkout, wallet_amount: 5000, external_amount: 52000,
        } } }];
    }, async (page, trace) => {
        await page.locator('[data-id="offer"]').click();
        await summary(page).waitFor();
        const reviewLoads = await page.evaluate(() => performance.getEntriesByType('resource').filter(entry =>
            new URL(entry.name).pathname === '/v1.3.5/purchase-review.js').length);
        assert.equal(reviewLoads, baseline ? 0 : 1);
        if (!baseline) {
            assert.equal(await page.locator('.purchase-review-heading p').textContent(), 'طرح نمونه / Horizon');
            assert.ok(await page.getByText('مبلغ برآوردی', { exact: true }).isVisible());
            await checkLayouts(page);
            await page.setViewportSize({ width: 390, height: 900 });
            // Return to the application default for the rest of the interaction.
            await page.evaluate(async () => {
                document.documentElement.dir = 'rtl';
                (await import('/v1.3.5/theme.js?v=0.0.52')).applyMode('dark');
            });
        }
        assert.deepEqual(actions(trace), ['countries', 'categories', 'time_ranges', 'services']);
        await page.locator('#back-btn').press('Enter');
        await page.locator('[data-id="offer"]').waitFor();
        assert.equal(await page.locator('#buy-step-title').evaluate(node => node === document.activeElement), true);
        await page.locator('[data-id="offer"]').press('Enter');
        await summary(page).waitFor();
        await fillDetails(page);
        await proceed(page).press('Enter');
        if (!baseline) {
            await phase(page, 'confirming');
            assert.equal(await proceed(page).getAttribute('aria-disabled'), 'true');
            await proceed(page).dispatchEvent('click');
            assert.equal(await page.evaluate(() => window.reviewConfirm.messages.length), 1);
        }
        assert.match(await answer(page, 1, false), /50,000 تومان/);
        assert.equal(purchaseBodies(trace).length, 0);
        await proceed(page).press('Enter');
        assert.match(await answer(page, 2, true), /50,000 تومان/);
        await firstPurchaseIntercepted;
        if (!baseline) {
            await phase(page, 'submitting');
            await proceed(page).dispatchEvent('click');
        }
        assert.equal(purchaseBodies(trace).length, 1);
        releasePurchase();
        await page.getByText('57,000 تومان', { exact: true }).first().waitFor();
        assert.equal(await page.locator('#buy-price').textContent(), '57,000 تومان');
        if (!baseline) {
            await phase(page, 'price-changed');
            assert.equal(await summary(page).evaluate(node => node === document.activeElement), true);
            assert.equal((await page.locator('#custom-username').inputValue()).trim(), 'blue-fox');
            assert.equal((await page.locator('#custom-note').inputValue()).trim(), 'fixture note');
            assert.equal((await page.locator('#buy-discount').inputValue()).trim(), 'SAVE10');
        }
        await fillDetails(page);
        await proceed(page).press('Enter');
        assert.match(await answer(page, 3, true), /57,000 تومان/);
        await page.locator('[data-ck="use"]').click();
        await page.locator('[data-ck="confirm"]').press('Enter');
        const payment = page.locator('.direct-checkout-heading h3');
        await payment.waitFor();
        if (!baseline) {
            await phase(page, 'payment');
            assert.equal(await proceed(page).isVisible(), false);
            assert.equal(await payment.evaluate(node => node === document.activeElement), true);
            await capture(page, '390-rtl-payment');
        }
        await page.locator('.direct-checkout [data-method="carttocart"]').click();
        await page.locator('#receipt-pick').waitFor();
        if (!baseline) {
            assert.equal(await page.locator('[data-payment-followup]').isVisible(), false);
            assert.equal(await page.locator('[data-payment-recovery] a[href*="#/watch/"]').count(), 0);
        }
        const [first, second] = purchaseBodies(trace);
        assert.match(first.operation_id, /^[0-9a-f]{32}$/);
        const expected = { actions: 'purchase', country_id: 'rb', service_id: 'offer', custom_username: 'blue-fox',
            custom_note: 'fixture note', discount_code: 'SAVE10', fx_quote: 'review-fixed-quote', operation_id: first.operation_id };
        assert.deepEqual(first, expected);
        assert.deepEqual(second, { ...expected, fx_quote: 'review-repriced-quote' });
        assert.deepEqual(actions(trace), ['countries', 'categories', 'time_ranges', 'services', 'services',
            'purchase', 'purchase', 'checkout_confirm', 'payment_methods', 'payment_init']);
        assert.deepEqual(trace.at(-3).body, { actions: 'checkout_confirm', checkout_id: 'fixture-checkout', choice: 'use',
            expected_wallet_amount: 5000, expected_external_amount: 52000 });
        assert.deepEqual(trace.at(-1).body, { actions: 'payment_init', method: 'carttocart', amount: 52000,
            purchase_username: 'blue-fox', checkout_id: 'fixture-checkout' });
        assert.equal(await page.evaluate(() => window.reviewConfirm.messages.length), 3);
    });
}

async function selectCustom(page) {
    await page.locator('[data-mode="custom"]').click();
    const select = page.locator('#pick-custom');
    await select.click();
    await summary(page).waitFor();
}

async function customJourney(browser, origin, baseline) {
    let reviewQuotes = 0;
    let rejectQuote;
    const initialError = new Promise(resolve => {
        rejectQuote = () => resolve([503, { status: false, msg: 'خطای آزمایشی دریافت قیمت' }]);
    });
    return withBuyPage(browser, origin, query => {
        if (query.actions !== 'custom_price') return;
        if (Object.hasOwn(query, 'discount_code')) {
            if (++reviewQuotes === 1) return initialError;
            return [200, { status: true, obj: quote(13500, { price_per_gb: 13500,
                duration_pricing: true, ip_limit: 4, fx_quote: 'review-custom-quote' }) }];
        }
        return [200, { status: true, obj: quote(Number(query.traffic_gb) * 10000, { fx_quote: 'builder-quote' }) }];
    }, async (page, trace) => {
        await selectCustom(page);
        assert.equal(await page.locator('#buy-price').textContent(), '10,000 تومان');
        await fillDetails(page);
        await Promise.all([
            page.waitForRequest(request => new URL(request.url()).searchParams.has('discount_code')),
            proceed(page).press('Enter'),
        ]);
        if (!baseline) {
            await phase(page, 'quoting');
            await proceed(page).dispatchEvent('click');
            assert.equal(trace.filter(entry => Object.hasOwn(entry.query, 'discount_code')).length, 1);
            await capture(page, '390-rtl-quoting');
        }
        rejectQuote();
        await page.getByText('خطای آزمایشی دریافت قیمت', { exact: true }).waitFor();
        assert.equal(purchaseBodies(trace).length, 0);
        assert.equal(await page.evaluate(() => window.reviewConfirm.messages.length), 0);
        if (!baseline) {
            await phase(page, 'quote-error');
            assert.equal(await proceed(page).textContent().then(text => text.trim()), 'تلاش دوباره');
            assert.equal(await proceed(page).evaluate(node => node === document.activeElement), true);
            await capture(page, '390-rtl-quote-error');
        }
        await proceed(page).press('Enter');
        await page.waitForFunction(() => window.reviewConfirm.messages.length === 1);
        assert.equal(await page.locator('#buy-price').textContent(), '13,500 تومان');
        if (!baseline) {
            assert.equal(await page.locator('[data-review-term="tariff"] dd').textContent(), '۱۳٬۵۰۰ تومان');
            assert.equal(await page.locator('[data-review-term="connections"] dd').textContent(), '۴');
        }
        assert.match(await answer(page, 1, true), /13,500 تومان[\s\S]+سقف IP هم‌زمان: ۴/);
        await page.locator('#ss-connection').waitFor();
        assert.equal(purchaseBodies(trace).length, 1);
        const [purchase] = purchaseBodies(trace);
        assert.match(purchase.operation_id, /^[0-9a-f]{32}$/);
        assert.deepEqual(purchase, { actions: 'purchase', country_id: 'rb', custom_service: { traffic_gb: 1, time_days: 7 },
            custom_username: 'blue-fox', custom_note: 'fixture note', discount_code: 'SAVE10', fx_quote: 'review-custom-quote',
            operation_id: purchase.operation_id });
        assert.deepEqual(actions(trace), ['countries', 'categories', 'time_ranges', 'services', 'custom_price', 'custom_price',
            'custom_price', 'custom_price', 'purchase']);
        const reprices = trace.filter(entry => Object.hasOwn(entry.query, 'discount_code'));
        assert.deepEqual(reprices.map(entry => entry.query), Array(2).fill({ actions: 'custom_price', country_id: 'rb',
            traffic_gb: '1', time_days: '7', discount_code: 'SAVE10' }));
    });
}

async function checkLeftReview(browser, origin) {
    let releaseQuote;
    const lateQuote = new Promise(resolve => {
        releaseQuote = () => resolve([200, { status: true, obj: quote(16000) }]);
    });
    await withBuyPage(browser, origin, query => {
        if (query.actions !== 'custom_price') return;
        if (Object.hasOwn(query, 'discount_code')) return lateQuote;
        return [200, { status: true, obj: quote(Number(query.traffic_gb) * 10000) }];
    }, async (page, trace) => {
        await selectCustom(page);
        await fillDetails(page);
        await proceed(page).press('Enter');
        await phase(page, 'quoting');
        await page.locator('#back-btn').press('Enter');
        await page.locator('[data-id="offer"]').waitFor();
        const completed = page.waitForResponse(response => new URL(response.url()).searchParams.has('discount_code'));
        releaseQuote();
        await (await completed).finished();
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        assert.equal(await page.evaluate(() => window.reviewConfirm.messages.length), 0);
        await page.locator('[data-id="offer"]').press('Enter');
        await fillDetails(page);
        await proceed(page).press('Enter');
        await phase(page, 'confirming');
        await page.locator('#back-btn').press('Enter');
        await answer(page, 1, true);
        await page.locator('[data-id="offer"]').waitFor();
        assert.equal(purchaseBodies(trace).length, 0);
        assert.equal(await summary(page).count(), 0);
    });
}

async function testPurchaseReview(browser, origin, baseline = false) {
    if (screenshots) await mkdir(screenshots, { recursive: true });
    const fixed = await fixedJourney(browser, origin, baseline);
    const custom = await customJourney(browser, origin, baseline);
    if (!baseline) await checkLeftReview(browser, origin);
    if (process.env.EXP027_PURCHASE_TRACE) await writeFile(process.env.EXP027_PURCHASE_TRACE, JSON.stringify({ fixed, custom }, null, 2));
    console.log(`EXP-027 ${baseline ? 'baseline' : 'candidate'} matched fixed and custom request contracts across ${fixed.length + custom.length} checkout API calls.`);
    if (!baseline) console.log('EXP-027 actual buy route passed 16 layouts, price updates, quote retry, keyboard focus, duplicate suppression and late navigation.');
}

async function testView() {
    const base = join(__dirname, '../..');
    const script = '/v1.3.5/purchase-review.js';
    const source = await readFile(join(base, 'app/assets', script));
    const bytes = gzipSync(source, { level: 9 }).length;
    assert.ok(bytes <= 2300, `purchase review module gzip budget: ${bytes}`);
    const assets = new Set([script, '/v1.3.5/utils.js', '/v1.3.5/icons.js', '/v1.3.5/theme.js',
        '/css/app.css', '/css/foundation-tokens.css']);
    const server = createServer(async (request, response) => {
        const path = new URL(request.url, 'http://127.0.0.1').pathname;
        const files = {
            '/': ['text/html', join(__dirname, 'fixtures/exp-027-purchase-review.html')],
        };
        if (assets.has(path)) files[path] = [path.endsWith('.js') ? 'text/javascript' : 'text/css', join(base, 'app/assets', path)];
        if (/^\/fonts\/Vazirmatn-(Regular|Medium|Bold)\.woff2$/.test(path)) files[path] = ['font/woff2', join(base, 'app', path)];
        if (!Object.hasOwn(files, path)) { response.writeHead(404).end(); return; }
        const [type, name] = files[path];
        try {
            const data = await readFile(name);
            response.writeHead(200, { 'Content-Type': type }).end(data);
        } catch { response.writeHead(404).end(); }
    });
    const origin = await new Promise((resolve, reject) => {
        server.once('error', reject);
        server.listen(0, '127.0.0.1', () => resolve(`http://127.0.0.1:${server.address().port}`));
    });
    let browser;
    try {
        browser = await chromium.launch(process.env.CHROMIUM_BIN ? { executablePath: process.env.CHROMIUM_BIN } : {});
        const page = await browser.newPage({ viewport: { width: 390, height: 900 } });
        const errors = [];
        const requests = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            requests.push({ origin: url.origin, path: url.pathname, method: route.request().method() });
            if (url.origin === origin) return route.continue();
            return route.abort();
        });
        await page.goto(origin);
        await summary(page).waitFor();
        assert.equal(await page.locator('.purchase-review-heading p').textContent(), 'طرح نمونه <b>Horizon</b>');
        assert.equal(await page.locator('.purchase-review-heading p b').count(), 0);
        assert.equal(await page.locator('.purchase-review-terms [hidden]').count(), 2);
        await page.evaluate(() => {
            window.purchaseReviewFixture.review.updateQuote({ estimate: '0 تومان', connections: '۴', tariff: '۱۲۳ تومان' });
            window.purchaseReviewFixture.review.setPhase('quote-error');
        });
        assert.equal(await page.locator('#buy-price').textContent(), '0 تومان');
        assert.equal(await page.locator('.purchase-review-terms [hidden]').count(), 0);
        assert.equal(await page.locator('[role="status"]').getAttribute('aria-atomic'), 'true');
        assert.equal(await proceed(page).getAttribute('aria-disabled'), 'false');
        await page.evaluate(() => window.purchaseReviewFixture.review.setPhase('quoting'));
        assert.equal(await proceed(page).getAttribute('aria-disabled'), 'true');
        const times = await page.evaluate(async () => {
            await document.fonts.ready;
            const durations = [];
            for (let run = 0; run < 30; run++) {
                const start = performance.now();
                const review = window.purchaseReviewFixture.mount();
                review.updateQuote({ estimate: '135,000 تومان', connections: '۴', tariff: '۱۳٬۵۰۰ تومان' });
                document.querySelector('.purchase-review').getBoundingClientRect();
                if (run >= 5) durations.push(performance.now() - start);
            }
            return durations.sort((a, b) => a - b);
        });
        assert.ok(times[12] <= 25, `purchase review render budget: ${times[12]} ms`);
        assert.deepEqual(errors, []);
        assert.ok(requests.every(request => request.origin === origin && request.method === 'GET'
            && (assets.has(request.path) || request.path === '/' || request.path.endsWith('.woff2'))));
        assert.equal(requests.filter(request => request.path === script).length, 1);
        console.log(`EXP-027 focused presentation passed, ${source.length} raw / ${bytes} gzip module bytes. 25 render/update/layout samples at 390px: median ${times[12].toFixed(2)} ms, p95 ${times[23].toFixed(2)} ms.`);
    } finally {
        await browser?.close();
        await new Promise(resolve => server.close(resolve));
    }
}

module.exports = { testPurchaseReview };
if (require.main === module) testView().catch(error => { console.error(error); process.exitCode = 1; });
