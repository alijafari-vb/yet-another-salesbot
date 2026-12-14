'use strict';

const assert = require('node:assert/strict');
const { writeFile } = require('node:fs/promises');
const { fixture, byAction, hold, ok, refusal } = require('./exp-043-customer-journey.cjs');

const orderId = 'card / exact %#';
const route = `#/watch/${encodeURIComponent(orderId)}`;
const now = 1797224401;
const verify = { state: 'open', verify_status: 'waiting', payable_rial: 240031, payable_toman: 24003,
    principal_toman: 24000, fee_toman: 3, expires_at: now + 600, receipt_after: now - 1, server_now: now };
const payment = { kind: 'carttocart', order_id: orderId, amount: 24000,
    card_number: '0000000000000000', name_card: 'کارت آزمایشی', verify };
const waiting = { order_id: orderId, method: 'cart to cart', payment_status: 'Unpaid', operation_status: 'pending', verify, amount: 24000 };
const receiptBytes = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aL+QAAAAASUVORK5CYII=', 'base64');
const image = { name: 'receipt.png', mimeType: 'image/png', buffer: receiptBytes };
const cancel = page => page.locator('.sbv-cancel-pay');
const upload = page => page.locator('#receipt-submit');

async function browserFixture(browser, origin, options, exercise) {
    const commands = [];
    const resources = [];
    const {
        path = route, layout = [390, 'rtl', 'dark'], flow = 'direct_buy', status, writes,
        deferredPreview = false, ...variants
    } = options;
    const [width, dir, mode] = layout;
    return fixture(browser, origin, {
        payment_status: status || ok({ ...waiting, flow }),
        payment_init: ok(payment),
        ...variants,
    }, async (page, trace) => {
        await page.evaluate(async ({ dir, mode }) => {
            document.documentElement.dir = dir;
            (await import('/v1.3.5/theme.js?v=0.0.52')).applyMode(mode);
        }, { dir, mode });
        await exercise(page, trace, commands, resources);
    }, path, width, [], async page => {
        page.on('request', request => resources.push(new URL(request.url()).pathname));
        await page.clock.install({ time: new Date((now - 1) * 1000) });
        await page.clock.pauseAt(new Date(now * 1000));
        await page.route(url => ['test_account_info', 'notification_info'].includes(url.searchParams.get('actions')),
            route => route.fulfill(ok({})));
        await page.route(url => ['payment_reset', 'payment_receipt', 'card_select'].includes(url.searchParams.get('actions')), async route => {
            const request = route.request();
            const action = new URL(request.url()).searchParams.get('actions');
            const fields = await new Request('http://127.0.0.1/', {
                method: 'POST', headers: { 'content-type': request.headers()['content-type'] }, body: request.postDataBuffer(),
            }).formData();
            const data = {};
            for (const [key, value] of fields) {
                data[key] = typeof value === 'string' ? value
                    : { filename: value.name, mime: value.type, data: Buffer.from(await value.arrayBuffer()).toString('base64') };
            }
            commands.push({ action, method: request.method(), authorization: request.headers().authorization, data });
            await route.fulfill(writes ? await writes(action, data)
                : ok(action === 'card_select' ? { ...payment, used_last4: data.last4 } : { order_id: orderId }));
        });
        if (deferredPreview) {
            await page.addInitScript(() => {
                const read = FileReader.prototype.readAsDataURL;
                FileReader.prototype.readAsDataURL = function(file) {
                    if (file.name === 'held.png') window.releaseCardPreview = () => read.call(this, file);
                    else read.call(this, file);
                };
            });
        }
    });
}

async function resume(page) {
    await page.getByRole('button', { name: 'ادامهٔ پرداخت کارت‌به‌کارت' }).press('Enter');
    await cancel(page).waitFor();
}

async function answer(page, confirmed = true) {
    assert.equal(await page.evaluate(() => window.confirmSteps.length), 1);
    await page.evaluate(yes => window.confirmSteps[0].answer(yes), confirmed);
}

async function waitCommands(commands, count) {
    const deadline = Date.now() + 5000;
    while (commands.length < count && Date.now() < deadline) await new Promise(resolve => setTimeout(resolve, 10));
    assert.equal(commands.length, count);
}

async function stableReceipt(browser, origin, layout, baseline) {
    let events;
    await browserFixture(browser, origin, { layout }, async (page, trace, commands, resources) => {
        await resume(page);
        await page.locator('#receipt-file').setInputFiles(image);
        await page.locator('#receipt-submit:enabled').waitFor();
        assert.equal(await page.locator('.payment-detail').evaluate(el => el.scrollWidth <= el.clientWidth + 1
            && document.documentElement.scrollWidth <= innerWidth), true);
        const firstReads = byAction(trace, 'payment_status').length;
        await upload(page).press('Enter');
        if (!baseline) await upload(page).evaluate(button => { button.click(); button.click(); }).catch(() => {});
        await waitCommands(commands, 1);
        await page.getByText(baseline ? 'رسیدت با موفقیت ارسال شد' : 'رسید ارسال شد', { exact: true }).waitFor();
        assert.equal(byAction(trace, 'payment_status').length, firstReads);
        assert.equal(await page.getByText(/شارژ کیف پول تأیید شد/).count(), 0);
        const request = commands[0];
        assert.deepEqual(request, { action: 'payment_receipt', method: 'POST', authorization: 'Bearer buyer',
            data: { order_id: orderId, photo: { filename: image.name, mime: image.mimeType, data: receiptBytes.toString('base64') } } });
        const init = byAction(trace, 'payment_init').map(row => row.body);
        assert.deepEqual(init, [{ actions: 'payment_init', method: 'carttocart', resume_order_id: orderId }]);
        events = { init, request, assets: resources.filter(path => path.startsWith('/v1.3.5/') || path.startsWith('/css/')).length };
    });
    return events;
}

async function nativeCancel(browser, origin) {
    for (const scenario of ['accepted', 'replacement', 'detached', 'unknown', 'late']) {
        const late = hold();
        await browserFixture(browser, origin, { writes: () => late.promise }, async (page, trace, commands) => {
            await resume(page);
            await cancel(page).evaluate(button => { button.click(); button.click(); });
            if (scenario === 'replacement') {
                await page.evaluate(async () => (await import('/v1.3.5/state.js')).setToken('buyer'));
            }
            if (scenario === 'detached') {
                await page.evaluate(() => { location.hash = '#/account'; });
                await page.locator('.account-pending').waitFor();
            }
            await answer(page);
            if (scenario === 'replacement' || scenario === 'detached') {
                if (scenario === 'replacement') await page.getByRole('heading', { name: 'نشست تغییر کرده است' }).waitFor();
                await page.clock.runFor(16000);
                assert.equal(commands.length, 0);
                return;
            }
            await waitCommands(commands, 1);
            if (scenario === 'late') await page.evaluate(async () => (await import('/v1.3.5/state.js')).setToken('buyer'));
            late.release(scenario === 'unknown' ? refusal(503) : ok({ order_id: orderId }));
            const title = scenario === 'late' ? 'نشست تغییر کرده است'
                : scenario === 'unknown' ? 'نتیجهٔ لغو مشخص نیست' : 'پرداخت لغو شد';
            await page.getByRole('heading', { name: title }).waitFor();
            await page.clock.runFor(16000);
            assert.deepEqual(commands.map(row => row.data), [{ actions: 'payment_reset', order_id: orderId }]);
            if (scenario === 'unknown') {
                const reads = byAction(trace, 'payment_status').length;
                await page.getByRole('link', { name: 'بررسی همین پرداخت' }).press('Enter');
                await page.getByRole('button', { name: 'ادامهٔ پرداخت کارت‌به‌کارت' }).waitFor();
                assert.equal(byAction(trace, 'payment_status').length, reads + 1);
                assert.equal(byAction(trace, 'payment_init').length, 1);
            }
        });
    }
}

async function fileRecovery(browser, origin) {
    const late = hold();
    await browserFixture(browser, origin, { deferredPreview: true, writes: () => late.promise }, async (page, trace, commands) => {
        await resume(page);
        const file = page.locator('#receipt-file');
        await file.setInputFiles({ name: 'text.txt', mimeType: 'text/plain', buffer: Buffer.from('fixture') });
        await page.getByText('یک تصویر معتبر تا حجم ۸ مگابایت انتخاب کنید.').waitFor();
        await file.setInputFiles({ ...image, name: 'held.png' });
        await file.setInputFiles(image);
        await page.locator('#receipt-submit:enabled').waitFor();
        await page.evaluate(() => window.releaseCardPreview());
        await upload(page).evaluate(button => { button.click(); button.click(); });
        await waitCommands(commands, 1);
        assert.equal(commands[0].data.photo.filename, image.name);
        late.release(refusal(503));
        await page.getByRole('heading', { name: 'نتیجهٔ ارسال رسید مشخص نیست' }).waitFor();
        await page.reload();
        await page.getByRole('button', { name: 'ادامهٔ پرداخت کارت‌به‌کارت' }).waitFor();
        assert.equal(await page.locator('#receipt-file').count(), 0, 'reload requires explicit same-payment continuation');
        assert.equal(commands.length, 1);
        assert.equal(byAction(trace, 'payment_init').length, 1);
    });

    await browserFixture(browser, origin, { deferredPreview: true }, async (page, trace, commands) => {
        await resume(page);
        await page.locator('#receipt-file').setInputFiles({ ...image, name: 'held.png' });
        await page.evaluate(async () => {
            (await import('/v1.3.5/state.js')).setToken('buyer');
            window.releaseCardPreview();
        });
        await page.getByRole('heading', { name: 'نشست تغییر کرده است' }).waitFor();
        assert.equal(commands.length, 0);
        assert.equal(await page.locator('#receipt-preview-img').count(), 0);
    });

    const lateReceipt = hold();
    await browserFixture(browser, origin, { writes: () => lateReceipt.promise }, async (page, trace, commands) => {
        await resume(page);
        await page.locator('#receipt-file').setInputFiles(image);
        await page.locator('#receipt-submit:enabled').press('Enter');
        await waitCommands(commands, 1);
        await page.evaluate(async () => (await import('/v1.3.5/state.js')).setToken('buyer'));
        lateReceipt.release(ok({ order_id: orderId }));
        await page.getByRole('heading', { name: 'نشست تغییر کرده است' }).waitFor();
        assert.equal(await page.getByText('رسید ارسال شد').count(), 0);
    });
}

function checkoutOptions(flow) {
    const path = flow === 'recharge' ? '#/recharge'
        : flow === 'pending_action' ? '#/services/fixture%20fox/service-1' : '#/buy';
    const init = { checkout_id: 'accepted-checkout', order_id: 'service-1', username: 'fixture fox', amount_due: 24000, price: 24000 };
    return { path, flow,
        payment_methods: ok({ methods: [{ id: 'carttocart', label: 'کارت آزمایشی' }], limits: { min: 1000, max: 100000 } }),
        purchase: { status: 200, json: { ...init, status: true, requires_payment: true } },
        service_renew_confirm: ok({ ...init, kind: 'requires_payment' }),
    };
}

async function showCheckout(page, flow, deferSubmit = false) {
    if (flow === 'recharge') {
        await page.locator('#pay-list [data-method="carttocart"]').click();
        await page.locator('#pay-amount').fill('24000');
        if (!deferSubmit) await page.locator('#pay-submit').click();
        return;
    }
    if (flow === 'direct_buy') {
        await page.locator('[data-id="fx-a"]').click();
        await page.locator('#do-purchase').click();
    } else {
        await page.locator('[data-action="renew"]').click();
        await page.locator('#renew-list [data-code="r1"]').click();
        await page.locator('#rc-submit:enabled').click();
    }
    await answer(page);
    await page.locator('.payment-methods [data-method="carttocart"]').click();
}

async function checkoutFlows(browser, origin) {
    for (const flow of ['direct_buy', 'pending_action', 'recharge']) {
        await browserFixture(browser, origin, checkoutOptions(flow), async (page, trace, commands) => {
            await showCheckout(page, flow);
            await cancel(page).waitFor();
            const status = byAction(trace, 'payment_status');
            assert.ok(status.every(row => row.query.order_id === orderId));
            const body = byAction(trace, 'payment_init')[0].body;
            assert.equal(body.amount, 24000);
            if (flow === 'direct_buy') assert.equal(body.purchase_username, 'fixture fox');
            if (flow === 'pending_action') assert.equal(body.renew_username, 'fixture fox');
            await cancel(page).press('Enter');
            await page.evaluate(() => window.confirmSteps.at(-1).answer(true));
            await page.getByRole('heading', { name: 'پرداخت لغو شد', exact: true }).waitFor();
            assert.equal(commands.length, 1);
            assert.equal(commands[0].action, 'payment_reset');
        });
    }
}

async function trackerEvidence(browser, origin) {
    const subscription = { username: 'exact / کاربر', order_id: 'service / %5' };
    const paid = { ...waiting, flow: 'direct_buy', payment_status: 'paid', operation_status: 'processing' };
    await browserFixture(browser, origin, { status: trace => {
        const n = byAction(trace, 'payment_status').length;
        if (n <= 2) return ok({ ...waiting, flow: 'direct_buy' });
        if (n === 3) return ok(paid);
        return ok({ ...paid, is_service_ready: true, operation_status: 'applied', service: subscription });
    } }, async (page, trace, commands) => {
        await resume(page);
        await page.locator('[data-sbv-status]').getByText('در انتظار پرداخت').waitFor();
        await page.clock.runFor(7999);
        assert.equal(byAction(trace, 'payment_status').length, 2);
        await page.clock.runFor(1);
        await page.getByText('آماده‌شدن اشتراک هنوز تأیید نشده است.', { exact: false }).waitFor();
        assert.equal(await page.locator('.sbv-cancel-pay').count(), 0);
        assert.equal(await page.locator('a[href^="#/services/"]').count(), 0);
        await page.clock.runFor(8000);
        const ready = page.getByRole('link', { name: 'مشاهدهٔ همین اشتراک' });
        assert.equal(await ready.getAttribute('href'),
            `#/services/${encodeURIComponent(subscription.username)}/${encodeURIComponent(subscription.order_id)}`);
        assert.equal(commands.length, 0);
    });

    await browserFixture(browser, origin, {
        flow: 'recharge', status: trace => ok(byAction(trace, 'payment_status').length <= 2
            ? { ...waiting, flow: 'recharge' } : { ...paid, flow: 'recharge', operation_status: null }),
    }, async page => {
        await resume(page);
        await page.getByText('در انتظار پرداخت', { exact: true }).waitFor();
        await page.clock.fastForward((verify.expires_at - now + 16 * 60) * 1000);
        await page.getByRole('heading', { name: 'شارژ کیف پول تأیید شد' }).waitFor();
    });
}

async function pendingBanner(browser, origin) {
    const pending = { code: 'verify_pending', pending: { order_id: orderId, resumable: true, cancellable: true, payable_toman: 24003 } };
    await browserFixture(browser, origin, {
        path: '#/recharge', payment_init: refusal(409, pending),
        payment_methods: ok({ methods: [{ id: 'carttocart', label: 'کارت آزمایشی' }], limits: { min: 1000, max: 100000 } }),
    }, async (page, trace, commands) => {
        await page.locator('#pay-list [data-method="carttocart"]').click();
        await page.locator('#pay-amount').fill('24000');
        await page.locator('#pay-submit').click();
        const button = page.getByRole('button', { name: 'لغو پرداخت قبلی' });
        await button.evaluate(element => { element.click(); element.click(); });
        await answer(page);
        await page.locator('.pending-banner').waitFor({ state: 'detached' });
        assert.deepEqual(commands.map(row => row.data), [{ actions: 'payment_reset', order_id: orderId }]);
        assert.equal(byAction(trace, 'payment_init').length, 1);
    });
}

const identity = { ...payment, card_verify_required: true, verified_cards: ['0123'] };
const cardPhoto = { ...image, name: 'card.png' };
const fileWire = file => ({ filename: file.name, mime: file.mimeType, data: file.buffer.toString('base64') });

async function delegatedReceipt(browser, origin, sample, baseline) {
    const { flow, layout, newCard } = sample;
    let evidence;
    await browserFixture(browser, origin, { ...checkoutOptions(flow), layout, payment_init: ok(identity) },
        async (page, trace, commands, resources) => {
            await showCheckout(page, flow);
            if (newCard) {
                await page.locator('#cv-new-card-btn').press('Enter');
                await page.locator('#card-photo-file').setInputFiles(cardPhoto);
                await page.locator('#card-last4-input').fill('0123');
                await page.locator('#card-dest-section').waitFor();
            } else {
                await page.locator('.cv-select-btn').press('Enter');
                const next = page.locator('#cv-continue-btn');
                if (baseline) await next.press('Enter');
                else await next.evaluate(button => { button.click(); button.click(); });
                await page.locator('#receipt-pick').waitFor();
            }
            await page.locator('#receipt-file').setInputFiles(image);
            await page.locator('#receipt-submit:enabled').waitFor();
            const detail = page.locator('.payment-detail').first();
            assert.ok(await detail.evaluate(el => el.scrollWidth <= el.clientWidth + 1
                && document.documentElement.scrollWidth <= innerWidth));
            await upload(page).press('Enter');
            await page.getByText(baseline ? 'رسیدت با موفقیت ارسال شد' : 'رسید ارسال شد', { exact: true }).waitFor();
            const expected = [
                ...(!newCard ? [{ action: 'card_select', method: 'POST', authorization: 'Bearer buyer',
                    data: { order_id: orderId, last4: '0123' } }] : []),
                { action: 'payment_receipt', method: 'POST', authorization: 'Bearer buyer',
                    data: { order_id: orderId, photo: fileWire(image), card_last4: '0123',
                        ...(newCard ? { card_photo: fileWire(cardPhoto) } : {}) } },
            ];
            assert.deepEqual(commands, expected);
            const init = byAction(trace, 'payment_init').map(row => row.body);
            assert.deepEqual(init, [{
                actions: 'payment_init', method: 'carttocart', amount: 24000,
                ...(flow === 'recharge' ? {} : {
                    [flow === 'direct_buy' ? 'purchase_username' : 'renew_username']: 'fixture fox', checkout_id: 'accepted-checkout',
                }),
            }]);
            evidence = { flow, newCard, layout, init, commands,
                assets: resources.filter(path => path.startsWith('/v1.3.5/') || path.startsWith('/css/')).length };
        });
    return evidence;
}

async function delegatedRaces(browser, origin) {
    const pendingInit = hold();
    await browserFixture(browser, origin, { ...checkoutOptions('recharge'), payment_init: () => pendingInit.promise },
        async (page, trace, commands) => {
            await showCheckout(page, 'recharge', true);
            const submit = page.locator('#pay-submit');
            await submit.evaluate(button => { button.click(); button.click(); });
            await submit.locator('span').getByText('در حال آماده‌سازی…').waitFor();
            await page.evaluate(async () => (await import('/v1.3.5/state.js')).setToken('buyer'));
            pendingInit.release(ok(identity));
            await page.getByRole('heading', { name: 'نشست تغییر کرده است' }).waitFor();
            assert.equal(await page.locator('#card-select-zone').count(), 0);
            assert.equal(byAction(trace, 'payment_init').length, 1);
            assert.equal(commands.length, 0);
        });

    for (const scenario of ['replacement', 'detachment', 'wrong-reference']) {
        const held = hold();
        await browserFixture(browser, origin, { ...checkoutOptions('recharge'), payment_init: ok(identity), writes: () => held.promise },
            async (page, trace, commands) => {
                await showCheckout(page, 'recharge');
                await page.locator('.cv-select-btn').click();
                await page.locator('#cv-continue-btn').evaluate(button => { button.click(); button.click(); });
                await waitCommands(commands, 1);
                if (scenario === 'replacement') await page.evaluate(async () => (await import('/v1.3.5/state.js')).setToken('buyer'));
                if (scenario === 'detachment') {
                    await page.evaluate(() => { location.hash = '#/account'; });
                    await page.locator('.account-pending').waitFor();
                }
                held.release(ok({ ...payment, used_last4: '0123', order_id: scenario === 'wrong-reference' ? 'other' : orderId }));
                if (scenario !== 'detachment') await page.getByRole('heading', {
                    name: scenario === 'wrong-reference' ? 'نتیجهٔ انتخاب کارت مشخص نیست' : 'نشست تغییر کرده است',
                }).waitFor();
                await page.clock.runFor(8000);
                assert.equal(await page.locator('.receipt-upload-zone').count(), 0);
                assert.equal(commands.length, 1);
            });
    }

    await browserFixture(browser, origin, { ...checkoutOptions('direct_buy'), payment_init: ok(identity), deferredPreview: true },
        async (page, trace, commands) => {
            await showCheckout(page, 'direct_buy');
            await page.locator('#cv-new-card-btn').click();
            await page.locator('#card-last4-input').fill('0123');
            await page.locator('#card-photo-file').setInputFiles({ ...cardPhoto, name: 'held.png' });
            assert.equal(await page.locator('#card-dest-section').isVisible(), false);
            await page.locator('#card-photo-file').setInputFiles(cardPhoto);
            await page.locator('#card-dest-section').waitFor();
            await page.evaluate(() => window.releaseCardPreview());
            await page.locator('#receipt-file').setInputFiles(image);
            await page.locator('#receipt-submit:enabled').waitFor();
            await page.locator('#card-last4-input').fill('1');
            await upload(page).evaluate(button => button.click());
            assert.equal(commands.length, 0);
            await page.locator('#card-last4-input').fill('0456');
            await upload(page).press('Enter');
            await page.getByText('رسید ارسال شد', { exact: true }).waitFor();
            assert.deepEqual(commands[0].data, {
                order_id: orderId, card_last4: '0456', card_photo: fileWire(cardPhoto), photo: fileWire(image),
            });
        });

    const lateReceipt = hold();
    await browserFixture(browser, origin, { ...checkoutOptions('recharge'), writes: () => lateReceipt.promise },
        async (page, trace, commands) => {
            await showCheckout(page, 'recharge');
            await page.locator('#receipt-file').setInputFiles(image);
            await page.locator('#receipt-submit:enabled').waitFor();
            await upload(page).evaluate(button => { button.click(); button.click(); });
            await waitCommands(commands, 1);
            await page.evaluate(async () => (await import('/v1.3.5/state.js')).setToken('buyer'));
            lateReceipt.release(ok({ order_id: orderId }));
            await page.getByRole('heading', { name: 'نشست تغییر کرده است' }).waitFor();
            assert.equal(await page.getByText('رسید ارسال شد').count(), 0);
            assert.deepEqual(commands.map(row => row.action), ['payment_receipt']);
        });
}

async function homeCancellation(browser, origin) {
    const row = { ...waiting, status: 'Unpaid', verify: true, resumable: true, cancellable: true };
    for (const scenario of ['accepted', 'replacement', 'detachment', 'unknown']) {
        await browserFixture(browser, origin, {
            path: '#/', pending_payments: trace => ok({ pending: byAction(trace, 'pending_payments').length === 1 ? [row] : [] }),
            writes: () => scenario === 'unknown' ? refusal(503) : ok({ order_id: orderId }),
        }, async (page, trace, commands) => {
            const cancel = page.locator('#home-pending-host [data-cancel]');
            await cancel.evaluate(button => { button.click(); button.click(); });
            if (scenario === 'replacement') await page.evaluate(async () => (await import('/v1.3.5/state.js')).setToken('buyer'));
            if (scenario === 'detachment') {
                await page.evaluate(() => { location.hash = '#/account'; });
                await page.locator('#account-body[aria-busy="false"]').waitFor();
            }
            await answer(page);
            if (scenario === 'replacement' || scenario === 'detachment') {
                if (scenario === 'replacement') await page.getByRole('heading', { name: 'نشست تغییر کرده است' }).waitFor();
                assert.equal(commands.length, 0);
                return;
            }
            await waitCommands(commands, 1);
            if (scenario === 'accepted') {
                await cancel.waitFor({ state: 'detached' });
            } else {
                const link = page.getByRole('link', { name: 'بررسی همین پرداخت' });
                assert.equal(await link.getAttribute('href'), route);
                await link.press('Enter');
                await page.getByRole('button', { name: 'ادامهٔ پرداخت کارت‌به‌کارت' }).waitFor();
                assert.equal(byAction(trace, 'payment_init').length, 0);
            }
            assert.deepEqual(commands.map(row => row.data), [{ actions: 'payment_reset', order_id: orderId }]);
        });
    }
}

async function legacyAbandon(browser, origin) {
    const legacy = { ...payment, verify: null };
    for (const scenario of ['idle', 'uploading', 'replacement']) {
        const late = hold();
        await browserFixture(browser, origin, {
            ...checkoutOptions('recharge'), payment_init: ok(legacy),
            writes: action => action === 'payment_receipt' ? late.promise : ok({ order_id: orderId }),
        }, async (page, trace, commands) => {
            await showCheckout(page, 'recharge');
            await page.locator('#receipt-pick').waitFor();
            if (scenario === 'uploading') {
                await page.locator('#receipt-file').setInputFiles(image);
                await page.locator('#receipt-submit:enabled').press('Enter');
                await waitCommands(commands, 1);
            }
            if (scenario === 'replacement') await page.evaluate(async () => (await import('/v1.3.5/state.js')).setToken('buyer'));
            await page.evaluate(() => { location.hash = '#/account'; });
            await page.locator('.account-pending').waitFor();
            if (scenario === 'idle') await waitCommands(commands, 1);
            if (scenario === 'uploading') late.release(ok({ order_id: orderId }));
            await page.clock.runFor(8000);
            assert.deepEqual(commands.map(row => row.action),
                scenario === 'idle' ? ['payment_reset'] : scenario === 'uploading' ? ['payment_receipt'] : []);
            if (scenario === 'idle') assert.deepEqual(commands[0].data, { order_id: orderId });
            assert.equal(await page.getByText('رسیدت با موفقیت ارسال شد').count(), 0);
        });
    }
}

async function testVerifiedCardRecovery(browser, origin, baseline = false) {
    const layouts = [[320, 'rtl', 'dark'], [390, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1440, 'rtl', 'light']];
    const evidence = [];
    for (const layout of baseline ? layouts.slice(0, 1) : layouts) {
        evidence.push(await stableReceipt(browser, origin, layout, baseline));
    }
    const delegated = [];
    for (const [index, [flow, newCard]] of [
        ['recharge', false], ['pending_action', true], ['direct_buy', false], ['recharge', true],
    ].entries()) {
        delegated.push(await delegatedReceipt(browser, origin, { flow, newCard, layout: layouts[index] }, baseline));
    }
    if (!baseline) {
        await nativeCancel(browser, origin);
        await fileRecovery(browser, origin);
        await checkoutFlows(browser, origin);
        await trackerEvidence(browser, origin);
        await pendingBanner(browser, origin);
        await delegatedRaces(browser, origin);
        await homeCancellation(browser, origin);
        await legacyAbandon(browser, origin);
    }
    if (process.env.EXP045_CARD_TRACE) await writeFile(process.env.EXP045_CARD_TRACE, JSON.stringify({ evidence, delegated }, null, 2));
    console.log(`EXP-045 ${baseline ? 'pinned receipt wire trace collected' : 'passed four receipt layouts, purchase/renewal/recharge, native cancellation and receipt recovery'}.`);
}

module.exports = { testVerifiedCardRecovery };
