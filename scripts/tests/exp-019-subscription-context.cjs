const assert = require('node:assert/strict');
const { mkdir } = require('node:fs/promises');
const { join } = require('node:path');

const initialParams = { actions: 'invoices', page: '1', limit: '10', sort: 'recent', direction: 'desc', status_filter: 'all' };
const field = page => page.getByRole('searchbox', { name: 'جستجوی اشتراک' });
const rows = page => page.locator('#services-list .service-preview');
const context = page => page.locator('#services-list-context');
const reset = page => context(page).getByRole('button', { name: /بازنشانی فیلترها|بازگشت به اشتراک‌های من/ });
const scope = page => page.getByRole('checkbox', { name: 'جستجو در همهٔ اشتراک‌ها' });
const focused = locator => locator.evaluate(el => el === document.activeElement);
const storage = page => page.evaluate(() => [Object.entries(sessionStorage), Object.entries(localStorage)]);
const invoiceCalls = (calls, start) => calls.slice(start).filter(call => call.action === 'invoices');

async function fixture(browser, origin, { width = 390, direction = 'rtl', theme = 'dark', admin = false } = {}) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    page.setDefaultTimeout(7500);
    const requests = [];
    const external = [];
    const errors = [];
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
        page, requests, external, errors,
        async open() {
            await page.goto(`${origin}/?experience-package=subscription-context&subscription-context=1${admin ? '&admin=1' : ''}#/services`);
            await page.evaluate(async mode => {
                const theme = await import('/v1.3.5/theme.js?v=0.0.52');
                theme.applyMode(mode);
            }, theme);
            await rows(page).first().waitFor();
            await page.evaluate(() => document.fonts.ready);
        },
    };
}

async function capture(page, name) {
    const folder = process.env.EXP019_CONTEXT_SCREENSHOTS;
    if (!folder) return;
    await mkdir(folder, { recursive: true });
    await page.screenshot({ path: join(folder, name + '.png'), animations: 'disabled', fullPage: true });
}

function assertSearch(call, q, requestedScope, overrides = {}) {
    assert.equal(call.method, 'POST');
    assert.equal(new URLSearchParams(call.search).has('q'), false);
    assert.deepEqual(call.data, { ...initialParams, page: 1, limit: 10, q, scope: requestedScope, ...overrides });
}

async function layout(browser, origin, calls, width, direction, theme, baseline) {
    const { page, open, requests, external, errors } = await fixture(browser, origin, { width, direction, theme });
    try {
        const start = calls.length;
        await open();
        assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [direction, theme]);
        assert.deepEqual(invoiceCalls(calls, start).map(({ method, data }) => ({ method, data })), [{ method: 'GET', data: initialParams }]);
        const status = page.locator('.services-results-head');
        if (!baseline) {
            assert.match(await status.innerText(), /10 اشتراک در این صفحه.*12 اشتراک در فهرست من/s);
            assert.equal(await context(page).isVisible(), false);
        }
        if (width === 390) {
            const modules = requests.filter(path => path.endsWith('/subscription-list-context.js')).length;
            assert.equal(modules, baseline ? 0 : 1);
            console.log(`EXP-019 ${baseline ? 'baseline' : 'candidate'} cold list: ${requests.length} total requests, 1 API read, ${modules} context modules.`);
        }
        assert.equal(await scope(page).isVisible(), false);

        await page.getByRole('button', { name: 'بعدی', exact: true }).press('Enter');
        await rows(page).first().getByText('نام یکسان').waitFor();
        assert.deepEqual(await rows(page).evaluateAll(items => items.map(item => item.getAttribute('href'))),
            ['#/services/fixture-same/fixture-order-first', '#/services/fixture-same/fixture-order-second']);
        assert.equal(invoiceCalls(calls, start).at(-1).data.page, '2');
        if (!baseline) {
            assert.match(await status.innerText(), /2 اشتراک در این صفحه.*12 اشتراک در فهرست من/s);
            assert.equal(await page.locator('#services-pager-info').innerText(), 'صفحهٔ 2 از 2');
            await reset(page).press('Enter');
        }
        await page.getByRole('combobox', { name: 'مرتب‌سازی' }).selectOption('days_remaining');
        await rows(page).first().waitFor();
        await page.getByRole('button', { name: 'مرتب‌سازی صعودی' }).press('Enter');
        await rows(page).first().waitFor();
        const expired = page.getByRole('button', { name: 'منقضی', exact: true });
        await expired.press('Enter');
        await rows(page).first().getByText('expired-fixture').waitFor();
        assert.ok(await focused(expired));
        if (!baseline) {
            await reset(page).waitFor();
            assert.match(await context(page).innerText(), /وضعیت منقضی.*ترتیب روز مانده، صعودی/s);
            assert.match(await status.innerText(), /1 اشتراک در این صفحه.*1 نتیجه در همهٔ صفحه‌ها/s);
            assert.ok(await context(page).evaluate(el => el.scrollWidth <= el.clientWidth + 1
                && document.documentElement.scrollWidth <= innerWidth));
        }
        if (baseline || width === 390 || width === 1024) await capture(page, `exp019-${baseline ? 'before' : 'after'}-${width}-${direction}-${theme}`);
        if (baseline) return;

        const preReset = calls.length;
        await expired.press('Tab');
        await page.keyboard.press('Tab');
        await page.keyboard.press('Tab');
        assert.ok(await focused(reset(page)));
        await page.keyboard.press('Enter');
        assert.ok(await focused(field(page)));
        await rows(page).nth(9).waitFor();
        assert.equal(await context(page).isVisible(), false);
        assert.deepEqual(invoiceCalls(calls, preReset).map(({ method, data }) => ({ method, data })), [{ method: 'GET', data: initialParams }]);
        assert.deepEqual([errors, external], [[], []]);
    } finally {
        await page.close();
    }
}

async function holdNextInvoice(page, match) {
    let release;
    const ready = new Promise(resolve => { release = resolve; });
    const isInvoice = url => url.searchParams.get('actions') === 'invoices';
    const accepts = request => isInvoice(new URL(request.url())) && match(request.postDataJSON());
    await page.route(isInvoice, async route => {
        if (accepts(route.request())) await ready;
        await route.fallback();
    });
    return {
        release,
        request: page.waitForRequest(accepts),
        async complete() {
            const response = page.waitForResponse(item => accepts(item.request()));
            release();
            await (await response).finished();
            await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        },
    };
}

async function checkPending(page) {
    assert.equal(await rows(page).count(), 0);
    assert.equal(await page.locator('#services-count').isVisible(), false);
    assert.equal(await page.locator('#services-pager').isVisible(), false);
    assert.equal(await page.locator('#subscriptions-cached').isVisible(), false);
}

async function recovery(browser, origin, calls) {
    const { page, open, errors, external } = await fixture(browser, origin, { admin: true });
    const releases = [];
    try {
        await open();
        await page.clock.install();
        const input = field(page);
        const startStorage = await storage(page);
        const prefix = 'https://fixture.example/private/';
        let start = calls.length;
        await input.fill(prefix + 'cancelled');
        await checkPending(page);
        assert.equal(await page.locator('#services-results-label').innerText(), 'در انتظار جستجو…');
        await reset(page).press('Enter');
        assert.ok(await focused(input));
        await rows(page).nth(9).waitFor();
        await page.clock.fastForward(500);
        assert.deepEqual(invoiceCalls(calls, start), []);

        const old = await holdNextInvoice(page, data => data?.q === prefix + 'stale-mine' && data.scope === 'mine');
        releases.push(old.release);
        await input.fill(prefix + 'stale-mine');
        await input.press('Enter');
        await old.request;
        await checkPending(page);
        assert.equal(await page.locator('#services-results-label').innerText(), 'در حال دریافت اشتراک‌ها…');
        await input.fill(prefix + 'also-cancelled');
        await reset(page).press('Enter');
        await rows(page).nth(9).waitFor();
        await old.complete();
        await page.clock.fastForward(500);
        const completed = invoiceCalls(calls, start);
        assert.equal(completed.length, 2);
        assert.deepEqual(completed.find(call => call.method === 'GET').data, initialParams);
        assertSearch(completed.find(call => call.method === 'POST'), prefix + 'stale-mine', 'mine');
        assert.equal(await rows(page).count(), 10);

        const nameSort = { sort: 'username', direction: 'asc' };
        await page.getByRole('combobox', { name: 'مرتب‌سازی' }).selectOption(nameSort.sort);
        await rows(page).nth(9).waitFor();
        start = calls.length;
        await scope(page).check();
        await page.getByText('عبارت جستجو را وارد کنید.').waitFor();
        await checkPending(page);
        assert.deepEqual(invoiceCalls(calls, start), []);
        await input.fill(prefix + 'same-when-scope-changes');
        const oldScope = await holdNextInvoice(page, data => data?.q === prefix + 'same-when-scope-changes' && data.scope === 'all');
        releases.push(oldScope.release);
        await input.press('Enter');
        await oldScope.request;
        await scope(page).uncheck();
        await rows(page).first().waitFor();
        await oldScope.complete();
        assert.equal(await rows(page).count(), 1);
        assert.equal(await rows(page).first().evaluate(el => el.tagName), 'A');
        assert.equal(invoiceCalls(calls, start).length, 2);
        assertSearch(invoiceCalls(calls, start).find(call => call.data.scope === 'all'), prefix + 'same-when-scope-changes', 'all', nameSort);
        assertSearch(invoiceCalls(calls, start).find(call => call.data.scope === 'mine'), prefix + 'same-when-scope-changes', 'mine', nameSort);
        assert.doesNotMatch(await page.locator('#view').innerText(), /fixture\.example/);

        start = calls.length;
        await input.fill(prefix + 'pending-when-scope-changes');
        await scope(page).check();
        await page.locator('#services-list article.service-preview').nth(1).waitFor();
        await page.clock.fastForward(500);
        assert.equal(invoiceCalls(calls, start).length, 1);
        assertSearch(invoiceCalls(calls, start)[0], prefix + 'pending-when-scope-changes', 'all', nameSort);
        assert.match(await context(page).innerText(), /همهٔ اشتراک‌ها، فقط مشاهده/);
        assert.equal(await page.locator('#services-list a, #services-list .subscription-metrics').count(), 0);
        assert.equal(await page.getByText('فقط در پنل ربکا').count(), 1);
        assert.equal(await page.locator('#subscriptions-sort').isVisible(), false);
        await reset(page).press('Enter');
        await rows(page).nth(9).waitFor();
        assert.equal(await scope(page).isChecked(), false);
        assert.equal(invoiceCalls(calls, start).length, 2);
        assert.deepEqual(invoiceCalls(calls, start)[1].data, initialParams);

        start = calls.length;
        await input.fill(prefix + 'retry-fixture');
        await input.press('Enter');
        const failure = page.getByRole('heading', { name: 'خطا در دریافت لیست' });
        await failure.waitFor();
        await checkPending(page);
        assert.doesNotMatch(await page.locator('#view').innerText(), /fixture\.example/);
        await page.getByRole('button', { name: 'تلاش مجدد' }).press('Enter');
        await rows(page).first().waitFor();
        assert.ok(await focused(input));
        assert.equal(invoiceCalls(calls, start).length, 2);
        for (const call of invoiceCalls(calls, start)) assertSearch(call, prefix + 'retry-fixture', 'mine');

        start = calls.length;
        await input.fill('fixture-no-match');
        await page.clock.fastForward(450);
        await page.getByRole('heading', { name: 'نتیجه‌ای پیدا نشد' }).waitFor();
        assert.equal(await rows(page).count(), 0);
        assert.equal(await page.locator('#services-count').innerText(), '0 نتیجه در همهٔ صفحه‌ها');
        assert.equal(await page.locator('#services-pager').isVisible(), false);
        assert.equal(invoiceCalls(calls, start).length, 1);
        assertSearch(invoiceCalls(calls, start)[0], 'fixture-no-match', 'mine');
        await input.press('Escape');
        await rows(page).nth(9).waitFor();
        assert.equal(await input.inputValue(), '');
        assert.deepEqual(await storage(page), startStorage);
        assert.deepEqual([errors, external], [[], []]);
    } finally {
        for (const release of releases) release();
        await page.close();
    }
}

async function measure(browser, origin, calls) {
    const { page, open, requests } = await fixture(browser, origin, { width: 1024, direction: 'ltr', theme: 'light' });
    try {
        await open();
        const start = requests.length;
        const api = calls.length;
        const samples = await page.evaluate(() => {
            const input = document.querySelector('#services-search');
            const list = document.querySelector('#services-list');
            return Array.from({ length: 10 }, () => {
                const start = performance.now();
                input.value = 'cancelled-fixture';
                input.dispatchEvent(new Event('input'));
                input.value = '';
                input.dispatchEvent(new Event('input'));
                list.getBoundingClientRect();
                return performance.now() - start;
            }).sort((a, b) => a - b);
        });
        await rows(page).nth(9).waitFor();
        assert.deepEqual(requests.slice(start), []);
        assert.deepEqual(invoiceCalls(calls, api), []);
        console.log(`EXP-019 10 visible rows, 10 edit-and-cancel samples with forced layout: median ${((samples[4] + samples[5]) / 2).toFixed(2)} ms.`);
    } finally {
        await page.close();
    }
}

async function testSubscriptionContext(browser, origin, calls, baseline = false) {
    await layout(browser, origin, calls, 390, 'rtl', 'dark', baseline);
    if (baseline) return;
    for (const [width, direction, theme] of [[320, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
        await layout(browser, origin, calls, width, direction, theme, false);
    }
    await recovery(browser, origin, calls);
    await measure(browser, origin, calls);
    console.log('EXP-019 passed four layouts, result counts, exact order links, scoped search, reset, pending/stale reads, cache feedback and safe retry.');
}

module.exports = { testSubscriptionContext };
