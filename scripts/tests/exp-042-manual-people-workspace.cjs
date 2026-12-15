'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const {chromium, expect} = require('@playwright/test');
const {dailyJourney} = require('./exp-050-v1-journey.cjs');

const origin = process.argv[2];
const path = '/panel/manual_sales_people.php';
const alice = 'aaaaaaaaaaaaaaaa';
const bob = 'bbbbbbbbbbbbbbbb';
const subA = '1111111111111111';
const subB = '2222222222222222';
const orderA = '3333333333333333';
const free = '5555555555555555';
const subC = '6666666666666666';
const attach = 'eeeeeeeeeeeeeeee';
const provider = '9223372036854775999';

async function open(browser, role = 'owner', width = 1280, dir = 'rtl', theme = 'dark') {
    const context = await browser.newContext({viewport: {width, height: 900}, reducedMotion: 'reduce', serviceWorkers: 'block'});
    await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    const page = await context.newPage();
    page.setDefaultTimeout(5000);
    await page.addInitScript(({dir, theme}) => {
        localStorage.setItem('faoxima_theme', theme);
        addEventListener('DOMContentLoaded', () => { document.documentElement.dir = dir; }, {once: true});
    }, {dir, theme});
    if (role !== 'anonymous') {
        assert.equal((await context.request.get(origin + '/panel/fixture-login.php?role=' + role)).status(), 204);
    }
    return page;
}

async function visit(page, query = '', status = 200) {
    const response = await page.goto(origin + path + query, {waitUntil: 'domcontentloaded'});
    assert.equal(response.status(), status, query);
}

async function fits(page) {
    await page.evaluate(() => document.fonts.ready);
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `Viewport overflow: ${page.url()}`);
}

async function responsive(browser, width, dir, theme) {
    const page = await open(browser, 'owner', width, dir, theme);
    try {
        await visit(page);
        await expect(page.locator('html')).toHaveAttribute('dir', dir);
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        await expect(page.getByRole('heading', {level: 1})).toBeFocused();
        await fits(page);
        const total = page.getByRole('region', {name: 'کل دفتر فعال'}).locator('bdi').filter({hasText: '۳۶٬۸۹۳٬۴۸۸٬۱۴۷٬۴۱۹٬۱۰۳٬۲۶۴'}).first();
        await expect(total).toHaveAttribute('dir', 'ltr');
        await expect(total.locator('wbr')).toHaveCount(6);
        await page.getByRole('link', {name: 'ایجاد شخص', exact: true}).focus();
        await page.keyboard.press('Enter');
        await expect(page.locator('#create-title')).toBeFocused();
        const shots = process.env.FAOXIMA_PEOPLE_SCREENSHOTS;
        if (shots) {
            await fs.mkdir(shots, {recursive: true});
            await page.evaluate(() => window.scrollTo(0, 0));
            await page.screenshot({path: `${shots}/directory-${width}-${dir}-${theme}.png`, fullPage: true});
        }
        await visit(page, '?status=debtor');
        await page.locator(`main a[href*="person=${bob}"]`).focus();
        await page.keyboard.press('Enter');
        await expect(page.getByRole('heading', {name: 'پروندهٔ شخص'})).toBeFocused();
        await expect(page.locator('main')).toContainText('۳۶٬۸۹۳٬۴۸۸٬۱۴۷٬۴۱۹٬۱۰۳٬۲۳۰');
        await expect(page.getByRole('link', {name: /۲ سفارش نیازمند بررسی تسویه/})).toHaveAttribute('href', '#orders-title');
        await expect(page.locator('main img')).toHaveCount(0);
        await fits(page);
        await page.locator(`main a[href*="order=${orderA}"]`).click();
        await expect(page.getByRole('heading', {name: 'بدهکار تاریخی سفارش'})).toBeFocused();
        await expect(page.getByRole('link', {name: 'مشاهدهٔ سفارش و سوابق مالی'})).toHaveAttribute('href', 'manual_sales.php?order=' + orderA + '&from_person=' + bob);
        await page.getByRole('link', {name: 'مشاهدهٔ سفارش و سوابق مالی'}).click();
        const links = page.getByRole('region', {name: 'اتصال اشتراک و بدهکار تاریخی'});
        await expect(links.locator(`a[href="manual_sales_people.php?person=${alice}"]`)).toHaveCount(1);
        await expect(links.locator(`a[href="manual_sales_people.php?person=${bob}&order=${orderA}"]`)).toHaveCount(1);
        await expect(page.locator('main')).toContainText('۱۸,۴۴۶,۷۴۴,۰۷۳,۷۰۹,۵۵۱,۶۱۵');
        await expect(page.getByRole('heading', {name: 'تسویه نیازمند بررسی'})).toHaveCount(1);
        await expect(page.locator('main form:has([name="_action"][value="payment"]), main form:has([name="_action"][value="amount"])')).toHaveCount(0);
        await fits(page);
    } finally { await page.context().close(); }
}

function forms(page, kind) {
    return page.locator(`main form:has(input[name="kind"][value="${kind}"])`);
}

async function clickPost(page, form, fields = {}) {
    for (const [name, value] of Object.entries(fields)) await form.locator(`[name="${name}"]`).fill(value);
    const response = page.waitForResponse(item => item.request().method() === 'POST' && new URL(item.url()).pathname === path);
    await form.getByRole('button').click();
    assert.equal((await response).status(), 303);
    await page.waitForLoadState('domcontentloaded');
}

async function preview(page, kind, fields) {
    await clickPost(page, forms(page, kind), fields);
    const intent = new URL(page.url()).searchParams.get('preview');
    assert.match(intent, /^[0-9a-f]{48}$/);
    return intent;
}

const confirmForm = page => page.locator('main form:has(input[name="intent"])');

async function confirm(page) {
    await clickPost(page, confirmForm(page));
}

async function views(browser) {
    const page = await open(browser);
    try {
        await visit(page, '?q=' + encodeURIComponent('هم‌نام') + '&status=debtor');
        await expect(page.getByRole('table', {name: 'فهرست اشخاص'}).locator('tbody a')).toHaveCount(1);
        await expect(page.getByRole('table', {name: 'فهرست اشخاص'}).locator('tbody a')).toContainText(bob);
        await visit(page, '?status=settled&q=' + encodeURIComponent('هم‌نام'));
        await expect(page.getByRole('table', {name: 'فهرست اشخاص'}).locator('tbody a')).toContainText(alice);
        await visit(page, '?q=%25_%21');
        await expect(page.locator('main')).toContainText('در این صفحه شخصی پیدا نشد');
        await visit(page);
        await page.getByRole('link', {name: 'بعدی', exact: true}).click();
        await expect(page.locator('main table tbody tr')).toHaveCount(8);
        await expect(page.locator('main table tbody')).toContainText('cccccccccccccccc');
        for (const state of ['unassigned', 'orphan', 'retired', 'uncertain', 'failed', 'missing', 'conflict']) {
            await visit(page, '?review=' + state);
            await expect(page.getByRole('heading', {level: 1})).toBeFocused();
            if (state === 'retired' || state === 'orphan' || state === 'missing') {
                await expect(page.locator('main table a')).toHaveCount(0);
            }
        }
        await visit(page, '?person=' + alice + '&order=' + orderA, 404);
        await expect(page.getByRole('alert')).toBeFocused();
        await expect(page.locator('main a[href*="manual_sales.php?order="]')).toHaveCount(0);
        await visit(page, '?person=' + alice);
        await expect(page.getByRole('region', {name: 'اتصال‌های جاری اشتراک'})).toContainText(provider);
        await page.locator(`main a[href*="order=${free}"]`).click();
        await expect(page.locator('main')).toContainText('تسویهٔ بدون دریافت');

        await visit(page, '?person=' + bob);
        const csrf = await forms(page, 'subscription').locator('[name="_csrf"]').inputValue();
        await page.goto(origin + '/panel/manual_sales.php?order=' + orderA);
        await expect(page.locator('#order-title')).toContainText('فروش دستی');
        await expect(page.getByRole('heading', {name: 'تسویه نیازمند بررسی'})).toHaveCount(1);
        for (const fields of [{_action: 'payment', state: 'paid'}, {_action: 'amount', amount: '500'}]) {
            const denied = await page.context().request.post(origin + '/panel/manual_sales.php?order=' + orderA, {
                form: {_csrf: csrf, revision: '0', reason: 'Synthetic refusal', ...fields}, headers: {Origin: origin}, maxRedirects: 0,
            });
            assert.equal(denied.status(), 200);
            assert.match(await denied.text(), /role="alert"[^>]*>\s*<p>مبلغ ثبت‌شده در دفتر فعلی قابل تسویه یا اصلاح نیست/);
        }
        await page.reload();
        await expect(page.locator('#financial-history')).toContainText('سابقه‌ای ثبت نشده است');
        await expect(page.getByRole('link', {name: 'اشخاص فروش دستی', exact: true})).toHaveAttribute('href', 'manual_sales_people.php');
        await page.getByRole('link', {name: 'اشخاص فروش دستی', exact: true}).click();
        await expect(page.getByRole('heading', {level: 1})).toHaveText('اشخاص فروش دستی');
        await page.setExtraHTTPHeaders({'X-Fixture-Fault': 'directory'});
        await visit(page, '', 503);
        await expect(page.getByRole('alert')).toBeFocused();
        await expect(page.locator('main')).not.toContainText('کل دفتر فعال');
        await page.setExtraHTTPHeaders({});
        await page.getByRole('link', {name: 'بازخوانی'}).click();
        await expect(page.locator('main')).toContainText('کل دفتر فعال');
    } finally { await page.context().close(); }
}

async function writes(browser) {
    const page = await open(browser, 'admin');
    const other = await open(browser, 'owner');
    try {
        await visit(page);
        const beforeResults = await page.getByRole('region', {name: 'بدون انتساب معتبر'}).textContent();
        const name = 'شخص مرورگر <b>';
        const token = await preview(page, 'create', {name});
        await expect(page.getByRole('heading', {level: 1})).toBeFocused();
        await expect(page.locator('main')).toContainText(name);
        await expect(page.locator('main b')).toHaveCount(0);
        await page.keyboard.press('Enter');
        assert.equal(new URL(page.url()).searchParams.get('preview'), token, 'Enter on title submitted the confirmation');
        const csrf = await confirmForm(page).locator('[name="_csrf"]').inputValue();
        const forged = await other.context().request.post(origin + path, {form: {_action: 'confirm', intent: token},
            headers: {Origin: origin}, maxRedirects: 0});
        assert.equal(forged.status(), 403);
        await visit(other);
        const otherCsrf = await forms(other, 'create').locator('[name="_csrf"]').inputValue();
        const cross = await other.context().request.post(origin + path, {form: {_csrf: otherCsrf, _action: 'confirm', intent: token},
            headers: {Origin: origin}, maxRedirects: 0});
        assert.equal(cross.status(), 303);
        await visit(other);
        await expect(other.getByRole('alert')).toContainText('بازبینی معتبر نیست');
        await confirm(page);
        const newId = new URL(page.url()).searchParams.get('person');
        assert.match(newId, /^[0-9a-f]{16}$/);
        assert(![alice, bob].includes(newId));
        await expect(page.getByRole('status')).toContainText('شخص ایجاد شد');
        const replay = await page.context().request.post(origin + path, {form: {_csrf: csrf, _action: 'confirm', intent: token},
            headers: {Origin: origin}, maxRedirects: 0});
        assert.equal(replay.status(), 303);
        await visit(page, '?q=' + encodeURIComponent(name));
        await expect(page.locator('main table tbody tr')).toHaveCount(1);

        await visit(page, '?person=' + alice);
        const expired = await preview(page, 'subscription', {subscription: '7777777777777777'});
        assert.equal((await page.context().request.post(origin + '/panel/fixture-expire.php', {form: {intent: expired}})).status(), 204);
        await visit(page, '?preview=' + expired, 404);
        await expect(confirmForm(page)).toHaveCount(0);

        await visit(page, '?person=' + alice);
        await visit(other, '?person=' + bob);
        await preview(page, 'subscription', {subscription: subB});
        await preview(other, 'subscription', {subscription: subB});
        await confirm(page);
        await expect(page.getByRole('status')).toContainText('انتساب ثبت شد');
        await confirm(other);
        await expect(other.getByRole('alert')).toContainText('وضعیت آن تغییر کرده است');
        await expect(other.getByRole('region', {name: 'اتصال‌های جاری اشتراک'})).not.toContainText(subB);

        await preview(page, 'subscription', {subscription: subB});
        await confirm(page);
        await expect(page.getByRole('status')).toContainText('از قبل ثبت شده است');
        await preview(page, 'subscription', {subscription: subC});
        await confirm(page);
        const subscriptions = page.getByRole('region', {name: 'اتصال‌های جاری اشتراک'});
        await expect(subscriptions).toContainText(subB);
        await expect(subscriptions).toContainText(subC);
        await visit(page);
        assert.equal(await page.getByRole('region', {name: 'بدون انتساب معتبر'}).textContent(), beforeResults,
            'Initial subscription links must not change unassigned order totals');

        await visit(other, '?person=' + bob);
        await clickPost(other, forms(other, 'debtor'), {subscription: subB, order: attach});
        await expect(other.getByRole('alert')).toContainText('وضعیت آن تغییر کرده است');
        await preview(other, 'debtor', {subscription: subA, order: attach});
        await confirm(other);
        await expect(other.getByRole('heading', {name: 'بدهکار تاریخی سفارش'})).toBeFocused();
        await expect(other.locator('main')).toContainText(bob);
        await expect(other.getByRole('link', {name: 'مشاهدهٔ سفارش و سوابق مالی'})).toHaveAttribute('href', 'manual_sales.php?order=' + attach + '&from_person=' + bob);
        await visit(other, '?person=' + bob);
        await expect(other.locator('main')).toContainText('۳۶٬۸۹۳٬۴۸۸٬۱۴۷٬۴۱۹٬۱۰۳٬۲۴۳');
        await expect(other.getByRole('region', {name: 'اتصال‌های جاری اشتراک'})).not.toContainText(subA);
        await visit(page, '?person=' + alice + '&order=' + attach, 404);
        await visit(page);
        const read = page.getByRole('region', {name: 'بدون انتساب معتبر'});
        await expect(read).toContainText('۲۱ تومان');
        await expect(read).not.toContainText('۳۴ تومان');
    } finally { await page.context().close(); await other.context().close(); }
}

(async () => {
    assert.match(origin, /^http:\/\/127\.0\.0\.1:\d+$/, 'Use the isolated loopback fixture');
    const browser = await chromium.launch(process.env.CHROMIUM_BIN ? {executablePath: process.env.CHROMIUM_BIN} : {});
    try {
        for (const [width, dir, theme] of [[320, 'rtl', 'dark'], [390, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
            await responsive(browser, width, dir, theme);
            const page = await open(browser, 'owner', width, dir, theme);
            try {
                await dailyJourney(page, origin, {alice, bob, order: orderA});
            } finally { await page.context().close(); }
        }
        await views(browser);
        await writes(browser);
        console.log(`EXP-042 Chromium ${browser.version()}: four layouts, filters and pagination, evidence, settlement links, three staged operations, owner/admin, cross-session CSRF and intent, replay, conflict, expiration and exact reconciliation passed.`);
    } finally { await browser.close(); }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
