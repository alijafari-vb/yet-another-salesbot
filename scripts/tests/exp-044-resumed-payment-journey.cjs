'use strict';

const assert = require('node:assert/strict');
const { mkdir, writeFile } = require('node:fs/promises');
const { join } = require('node:path');
const { fixture, byAction, hold, ok, refusal } = require('./exp-043-customer-journey.cjs');

const paymentId = 'gateway / 40%#🧪';
const orderId = 'service / 71%#🧪';
const username = 'اشتراک / owner%#🧪';
const path = `#/watch/${encodeURIComponent(paymentId)}`;
const detail = `#/services/${encodeURIComponent(username)}/${encodeURIComponent(orderId)}`;
const service = { order_id: orderId, id: orderId, id_invoice: orderId, username, active: true, is_stock: true,
    panel_type: 'stock', product_name: 'پلن نمونه', total_traffic_gb: 10, disabled_actions: [] };
const waiting = { order_id: paymentId, flow: 'direct_buy', operation_status: 'pending', payment_status: 'pending',
    method: 'abangateway', amount: 24000 };
const paid = { ...waiting, payment_status: 'paid', operation_status: 'processing', is_service_ready: false };
const ready = { ...paid, operation_status: 'applied', is_service_ready: true, service };
const status = (trace, values) => ok(values[Math.min(byAction(trace, 'payment_status').length - 1, values.length - 1)]);
const result = (page, kind) => page.locator(`[data-recovery="${kind}"]`);
const currentWatcher = page => page.locator('.watch-card');
const watchLabel = page => page.locator('#watch-subtitle');
const statusCalls = trace => byAction(trace, 'payment_status');
const focus = locator => locator.evaluate(el => document.activeElement === el);
const storage = page => page.evaluate(() => ({
    persistent: Object.fromEntries(Object.entries(localStorage)),
    session: Object.fromEntries(Object.entries(sessionStorage)),
}));

async function clock(page) {
    await page.clock.install({ time: new Date('2026-12-14T05:00:00Z') });
    await page.clock.pauseAt(new Date('2026-12-14T05:00:01Z'));
}

async function go(page, hash) {
    await page.evaluate(hash => { location.hash = hash; }, hash);
}

async function waitForStatusCalls(trace, count) {
    const until = Date.now() + 5000;
    while (statusCalls(trace).length < count && Date.now() < until) {
        await new Promise(resolve => setTimeout(resolve, 10));
    }
    assert.equal(statusCalls(trace).length, count, 'number of status reads');
}

async function assertExact(readyPanel) {
    assert.equal(await readyPanel.locator('[data-ready-service]').getAttribute('href'), detail);
    assert.equal(await readyPanel.locator('.payment-result-tracking bdi').textContent(), paymentId);
    assert.ok(await readyPanel.locator('.payment-recovery-evidence').isVisible());
}

async function direct(browser, origin, layout, baseline) {
    const [width, direction, mode] = layout;
    const observed = [];
    let requests;
    const tally = () => ({
        total: observed.length,
        api: observed.filter(path => path === '/api/miniapp.php').length,
    });
    const trace = await fixture(browser, origin, {
        payment_status: trace => status(trace, [waiting, paid, ready]),
        service: ok(service),
    }, async (page, trace) => {
        await page.evaluate(async ({ dir, mode }) => {
            document.documentElement.dir = dir;
            (await import('/v1.3.5/theme.js?v=0.0.52')).applyMode(mode);
        }, { dir: direction, mode });
        if (baseline) {
            await page.getByRole('heading', { name: 'شارژ کیف پول موفق' }).waitFor();
            assert.match(await page.locator('.payment-outcome').innerText(), /24,000/);
            assert.equal(await page.locator(`a[href="${detail}"]`).count(), 0);
            assert.equal(statusCalls(trace).length, 2);
            requests = tally();
            return;
        }
        await page.getByText('آماده‌شدن اشتراک هنوز تأیید نشده است.', { exact: false }).waitFor();
        assert.equal(await page.locator('[data-ready-service], #watch-cancel, #watch-reopen').count(), 0);
        await page.evaluate(async () => {
            const { startGatewayWatch } = await import('/v1.3.5/pages/gateway-watch.js?v=9');
            startGatewayWatch(document.createElement('div'), { orderId: 'detached-prior-order' });
        });
        const initialStorage = await storage(page);
        await page.clock.runFor(4500);
        assert.equal(statusCalls(trace).length, 2);
        await page.clock.runFor(500);
        const panel = result(page, 'ready');
        await panel.waitFor();
        await assertExact(panel);
        assert.equal(await focus(panel.locator('h2')), true);
        const sizes = await panel.evaluate(el => ({
            scroll: el.scrollWidth, client: el.clientWidth, page: document.documentElement.scrollWidth, viewport: innerWidth,
        }));
        assert.ok(sizes.scroll <= sizes.client + 1 && sizes.page <= sizes.viewport, JSON.stringify(sizes));
        await page.keyboard.press('Tab');
        assert.equal(await focus(panel.locator('[data-ready-service]')), true);
        assert.ok(await panel.locator('[data-ready-service]').evaluate(el => el.matches(':focus-visible')));
        assert.deepEqual(await storage(page), initialStorage);
        requests = tally();
        if (process.env.EXP044_RESUME_SCREENSHOTS) {
            const folder = process.env.EXP044_RESUME_SCREENSHOTS;
            await mkdir(folder, { recursive: true });
            await page.screenshot({ path: join(folder, `payment-ready-${width}-${direction}-${mode}.png`), fullPage: true });
        }
        await page.reload();
        await assertExact(result(page, 'ready'));
        assert.equal(statusCalls(trace).length, 4);
        await page.locator('[data-ready-service]').press('Enter');
        await page.locator('.service-detail-page h1').waitFor();
        assert.deepEqual(byAction(trace, 'service').map(row => row.query), [{ actions: 'service', username, order_id: orderId }]);
        await page.locator('.sd-back').press('Enter');
        await page.locator('.service-preview').waitFor();
    }, path, width, [], async page => {
        page.on('request', request => observed.push(new URL(request.url()).pathname));
        await clock(page);
    });
    assert.ok(trace.every(row => row.method === 'GET'));
    assert.deepEqual(statusCalls(trace).map(row => row.query.order_id), Array(baseline ? 2 : 4).fill(paymentId));
    return { trace, requests };
}

async function recharge(browser, origin, baseline) {
    const states = [waiting, paid].map(obj => ({ ...obj, flow: 'recharge', operation_status: null }));
    return fixture(browser, origin, { payment_status: trace => status(trace, states) }, async (page, trace) => {
        const panel = baseline ? page.locator('.payment-outcome[data-outcome="success"]') : result(page, 'recharged');
        await panel.getByText(/24,000 تومان/).waitFor();
        assert.equal(await panel.locator('[data-ready-service]').count(), 0);
        assert.deepEqual(statusCalls(trace).map(row => row.query.order_id), [paymentId, paymentId]);
        assert.equal(trace.length, 2);
    }, path, 390, [], clock);
}

async function crypto(browser, origin) {
    const base = { ...ready, method: 'arze digital offline' };
    const states = [{ ...base, crypto_delivery_pending: true }, { ...base, crypto_delivery_pending: true }, base];
    await fixture(browser, origin, { payment_status: trace => status(trace, states) }, async (page, trace) => {
        await page.getByRole('heading', { name: /ارز آفلاین/ }).waitFor();
        await waitForStatusCalls(trace, 2);
        assert.match(await watchLabel(page).textContent(), /هنوز تأیید نشده/);
        assert.equal(await page.locator('[data-ready-service], #watch-cancel').count(), 0);
        await page.clock.runFor(5000);
        await assertExact(result(page, 'ready'));
        assert.equal(trace.length, 3);
    }, path, 390, [], clock);
}

async function renewal(browser, origin, gateway) {
    const url = 'https://gateway.invalid/recovery';
    const method = gateway ? 'abangateway' : 'carttocart';
    const context = { flow: 'pending_action', pending_action: 'getextenduser', method };
    const states = [waiting, { ...paid, operation_status: 'pending' }, ready].map(entry => ({ ...entry, ...context }));
    await fixture(browser, origin, {
        service: ok(service),
        service_renew_confirm: ok({ kind: 'requires_payment', checkout_id: 'accepted-checkout', amount_due: 24000, username, order_id: orderId }),
        payment_methods: ok({ methods: [{ id: method, label: 'درگاه آزمایشی' }] }),
        payment_init: ok({ kind: gateway ? 'url' : 'manual', order_id: paymentId, amount: 24000, ...(gateway ? { url } : {}) }),
        payment_status: trace => status(trace, states),
    }, async (page, trace) => {
        await page.locator('[data-action="renew"]').press('Enter');
        await page.locator('#renew-list [data-code="r1"]').press('Enter');
        await page.locator('#rc-submit:enabled').press('Enter');
        assert.equal(await page.evaluate(() => window.confirmSteps.length), 1);
        await page.evaluate(() => window.confirmSteps[0].answer(true));
        await page.evaluate(() => {
            window.openedGateway = [];
            window.Telegram.WebApp.openLink = url => window.openedGateway.push(url);
        });
        await page.locator(`#renew-pay-list [data-method="${method}"]`).press('Enter');
        if (!gateway) await page.locator(`[data-payment-recovery] a[href="${path}"]`).press('Enter');
        await page.getByText('اجرای درخواست اشتراک هنوز تأیید نشده است.', { exact: false }).waitFor();
        assert.equal(await page.locator('[data-ready-service]').count(), 0);
        assert.deepEqual(await page.evaluate(() => window.openedGateway), gateway ? [url] : []);
        await page.reload();
        const panel = result(page, 'applied');
        await assertExact(panel);
        await panel.locator('[data-ready-service]').press('Enter');
        await page.locator('.service-detail-page h1').waitFor();
        const writes = trace.filter(row => row.method !== 'GET');
        assert.deepEqual(writes.map(row => row.query.actions), ['service_renew_preview', 'service_renew_confirm', 'payment_init']);
        assert.deepEqual(writes[2].body, { actions: 'payment_init', method, amount: 24000,
            renew_username: username, checkout_id: 'accepted-checkout' });
        assert.deepEqual(statusCalls(trace).map(row => row.query.order_id), [paymentId, paymentId, paymentId]);
    }, detail, 390, [], clock);
}

async function linkedGateways(browser, origin) {
    for (const method of ['rialit', 'tetraminator']) {
        const states = [
            { ...waiting, method, [method]: { awaiting_result: true, link_available: false } },
            { ...ready, method, [method]: { fulfillment_done: false, link_available: false } },
            { ...ready, method, [method]: { fulfillment_done: true, link_available: false } },
        ];
        await fixture(browser, origin, { payment_status: trace => status(trace, states) }, async (page, trace) => {
            await page.getByText('آماده‌شدن اشتراک هنوز تأیید نشده است.', { exact: false }).waitFor();
            assert.equal(statusCalls(trace).length, 2);
            await page.clock.runFor(59000);
            assert.equal(statusCalls(trace).length, 2);
            await page.clock.runFor(1000);
            await assertExact(result(page, 'ready'));
            assert.equal(trace.length, 3);
        }, path, 390, [], clock);
    }
}

async function cardReentry(browser, origin) {
    const verify = { state: 'open', verify_status: 'waiting', payable_rial: 240031, principal_toman: 24000,
        expires_at: 1797225300, receipt_after: 1797224500, server_now: 1797224401 };
    const response = { ...waiting, method: 'cart to cart', payment_status: 'Unpaid', verify };
    const init = hold();
    await fixture(browser, origin, {
        payment_status: ok(response),
        payment_init: () => init.promise,
    }, async (page, trace) => {
        const button = () => page.getByRole('button', { name: 'ادامهٔ پرداخت کارت‌به‌کارت' });
        await button().waitFor();
        await page.reload();
        await button().waitFor();
        assert.equal(byAction(trace, 'payment_init').length, 0);
        await button().evaluate(el => { el.click(); el.click(); });
        init.release(ok({ kind: 'carttocart', order_id: paymentId, verify, amount: 24000,
            card_number: '0000000000000000', name_card: 'کارت آزمایشی' }));
        await page.locator('.verify-payment-page [data-sbv-status]').waitFor();
        assert.deepEqual(byAction(trace, 'payment_init').map(row => row.body), [
            { actions: 'payment_init', method: 'carttocart', resume_order_id: paymentId },
        ]);
        assert.ok(statusCalls(trace).every(row => row.query.order_id === paymentId));
    }, path, 390, [], clock);
}

async function accountRecovery(browser, origin) {
    const late = hold();
    await fixture(browser, origin, {
        pending_payments: ok({ pending: [{ order_id: paymentId, status: 'pending', amount: 24000 }] }),
        payment_status: trace => statusCalls(trace).length === 1 ? late.promise : ok({ ...ready, payment_status: 'cancelled' }),
    }, async (page, trace) => {
        const row = page.locator(`.account-pending[href="${path}"]`);
        await row.press('Enter');
        await waitForStatusCalls(trace, 1);
        late.release(refusal(503));
        const failed = result(page, 'unavailable');
        await failed.waitFor();
        const retry = failed.getByRole('button', { name: 'بررسی دوباره' });
        await retry.evaluate(button => { button.click(); button.click(); });
        const canceled = result(page, 'canceled');
        await canceled.waitFor();
        assert.equal(await canceled.locator('[data-ready-service], [href="#/recharge"], button').count(), 0);
        await canceled.getByRole('link', { name: 'بازگشت به حساب' }).press('Enter');
        await row.waitFor();
        assert.deepEqual(statusCalls(trace).map(row => row.query.order_id), [paymentId, paymentId]);
        assert.ok(trace.every(row => row.method === 'GET'));
    }, '#/account');
}

async function conservativeEvidence(browser, origin) {
    const cases = [
        [{ ...ready, flow: 'unexpected', gateway_url: 'https://external.invalid/' }, 'unknown'],
        [{ ...ready, order_id: 'different' }, 'unknown'],
        [{ ...paid, payment_status: 'manual_review', operation_status: 'manual_review' }, 'review'],
        [{ ...paid, operation_status: 'wallet_credit' }, 'wallet-credit'],
        [{ ...paid, operation_status: 'failed' }, 'failed'],
        [{ ...paid, fulfillment: { outcome: 'refunded' } }, 'refunded'],
        [{ ...ready, flow: 'pending_action', service: { ...service, order_id: '', id: orderId } }, 'applied'],
        [{ ...ready, payment_status: 'reject', reason: '<strong>fixture</strong>' }, 'rejected'],
    ];
    for (const [response, kind] of cases) {
        await fixture(browser, origin, { payment_status: ok(response) }, async (page, trace) => {
            const panel = result(page, kind);
            await panel.waitFor();
            assert.equal(await page.locator('[data-ready-service], #watch-reopen, #watch-cancel').count(), 0);
            if (kind === 'rejected') {
                assert.equal(await panel.locator('.muted').textContent(), response.reason);
                assert.equal(await panel.locator('strong').count(), 0);
            }
            await page.clock.runFor(10000);
            assert.equal(trace.length, 1, kind);
        }, path, 390, [], clock);
    }
}

async function staleAndUncertain(browser, origin) {
    for (const change of ['route', 'session']) {
        const late = hold();
        await fixture(browser, origin, {
            payment_status: trace => statusCalls(trace).length === 1 ? ok(waiting) : late.promise,
        }, async (page, trace) => {
            await currentWatcher(page).waitFor();
            await waitForStatusCalls(trace, 2);
            if (change === 'route') {
                await go(page, '#/account');
                await page.locator('.account-pending').waitFor();
            } else {
                await page.evaluate(async () => (await import('/v1.3.5/state.js')).setToken('buyer'));
            }
            late.release(ok(ready));
            if (change === 'session') await result(page, 'session-changed').waitFor();
            await page.clock.runFor(10000);
            assert.equal(await page.locator('[data-ready-service]').count(), 0);
            assert.equal(statusCalls(trace).length, 2);
        }, path, 390, [], clock);
    }

    const cancel = hold();
    await fixture(browser, origin, {
        payment_status: ok(waiting),
        crypto_cancel_invoice: () => cancel.promise,
    }, async (page, trace) => {
        const action = page.locator('#watch-cancel');
        await action.evaluate(button => { button.click(); button.click(); });
        cancel.release(refusal(503));
        await result(page, 'unknown').getByRole('heading', { name: 'نتیجهٔ لغو مشخص نیست' }).waitFor();
        assert.equal(await page.locator('#watch-cancel').count(), 0);
        await page.clock.runFor(10000);
        const writes = byAction(trace, 'crypto_cancel_invoice');
        assert.equal(writes.length, 1);
        assert.deepEqual(writes[0].body, { actions: 'crypto_cancel_invoice', order_id: paymentId });
    }, path, 390, [], clock);

    await fixture(browser, origin, {
        payment_status: ok({ ...waiting, method: 'rialit' }),
        crypto_cancel_invoice: ok({ kind: 'cancelled' }),
    }, async (page, trace) => {
        const cancel = page.locator('#watch-cancel');
        await cancel.evaluate(button => { button.click(); button.click(); });
        assert.equal(await page.evaluate(() => window.confirmSteps.length), 1);
        await page.evaluate(() => window.confirmSteps[0].answer(true));
        await page.locator('.account-pending').waitFor();
        assert.equal(new URL(page.url()).hash, '#/account');
        assert.deepEqual(byAction(trace, 'crypto_cancel_invoice').map(row => row.body), [
            { actions: 'crypto_cancel_invoice', order_id: paymentId },
        ]);
    }, path, 390, [], clock);

    await fixture(browser, origin, { payment_status: ok({ ...waiting, method: 'rialit' }) }, async (page, trace) => {
        await page.locator('#watch-cancel').press('Enter');
        assert.equal(await page.evaluate(() => window.confirmSteps.length), 1);
        await page.evaluate(async () => {
            (await import('/v1.3.5/state.js')).setToken('buyer');
            window.confirmSteps[0].answer(true);
        });
        await result(page, 'session-changed').waitFor();
        assert.equal(byAction(trace, 'crypto_cancel_invoice').length, 0);
    }, path, 390, [], clock);
}

async function finalCheck(browser, origin) {
    const states = [{ ...paid, expires_at: 1700000000 }, { ...paid, expires_at: 1700000000 }, ready];
    await fixture(browser, origin, { payment_status: trace => status(trace, states) }, async (page, trace) => {
        await currentWatcher(page).waitFor();
        await waitForStatusCalls(trace, 2);
        await page.clock.runFor(20000);
        assert.equal(statusCalls(trace).length, 2);
        const check = page.getByRole('button', { name: 'بررسی نهایی' });
        await check.evaluate(button => { button.click(); button.click(); });
        await assertExact(result(page, 'ready'));
        assert.equal(statusCalls(trace).length, 3);
    }, path, 390, [], clock);
}

async function retryPendingDelivery(browser, origin) {
    const noIdentity = { ...ready, service: { ...service, order_id: null } };
    const states = [paid, noIdentity, null, waiting, ready];
    await fixture(browser, origin, { payment_status: trace => {
        const next = states[statusCalls(trace).length - 1];
        return next ? ok(next) : refusal(503);
    } }, async (page, trace) => {
        await page.getByText('آماده‌شدن اشتراک هنوز تأیید نشده است.', { exact: false }).waitFor();
        await waitForStatusCalls(trace, 2);
        assert.equal(await page.locator('[data-ready-service]').count(), 0);
        await page.clock.runFor(5000);
        await page.getByText('پرداخت تأیید شده است. وضعیت تازهٔ اجرای سفارش دریافت نشد.').waitFor();
        await page.clock.runFor(5000);
        await waitForStatusCalls(trace, 4);
        assert.equal(await page.locator('#watch-cancel, #watch-reopen').count(), 0);
        await page.clock.runFor(5000);
        await assertExact(result(page, 'ready'));
        assert.equal(trace.length, 5);
        assert.ok(trace.every(row => row.method === 'GET'));
    }, path, 390, [], clock);
}

async function testResumedPaymentJourney(browser, origin, baseline = false) {
    const layouts = [[320, 'rtl', 'dark'], [390, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1440, 'rtl', 'light']];
    const directTraces = [];
    for (const layout of baseline ? layouts.slice(0, 1) : layouts) {
        const { trace, requests } = await direct(browser, origin, layout, baseline);
        if (directTraces.length) assert.deepEqual(trace, directTraces[0].trace);
        directTraces.push({ layout, trace, requests });
    }
    const rechargeTrace = await recharge(browser, origin, baseline);
    if (!baseline) {
        await crypto(browser, origin);
        await renewal(browser, origin, false);
        await renewal(browser, origin, true);
        await linkedGateways(browser, origin);
        await cardReentry(browser, origin);
        await accountRecovery(browser, origin);
        await conservativeEvidence(browser, origin);
        await staleAndUncertain(browser, origin);
        await finalCheck(browser, origin);
        await retryPendingDelivery(browser, origin);
    }
    if (process.env.EXP044_RESUME_TRACE) {
        await writeFile(process.env.EXP044_RESUME_TRACE, JSON.stringify({ direct: directTraces, recharge: rechargeTrace }, null, 2));
    }
    console.log(`EXP-044 ${baseline ? 'baseline reproduced false wallet credit' : 'passed four payment layouts, exact purchase/renewal/recharge, crypto, re-entry and request guards'}`);
}

module.exports = { testResumedPaymentJourney };
