'use strict';

const assert = require('node:assert/strict');
const {mkdir} = require('node:fs/promises');
const {join} = require('node:path');
const {chromium} = require('playwright');

const route = '/panel/users.php';
const encoded = 'نمونه & + ۱۰۰%_';
const withSearch = route + '?role=n&ufilter=agent_debt&q=' + encodeURIComponent(encoded);
const cases = [
    {url: route, total: '۱۳', ids: ['8113', '8112', '8111', '8110', '8109']},
    {url: route + '?ufilter=agent_debt', total: '۹', ids: ['8104', '8105', '8107', '8108', '8109']},
    {url: route + '?role=n&ufilter=agent_debt&p=2', total: '۷', ids: ['8112', '8113']},
    {url: withSearch, total: '۱', ids: ['8109']},
    {url: route + '?role=n2&ufilter=active', total: '۲', ids: ['8106', '8105']},
    {url: route + '?role=missing&ufilter=missing&q=buyer', total: '۳', ids: ['8103', '8102', '8101']},
    {url: withSearch.replace('role=n&', 'role=f&'), total: '۰', ids: []},
];
const screenshotDir = process.env.PLAT019_SCREENSHOTS;

function fixtureOrigin(value) {
    const url = new URL(value);
    assert.ok(url.protocol === 'http:' && url.hostname === '127.0.0.1' && url.port && url.pathname === '/'
        && !url.search && !url.hash && !url.username && !url.password, 'Use the disposable loopback fixture');
    return url.origin;
}

async function openPage(browser, origin, width, dir, theme) {
    const context = await browser.newContext({baseURL: origin, viewport: {width, height: 900}, reducedMotion: 'reduce', colorScheme: theme});
    const external = [];
    await context.route('**/*', route => {
        const url = route.request().url();
        if (new URL(url).origin === origin) return route.continue();
        external.push(url);
        return route.abort();
    });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.addInitScript(({dir, theme}) => {
        localStorage.setItem('faoxima_theme', theme);
        document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = dir; }, {once: true});
    }, {dir, theme});
    return {page, context, external, errors};
}

async function login(page, role = 'administrator') {
    const response = await page.request.get('/panel/fixture-login.php?role=' + role);
    assert.equal(response.status(), 204);
}

async function capture(page, name, section = null) {
    if (!screenshotDir) return;
    await mkdir(screenshotDir, {recursive: true});
    await page.evaluate(() => document.fonts.ready);
    await (section || page).screenshot({path: join(screenshotDir, name + '.png'), animations: 'disabled'});
}

function statements(response) {
    const header = response.headers()['x-plat019-statements'];
    assert.ok(header, 'Synthetic SQL trace missing');
    return JSON.parse(Buffer.from(header, 'base64').toString('utf8'));
}

async function selectUrl(link, origin) {
    const url = new URL(await link.getAttribute('href'), origin + route);
    assert.equal(url.pathname, route);
    return Object.fromEntries(url.searchParams);
}

async function loadView(page, entry) {
    const requests = [];
    const record = request => {
        const url = new URL(request.url());
        requests.push([request.method(), request.resourceType(), url.pathname + url.search].join(' '));
    };
    page.on('request', record);
    try {
        const response = await page.goto(entry.url);
        assert.equal(response.status(), 200);
        await page.waitForLoadState('networkidle');
        const source = await response.text();
        const table = source.match(/<table id="usersTable"[\s\S]*?<\/table>/)?.[0];
        assert.ok(table);
        assert.deepEqual(await page.locator('#usersTable tbody tr .users-id').allTextContents(), entry.ids);
        assert.match(await page.locator('.users-result-count').textContent(), new RegExp(`^${entry.total} کاربر`));
        const cards = page.locator('.users-totals a');
        const hrefs = await cards.evaluateAll(links => links.map(link => link.getAttribute('href')));
        assert.deepEqual(hrefs, ['users.php', 'users.php?ufilter=active', 'users.php?ufilter=block',
            'users.php?ufilter=balance', 'users.php?ufilter=agent_debt']);
        assert.deepEqual(await cards.locator('[data-count]').evaluateAll(nodes => nodes.map(node => node.dataset.count)), ['13', '11', '2', '560']);
        assert.match(await cards.last().innerText(), /۱,۱۷۰|۱٬۱۷۰/);
        const sql = statements(response);
        assert.ok(sql.every(statement => /^SELECT\b/i.test(statement.trim())));
        return {table, sql, requests: requests.sort()};
    } finally {
        page.off('request', record);
    }
}

async function checkParity(browser, origin, beforeOrigin) {
    const fresh = await openPage(browser, origin, 1280, 'rtl', 'light');
    const base = await openPage(browser, beforeOrigin, 1280, 'rtl', 'light');
    try {
        await login(fresh.page);
        await login(base.page);
        for (const entry of cases) {
            const before = await loadView(base.page, entry);
            const after = await loadView(fresh.page, entry);
            assert.deepEqual(after, before, `SQL, exact table/link HTML, and request inventory for ${entry.url}`);
            if (entry.url === withSearch) {
                assert.equal(await base.page.locator('.users-filter-context').count(), 0);
                await capture(base.page, 'before-1280-rtl-light');
                await capture(fresh.page, 'after-1280-rtl-light');
            }
        }
        assert.deepEqual(base.external, []);
        assert.deepEqual(fresh.external, []);
        assert.deepEqual(base.errors, []);
        assert.deepEqual(fresh.errors, []);
    } finally {
        await base.context.close();
        await fresh.context.close();
    }
}

async function checkLayouts(browser, origin) {
    for (const [width, dir, theme] of [[320, 'rtl', 'dark'], [425, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
        const {page, context, external, errors} = await openPage(browser, origin, width, dir, theme);
        try {
            await login(page);
            await page.goto(withSearch);
            const summary = page.getByRole('group', {name: 'آمار کل کاربران'});
            const filters = page.getByRole('region', {name: 'فیلترهای فهرست'});
            const roles = filters.getByRole('navigation', {name: 'سطح کاربری'});
            const views = filters.getByRole('navigation', {name: 'نمای حساب'});
            const active = filters.getByRole('list', {name: 'فیلترهای فعال'});
            const removeRole = active.getByRole('link', {name: 'حذف فیلتر سطح کاربری'});
            const removeView = active.getByRole('link', {name: 'حذف فیلتر نمای حساب'});
            const removeSearch = active.getByRole('link', {name: 'حذف فیلتر جست‌وجو'});
            const reset = filters.getByRole('link', {name: 'بازنشانی همهٔ فیلترها'});
            const debt = views.getByRole('link', {name: 'بدهی نمایندگان'});
            assert.equal(await summary.locator('[data-count]').first().getAttribute('data-count'), '13');
            assert.match(await page.locator('.users-result-count').innerText(), /^۱ کاربر/);
            assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [dir, theme]);
            assert.equal(await filters.evaluate(el => el.scrollWidth <= el.clientWidth && document.documentElement.scrollWidth <= innerWidth), true);
            assert.deepEqual(await active.locator('bdi').allTextContents(), ['نماینده', 'بدهی نمایندگان', encoded]);
            assert.equal(await roles.getByRole('link', {name: 'نماینده', exact: true}).getAttribute('aria-current'), 'page');
            assert.equal(await debt.getAttribute('aria-current'), 'page');
            assert.deepEqual(await selectUrl(removeRole, origin), {q: encoded, ufilter: 'agent_debt'});
            assert.deepEqual(await selectUrl(removeView, origin), {q: encoded, role: 'n'});
            assert.deepEqual(await selectUrl(removeSearch, origin), {ufilter: 'agent_debt', role: 'n'});
            assert.deepEqual(await selectUrl(reset, origin), {});
            await capture(page, `filters-${width}-${dir}-${theme}`, filters);
            await removeRole.focus();
            await page.keyboard.press('Tab');
            assert.ok(await removeView.evaluate(el => {
                const style = getComputedStyle(el);
                return el === document.activeElement && el.matches(':focus-visible') && style.outlineStyle === 'solid'
                    && parseFloat(style.outlineWidth) >= 2 && el.getBoundingClientRect().height >= 44;
            }));
            await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
            assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams), {q: encoded, role: 'n'});
            await Promise.all([page.waitForNavigation(), debt.press('Enter')]);
            assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams), {q: encoded, ufilter: 'agent_debt', role: 'n'});
            await Promise.all([page.waitForNavigation(), removeSearch.press('Enter')]);
            assert.equal(new URL(page.url()).searchParams.has('q'), false);
            assert.match(await page.locator('.users-result-count').innerText(), /^۷ کاربر/);
            await Promise.all([page.waitForNavigation(), page.getByRole('link', {name: 'بعدی', exact: true}).press('Enter')]);
            assert.equal(new URL(page.url()).searchParams.get('p'), '2');
            assert.deepEqual(await selectUrl(removeRole, origin), {ufilter: 'agent_debt'});
            await Promise.all([page.waitForNavigation(), reset.press('Enter')]);
            assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams), {});
            assert.equal(await active.count(), 0);
            if (width === 320) {
                await page.goto(cases.at(-1).url);
                assert.match(await page.locator('.users-results').innerText(), /کاربری برای نمایش در این نما وجود ندارد/);
                await capture(page, 'empty-320-rtl-dark');
                const failure = await page.goto(route + '?fixture_error=list');
                assert.equal(failure.status(), 500);
                assert.equal(await filters.count(), 0);
                assert.equal(await summary.count(), 0);
                assert.match(await page.getByRole('heading', {level: 1}).textContent(), /دریافت فهرست کاربران ممکن نشد/);
                assert.doesNotMatch(await failure.text(), /PDOException|SQLSTATE|Synthetic/);
                assert.equal(statements(failure).length, 5);
            }
            assert.deepEqual(external, []);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    }
}

async function checkAccess(browser, origin, beforeOrigin) {
    for (const role of ['anonymous', 'support', 'seller']) {
        const fresh = await openPage(browser, origin, 390, 'rtl', 'dark');
        const base = await openPage(browser, beforeOrigin, 390, 'rtl', 'dark');
        try {
            if (role === 'anonymous') {
                for (const {page} of [fresh, base]) {
                    const response = await page.request.get(withSearch, {maxRedirects: 0});
                    assert.equal(response.status(), 303);
                    assert.match(response.headers().location, /^login\.php/);
                    assert.doesNotMatch(await response.text(), /users-filter-context|agent-encoded/);
                }
            } else {
                await login(fresh.page, role);
                await login(base.page, role);
                const before = await loadView(base.page, cases[3]);
                const after = await loadView(fresh.page, cases[3]);
                assert.deepEqual(after, before, `existing directory scope for ${role}`);
            }
        } finally {
            await fresh.context.close();
            await base.context.close();
        }
    }
}

(async () => {
    const origin = fixtureOrigin(process.env.PLAT019_URL);
    const before = fixtureOrigin(process.env.PLAT019_BEFORE_URL);
    const browser = await chromium.launch(process.env.CHROMIUM_BIN ? {executablePath: process.env.CHROMIUM_BIN} : {});
    try {
        await checkParity(browser, origin, before);
        await checkLayouts(browser, origin);
        await checkAccess(browser, origin, before);
        console.log('PLAT-019 passed seven before/after views, four real-page layouts, role access, exact SQL/table/request parity, and empty/error recovery.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
