'use strict';

const assert = require('node:assert/strict');
const {join} = require('node:path');
const {mkdir} = require('node:fs/promises');
const {fixture, byAction, ok, refusal, confirm, pay, servicePath} = require('./exp-043-customer-journey.cjs');

const layouts = [[320, 'rtl', 'dark'], [390, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1440, 'rtl', 'light']];

async function applyLayout(page, dir, theme) {
    await page.evaluate(async ({dir, theme}) => {
        document.documentElement.dir = dir;
        (await import('/v1.3.5/theme.js?v=0.0.52')).applyMode(theme);
    }, {dir, theme});
}

async function capture(page, name) {
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, name);
    const output = process.env.EXP051_SCREENSHOTS;
    if (!output) return;
    await mkdir(output, {recursive: true});
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({path: join(output, name + '.png'), animations: 'disabled', fullPage: true});
}

async function accountJourney(browser, origin, [width, dir, theme]) {
    let accountReads = 0;
    let pendingReads = 0;
    await fixture(browser, origin, {
        user_info: () => ++accountReads === 1 ? ok(null) : ok({balance: 45000, count_order: 1, count_payment: 1}),
        pending_payments: () => ++pendingReads <= 2 ? ok({pending: []}) : ok({pending: [
            {order_id: 'EXP051 synthetic order', status: 'Unpaid', amount: 12500},
        ]}),
    }, async (page, trace) => {
        await applyLayout(page, dir, theme);
        await page.getByText('اطلاعات حساب یافت نشد.', {exact: true}).waitFor();
        await page.getByRole('button', {name: 'تلاش مجدد', exact: true}).press('Enter');
        await page.locator('.account-pending-results[data-state="empty"]').waitFor({state: 'attached'});
        const pending = page.getByRole('region', {name: 'پیگیری پرداخت‌ها'});
        assert.equal(await pending.locator('h2').evaluate(node => node === document.activeElement), true);
        await pending.getByRole('button', {name: 'به‌روزرسانی فهرست پرداخت‌ها'}).press('Enter');
        const row = pending.getByRole('link', {name: /EXP051 synthetic order/});
        await row.waitFor();
        assert.equal(await row.getAttribute('href'), '#/watch/EXP051%20synthetic%20order');
        assert.equal(byAction(trace, 'user_info').length, 2);
        assert.equal(byAction(trace, 'pending_payments').length, 3);
        assert.equal(trace.filter(request => request.method !== 'GET').length, 0);
        await capture(page, `account-${width}-${dir}-${theme}`);
        await page.evaluate(async () => {
            const {setToken} = await import('/v1.3.5/state.js?v=0.0.52');
            setToken('replacement-exp051-fixture');
        });
        await pending.getByRole('button', {name: 'به‌روزرسانی فهرست پرداخت‌ها'}).press('Enter');
        await pending.getByText('نشست تغییر کرده است. حساب را در نشست فعلی دوباره باز کنید.', {exact: true}).waitFor();
        assert.equal(await row.count(), 0, 'Previous account rows are no longer presented');
        assert.equal(byAction(trace, 'pending_payments').length, 3, 'A stale view does not read for the replacement account');
        assert.equal(byAction(trace, 'user_info').length, 2);
    }, '#/account?payments=1', width);
}

async function subscriptionJourney(browser, origin) {
    await fixture(browser, origin, {
        invoices: trace => {
            const page = Number(byAction(trace, 'invoices').at(-1).query.page);
            return ok({items: [{username: 'synthetic-plan-' + page, id_invoice: 'order-' + page, status: 'active'}],
                page, total: 16, total_pages: 2});
        },
        service: refusal(503),
    }, async (page, trace) => {
        await page.getByRole('button', {name: 'بعدی'}).press('Enter');
        await page.getByRole('heading', {name: 'synthetic-plan-2'}).waitFor();
        assert.equal(await page.locator('#services-results-label').evaluate(node => node === document.activeElement), true);
        await page.goto(origin + '/' + servicePath);
        const paid = page.getByRole('link', {name: 'وضعیت پرداخت‌ها'});
        await paid.waitFor();
        assert.equal(await paid.getAttribute('href'), '#/account?payments=1');
        assert.deepEqual(byAction(trace, 'invoices').map(request => request.query.page), ['1', '2']);
    }, '#/services', 320);
}

async function currencyJourney(browser, origin) {
    let reads = 0;
    await fixture(browser, origin, {
        purchase: {status: 200, json: pay},
        payment_methods: ok({methods: [{id: 'crypto_offline', kind: 'crypto_offline', label: 'ارز آزمایشی'}]}),
        crypto_currencies: () => ++reads === 1 ? refusal(503) : ok({currencies: []}),
    }, async (page, trace) => {
        await page.locator('[data-id="fx-a"]').press('Enter');
        await page.locator('#do-purchase').press('Enter');
        await confirm(page, 1);
        await page.locator('[data-method="crypto_offline"]').press('Enter');
        await page.getByRole('button', {name: 'بازخوانی فهرست ارزها'}).press('Enter');
        await page.getByRole('heading', {name: 'ارزی فعال نیست'}).waitFor();
        assert.equal(await page.locator('#crypto-list').getAttribute('aria-busy'), 'false');
        assert.deepEqual(byAction(trace, 'crypto_currencies').map(request => request.method), ['GET', 'GET']);
        assert.deepEqual(byAction(trace, 'payment_init'), []);
        await capture(page, 'currency-empty-320');
    }, '#/buy', 320);
}

async function testV1Acceptance(browser, origin) {
    for (const layout of layouts) await accountJourney(browser, origin, layout);
    await subscriptionJourney(browser, origin);
    await currencyJourney(browser, origin);
    console.log('EXP-051 Chromium: four account layouts, explicit GET refresh, keyboard pagination, exact payment return, and distinct unavailable/empty currencies passed.');
}

async function testRenameEdit(page, name, token) {
    await page.getByRole('link', {name: 'ویرایش نام پیشنهادی'}).press('Enter');
    const entry = page.getByRole('textbox', {name: 'نام جدید'});
    await entry.waitFor();
    assert.equal(await entry.inputValue(), name);
    assert.equal(await entry.evaluate(node => node === document.activeElement), true);
    assert.equal(await page.getByRole('button', {name: 'تأیید تغییر نام'}).count(), 0);
    await page.goBack();
    await page.getByRole('button', {name: 'تأیید تغییر نام'}).waitFor();
    assert.equal(await page.locator('input[name=intent]').inputValue(), token);
    await capture(page, 'admin-rename-preview');
}

async function testInventoryLedger(page, origin, reference) {
    await page.goto(origin + '/panel/rebecca_inventory.php?panel=main&view=claims&source=manual&reference=' + reference);
    const evidence = page.getByRole('heading', {name: 'شواهد سفارش محلی'});
    await evidence.waitFor();
    const card = evidence.locator('..');
    assert.match(await card.innerText(), /مبنای دفتر مالی\s+فعال/);
    assert.match(await card.innerText(), /ماندهٔ ثبت‌شده\s+0 تومان/);
    await capture(page, 'admin-inventory-ledger');
    await page.goto(origin + '/panel/rebecca_inventory.php?panel=main&view=claims&source=manual&reference=2000000000000001');
    await page.getByText('اثر مالی قابل تأیید نیست', {exact: true}).waitFor();
}

module.exports = {testV1Acceptance, testRenameEdit, testInventoryLedger};

if (require.main === module) {
    (async () => {
        const [surface, origin] = process.argv.slice(2);
        assert.match(origin ?? '', /^http:\/\/127\.0\.0\.1:[0-9]+$/, 'Use the disposable loopback admin fixture');
        assert.ok(['rename', 'inventory'].includes(surface), 'Specify rename or inventory');
        const {chromium} = require('playwright');
        const browser = await chromium.launch(process.env.CHROMIUM_BIN ? {executablePath: process.env.CHROMIUM_BIN} : {});
        try {
            const page = await browser.newPage({viewport: {width: 425, height: 900}, reducedMotion: 'reduce'});
            await page.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
            assert.equal((await page.request.get(origin + '/panel/fixture-login.php?role=admin')).status(), 204);
            if (surface === 'inventory') await testInventoryLedger(page, origin, '20000000000000aa');
            else {
                await page.goto(origin + '/panel/manual_subscription_rename.php?subscription=1111111111111111');
                const entry = page.getByRole('textbox', {name: 'نام جدید'});
                await entry.fill('web_new');
                await entry.press('Enter');
                await page.getByRole('button', {name: 'تأیید تغییر نام'}).waitFor();
                await testRenameEdit(page, 'web_new', await page.locator('input[name=intent]').inputValue());
            }
        } finally { await browser.close(); }
    })().catch(error => { console.error(error); process.exitCode = 1; });
}
