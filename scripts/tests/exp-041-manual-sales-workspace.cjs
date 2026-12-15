'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const {chromium, expect} = require('@playwright/test');

const [, , candidate, baseline] = process.argv;
const known = '1111111111111111';
const unknown = '2222222222222222';
const free = '4444444444444444';
const provider = '9223372036854775999';
const endpoint = '/panel/manual_sales.php';
const layouts = [[320, 'rtl', 'dark'], [390, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']];

function originIsIsolated(origin) {
    return /^http:\/\/127\.0\.0\.1:\d+$/.test(origin ?? '');
}

async function fixturePage(browser, origin, {width = 1280, dir = 'rtl', theme = 'dark', role = 'owner'} = {}) {
    const context = await browser.newContext({viewport: {width, height: 900}, reducedMotion: 'reduce', serviceWorkers: 'block'});
    await context.route('**/*', route => {
        const url = new URL(route.request().url());
        return url.origin === origin ? route.continue() : route.abort('blockedbyclient');
    });
    const page = await context.newPage();
    await page.addInitScript(({dir, theme}) => {
        localStorage.setItem('faoxima_theme', theme);
        addEventListener('DOMContentLoaded', () => { document.documentElement.dir = dir; }, {once: true});
    }, {dir, theme});
    if (role !== 'anonymous') {
        const login = await context.request.get(origin + '/panel/fixture-login.php?role=' + role);
        assert.equal(login.status(), 204);
    }
    return page;
}

const form = (page, action) => page.locator(`main form:has([name="_action"][value="${action}"])`);
const field = (target, name) => target.locator(`[name="${name}"]`);
const current = (page, key) => new URL(page.url()).searchParams.get(key);
const fact = (target, label) => target.locator('dl div').filter({has: target.page().locator('dt', {hasText: label})}).locator('dd');

async function visit(page, origin, query = '') {
    const response = await page.goto(origin + endpoint + query, {waitUntil: 'domcontentloaded'});
    assert.equal(response.status(), 200, query);
    return response;
}

async function fits(page) {
    await page.evaluate(() => document.fonts.ready);
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth),
        `Page overflow at ${page.viewportSize().width}, ${new URL(page.url()).search}`);
}

async function layout(browser, width, dir, theme) {
    const page = await fixturePage(browser, candidate, {width, dir, theme});
    try {
        await visit(page, candidate, '?subscription=' + known);
        await expect(page.locator('html')).toHaveAttribute('dir', dir);
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        const detail = page.getByRole('region', {name: 'جزئیات اشتراک', exact: true});
        await expect(fact(detail, 'شناسهٔ حساب در پنل سرویس')).toHaveText(provider);
        await expect(fact(detail, 'کد اشتراک در دفتر دستی')).toHaveText(known);
        await expect(fact(detail, 'مانده بدهی')).toContainText('۱۲۰,۰۰۰');
        await expect(page.locator('#subscription-title')).toBeFocused();
        await fits(page);
        await page.locator('main table a[href*="order="]').filter({hasText: known}).click();
        assert.equal(current(page, 'order'), known);
        assert.equal(current(page, 'from'), 'sub');
        const order = page.getByRole('region', {name: 'سفارش · فروش دستی'});
        await expect(fact(order, 'وضعیت عملیات سفارش')).toHaveText('تحویل تأییدشده');
        await expect(fact(order, 'وضعیت پرداخت')).toHaveText('پرداخت‌نشده');
        await fits(page);
        await page.getByRole('link', {name: 'سوابق مالی سفارش', exact: true}).focus();
        await page.keyboard.press('Enter');
        await expect(page.locator('#financial-history')).toBeFocused();
        await expect(page.locator('#financial-history')).toContainText('سند آزمایشی <img>');
        await expect(page.locator('#financial-history img')).toHaveCount(0);
        const history = page.getByRole('table', {name: 'سوابق مالی سفارش'});
        await expect(history.getByRole('columnheader')).toHaveCount(4);
        assert.equal(await history.evaluate(table => getComputedStyle(table).display), width <= 600 ? 'block' : 'table');
        const shots = process.env.FAOXIMA_MANUAL_SCREENSHOTS;
        if (shots) {
            await fs.mkdir(shots, {recursive: true});
            await page.screenshot({path: `${shots}/order-${width}-${dir}-${theme}.png`, fullPage: true});
        }
        await page.getByRole('navigation', {name: 'مسیر فروش دستی'}).getByRole('link', {name: 'سفارش‌های اشتراک'}).click();
        assert.equal(current(page, 'subscription'), known);
        await page.getByRole('link', {name: 'تمدید اشتراک'}).click();
        await expect(fact(page.locator('main'), 'شناسهٔ حساب در پنل سرویس')).toHaveText(provider);
        await fits(page);
    } finally {
        await page.context().close();
    }
}

async function accessAndErrors(browser) {
    const compare = [];
    for (const host of [baseline, candidate]) {
        const statuses = [];
        for (const role of ['anonymous', 'owner', 'admin', 'seller', 'support']) {
            const page = await fixturePage(browser, host, {role});
            const request = page.context().request;
            const url = host + endpoint + '?order=' + known;
            statuses.push((await request.get(url, {maxRedirects: 0})).status());
            statuses.push((await request.post(url, {
                headers: {Origin: host}, form: {_action: 'payment', state: 'paid', revision: '2'}, maxRedirects: 0,
            })).status());
            await page.context().close();
        }
        compare.push(statuses);
    }
    assert.deepEqual(compare[1], compare[0], 'Access parity changed');
    assert.deepEqual(compare[1], [303, 303, 200, 403, 200, 403, 403, 403, 403, 403]);

    const page = await fixturePage(browser, candidate, {width: 320});
    try {
        await visit(page, candidate, '?order=' + free);
        await expect(fact(page.locator('main'), 'وضعیت پرداخت')).toHaveText('رایگان');
        await expect(form(page, 'payment')).toHaveCount(0);
        await visit(page, candidate, '?subscription=' + unknown);
        await expect(fact(page.locator('main'), 'شناسهٔ حساب در پنل سرویس')).toHaveText('نامشخص');
        await visit(page, candidate, '?subscription=' + unknown + '&remove=choose');
        await expect(page.getByRole('link', {name: 'حذف کامل'})).toHaveCount(0);
        await visit(page, candidate, '?subscription=' + unknown + '&remove=full');
        await expect(form(page, 'delete_subscription')).toHaveCount(0);
        await expect(page.locator('main')).toContainText('حذف سرویس از این بخش مجاز نیست');
        await visit(page, candidate, '?subscription=9999999999999999');
        await expect(page.getByRole('alert')).toBeFocused();
        await expect(page.getByRole('alert')).toContainText('اشتراک دستی پیدا نشد');
        await visit(page, candidate, '?tab=renew&lookup=expired');
        await expect(page.getByRole('alert')).toContainText('جست‌وجو منقضی شده است');
        await visit(page, candidate, '?tab=sale&preview=expired');
        await expect(page.getByRole('alert')).toContainText('پیش‌نمایش منقضی شده است');
        await expect(form(page, 'submit')).toHaveCount(0);
        await page.setExtraHTTPHeaders({'X-Manual-Fixture-Fault': 'history'});
        await visit(page, candidate, '?order=' + known + '&events=1');
        const alert = page.getByRole('alert');
        await expect(alert).toBeFocused();
        await expect(alert).toContainText('خواندن سوابق مالی سفارش ممکن نشد');
        await expect(page.locator('#financial-history')).toContainText('سوابق مالی در دسترس نیست');
        await page.setExtraHTTPHeaders({});
        const readOnly = page.waitForRequest(request => request.isNavigationRequest() && request.url().includes('events=1'));
        await alert.getByRole('link', {name: 'بازخوانی همین صفحه'}).click();
        assert.equal((await readOnly).method(), 'GET');
        await expect(page.getByRole('alert')).toHaveCount(0);
        assert.equal(current(page, 'order'), known);
        assert.equal(current(page, 'events'), '1');
    } finally {
        await page.context().close();
    }
}

async function trace(page, origin) {
    const response = await page.context().request.get(origin + '/fixture-last.json');
    assert(response.ok());
    return response.json();
}

async function readParity(browser) {
    const pages = await Promise.all([baseline, candidate].map(host => fixturePage(browser, host)));
    const paths = ['', '?tab=orders&sort=amount&status=unpaid', '?tab=sale', '?tab=renew', '?tab=attach',
        '?subscription=' + known, '?order=' + known, '?order=' + known + '&events=1',
        '?subscription=' + unknown + '&remove=ledger', '?order=' + free + '&remove=order'];
    const times = [[], []];
    const counts = [];
    try {
        for (let pass = 0; pass <= 6; pass++) {
            for (const path of paths) {
                const traces = [];
                for (const i of pass % 2 ? [1, 0] : [0, 1]) {
                    const host = [baseline, candidate][i];
                    await visit(pages[i], host, path);
                    const {milliseconds, identityReads, schemaWrites, ...result} = await trace(pages[i], host);
                    const detail = path === '?subscription=' + known || path.startsWith('?order=' + known);
                    assert.equal(identityReads, detail ? 1 : 0, 'Exact detail retains one person read');
                    assert.equal(schemaWrites, 0, 'No request DDL');
                    if (pass) times[i].push(milliseconds);
                    traces[i] = {...result, sql: result.sql.sort()};
                }
                assert.deepEqual(traces[1], traces[0], `SQL workload / provider read parity: ${path}`);
                assert(traces[1].provider.every(([kind]) => kind === 'read'));
                if (!pass) counts.push(traces[1].reads);
            }
        }
        const medians = times.map(values => values.sort((a, b) => a - b)[Math.floor(values.length / 2)].toFixed(2));
        console.log(`Read parity: ${paths.length} routes and ${times[0].length} measured requests per revision; same SQL and provider sequence, SELECT counts ${counts}; warm median ${medians[0]}/${medians[1]} ms (base/candidate).`);
    } finally {
        await Promise.all(pages.map(page => page.context().close()));
    }
}

function normalizedUrl(value) {
    const url = new URL(value);
    const args = [...url.searchParams].map(([key, val]) =>
        [key, ['order', 'subscription', 'from_order', 'lookup', 'target', 'preview', 'edit'].includes(key) && val ? '<opaque>' : val]);
    return [url.pathname, args];
}

async function postForm(page, action, wire, button) {
    const target = form(page, action);
    const request = page.waitForRequest(req => req.method() === 'POST' && new URL(req.url()).pathname === endpoint);
    const result = page.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === endpoint);
    await (button ?? target.locator('button[type="submit"],button[name="_action"],button:not([type])').first()).click();
    const [sent, response] = await Promise.all([request, result]);
    const inputs = new URLSearchParams(sent.postData());
    assert.match(inputs.get('_csrf'), /^[0-9a-f]{64}$/);
    assert.equal(inputs.get('_action'), action);
    const fields = [...inputs].map(([key, value]) => [key, key === '_csrf' ? '<token>' : key === 'username' || key === 'q' ? '<name>' : value]);
    await page.waitForLoadState('domcontentloaded');
    const location = response.headers().location;
    wire.push([action, normalizedUrl(sent.url()), fields, response.status(),
        location ? normalizedUrl(new URL(location, sent.url()).href) : null]);
    return response;
}

async function prepare(page, wire, fields) {
    const target = form(page, 'prepare');
    for (const [key, value] of Object.entries(fields)) {
        const input = field(target, key);
        if (await input.evaluate(node => node.tagName === 'SELECT')) {
            await input.selectOption(value);
        } else {
            await input.fill(value);
        }
    }
    assert.equal((await postForm(page, 'prepare', wire)).status(), 303);
    assert.match(current(page, 'preview'), /^[0-9a-f]{24}$/);
}

async function journey(browser, origin, revised) {
    const page = await fixturePage(browser, origin);
    const wire = [];
    const name = revised ? 'workspace-candidate' : 'workspace-baseline';
    const reason = 'same-fixture-reason';
    try {
        await visit(page, origin, '?tab=sale');
        await prepare(page, wire, {username: name, panel: 'w1', volume: '4', days: '10', price: '34000', paid: 'no'});
        if (revised) {
            const heading = page.locator('#preview-title');
            await expect(heading).toBeFocused();
            await page.keyboard.press('Enter');
            assert(current(page, 'preview'), 'Enter on heading must not submit');
            await expect(form(page, 'submit')).toContainText('۳۴,۰۰۰ تومان');
        }
        assert.equal((await postForm(page, 'submit', wire)).status(), 303);
        const sub = current(page, 'subscription');
        assert.match(sub, /^[0-9a-f]{16}$/);
        assert.equal(current(page, 'from_order'), sub);
        await expect(page.locator('#subscription-url')).toHaveValue('https://manual-fixture.invalid/' + name);
        await expect(page.locator('main')).toContainText('۳۴,۰۰۰');
        await expect(page.getByRole('link', {name: 'اتصال اولیهٔ شخص به اشتراک'})).toHaveCount(1);
        await expect(page.getByRole('link', {name: 'انتخاب بدهکار تاریخی سفارش'})).toHaveCount(1);

        await page.locator(`a[href*="tab=renew"][href*="subscription=${sub}"]`).click();
        assert.equal(current(page, 'subscription'), sub);
        await prepare(page, wire, {volume: '14', days: '24', price: '0', paid: 'no'});
        if (revised) {
            await expect(form(page, 'submit')).toContainText('رایگان');
            await expect(form(page, 'submit')).toContainText(sub);
        }
        assert.equal((await postForm(page, 'submit', wire)).status(), 303);
        assert.equal(current(page, 'subscription'), sub);
        assert.notEqual(current(page, 'from_order'), sub);
        await expect(page.getByRole('link', {name: 'انتخاب بدهکار تاریخی سفارش'})).toHaveCount(1);

        await visit(page, origin, '?tab=attach');
        await field(form(page, 'lookup'), 'q').fill(name);
        assert.equal((await postForm(page, 'lookup', wire)).status(), 303);
        await page.locator('a[href*="target="]').click();
        assert(current(page, 'target'));
        await prepare(page, wire, {price: '7000'});
        if (revised) {
            await expect(page.locator('#preview-effect')).toContainText('اعتبار و حجم اشتراک همان مقادیر فعلی');
            await expect(form(page, 'submit')).toContainText(sub);
        }
        assert.equal((await postForm(page, 'submit', wire)).status(), 303);
        const debt = current(page, 'order');
        assert.match(debt, /^[0-9a-f]{16}$/);
        assert.notEqual(debt, sub);
        await expect(page.getByRole('link', {name: 'انتخاب بدهکار تاریخی سفارش'})).toHaveCount(1);
        await field(form(page, 'payment'), 'reason').fill(reason);
        assert.equal((await postForm(page, 'payment', wire)).status(), 303);
        await expect(page.locator('main')).toContainText(reason);

        await field(form(page, 'amount'), 'amount').fill('9000');
        await field(form(page, 'amount'), 'reason').fill(reason);
        assert.equal((await postForm(page, 'amount', wire)).status(), 303);
        await expect(page.locator('main')).toContainText('۹,۰۰۰');
        assert.equal(await field(form(page, 'payment'), 'state').inputValue(), 'paid');
        await page.locator(`a[href*="remove=order"][href*="order=${debt}"]`).click();
        if (revised) {
            await expect(page.locator('#remove-order-title')).toBeFocused();
            await expect(form(page, 'delete_order')).toContainText('سرویس روی پنل باقی می‌ماند');
        }
        assert.equal((await postForm(page, 'delete_order', wire)).status(), 303);
        await visit(page, origin, '?order=' + debt);
        await expect(page.locator('main')).toContainText('سفارش دستی پیدا نشد');
        await visit(page, origin, '?subscription=' + sub + '&delivery=1');
        if (revised) await expect(page.locator('#delivery-title')).toBeFocused();
        await expect(page.locator('#subscription-url')).toHaveValue('https://manual-fixture.invalid/' + name);
        await expect(page.locator('main')).toContainText('۳۴,۰۰۰');

        await page.locator(`a[href*="remove=choose"][href*="subscription=${sub}"]`).click();
        await page.locator(`a[href*="remove=full"][href*="subscription=${sub}"]`).click();
        if (revised) {
            await expect(form(page, 'delete_subscription')).toHaveAccessibleDescription(/لینک قطع می‌شود/);
        }
        assert.equal((await postForm(page, 'delete_subscription', wire)).status(), 303);
        await visit(page, origin, '?subscription=' + sub);
        await expect(page.locator('main')).toContainText('اشتراک دستی پیدا نشد');
        return wire;
    } finally {
        await page.context().close();
    }
}

async function personJourney(browser) {
    const page = await fixturePage(browser, candidate, {width: 320, role: 'admin'});
    const currentName = 'شخص فعلی مرورگر';
    const debtorName = 'بدهکار تاریخی مرورگر';
    const submit = async name => {
        await Promise.all([page.waitForNavigation(), page.getByRole('button', {name, exact: true}).click()]);
    };
    const create = async name => {
        await page.getByRole('textbox', {name: 'نام شخص', exact: true}).fill(name);
        await submit('بازبینی ایجاد شخص');
        await expect(page.getByRole('heading', {level: 1})).toBeFocused();
        await submit('تأیید ایجاد شخص');
        const id = current(page, 'selected');
        assert.match(id, /^[0-9a-f]{16}$/);
        await expect(page.getByRole('status')).toContainText('شخص ایجاد شد');
        await expect(page.locator('select[name="person"]')).toHaveValue(id);
        return id;
    };
    const bind = async (label, destination, id) => {
        await submit('بازبینی انتساب');
        await expect(page.getByRole('heading', {level: 1})).toBeFocused();
        await fits(page);
        await submit(label);
        assert.equal(current(page, destination), id);
        await expect(page.getByRole('status')).toContainText('انتساب ثبت شد');
    };
    try {
        await visit(page, candidate);
        await expect(page.getByRole('main').getByRole('link', {name: 'اشخاص فروش دستی', exact: true})).toHaveAttribute('href', 'manual_sales_people.php');
        await visit(page, candidate, '?subscription=' + known);
        await page.getByRole('link', {name: 'اتصال اولیهٔ شخص به اشتراک'}).click();
        await expect(page.getByRole('heading', {name: 'انتخاب شخص برای اشتراک'})).toBeFocused();
        const id = await create(currentName);
        await bind('تأیید اتصال اولیهٔ اشتراک', 'subscription', known);
        await page.getByRole('link', {name: currentName, exact: true}).click();
        assert.equal(current(page, 'person'), id);
        await expect(page.getByRole('region', {name: 'اتصال‌های جاری اشتراک'})).toContainText(known);
        await page.getByRole('link', {name: 'انتخاب اشتراک از دفتر دستی'}).click();
        await page.locator(`main a[href*="subscription=${free}"]`).click();
        await page.getByRole('link', {name: 'اتصال اولیهٔ شخص به اشتراک'}).click();
        await page.getByRole('textbox', {name: 'جست‌وجو با نام یا شناسهٔ شخص'}).fill(id);
        await submit('جست‌وجو');
        await page.locator('select[name="person"]').selectOption(id);
        await bind('تأیید اتصال اولیهٔ اشتراک', 'subscription', free);
        await page.getByRole('link', {name: currentName, exact: true}).click();
        let subscriptions = page.getByRole('region', {name: 'اتصال‌های جاری اشتراک'});
        await expect(subscriptions).toContainText(free);
        await subscriptions.locator(`a[href*="subscription=${known}"]`).click();
        await page.locator(`main a[href*="order=${known}"][href*="from=sub"]`).click();
        await expect(page.getByRole('region', {name: 'اتصال اشتراک و بدهکار تاریخی'})).toContainText('بدون بدهکار ثبت‌شده');
        await page.getByRole('link', {name: 'انتخاب بدهکار تاریخی سفارش'}).click();
        const debtor = await create(debtorName);
        assert.notEqual(debtor, id);
        await bind('تأیید ثبت بدهکار تاریخی سفارش', 'order', known);
        await expect(page.getByRole('link', {name: currentName, exact: true})).toHaveAttribute('href', 'manual_sales_people.php?person=' + id);
        await page.getByRole('link', {name: debtorName, exact: true}).click();
        assert.equal(current(page, 'person'), debtor);
        assert.equal(current(page, 'order'), known);
        await expect(page.locator('main')).toContainText('مانده دارد');
        await page.getByRole('link', {name: 'مشاهدهٔ سفارش و سوابق مالی'}).click();
        const payment = form(page, 'payment');
        await field(payment, 'reason').fill('تسویهٔ آزمایشی پرونده');
        await payment.getByRole('button').click();
        await expect(page.locator('#financial-history')).toContainText('تسویهٔ آزمایشی پرونده');
        await page.getByRole('link', {name: debtorName, exact: true}).click();
        assert.equal(current(page, 'person'), debtor);
        await expect(page.locator('main')).toContainText('دریافت ثبت‌شده');
        await page.getByRole('link', {name: 'پروندهٔ شخص', exact: true}).click();
        await expect(page.locator('main')).toContainText('۱۲۰٬۰۰۰');
        await page.getByRole('region', {name: 'سفارش‌های دارای بدهکار تاریخی'}).locator(`a[href*="order=${known}"]`).click();
        await page.getByRole('link', {name: 'مشاهدهٔ سفارش و سوابق مالی'}).click();
        await field(form(page, 'payment'), 'reason').fill('ابطال آزمایشی پرونده');
        await form(page, 'payment').getByRole('button').click();
        await page.getByRole('link', {name: debtorName, exact: true}).click();
        await expect(page.locator('main')).toContainText('مانده دارد');
        await fits(page);
        console.log('PLAT-033 Chromium: two independent subscription bindings, distinct historical debtor, exact order settlement/reversal and dossier return.');
    } finally { await page.context().close(); }
}

async function lookupTarget(browser) {
    const page = await fixturePage(browser, candidate, {role: 'admin'});
    try {
        await visit(page, candidate, '?tab=renew');
        const wire = [];
        await field(form(page, 'lookup'), 'q').fill('known-fixture');
        await postForm(page, 'lookup', wire);
        const matched = page.locator('main table tr').filter({hasText: 'known-fixture'});
        await expect(matched).toHaveCount(2);
        // The target key has always been opaque on the wire. The local ID must identify the chosen record.
        await matched.filter({hasText: '5555555555555555'}).getByRole('link').click();
        const key = current(page, 'target');
        const section = page.locator('main');
        const id = await fact(section, 'کد اشتراک در دفتر دستی').innerText();
        assert.equal(id, '5555555555555555');
        await expect(fact(section, 'شناسهٔ حساب در پنل سرویس')).toHaveText('نامشخص');
        await prepare(page, wire, {volume: '8', days: '12', price: '200', paid: 'yes'});
        await expect(form(page, 'submit')).toContainText(id);
        await page.getByRole('navigation', {name: 'مسیر فروش دستی'}).getByRole('link', {name: 'فرم سفارش'}).click();
        assert.equal(current(page, 'target'), key);
        await expect(field(form(page, 'prepare'), 'volume')).toHaveValue('8');
        assert(!wire.some(([action]) => action === 'submit'));
    } finally {
        await page.context().close();
    }
}

async function historicalRecovery(browser, width, dir, theme) {
    const page = await fixturePage(browser, candidate, {width, dir, theme});
    const order = '3333333333333333';
    try {
        await visit(page, candidate, '?order=' + known);
        const csrf = await field(form(page, 'payment'), '_csrf').inputValue();
        await visit(page, candidate, '?order=' + order);
        await expect(page.locator('#order-title')).toBeFocused();
        await expect(page.locator('main')).toContainText('۱۸,۴۴۶,۷۴۴,۰۷۳,۷۰۹,۵۵۱,۶۱۵');
        await expect(page.locator('main')).toContainText('تأیید تحویلِ این سفارش نیازمند بررسی مالی است');
        for (const action of ['verify', 'payment', 'amount']) await expect(form(page, action)).toHaveCount(0);
        const response = await page.context().request.post(candidate + endpoint + '?order=' + order, {
            form: {_csrf: csrf, _action: 'verify'}, headers: {Origin: candidate}, maxRedirects: 0,
        });
        assert.equal(response.status(), 303);
        assert.deepEqual((await trace(page, candidate)).provider, []);
        await fits(page);
        await visit(page, candidate, '?order=7777555533331111');
        await expect(fact(page.locator('main'), 'وضعیت پرداخت')).toHaveText('دریافت ثبت‌شده');
        await expect(form(page, 'verify')).toHaveCount(1);
        await expect(form(page, 'payment')).toHaveCount(0);
        await fits(page);
    } finally { await page.context().close(); }
}

(async () => {
    if (baseline === '--historical') {
        assert(originIsIsolated(candidate));
        const browser = await chromium.launch(process.env.CHROMIUM_BIN ? {executablePath: process.env.CHROMIUM_BIN} : {});
        try {
            for (const [width, dir, theme] of layouts) await historicalRecovery(browser, width, dir, theme);
            console.log('PLAT-035 Chromium: four layouts, exact historical amount, blocked verification, and prior payment evidence.');
        } finally { await browser.close(); }
        return;
    }
    assert(originIsIsolated(candidate) && originIsIsolated(baseline) && candidate !== baseline, 'Use distinct loopback fixture servers');
    const browser = await chromium.launch(process.env.CHROMIUM_BIN ? {executablePath: process.env.CHROMIUM_BIN} : {});
    try {
        for (const [width, dir, theme] of layouts) await layout(browser, width, dir, theme);
        await accessAndErrors(browser);
        await readParity(browser);
        const before = await journey(browser, baseline, false);
        const after = await journey(browser, candidate, true);
        assert.deepEqual(after, before, 'Existing form and redirect wire shapes must match baseline');
        await lookupTarget(browser);
        await personJourney(browser);
        console.log(`EXP-041 Chromium ${browser.version()}: four layouts, keyboard, role/CSRF parity, errors, duplicate-name target and ${after.length} identical POST/redirect shapes across sale, renewal, debt, payment, amount and delete.`);
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
