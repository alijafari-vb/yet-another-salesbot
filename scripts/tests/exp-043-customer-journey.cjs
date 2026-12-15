'use strict';

const assert = require('node:assert/strict');
const { mkdir } = require('node:fs/promises');
const { join } = require('node:path');

const username = 'fixture fox';
const orderId = 'service-1';
const paymentId = 'receipt /1';
const servicePath = `#/services/${encodeURIComponent(username)}/${orderId}`;
const paymentPath = `#/watch/${encodeURIComponent(paymentId)}`;
const offer = { id: 'fx-a', name: 'پلن نمونه', traffic_gb: 10, time_days: 30, price: 52000, fx_quote: 'authoritative-quote' };
const invoice = { id_invoice: orderId, username, status: 'active', Service_location: 'موقعیت آزمایشی' };
const service = { ...invoice, id: orderId, order_id: orderId, active: true, is_stock: true, panel_type: 'stock',
    product_name: offer.name, total_traffic_gb: 10, expiration_time: '۱۴۰۵/۱۰/۱۰', disabled_actions: [],
    service_output: [{ type: 'config', value: 'vless://synthetic' }], configs: ['vless://synthetic'] };
const defaults = {
    countries: [{ id: 'p1', name: 'موقعیت آزمایشی', is_username: false, is_custom: false }],
    categories: [], time_ranges: [], services: [offer],
    purchase: { status: true, success: true, service, order_id: orderId },
    user_info: { balance: 45000, count_order: 1, count_payment: 1, group_type: 'کاربر' },
    pending_payments: { pending: [{ order_id: paymentId, status: 'manual_review', amount: 52000, tracking_only: true }] },
    payment_status: { order_id: paymentId, payment_status: 'manual_review', operation_status: 'manual_review', method: 'carttocart', flow: 'direct_buy' },
    invoices: { items: [invoice], total: 1, page: 1, total_pages: 1, can_search_all: false },
    service,
    service_renew_options: { products: [{ code: 'r1', name: offer.name, price: 24000, volume_gb: 10, time_days: 30 }], show_price: true, balance: 50000 },
    service_renew_preview: { payable: 24000, text: 'پیش‌نمایش آزمایشی', blocked: false },
    service_renew_confirm: { kind: 'done', product: { code: 'r1' }, balance_after: 26000 },
    checkout_confirm: { checkout: { checkout_id: 'accepted-checkout', external_amount: 52000 } },
    checkout_cancel: {},
    crypto_cancel_invoice: {},
    crypto_currencies: { currencies: [] },
    payment_methods: { methods: [{ id: 'carttocart', label: 'کارت آزمایشی' }, { id: 'rialit', label: 'درگاه آزمایشی' }] },
    payment_init: { kind: 'manual', order_id: paymentId, amount: 52000 },
};
const ok = obj => ({ status: 200, json: { status: true, obj } });
const refusal = (status, obj = {}, msg = 'پیام آزمایشی') => ({ status, json: { status: false, msg, obj } });
const pay = { status: true, requires_payment: true, amount_due: 52000, price: 52000, balance: 0,
    checkout_id: 'accepted-checkout', order_id: orderId, username };
const byAction = (trace, action) => trace.filter(row => row.query.actions === action);
const hold = () => {
    let release;
    const promise = new Promise(resolve => { release = resolve; });
    return { promise, release };
};

async function fixture(browser, origin, variants, task, path = '#/buy', width = 390, expectedErrors = [], prepare) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce', serviceWorkers: 'block' });
    page.setDefaultTimeout(7500);
    const trace = [];
    const issues = [];
    page.on('pageerror', err => issues.push(err.message));
    await page.route('**/*', route => {
        if (new URL(route.request().url()).origin === origin) return route.continue();
        issues.push('Unexpected request outside fixture host');
        return route.abort();
    });
    await page.route('**/api/miniapp.php?*', async route => {
        const req = route.request();
        const url = new URL(req.url());
        const query = Object.fromEntries(url.searchParams);
        const contentType = req.headers()['content-type'] ?? '';
        const body = contentType.startsWith('multipart/form-data') ? req.postData() : req.postDataJSON();
        const action = query.actions;
        trace.push({ method: req.method(), query, body });
        if (url.pathname !== '/api/miniapp.php' || req.headers().authorization !== 'Bearer buyer' || !Object.hasOwn(defaults, action)) {
            issues.push(`Unexpected API call: ${req.method()} ${action}`);
            return route.fulfill(refusal(500));
        }
        const standard = action === 'purchase' ? { status: 200, json: defaults.purchase } : ok(defaults[action]);
        const variant = variants[action];
        try { return await route.fulfill(typeof variant === 'function' ? await variant(trace, body) : (variant ?? standard)); }
        catch (error) {
            if (!page.isClosed() && !/interception|closed|canceled|cancelled/i.test(error.message)) issues.push(error.message);
        }
    });
    try {
        await prepare?.(page);
        await page.goto(`${origin}/?experience-package=exp043${path}`);
        await page.evaluate(() => {
            window.confirmSteps = [];
            window.Telegram.WebApp.showConfirm = (message, answer) => window.confirmSteps.push({ message, answer });
        });
        await task(page, trace);
        assert.deepEqual(issues, expectedErrors);
        return trace.map(row => ({ ...row, body: row.body?.operation_id ? { ...row.body, operation_id: '<operation>' } : row.body }));
    } catch (error) {
        console.error('EXP-043 fixture', { hash: new URL(page.url()).hash, actions: trace.map(row => row.query.actions), issues });
        throw error;
    } finally { await page.close(); }
}

async function confirm(page, count, value = true) {
    await page.waitForFunction(count => window.confirmSteps.length === count, count);
    await page.evaluate(({ count, value }) => window.confirmSteps[count - 1].answer(value), { count, value });
}

async function go(page, hash) {
    await page.evaluate(path => { location.hash = path; }, hash);
}

async function fit(page, selector) {
    const target = page.locator(selector);
    await target.waitFor();
    assert.equal(await target.evaluate(node => node.scrollWidth <= node.clientWidth + 1
        && document.documentElement.scrollWidth <= innerWidth), true, selector);
}

async function lifecycle(browser, origin, layout, baseline) {
    const [width, direction, mode] = layout;
    return fixture(browser, origin, {}, async (page, trace) => {
        await page.evaluate(async ({ direction, mode }) => {
            document.documentElement.dir = direction;
            (await import('/v1.3.5/theme.js?v=0.0.52')).applyMode(mode);
        }, { direction, mode });
        await fit(page, '.buy-shell');
        await page.locator('[data-id="fx-a"]').press('Enter');
        await fit(page, '.purchase-review');
        if (process.env.EXP043_SCREENSHOTS && !baseline) {
            const folder = process.env.EXP043_SCREENSHOTS;
            await mkdir(folder, { recursive: true });
            await page.screenshot({ path: join(folder, `review-${width}-${direction}-${mode}.png`), fullPage: true });
        }
        await page.locator('#do-purchase').press('Enter');
        await confirm(page, 1);
        const detailLink = page.locator(`a[href="${servicePath}"]`).first();
        await detailLink.waitFor();
        await detailLink.press('Enter');
        await fit(page, '.service-detail-page');
        if (baseline) {
            const missingFormatter = page.waitForEvent('pageerror', { predicate: error => error.message === 'fmtDays is not defined' });
            await page.locator('[data-action="renew"]').press('Enter');
            await missingFormatter;
        } else {
            await page.locator('[data-action="renew"]').press('Enter');
            await page.locator('#renew-list [data-code="r1"]').press('Enter');
            const renew = page.locator('#rc-submit');
            await page.waitForFunction(() => document.querySelector('#rc-submit')?.disabled === false);
            await renew.press('Enter');
            await renew.dispatchEvent('click');
            assert.equal(await page.evaluate(() => window.confirmSteps.length), 2);
            await confirm(page, 2);
            await page.getByRole('heading', { name: 'اشتراک تمدید شد' }).waitFor();
            await page.locator('[data-renew-continue]').press('Enter');
            await page.locator('[data-action="renew"]').waitFor();
        }
        await page.locator('.sd-back').press('Enter');
        await page.locator(`.service-preview[href="${servicePath}"]`).waitFor();
        await go(page, '#/account');
        const row = page.locator(`.account-pending[href="${paymentPath}"]`);
        await row.press('Enter');
        await page.getByRole('heading', { name: 'نیازمند بررسی' }).waitFor();

        assert.deepEqual(trace.map(row => [row.method, row.query.actions]), [
            ['GET', 'countries'], ['GET', 'categories'], ['GET', 'time_ranges'], ['GET', 'services'], ['POST', 'purchase'],
            ['GET', 'service'], ['GET', 'service_renew_options'],
            ...(baseline ? [] : [['POST', 'service_renew_preview'], ['POST', 'service_renew_confirm'], ['GET', 'service']]),
            ['GET', 'invoices'], ['GET', 'user_info'], ['GET', 'pending_payments'], ['GET', 'payment_status'],
        ]);
        assert.deepEqual(byAction(trace, 'service').map(row => row.query.order_id), baseline ? [orderId] : [orderId, orderId]);
        assert.equal(byAction(trace, 'payment_status')[0].query.order_id, paymentId);
        assert.deepEqual({ ...byAction(trace, 'purchase')[0].body, operation_id: '<id>' },
            { actions: 'purchase', country_id: 'p1', service_id: offer.id, fx_quote: offer.fx_quote, operation_id: '<id>' });
        if (!baseline) assert.deepEqual({ ...byAction(trace, 'service_renew_confirm')[0].body, operation_id: '<id>' },
            { actions: 'service_renew_confirm', username, order_id: orderId, operation_id: '<id>', expected_price: 24000, product_code: 'r1' });
    }, '#/buy', width, baseline ? ['fmtDays is not defined'] : []);
}

async function recovery(browser, origin) {
    await fixture(browser, origin, { purchase: refusal(402) }, async (page, trace) => {
        await page.locator('[data-id="fx-a"]').click();
        await page.locator('#do-purchase').press('Enter');
        await confirm(page, 1, false);
        assert.equal(byAction(trace, 'purchase').length, 0);
        await page.locator('#do-purchase').press('Enter');
        await confirm(page, 2);
        await page.locator('[data-outcome="balance"] a[href="#/recharge"]').waitFor();
        assert.equal(new URL(page.url()).hash, '#/buy');
        assert.equal(byAction(trace, 'purchase').length, 1);
    });

    await fixture(browser, origin, { purchase: refusal(409, { code: 'price_changed', price: false }) }, async (page, trace) => {
        await page.locator('[data-id="fx-a"]').click();
        await page.locator('#do-purchase').press('Enter');
        await confirm(page, 1);
        await page.getByText('مبلغ جدید سفارش دریافت نشد.').waitFor();
        assert.equal(await page.locator('#buy-price').textContent(), '52,000 تومان');
        assert.equal(byAction(trace, 'purchase').length, 1);
    });

    const late = hold();
    const pending = hold();
    await fixture(browser, origin, { purchase: () => late.promise, pending_payments: () => pending.promise }, async (page, trace) => {
        await page.locator('[data-id="fx-a"]').click();
        await page.locator('#do-purchase').click();
        await confirm(page, 1);
        await page.waitForFunction(() => document.querySelector('#back-btn')?.disabled);
        await page.locator('#do-purchase').dispatchEvent('click');
        await go(page, '#/account');
        await page.locator('#account-body[aria-busy="true"]').waitFor();
        late.release(refusal(503, { operation_id: 'support-reference' }));
        pending.release(ok({ pending: [] }));
        await page.locator('.account-pending-results[data-state="empty"]').waitFor({ state: 'attached' });
        assert.equal(new URL(page.url()).hash, '#/account');
        assert.equal(await page.getByText('support-reference').count(), 0, 'Late purchase must not overwrite the account');
        await go(page, '#/buy');
        await page.locator('[data-outcome="unknown"]').waitFor();
        await page.reload();
        await page.locator('[data-outcome="unknown"]').waitFor();
        assert.equal(byAction(trace, 'purchase').length, 1);
        assert.equal(await page.locator('[data-outcome] a[href*="#/watch/"]').count(), 0);
    });

    for (const fail of [false, true]) {
        const result = hold();
        const paymentState = trace => ok({ order_id: paymentId, flow: 'direct_buy', payment_status: 'paid',
            is_service_ready: byAction(trace, 'payment_status').length >= 2,
            operation_status: byAction(trace, 'payment_status').length >= 2 ? 'applied' : 'processing', service });
        await fixture(browser, origin, { purchase: { status: 200, json: pay },
            payment_init: () => result.promise, payment_status: paymentState }, async (page, trace) => {
            await page.locator('[data-id="fx-a"]').click();
            await page.locator('#do-purchase').click();
            await confirm(page, 1);
            await page.locator('[data-method="carttocart"]').click();
            await page.locator('[data-method="rialit"]').dispatchEvent('click');
            result.release(fail ? refusal(503, { operation_id: 'payment-support' }) : ok(defaults.payment_init));
            await page.locator(`[data-outcome="${fail ? 'unknown' : 'pending'}"]`).waitFor();
            assert.deepEqual(byAction(trace, 'payment_init').map(row => row.body), [
                { actions: 'payment_init', method: 'carttocart', amount: 52000, purchase_username: username, checkout_id: 'accepted-checkout' },
            ]);
            if (fail) {
                assert.equal(await page.locator('[data-outcome] a[href*="#/watch/"]').count(), 0);
                assert.ok(await page.locator('[data-outcome]').getByText('payment-support').isVisible());
            } else {
                const follow = page.getByRole('button', { name: 'بررسی همین پرداخت' });
                await follow.click();
                await page.getByText('پرداخت تأیید شد. آماده‌شدن اشتراک هنوز تأیید نشده است.').waitFor();
                assert.equal(await page.locator('[data-ready-service]').isVisible(), false);
                await follow.click();
                await page.getByText('جزئیات همین اشتراک را ببینید.').waitFor();
                await page.locator(`[data-outcome="pending"] a[href="${paymentPath}"]`).press('Enter');
                await page.locator('[data-recovery="ready"]').waitFor();
                await page.reload();
                await page.locator('[data-recovery="ready"]').waitFor();
                await page.locator(`[data-ready-service][href="${servicePath}"]`).click();
                await fit(page, '.service-detail-page');
                assert.deepEqual(byAction(trace, 'payment_status').map(({ method, query }) => [method, query.order_id]),
                    Array.from({ length: 4 }, () => ['GET', paymentId]));
            }
        });
    }

    const wallet = { ...pay, requires_wallet_choice: true, checkout: {
        checkout_id: pay.checkout_id, final_price: 52000, recorded_balance: 0, available_balance: 0,
        can_use_wallet: false, no_wallet: { wallet_amount: 0, external_amount: 52000 },
    } };
    for (const cancel of [true, false]) {
        await fixture(browser, origin, { purchase: { status: 200, json: wallet }, checkout_confirm: refusal(503) }, async (page, trace) => {
            await page.locator('[data-id="fx-a"]').click();
            await page.locator('#do-purchase').click();
            await confirm(page, 1);
            if (cancel) {
                await page.locator('[data-ck="cancel"]').click();
                await page.locator('.purchase-review-action[data-phase="ready"]').waitFor();
                assert.deepEqual(byAction(trace, 'checkout_cancel').map(row => row.body), [
                    { actions: 'checkout_cancel', checkout_id: 'accepted-checkout' },
                ]);
            } else {
                await page.locator('[data-ck="none"]').click();
                const button = page.locator('[data-ck="confirm"]');
                await button.click();
                await page.locator('[data-outcome="unknown"]').waitFor();
                await page.locator('#do-purchase').dispatchEvent('click');
                assert.deepEqual(byAction(trace, 'checkout_confirm').map(row => row.body), [
                    { actions: 'checkout_confirm', checkout_id: 'accepted-checkout', choice: 'none',
                        expected_wallet_amount: 0, expected_external_amount: 52000 },
                ]);
            }
            assert.equal(byAction(trace, 'purchase').length, 1);
            assert.equal(byAction(trace, 'payment_init').length, 0);
        });
    }

    await fixture(browser, origin, { service_renew_confirm: refusal(503, { operation_id: 'renew-support' }) }, async (page, trace) => {
        await page.locator('[data-action="renew"]').click();
        await page.locator('[data-code="r1"]').click();
        await page.waitForFunction(() => document.querySelector('#rc-submit')?.disabled === false);
        await page.locator('#rc-submit').click();
        await page.locator('#rc-submit').dispatchEvent('click');
        await confirm(page, 1);
        await page.locator('[data-outcome="unknown"]').waitFor();
        await go(page, '#/services');
        await page.locator(`.service-preview[href="${servicePath}"]`).click();
        await page.locator('[data-action="renew"]').click();
        await page.locator('[data-outcome="unknown"]').waitFor();
        assert.equal(byAction(trace, 'service_renew_confirm').length, 1);
    }, servicePath);
}

async function emptyPaymentMethods(browser, origin) {
    await fixture(browser, origin, { purchase: { status: 200, json: pay }, payment_methods: ok({ methods: [] }) },
        async (page, trace) => {
            await page.locator('[data-id="fx-a"]').press('Enter');
            await page.locator('#do-purchase').press('Enter');
            await confirm(page, 1);
            const methods = page.locator('#inline-pay-list');
            await methods.getByRole('heading', { name: 'روش پرداختی فعال نیست' }).waitFor();
            assert.equal(await methods.getAttribute('aria-busy'), 'false');
            assert.equal(byAction(trace, 'payment_init').length, 0);
            await methods.getByRole('link', { name: 'پیگیری پرداخت‌ها' }).press('Enter');
            const title = page.getByRole('heading', { name: 'پیگیری پرداخت‌ها' });
            await title.waitFor();
            assert.equal(await title.evaluate(node => node === document.activeElement), true);
            assert.equal(byAction(trace, 'purchase').length, 1);
        });
}

async function readEvidence(browser, origin) {
    let invoices = 0;
    await fixture(browser, origin, { invoices: () => ++invoices === 1 ? refusal(503) : ok({ items: [], total: 0 }) }, async (page, trace) => {
        await page.locator('#services-retry').waitFor();
        assert.equal(await page.locator('.services-empty').count(), 0);
        await page.locator('#services-retry').press('Enter');
        await page.locator('.services-empty a[href="#/buy"]').waitFor();
        assert.deepEqual(byAction(trace, 'invoices').map(row => row.method), ['GET', 'GET']);
    }, '#/services');
}

async function searchRace(browser, origin) {
    const first = hold();
    const second = hold();
    await fixture(browser, origin, {
        invoices: (trace, body) => body?.q === 'older' ? first.promise : body?.q === 'newer' ? second.promise : ok(defaults.invoices),
    }, async (page, trace) => {
        await page.locator('.service-preview').waitFor();
        const search = page.locator('#services-search');
        for (const q of ['older', 'newer']) {
            const request = page.waitForRequest(req => req.method() === 'POST' && req.postDataJSON().q === q);
            await search.fill(q);
            await search.press('Enter');
            await request;
        }
        second.release(ok({ items: [{ ...invoice, display_username: 'latest fixture' }], total: 1 }));
        await page.getByText('latest fixture', { exact: true }).waitFor();
        const oldResponse = page.waitForResponse(response => response.request().postDataJSON()?.q === 'older');
        first.release(ok({ items: [{ ...invoice, display_username: 'older fixture' }], total: 1 }));
        await oldResponse;
        assert.equal(await page.getByText('older fixture', { exact: true }).count(), 0);
        assert.deepEqual(byAction(trace, 'invoices').map(row => row.method), ['GET', 'POST', 'POST']);
    }, '#/services');
}

async function testCustomerJourney(browser, origin, baseline = false) {
    const layouts = [[320, 'rtl', 'dark'], [390, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1440, 'rtl', 'light']];
    let first;
    for (const layout of layouts) {
        const trace = await lifecycle(browser, origin, layout, baseline);
        if (first) assert.deepEqual(trace, first);
        else first = trace;
    }
    console.log(`EXP-043 ${baseline ? 'base' : 'candidate'} parity ${JSON.stringify(first)}`);
    if (!baseline) {
        await recovery(browser, origin);
        await readEvidence(browser, origin);
        await emptyPaymentMethods(browser, origin);
        await searchRace(browser, origin);
        console.log('EXP-043 passed purchase and renewal recovery, strict wire trace, four layouts and delayed-list isolation.');
    }
}

module.exports = { testCustomerJourney, fixture, byAction, hold, ok, refusal, confirm, pay, servicePath };
