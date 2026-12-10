'use strict';

const assert = require('node:assert/strict');
const {mkdir} = require('node:fs/promises');
const {join} = require('node:path');
const {chromium} = require('playwright');

const route = '/panel/guides.php';
const categoryName = '01 دسته & + / # <آزمون>';
const search = 'آزمایش & + / # <راهنما> ۱۰۰%_!';
const exact = route + '?q=' + encodeURIComponent(search).replace('!', '%21');
const broad = route + '?q=' + encodeURIComponent('آزمایش');
const firstPage = [1, 3, 2, 4, 5, ...Array.from({length: 13}, (_, index) => index + 6)];
const cases = [
    {url: route, ids: firstPage, total: '۲۲', page: '۱۸'},
    {url: route + '?p=2', ids: [19, 20, 21, 22], total: '۲۲', page: '۴'},
    {url: broad, ids: firstPage, total: '۲۱', page: '۱۸'},
    {url: broad + '&p=2', ids: [19, 20, 21], total: '۲۱', page: '۳'},
    {url: broad + '&p=99', ids: [19, 20, 21], total: '۲۱', page: '۳'},
    {url: exact, ids: [1, 2], total: '۲', page: '۲'},
    {url: route + '?q=absent', ids: [], total: '۰', page: '۰'},
    {url: broad + '&p=2&fixture_failure=count', status: 503, retry: broad + '&p=2'},
    {url: exact + '&fixture_failure=rows', status: 503, retry: exact},
    {url: exact + '&id=678', ids: [1, 2], total: '۲', page: '۲', status: 404},
    {url: exact + '&id=2', editor: '2'},
    {url: exact + '&new=1', editor: ''},
];
const screenshots = process.env.PLAT024_SCREENSHOTS;
const queryInput = '.aw-filter input[name="q"]';
const guideCards = '.aw-guide-card';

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

async function capture(page, name) {
    if (!screenshots) return;
    await mkdir(screenshots, {recursive: true});
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({path: join(screenshots, name + '.png'), animations: 'disabled'});
}

function statements(response) {
    const header = response.headers()['x-plat024-statements'];
    assert.ok(header, 'Synthetic SQL trace missing');
    const sql = JSON.parse(Buffer.from(header, 'base64').toString('utf8'));
    assert.ok(sql.every(statement => /^\s*(SELECT|SHOW)\s/i.test(statement)));
    return sql;
}

async function ids(page, onlyVisible = false) {
    return page.locator(guideCards + (onlyVisible ? ':visible' : '')).locator('a')
        .evaluateAll(anchors => anchors.map(anchor => Number(new URL(anchor.href).searchParams.get('id'))));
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
        assert.equal(response.status(), entry.status ?? 200);
        const source = await response.text();
        await page.waitForFunction(() => window.__fxAdModalState === 'none');
        await page.waitForLoadState('networkidle');

        const query = new URL(entry.url, 'http://127.0.0.1').searchParams.get('q') ?? '';
        if ('editor' in entry) {
            assert.equal(await page.locator('.aw-guide-editor input[name="id"]').first().inputValue(), entry.editor);
            assert.equal(await page.locator('.aw-guide-editor input[name="revision"]').first().inputValue().then(value => value.length), 64);
            const back = page.getByRole('link', {name: 'فهرست راهنماها'});
            assert.equal(await back.evaluate(link => new URL(link.href).searchParams.get('q')), query);
        } else {
            assert.doesNotMatch(source, /fixturePrivateMedia|fixture-private-(?:guide-body|download-title|link)|guides\.invalid/);
            assert.deepEqual(await ids(page), entry.ids ?? []);
            if (!entry.retry || updated) assert.equal(await page.locator(queryInput).inputValue(), query);
            if (updated && entry.ids) {
                assert.deepEqual(await page.locator('.guide-scope dt').allTextContents(), ['کل نتایج جست‌وجو', 'راهنماهای این صفحه']);
                assert.deepEqual(await page.locator('.guide-scope dd').allTextContents(), [entry.total, entry.page]);
                assert.equal(await page.locator('[data-guide-filters]').count(), Number(entry.ids.length > 0));
            }
            if (entry.retry) {
                assert.match(await page.getByRole('alert').textContent(), /دریافت راهنماها ممکن نشد/);
                if (updated) {
                    const retry = page.getByRole('link', {name: 'تلاش دوباره'});
                    assert.equal(await retry.evaluate(link => new URL(link.href).pathname + new URL(link.href).search), entry.retry);
                    assert.equal(await page.locator('.guide-scope').count(), 0);
                    assert.equal(await page.locator('[data-guide-filters]').count(), 0);
                }
            }
        }

        const normalized = source.replace(/(name="_csrf" value=")[a-f0-9]{64}"/g, '$1SYNTHETIC-CSRF"');
        const forms = [...normalized.matchAll(/<form\b[\s\S]*?<\/form>/gi)].map(match => match[0])
            .filter(form => !entry.retry || !form.startsWith('<form method="get" class="aw-card aw-filter">'))
            .map(form => form.replace(/>\s+</g, '><'));
        const pager = normalized.match(/<div class="mdt-foot">[\s\S]*?<\/div>(?:<\/div>|<div class="mdt-pager">[\s\S]*?<\/div>)/)?.[0];
        const edits = await page.locator(guideCards + ' a').evaluateAll(nodes => nodes.map(node => node.getAttribute('href')));
        const names = await page.locator(guideCards + ' h2').allTextContents();
        // The shared header can request the same logo twice, depending on image timing.
        const logo = 'GET image /panel/logo/faoxima.jpg';
        const inventory = requests.filter((request, index) => request !== logo || requests.indexOf(logo) === index);
        return {forms, pager, edits, names, sql: statements(response), requests: inventory.sort(), bytes: Buffer.byteLength(source)};
    } finally {
        page.off('request', record);
    }
}

async function parity(browser, beforeOrigin, afterOrigin) {
    const before = await browserPage(browser, beforeOrigin);
    const after = await browserPage(browser, afterOrigin);
    try {
        await Promise.all([login(before.page, 'administrator'), login(after.page, 'administrator')]);
        for (const [index, entry] of cases.entries()) {
            const [base, updated] = await Promise.all([visit(before.page, entry, false), visit(after.page, entry, true)]);
            for (const key of ['forms', 'pager', 'edits', 'names', 'sql', 'requests']) {
                assert.deepEqual(updated[key], base[key], key + ' parity for ' + entry.url);
            }
            console.log('Guide parity', JSON.stringify({
                case: index, status: entry.status ?? 200, rows: entry.ids?.length ?? 0, statementsBefore: base.sql.length, statementsAfter: updated.sql.length,
                requestsBefore: base.requests.length, requestsAfter: updated.requests.length, bytesBefore: base.bytes, bytesAfter: updated.bytes,
            }));
            if (index === 0) await Promise.all([capture(before.page, 'desktop-before'), capture(after.page, 'desktop-after')]);
            if (index === 6) await capture(after.page, 'server-empty');
            if (index === 7) await capture(after.page, 'read-error');
        }
    } finally {
        await Promise.all([before.close(), after.close()]);
    }
}

async function access(browser, origin) {
    for (const [role, status] of [['guest', 303], ['viewer', 403], ['support', 403], ['seller', 403], ['owner', 200], ['administrator', 200]]) {
        const fixture = await browserPage(browser, origin);
        try {
            const {page} = fixture;
            if (role !== 'guest') await login(page, role);
            for (const path of [exact, exact + '&id=2', exact + '&new=1']) {
                const response = await page.request.get(path, {maxRedirects: 0});
                assert.equal(response.status(), status, role + ' access to ' + path);
                if (status !== 200) assert.doesNotMatch(await response.text(), /fixturePrivateMedia|راهنمای اتصال|aw-guide-card/);
            }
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
        await page.goto(broad + '&p=2&fixture_failure=rows');
        await Promise.all([
            page.waitForURL(url => url.searchParams.get('p') === '2' && !url.searchParams.has('fixture_failure')),
            page.getByRole('link', {name: 'تلاش دوباره'}).click(),
        ]);
        assert.deepEqual(await ids(page), [19, 20, 21]);
        const searchField = page.locator(queryInput);
        await searchField.fill(search);
        await Promise.all([
            page.waitForURL(url => url.searchParams.get('q') === search && !url.searchParams.has('p')),
            searchField.press('Enter'),
        ]);
        assert.deepEqual(await ids(page), [1, 2], 'Literal % and _ exclude the similarly named guide');
        await page.waitForFunction(() => window.__fxAdModalState === 'none');
        await page.waitForLoadState('networkidle');

        const localRequests = [];
        const record = request => localRequests.push(request.url());
        page.on('request', record);
        const category = page.locator('[data-guide-category]');
        const content = page.locator('[data-guide-content]');
        const status = page.locator('[data-guide-status]');
        const reset = page.getByRole('button', {name: 'پاک‌کردن فیلترهای همین صفحه'});
        await category.selectOption({label: categoryName + ' ویژه'});
        assert.deepEqual(await ids(page, true), [2]);
        await content.selectOption('photo');
        assert.deepEqual(await ids(page, true), []);
        assert.match(await status.textContent(), /فیلترهای انتخابی پیدا نشد/);
        await capture(page, 'local-empty');
        await category.selectOption({label: 'همهٔ دسته‌ها'});
        assert.deepEqual(await ids(page, true), [1], 'Clearing the category keeps the media choice');
        await content.selectOption('download');
        assert.deepEqual(await ids(page, true), [1, 2]);
        await category.selectOption({label: categoryName});
        await content.selectOption('');
        assert.deepEqual(await ids(page, true), [1], 'Clearing the media choice keeps the category');
        assert.match(await status.textContent(), /۱ راهنما/);
        await reset.click();
        assert.deepEqual(await ids(page, true), [1, 2], 'Reset restores original order');
        assert.deepEqual([await category.inputValue(), await content.inputValue(), await status.textContent()], ['', '', '']);
        assert.deepEqual(await page.locator('.guide-scope dd').allTextContents(), ['۲', '۲']);
        assert.equal(new URL(page.url()).searchParams.get('q'), search);
        await page.waitForLoadState('networkidle');
        page.off('request', record);
        assert.deepEqual(localRequests, [], 'Local filters and reset make no requests');

        await Promise.all([
            page.waitForURL(url => url.searchParams.get('id') === '2'),
            page.locator(guideCards).nth(1).getByRole('link', {name: 'ویرایش راهنما'}).click(),
        ]);
        assert.equal(await page.locator('.aw-guide-editor input[name="id"]').first().inputValue(), '2');
        await Promise.all([
            page.waitForURL(url => !url.searchParams.has('id') && url.searchParams.get('q') === search),
            page.getByRole('link', {name: 'فهرست راهنماها'}).click(),
        ]);
        await Promise.all([
            page.waitForURL(url => !url.search),
            page.getByRole('link', {name: 'پاک‌کردن', exact: true}).click(),
        ]);
        assert.deepEqual(await ids(page), firstPage);
        const pageTwo = page.locator('.mdt-pager a').filter({hasText: '۲'});
        await Promise.all([page.waitForURL(url => url.searchParams.get('p') === '2'), pageTwo.click()]);
        assert.deepEqual(await ids(page), [19, 20, 21, 22]);
        assert.equal(await category.inputValue(), '');
        assert.equal(await content.inputValue(), '');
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
            await page.goto(exact);
            assert.equal(await page.locator('html').getAttribute('data-theme'), theme);
            assert.equal(await page.locator('html').getAttribute('dir'), dir);
            const category = page.locator('[data-guide-category]');
            const content = page.locator('[data-guide-content]');
            await category.focus();
            await page.keyboard.press('Tab');
            assert.equal(await content.evaluate(node => node === document.activeElement && node.matches(':focus-visible')), true);
            const outline = await content.evaluate(node => getComputedStyle(node).outlineStyle);
            const bounds = await content.boundingBox();
            assert.equal(outline, 'solid');
            assert.ok(bounds.height >= 44 && bounds.x >= 0 && bounds.x + bounds.width <= width, JSON.stringify({width, dir, theme, bounds}));
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1));
            await capture(page, 'focus-' + [width, dir, theme].join('-'));
        } finally {
            await fixture.close();
        }
    }
}

async function noScript(browser, origin) {
    const context = await browser.newContext({baseURL: origin, javaScriptEnabled: false});
    try {
        await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
        const page = await context.newPage();
        await login(page, 'administrator');
        await page.goto(exact);
        assert.deepEqual(await ids(page, true), [1, 2]);
        assert.equal(await page.locator('[data-guide-filters]').isHidden(), true);
        assert.equal(await page.locator(queryInput).inputValue(), search);
    } finally {
        await context.close();
    }
}

async function main() {
    const before = fixtureOrigin(process.env.PLAT024_BEFORE_URL);
    const after = fixtureOrigin(process.env.PLAT024_URL);
    assert.notEqual(before, after);
    const browser = await chromium.launch({executablePath: process.env.PLAT024_CHROMIUM || undefined});
    try {
        await parity(browser, before, after);
        await access(browser, before);
        await access(browser, after);
        await journey(browser, after);
        await layouts(browser, after);
        await noScript(browser, after);
        console.log('PLAT-024 passed: 12 before/after cases, 6 access boundaries across 3 routes, local filters, 4 layouts and no-JS fallback.');
    } finally {
        await browser.close();
    }
}

main().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
