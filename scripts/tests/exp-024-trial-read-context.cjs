const assert = require('node:assert/strict');
const { mkdir } = require('node:fs/promises');
const { join } = require('node:path');

const source = [['ir-first', '1'], ['ir+second', 'نامحدود'], ['kr-24', '0'], ['frankfurt', '6']];
const finder = page => page.getByRole('search', { name: 'جستجوی موقعیت آزمایشی' });
const query = page => finder(page).getByRole('searchbox', { name: 'نام موقعیت' });
const locations = page => page.locator('#ut-host .ut-location');
const visibleIds = page => locations(page).filter({ visible: true }).evaluateAll(buttons => buttons.map(button => button.dataset.id));
const read = { method: 'GET', actions: 'test_account_info' };
const trialCalls = (calls, start) => calls.slice(start).filter(call => call.action.startsWith('test_account_'))
    .map(({ method, data }) => ({ method, ...data }));
const focused = locator => locator.evaluate(el => el === document.activeElement);
const storage = page => page.evaluate(() => [Object.entries(sessionStorage), Object.entries(localStorage)]);
const isInfo = url => url.searchParams.get('actions') === 'test_account_info';

async function fixture(browser, origin, width = 390, direction = 'rtl', theme = 'dark') {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    page.setDefaultTimeout(7500);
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
        page, external, requests, errors,
        async open(mode = 'many') {
            await page.goto(`${origin}/?experience-package=trial-context&trial-context=${mode}#/usertest`);
            await page.evaluate(async (mode) => {
                const theme = await import('/v1.3.5/theme.js?v=0.0.52');
                theme.applyMode(mode);
            }, theme);
        },
    };
}

async function capture(page, name) {
    const folder = process.env.EXP024_TRIAL_SCREENSHOTS;
    if (!folder) return;
    await mkdir(folder, { recursive: true });
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({ path: join(folder, name + '.png'), animations: 'disabled', fullPage: true });
}

async function createFixtureTrial(page, calls, expectedFields, username = '') {
    const field = page.getByRole('textbox', { name: 'نام اشتراک' });
    assert.equal(await field.getAttribute('maxlength'), '32');
    assert.equal(await field.getAttribute('required'), null);
    assert.equal(await field.inputValue(), '');
    if (username) await field.fill(username);
    const start = calls.length;
    await page.getByRole('button', { name: 'ساخت اشتراک آزمایشی' }).press('Enter');
    await page.getByRole('heading', { name: 'اشتراک آزمایشی آماده است' }).waitFor();
    assert.deepEqual(trialCalls(calls, start), [{ method: 'POST', actions: 'test_account_create', ...expectedFields }]);
    assert.equal(await page.locator('.ut-service-name strong').innerText(), 'synthetic-trial-only');
}

async function layout(browser, origin, calls, width, direction, theme, baseline) {
    const { page, open, requests, errors, external } = await fixture(browser, origin, width, direction, theme);
    try {
        const start = calls.length;
        await open();
        await locations(page).nth(3).waitFor();
        await page.evaluate(() => document.fonts.ready);
        await page.waitForLoadState('networkidle');
        const infoShape = await locations(page).evaluateAll(rows => rows.map(row => [row.dataset.id, row.querySelector('strong').textContent]));
        assert.deepEqual(infoShape, source);
        assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [direction, theme]);
        assert.deepEqual(trialCalls(calls, start), [read]);
        if (!baseline) await query(page).waitFor();
        if (width === 390) {
            const modules = requests.filter(path => path.endsWith('/trial-read-context.js')).length;
            assert.equal(modules, baseline ? 0 : 1);
            console.log(`EXP-024 ${baseline ? 'baseline' : 'candidate'} cold trial route: ${requests.length} total requests, 1 API read, ${modules} context modules.`);
        }
        const duplicate = page.locator('.ut-location[data-id="ir+second"]');
        if (baseline) {
            await capture(page, 'exp024-before-390-rtl-dark');
            await duplicate.press('Enter');
            assert.equal(await page.locator('.ut-quota strong').innerText(), 'نامحدود');
            await createFixtureTrial(page, calls, { country_id: 'ir+second', custom_username: 'fixture-user' }, '  fixture-user  ');
            return;
        }

        assert.equal(await page.locator('#ut-host').getAttribute('aria-busy'), 'false');
        assert.equal(await finder(page).getByRole('status').innerText(), '۴ موقعیت قابل انتخاب');
        const initialStorage = await storage(page);
        const network = requests.length;
        const input = query(page);
        const clear = finder(page).getByRole('button', { name: 'پاک کردن جستجو' });
        assert.ok(await clear.isDisabled());
        await input.fill('كرمان٢٤');
        assert.deepEqual(await visibleIds(page), ['kr-24']);
        await input.fill('synthetic-private-location-query');
        assert.deepEqual(await visibleIds(page), []);
        assert.equal(await finder(page).getByRole('status').innerText(), '۰ از ۴ موقعیت');
        assert.ok(await page.getByText('موقعیتی با این نام پیدا نشد.', { exact: false }).isVisible());
        assert.doesNotMatch(await page.locator('#ut-host').innerText(), /synthetic-private-location-query/);
        await input.press('Tab');
        assert.ok(await focused(clear));
        await page.keyboard.press('Enter');
        assert.equal(await input.inputValue(), '');
        assert.ok(await focused(input));
        assert.deepEqual(await visibleIds(page), source.map(([id]) => id));
        await input.fill('تهران ویژه');
        assert.deepEqual(await visibleIds(page), ['ir-first', 'ir+second']);
        await input.press('Escape');
        assert.deepEqual(await visibleIds(page), source.map(([id]) => id));
        await input.fill('تهران');
        assert.equal(await finder(page).getByRole('status').innerText(), '۲ از ۴ موقعیت');
        assert.ok(await finder(page).evaluate(el => el.scrollWidth <= el.clientWidth + 1
            && document.documentElement.scrollWidth <= innerWidth));
        if (width === 390 || width === 1024) await capture(page, `exp024-after-${width}-${direction}-${theme}`);

        await duplicate.press('Enter');
        assert.ok(await focused(page.getByRole('textbox', { name: 'نام اشتراک' })));
        assert.equal(await page.locator('.ut-selected b').innerText(), 'تهران ویژه');
        assert.equal(await page.locator('.ut-quota strong').innerText(), 'نامحدود');
        await page.getByRole('button', { name: 'تغییر', exact: true }).press('Enter');
        assert.ok(await focused(page.getByRole('heading', { name: 'موقعیت‌های تست' })));
        assert.equal(await query(page).inputValue(), '');
        assert.deepEqual(await visibleIds(page), source.map(([id]) => id));
        await locations(page).first().press('Enter');
        assert.equal(await page.locator('.ut-quota strong').innerText(), '1');
        assert.deepEqual(requests.slice(network), []);
        assert.deepEqual(await storage(page), initialStorage);
        assert.deepEqual(trialCalls(calls, start), [read]);
        if (width === 390) {
            await page.getByRole('button', { name: 'تغییر', exact: true }).press('Enter');
            await duplicate.press('Enter');
            await createFixtureTrial(page, calls, { country_id: 'ir+second', custom_username: 'fixture-user' }, '  fixture-user  ');
        }
        assert.deepEqual([errors, external], [[], []]);
    } finally {
        await page.close();
    }
}

async function holdInfo(page) {
    let release;
    const pause = new Promise(resolve => { release = resolve; });
    await page.route(isInfo, async route => {
        await pause;
        await route.fallback();
    }, { times: 1 });
    return {
        release,
        request: page.waitForRequest(item => isInfo(new URL(item.url()))),
        async complete() {
            const response = page.waitForResponse(item => isInfo(new URL(item.url())));
            release();
            await (await response).finished();
            await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        },
    };
}

async function recover(browser, origin, calls) {
    const { page, open, errors, external } = await fixture(browser, origin);
    const releases = [];
    try {
        let start = calls.length;
        await open('retry');
        const retry = page.getByRole('button', { name: 'تلاش دوباره' });
        await retry.waitFor();
        assert.equal(await page.locator('#ut-host').getByRole('alert').getByRole('heading').innerText(), 'اطلاعات اشتراک آزمایشی دریافت نشد');
        assert.equal(await page.locator('#ut-host').getAttribute('aria-busy'), 'false');
        assert.doesNotMatch(await page.locator('#ut-host').innerText(), /synthetic-private-upstream-trial-error/);
        await capture(page, 'exp024-after-390-rtl-retry');
        const delayed = await holdInfo(page);
        releases.push(delayed.release);
        const errorButton = await retry.elementHandle();
        await retry.press('Enter');
        await delayed.request;
        await errorButton.evaluate(button => button.click());
        assert.ok(await focused(page.locator('#ut-read-title')));
        assert.equal(await page.locator('#ut-host').getAttribute('aria-busy'), 'true');
        assert.match(await page.locator('#ut-read-status').innerText(), /در حال بررسی دسترسی/);
        assert.equal(await finder(page).count(), 0);
        await delayed.complete();
        await query(page).waitFor();
        assert.ok(await focused(page.locator('#ut-read-title')));
        assert.equal(await page.locator('#ut-host').getAttribute('aria-busy'), 'false');
        assert.deepEqual(trialCalls(calls, start), [read, read]);

        for (const [mode, title, explanation] of [
            ['unavailable', 'اشتراک آزمایشی فعلاً در دسترس نیست', 'شرط آزمایشی <strong>عضویت</strong>'],
            ['spent', 'سهمیهٔ اشتراک آزمایشی تمام شده است', 'سهمیه دریافت اشتراک آزمایشی شما به پایان رسیده.'],
            ['phone', 'اشتراک آزمایشی فعلاً در دسترس نیست', 'برای دریافت اشتراک آزمایشی ابتدا شماره موبایل خود را در ربات تأیید کنید.'],
        ]) {
            start = calls.length;
            await open(mode);
            await page.getByRole('heading', { name: title }).waitFor();
            assert.ok(await page.getByText(explanation, { exact: true }).isVisible());
            assert.equal(await page.locator('.ut-unavailable p strong').count(), 0);
            assert.equal(await page.getByRole('link', { name: 'مشاهدهٔ پلن‌های خرید' }).getAttribute('href'), '#/buy');
            assert.equal(await finder(page).count(), 0);
            assert.equal(await retry.count(), 0);
            assert.equal(await page.locator('#ut-submit').count(), 0);
            assert.deepEqual(trialCalls(calls, start), [read]);
        }

        for (const [mode, quota, body] of [['one', 'نامحدود', { country_id: 'ir+second' }], ['fallback', '6', {}]]) {
            start = calls.length;
            await open(mode);
            await page.locator('#ut-submit').waitFor();
            assert.equal(await page.locator('.ut-quota strong').innerText(), quota);
            assert.equal(await finder(page).count(), 0);
            assert.equal(await page.getByRole('button', { name: 'تغییر', exact: true }).count(), 0);
            assert.deepEqual(trialCalls(calls, start), [read]);
            await createFixtureTrial(page, calls, body);
        }

        start = calls.length;
        const stale = await holdInfo(page);
        releases.push(stale.release);
        await open('stale');
        await stale.request;
        const detached = await page.locator('#ut-host').elementHandle();
        await page.evaluate(() => { location.hash = '#/fixture-outside-trial'; });
        await page.getByRole('heading', { name: 'صفحه پیدا نشد' }).waitFor();
        await page.evaluate(() => { location.hash = '#/usertest'; });
        await query(page).waitFor();
        await stale.complete();
        assert.deepEqual(await detached.evaluate(el => [el.isConnected, el.getAttribute('aria-busy'), el.querySelectorAll('.ut-location').length]),
            [false, 'true', 0]);
        assert.deepEqual(await visibleIds(page), source.map(([id]) => id));
        assert.deepEqual(trialCalls(calls, start), [read, read]);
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
        await query(page).waitFor();
        await page.evaluate(() => document.fonts.ready);
        const requestStart = requests.length;
        const apiStart = calls.length;
        const samples = await page.evaluate(() => {
            const list = document.querySelector('#ut-location-list');
            const input = document.querySelector('#ut-location-search');
            const clear = document.querySelector('#ut-location-clear');
            return Array.from({ length: 20 }, () => {
                const start = performance.now();
                input.value = 'تهران';
                input.dispatchEvent(new Event('input'));
                list.getBoundingClientRect();
                clear.click();
                list.getBoundingClientRect();
                return performance.now() - start;
            }).sort((a, b) => a - b);
        });
        assert.equal((await visibleIds(page)).length, 4);
        assert.deepEqual(requests.slice(requestStart), []);
        assert.deepEqual(trialCalls(calls, apiStart), []);
        console.log(`EXP-024 4 rows, 20 search-and-reset samples with forced layout: median ${((samples[9] + samples[10]) / 2).toFixed(2)} ms.`);
    } finally {
        await page.close();
    }
}

async function testTrialReadContext(browser, origin, calls, baseline = false) {
    await layout(browser, origin, calls, 390, 'rtl', 'dark', baseline);
    if (baseline) return;
    for (const [width, direction, theme] of [[320, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
        await layout(browser, origin, calls, width, direction, theme, false);
    }
    await recover(browser, origin, calls);
    await measure(browser, origin, calls);
    console.log('EXP-024 passed four layouts, eligibility and quota parity, local search, exact synthetic creation payloads, retry and late navigation.');
}

module.exports = { testTrialReadContext };
