'use strict';

const assert = require('node:assert/strict');
const {mkdir} = require('node:fs/promises');
const {join} = require('node:path');
const {chromium} = require('playwright');

const [origin, mode, baseline] = process.argv.slice(2);
assert.ok(origin && baseline && ['normal', 'empty', 'unavailable'].includes(mode));
const report = (host, dates, extra = {}) => `${host}/panel/reports.php?` + new URLSearchParams({
    tab: 'purchase_retention', period: 'custom', from: dates.from, to: dates.to, ...extra,
});
const decimal = text => Number(text.trim().replace(/[۰-۹]/g, digit => '۰۱۲۳۴۵۶۷۸۹'.indexOf(digit)).replace(/[٬,]/g, ''));
const values = (page, selector) => page.locator(selector).allTextContents().then(text => text.map(decimal));
const status = (page, key) => page.locator(`[data-retention-state="${key}"]`);

async function openPage(browser, host, width = 1280, dir = 'rtl', theme = 'dark', role = 'owner') {
    const page = await browser.newPage({viewport: {width, height: 900}, reducedMotion: 'reduce', acceptDownloads: false});
    await page.route('**/*', route => new URL(route.request().url()).origin === host ? route.continue() : route.abort());
    await page.addInitScript(({dir, theme}) => {
        localStorage.setItem('faoxima_theme', theme);
        document.addEventListener('DOMContentLoaded', () => { document.querySelector('main')?.setAttribute('dir', dir); });
    }, {dir, theme});
    await page.goto(`${host}/panel/fixture-login.php?role=${role}`);
    return page;
}

async function layout(browser, dates, width, dir, theme) {
    const page = await openPage(browser, origin, width, dir, theme);
    const writes = [], errors = [];
    page.on('request', request => { if (request.method() !== 'GET') writes.push(request.url()); });
    page.on('pageerror', error => errors.push(error.message));
    try {
        await page.goto(report(origin, dates, {tab: 'repeat_purchases'}));
        const tab = page.getByRole('navigation', {name: 'نوع گزارش'}).getByRole('link', {name: 'پیگیری خرید تکراری'});
        await tab.press('Enter');
        await page.waitForURL(report(origin, dates));
        const table = page.getByRole('table', {name: 'گروه‌های ماهانهٔ میلادی با تاریخ شروع و پایان شمسی'});
        assert.equal(await table.getByRole('columnheader').count(), 4);
        assert.equal(await table.getByRole('rowheader').count(), 3);
        assert.equal(await table.getAttribute('aria-describedby'), 'retention-method retention-denominator');
        assert.equal(await tab.getAttribute('aria-current'), 'page');
        assert.equal(await page.locator('[data-retention-cutoff]').getAttribute('datetime'), '2025-03-28T20:30:00Z');
        assert.match(await status(page, 'partial').innerText(), /۲ ردیف.*۴/s);
        assert.deepEqual(await values(page, 'tbody [data-retention-window="7"] > bdi'), [1, 9, 2, 2]);
        assert.deepEqual(await values(page, '[data-retention-total] [data-retention-window="7"] > bdi'), [3, 11]);
        assert.deepEqual(await values(page, '[data-retention-total] [data-retention-window="30"] > bdi'), [5, 11]);
        assert.match(await table.locator('tfoot').innerText(), /۲۷٫۳٪/);
        assert.match(await table.locator('tfoot').innerText(), /۴۵٫۵٪/);
        await page.evaluate(() => document.fonts.ready);
        assert.ok(await table.evaluate((node, {dir, theme}) => {
            const rect = node.getBoundingClientRect();
            return getComputedStyle(node).direction === dir && document.documentElement.dataset.theme === theme
                && rect.left >= 0 && rect.right <= innerWidth && document.documentElement.scrollWidth <= innerWidth
                && [...node.querySelectorAll('th,td')].every(cell => cell.scrollWidth <= cell.clientWidth + 1);
        }, {dir, theme}), `Report fits ${width}px ${dir}/${theme}`);
        assert.equal(await page.locator('main :is(a[href*="download="],a[href*="view=records"],select[name="kind"],select[name="dimension"])').count(), 0);
        assert.doesNotMatch(await page.content(), /private-retention|wrong-owner|after-end-repeat|archive-month-first/);

        const folder = process.env.FAOXIMA_RETENTION_SCREENSHOTS;
        if (folder) {
            await mkdir(folder, {recursive: true});
            await page.screenshot({path: join(folder, `exp037-retention-${width}-${dir}-${theme}.png`), fullPage: true});
        }
        if (width === 390) {
            const from = page.getByRole('textbox', {name: 'از تاریخ'});
            await from.fill(dates.jalali);
            await from.press('Enter');
            await page.waitForURL(url => url.searchParams.get('from') === dates.jalali);
            assert.deepEqual(await values(page, '[data-retention-total] [data-retention-window="7"] > bdi'), [3, 11]);

            const recent = report(origin, dates, {from: dates.recent, to: dates.recent});
            await page.goto(recent);
            assert.ok(await status(page, 'pending').isVisible());
            assert.deepEqual(await values(page, '[data-retention-total] [data-retention-window] > bdi'), [0, 0, 0, 0]);
            assert.equal(await page.locator('[data-retention-total]').getByText('بدون پنجرهٔ کامل').count(), 2);
            assert.doesNotMatch(await page.content(), /private-retention-buyer|private-retention-recent/);
            assert.ok(new Date(await page.locator('[data-retention-cutoff]').getAttribute('datetime')).getTime() <= Date.now());

            await page.goto(report(origin, dates, {from: dates.empty, to: dates.empty}));
            assert.ok(await status(page, 'partial').isVisible());
            assert.ok(await status(page, 'no-countable').isVisible());
            assert.equal(await status(page, 'empty').count(), 0);
        }
        assert.deepEqual(writes, []);
        assert.deepEqual(errors, []);
    } finally { await page.close(); }
}

async function access(browser, dates) {
    const anonymous = await browser.newContext();
    try {
        const response = await anonymous.request.get(report(origin, dates), {maxRedirects: 0});
        assert.ok([302, 303, 401, 403].includes(response.status()));
        assert.doesNotMatch(await response.text(), /data-retention-total/);
    } finally { await anonymous.close(); }
    for (const role of ['support', 'seller']) {
        const page = await openPage(browser, origin, 1024, 'rtl', 'dark', role);
        try {
            assert.equal((await page.goto(report(origin, dates))).status(), 403);
            assert.equal(await page.locator('[data-retention-total]').count(), 0);
        } finally { await page.close(); }
    }
    const page = await openPage(browser, origin);
    try {
        for (const extra of [{view: 'records'}, {view: ''}, {download: 'records'}, {download: 'csv'}, {download: ''},
            {period: 'nonsense'}, {'period[]': '30'}, {from: 'private-retention-invalid'}, {from: '2023-01-01'}]) {
            const response = await page.request.get(report(origin, dates, extra));
            assert.equal(response.status(), 400);
            assert.equal(response.headers()['content-disposition'], undefined);
            assert.doesNotMatch(await response.text(), /data-retention-total|private-retention-invalid/);
        }
        assert.equal((await page.request.post(report(origin, dates))).status(), 403);
        const csrf = await page.locator('[data-search-csrf]').getAttribute('data-search-csrf');
        const response = await page.request.post(report(origin, dates), {form: {_csrf: csrf}, headers: {Origin: origin}});
        assert.equal(response.status(), 405);
        assert.equal(response.headers().allow, 'GET, HEAD');
        assert.equal((await page.request.head(report(origin, dates))).status(), 200);
    } finally { await page.close(); }
}

async function parity(browser, dates) {
    const candidate = await openPage(browser, origin);
    const admitted = await openPage(browser, baseline);
    try {
        const snapshot = page => page.evaluate(() => {
            const main = document.querySelector('main').cloneNode(true);
            main.querySelector('.aw-tabs a[href*="tab=purchase_retention"]')?.remove();
            const observationClock = main.querySelector('.aw-cohorts__head > p bdi');
            if (observationClock) observationClock.textContent = 'observation-clock';
            return [main.innerHTML.replace(/>\s+</g, '><'), document.querySelector('link[href^="css/admin-workspace.css"]').getAttribute('href'),
                document.querySelector('#hdrNotifWrap').textContent.trim(), document.querySelector('#hdrBellWrap').dataset.notifLatest];
        });
        for (const tab of ['sales', 'manual_sales', 'payments', 'wallet', 'users', 'activity', 'cohorts', 'repeat_purchases', 'purchase_recency', 'wallet_accounting']) {
            await Promise.all([candidate.goto(report(origin, dates, {tab})), admitted.goto(report(baseline, dates, {tab}))]);
            assert.deepEqual(await snapshot(candidate), await snapshot(admitted), `${tab} markup, actions and header`);
        }
        for (const download of ['csv', 'records']) {
            const request = (page, host) => page.request.get(report(host, dates, {tab: 'payments', download}));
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

async function main() {
    const dates = await (await fetch(`${origin}/fixture-dates.json`, {signal: AbortSignal.timeout(12000)})).json();
    const browser = await chromium.launch(process.env.CHROMIUM_BIN ? {executablePath: process.env.CHROMIUM_BIN} : {});
    try {
        if (mode === 'normal') {
            for (const arguments_ of [[320, 'rtl', 'dark'], [390, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
                await layout(browser, dates, ...arguments_);
            }
            await access(browser, dates);
            await parity(browser, dates);
            console.log(`EXP-037 Chromium ${browser.version()}: four layouts, keyboard and Jalali, partial coverage, access, ten tabs and both CSV types passed.`);
            return;
        }
        const page = await openPage(browser, origin);
        try {
            const url = mode === 'empty' ? report(origin, dates, {from: dates.empty, to: dates.empty}) : report(origin, dates);
            assert.equal((await page.goto(url)).status(), 200);
            assert.ok(await status(page, mode).isVisible());
            assert.equal(await status(page, 'partial').count(), 0);
            assert.equal(await page.locator('[data-retention-total]').count(), mode === 'empty' ? 1 : 0);
            console.log(`EXP-037 actual route: ${mode} state passed.`);
        } finally { await page.close(); }
    } finally { await browser.close(); }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
