'use strict';

const assert = require('node:assert/strict');
const {mkdir} = require('node:fs/promises');
const {join} = require('node:path');
const {chromium} = require('playwright');
const {checkExpandedDestinations} = require('./exp-028-settings-discovery.cjs');

const [origin, mode, baseline] = process.argv.slice(2);
assert.ok(origin && ['normal', 'unavailable'].includes(mode));
const decimal = text => Number(text.trim().replace(/[۰-۹]/g, digit => '۰۱۲۳۴۵۶۷۸۹'.indexOf(digit)).replace(/[٬,]/g, ''));
const query = (host, dates, tab = 'purchase_recency', extra = {}) => `${host}/panel/reports.php?` + new URLSearchParams({
    tab, period: 'custom', from: dates.from, to: dates.to, ...extra,
});

async function preparePage(browser, host, width = 1280, dir = 'rtl', theme = 'dark', role = 'owner') {
    const page = await browser.newPage({baseURL: `${host}/panel/`, viewport: {width, height: 900}, reducedMotion: 'reduce', acceptDownloads: false});
    await page.route('**/*', route => new URL(route.request().url()).origin === host ? route.continue() : route.abort());
    await page.addInitScript(({dir, theme}) => {
        localStorage.setItem('faoxima_theme', theme);
        document.addEventListener('DOMContentLoaded', () => { document.querySelector('main')?.setAttribute('dir', dir); });
    }, {dir, theme});
    await page.goto(`${host}/panel/fixture-login.php?role=${role}`);
    return page;
}

async function matrix(page) {
    const values = selector => page.locator(selector).allTextContents().then(text => text.map(decimal));
    return {
        cells: await values('[data-recency-cell]'), rows: await values('[data-recency-row]'),
        columns: await values('[data-recency-total]'), buyers: await values('[data-recency-buyers]'),
    };
}

async function testLayout(browser, dates, width, dir, theme) {
    const page = await preparePage(browser, origin, width, dir, theme);
    const requests = [];
    const errors = [];
    page.on('request', request => requests.push([request.method(), new URL(request.url()).pathname]));
    page.on('pageerror', error => errors.push(error.message));
    try {
        await page.goto(query(origin, dates, 'repeat_purchases'));
        const tab = page.getByRole('navigation', {name: 'نوع گزارش'}).getByRole('link', {name: 'تازگی و تعداد خرید'});
        await tab.press('Enter');
        await page.waitForURL(query(origin, dates));
        const table = page.getByRole('table', {name: 'تعداد خریداران یکتا در هر گروه'});
        await table.waitFor();
        assert.deepEqual(await matrix(page), {cells: [2,1,1,1,2,1,2,1,2], rows: [4,4,5], columns: [5,4,4], buyers: [13]});
        assert.equal(await table.getByRole('columnheader').count(), 5);
        assert.equal(await table.getByRole('rowheader').count(), 4);
        assert.equal(await table.getAttribute('aria-describedby'), 'recency-method');
        assert.equal(await tab.getAttribute('aria-current'), 'page');
        assert.equal(await page.locator('[data-recency-cutoff]').count(), 1);
        assert.match(await page.locator('[data-recency-state="invalid"]').innerText(), /۲ ردیف.*۴/s);
        assert.ok(await table.evaluate((node, {dir, theme}) => {
            const rect = node.getBoundingClientRect();
            return getComputedStyle(node).direction === dir && document.documentElement.dataset.theme === theme
                && rect.left >= 0 && rect.right <= innerWidth && document.documentElement.scrollWidth <= innerWidth;
        }, {dir, theme}), `Table fits ${width}px ${dir}/${theme}`);
        assert.equal(await page.locator('main :is(a[href*="download="],a[href*="view=records"],select[name="kind"],select[name="dimension"])').count(), 0);
        assert.doesNotMatch(await page.content(), /private-recency-buyer|private-recency-wrong-owner/);
        assert.deepEqual(requests.filter(([method]) => method !== 'GET'), []);
        assert.deepEqual(requests.filter(([, path]) => /_api\.php$/.test(path) && path !== '/panel/ad_api.php'), []);
        assert.deepEqual(errors, []);

        const folder = process.env.FAOXIMA_RECENCY_SCREENSHOTS;
        if (folder) {
            await mkdir(folder, {recursive: true});
            await page.evaluate(() => document.fonts.ready);
            await page.screenshot({path: join(folder, `exp034-recency-${width}-${dir}-${theme}.png`), fullPage: true});
        }
        if (width === 390) {
            const from = page.locator('input[name="from"]');
            await from.fill(dates.jalali);
            await from.press('Enter');
            await page.waitForURL(url => url.searchParams.get('from') === dates.jalali);
            assert.deepEqual((await matrix(page)).buyers, [13]);
            const empty = {...dates, from: dates.empty, to: dates.empty};
            await page.goto(query(origin, empty));
            assert.ok(await page.locator('[data-recency-state="empty"]').isVisible());
            assert.deepEqual((await matrix(page)).cells, Array(9).fill(0));
            assert.match(await page.locator('[data-recency-state="invalid"]').innerText(), /۰ ردیف.*۴/s);
            await page.goto(query(origin, dates, 'purchase_recency', {from: 'invalid'}));
            assert.ok(await page.locator('main [role="alert"]').isVisible());
            assert.equal(await page.locator('[data-recency-buyers]').count(), 0);
        }
    } finally {
        await page.close();
    }
}

async function testAccess(browser, dates) {
    const target = query(origin, dates);
    const unauthenticated = await browser.newContext();
    try {
        const response = await unauthenticated.request.get(target, {maxRedirects: 0});
        assert.ok([302, 303, 401, 403].includes(response.status()));
        assert.doesNotMatch(await response.text(), /data-recency-buyers/);
    } finally { await unauthenticated.close(); }
    for (const role of ['support', 'seller']) {
        const page = await preparePage(browser, origin, 1024, 'rtl', 'dark', role);
        try {
            assert.equal((await page.goto(target)).status(), 403);
            assert.equal(await page.locator('[data-recency-buyers]').count(), 0);
        } finally { await page.close(); }
    }
    const page = await preparePage(browser, origin);
    try {
        for (const extra of [{view: 'records', scope: 'members'}, {download: 'records'}, {download: 'csv'}]) {
            const response = await page.request.get(query(origin, dates, 'purchase_recency', extra));
            assert.equal(response.status(), 400);
            assert.equal(response.headers()['content-disposition'], undefined);
            assert.doesNotMatch(await response.text(), /data-recency-buyers|private-recency-buyer/);
        }
    } finally { await page.close(); }
}

async function legacyParity(browser, dates) {
    const candidate = await preparePage(browser, origin);
    const admitted = await preparePage(browser, baseline);
    try {
        const snapshot = page => page.evaluate(() => {
            const main = document.querySelector('main').cloneNode(true);
            main.querySelector('.aw-tabs a[href*="tab=purchase_recency"]')?.remove();
            const clock = main.querySelector('.aw-cohorts__head > p bdi');
            if (clock) clock.textContent = 'observation-clock';
            return [main.innerHTML.replace(/>\s+</g, '><'), document.querySelector('#hdrNotifWrap').textContent.trim(),
                document.querySelector('#hdrBellWrap').dataset.notifLatest,
                [...document.querySelectorAll('.panel-nav-extra a')].map(link => link.getAttribute('href'))];
        });
        for (const tab of ['sales', 'manual_sales', 'payments', 'wallet', 'users', 'activity', 'cohorts', 'repeat_purchases']) {
            await Promise.all([candidate.goto(query(origin, dates, tab)), admitted.goto(query(baseline, dates, tab))]);
            assert.deepEqual(await snapshot(candidate), await snapshot(admitted), `${tab} markup, actions and header`);
        }
        for (const download of ['csv', 'records']) {
            const request = (page, host) => page.request.get(query(host, dates, 'payments', {download}));
            const [after, before] = await Promise.all([request(candidate, origin), request(admitted, baseline)]);
            assert.equal(after.status(), 200);
            assert.equal(after.headers()['content-disposition'], before.headers()['content-disposition']);
            assert.deepEqual(await after.body(), await before.body());
        }
    } finally {
        await candidate.close();
        await admitted.close();
    }
}

async function testPopulatedSettings(browser) {
    const page = await preparePage(browser, origin, 1024, 'ltr', 'light');
    const writes = [];
    page.on('request', request => { if (request.method() !== 'GET') writes.push(request.url()); });
    try {
        await page.goto('finance.php?section=limits');
        const index = await page.locator('#panelSettingsFieldIndex').textContent();
        assert.doesNotMatch(index, /synthetic-private-excluded/);
        const entries = JSON.parse(index);
        await checkExpandedDestinations(page, entries, true);
        await page.goto('finance.php?section=limits#settings-field-limits-cubepay-maximum');
        const control = page.locator('#settings-field-limits-cubepay-maximum input');
        assert.equal(await control.inputValue(), '5500');
        assert.deepEqual(writes, []);
        console.log(`EXP-034 ${entries.length} destinations focused their rendered controls or section headings on populated settings routes.`);
    } finally { await page.close(); }
}

async function main() {
    const dates = await (await fetch(`${origin}/fixture-dates.json`, {signal: AbortSignal.timeout(12000)})).json();
    const browser = await chromium.launch(process.env.CHROMIUM_BIN ? {executablePath: process.env.CHROMIUM_BIN} : {});
    try {
        if (mode === 'unavailable') {
            const page = await preparePage(browser, origin);
            assert.equal((await page.goto(query(origin, dates))).status(), 200);
            assert.ok(await page.locator('[data-recency-state="unavailable"]').isVisible());
            assert.equal(await page.locator('[data-recency-buyers]').count(), 0);
            console.log('EXP-034 actual route renders unavailable independently of an empty report.');
        } else {
            for (const layout of [[320, 'rtl', 'dark'], [390, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
                await testLayout(browser, dates, ...layout);
            }
            await testAccess(browser, dates);
            await testPopulatedSettings(browser);
            if (baseline) await legacyParity(browser, dates);
            console.log(`EXP-034 Chromium ${browser.version()}: four layouts, native keyboard filters, quality, empty, denial, and aggregate-only guard${baseline ? ', eight legacy tabs and two CSV comparisons' : ''} passed.`);
        }
    } finally { await browser.close(); }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
