'use strict';

const assert = require('node:assert/strict');
const {mkdir} = require('node:fs/promises');
const {join} = require('node:path');
const {chromium} = require('playwright');

const category = '/panel/category.php';
const product = '/panel/product.php';
const search = 'آزمایش & + / # <نمونه>';
const prefix = 'آزمایش';
const similar = search + ' ویژه';
const cases = [
    {url: category, query: '', ids: [2, 3, 1, 4, 5], total: '۸'},
    {url: category + '?p=2', query: '', ids: [6, 8, 7], total: '۸'},
    {url: category + '?q=' + encodeURIComponent(prefix), query: prefix, ids: [2, 3, 1, 4, 5], total: '۶'},
    {url: category + '?q=' + encodeURIComponent(prefix) + '&p=2', query: prefix, ids: [6], total: '۶'},
    {url: category + '?q=' + encodeURIComponent(search), query: search, ids: [2, 1], total: '۲'},
    {url: category + '?q=absent', query: 'absent', ids: [], total: '۰'},
    {url: category + '?p=50', query: '', ids: [6, 8, 7], total: '۸'},
    {url: category + '?q=0', query: '0', ids: [8], total: '۱'},
];
const screenshotDir = process.env.PLAT023_SCREENSHOTS;
const queryInput = '.fx-search-filter input[name="q"]';

function fixtureOrigin(value) {
    const url = new URL(value);
    assert.ok(url.protocol === 'http:' && url.hostname === '127.0.0.1' && url.port && url.pathname === '/'
        && !url.search && !url.hash && !url.username && !url.password, 'Use the disposable loopback fixture');
    return url.origin;
}

async function browserPage(browser, origin, width = 1280, dir = 'rtl', theme = 'light') {
    const context = await browser.newContext({baseURL: origin, viewport: {width, height: 900}, reducedMotion: 'reduce', colorScheme: theme});
    const blocked = [];
    await context.route('**/*', route => {
        const request = route.request();
        if (new URL(request.url()).origin === origin && request.method() === 'GET') return route.continue();
        blocked.push(request.method() + ' ' + request.url());
        return route.abort();
    });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.addInitScript(({dir, theme}) => {
        localStorage.setItem('faoxima_theme', theme);
        document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = dir; }, {once: true});
    }, {dir, theme});
    return {
        page,
        async close() {
            await context.close();
            assert.deepEqual(blocked, []);
            assert.deepEqual(errors, []);
        },
    };
}

async function login(page, role) {
    const response = await page.request.get('/panel/fixture-login.php?role=' + role);
    assert.equal(response.status(), 204);
}

function statements(response) {
    const header = response.headers()['x-plat023-statements'];
    assert.ok(header, 'Synthetic SQL trace missing');
    const sql = JSON.parse(Buffer.from(header, 'base64').toString('utf8'));
    assert.ok(sql.every(statement => /^\s*(SELECT|SHOW)\s/i.test(statement)), 'Every traced statement is read-only');
    return sql;
}

async function capture(page, name) {
    if (!screenshotDir) return;
    await mkdir(screenshotDir, {recursive: true});
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({path: join(screenshotDir, name + '.png'), animations: 'disabled'});
}

function contractMarkup(source) {
    const normalized = source
        .replace(/<a class="category-product-search"[^>]*>[^<]*<\/a>/g, '')
        .replace(/(name="_csrf" value="|data-csrf=")[a-f0-9]{64}"/g, '$1SYNTHETIC-CSRF"')
        .replace(/>\s+</g, '><');
    const forms = [...normalized.matchAll(/<form\b[\s\S]*?<\/form>/g)].map(match => match[0]);
    assert.equal(forms.length, 6, 'Logout, search, bulk deletion, single deletion, add and edit forms');
    const pager = normalized.match(/<div class="mdt-pager">[\s\S]*?<\/div>/)?.[0];
    const modal = normalized.match(/<div id="modal-move-category"[\s\S]*?(?=<div id="modal-add-category")/)?.[0];
    assert.ok(modal?.includes('data-endpoint="order.php"'));
    return {forms, pager, modal};
}

async function visit(page, entry, updated) {
    const requests = [];
    const record = request => {
        const url = new URL(request.url());
        requests.push([request.method(), request.resourceType(), url.pathname + url.search].join(' '));
    };
    page.on('request', record);
    try {
        const response = await page.goto(entry.url);
        assert.equal(response.status(), 200);
        const source = await response.text();
        assert.ok(source.includes('id="categoriesTable"'), 'Rendered real category list');
        await page.waitForFunction(() => window.__fxAdModalState === 'none');
        await page.waitForLoadState('networkidle');
        assert.equal(await page.locator(queryInput).inputValue(), entry.query);
        assert.deepEqual(await page.locator('#categoriesTable tbody .category-id').allTextContents(), entry.ids.map(id => '#' + id));
        if (updated) {
            const context = page.getByRole('region', {name: 'دسته‌بندی محصولات'});
            assert.deepEqual(await context.locator('dt').allTextContents(), ['کل نتایج', 'دسته‌بندی‌های این صفحه']);
            assert.deepEqual(await context.locator('dd').allTextContents(), [entry.total, '۰۱۲۳۴۵'[entry.ids.length]]);
            assert.deepEqual(await context.locator('bdi').allTextContents(), entry.query ? [entry.query] : []);
            assert.equal(await page.locator('.category-product-search').count(), entry.ids.length);
            assert.equal(await page.getByText('جست‌وجوی عمومی محصولات', {exact: false}).count(), entry.ids.length ? 1 : 0);
        }
        // Shared header image timing can produce a second request for the same logo.
        const logo = 'GET image /panel/logo/faoxima.jpg';
        const inventory = requests.filter((request, index) => request !== logo || requests.indexOf(logo) === index);
        return {contracts: contractMarkup(source), sql: statements(response), requests: inventory.sort(), bytes: Buffer.byteLength(source)};
    } finally {
        page.off('request', record);
    }
}

async function inspectOrdering(page) {
    const trigger = page.getByRole('button', {name: 'جابجایی دسته‌بندی‌ها'});
    const requested = page.waitForResponse(response => new URL(response.url()).pathname === '/panel/order.php');
    await trigger.click();
    const response = await requested;
    const url = new URL(response.url());
    assert.equal(response.status(), 200);
    assert.equal(response.request().method(), 'GET');
    assert.equal(url.searchParams.get('entity'), 'category');
    assert.deepEqual([...url.searchParams.keys()], ['entity', '_']);
    const result = await response.json();
    assert.equal(result.ok, true);
    assert.deepEqual(result.items.map(item => item.id), [2, 3, 1, 4, 5, 6, 8, 7]);
    const modal = page.locator('#modal-move-category');
    const items = modal.locator('.ord-item');
    await items.first().waitFor();
    const listedIds = () => items.evaluateAll(nodes => nodes.map(node => Number(node.dataset.id)));
    assert.deepEqual(await listedIds(), [2, 3, 1, 4, 5]);
    await modal.getByRole('button', {name: 'صفحه ۲', exact: true}).click();
    assert.deepEqual(await listedIds(), [6, 8, 7]);
    await modal.locator('.modal-close[data-order-close]').click();
    await modal.waitFor({state: 'hidden'});
    assert.equal(await trigger.evaluate(node => node === document.activeElement), true, 'Closing ordering restores focus to its trigger');
    return {result, sql: statements(response)};
}

async function parity(browser, beforeOrigin, afterOrigin) {
    const before = await browserPage(browser, beforeOrigin);
    const after = await browserPage(browser, afterOrigin);
    try {
        await Promise.all([login(before.page, 'administrator'), login(after.page, 'administrator')]);
        for (const entry of cases) {
            const [base, updated] = await Promise.all([visit(before.page, entry, false), visit(after.page, entry, true)]);
            assert.deepEqual(updated.contracts, base.contracts, 'Form, pager and ordering modal parity for ' + entry.url);
            assert.deepEqual(updated.sql, base.sql, 'SQL parity for ' + entry.url);
            assert.deepEqual(updated.requests, base.requests, 'Request inventory parity for ' + entry.url);
            console.log('Category parity', JSON.stringify({
                query: entry.query, rows: entry.ids.length, statementsBefore: base.sql.length, statementsAfter: updated.sql.length,
                requestsBefore: base.requests.length, requestsAfter: updated.requests.length, bytesBefore: base.bytes, bytesAfter: updated.bytes,
            }));
            if (entry === cases[0]) {
                await Promise.all([capture(before.page, 'desktop-before'), capture(after.page, 'desktop-after')]);
            }
            if (entry === cases[3]) {
                assert.match(await after.page.locator('#category-order-context').textContent(), /همهٔ دسته‌بندی‌های کاتالوگ/);
                const [previous, current] = await Promise.all([inspectOrdering(before.page), inspectOrdering(after.page)]);
                assert.deepEqual(current, previous, 'Real order response and SQL are equal while directory is filtered');
                console.log('Ordering GET rows before/after', previous.result.items.length, current.result.items.length);
            }
            if (entry === cases[5]) await capture(after.page, 'desktop-empty');
        }
    } finally {
        await Promise.all([before.close(), after.close()]);
    }
}

async function access(browser, origin, updated) {
    for (const [role, categoryStatus, productStatus] of [
        ['guest', 303, 303], ['viewer', 403, 403], ['support', 403, 200],
        ['seller', 403, 200], ['owner', 200, 200],
    ]) {
        const fixture = await browserPage(browser, origin);
        try {
            const {page} = fixture;
            if (role !== 'guest') await login(page, role);
            const [directory, products] = await Promise.all([
                page.request.get(category + '?q=' + encodeURIComponent(search), {maxRedirects: 0}),
                page.request.get(product + '?q=' + encodeURIComponent(search), {maxRedirects: 0}),
            ]);
            assert.equal(directory.status(), categoryStatus, role + ' category access');
            assert.equal(products.status(), productStatus, role + ' product access');
            const source = await directory.text();
            if (categoryStatus === 200) assert.ok(source.includes('id="categoriesTable"'));
            assert.equal(source.includes('class="category-product-search"'), categoryStatus === 200 && updated, role + ' link visibility');
            if (categoryStatus !== 200) assert.ok(!source.includes('id="categoriesTable"'));
            if (productStatus === 200) assert.ok((await products.text()).includes('id="productsTable"'));
        } finally {
            await fixture.close();
        }
    }
}

async function journey(browser, origin) {
    const fixture = await browserPage(browser, origin);
    const {page} = fixture;
    try {
        await login(page, 'administrator');
        await page.goto(category + '?p=2');
        const searchField = page.locator(queryInput);
        async function submitQuery(query) {
            await searchField.fill(query);
            await Promise.all([
                page.waitForURL(url => url.pathname === category && url.searchParams.get('q') === query && !url.searchParams.has('p')),
                searchField.press('Enter'),
            ]);
        }
        await submitQuery(prefix);
        assert.equal(await page.locator('.category-product-search').count(), 5);
        const next = page.locator('.mdt-pager a').filter({hasText: '۲'});
        await next.click();
        await page.waitForURL(url => url.searchParams.get('p') === '2');
        assert.equal(new URL(page.url()).searchParams.get('q'), prefix);
        assert.equal(await page.locator('.category-product-search').count(), 1);
        await page.getByRole('link', {name: 'حذف فیلتر'}).click();
        await page.waitForURL(url => url.pathname === category && !url.search);
        assert.equal(await searchField.inputValue(), '');
        await submitQuery('absent');
        assert.equal(await page.getByText('دسته‌بندی موردنظر پیدا نشد').count(), 1);
        await page.getByRole('link', {name: 'نمایش همهٔ دسته‌بندی‌ها'}).click();
        await page.waitForURL(url => url.pathname === category && !url.search);
        await submitQuery(search);
        const links = page.locator('.category-product-search');
        assert.deepEqual(await links.evaluateAll(nodes => nodes.map(node => new URL(node.href).searchParams.get('q'))), [similar, search]);
        const link = page.getByRole('link', {name: 'جست‌وجوی محصولات برای ' + search, exact: true});
        assert.deepEqual(await link.evaluate(node => [...new URL(node.href).searchParams.entries()]), [['q', search]]);
        await link.focus();
        await page.keyboard.press('Enter');
        await page.waitForURL(url => url.pathname === product);
        assert.equal(await page.locator(queryInput).inputValue(), search);
        assert.deepEqual(await page.locator('#productsTable tbody .product-id').allTextContents(), ['#11', '#12', '#13']);
        const otherCategory = page.locator('#productsTable tbody tr').filter({has: page.getByText('#12', {exact: true})});
        assert.match(await otherCategory.locator('td[data-label="دسته‌بندی"]').textContent(), /دیگر/);
        await capture(page, 'broad-product-results');
    } finally {
        await fixture.close();
    }
}

async function layouts(browser, origin) {
    for (const [width, dir, theme] of [[320, 'rtl', 'dark'], [425, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
        const fixture = await browserPage(browser, origin, width, dir, theme);
        const {page} = fixture;
        try {
            await login(page, 'administrator');
            await page.goto(cases[4].url);
            assert.equal(await page.locator('html').getAttribute('data-theme'), theme);
            assert.equal(await page.locator('html').getAttribute('dir'), dir);
            const link = page.getByRole('link', {name: 'جست‌وجوی محصولات برای ' + search, exact: true});
            await link.scrollIntoViewIfNeeded();
            await link.focus();
            await page.keyboard.press('Shift+Tab');
            assert.equal(await link.evaluate(node => node !== document.activeElement), true);
            await page.keyboard.press('Tab');
            const metrics = await link.evaluate(node => {
                const rect = node.getBoundingClientRect();
                const css = getComputedStyle(node);
                return {focus: node.matches(':focus-visible'), outline: css.outlineStyle, height: rect.height,
                    fits: rect.left >= 0 && rect.right <= document.documentElement.clientWidth};
            });
            assert.deepEqual([metrics.focus, metrics.outline, metrics.fits], [true, 'solid', true]);
            assert.ok(metrics.height >= 44, 'Product-link tap target');
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1));
            await capture(page, 'focus-' + [width, dir, theme].join('-'));
        } finally {
            await fixture.close();
        }
    }
}

async function main() {
    const before = fixtureOrigin(process.env.PLAT023_BEFORE_URL);
    const after = fixtureOrigin(process.env.PLAT023_URL);
    assert.notEqual(before, after);
    const browser = await chromium.launch({executablePath: process.env.PLAT023_CHROMIUM || undefined});
    try {
        await parity(browser, before, after);
        await access(browser, before, false);
        await access(browser, after, true);
        await journey(browser, after);
        await layouts(browser, after);
        console.log('PLAT-023 passed: 8 category parity cases, ordering, 5 access boundaries before/after, search journey, and 4 layouts.');
    } finally {
        await browser.close();
    }
}

main().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
