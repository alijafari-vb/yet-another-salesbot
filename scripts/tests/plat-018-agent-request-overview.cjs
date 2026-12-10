'use strict';

const assert = require('node:assert/strict');
const {createHash} = require('node:crypto');
const {mkdir} = require('node:fs/promises');
const {join} = require('node:path');
const {chromium} = require('playwright');

const route = '/panel/agent_requests.php';
const screenshotDir = process.env.PLAT018_SCREENSHOTS;

function fixtureOrigin(value) {
    const url = new URL(value);
    assert.ok(url.protocol === 'http:' && url.hostname === '127.0.0.1' && url.port && url.pathname === '/'
        && !url.search && !url.hash && !url.username && !url.password, 'Use the disposable loopback fixture');
    return url.origin;
}

async function openPage(browser, origin, width, dir, theme) {
    const context = await browser.newContext({baseURL: origin, viewport: {width, height: 900}, reducedMotion: 'reduce', colorScheme: theme});
    const external = [];
    await context.route('**/*', request => {
        const url = request.request().url();
        if (new URL(url).origin === origin) return request.continue();
        external.push(url);
        return request.abort();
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
    const header = response.headers()['x-plat018-statements'];
    assert.ok(header, 'Synthetic SQL trace missing');
    return JSON.parse(Buffer.from(header, 'base64').toString('utf8'));
}

async function counts(section) {
    return section.locator('dd').allTextContents();
}

async function formContracts(page) {
    const forms = await page.locator('.aw-agent-card form[method="post"]').evaluateAll(list => list.map(form => {
        const clone = form.cloneNode(true);
        const csrf = clone.elements.namedItem('_csrf');
        const token = csrf.value;
        csrf.setAttribute('value', 'SYNTHETIC-CSRF');
        return {
            token,
            request: clone.elements.namedItem('id').value,
            reference: clone.elements.namedItem('token').value,
            fields: [...clone.elements].map(control => [control.name, control.type]),
            markup: clone.outerHTML,
        };
    }));
    assert.equal(forms.length, 4);
    assert.equal(new Set(forms.map(form => form.token)).size, 1);
    const recorded = forms.find(form => form.request === '7001');
    const legacy = forms.find(form => form.request === '7002');
    assert.equal(recorded.reference, 'fixture-record-token');
    assert.equal(legacy.reference, createHash('sha256').update('legacy-agent/7002/1750000110').digest('hex').slice(0, 20));
    for (const form of forms) {
        assert.match(form.token, /^[a-f0-9]{64}$/);
        const required = [['_csrf', 'hidden'], ['id', 'hidden'], ['token', 'hidden'], ['reason', 'textarea']];
        const legacyFields = form === recorded ? [] : [['legacy_amount', 'number'], ['evidence', 'text']];
        assert.deepEqual(form.fields, [...required, ...legacyFields, ['decision', 'submit'], ['decision', 'submit']]);
    }
    return forms.map(form => form.markup);
}

async function baselineContract(browser, origin) {
    const {page, context, external, errors} = await openPage(browser, origin, 1280, 'rtl', 'light');
    try {
        await login(page);
        const response = await page.goto(route + '?status=all');
        assert.equal(response.status(), 200);
        await page.locator('.aw-agent-card').first().waitFor();
        assert.equal(await page.locator('.ar-overview').count(), 0);
        const contract = {sql: statements(response), forms: await formContracts(page)};
        await capture(page, 'before-1280-rtl-light');
        assert.deepEqual(external, []);
        assert.deepEqual(errors, []);
        return contract;
    } finally {
        await context.close();
    }
}

async function permissions(browser, origin) {
    for (const role of ['anonymous', 'support', 'seller', 'administrator']) {
        const {page, context} = await openPage(browser, origin, 390, 'rtl', 'dark');
        try {
            if (role !== 'anonymous') await login(page, role);
            if (role === 'administrator') {
                const denied = await page.request.post(route, {headers: {Origin: origin}, form: {}});
                assert.equal(denied.status(), 403);
                assert.match(await denied.text(), /CSRF/);
                assert.equal(statements(denied).some(sql => /Requestagent|agent_request_finance/i.test(sql)), false);
            } else {
                const response = await page.request.get(route + '?status=all', {maxRedirects: 0});
                assert.equal(response.status(), role === 'anonymous' ? 303 : 403);
                assert.doesNotMatch(await response.text(), /ar-overview|group_recorded|fixture-record-token/);
                assert.equal(statements(response).some(sql => /Requestagent|agent_request_finance/i.test(sql)), false);
            }
        } finally {
            await context.close();
        }
    }
}

async function checkLayouts(browser, origin, before) {
    for (const [width, dir, theme] of [[320, 'rtl', 'dark'], [425, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
        const {page, context, external, errors} = await openPage(browser, origin, width, dir, theme);
        try {
            await login(page);
            const response = await page.goto(route + '?status=all');
            assert.equal(response.status(), 200);
            const section = page.getByRole('region', {name: 'خلاصهٔ بررسی درخواست‌ها'});
            const nav = section.getByRole('navigation', {name: 'میان‌بر وضعیت درخواست'});
            const state = section.locator('.ar-overview__counts').nth(0);
            const tier = section.locator('.ar-overview__counts').nth(1);
            const total = section.locator('.ar-overview__totals');
            const dates = section.locator('.ar-overview__dates');
            const all = nav.getByRole('link', {name: 'همهٔ وضعیت‌ها'});
            const waiting = nav.getByRole('link', {name: 'در انتظار بررسی'});
            const accepted = nav.getByRole('link', {name: 'پذیرفته‌شده'});

            assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [dir, theme]);
            assert.deepEqual(await counts(total), ['۱۳', '۱۲']);
            assert.deepEqual(await counts(state), ['۴', '۴', '۳', '۱']);
            assert.deepEqual(await counts(tier), ['۵', '۵', '۲']);
            assert.deepEqual(await dates.locator('time').getAttribute('datetime'), new Date(1750000050 * 1000).toISOString().replace('.000Z', 'Z'));
            assert.equal(await dates.locator('dd').last().textContent(), '۲');
            assert.equal(await page.locator('.aw-agent-card .ar-request-age').count(), 2);
            assert.equal(await page.locator('.aw-agent-card').count(), 12);
            assert.equal(await all.getAttribute('aria-current'), 'page');
            assert.equal(await section.evaluate(el => el.scrollWidth <= el.clientWidth && document.documentElement.scrollWidth <= innerWidth), true);
            assert.doesNotMatch(await section.innerHTML(), /7001|@group_recorded|fixture-record-token|legacy_amount/);
            const sql = statements(response);
            assert.equal(sql.filter(query => /Requestagent|agent_request_finance/i.test(query)).length, 3);
            assert.ok(sql.every(query => /^SELECT\b/i.test(query.trim())));
            if (before) assert.deepEqual(sql, before.sql, 'Existing SQL trace remains identical');
            const forms = await formContracts(page);
            if (before) assert.deepEqual(forms, before.forms, 'Decision form markup remains byte-identical apart from session CSRF');
            assert.match(await page.getByRole('article').filter({hasText: '@group_recorded'}).innerText(), /۰ تومان/);
            assert.match(await page.getByRole('article').filter({hasText: '@group_legacy'}).innerText(), /ثبت تاریخی ندارد/);
            await capture(page, `after-${width}-${dir}-${theme}`, section);

            const page2 = page.getByRole('link', {name: 'بعدی', exact: true});
            await Promise.all([page.waitForNavigation(), page2.press('Enter')]);
            assert.deepEqual(await counts(total), ['۱۳', '۱']);
            assert.deepEqual(await counts(state), ['۰', '۰', '۱', '۰']);
            assert.deepEqual(await counts(tier), ['۱', '۰', '۰']);
            assert.equal(await dates.locator('time').count(), 0);
            assert.equal(await waiting.getAttribute('href'), 'agent_requests.php?status=waiting');
            await all.focus();
            await page.keyboard.press('Tab');
            assert.ok(await waiting.evaluate(el => {
                const style = getComputedStyle(el);
                return el === document.activeElement && el.matches(':focus-visible') && style.outlineStyle === 'solid'
                    && parseFloat(style.outlineWidth) >= 2 && el.getBoundingClientRect().height >= 44;
            }));
            await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
            assert.deepEqual(await counts(total), ['۴', '۴']);
            assert.equal(await waiting.getAttribute('aria-current'), 'page');
            assert.equal(new URL(page.url()).searchParams.has('p'), false);

            await page.goto(route + '?status=all&p=3&q=%40group_');
            assert.deepEqual(await counts(total), ['۵', '۵']);
            assert.equal(await accepted.getAttribute('href'), 'agent_requests.php?status=accept&q=group_');
            await Promise.all([page.waitForNavigation(), accepted.press('Enter')]);
            assert.deepEqual(await counts(total), ['۱', '۱']);
            assert.deepEqual(await counts(state), ['۰', '۱', '۰', '۰']);
            assert.equal(await accepted.getAttribute('aria-current'), 'page');
            assert.equal(await page.locator('.aw-agent-card form[method="post"]').count(), 0);
            if (width === 320) {
                await page.goto(route + '?status=all&q%5B%5D=ignored');
                assert.equal(await waiting.getAttribute('href'), 'agent_requests.php?status=waiting');
                await page.goto(route + '?status=waiting&q=' + encodeURIComponent('۷۰۰۱'));
                assert.deepEqual(await counts(total), ['۱', '۱']);
                assert.equal(new URL(await accepted.getAttribute('href'), origin).searchParams.get('q'), '۷۰۰۱');
                await page.goto(route + '?status=all&q=absent');
                assert.deepEqual(await counts(total), ['۰', '۰']);
                assert.match(await page.locator('main').innerText(), /درخواستی با این فیلترها پیدا نشد/);
                await capture(page, 'empty-320-rtl-dark', section);
                const failed = await page.goto(route + '?status=all&fixture_error=listing');
                assert.equal(failed.status(), 503);
                assert.equal(await section.count(), 0);
                assert.match(await page.getByRole('alert').last().innerText(), /دریافت درخواست‌ها ممکن نشد/);
            }
            assert.deepEqual(external, []);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    }
}

(async () => {
    const origin = fixtureOrigin(process.env.PLAT018_URL);
    const beforeOrigin = process.env.PLAT018_BEFORE_URL ? fixtureOrigin(process.env.PLAT018_BEFORE_URL) : null;
    const browser = await chromium.launch(process.env.CHROMIUM_BIN ? {executablePath: process.env.CHROMIUM_BIN} : {});
    try {
        const before = beforeOrigin ? await baselineContract(browser, beforeOrigin) : null;
        await permissions(browser, origin);
        await checkLayouts(browser, origin, before);
        console.log('PLAT-018 passed four real-page layouts, filters, pagination, role and CSRF gates, exact decision forms and SQL trace.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
