'use strict';

const assert = require('node:assert/strict');
const { fixture, byAction, hold, ok, refusal } = require('./exp-043-customer-journey.cjs');

const order = 'Exact/پرداخت %?#1';
const path = '#/watch/' + encodeURIComponent(order);
const method = 'arze digital offline';
const hash = 'b'.repeat(64);
const photo = { name: 'receipt.png', mimeType: 'image/png',
    buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aL+QAAAAASUVORK5CYII=', 'base64') };
const sub = { username: 'exact / مشتری', order_id: 'service/2 %' };
const now = 1797224401;

function report(flow, payment_status, mode, action, changes = {}) {
    return { order_id: order, method, flow, payment_status, amount: 24000, read_only: false,
        operation_status: flow === 'recharge' ? null : 'pending',
        crypto_resume_v1: { verification_mode: mode, can_submit_hash: action === 'hash',
            can_upload_receipt: action === 'receipt', receipt_received: action === 'review',
            can_cancel: payment_status === 'Unpaid', receipt_confirmation: action === 'receipt' ? 'unconfirmed' : action === 'review' ? 'recorded' : null }, ...changes };
}

async function scenario(browser, origin, { initial, layout = [390, 'rtl', 'dark'], handle = () => undefined, cancel }, run) {
    const [width, dir, theme] = layout;
    let current = initial;
    const writes = [];
    let reads = 0;
    const set = value => { current = value; };
    await fixture(browser, origin, {
        payment_status() { reads++; return typeof current === 'function' ? current() : ok(current); },
        crypto_cancel_invoice: cancel,
    }, async (page, trace) => {
        await page.evaluate(async ({ dir, theme }) => {
            document.documentElement.dir = dir;
            (await import('/v1.3.5/theme.js?v=0.0.52')).applyMode(theme);
        }, { dir, theme });
        await run({ page, trace, writes, set, reads: () => reads });
        assert.ok(byAction(trace, 'payment_status').every(row => row.query.order_id === order && row.method === 'GET'));
    }, path, width, [], async page => {
        await page.clock.install({ time: new Date((now - 1) * 1000) });
        await page.clock.pauseAt(new Date(now * 1000));
        await page.route(url => ['test_account_info', 'notification_info'].includes(url.searchParams.get('actions')),
            route => route.fulfill(ok({})));
        await page.route(url => ['crypto_submit_hash', 'crypto_upload_receipt'].includes(url.searchParams.get('actions')), async route => {
            const req = route.request();
            const action = new URL(req.url()).searchParams.get('actions');
            assert.equal(req.method(), 'POST');
            assert.equal(req.headers().authorization, 'Bearer buyer');
            let body;
            if (action === 'crypto_upload_receipt') {
                const form = await new Request(origin, { method: 'POST', headers: req.headers(), body: req.postDataBuffer() }).formData();
                body = Object.fromEntries([...form].map(([key, value]) => [key, typeof value === 'string'
                    ? value : [value.name, value.type, value.size]]));
            } else {
                body = req.postDataJSON();
            }
            writes.push({ action, body });
            await route.fulfill(await handle(action, set) ?? refusal(503));
        });
    });
}

async function manual(browser, origin, layout) {
    const flow = 'direct_buy';
    const initial = report(flow, 'Unpaid', 'manual', 'hash');
    const pending = report(flow, 'AwaitingHash', 'manual', 'receipt');
    const accepted = report(flow, 'AwaitingHash', 'manual', 'review');
    await scenario(browser, origin, { initial, layout, handle(action, set) {
        if (action === 'crypto_submit_hash') {
            set(pending);
            return ok({ kind: 'hash_submitted_receipt_required', receipt_required: true, hash });
        }
        set(accepted);
        return ok({ order_id: order });
    } }, async ({ page, writes, reads, set }) => {
        await page.reload();
        await page.locator('[data-resume-crypto]').press('Enter');
        assert.equal(await page.locator('#hash-input').evaluate(node => node === document.activeElement), true);
        await page.locator('#hash-input').fill(hash);
        const beforeHash = reads();
        await page.locator('#hash-submit').evaluate(button => { button.click(); button.click(); });
        await page.locator('#crypto-receipt-pick').waitFor();
        assert.equal(reads() - beforeHash, 2);
        await page.reload();
        await page.locator('[data-resume-crypto]').press('Enter');
        assert.equal(await page.locator('#crypto-receipt-pick').evaluate(node => node === document.activeElement), true);
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
        await page.locator('[data-crypto-status]').press('Enter');
        await page.locator('[data-resume-crypto]').press('Enter');
        await page.locator('#crypto-receipt-file').setInputFiles(photo);
        const beforeReceipt = reads();
        await page.locator('#crypto-receipt-submit:enabled').evaluate(button => { button.click(); button.click(); });
        const confirmed = page.getByRole('heading', { name: 'در انتظار تایید ادمین' });
        await confirmed.waitFor();
        assert.equal(await confirmed.evaluate(node => node === document.activeElement), true);
        assert.equal(reads() - beforeReceipt, 2);
        assert.deepEqual(writes, [
            { action: 'crypto_submit_hash', body: { actions: 'crypto_submit_hash', order_id: order, hash } },
            { action: 'crypto_upload_receipt', body: { order_id: order, photo: [photo.name, photo.mimeType, photo.buffer.length] } },
        ]);
        await page.locator('[data-crypto-status]').press('Enter');
        await page.getByRole('heading', { name: 'رسید در انتظار بررسی است' }).waitFor();
        assert.equal(await page.locator('[data-resume-crypto]').count(), 0);
        set(report(flow, 'paid', 'manual', null, { operation_status: 'applied', is_service_ready: true, service: sub }));
        await page.reload();
        assert.equal(await page.locator('[data-ready-service]').getAttribute('href'),
            '#/services/' + encodeURIComponent(sub.username) + '/' + encodeURIComponent(sub.order_id));
    });
}

async function automated(browser, origin, flow, layout) {
    const initial = flow === 'recharge' ? 'Unpaid' : 'reject';
    await scenario(browser, origin, { initial: report(flow, initial, 'automated', 'hash'), layout, handle(action, set) {
        set(report(flow, 'AwaitingHash', 'automated', 'hash'));
        return ok({ kind: 'hash_submitted', receipt_required: false, hash });
    } }, async ({ page, writes, set, reads }) => {
        await page.reload();
        await page.locator('[data-resume-crypto]').press('Enter');
        await page.locator('#hash-input').fill(hash);
        await page.locator('#hash-submit').press('Enter');
        await page.locator('#watch-subtitle').waitFor();
        assert.equal(await page.locator('#crypto-receipt-pick').count(), 0);
        await page.getByText('وضعیت همین تراکنش را بررسی کنید.').waitFor();
        const beforeCheck = reads();
        const statusRead = page.waitForResponse(response => new URL(response.url()).searchParams.get('actions') === 'payment_status');
        await page.getByRole('button', { name: 'بررسی وضعیت' }).press('Enter');
        await statusRead;
        assert.equal(reads() - beforeCheck, 1, 'An explicit status-only check performs exactly one GET before the timer expires');
        await page.waitForFunction(() => document.querySelector('#watch-check')?.getAttribute('aria-busy') === null);
        assert.equal(await page.locator('#watch-check').evaluate(node => node === document.activeElement), true);
        set(report(flow, 'paid', 'automated', null, { crypto_delivery_pending: true }));
        await page.reload();
        await page.locator('#watch-subtitle').waitFor();
        assert.equal(await page.locator('[data-ready-service]').count(), 0);
        set(report(flow, 'paid', 'automated', null, { operation_status: flow === 'recharge' ? null : 'applied',
            is_service_ready: true, service: sub }));
        await page.clock.runFor(6000);
        if (flow === 'recharge') await page.getByRole('heading', { name: 'شارژ کیف پول تأیید شد' }).waitFor();
        else assert.equal(await page.getByRole('link', { name: 'مشاهدهٔ همین اشتراک' }).getAttribute('href'),
            '#/services/' + encodeURIComponent(sub.username) + '/' + encodeURIComponent(sub.order_id));
        assert.deepEqual(writes, [{ action: 'crypto_submit_hash', body: { actions: 'crypto_submit_hash', order_id: order, hash } }]);
    });
}

async function guards(browser, origin) {
    const initial = report('recharge', 'AwaitingHash', 'manual', 'receipt');
    for (const [label, change] of [['old server', { crypto_resume_v1: undefined }], ['foreign', { order_id: 'foreign' }],
        ['read only', { read_only: true }], ['expired', { payment_status: 'expire' }], ['paid', { payment_status: 'paid' }],
        ['refunded', { payment_status: 'paid', fulfillment: { outcome: 'refunded' } }],
        ['unproved', { crypto_resume_v1: { ...initial.crypto_resume_v1, verification_mode: null } }]]) {
        await scenario(browser, origin, { initial: { ...initial, ...change } }, async ({ page, writes }) => {
            await page.locator('.payment-outcome').waitFor();
            assert.equal(await page.locator('[data-resume-crypto], #crypto-receipt-pick').count(), 0, label);
            assert.equal(writes.length, 0, label);
        });
    }

    for (const change of ['accepted', 'foreign', 'closed', 'session', 'route']) {
        const response = hold();
        await scenario(browser, origin, { initial }, async ({ page, writes, set }) => {
            await page.locator('[data-resume-crypto]').press('Enter');
            await page.locator('#crypto-receipt-file').setInputFiles(photo);
            set(() => response.promise);
            const requested = page.waitForRequest(req => req.url().includes('actions=payment_status'));
            await page.locator('#crypto-receipt-submit:enabled').press('Enter');
            await requested;
            if (change === 'session') await page.evaluate(async () => (await import('/v1.3.5/state.js')).setToken('buyer'));
            if (change === 'route') await page.evaluate(() => { location.hash = '#/account'; });
            response.release(ok(change === 'accepted' ? report('recharge', 'AwaitingHash', 'manual', 'review')
                : change === 'foreign' ? { ...initial, order_id: 'foreign' }
                    : change === 'closed' ? { ...initial, payment_status: 'expire' } : initial));
            if (change === 'route') await page.locator('.account-pending').waitFor();
            else await page.locator('.payment-outcome').waitFor();
            assert.equal(await page.locator('#crypto-receipt-pick').count(), 0);
            assert.equal(writes.length, 0, change);
        });
    }
    await scenario(browser, origin, { initial }, async ({ page, writes }) => {
        await page.locator('[data-resume-crypto]').press('Enter');
        await page.locator('#crypto-receipt-file').setInputFiles(photo);
        await page.locator('#crypto-receipt-submit:enabled').evaluate(button => { button.click(); button.click(); });
        await page.getByRole('heading', { name: 'نتیجهٔ ارسال رسید مشخص نیست' }).waitFor();
        await page.reload();
        await page.locator('[data-resume-crypto]').waitFor();
        assert.equal(writes.length, 1, 'reload never repeats an uncertain receipt submission');
    });
    await scenario(browser, origin, { initial, handle: () => ok({ order_id: order }) }, async ({ page, writes, reads }) => {
        await page.locator('[data-resume-crypto]').press('Enter');
        await page.locator('#crypto-receipt-file').setInputFiles(photo);
        const before = reads();
        await page.locator('#crypto-receipt-submit:enabled').press('Enter');
        await page.getByRole('heading', { name: 'نتیجهٔ ارسال رسید مشخص نیست' }).waitFor();
        await page.getByRole('link', { name: 'تماس با پشتیبانی' }).waitFor();
        assert.equal(reads() - before, 2);
        await page.reload();
        await page.getByText(/ثبت رسید هنوز تأیید نشده است/).waitFor();
        assert.equal(writes.length, 1, 'an acknowledgement without a confirmed marker is read-only recovery');
    });

    await scenario(browser, origin, { initial: report('recharge', 'Unpaid', 'manual', 'hash'),
        cancel: ok({ kind: 'cancelled' }) }, async ({ page, trace, reads }) => {
        await page.locator('[data-resume-crypto]').press('Enter');
        const before = reads();
        await page.locator('#crypto-resume-cancel').evaluate(button => { button.click(); button.click(); });
        assert.equal(await page.evaluate(() => window.confirmSteps.length), 1);
        await page.evaluate(() => window.confirmSteps[0].answer(true));
        await page.locator('.account-pending').waitFor();
        assert.equal(reads() - before, 1);
        assert.deepEqual(byAction(trace, 'crypto_cancel_invoice').map(row => row.body), [
            { actions: 'crypto_cancel_invoice', order_id: order },
        ]);
    });
}

async function testOfflineCryptoResume(browser, origin, baseline = false) {
    if (baseline) {
        const initial = report('direct_buy', 'AwaitingHash', 'manual', 'receipt', { crypto_resume_v1: undefined });
        await scenario(browser, origin, { initial }, async ({ page, writes }) => {
            await page.reload();
            await page.locator('#watch-subtitle').waitFor();
            assert.equal(await page.locator('#crypto-receipt-pick, [data-resume-crypto]').count(), 0);
            assert.equal(writes.length, 0);
        });
        console.log('EXP-047 admitted baseline: an owned pending manual receipt has no continuation on reload.');
        return;
    }
    await manual(browser, origin, [320, 'rtl', 'dark']);
    await manual(browser, origin, [1280, 'ltr', 'light']);
    await automated(browser, origin, 'pending_action', [768, 'rtl', 'light']);
    await automated(browser, origin, 'recharge', [390, 'ltr', 'dark']);
    await guards(browser, origin);
    console.log('EXP-047 Chromium: four layouts, exact manual purchase/automated renewal/recharge, receipt guards and terminal delivery passed.');
}

module.exports = { testOfflineCryptoResume };
