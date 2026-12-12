'use strict';

const assert = require('node:assert/strict');
const {chromium} = require('playwright');
const {fixtureOrigin, fixturePage, login, sql, botSql, capture} = require('./plat-027-agent-inventory.cjs');

const route = '/panel/agent_registry.php';
const screenshots = process.env.PLAT028_SCREENSHOTS;
const cards = '.agency-card';
const handleLabel = 'نام کاربری بات';
const ownerLabel = 'شناسهٔ کاربر ثبت‌شده';

async function cardIds(page) {
    return page.locator(cards + ' h3 bdi').allTextContents();
}

async function beforeAfter(browser, before, after) {
    const pages = await Promise.all([fixturePage(browser, before), fixturePage(browser, after)]);
    try {
        await Promise.all(pages.map(context => login(context.page, 'administrator')));
        for (const suffix of ['', '?p=2', '?p=999', '?handle=&owner=']) {
            const [base, candidate] = await Promise.all(pages.map(async ({page}) => {
                const response = await page.goto(route + suffix);
                assert.equal(response.status(), 200);
                return {
                    statements: botSql(response),
                    cards: await page.locator(cards).evaluateAll(rows => rows.map(row => row.outerHTML)),
                    pager: await page.getByRole('navigation', {name: 'صفحه‌بندی ثبت بات‌ها'}).innerHTML(),
                    title: await page.locator('#agency-records').textContent(),
                };
            }));
            assert.deepEqual(candidate, base, 'Exact unfiltered inventory parity for ' + suffix);
        }
        await Promise.all([capture(pages[0].page, 'before-unfiltered', screenshots), capture(pages[1].page, 'after-unfiltered', screenshots)]);
    } finally {
        await Promise.all(pages.map(context => context.close()));
    }
}

async function access(browser, origin) {
    for (const [role, status] of [['guest', 303], ['support', 403], ['seller', 403]]) {
        const fixture = await fixturePage(browser, origin);
        try {
            if (role !== 'guest') await login(fixture.page, role);
            for (const suffix of ['?handle=SunshineBot', '?owner=9001', '?handle%5B%5D=bad']) {
                const response = await fixture.page.request.get(route + suffix, {maxRedirects: 0});
                assert.equal(response.status(), status, role);
                assert.doesNotMatch(await response.text(), /SunshineBot|agency-cards/);
                assert.ok(sql(response, false).every(query => !/\bbotsaz\b/i.test(query)));
            }
        } finally {
            await fixture.close();
        }
    }
}

async function submit(page, {handle, owner}) {
    await page.getByRole('searchbox', {name: handleLabel}).fill(handle);
    await page.getByRole('textbox', {name: ownerLabel}).fill(owner);
    const next = page.waitForURL(url => !url.searchParams.has('p')
        && url.searchParams.get('handle') === handle && url.searchParams.get('owner') === owner);
    await page.getByRole('textbox', {name: ownerLabel}).press('Enter');
    await next;
}

async function discovery(browser, origin) {
    const fixture = await fixturePage(browser, origin);
    const {page, traffic} = fixture;
    try {
        await login(page, 'administrator');
        await page.goto(route + '?p=2');
        await submit(page, {handle: '', owner: '9001'});
        assert.match(await page.locator('#agency-records').textContent(), /ثبت‌های منطبق · ۲۴/);
        assert.equal(await page.locator(cards).count(), 20);
        await page.getByRole('link', {name: 'بعدی'}).click();
        await page.waitForURL(url => url.searchParams.get('p') === '2');
        assert.equal(new URL(page.url()).searchParams.get('owner'), '9001');
        assert.deepEqual(await cardIds(page), ['#27', '#26', '#25', '#2']);
        assert.equal(await page.locator(cards).nth(2).locator('.agency-warning').count(), 2);

        await submit(page, {handle: '@SuNsHiNeBot', owner: '9001'});
        assert.deepEqual(await cardIds(page), ['#25']);
        assert.equal(await page.getByRole('searchbox', {name: handleLabel}).inputValue(), 'sunshinebot');
        assert.equal(await page.locator(cards).first().locator('.agency-warning').count(), 2);
        await capture(page, 'combined', screenshots);

        const handle = await page.goto(route + '?handle=OnlyValidBot');
        assert.equal(handle.status(), 200);
        assert.deepEqual(await cardIds(page), ['#22']);
        assert.equal(await page.locator('.agency-warning').count(), 0);
        const statements = botSql(handle);
        assert.equal(statements.length, 4);
        assert.match(statements[0], /^SELECT COUNT\(\*\) FROM botsaz WHERE CAST\(LOWER\(CONVERT\(username USING ascii\)\) AS BINARY\) = \?$/);
        assert.ok(statements.every(query => !/OnlyValidBot/i.test(query)));
        assert.doesNotMatch(await handle.text(), /synthetic-private|bad-owner|bad-handle|OnlyvalıdBot/);

        await page.getByRole('link', {name: 'پاک‌کردن فیلترها'}).click();
        await page.waitForURL(url => !url.search);
        assert.equal(await page.locator(cards).count(), 20);

        const empty = await page.goto(route + '?handle=MissingBot');
        assert.equal(empty.status(), 200);
        assert.equal(botSql(empty).length, 1);
        assert.equal(await page.locator(cards).count(), 0);
        assert.match(await page.locator('main').textContent(), /هیچ ثبتی با فیلترهای واردشده/);
        await capture(page, 'filtered-empty', screenshots);

        for (const suffix of ['?handle%5B%5D=hello', '?owner=09001', '?handle=%3Cbad%3Ebot&owner=9001',
            '?handle=sunshinebot&owner=%DB%B9%DB%B0%DB%B0%DB%B1', '?handle=' + 'x'.repeat(33)]) {
            const invalid = await page.goto(route + suffix);
            assert.equal(invalid.status(), 422);
            assert.deepEqual(botSql(invalid), []);
            assert.equal(await page.locator(cards).count(), 0);
            assert.match(await page.getByRole('alert').textContent(), /فیلتر معتبر نیست/);
        }
        await capture(page, 'invalid', screenshots);

        for (const [kind, count] of [['fail-count', 1], ['fail-list', 2], ['fail-duplicates', 3]]) {
            const unavailable = await page.goto(route + '?owner=9001&p=2&fixture=' + kind);
            assert.equal(unavailable.status(), 503);
            assert.equal(botSql(unavailable).length, count);
            assert.equal(await page.locator(cards).count(), 0);
            assert.equal(await page.getByRole('textbox', {name: ownerLabel}).inputValue(), '9001');
        }
        const retry = page.getByRole('link', {name: 'تلاش دوباره'});
        assert.equal(await retry.getAttribute('href'), 'agent_registry.php?owner=9001&p=2');
        await capture(page, 'filtered-unavailable', screenshots);
        await retry.click();
        await page.waitForURL(url => !url.searchParams.has('fixture'));
        assert.deepEqual(await cardIds(page), ['#27', '#26', '#25', '#2']);

        assert.ok(traffic.every(path => path === route || /^\/panel\/(css|js|fonts|logo)\//.test(path)), traffic.join(', '));
    } finally {
        await fixture.close();
    }
}

async function layouts(browser, origin) {
    for (const [width, dir, theme] of [[320, 'rtl', 'dark'], [425, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
        const fixture = await fixturePage(browser, origin, width, dir, theme);
        const {page} = fixture;
        try {
            await login(page, 'administrator');
            await page.goto(route + '?owner=9001');
            assert.equal(await page.locator('html').getAttribute('dir'), dir);
            assert.equal(await page.locator('html').getAttribute('data-theme'), theme);
            await page.getByRole('searchbox', {name: handleLabel}).focus();
            await page.keyboard.press('Tab');
            const owner = page.getByRole('textbox', {name: ownerLabel});
            const focused = await owner.evaluate(element => ({
                visible: element === document.activeElement && element.matches(':focus-visible'),
                outline: getComputedStyle(element).outlineStyle,
                height: element.getBoundingClientRect().height,
            }));
            assert.ok(focused.visible && focused.outline === 'solid' && focused.height >= 44, JSON.stringify(focused));
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1));
            await capture(page, [width, dir, theme].join('-'), screenshots);
        } finally {
            await fixture.close();
        }
    }
}

async function main() {
    const before = fixtureOrigin(process.env.PLAT028_BEFORE_URL);
    const after = fixtureOrigin(process.env.PLAT028_URL);
    assert.notEqual(before, after);
    const browser = await chromium.launch({executablePath: process.env.PLAT028_CHROMIUM || undefined});
    try {
        await beforeAfter(browser, before, after);
        await access(browser, after);
        await discovery(browser, after);
        await layouts(browser, after);
        console.log('PLAT-028 passed 4 unfiltered before/after cases, role denial, exact discovery, filtered paging, error recovery and 4 layouts.');
    } finally {
        await browser.close();
    }
}

main().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
