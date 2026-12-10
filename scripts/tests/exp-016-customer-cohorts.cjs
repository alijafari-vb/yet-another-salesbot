'use strict';

const assert = require('node:assert/strict');
const {mkdir} = require('node:fs/promises');
const {join} = require('node:path');
const {chromium} = require('playwright');

const cohortRoute = '/panel/reports.php?tab=cohorts';
const legacyRoute = '/panel/reports.php?tab=payments&period=custom&from=2025-03-21&to=2025-03-21';

function fixtureOrigin(value) {
    const url = new URL(value);
    assert.ok(url.protocol === 'http:' && url.hostname === '127.0.0.1' && url.port && url.pathname === '/'
        && !url.search && !url.hash && !url.username && !url.password, 'Use the disposable loopback fixture');
    return url.origin;
}

async function openPage(browser, origin, width, direction, theme) {
    const context = await browser.newContext({baseURL: origin, viewport: {width, height: 900}, reducedMotion: 'reduce', colorScheme: theme});
    const external = [];
    await context.route('**/*', route => {
        const url = route.request().url();
        if (new URL(url).origin === origin) return route.continue();
        external.push(url);
        return route.abort();
    });
    const page = await context.newPage();
    await page.addInitScript(({direction, theme}) => {
        localStorage.setItem('faoxima_theme', theme);
        document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = direction; }, {once: true});
    }, {direction, theme});
    return {page, context, external};
}

async function capture(page, name) {
    const folder = process.env.FAOXIMA_COHORT_SCREENSHOTS;
    if (!folder) return;
    await mkdir(folder, {recursive: true});
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({path: join(folder, name + '.png'), animations: 'disabled', fullPage: true});
}

async function choosePeriod(page, from, to) {
    const form = page.getByRole('form', {name: 'فیلترهای گزارش'});
    await form.getByLabel('بازهٔ گزارش').selectOption('custom');
    await form.getByLabel('از تاریخ').fill(from);
    await form.getByLabel('تا تاریخ').fill(to);
    await Promise.all([
        page.waitForNavigation(),
        form.getByRole('button', {name: 'اعمال فیلتر'}).press('Enter'),
    ]);
}

async function sharedHeader(page) {
    return page.locator('#container').evaluate(container => {
        const bell = container.querySelector('#hdrBellWrap');
        const notifications = container.querySelector('#hdrNotifWrap');
        const badge = notifications.querySelector('.hdr-bell__badge');
        const label = selector => notifications.querySelector(selector)?.textContent.trim();
        return {
            badge: badge && !badge.hidden ? badge.textContent.trim() : null,
            orders: label('a[href="invoice.php"] span'),
            tickets: label('a[href="tickets.php?status=unanswered"] span'),
            latestOrder: bell.dataset.notifLatest,
            unseenTickets: bell.dataset.ticketsUnseen,
            customerBadge: container.querySelector('.panel-nav-group .menu-badge')?.textContent.trim(),
            providerTools: Array.from(container.querySelectorAll('.panel-nav-extra a'), link => link.getAttribute('href')),
        };
    });
}

function matureWindow(scope, days) {
    return scope.locator(`[data-cohort-window="${days}"] .aw-cohorts__window`);
}

async function checkMature(scope, days, state, rate = null, counts = null) {
    const window = matureWindow(scope, days);
    assert.equal(await window.getAttribute('data-window-state'), state);
    if (rate === null) {
        assert.equal(await window.locator('.aw-cohorts__bar').count(), 0);
        assert.match(await window.innerText(), state === 'empty' ? /بدون ثبت‌نام/ : /پنجره هنوز.*کامل نشده/);
        return;
    }
    assert.equal(await window.locator('.aw-cohorts__share > bdi').textContent(), rate);
    assert.equal(await window.locator('.aw-cohorts__share > span').textContent(), counts);
    assert.equal(await window.locator('.aw-cohorts__bar').getAttribute('aria-hidden'), 'true');
}

async function discovery(browser, origin, beforeOrigin) {
    for (const [width, direction, theme] of [
        [390, 'rtl', 'dark'], [1280, 'rtl', 'light'], [320, 'ltr', 'light'], [1024, 'ltr', 'dark'],
    ]) {
        const {page, context, external} = await openPage(browser, origin, width, direction, theme);
        try {
            const errors = [];
            const background = [];
            page.on('pageerror', error => errors.push(error.message));
            page.on('request', request => {
                if (['xhr', 'fetch'].includes(request.resourceType()) || request.url().includes('/ad_api.php')) {
                    background.push([request.method(), request.url()]);
                }
            });
            const dates = await (await page.request.get('/fixture-dates.json')).json();
            await page.goto('/panel/fixture-login.php');
            await page.waitForLoadState('networkidle');
            const paymentsHeader = await sharedHeader(page);
            assert.match(paymentsHeader.badge ?? '', /^[1-9]\d*$/);
            assert.match(paymentsHeader.orders ?? '', /^[1-9]\d* سفارش/);
            assert.equal(paymentsHeader.tickets, '2 تیکت بی‌پاسخ');
            assert.equal(paymentsHeader.unseenTickets, '1');
            assert.equal(paymentsHeader.customerBadge, '2');
            assert.match(paymentsHeader.latestOrder, /^[1-9]\d*$/);
            assert.ok(paymentsHeader.providerTools.includes('inbound.php'));
            const paymentsBackground = background.splice(0);
            assert.deepEqual(paymentsBackground, [['GET', origin + '/panel/ad_api.php?action=modal']]);
            const tab = page.getByRole('navigation', {name: 'نوع گزارش'}).getByRole('link', {name: 'ثبت‌نام تا خرید'});
            await tab.press('Enter');
            const region = page.getByRole('region', {name: 'ثبت‌نام تا خرید'});
            await region.getByRole('table').waitFor();
            await page.waitForLoadState('networkidle');
            assert.equal(await tab.getAttribute('aria-current'), 'page');
            assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [direction, theme]);
            assert.deepEqual(await sharedHeader(page), paymentsHeader, 'Live notifications and provider navigation match the payments tab');
            assert.deepEqual(background, paymentsBackground, 'Only the existing shared header request runs in the background');

            await choosePeriod(page, dates.recent, dates.to);
            assert.deepEqual(await region.locator('dl dd').allTextContents(), ['۳', '۱', '۳۳٫۳٪']);
            assert.match(await region.getByRole('status').innerText(), /هنوز کامل نشده/);
            const comparison = region.getByRole('region', {name: 'نرخ خرید پس از تکمیل پنجره'});
            await checkMature(comparison, 7, 'pending');
            await checkMature(comparison, 30, 'pending');

            await choosePeriod(page, dates.from, dates.to);
            assert.deepEqual(await region.locator('dl dd').allTextContents(), ['۲۳', '۱۰', '۴۳٫۵٪']);
            await checkMature(comparison, 7, 'observed', '۲۶٫۳٪', '۵ از ۱۹ نفر');
            await checkMature(comparison, 30, 'observed', '۴۱٫۲٪', '۷ از ۱۷ نفر');
            assert.match(await matureWindow(comparison, 7).innerText(), /۴ نفر هنوز/);
            assert.match(await matureWindow(comparison, 30).innerText(), /۶ نفر هنوز/);
            assert.match(await region.locator('caption').innerText(), /ماهانهٔ میلادی/);
            assert.equal(page.url().includes('dimension='), false);
            assert.equal(await page.locator('main a[href*="download="], main a[href*="view=records"]').count(), 0);
            assert.doesNotMatch(await page.locator('main').innerHTML(), /fixture-order-|fixture-legacy|fixture-existing/);
            assert.ok(await region.evaluate(el => el.scrollWidth <= el.clientWidth && document.documentElement.scrollWidth <= innerWidth));
            if (width === 390 || width === 1280) await capture(page, 'exp029-cohorts-' + width + '-' + theme);

            await choosePeriod(page, dates.old, dates.zero);
            const rows = region.getByRole('rowgroup').last().getByRole('row');
            assert.equal(await rows.count(), 2);
            assert.match(await rows.first().innerText(), /۴۶٫۷٪/);
            assert.match(await rows.last().innerText(), /۰٫۰٪/);
            await checkMature(rows.first(), 7, 'observed', '۲۶٫۷٪', '۴ از ۱۵ نفر');
            await checkMature(rows.first(), 30, 'observed', '۴۶٫۷٪', '۷ از ۱۵ نفر');
            await checkMature(rows.last(), 7, 'observed', '۰٫۰٪', '۰ از ۱ نفر');
            await checkMature(rows.last(), 30, 'observed', '۰٫۰٪', '۰ از ۱ نفر');
            assert.equal(await region.getByRole('status').count(), 0);
            if (width === 390) {
                await capture(page, 'exp029-mature-390-dark');
                const jalali = await rows.first().getByRole('rowheader').locator('bdi').textContent();
                await choosePeriod(page, jalali, jalali);
                assert.equal(await rows.count(), 1);
                await checkMature(comparison, 7, 'observed', '۲۶٫۷٪', '۴ از ۱۵ نفر');
            }
            if (width === 390 || width === 1280) {
                await choosePeriod(page, dates.empty, dates.empty);
                assert.deepEqual(await region.locator('dl dd').allTextContents(), ['۰', '۰', '—']);
                assert.match(await region.getByRole('status').innerText(), /ثبت‌نامی با زمان معتبر پیدا نشد/);
                await checkMature(comparison, 7, 'empty');
                await checkMature(comparison, 30, 'empty');
                if (width === 390) await capture(page, 'exp029-empty-390-dark');
            }
            assert.deepEqual(external, []);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    }

    let payments;
    for (const [site, phase] of [[origin, 'after'], ...(beforeOrigin ? [[beforeOrigin, 'before']] : [])]) {
        const {page, context} = await openPage(browser, site, 1280, 'rtl', 'light');
        try {
            await page.goto('/panel/fixture-login.php');
            await page.goto(legacyRoute);
            await page.locator('.aw-metrics').waitFor();
            assert.match(await page.locator('.aw-metrics').innerText(), /۴۵,۰۰۰|۴۵٬۰۰۰/);
            const precedingCohorts = process.env.FAOXIMA_COHORT_BEFORE_HAS_COHORTS === '1';
            if (phase === 'before') assert.equal(await page.getByRole('link', {name: 'ثبت‌نام تا خرید', exact: true}).count(), precedingCohorts ? 1 : 0);
            const csv = await page.request.get(legacyRoute + '&download=csv');
            assert.match(csv.headers()['content-type'], /^text\/csv/);
            const csvBytes = await csv.text();
            assert.match(csvBytes, /45000/);
            const snapshot = {metrics: await page.locator('.aw-metrics').innerText(), csv: csvBytes};
            if (phase === 'before') assert.deepEqual(snapshot, payments, 'Payments metrics and CSV remain byte-identical');
            else payments = snapshot;
            await capture(page, 'exp016-' + phase + '-legacy-payments-1280-light');
            if (phase === 'before' && precedingCohorts) {
                const dates = await (await page.request.get('/fixture-dates.json')).json();
                await page.goto(cohortRoute + '&period=custom&from=' + dates.from + '&to=' + dates.to);
                assert.deepEqual(await page.locator('.aw-cohorts__metrics dd').allTextContents(), ['۲۳', '۱۰', '۴۳٫۵٪']);
                assert.equal(await page.locator('.aw-cohorts__comparison').count(), 0);
                await capture(page, 'exp029-before-cohorts-1280-light');
            }
        } finally {
            await context.close();
        }
    }

    const {page, context} = await openPage(browser, origin, 390, 'rtl', 'dark');
    try {
        const anonymous = await page.request.get(cohortRoute, {maxRedirects: 0});
        assert.equal(anonymous.status(), 303);
        assert.match(anonymous.headers().location, /^login\.php/);
        for (const role of ['support', 'seller']) {
            await page.goto('/panel/fixture-login.php?role=' + role);
            assert.equal((await page.goto(cohortRoute)).status(), 403);
            assert.equal(await page.getByRole('region', {name: 'ثبت‌نام تا خرید'}).count(), 0);
        }
        await page.goto('/panel/fixture-login.php');
        for (const extra of ['download=csv', 'download=records', 'view=records&scope=members']) {
            const denied = await page.goto(cohortRoute + '&' + extra);
            assert.equal(denied.status(), 400);
            assert.doesNotMatch(denied.headers()['content-type'] || '', /text\/csv/);
            assert.match(await page.getByRole('alert').innerText(), /فقط به‌صورت خلاصه/);
            assert.equal(await page.locator('main table').count(), 0);
        }
        await page.goto(cohortRoute + '&period=custom&from=2000-01-01&to=2025-01-01');
        assert.match(await page.getByRole('alert').innerText(), /حداکثر ۳۶۶ روز/);
        assert.equal(await page.locator('main table').count(), 0);
    } finally {
        await context.close();
    }
}

async function unavailable(browser, origin) {
    const {page, context} = await openPage(browser, origin, 390, 'rtl', 'dark');
    try {
        await page.goto('/panel/fixture-login.php');
        await page.goto(cohortRoute);
        assert.match(await page.locator('main').getByRole('status').innerText(), /منابع ثبت‌نام یا تاریخچهٔ خرید/);
        assert.equal(await page.locator('main table, .aw-cohorts__metrics, .aw-cohorts__comparison').count(), 0);
        await capture(page, 'exp016-after-unavailable-390-dark');
    } finally {
        await context.close();
    }
}

async function run() {
    const origin = fixtureOrigin(process.env.FAOXIMA_COHORT_URL);
    const before = process.env.FAOXIMA_COHORT_BEFORE_URL;
    const missing = process.env.FAOXIMA_COHORT_MISSING_URL;
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM_BIN || undefined});
    try {
        await discovery(browser, origin, before ? fixtureOrigin(before) : null);
        if (missing) await unavailable(browser, fixtureOrigin(missing));
        console.log('Cohort browser journeys passed: four layouts, shared header parity, Gregorian/Jalali dates, distinct mature windows, zero and pending counts, denied exports and roles, byte-identical legacy payments'
            + (missing ? ', and unavailable history.' : '.'));
    } finally {
        await browser.close();
    }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
