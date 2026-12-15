'use strict';

const assert = require('node:assert/strict');
const { writeFile } = require('node:fs/promises');
const { fixture, byAction, hold, ok, refusal } = require('./exp-043-customer-journey.cjs');

const order = 'custom/پرداخت %?#1';
const path = `#/watch/${encodeURIComponent(order)}`;
const now = 1797224401;
const img = { name: 'receipt.png', mimeType: 'image/png', buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aL+QAAAAASUVORK5CYII=', 'base64') };
const testCard = '0000000000000000';
const hash = 'a'.repeat(64);
const viewData = { order_id: order, tracking_code: 'TRACK-OTHER', invoice_id: 'external-invoice', phase: 'awaiting_payment',
    gateway_title: 'درگاه آزمایشی', card_complete: true, card_number: testCard, card_name: 'آزمایشی', can_cancel: true,
    can_change_card: true, now, deadline_at: now + 600, receipt_available_at: now + 60,
    payable_rial: 240034, request_amount: 24000, messages: { status: 'در انتظار واریز' } };
const service = { username: 'exact / کاربر', order_id: 'subscription / %2' };
const status = (flow, obj = {}) => ({ order_id: order, flow, method: 'tonpay', payment_status: 'pending', ...obj });
const start = (kind, view = viewData) => ok({ kind, order_id: order, view });
const paymentFixture = { checkout_id: 'accepted-checkout', order_id: 'service-1', username: 'fixture fox', amount_due: 24000, price: 24000 };
const typePath = flow => flow === 'pending_action' ? '#/services/fixture%20fox/service-1' : flow === 'direct_buy' ? '#/buy' : '#/recharge';
const imageShape = { filename: img.name, type: img.mimeType, bytes: img.buffer.length };

function setup(flow, method, paymentInit, options = {}) {
    return { path: typePath(flow), mode: flow, cryptoManual: flow === 'direct_buy',
        payment_methods: ok({ methods: [{ id: method, kind: method === 'crypto_offline' ? method : 'normal', label: 'درگاه آزمایشی' }], limits: { min: 1000, max: 100000 } }),
        ...(paymentInit ? { payment_init: paymentInit } : {}),
        purchase: { status: 200, json: { ...paymentFixture, status: true, requires_payment: true } },
        service_renew_confirm: ok({ ...paymentFixture, kind: 'requires_payment' }),
        ...options,
    };
}

async function scenario(browser, origin, options, execute) {
    const { path = '#/recharge', mode = 'recharge', cryptoManual = false, layout = [390, 'rtl', 'dark'],
        gateway = () => ok({ view: viewData }), deferPreview = false, ...variants } = options;
    const [width, dir, theme] = layout;
    const events = [];
    if (variants.payment_methods?.json?.obj?.methods?.[0]?.id === 'crypto_offline') {
        const terminal = variants.payment_status;
        variants.payment_status = () => {
            const submitted = events.some(event => event.action === 'crypto_submit_hash');
            if (submitted && !cryptoManual && terminal) return terminal;
            const received = events.some(event => event.action === 'crypto_upload_receipt');
            return ok(status(mode, {
                method: 'arze digital offline', read_only: false, operation_status: mode === 'recharge' ? null : 'pending',
                payment_status: submitted ? 'AwaitingHash' : 'Unpaid',
                crypto_resume_v1: { verification_mode: cryptoManual ? 'manual' : 'automated',
                    can_submit_hash: !received, can_upload_receipt: cryptoManual && submitted && !received, receipt_received: received,
                    can_cancel: !submitted, receipt_confirmation: received ? 'recorded' : cryptoManual && submitted ? 'unconfirmed' : null },
            }));
        };
    }
    let evidence;
    await fixture(browser, origin, variants, async (page, trace) => {
        await page.evaluate(async ({ dir, theme }) => {
            document.documentElement.dir = dir;
            (await import('/v1.3.5/theme.js?v=0.0.52')).applyMode(theme);
        }, { dir, theme });
        await execute(page, trace, events);
        evidence = { transport: trace.filter(row => row.query.actions === 'payment_init'),
            statusReads: byAction(trace, 'payment_status'),
            writes: events.filter(row => row.method === 'POST'), reads: events.filter(row => row.method === 'GET') };
    }, path, width, [], async page => {
        await page.clock.install({ time: new Date((now - 1) * 1000) });
        await page.clock.pauseAt(new Date(now * 1000));
        await page.route(url => ['test_account_info', 'notification_info'].includes(url.searchParams.get('actions')),
            route => route.fulfill(ok({})));
        await page.route(url => /^(tonpay_custom_|atlaspay_custom_|crypto_(currencies|invoice_init|submit_hash|upload_receipt))/.test(url.searchParams.get('actions') || ''),
            async route => {
                const req = route.request();
                const query = Object.fromEntries(new URL(req.url()).searchParams);
                const action = query.actions;
                const mime = req.headers()['content-type'] || '';
                let body;
                if (mime.startsWith('multipart/')) {
                    const form = await new Request(origin, { method: 'POST', headers: { 'content-type': mime }, body: req.postDataBuffer() }).formData();
                    body = Object.fromEntries([...form].map(([key, value]) => [key, typeof value === 'string' ? value
                        : { filename: value.name, type: value.type, bytes: value.size }]));
                } else body = req.postDataJSON();
                assert.equal(req.headers().authorization, 'Bearer buyer');
                events.push({ action, method: req.method(), query, body });
                let result = await gateway(action, events);
                if (action === 'crypto_currencies') result = ok({ currencies: [{ code: 'TRX', name: 'TRX', network: 'TEST', is_manual: cryptoManual }] });
                if (action === 'crypto_invoice_init' && !result) result = ok({ kind: 'crypto_invoice', order_id: order,
                    verification_mode: cryptoManual ? 'manual' : 'automated', wallet_to: 'synthetic-wallet', crypto_amount: '0.012340',
                    currency: 'TRX', network: 'TEST', amount_toman: 24000, amount_toman_final: 24000 });
                if (action === 'crypto_submit_hash' && !result) result = ok({ kind: cryptoManual ? 'hash_submitted_receipt_required' : 'hash_submitted',
                    receipt_required: cryptoManual, hash });
                if (action === 'crypto_upload_receipt' && !result) result = ok({ order_id: order });
                await route.fulfill(result);
            });
        if (deferPreview) await page.addInitScript(() => {
            const read = FileReader.prototype.readAsDataURL;
            FileReader.prototype.readAsDataURL = function(file) {
                if (file.name === 'held.png') window.releaseGatewayPreview = () => read.call(this, file);
                else read.call(this, file);
            };
        });
    });
    return evidence;
}

async function activate(page, method, flow = 'recharge') {
    if (flow === 'recharge') {
        await page.locator(`#pay-list [data-method="${method}"]`).click();
        await page.locator(method === 'crypto_offline' ? '#crypto-amount' : '#pay-amount').fill('24000');
        await page.locator(method === 'crypto_offline' ? '#crypto-start' : '#pay-submit').press('Enter');
    } else {
        if (flow === 'direct_buy') {
            await page.locator('[data-id="fx-a"]').click();
            await page.locator('#do-purchase').click();
        } else {
            await page.locator('[data-action="renew"]').click();
            await page.locator('#renew-list [data-code="r1"]').click();
            await page.locator('#rc-submit:enabled').click();
        }
        await page.evaluate(() => window.confirmSteps[0].answer(true));
        await page.locator(`[data-method="${method}"]`).click();
    }
}

async function waitFor(events, action, n = 1) {
    const expiry = Date.now() + 5000;
    while (events.filter(x => x.action === action).length < n && Date.now() < expiry) {
        await new Promise(resolve => setTimeout(resolve, 10));
    }
    assert.equal(events.filter(x => x.action === action).length, n, action);
}

async function enterCrypto(page, flow) {
    await activate(page, 'crypto_offline', flow);
    const currency = page.locator('[data-code="TRX"]');
    await currency.press('Enter');
    await page.locator('#goto-hash').press('Enter');
    await page.locator('#hash-input').fill(hash);
    await page.locator('#hash-submit').press('Enter');
}

async function stable(browser, origin, layouts, baseline) {
    const evidence = [];
    let ton = viewData;
    evidence.push(await scenario(browser, origin, setup('recharge', 'tonpay', start('tonpay_custom'), {
        layout: layouts[0],
        gateway(action) {
            if (action === 'tonpay_custom_change_card') ton = { ...viewData, phase: 'receipt_available', can_submit_receipt: true, messages: { status: 'رسید را بفرستید' } };
            if (action === 'tonpay_custom_receipt') ton = { ...viewData, phase: 'receipt_submitted', can_cancel: false, messages: { status: 'رسید در بررسی است' } };
            return ok({ view: ton });
        },
    }), async (page, trace, events) => {
        await activate(page, 'tonpay');
        const change = page.locator('#tpc-change-card');
        if (baseline) await change.press('Enter');
        else await change.evaluate(button => { button.click(); button.click(); });
        await page.getByText('رسید را بفرستید', { exact: true }).waitFor();
        await page.locator('#tpc-file').setInputFiles(img);
        await page.getByText('رسید در بررسی است', { exact: true }).waitFor();
        assert.equal(events.filter(event => event.action === 'tonpay_custom_change_card').length, 1);
        assert.deepEqual(events.find(event => event.action === 'tonpay_custom_receipt').body, { order_id: order, file: imageShape });
        assert.ok(await page.locator('.tpc-page').evaluate(el => el.scrollWidth <= el.clientWidth + 1));
    }));

    let atlas = viewData;
    evidence.push(await scenario(browser, origin, setup('pending_action', 'atlaspay', start('atlaspay_custom'), {
        layout: layouts[1],
        gateway(action) { assert.equal(action, 'atlaspay_custom_view'); return ok({ view: atlas }); },
        payment_status: trace => ok(status('pending_action', { method: 'atlaspay',
            payment_status: 'paid', operation_status: byAction(trace, 'payment_status').length === 1 ? 'processing' : 'applied',
            is_service_ready: byAction(trace, 'payment_status').length > 1, service })),
    }), async (page, trace, events) => {
        await activate(page, 'atlaspay', 'pending_action');
        await page.locator('.apc-page').waitFor();
        await waitFor(events, 'atlaspay_custom_view');
        await page.clock.runFor(4500);
        await waitFor(events, 'atlaspay_custom_view');
        atlas = { ...viewData, phase: 'paid' };
        await page.clock.runFor(500);
        if (baseline) await page.locator('.payment-outcome').waitFor();
        else await page.getByText('پرداخت ثبت شد', { exact: true }).waitFor();
        await page.clock.runFor(3000);
        if (!baseline) {
            const link = page.getByRole('link', { name: 'مشاهدهٔ همین اشتراک' });
            assert.equal(await link.getAttribute('href'),
                `#/services/${encodeURIComponent(service.username)}/${encodeURIComponent(service.order_id)}`);
            assert.equal(await page.getByText(/به کیف پول اضافه شد/).count(), 0);
        }
    }));

    let refund = { ...viewData, phase: 'action_required_more', refund_amount: 700, can_refund: true };
    evidence.push(await scenario(browser, origin, setup('direct_buy', 'tonpay', start('tonpay_custom', refund), {
        layout: layouts[2], gateway(action) {
            if (action === 'tonpay_custom_refund') refund = { ...refund, can_refund: false, refund_card_submitted: true };
            return ok({ view: refund });
        },
    }), async (page, trace, events) => {
        await activate(page, 'tonpay', 'direct_buy');
        await page.locator('#tpc-refund-card').fill(testCard);
        await page.locator('#tpc-refund-holder').fill('صاحب آزمایشی کارت');
        await page.locator('#tpc-refund-submit').press('Enter');
        await page.getByText(/کارت مقصد عودت قبلاً ثبت شده است/).waitFor();
        assert.deepEqual(events.find(event => event.action === 'tonpay_custom_refund').body, {
            actions: 'tonpay_custom_refund', order_id: order, card_number: testCard, card_holder: 'صاحب آزمایشی کارت',
        });
    }));

    evidence.push(await scenario(browser, origin, setup('direct_buy', 'crypto_offline', null, { layout: layouts[3], gateway: () => undefined }),
        async (page, trace, events) => {
            await enterCrypto(page, 'direct_buy');
            await page.locator('#crypto-receipt-file').setInputFiles(img);
            await page.locator('#crypto-receipt-submit:enabled').press('Enter');
            await page.getByRole('heading', { name: 'در انتظار تایید ادمین' }).waitFor();
            assert.deepEqual(events.find(event => event.action === 'crypto_invoice_init').body, {
                actions: 'crypto_invoice_init', amount: 24000, currency_code: 'TRX', checkout_id: 'accepted-checkout', purchase_username: 'fixture fox',
            });
            assert.deepEqual(events.find(event => event.action === 'crypto_submit_hash').body, { actions: 'crypto_submit_hash', order_id: order, hash });
            assert.deepEqual(events.find(event => event.action === 'crypto_upload_receipt').body, { order_id: order, photo: imageShape });
        }));
    return evidence;
}

async function guardFlows(browser, origin) {
    for (const replace of [false, true]) {
        await scenario(browser, origin, setup('recharge', 'atlaspay', start('atlaspay_custom'), {
            gateway(action) { return action === 'atlaspay_custom_cancel' ? ok({ kind: 'cancelled', order_id: order }) : ok({ view: viewData }); },
        }), async (page, trace, events) => {
            await activate(page, 'atlaspay');
            await page.locator('#apc-cancel').evaluate(button => { button.click(); button.click(); });
            assert.equal(await page.evaluate(() => window.confirmSteps.length), 1);
            if (replace) await page.evaluate(async () => (await import('/v1.3.5/state.js')).setToken('buyer'));
            await page.evaluate(() => window.confirmSteps[0].answer(true));
            if (replace) {
                await page.getByRole('heading', { name: 'نشست تغییر کرده است' }).waitFor();
                assert.equal(events.filter(x => x.method === 'POST').length, 0);
            } else {
                await page.locator('.account-pending').waitFor();
                assert.deepEqual(events.filter(x => x.method === 'POST').map(x => x.body),
                    [{ actions: 'atlaspay_custom_cancel', order_id: order }]);
            }
        });
    }

    const delayedRead = hold();
    await scenario(browser, origin, {
        path, payment_status: ok(status('recharge', { tonpay_custom: viewData })),
        gateway: action => action === 'tonpay_custom_change_card' ? delayedRead.promise : ok({ view: viewData }),
    }, async (page, trace, events) => {
        await page.locator('#tpc-change-card').press('Enter');
        await waitFor(events, 'tonpay_custom_change_card');
        await page.evaluate(() => { location.hash = '#/account'; });
        await page.locator('.account-pending').waitFor();
        delayedRead.release(ok({ view: { ...viewData, messages: { status: 'stale gateway response' } } }));
        await page.clock.runFor(10000);
        assert.equal(await page.getByText('stale gateway response').count(), 0);
        const firstReads = events.filter(row => row.method === 'GET').length;
        await page.clock.runFor(10000);
        assert.equal(events.filter(row => row.method === 'GET').length, firstReads);
    });

    await scenario(browser, origin, {
        path, payment_status: ok(status('recharge', { tonpay_custom: viewData })),
        gateway: action => action === 'tonpay_custom_change_card' ? refusal(503) : ok({ view: viewData }),
    }, async (page, trace, events) => {
        await page.locator('#tpc-change-card').evaluate(button => { button.click(); button.click(); });
        const link = page.getByRole('link', { name: 'بررسی همین پرداخت' });
        assert.equal(await link.getAttribute('href'), path);
        await page.reload();
        await page.locator('#tpc-change-card').waitFor();
        assert.equal(events.filter(x => x.action === 'tonpay_custom_change_card').length, 1);
        assert.ok(byAction(trace, 'payment_status').every(x => x.query.order_id === order));
    });

    await scenario(browser, origin, setup('direct_buy', 'crypto_offline', null, { deferPreview: true, gateway: () => undefined }),
        async (page, trace, events) => {
            await enterCrypto(page, 'direct_buy');
            await page.locator('#crypto-receipt-file').setInputFiles({ ...img, name: 'held.png' });
            await page.evaluate(async () => {
                (await import('/v1.3.5/state.js')).setToken('buyer');
                window.releaseGatewayPreview();
            });
            await page.getByRole('heading', { name: 'نشست تغییر کرده است' }).waitFor();
            assert.equal(events.filter(x => x.action === 'crypto_upload_receipt').length, 0);
        });

    for (const flow of ['recharge', 'pending_action']) {
        await scenario(browser, origin, setup(flow, 'crypto_offline', null, {
            gateway: () => undefined,
            payment_status: ok(status(flow, { method: 'arze digital offline', payment_status: 'paid',
                operation_status: flow === 'pending_action' ? 'applied' : null,
                is_service_ready: flow === 'pending_action', service, amount: 24000 })),
        }), async (page, trace, events) => {
            await enterCrypto(page, flow);
            await page.getByRole('heading', { name: flow === 'recharge' ? 'شارژ کیف پول تأیید شد' : 'درخواست اشتراک اعمال شد' }).waitFor();
            const init = events.find(x => x.action === 'crypto_invoice_init').body;
            assert.equal(init.amount, 24000);
            if (flow === 'pending_action') {
                assert.equal(init.pending_kind, 'renew');
                assert.equal(init.pending_one, 'fixture fox%service-1');
            }
        });
    }
}

async function preReference(browser, origin) {
    await scenario(browser, origin, setup('direct_buy', 'crypto_offline', null, {
        gateway: action => action === 'crypto_invoice_init' ? refusal(503) : undefined,
        pending_payments: ok({ pending: [
            { order_id: 'one-other', method: 'tonpay', status: 'Unpaid' },
            { order_id: 'two-other', method: 'atlaspay', status: 'Unpaid' },
        ] }),
    }), async (page, trace, events) => {
        await activate(page, 'crypto_offline', 'direct_buy');
        await page.locator('[data-code="TRX"]').evaluate(button => { button.click(); button.click(); });
        const history = page.getByRole('link', { name: 'تاریخچهٔ تراکنش‌ها', exact: true });
        assert.equal(await history.getAttribute('href'), '#/history');
        assert.equal(await page.locator('a[href^="#/watch/"]').count(), 0);
        assert.equal(await page.locator('#retry-invoice').count(), 0);
        await page.reload();
        await page.locator('[data-outcome="unknown"]').waitFor();
        await page.getByRole('link', { name: 'وضعیت پرداخت‌ها', exact: true }).press('Enter');
        await page.locator('.account-pending').nth(1).waitFor();
        assert.equal(byAction(trace, 'payment_status').length, 0);
        await page.evaluate(() => { location.hash = '#/'; });
        await page.locator('#home-pending-host .pending-payment').nth(1).waitFor();
        assert.equal(new URL(page.url()).hash, '#/');
        assert.equal(byAction(trace, 'payment_status').length, 0);
        assert.equal(events.filter(x => x.action === 'crypto_invoice_init').length, 1);
    });
}

async function testSpecializedGatewayRecovery(browser, origin, baseline = false) {
    const layouts = [[320, 'rtl', 'dark'], [390, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1440, 'rtl', 'light']];
    const evidence = await stable(browser, origin, layouts, baseline);
    if (!baseline) {
        await guardFlows(browser, origin);
        await preReference(browser, origin);
    }
    if (process.env.EXP046_GATEWAY_TRACE) await writeFile(process.env.EXP046_GATEWAY_TRACE, JSON.stringify(evidence, null, 2));
    console.log(`EXP-046 ${baseline ? 'pinned gateway wire traces collected' : 'passed specialized and offline gateway entry, verification, and recovery in four layouts'}.`);
}

module.exports = { testSpecializedGatewayRecovery };
