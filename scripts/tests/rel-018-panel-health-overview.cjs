'use strict';

const assert = require('node:assert/strict');
const {mkdir} = require('node:fs/promises');
const {join} = require('node:path');
const {chromium} = require('playwright');

const route = '/panel/service_health.php';
const original = ['Atlas <نمونه>', 'Bravo', 'Cedar', 'Delta', 'Echo', 'Foxtrot'];

function fixtureOrigin(value) {
    const url = new URL(value);
    assert.ok(url.protocol === 'http:' && url.hostname === '127.0.0.1' && url.port && url.pathname === '/'
        && !url.search && !url.hash && !url.username && !url.password, 'Use the disposable loopback fixture');
    return url.origin;
}

async function open(browser, origin, width, direction, theme, javaScriptEnabled = true) {
    const context = await browser.newContext({
        baseURL: origin, viewport: {width, height: 900}, colorScheme: theme, reducedMotion: 'reduce', javaScriptEnabled,
    });
    const unexpected = [];
    await context.route('**/*', request => {
        const url = new URL(request.request().url());
        if (url.origin === origin) return request.continue();
        unexpected.push(url.origin);
        return request.abort();
    });
    const page = await context.newPage();
    page.setDefaultTimeout(6000);
    await page.addInitScript(({direction, theme}) => {
        localStorage.setItem('faoxima_theme', theme);
        document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = direction; }, {once: true});
    }, {direction, theme});
    assert.equal((await context.request.get('/fixture-session')).status(), 204);
    return {context, page, unexpected};
}

async function screenshot(page, name) {
    const folder = process.env.FAOXIMA_HEALTH_SCREENSHOTS;
    if (!folder) return;
    await mkdir(folder, {recursive: true});
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({path: join(folder, name + '.png'), animations: 'disabled', fullPage: true});
}

function pageNames(page) {
    return page.locator('.fx-health-panel:visible h2').allTextContents();
}

function totals(page) {
    return page.locator('.fx-health-totals > div').evaluateAll(cards => Object.fromEntries(cards.map(card => [
        card.querySelector('[data-result]').dataset.result, card.querySelector('dd').textContent.trim(),
    ])));
}

function notificationShape(page) {
    return page.locator('#hdrBellWrap').evaluate(bell => ({
        unseen: bell.dataset.ticketsUnseen,
        hasOrder: Number(bell.dataset.notifLatest) > 0,
        tickets: document.querySelector('#hdrNotifWrap a[href="tickets.php?status=unanswered"]')?.textContent.trim(),
        providerTools: Array.from(document.querySelectorAll('.panel-nav-extra a'), link => link.getAttribute('href')),
    }));
}

async function journey(browser, origin, beforeOrigin) {
    const totalsExpected = {success: '۱', failed: '۲', stale: '۲', waiting: '۱'};
    let baselineHeader;
    if (beforeOrigin) {
        const {context, page, unexpected} = await open(browser, beforeOrigin, 1280, 'rtl', 'light');
        try {
            assert.equal((await page.goto(route)).status(), 200);
            await page.waitForLoadState('networkidle');
            assert.deepEqual(await pageNames(page), original);
            assert.deepEqual(await totals(page), totalsExpected);
            baselineHeader = await notificationShape(page);
            assert.ok(baselineHeader.hasOrder && baselineHeader.unseen === '1' && baselineHeader.providerTools.includes('inbound.php'));
            await screenshot(page, 'rel018-before-1280-rtl-light');
            assert.deepEqual(unexpected, []);
        } finally {
            await context.close();
        }
    }

    for (const [width, direction, theme] of [[1280, 'rtl', 'light'], [390, 'rtl', 'dark'], [320, 'ltr', 'light'], [1024, 'ltr', 'dark']]) {
        const {context, page, unexpected} = await open(browser, origin, width, direction, theme);
        try {
            const requests = [];
            const errors = [];
            page.on('request', request => requests.push([request.method(), request.url(), request.resourceType()]));
            page.on('pageerror', error => errors.push(error.message));
            const response = await page.goto(route + '?state[]=failed&sort=unknown');
            assert.equal(response.status(), 200);
            assert.match(response.headers()['cache-control'], /no-store/);
            await page.waitForLoadState('networkidle');
            assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [direction, theme]);
            assert.deepEqual(await pageNames(page), original, 'Default order and untrusted URL parameters preserve the existing listing');
            assert.deepEqual(await totals(page), totalsExpected);
            const header = await notificationShape(page);
            assert.ok(header.hasOrder && header.unseen === '1' && header.providerTools.includes('inbound.php'));
            if (baselineHeader) assert.deepEqual(header, baselineHeader);
            assert.deepEqual(requests.filter(row => ['fetch', 'xhr'].includes(row[2])).map(row => row.slice(0, 2)),
                [['GET', origin + '/panel/ad_api.php?action=modal']], 'Only the existing shared header request occurs');

            const main = page.getByRole('main');
            assert.match(await main.locator('time').getAttribute('datetime'), /^\d{4}-\d{2}-\d{2}T/);
            assert.match(await main.innerText(), /دسترس‌پذیری سرویس نیاز به بررسی جداگانه دارد/);
            assert.match(await main.locator('.fx-health-panel').filter({hasText: 'Echo'}).innerText(), /زمان نمونه در آینده است/);
            assert.match(await main.locator('.fx-health-panel').filter({hasText: 'Delta'}).innerText(), /هنوز آزمونی ثبت نشده است/);
            const atlas = main.locator('.fx-health-panel').filter({hasText: 'Atlas'});
            assert.match(await atlas.innerText(), /پرداخت‌نشده \/ در انتظار/);
            assert.equal(await atlas.getAttribute('data-orders'), '0');
            assert.equal(await atlas.locator('[data-age-state]').count(), 0, 'An empty queue has no age');
            const bravo = main.locator('.fx-health-panel').filter({hasText: 'Bravo'});
            const bravoOrders = bravo.locator('[data-queue="order"]');
            const bravoRenewals = bravo.locator('[data-queue="renewal"]');
            assert.match(await bravoOrders.locator('[data-age-state="known"]').innerText(), /۱ روز/);
            assert.match(await bravoRenewals.locator('[data-age-state="known"]').innerText(), /۲ ساعت/);
            assert.equal(await bravoOrders.locator('[data-time-quality="unknown"] bdi').textContent(), '۱');
            const cedar = main.locator('.fx-health-panel').filter({hasText: 'Cedar'});
            assert.equal(await cedar.locator('[data-age-state="unknown"]').count(), 2);
            assert.equal(await cedar.locator('[data-queue="order"] [data-time-quality="invalid"] bdi').textContent(), '۱');
            const delta = main.locator('.fx-health-panel').filter({hasText: 'Delta'});
            assert.equal(await delta.locator('[data-queue="renewal"] [data-time-quality="future"] bdi').textContent(), '۱');
            assert.equal(await delta.locator('[data-queue="order"] [data-time-quality]').count(), 0);
            const panelLink = await atlas.getByRole('link', {name: /اشتراک‌های این موقعیت/}).getAttribute('href');
            assert.equal(new URL(panelLink, origin + route).searchParams.get('panel'), original[0]);
            assert.equal(await main.getByRole('link', {name: 'عملیات معلق'}).getAttribute('href'), 'service.php?state=open');
            const form = page.getByRole('form', {name: 'فیلتر موقعیت‌ها'});
            const state = form.getByLabel('وضعیت نمونه');
            const sale = form.getByLabel('تنظیم فروش');
            const backlog = form.getByLabel('صف‌های باز');
            const sort = form.getByLabel('ترتیب', {exact: true});
            const reset = form.getByRole('button', {name: 'پاک کردن فیلترها'});
            assert.ok(await form.evaluate(el => [...el.querySelectorAll('select, button')].every(control => control.getBoundingClientRect().height >= 44)));
            assert.ok(await state.evaluate(element => {
                const luminance = color => {
                    const channels = color.match(/\d+/g).slice(0, 3).map(value => value / 255);
                    return channels.map(value => value <= .04045 ? value / 12.92 : ((value + .055) / 1.055) ** 2.4)
                        .reduce((sum, value, index) => sum + value * [.2126, .7152, .0722][index], 0);
                };
                const {color, backgroundColor} = getComputedStyle(element);
                const [low, high] = [luminance(color), luminance(backgroundColor)].sort((a, b) => a - b);
                return (high + .05) / (low + .05) >= 4.5;
            }), 'Native filter text meets 4.5:1 contrast');
            assert.ok(await main.evaluate(el => el.scrollWidth <= el.clientWidth && document.documentElement.scrollWidth <= innerWidth));
            if (width === 1280 || width === 320) await screenshot(page, 'rel018-after-' + width + '-' + direction + '-' + theme);

            const requestCount = requests.length;
            await sort.selectOption('priority');
            assert.deepEqual(await pageNames(page), ['Bravo', 'Foxtrot', 'Cedar', 'Echo', 'Delta', original[0]]);
            await sort.selectOption('orders');
            assert.deepEqual(await pageNames(page), ['Bravo', 'Foxtrot', 'Cedar', original[0], 'Delta', 'Echo']);
            await sort.selectOption('renewals');
            assert.deepEqual(await pageNames(page), ['Delta', 'Cedar', 'Bravo', original[0], 'Echo', 'Foxtrot']);
            await state.selectOption('failed');
            await sale.selectOption('inactive');
            await backlog.selectOption('orders');
            assert.deepEqual(await pageNames(page), ['Foxtrot']);
            assert.equal(await main.getByRole('status').innerText(), '۱ از ۶ موقعیت');
            assert.deepEqual(await totals(page), totalsExpected, 'Whole-list totals stay fixed while filtering');
            if (width === 390) await screenshot(page, 'rel018-after-filtered-390-rtl-dark');

            await backlog.selectOption('none');
            assert.deepEqual(await pageNames(page), []);
            assert.equal(await main.getByRole('status').innerText(), '۰ از ۶ موقعیت');
            assert.ok(await main.getByText('موقعیتی با این فیلترها پیدا نشد.').isVisible());
            if (width === 390) await screenshot(page, 'rel018-after-no-results-390-rtl-dark');
            await backlog.focus();
            await page.keyboard.press('Tab');
            await page.keyboard.press('Tab');
            assert.ok(await reset.evaluate(element => element.matches(':focus-visible')));
            await page.keyboard.press('Enter');
            assert.deepEqual(await pageNames(page), original, 'Keyboard reset restores every row and the default order');
            assert.equal(await main.getByRole('status').innerText(), '۶ از ۶ موقعیت');
            assert.equal(requests.length, requestCount, 'Filtering, sorting and reset make no requests');
            assert.deepEqual(errors, []);
            assert.deepEqual(unexpected, []);
            if (width === 390) {
                await page.goto(route + '?case=age-unavailable');
                assert.deepEqual(await pageNames(page), original);
                assert.deepEqual(await totals(page), totalsExpected);
                assert.equal(await page.locator('[data-queue="renewal"] [data-age-state="unavailable"]').count(), 3);
                assert.equal(await page.locator('[data-queue="order"] [data-age-state="known"]').count(), 2);
                assert.equal(await page.locator('[data-queue="renewal"] [data-time-quality]').count(), 0);
                for (const [fixture, text] of [['empty', /هنوز موقعیتی ثبت نشده/], ['error', /دادهٔ پایش در دسترس نیست/]]) {
                    await page.goto(route + '?case=' + fixture);
                    assert.match(await main.innerText(), text);
                    assert.equal(await main.locator('.fx-health-totals').count(), 0);
                    await screenshot(page, 'rel018-after-' + fixture + '-390-rtl-dark');
                }
            }
        } finally {
            await context.close();
        }
    }

    const noScript = await open(browser, origin, 1024, 'rtl', 'dark', false);
    try {
        await noScript.page.goto(route);
        assert.deepEqual(await pageNames(noScript.page), original);
        assert.equal(await noScript.page.locator('#fx-health-filters').isVisible(), false);
    } finally {
        await noScript.context.close();
    }
    for (const [role, status] of [['anonymous', 303], ['staff', 403]]) {
        const context = await browser.newContext({baseURL: origin});
        try {
            if (role === 'staff') assert.equal((await context.request.get('/fixture-session?role=staff')).status(), 204);
            const page = await context.request.get(route, {maxRedirects: 0});
            assert.equal(page.status(), status);
            assert.doesNotMatch(await page.text(), /fx-health-results|Atlas/);
        } finally {
            await context.close();
        }
    }
}

async function main() {
    const origin = fixtureOrigin(process.argv[2]);
    const before = process.argv[3] ? fixtureOrigin(process.argv[3]) : null;
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM_BIN || undefined});
    try {
        await journey(browser, origin, before);
        console.log('REL-018 Chromium desktop/mobile, RTL/LTR, light/dark, independent age evidence, keyboard filters, request parity and role gate passed.');
    } finally {
        await browser.close();
    }
}
main().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
