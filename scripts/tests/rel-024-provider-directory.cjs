'use strict';

const assert = require('node:assert/strict');
const {mkdir} = require('node:fs/promises');
const {join} = require('node:path');
const {chromium} = require('playwright');

const route = '/panel/providers.php';
const allIds = [5, 8, 7, 21, 42, 67];
const rowHrefs = ids => ids.map(id => 'providers.php?id=' + id);

function fixtureOrigin(value) {
    const url = new URL(value);
    assert.ok(url.protocol === 'http:' && url.hostname === '127.0.0.1' && url.port && url.pathname === '/'
        && !url.search && !url.hash && !url.username && !url.password, 'Use only the disposable loopback fixture');
    return url.origin;
}

async function setup(browser, baseURL, width, direction, theme, javaScriptEnabled = true) {
    const context = await browser.newContext({
        baseURL, viewport: {width, height: 900}, colorScheme: theme, reducedMotion: 'reduce', javaScriptEnabled,
    });
    const unexpected = [];
    await context.route('**/*', request => {
        const input = request.request();
        const url = new URL(input.url());
        if (url.origin === baseURL && input.method() === 'GET') return request.continue();
        unexpected.push([input.method(), url.origin]);
        return request.abort();
    });
    const page = await context.newPage();
    page.setDefaultTimeout(6000);
    await page.addInitScript(({direction, theme}) => {
        localStorage.setItem('faoxima_theme', theme);
        document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = direction; }, {once: true});
    }, {direction, theme});
    const requests = [];
    const errors = [];
    page.on('request', request => {
        const url = new URL(request.url());
        requests.push([request.method(), url.pathname + url.search, request.resourceType()]);
    });
    page.on('pageerror', error => errors.push(error.message));
    return {context, page, unexpected, requests, errors};
}

async function seed(context, role = 'admin') {
    assert.equal((await context.request.get('/fixture-session', {params: {role}})).status(), 204);
}

async function capture(page, name) {
    const folder = process.env.FAOXIMA_PROVIDER_SCREENSHOTS;
    if (!folder) return;
    await mkdir(folder, {recursive: true});
    await page.evaluate(async () => {
        await document.fonts.ready;
        window.scrollTo({top: 0, behavior: 'instant'});
    });
    await page.screenshot({path: join(folder, name + '.png'), animations: 'disabled', fullPage: true});
}

function regions(page) {
    const main = page.getByRole('main');
    const directory = main.getByRole('region', {name: 'موقعیت‌های ثبت‌شده', exact: true});
    return {
        main, directory,
        search: directory.getByRole('searchbox', {name: 'جستجوی نام یا نوع پنل'}),
        type: directory.getByRole('combobox', {name: /^نوع ثبت‌شدهٔ پنل/}),
        sale: directory.getByRole('combobox', {name: /^تنظیم فروش/}),
        reset: directory.getByRole('button', {name: 'پاک‌کردن فیلترها', exact: true}),
    };
}

function visibleLinks(page) {
    return page.locator('main tbody tr:visible a').evaluateAll(nodes => nodes.map(el => el.getAttribute('href')));
}

function links(page) {
    return page.getByRole('main').locator('a').evaluateAll(nodes => nodes.map(el => [el.getAttribute('href'), el.textContent.trim()]));
}

function formMarkup(page) {
    return page.getByRole('main').locator('form').evaluateAll(forms => forms.map(el => el.outerHTML));
}

function xhr(requests) {
    return requests.filter(row => ['fetch', 'xhr'].includes(row[2])).map(row => row.slice(0, 2));
}

async function baseline(browser, origin) {
    const {context, page, unexpected, requests, errors} = await setup(browser, origin, 1280, 'rtl', 'light');
    try {
        await seed(context);
        await page.goto(route);
        await page.waitForLoadState('networkidle');
        assert.deepEqual(await visibleLinks(page), rowHrefs(allIds));
        const listLinks = await links(page);
        assert.deepEqual(xhr(requests), [['GET', '/panel/ad_api.php?action=modal']]);
        await capture(page, 'rel024-before-1280-rtl-light');
        await page.goto(route + '?id=7');
        const detail = await formMarkup(page);
        const detailLinks = await links(page);
        assert.equal(detail.length, 1);
        await page.goto(route + '?add=rebecca');
        const add = await formMarkup(page);
        const addLinks = await links(page);
        assert.equal(add.length, 1);
        assert.deepEqual(unexpected, []);
        assert.deepEqual(errors, []);
        return {listLinks, detail, detailLinks, add, addLinks};
    } finally {
        await context.close();
    }
}

async function choose(select, label) {
    await select.selectOption({label});
}

async function layouts(browser, origin, before) {
    for (const [width, direction, theme] of [[1280, 'rtl', 'light'], [390, 'rtl', 'dark'], [320, 'ltr', 'light'], [1024, 'ltr', 'dark']]) {
        const {context, page, unexpected, requests, errors} = await setup(browser, origin, width, direction, theme);
        try {
            await seed(context);
            const response = await page.goto(route);
            assert.equal(response.status(), 200);
            assert.equal(response.headers()['cache-control'], 'no-store');
            await page.waitForLoadState('networkidle');
            assert.deepEqual(xhr(requests), [['GET', '/panel/ad_api.php?action=modal']]);
            const requestCount = requests.length;
            assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [direction, theme]);
            const {main, directory, search, type, sale, reset} = regions(page);
            assert.deepEqual(await visibleLinks(page), rowHrefs(allIds));
            assert.deepEqual(await links(page), before.listLinks);
            assert.equal(await main.locator('form').count(), 0, 'Local controls have no submission path');
            assert.ok(await directory.getByText('نتیجهٔ پایش اتصال در صفحهٔ سلامت موقعیت‌ها دیده می‌شود.', {exact: false}).isVisible());
            assert.deepEqual(await directory.locator('[data-provider-total] dd').allTextContents(), ['۲', '۲', '۲']);
            assert.equal(await directory.getByRole('status').innerText(), '۶ از ۶ موقعیت');
            assert.ok(await directory.getByText('نام ثبت نشده').isVisible());
            assert.ok(await directory.getByText('نوع ثبت نشده', {exact: true}).last().isVisible());
            assert.ok(await main.evaluate(el => el.scrollWidth <= el.clientWidth && document.documentElement.scrollWidth <= innerWidth));
            assert.ok(await directory.locator('.aw-filter input, .aw-filter select, .aw-filter button, tbody a').evaluateAll(elements => elements.every(
                control => control.getBoundingClientRect().height >= 44)));
            if (width !== 1024) await capture(page, 'rel024-after-' + width + '-' + direction + '-' + theme);

            await search.fill('  تهران غرب REBECCA  ');
            assert.deepEqual(await visibleLinks(page), rowHrefs([7]));
            assert.equal(await directory.getByRole('status').innerText(), '۱ از ۶ موقعیت');
            if (width === 390) await capture(page, 'rel024-search-390-rtl-dark');

            await search.fill('حساب کیان');
            assert.deepEqual(await visibleLinks(page), rowHrefs([67]));
            await search.fill('');
            await choose(type, 'rebecca');
            await choose(sale, 'غیرفعال');
            assert.deepEqual(await visibleLinks(page), rowHrefs([42]));
            await search.fill('secret');
            assert.deepEqual(await visibleLinks(page), []);
            assert.ok(await directory.getByText('موقعیتی با این جستجو و فیلترها پیدا نشد.').isVisible());
            assert.equal(await directory.getByRole('status').innerText(), '۰ از ۶ موقعیت');
            if (width === 390) await capture(page, 'rel024-no-matches-390-rtl-dark');

            await sale.focus();
            await page.keyboard.press('Tab');
            assert.ok(await reset.evaluate(el => el.matches(':focus-visible')));
            await page.keyboard.press('Enter');
            assert.ok(await search.evaluate(el => document.activeElement === el));
            assert.deepEqual(await visibleLinks(page), rowHrefs(allIds));
            await choose(sale, 'نامشخص');
            assert.deepEqual(await visibleLinks(page), rowHrefs([5, 21]));
            await choose(type, 'نوع ثبت نشده');
            assert.deepEqual(await visibleLinks(page), rowHrefs([21]));
            assert.equal(requests.length, requestCount, 'Search, filters and reset cause no requests');
            assert.deepEqual(unexpected, []);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    }
}

async function cases(browser, origin, before) {
    const {context, page, unexpected, errors} = await setup(browser, origin, 390, 'rtl', 'dark');
    try {
        await seed(context);
        await page.goto(route + '?fixture=empty');
        const {directory} = regions(page);
        assert.ok(await directory.getByText('هنوز موقعیتی ثبت نشده است.').isVisible());
        assert.equal(await directory.getByRole('search').count(), 0);
        await capture(page, 'rel024-empty-390-rtl-dark');
        for (const [query, expected, originalLinks] of [['id=7', before.detail, before.detailLinks], ['add=rebecca', before.add, before.addLinks]]) {
            await page.goto(route + '?' + query);
            await page.waitForLoadState('networkidle');
            assert.deepEqual(await formMarkup(page), expected);
            assert.deepEqual(await links(page), originalLinks);
            assert.equal(await directory.count(), 0);
            assert.equal(await page.getByRole('main').locator('style, script').count(), 0);
        }
        assert.deepEqual(unexpected, []);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
}

async function access(browser, origin) {
    const {context, page, unexpected} = await setup(browser, origin, 320, 'ltr', 'light', false);
    try {
        const guest = await context.request.get(route, {maxRedirects: 0});
        assert.equal(guest.status(), 303);
        assert.match(guest.headers().location, /^login\.php/);
        await seed(context, 'staff');
        assert.equal((await context.request.get(route, {maxRedirects: 0})).status(), 403);
        await seed(context);
        await page.goto(route);
        const {directory} = regions(page);
        assert.deepEqual(await visibleLinks(page), rowHrefs(allIds));
        assert.equal(await directory.getByRole('search').count(), 0);
        assert.equal(await directory.getByRole('status').innerText(), '۶ از ۶ موقعیت');
        assert.deepEqual(unexpected, []);
    } finally {
        await context.close();
    }
}

async function benchmark(browser, origin) {
    for (const [width, direction, theme] of [[1280, 'rtl', 'light'], [390, 'rtl', 'dark']]) {
        const {context, page, requests, unexpected} = await setup(browser, origin, width, direction, theme);
        try {
            await seed(context);
            await page.goto(route + '?fixture=500');
            // Include the shared header's delayed startup request in the baseline.
            await page.waitForFunction(() => window.__fxAdModalState === 'none');
            await page.evaluate(() => document.fonts.ready);
            await page.waitForLoadState('networkidle');
            assert.deepEqual(xhr(requests), [['GET', '/panel/ad_api.php?action=modal']]);
            const count = requests.length;
            const {search, directory} = regions(page);
            assert.equal((await visibleLinks(page)).length, 500);
            const stats = await search.evaluate(input => {
                const table = document.getElementById('provider-directory-table');
                const samples = [];
                for (let i = 0; i < 32; i++) {
                    input.value = i % 2 === 0 ? 'needle' : '';
                    const start = performance.now();
                    input.dispatchEvent(new Event('input'));
                    table.getBoundingClientRect();
                    if (i > 0) samples.push(performance.now() - start);
                }
                samples.sort((a, b) => a - b);
                return {median: samples[15], p95: samples[29]};
            });
            assert.equal(await directory.getByRole('status').innerText(), '۵۰۰ از ۵۰۰ موقعیت');
            await search.fill('needle');
            assert.equal((await visibleLinks(page)).length, 100);
            assert.equal(requests.length, count);
            assert.deepEqual(unexpected, []);
            console.log('500 rows @ ' + width + 'px, search + layout: median ' + stats.median.toFixed(2) + ' ms, p95 ' + stats.p95.toFixed(2) + ' ms.');
        } finally {
            await context.close();
        }
    }
}

(async () => {
    const origin = fixtureOrigin(process.argv[2]);
    const before = fixtureOrigin(process.argv[3]);
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM_BIN || undefined});
    try {
        const original = await baseline(browser, before);
        await layouts(browser, origin, original);
        await cases(browser, origin, original);
        await access(browser, origin);
        await benchmark(browser, origin);
        console.log('REL-024 Chromium discovery, local filters, unchanged forms, responsive keyboard navigation and gates passed.');
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
