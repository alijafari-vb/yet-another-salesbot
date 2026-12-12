'use strict';

const assert = require('node:assert/strict');
const {mkdir} = require('node:fs/promises');
const {join} = require('node:path');
const {chromium} = require('playwright');

const inventory = '/panel/agent_registry.php';
const requests = '/panel/agent_requests.php';
const snapshotDir = process.env.PLAT027_SCREENSHOTS;
const fixtureLink = 'فهرست ثبت بات‌های نمایندگی';

function fixtureOrigin(value) {
    const url = new URL(value);
    assert.ok(url.protocol === 'http:' && url.hostname === '127.0.0.1' && url.port && url.pathname === '/'
        && !url.search && !url.hash && !url.username && !url.password, 'Use an isolated loopback fixture');
    return url.origin;
}

async function fixturePage(browser, origin, width = 1280, dir = 'rtl', theme = 'light') {
    const context = await browser.newContext({baseURL: origin, viewport: {width, height: 900}, reducedMotion: 'reduce', colorScheme: theme});
    const blocked = [];
    const traffic = [];
    await context.route('**/*', route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin === origin && request.method() === 'GET') {
            traffic.push(url.pathname);
            return route.continue();
        }
        blocked.push(request.url());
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
        page, traffic,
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

function sql(response, required = true) {
    const header = response.headers()['x-plat027-sql'];
    if (required) assert.ok(header, 'SQL trace required');
    return header ? JSON.parse(Buffer.from(header, 'base64').toString('utf8')) : [];
}

function botSql(response) {
    const statements = sql(response).filter(query => /\bbotsaz\b/i.test(query));
    for (const statement of statements) {
        assert.match(statement, /^SELECT /i);
        assert.doesNotMatch(statement, /bot_token|admin_ids|setting|hide_panel/i);
    }
    return statements;
}

function formMarkup(html) {
    return [...html.matchAll(/<form\b[\s\S]*?<\/form>/gi)].map(match =>
        match[0].replace(/(name="_csrf" value=")[a-f0-9]{64}"/g, '$1FIXTURE"'));
}

async function capture(page, name, directory = snapshotDir) {
    if (!directory) return;
    await mkdir(directory, {recursive: true});
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({path: join(directory, name + '.png'), animations: 'disabled'});
}

async function agentRequestsParity(browser, before, after) {
    const pages = await Promise.all([fixturePage(browser, before), fixturePage(browser, after)]);
    try {
        await Promise.all(pages.map(context => login(context.page, 'administrator')));
        for (const path of [requests, requests + '?status=all&q=7001', requests + '?status=reject']) {
            const [old, current] = await Promise.all(pages.map(async ({page}) => {
                const response = await page.goto(path);
                assert.equal(response.status(), 200);
                await page.waitForFunction(() => window.__fxAdModalState === 'none');
                const html = await response.text();
                return {sql: sql(response), forms: formMarkup(html), main: await page.locator('main').textContent()};
            }));
            assert.deepEqual(current.sql, old.sql);
            assert.deepEqual(current.forms, old.forms);
            assert.equal(current.main.replace(fixtureLink, '').replace(/\s+/gu, ' ').trim(),
                old.main.replace(/\s+/gu, ' ').trim());
        }
        assert.equal(await pages[0].page.getByRole('link', {name: fixtureLink}).count(), 0);
        const link = pages[1].page.getByRole('link', {name: fixtureLink});
        const expected = pages[1].page.waitForURL('**/panel/agent_registry.php');
        await link.click();
        await expected;
        assert.match(await pages[1].page.locator('h1').textContent(), /ثبت‌های بات نمایندگی/);
        assert.equal((await pages[0].page.request.get(inventory)).status(), 404);
    } finally {
        await Promise.all(pages.map(context => context.close()));
    }
}

async function access(browser, origin) {
    for (const [role, status] of [['guest', 303], ['support', 403], ['seller', 403], ['administrator', 200]]) {
        const context = await fixturePage(browser, origin);
        try {
            if (role !== 'guest') await login(context.page, role);
            const response = await context.page.request.get(inventory, {maxRedirects: 0});
            assert.equal(response.status(), status, role);
            if (role !== 'administrator') {
                assert.doesNotMatch(await response.text(), /SunshineBot|agency-cards/);
                assert.ok(sql(response, false).every(query => !/\bbotsaz\b/i.test(query)));
            } else {
                const head = await context.page.request.head(inventory);
                assert.equal(head.status(), 200);
                assert.equal((await head.body()).length, 0);
                const post = await context.page.request.post(inventory);
                assert.equal(post.status(), 405);
                assert.equal(post.headers().allow, 'GET, HEAD');
                assert.deepEqual(sql(post, false), []);
            }
        } finally {
            await context.close();
        }
    }
}

async function firstPage(page, response) {
    assert.equal(response.status(), 200);
    assert.equal(await page.locator('.agency-card').count(), 20);
    const queries = botSql(response);
    assert.equal(queries.length, 4);
    assert.match(queries[1], /^SELECT id, id_user, username, time FROM botsaz ORDER BY id DESC LIMIT \? OFFSET \?$/);
    const source = await response.text();
    assert.doesNotMatch(source, /synthetic-private|bad-owner|bad-handle|OnlyvalıdBot/);
    const card = page.locator('.agency-card').first();
    assert.match(await card.textContent(), /#25/);
    assert.match(await card.textContent(), /@SunshineBot/);
    assert.match(await card.textContent(), /2024\/02\/29 23:59:59/);
    assert.equal(await card.locator('.agency-warning').count(), 2);
    assert.equal(await page.locator('.agency-card').nth(1).getByText('نامشخص', {exact: true}).count(), 3);
    const distinct = page.locator('.agency-card').filter({hasText: '@OnlyvalidBot'});
    assert.equal(await distinct.locator('.agency-warning').count(), 0);
    assert.equal(await page.locator('main form').count(), 1);
    assert.equal(await page.locator('main form').getAttribute('method'), 'get');
    assert.equal(await page.locator('.agency-card a').count(), 0);
    assert.match(await page.getByText('وضعیت فعالیت بات', {exact: false}).textContent(), /نامشخص/);
}

async function inventoryJourney(browser, origin) {
    const context = await fixturePage(browser, origin);
    const {page, traffic} = context;
    try {
        await login(page, 'administrator');
        await firstPage(page, await page.goto(inventory));
        await page.waitForLoadState('networkidle');
        assert.ok(traffic.every(path => path === inventory || /^\/panel\/(css|js|fonts|logo)\//.test(path)), traffic.join(', '));
        await page.getByRole('link', {name: 'بعدی'}).click();
        await page.waitForURL('**/agent_registry.php?p=2');
        assert.equal(await page.locator('.agency-card').count(), 5);
        assert.match(await page.locator('.agency-card').last().textContent(), /#1/);
        assert.match(await page.locator('.agency-card').last().textContent(), /نام بات در چند ثبت/);
        assert.match(await page.locator('.agency-card').nth(3).textContent(), /شناسهٔ کاربر در چند ثبت/);
        await page.getByRole('link', {name: 'قبلی'}).click();
        await page.waitForURL('**/agent_registry.php?p=1');
        assert.equal(await page.locator('.agency-card').count(), 20);

        const empty = await page.goto(inventory + '?fixture=empty');
        assert.equal(empty.status(), 200);
        assert.equal(botSql(empty).length, 1);
        assert.equal(await page.locator('.agency-card').count(), 0);
        assert.equal(await page.getByText('هنوز هیچ ثبت باتی', {exact: false}).count(), 1);
        await capture(page, 'empty');
        for (const [scenario, count] of [['fail-count', 1], ['fail-list', 2]]) {
            const error = await page.goto(inventory + '?fixture=' + scenario);
            assert.equal(error.status(), 503);
            assert.equal(botSql(error).length, count);
            assert.equal(await page.locator('.agency-card').count(), 0);
            assert.equal(await page.getByText('فهرست موقتاً در دسترس نیست', {exact: true}).count(), 1);
        }
        await capture(page, 'read-error');
        await page.getByRole('link', {name: 'تلاش دوباره'}).click();
        await page.waitForURL('**/panel/agent_registry.php');
        assert.equal(await page.locator('.agency-card').count(), 20);
    } finally {
        await context.close();
    }
}

async function layouts(browser, origin) {
    for (const [width, dir, theme] of [[320, 'rtl', 'dark'], [425, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
        const context = await fixturePage(browser, origin, width, dir, theme);
        const {page} = context;
        try {
            await login(page, 'administrator');
            await page.goto(inventory);
            assert.equal(await page.locator('html').getAttribute('dir'), dir);
            assert.equal(await page.locator('html').getAttribute('data-theme'), theme);
            await capture(page, [width, dir, theme].join('-'));
            await page.getByRole('link', {name: 'بعدی'}).focus();
            await page.keyboard.press('Shift+Tab');
            await page.keyboard.press('Tab');
            const next = page.getByRole('link', {name: 'بعدی'});
            assert.equal(await next.evaluate(element => element === document.activeElement && element.matches(':focus-visible')), true);
            assert.equal(await next.evaluate(element => getComputedStyle(element).outlineStyle), 'solid');
            assert.ok(await next.evaluate(element => element.getBoundingClientRect().height >= 44));
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1));
        } finally {
            await context.close();
        }
    }
}

async function main() {
    const before = fixtureOrigin(process.env.PLAT027_BEFORE_URL);
    const after = fixtureOrigin(process.env.PLAT027_URL);
    assert.notEqual(before, after);
    const browser = await chromium.launch({executablePath: process.env.PLAT027_CHROMIUM || undefined});
    try {
        await agentRequestsParity(browser, before, after);
        await access(browser, after);
        await inventoryJourney(browser, after);
        await layouts(browser, after);
        console.log('PLAT-027 passed 3 baseline route comparisons, 4 role boundaries, scoped SQL, duplicate/empty/error cases, pagination, and 4 layouts.');
    } finally {
        await browser.close();
    }
}

module.exports = {fixtureOrigin, fixturePage, login, sql, botSql, capture};

if (require.main === module) {
    main().catch(error => {
        console.error(error);
        process.exitCode = 1;
    });
}
