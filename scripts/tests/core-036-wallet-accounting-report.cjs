'use strict';

const assert = require('node:assert/strict');
const { existsSync, mkdirSync, readFileSync } = require('node:fs');
const { join } = require('node:path');
const { chromium } = require('playwright');

const origin = process.env.CORE036_ORIGIN || 'http://127.0.0.1:43636';
const baseline = process.env.CORE036_BASE_ORIGIN || 'http://127.0.0.1:43637';
const traceFile = process.env.CORE036_TRACE;
const baselineTraceFile = process.env.CORE036_BASE_TRACE;
const screenshots = process.env.CORE036_SCREENSHOTS;
const route = '/panel/reports.php';
const wallet = route + '?tab=wallet_accounting&period=custom&from=2025-11-12&to=2025-11-12';
const payment = route + '?tab=payments&period=custom&from=2025-11-12&to=2025-11-12';
const modes = [
    { name: 'desktop-rtl-dark', width: 1280, height: 980, dir: 'rtl', theme: 'dark' },
    { name: 'mobile-rtl-light', width: 390, height: 844, dir: 'rtl', theme: 'light' },
    { name: 'desktop-ltr-light', width: 1280, height: 980, dir: 'ltr', theme: 'light' },
    { name: 'mobile-ltr-dark', width: 360, height: 800, dir: 'ltr', theme: 'dark' },
];

function traces(file = traceFile) {
    if (!existsSync(file)) return [];
    return readFileSync(file, 'utf8').trim().split('\n').filter(Boolean).map(line => JSON.parse(line));
}

function accountingReads(queries) {
    return queries.filter(query => query.includes('wallet_ledger'));
}

async function start(browser, base, mode) {
    const context = await browser.newContext({
        viewport: { width: mode.width, height: mode.height }, reducedMotion: 'reduce', serviceWorkers: 'block',
    });
    await context.route('**/*', req => new URL(req.request().url()).origin === base ? req.continue() : req.abort());
    await context.addInitScript(({theme, dir}) => {
        localStorage.setItem('faoxima_theme', theme);
        document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = dir; });
    }, mode);
    const page = await context.newPage();
    page.setDefaultTimeout(7500);
    return { context, page };
}

async function login(context, base, role = 'admin') {
    const response = await context.request.get(base + '/fixture-session?role=' + role);
    assert.equal(response.status(), 200);
    return (await response.json()).csrf;
}

function contents(message) {
    assert.doesNotMatch(message, /private-fixture-(customer|description|order|category|unknown|kind|dimension)/i);
}

async function guardedRequests(context) {
    const guest = await context.request.get(origin + wallet, { maxRedirects: 0 });
    assert.equal(guest.status(), 303);
    contents(await guest.text());
    for (const role of ['support', 'seller']) {
        await login(context, origin, role);
        for (const path of [wallet, wallet + '&download=csv', wallet + '&view=records']) {
            const response = await context.request.get(origin + path);
            assert.equal(response.status(), 403);
            contents(await response.text());
        }
    }

    const csrf = await login(context, origin);
    for (const extra of ['&download=csv', '&download=records', '&download[]=csv', '&view=records', '&view[]=records']) {
        const response = await context.request.get(origin + wallet + extra);
        assert.equal(response.status(), 400);
        assert.equal(response.headers()['content-disposition'], undefined);
        assert.doesNotMatch(await response.text(), /data-wallet-metric=/);
    }
    const invalid = await context.request.get(origin + wallet.replace('2025-11-12', 'private-fixture-kind'));
    assert.equal(invalid.status(), 400);
    contents(await invalid.text());
    const invalidPreset = await context.request.get(origin + wallet.replace('period=custom', 'period[]=custom'));
    assert.equal(invalidPreset.status(), 400);
    assert.doesNotMatch(await invalidPreset.text(), /data-wallet-metric=/);
    const post = await context.request.post(origin + wallet, {
        form: { _csrf: csrf }, headers: { Origin: origin },
    });
    assert.equal(post.status(), 405);
    assert.equal(post.headers().allow, 'GET, HEAD');
    assert.doesNotMatch(await post.text(), /data-wallet-metric=/);
}

async function layout(page, mode) {
    const evidence = page.getByRole('region', { name: 'گردش ثبت‌شدهٔ کیف پول' });
    assert.equal(await evidence.evaluate(el => getComputedStyle(el).direction), mode.dir);
    const measuring = await evidence.evaluate(el => {
        const box = el.getBoundingClientRect();
        const field = el.querySelector('dt');
        const foreground = getComputedStyle(field).color;
        const background = getComputedStyle(field.parentElement).backgroundColor;
        const luminance = value => value.match(/[\d.]+/g).slice(0, 3).map((part, i) => {
            const v = Number(part) / 255;
            return (v <= .04045 ? v / 12.92 : ((v + .055) / 1.055) ** 2.4) * [.2126, .7152, .0722][i];
        }).reduce((sum, component) => sum + component, 0);
        const a = luminance(foreground), b = luminance(background);
        return { fits: box.left >= 0 && box.right <= innerWidth && el.scrollWidth <= el.clientWidth,
            contrast: (Math.max(a, b) + .05) / (Math.min(a, b) + .05) };
    });
    assert.equal(measuring.fits, true);
    assert.ok(measuring.contrast >= 4.5);
    const breakdown = evidence.getByRole('region', { name: 'تفکیک گردش بر اساس دسته' });
    await breakdown.focus();
    assert.equal(await breakdown.evaluate(el => document.activeElement === el), true);
    assert.equal(await breakdown.evaluate(el => getComputedStyle(el).outlineStyle), 'solid');
    if (await breakdown.evaluate(el => el.scrollWidth > el.clientWidth)) {
        await breakdown.press(mode.dir === 'rtl' ? 'ArrowLeft' : 'ArrowRight');
        await page.waitForFunction(() => document.activeElement.scrollLeft !== 0);
    }
    return measuring.contrast;
}

async function journey(browser, mode, checkGuards) {
    const { context, page } = await start(browser, origin, mode);
    try {
        const errors = [];
        page.on('pageerror', err => errors.push(err.message));
        if (checkGuards) {
            const before = traces().length;
            await guardedRequests(context);
            assert.equal(traces().slice(before).length, 15);
            assert.ok(traces().slice(before).every(([, queries]) => accountingReads(queries).length === 0),
                'Every denied access, invalid filter, export, record view and POST has zero wallet reads');
        }
        await login(context, origin);
        assert.equal((await page.goto(origin + payment)).status(), 200);
        const select = page.getByRole('link', { name: 'شواهد گردش کیف پول' });
        await select.press('Enter');
        await page.waitForURL(origin + wallet);
        await page.waitForFunction(theme => document.documentElement.dataset.theme === theme, mode.theme);
        assert.equal(await page.getByRole('link', { name: 'شواهد گردش کیف پول' }).getAttribute('aria-current'), 'page');
        assert.equal(await page.locator('[data-wallet-cutoff]').getAttribute('datetime'), '2025-11-12T20:30:00Z');
        assert.equal(await page.locator('[data-wallet-state]').getAttribute('data-wallet-state'), 'partial');
        assert.deepEqual(await page.locator('[data-wallet-metric]').allTextContents(),
            ['۱۰', '۱۸٬۴۵۵٬۷۵۱٬۲۷۲٬۹۶۴٬۲۹۲٬۶۰۷', '۲۷٬۶۷۰٬۱۱۶٬۱۱۰٬۵۶۴٬۳۲۷٬۴۲۳', '−۹٬۲۱۴٬۳۶۴٬۸۳۷٬۶۰۰٬۰۳۴٬۸۱۶']);
        assert.equal(await page.locator('[data-wallet-metric="net"] wbr').count(), 6);
        assert.deepEqual(await page.locator('[data-wallet-quality]').allTextContents(), ['۲', '۲', '۲']);
        assert.deepEqual(await page.locator('[data-wallet-category]').evaluateAll(rows => rows.map(row => row.dataset.walletCategory)),
            ['admin_credit', 'gift_code', 'other', 'purchase', 'refund']);
        assert.equal(await page.locator('[data-wallet-category="other"] th').innerText(), 'سایر دسته‌ها');
        assert.equal(await page.locator('#main-content [href*="download="], #main-content [href*="view=records"]').count(), 0);
        assert.equal(await page.locator('form.aw-filter [name="dimension"], form.aw-filter [name="kind"]').count(), 0);
        contents(await page.content());
        const contrast = await layout(page, mode);
        if (screenshots) {
            mkdirSync(screenshots, { recursive: true });
            await page.evaluate(() => document.fonts.ready);
            await page.locator('.aw-wallet-evidence').evaluate(el => el.scrollIntoView({ block: 'start' }));
            await page.screenshot({ path: join(screenshots, mode.name + '.png'), animations: 'disabled' });
        }

        await page.getByText('از تاریخ', { exact: true }).locator('input').fill('2025-11-10');
        await page.getByText('تا تاریخ', { exact: true }).locator('input').fill('2025-11-10');
        await page.getByRole('button', { name: 'اعمال فیلتر' }).press('Enter');
        await page.locator('[data-wallet-state="empty"]').waitFor();
        assert.equal(await page.locator('[data-wallet-metric="net"]').innerText(), '۰');
        assert.equal(await page.locator('[data-wallet-category]').count(), 0);

        await page.goto(origin + wallet.replaceAll('2025-11-12', '2025-11-13'));
        assert.equal(await page.locator('[data-wallet-state]').count(), 0);
        assert.equal(await page.locator('[data-wallet-metric="net"]').innerText(), '۱۰۰');
        if (checkGuards) {
            for (const [url, reason] of [[wallet + '&fixture=absent', /در دسترس نیستند/],
                [wallet.replace('2025-11-12&to=2025-11-12', '2025-12-01&to=2025-12-02'), /بازهٔ کوتاه‌تری/]]) {
                await page.goto(origin + url);
                assert.match(await page.locator('[data-wallet-state="unavailable"]').innerText(), reason);
                assert.equal(await page.locator('[data-wallet-metric], [data-wallet-category]').count(), 0);
            }
        }
        assert.deepEqual(errors, []);
        console.log(`${mode.name}: exact Persian display, keyboard, direction and states passed (contrast ${contrast.toFixed(2)}:1)`);
    } finally {
        await context.close();
    }
}

async function paymentTrace(browser, base, file) {
    const { context } = await start(browser, base, modes[0]);
    try {
        await login(context, base);
        const initial = traces(file).length;
        const response = await context.request.get(base + payment + '&download=csv');
        assert.equal(response.status(), 200);
        assert.match(response.headers()['content-disposition'], /attachment; filename="faoxima-payments-2025-11-12.csv"/);
        const body = await response.text();
        assert.match(body, /45000/);
        return { body, sql: traces(file).slice(initial) };
    } finally {
        await context.close();
    }
}

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });
    try {
        for (const [i, mode] of modes.entries()) await journey(browser, mode, i === 0);
        assert.deepEqual(await paymentTrace(browser, origin, traceFile), await paymentTrace(browser, baseline, baselineTraceFile));
        console.log('Pinned baseline payment CSV bytes and SQL matched exactly.');
    } finally {
        await browser.close();
    }
})().catch(err => { console.error(err); process.exitCode = 1; });
