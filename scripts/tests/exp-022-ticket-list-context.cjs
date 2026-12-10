const assert = require('node:assert/strict');
const { mkdir } = require('node:fs/promises');
const { join } = require('node:path');

const startLinks = ['fixture-first', 'fixture-second%2Breturn', 'fixture-customer-response', 'fixture-explicit-close']
    .map(tracking => '#/tickets/' + tracking);
const filter = page => page.getByRole('group', { name: 'فیلتر وضعیت تیکت' });
const choice = (page, name) => filter(page).getByRole('button', { name, exact: true });
const all = page => choice(page, 'همهٔ وضعیت‌ها');
const visibleRows = page => page.locator('#tk-list .tk-ticket-row:visible');
const links = page => visibleRows(page).evaluateAll(rows => rows.map(row => row.getAttribute('href')));
const feedback = page => page.locator('#tk-list-status');
const next = page => page.getByRole('navigation', { name: 'صفحه‌بندی تیکت‌ها' }).getByRole('button', { name: 'بعدی' });
const prev = page => page.getByRole('navigation', { name: 'صفحه‌بندی تیکت‌ها' }).getByRole('button', { name: 'قبلی' });
const focused = locator => locator.evaluate(el => el === document.activeElement);
const storage = page => page.evaluate(() => [Object.entries(sessionStorage), Object.entries(localStorage)]);
const reads = (calls, start) => calls.slice(start).filter(call => call.action === 'tickets')
    .map(({ method, data }) => ({ method, ...data }));
const read = page => ({ method: 'GET', actions: 'tickets', page: String(page), limit: '4' });

async function fixture(browser, origin, width = 390, direction = 'rtl', theme = 'dark') {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    page.setDefaultTimeout(7500);
    const external = [];
    const errors = [];
    const requests = [];
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin === origin) return route.continue();
        external.push(url.href);
        return route.abort();
    });
    page.on('request', request => requests.push(new URL(request.url()).pathname));
    page.on('pageerror', error => errors.push(error.message));
    await page.addInitScript(dir => {
        document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = dir; });
    }, direction);
    return {
        page, external, errors, requests,
        async open(mode = 'standard', route = '/tickets') {
            await page.goto(`${origin}/?experience-package=ticket-context&ticket-context=${mode}#${route}`);
            await page.evaluate(async (mode) => {
                const theme = await import('/v1.3.5/theme.js?v=0.0.52');
                theme.applyMode(mode);
            }, theme);
        },
    };
}

async function capture(page, name) {
    const folder = process.env.EXP022_TICKETS_SCREENSHOTS;
    if (!folder) return;
    await mkdir(folder, { recursive: true });
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({ path: join(folder, name + '.png'), animations: 'disabled', fullPage: true });
}

async function layout(browser, origin, calls, width, direction, theme, baseline) {
    const { page, open, requests, errors, external } = await fixture(browser, origin, width, direction, theme);
    try {
        const start = calls.length;
        await open();
        await visibleRows(page).nth(3).waitFor();
        assert.deepEqual(await links(page), startLinks);
        assert.deepEqual(reads(calls, start), [read(1)]);
        assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [direction, theme]);
        if (!baseline) await all(page).waitFor();
        await page.evaluate(() => document.fonts.ready);
        if (width === 390) {
            const modules = requests.filter(path => path.endsWith('/ticket-list-context.js')).length;
            assert.equal(modules, baseline ? 0 : 1);
            console.log(`EXP-022 ${baseline ? 'baseline' : 'candidate'} cold list: ${requests.length} total requests, 1 API read, ${modules} context modules.`);
        }
        if (baseline) {
            await capture(page, 'exp022-before-390-rtl-dark');
            return;
        }
        assert.match(await page.locator('#tk-filter-scope').innerText(), /فقط.*این صفحه/);
        assert.equal(await feedback(page).innerText(), '4 از 4 تیکت در این صفحه');
        assert.equal(await feedback(page).getAttribute('role'), 'status');
        assert.equal(await page.locator('#tk-list').getAttribute('aria-busy'), 'false');
        assert.equal(await page.getByText('موضوع یکسان', { exact: true }).count(), 2);
        assert.equal(await visibleRows(page).last().locator('strong').count(), 0);
        assert.match(await visibleRows(page).last().innerText(), /<strong>گفتگوی بسته<\/strong>/);
        const initialStorage = await storage(page);
        const requestStart = requests.length;
        const waiting = choice(page, 'در انتظار پاسخ');
        await all(page).press('Tab');
        assert.ok(await focused(waiting));
        await page.keyboard.press('Space');
        assert.equal(await waiting.getAttribute('aria-pressed'), 'true');
        assert.ok(await focused(waiting));
        assert.deepEqual(await links(page), [startLinks[0], startLinks[2]]);
        assert.equal(await feedback(page).innerText(), '2 از 4 تیکت در این صفحه');
        assert.ok(await page.locator('#tk-page-filter').evaluate(el => el.scrollWidth <= el.clientWidth + 1
            && document.documentElement.scrollWidth <= innerWidth));
        if (width === 390 || width === 1024) await capture(page, `exp022-after-${width}-${direction}-${theme}`);

        await choice(page, 'پاسخ داده شد').press('Enter');
        assert.deepEqual(await links(page), [startLinks[1]]);
        await choice(page, 'باز').press('Enter');
        assert.deepEqual(await links(page), []);
        assert.equal(await feedback(page).innerText(), '0 از 4 تیکت در این صفحه');
        assert.ok(await page.getByRole('heading', { name: 'تیکتی با این وضعیت در این صفحه نیست' }).isVisible());
        assert.ok(await next(page).isVisible());
        await page.getByRole('button', { name: 'پاک کردن فیلتر' }).press('Enter');
        assert.ok(await focused(all(page)));
        assert.equal(await all(page).getAttribute('aria-pressed'), 'true');
        assert.deepEqual(await links(page), startLinks);
        assert.deepEqual(requests.slice(requestStart), []);
        assert.deepEqual(await storage(page), initialStorage);
        assert.deepEqual(reads(calls, start), [read(1)]);

        await waiting.press('Enter');
        await next(page).press('Enter');
        await page.getByText('تیکت صفحهٔ دوم', { exact: true }).waitFor();
        assert.equal(await all(page).getAttribute('aria-pressed'), 'true');
        assert.equal(await feedback(page).innerText(), '2 از 2 تیکت در این صفحه');
        assert.equal(await page.locator('#tk-pager-info').innerText(), 'صفحهٔ 2 از 2');
        assert.equal(await next(page).getAttribute('aria-disabled'), 'true');
        assert.ok(await focused(next(page)));
        await choice(page, 'باز').press('Enter');
        assert.deepEqual(await links(page), ['#/tickets/fixture-open']);
        await choice(page, 'بسته').press('Enter');
        assert.deepEqual(await links(page), ['#/tickets/fixture-not-open']);
        await prev(page).press('Enter');
        await visibleRows(page).nth(3).waitFor();
        assert.deepEqual(await links(page), startLinks);
        assert.deepEqual(reads(calls, start), [read(1), read(2), read(1)]);

        if (width === 390) {
            const detail = calls.length;
            await choice(page, 'پاسخ داده شد').press('Enter');
            await visibleRows(page).first().press('Enter');
            await page.locator('.tk-thread-heading').getByText('#fixture-second+return').waitFor();
            assert.ok(calls.slice(detail).some(call => call.action === 'ticket_thread' && call.method === 'GET'
                && call.data.t === 'fixture-second+return'));
            assert.equal(await filter(page).count(), 0);
        }
        assert.deepEqual([errors, external], [[], []]);
    } finally {
        await page.close();
    }
}

async function recover(browser, origin, calls) {
    const { page, open, requests, errors, external } = await fixture(browser, origin);
    let release;
    try {
        const start = calls.length;
        await open('retry');
        await all(page).waitFor();
        await next(page).press('Enter');
        await page.getByRole('heading', { name: 'خطا در دریافت تیکت‌ها' }).waitFor();
        assert.equal(await feedback(page).innerText(), 'دریافت تیکت‌ها انجام نشد');
        assert.equal(await filter(page).isVisible(), false);
        assert.equal(await visibleRows(page).count(), 0);
        assert.equal(await page.locator('#tk-list').getAttribute('aria-busy'), 'false');
        assert.doesNotMatch(await page.locator('#view').innerText(), /synthetic-private-upstream-detail/);
        await page.getByRole('button', { name: 'تلاش مجدد' }).press('Enter');
        await visibleRows(page).nth(1).waitFor();
        assert.ok(await focused(page.getByRole('heading', { name: 'گفتگوهای تو' })));
        assert.deepEqual(reads(calls, start), [read(1), read(2), read(2)]);

        await open('empty');
        await page.getByRole('heading', { name: 'تیکتی ندارید' }).waitFor();
        assert.equal(await feedback(page).innerText(), '0 از 0 تیکت در این صفحه');
        assert.equal(await filter(page).isVisible(), false);
        assert.equal(await prev(page).isVisible(), false);

        const shrinkStart = calls.length;
        await open('shrink');
        await all(page).waitFor();
        await next(page).press('Enter');
        await page.getByRole('heading', { name: 'این صفحه تیکتی ندارد' }).waitFor();
        assert.equal(await page.locator('#tk-pager-info').innerText(), 'صفحهٔ 2');
        assert.equal(await next(page).getAttribute('aria-disabled'), 'true');
        await prev(page).press('Enter');
        await visibleRows(page).nth(3).waitFor();
        assert.equal(await prev(page).isVisible(), false);
        assert.ok(await focused(page.getByRole('heading', { name: 'گفتگوهای تو' })));
        assert.deepEqual(reads(calls, shrinkStart), [read(1), read(2), read(1)]);

        const navStart = calls.length;
        await open();
        await all(page).waitFor();
        const secondPage = url => url.searchParams.get('actions') === 'tickets' && url.searchParams.get('page') === '2';
        const pause = new Promise(resolve => { release = resolve; });
        await page.route(secondPage, async route => {
            await pause;
            await route.fallback();
        }, { times: 1 });
        const old = await page.locator('#tk-list').elementHandle();
        const request = page.waitForRequest(req => secondPage(new URL(req.url())));
        await next(page).press('Enter');
        await request;
        assert.equal(await feedback(page).innerText(), 'در حال دریافت تیکت‌ها…');
        assert.equal(await page.locator('#tk-list').getAttribute('aria-busy'), 'true');
        assert.equal(await filter(page).isVisible(), false);
        assert.equal(await visibleRows(page).count(), 0);
        await page.locator('#tk-prev').evaluate(button => { button.click(); button.click(); });
        await page.getByRole('link', { name: 'تیکت جدید' }).press('Enter');
        await page.locator('#tk-subj').waitFor();
        const response = page.waitForResponse(item => secondPage(new URL(item.url())));
        await page.evaluate(() => { location.hash = '#/tickets'; });
        await visibleRows(page).nth(3).waitFor();
        release();
        await (await response).finished();
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        assert.deepEqual(await old.evaluate(el => [el.isConnected, el.querySelectorAll('.tk-ticket-row').length]), [false, 0]);
        assert.deepEqual(await links(page), startLinks);
        const completedPages = reads(calls, navStart).map(call => call.page).sort();
        assert.deepEqual(completedPages, ['1', '1', '2']);

        const createStart = requests.length;
        await open('cold-create', '/tickets/new');
        await page.locator('#tk-subj').waitFor();
        assert.equal(requests.slice(createStart).some(path => path.endsWith('/ticket-list-context.js')), false);

        const fallbackStart = calls.length;
        await page.route('**/ticket-list-context.js?*', route => route.fulfill({ status: 404 }));
        const missing = page.waitForResponse(item => new URL(item.url()).pathname.endsWith('/ticket-list-context.js'));
        await open('module-fallback');
        assert.equal((await missing).status(), 404);
        await visibleRows(page).nth(3).waitFor();
        assert.deepEqual(await links(page), startLinks);
        assert.equal(await filter(page).isVisible(), false);
        assert.deepEqual(reads(calls, fallbackStart), [read(1)]);
        assert.deepEqual([errors, external], [[], []]);
    } finally {
        release?.();
        await page.close();
    }
}

async function measure(browser, origin, calls) {
    const { page, open, requests } = await fixture(browser, origin, 1024, 'ltr', 'light');
    try {
        await open();
        await all(page).waitFor();
        const requestStart = requests.length;
        const apiStart = calls.length;
        const samples = await page.evaluate(() => {
            const list = document.querySelector('#tk-list');
            const all = document.querySelector('#tk-page-filter [data-status=""]');
            const waiting = document.querySelector('#tk-page-filter [data-status="waiting"]');
            return Array.from({ length: 20 }, () => {
                const start = performance.now();
                waiting.click();
                list.getBoundingClientRect();
                all.click();
                list.getBoundingClientRect();
                return performance.now() - start;
            }).sort((a, b) => a - b);
        });
        assert.equal(await visibleRows(page).count(), 4);
        assert.deepEqual(requests.slice(requestStart), []);
        assert.deepEqual(reads(calls, apiStart), []);
        console.log(`EXP-022 4 rows, 20 filter-and-reset samples with forced layout: median ${((samples[9] + samples[10]) / 2).toFixed(2)} ms.`);
    } finally {
        await page.close();
    }
}

async function testTicketListContext(browser, origin, calls, baseline = false) {
    await layout(browser, origin, calls, 390, 'rtl', 'dark', baseline);
    if (baseline) return;
    for (const [width, direction, theme] of [[320, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
        await layout(browser, origin, calls, width, direction, theme, false);
    }
    await recover(browser, origin, calls);
    await measure(browser, origin, calls);
    console.log('EXP-022 passed four layouts, current-page filters, same-subject identity, pagination, empty/error/retry and rapid navigation.');
}

module.exports = { testTicketListContext };
