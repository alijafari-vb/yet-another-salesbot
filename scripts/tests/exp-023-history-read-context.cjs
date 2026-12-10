const assert = require('node:assert/strict');
const { mkdir } = require('node:fs/promises');
const { join } = require('node:path');

const rows = page => page.locator('#history-host .history-entry');
const panel = page => page.getByRole('group', { name: 'فیلتر تراکنش‌های این صفحه' });
const total = page => page.locator('#history-range-total');
const status = page => page.locator('#history-read-status');
const next = page => page.locator('#history-next');
const prev = page => page.locator('#history-prev');
const title = page => page.getByRole('heading', { name: 'تراکنش‌های تو' });
const focused = locator => locator.evaluate(el => el === document.activeElement);
const storage = page => page.evaluate(() => [Object.entries(sessionStorage), Object.entries(localStorage)]);
const amounts = page => page.locator('.history-entry-amount strong').allTextContents();
const reads = (calls, start) => calls.slice(start).filter(call => call.action === 'transactions')
    .map(({ method, data }) => ({ method, ...data }));
const read = (page, days = 30) => ({ method: 'GET', actions: 'transactions', page: String(page), limit: '10', days: String(days) });

async function fixture(browser, origin, width = 390, direction = 'rtl', theme = 'dark') {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    page.setDefaultTimeout(7500);
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin });
    const external = [];
    const requests = [];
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
        page, requests, errors, external,
        async open(mode = 'standard') {
            await page.goto(`${origin}/?experience-package=history-context&history-context=${mode}#/history`);
            await page.evaluate(async (mode) => {
                const theme = await import('/v1.3.5/theme.js?v=0.0.52');
                theme.applyMode(mode);
            }, theme);
            await rows(page).nth(2).waitFor();
        },
    };
}

async function capture(page, name) {
    const folder = process.env.EXP023_HISTORY_SCREENSHOTS;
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
        await page.evaluate(() => document.fonts.ready);
        await page.waitForLoadState('networkidle');
        assert.deepEqual(reads(calls, start), [read(1)]);
        assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [direction, theme]);
        assert.deepEqual(await amounts(page), ['+۱۲٬۵۰۰', '−۷٬۵۰۰', '−۳٬۲۰۰']);
        if (!baseline) {
            await total(page).waitFor();
            assert.equal(await status(page).innerText(), '۳ تراکنش در این صفحه');
            assert.equal(await total(page).innerText(), '۴ تراکنش در کل بازهٔ انتخابی');
        }
        if (width === 390) {
            const modules = requests.filter(path => path.endsWith('/history-read-context.js')).length;
            assert.equal(modules, baseline ? 0 : 1);
            console.log(`EXP-023 ${baseline ? 'baseline' : 'candidate'} cold history: ${requests.length} total requests, 1 API read, ${modules} context modules.`);
        }
        const requestStart = requests.length;
        const originalStorage = await storage(page);
        const draft = page.locator('#history-custom-days');
        const directionSelect = page.locator('#history-direction');
        const category = page.locator('#history-category');
        await page.locator('#history-custom-toggle').press('Enter');
        await draft.fill('۴۲');
        await rows(page).first().locator('summary').press('Enter');
        await rows(page).first().getByText('237,005 تومان', { exact: true }).waitFor();
        assert.deepEqual(await page.locator('.history-entry-amount small').allTextContents(), ['تومان', 'تومان', 'تومان']);
        await rows(page).first().getByRole('button', { name: 'کپی کد پیگیری' }).press('Enter');
        assert.equal(await page.evaluate(() => navigator.clipboard.readText()), 'fixture-private-reference');
        await directionSelect.selectOption('credit');
        await category.selectOption({ label: 'انتقال موجودی' });
        assert.equal(await rows(page).filter({ visible: true }).count(), 1);
        assert.equal(await panel(page).getByRole('status').innerText(), '۱ تراکنش منطبق در این صفحه.');
        assert.equal(await page.locator('#history-count').innerText(), '۴');
        if (!baseline) assert.equal(await total(page).innerText(), '۴ تراکنش در کل بازهٔ انتخابی');
        if (baseline || width === 390 || width === 1024) await capture(page, `exp023-${baseline ? 'before' : 'after'}-${width}-${direction}-${theme}`);
        assert.ok(await panel(page).evaluate(el => el.scrollWidth <= el.clientWidth + 1
            && document.documentElement.scrollWidth <= innerWidth));
        await panel(page).getByRole('button', { name: 'پاک کردن فیلتر' }).press('Enter');
        assert.ok(await focused(directionSelect));
        assert.equal(await directionSelect.inputValue(), '');
        assert.equal(await category.inputValue(), '');
        assert.equal(await draft.inputValue(), '۴۲');
        assert.equal(await page.locator('#history-custom-toggle').getAttribute('aria-expanded'), 'true');
        assert.equal(await rows(page).first().getAttribute('open'), '');
        assert.deepEqual(requests.slice(requestStart), []);
        assert.deepEqual(await storage(page), originalStorage);
        assert.deepEqual(reads(calls, start), [read(1)]);
        assert.deepEqual([errors, external], [[], []]);
    } finally {
        await page.close();
    }
}

async function hold(page, match) {
    let release;
    const pause = new Promise(resolve => { release = resolve; });
    await page.route(match, async route => {
        await pause;
        await route.fallback();
    }, { times: 1 });
    return {
        release,
        request: page.waitForRequest(req => match(new URL(req.url()))),
        async complete() {
            const response = page.waitForResponse(item => match(new URL(item.url())));
            release();
            await (await response).finished();
            await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        },
    };
}

function requestFor(page, days) {
    return url => url.searchParams.get('actions') === 'transactions'
        && url.searchParams.get('page') === String(page) && url.searchParams.get('days') === String(days);
}

async function recover(browser, origin, calls) {
    const { page, open, errors, external } = await fixture(browser, origin);
    const releases = [];
    try {
        let start = calls.length;
        await open('retry');
        await page.locator('#history-custom-toggle').press('Enter');
        const draft = page.locator('#history-custom-days');
        for (const invalid of ['۰', '۳۶۶']) {
            await draft.fill(invalid);
            await draft.press('Enter');
            assert.equal(await draft.getAttribute('aria-invalid'), 'true');
        }
        assert.deepEqual(reads(calls, start), [read(1)]);
        await draft.fill('۱۷');
        await draft.press('Enter');
        await rows(page).nth(2).waitFor();
        await draft.fill('۴۲');
        const delayed = await hold(page, requestFor(2, 17));
        releases.push(delayed.release);
        await next(page).press('Enter');
        await delayed.request;
        assert.equal(await page.locator('#history-host').getAttribute('aria-busy'), 'true');
        assert.equal(await total(page).isVisible(), false);
        assert.equal(await page.locator('#history-count').textContent(), '');
        assert.equal(await rows(page).count(), 0);
        assert.equal(await panel(page).isVisible(), false);
        assert.equal(await status(page).innerText(), 'در حال دریافت تاریخچه…');
        assert.equal(await next(page).getAttribute('aria-disabled'), 'true');
        assert.ok(await focused(next(page)));
        await next(page).evaluate(button => { button.click(); button.click(); });
        await delayed.complete();
        await page.getByRole('heading', { name: 'تاریخچه دریافت نشد' }).waitFor();
        assert.equal(await total(page).isVisible(), false);
        assert.equal(await rows(page).count(), 0);
        assert.equal(await page.locator('#history-host').getAttribute('aria-busy'), 'false');
        assert.match(await page.locator('#history-range').innerText(), /۱۷ روز/);
        assert.equal(await draft.inputValue(), '۴۲');
        assert.doesNotMatch(await page.locator('#view').innerText(), /synthetic-private-upstream-wallet-error/);
        await capture(page, 'exp023-after-390-rtl-error');
        await page.getByRole('button', { name: 'تلاش دوباره' }).press('Enter');
        await rows(page).getByText('هدیه', { exact: true }).waitFor();
        assert.ok(await focused(title(page)));
        assert.equal(await total(page).innerText(), '۴ تراکنش در کل بازهٔ انتخابی');
        assert.equal(await page.locator('#history-pager-info').innerText(), '۲ از ۲');
        assert.deepEqual(reads(calls, start), [read(1), read(1, 17), read(2, 17), read(2, 17)]);

        start = calls.length;
        await open('shrink');
        await next(page).press('Enter');
        await page.getByRole('heading', { name: 'در این صفحه تراکنشی نیست' }).waitFor();
        assert.equal(await page.locator('#history-pager-info').innerText(), 'صفحهٔ ۲');
        assert.equal(await total(page).innerText(), '۳ تراکنش در کل بازهٔ انتخابی');
        await prev(page).press('Enter');
        await rows(page).nth(2).waitFor();
        assert.equal(await page.locator('#history-pager').isVisible(), false);
        assert.ok(await focused(title(page)));
        assert.deepEqual(reads(calls, start), [read(1), read(2), read(1)]);

        start = calls.length;
        await open('clamp');
        await next(page).press('Enter');
        await page.getByText(/صفحهٔ ۱ نمایش داده شد/).waitFor();
        assert.equal(await rows(page).count(), 3);
        assert.equal(await page.locator('#history-pager').isVisible(), false);
        assert.deepEqual(reads(calls, start), [read(1), read(2)]);

        await page.getByRole('button', { name: '۳ روز' }).press('Enter');
        await total(page).getByText('تعداد کل بازه در دسترس نیست').waitFor();
        assert.equal(await page.locator('#history-count').textContent(), '');
        assert.equal(await page.locator('#history-pager-info').innerText(), '۱ از ۲');
        await page.getByRole('button', { name: '۲۴ ساعت' }).press('Enter');
        await page.getByRole('heading', { name: 'هنوز تراکنشی ثبت نشده' }).waitFor();
        assert.equal(await total(page).innerText(), '۰ تراکنش در کل بازهٔ انتخابی');
        assert.equal(await panel(page).isVisible(), false);

        start = calls.length;
        await open('detach');
        const old = await page.locator('#history-host').elementHandle();
        const pending = await hold(page, requestFor(1, 3));
        releases.push(pending.release);
        await page.getByRole('button', { name: '۳ روز' }).press('Enter');
        await pending.request;
        await page.getByRole('button', { name: '۲۴ ساعت' }).evaluate(button => button.click());
        assert.match(await page.locator('#history-range').innerText(), /۳ روز/);
        assert.equal(await total(page).isVisible(), false);
        await page.getByRole('link', { name: 'بازگشت به حساب' }).press('Enter');
        await page.locator('.account-page').waitFor();
        await page.evaluate(() => { location.hash = '#/history'; });
        await rows(page).nth(2).waitFor();
        await pending.complete();
        assert.deepEqual(await old.evaluate(el => [el.isConnected, el.getAttribute('aria-busy'), el.querySelectorAll('.history-entry').length]),
            [false, 'true', 0]);
        assert.match(await page.locator('#history-range').innerText(), /۳۰ روز/);
        assert.equal(await total(page).innerText(), '۴ تراکنش در کل بازهٔ انتخابی');
        assert.deepEqual(reads(calls, start), [read(1), read(1), read(1, 3)]);
        assert.deepEqual([errors, external], [[], []]);
    } finally {
        for (const release of releases) release();
        await page.close();
    }
}

async function measure(browser, origin, calls) {
    const { page, open, requests } = await fixture(browser, origin, 1024, 'ltr', 'light');
    try {
        await open();
        const requestStart = requests.length;
        const apiStart = calls.length;
        const samples = await page.evaluate(() => {
            const direction = document.querySelector('#history-direction');
            const clear = document.querySelector('#history-clear-filter');
            const list = document.querySelector('#history-host');
            return Array.from({ length: 20 }, () => {
                const start = performance.now();
                direction.value = 'credit';
                direction.dispatchEvent(new Event('change'));
                list.getBoundingClientRect();
                clear.click();
                list.getBoundingClientRect();
                return performance.now() - start;
            }).sort((a, b) => a - b);
        });
        assert.equal(await rows(page).filter({ visible: true }).count(), 3);
        assert.deepEqual(requests.slice(requestStart), []);
        assert.deepEqual(reads(calls, apiStart), []);
        console.log(`EXP-023 3 rows, 20 filter-and-reset samples with forced layout: median ${((samples[9] + samples[10]) / 2).toFixed(2)} ms.`);
    } finally {
        await page.close();
    }
}

async function testHistoryReadContext(browser, origin, calls, baseline = false) {
    await layout(browser, origin, calls, 390, 'rtl', 'dark', baseline);
    if (baseline) return;
    for (const [width, direction, theme] of [[320, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
        await layout(browser, origin, calls, width, direction, theme, false);
    }
    await recover(browser, origin, calls);
    await measure(browser, origin, calls);
    console.log('EXP-023 passed four layouts, exact wallet display and copy parity, stale reads, committed ranges, retry, page shrink and unknown totals.');
}

module.exports = { testHistoryReadContext };
