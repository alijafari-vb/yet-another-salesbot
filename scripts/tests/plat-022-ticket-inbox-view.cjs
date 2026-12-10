'use strict';

const assert = require('node:assert/strict');
const {mkdir} = require('node:fs/promises');
const {join} = require('node:path');
const {chromium} = require('playwright');

const route = '/panel/tickets.php';
const search = 'بازدید & + آلفا';
const scoped = route + '?status=all&p=2&dpreset=1w&q=' + encodeURIComponent(search);
const cases = [
    {url: route, total: '۶', ids: [9, 8, 7, 6, 5], counts: ['۵', '۰', '۰', '۰']},
    {url: route + '?status=all', total: '۱۰', ids: [2, 10, 9, 8, 7], counts: ['۳', '۲', '۰', '۰']},
    {url: scoped, total: '۹', ids: [5, 4, 3, 1], counts: ['۲', '۰', '۱', '۱']},
    {url: route + '?status=open', total: '۱', ids: [4], counts: ['۰', '۰', '۱', '۰']},
    {url: route + '?status=answered', total: '۲', ids: [2, 10], counts: ['۰', '۲', '۰', '۰']},
    {url: route + '?status=close', total: '۱', ids: [3], counts: ['۰', '۰', '۰', '۱']},
    {url: route + '?status=legacy', total: '۱۰', ids: [2, 10, 9, 8, 7], counts: ['۳', '۲', '۰', '۰']},
    {url: route + '?status=all&q=absent', total: '۰', ids: [], counts: ['۰', '۰', '۰', '۰']},
];
const screenshotDir = process.env.PLAT022_SCREENSHOTS;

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
    const header = response.headers()['x-plat022-statements'];
    assert.ok(header, 'Synthetic SQL trace missing');
    return JSON.parse(Buffer.from(header, 'base64').toString('utf8'));
}

function normalizeCsrf(source) {
    return source.replace(/(name="_csrf" value=")[a-f0-9]{64}(")/g, '$1SYNTHETIC-CSRF$2');
}

async function visit(page, path) {
    const requests = [];
    const record = request => {
        const url = new URL(request.url());
        requests.push([request.method(), request.resourceType(), url.pathname + url.search].join(' '));
    };
    page.on('request', record);
    try {
        const response = await page.goto(path);
        assert.equal(response.status(), 200);
        await page.waitForFunction(() => window.__fxAdModalState === 'none');
        await page.waitForLoadState('networkidle');
        const source = normalizeCsrf(await response.text());
        const forms = [...source.matchAll(/<form\b[^>]*\bmethod="POST"[^>]*>[\s\S]*?<\/form>/gi)].map(match => match[0]);
        assert.ok(forms.length > 0);
        // The shared header can request the same logo twice, depending on image timing.
        const logo = 'GET image /panel/logo/faoxima.jpg';
        const inventory = requests.filter((request, index) => request !== logo || requests.indexOf(logo) === index);
        return {source, forms, sql: statements(response), requests: inventory.sort()};
    } finally {
        page.off('request', record);
    }
}

function inbox(page) {
    return page.getByRole('region', {name: 'وضعیت تیکت‌های این صفحه'});
}

async function listing(page, entry, updated) {
    const {source, forms, sql, requests} = await visit(page, entry.url);
    const table = source.match(/<table id="ticketsTable"[\s\S]*?<\/table>/)?.[0];
    assert.ok(table);
    assert.deepEqual(await page.locator('#ticketsTable tbody .invoice-reference').allTextContents(),
        entry.ids.map(id => 'a000000' + id.toString(16)));
    if (updated) {
        const section = inbox(page);
        assert.equal(await section.locator('.tk-inbox-overview__totals dd').first().textContent(), `${entry.total} تیکت`);
        assert.deepEqual(await section.locator('.tk-inbox-overview__counts dd').allTextContents(), entry.counts);
        assert.doesNotMatch(await section.innerHTML(), /a000000\d|910\d|متن مصنوعی/);
    }
    assert.equal(sql.filter(query => !/^SELECT\b/i.test(query.trim())).length, 1, 'Only the existing inbox-seen update is present');
    assert.match(sql.find(query => /^UPDATE/i.test(query)), /^UPDATE admin SET last_ticket_seen/);
    return {table, forms, sql, requests};
}

async function detail(page, origin) {
    const link = page.locator('#ticketsTable tbody a').filter({hasText: 'مشاهده'}).first();
    const target = new URL(await link.getAttribute('href'), origin + route);
    assert.deepEqual(Object.fromEntries(target.searchParams), {t: 'a0000005', p: '2', status: 'all', dpreset: '1w', q: search});
    const {source, forms, sql, requests} = await visit(page, target.pathname + target.search);
    assert.equal(await inbox(page).count(), 0);
    assert.ok(forms.some(form => form.includes('value="reply"') && form.includes('name="media[]"')));
    const back = page.getByRole('link', {name: 'بازگشت به لیست'});
    const backUrl = new URL(await back.getAttribute('href'), origin + route);
    assert.deepEqual(Object.fromEntries(backUrl.searchParams), {q: search, status: 'all', p: '2', dpreset: '1w'});
    assert.match(source, /گفت‌وگوی تیکت/);
    await Promise.all([page.waitForNavigation(), back.press('Enter')]);
    assert.equal(new URL(page.url()).searchParams.get('p'), '2');
    return {forms, sql, requests};
}

async function parity(browser, origin, baseOrigin) {
    for (const role of ['administrator', 'support', 'seller']) {
        const fresh = await openPage(browser, origin, 1280, 'rtl', 'light');
        const base = await openPage(browser, baseOrigin, 1280, 'rtl', 'light');
        try {
            await login(fresh.page, role);
            await login(base.page, role);
            for (const entry of role === 'administrator' ? cases : [cases[2]]) {
                const before = await listing(base.page, entry, false);
                const after = await listing(fresh.page, entry, true);
                assert.deepEqual(after, before, `Existing table, forms, SQL and request parity for ${role}, ${entry.url}`);
                assert.equal(await fresh.page.locator('#tk-select-all').count(), role === 'administrator' ? 1 : 0);
                if (entry.url === scoped && role !== 'seller') {
                    if (role === 'administrator') {
                        await capture(base.page, 'before-1280-rtl-light');
                        await capture(fresh.page, 'after-1280-rtl-light');
                    }
                    assert.deepEqual(await detail(fresh.page, origin), await detail(base.page, baseOrigin));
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
    const anonymous = await openPage(browser, origin, 320, 'rtl', 'dark');
    try {
        const response = await anonymous.page.request.get(scoped, {maxRedirects: 0});
        assert.equal(response.status(), 303);
        assert.match(response.headers().location, /^login\.php/);
        assert.doesNotMatch(await response.text(), /tk-inbox-overview|a000000/);
    } finally {
        await anonymous.context.close();
    }
}

async function layouts(browser, origin) {
    for (const [width, dir, theme] of [[320, 'rtl', 'dark'], [425, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
        const {page, context, external, errors} = await openPage(browser, origin, width, dir, theme);
        try {
            await login(page, 'support');
            await page.goto(scoped);
            const overview = inbox(page);
            const nav = overview.getByRole('navigation', {name: 'نمای وضعیت تیکت‌ها'});
            const all = nav.getByRole('link', {name: 'همهٔ تیکت‌ها'});
            const unanswered = nav.getByRole('link', {name: 'پاسخ‌نداده'});
            assert.equal(await all.getAttribute('aria-current'), 'page');
            assert.match(await overview.innerText(), /نمای پیش‌فرض صندوق، تیکت‌های پاسخ‌نداده است/);
            assert.equal(await overview.locator('.tk-inbox-overview__totals dd').last().textContent(), '۱ هفته اخیر');
            assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [dir, theme]);
            assert.equal(await overview.evaluate(el => el.scrollWidth <= el.clientWidth && document.documentElement.scrollWidth <= innerWidth), true);
            await capture(page, `inbox-${width}-${dir}-${theme}`, overview);
            await all.focus();
            await page.keyboard.press('Tab');
            assert.ok(await unanswered.evaluate(el => {
                const style = getComputedStyle(el);
                return el === document.activeElement && el.matches(':focus-visible') && style.outlineStyle === 'solid'
                    && parseFloat(style.outlineWidth) >= 2 && el.getBoundingClientRect().height >= 44;
            }));
            await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
            assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams), {dpreset: '1w', q: search, status: 'unanswered'});
            assert.equal(await unanswered.getAttribute('aria-current'), 'page');
            assert.deepEqual(await overview.locator('.tk-inbox-overview__counts dd').allTextContents(), ['۵', '۰', '۰', '۰']);
            assert.equal(await overview.locator('.tk-inbox-overview__totals dd').first().textContent(), '۶ تیکت');
            await Promise.all([page.waitForNavigation(), all.press('Enter')]);
            assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams), {dpreset: '1w', q: search, status: 'all'});
            assert.equal(await overview.locator('.tk-inbox-overview__totals dd').first().textContent(), '۹ تیکت');
            await Promise.all([page.waitForNavigation(), nav.getByRole('link', {name: 'پاک‌کردن همهٔ فیلترها'}).press('Enter')]);
            assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams), {status: 'all'});
            assert.equal(await overview.locator('.tk-inbox-overview__totals dd').first().textContent(), '۱۰ تیکت');
            if (width === 320) {
                await page.goto(cases.at(-1).url);
                assert.deepEqual(await overview.locator('.tk-inbox-overview__counts dd').allTextContents(), ['۰', '۰', '۰', '۰']);
                await capture(page, 'empty-320-rtl-dark', overview);
            }
            assert.deepEqual(external, []);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    }
}

(async () => {
    const origin = fixtureOrigin(process.env.PLAT022_URL);
    const base = fixtureOrigin(process.env.PLAT022_BEFORE_URL);
    const browser = await chromium.launch(process.env.CHROMIUM_BIN ? {executablePath: process.env.CHROMIUM_BIN} : {});
    try {
        await parity(browser, origin, base);
        await layouts(browser, origin);
        console.log('PLAT-022 passed eight inbox scenarios, detail/return and form/SQL/request parity, role checks and four keyboard layouts.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
