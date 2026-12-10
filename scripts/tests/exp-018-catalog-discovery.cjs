const assert = require('node:assert/strict');
const { mkdir } = require('node:fs/promises');
const { join } = require('node:path');

const source = ['offer', 'second', 'unlimited', 'unknown', 'equal', 'duplicate', 'DUPLICATE', 'zero'];
const finder = page => page.getByRole('region', { name: 'پیدا کردن پلن' });
const query = page => finder(page).getByRole('searchbox', { name: 'جست‌وجوی پلن' });
const sort = page => finder(page).getByRole('combobox', { name: 'مرتب‌سازی' });
const comparison = page => page.getByRole('region', { name: 'مقایسهٔ پلن‌ها' });
const offer = (page, id) => page.locator(`#prod-host .plan[data-id="${id}"]`);
const toggle = (page, id) => offer(page, id).locator('+ .catalog-compare-toggle');
const visibleIds = page => page.locator('.buy-catalog-entry:visible .plan').evaluateAll(rows => rows.map(row => row.dataset.id));
const storage = page => page.evaluate(() => [Object.entries(sessionStorage), Object.entries(localStorage)]);

async function openPage(browser, origin, width, dir, theme) {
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
    await page.addInitScript(direction => {
        document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = direction; });
    }, dir);
    return {
        page, requests, external, errors,
        async goto(scenario = 'standard') {
            await page.goto(`${origin}/?experience-package=catalog-discovery&catalog-discovery=${scenario}#/buy`);
            await page.evaluate(async (mode) => {
                const theme = await import('/v1.3.5/theme.js?v=0.0.52');
                theme.applyMode(mode);
            }, theme);
        },
    };
}

async function capture(page, name) {
    const folder = process.env.EXP018_DISCOVERY_SCREENSHOTS;
    if (!folder) return;
    await mkdir(folder, { recursive: true });
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({ path: join(folder, name + '.png'), animations: 'disabled', fullPage: true });
}

async function purchase(page, calls, name) {
    const start = calls.length;
    await page.locator('#custom-username').fill(name);
    await page.locator('#buy-discount').fill('FIXTURE-DISCOUNT');
    page.once('dialog', dialog => dialog.accept());
    await page.locator('#do-purchase').press('Enter');
    await page.locator('#ss-connection').waitFor();
    const commands = calls.slice(start).filter(call => call.method === 'POST');
    assert.equal(commands.length, 1);
    assert.equal(commands[0].action, 'purchase');
    const { operation_id: operationId, ...body } = commands[0].data;
    assert.match(operationId, /^[0-9a-f]{32}$/);
    return body;
}

async function directPurchase(browser, origin, calls, baseline) {
    const { page, goto, requests, external, errors } = await openPage(browser, origin, 390, 'rtl', 'dark');
    try {
        const start = calls.length;
        await goto();
        await offer(page, 'second').waitFor();
        await comparison(page).waitFor();
        if (!baseline) await query(page).waitFor();
        await page.evaluate(() => document.fonts.ready);
        assert.deepEqual(await visibleIds(page), source);
        assert.deepEqual(calls.slice(start).map(({ action }) => action), ['countries', 'categories', 'time_ranges', 'services']);
        const modules = requests.filter(path => path.endsWith('/catalog-discovery.js')).length;
        assert.equal(modules, baseline ? 0 : 1);
        console.log(`EXP-018 ${baseline ? 'baseline' : 'candidate'} cold catalog: ${requests.length} total requests, 4 API reads, ${modules} discovery modules.`);
        if (baseline) await capture(page, 'exp018-before-390-rtl-dark');
        await offer(page, 'second').press('Enter');
        const body = await purchase(page, calls, 'exp018-fixed');
        assert.deepEqual(body, { actions: 'purchase', country_id: 'rb', service_id: 'second', custom_username: 'exp018-fixed',
            discount_code: 'FIXTURE-DISCOUNT', fx_quote: 'fixture-second' });
        assert.deepEqual([errors, external], [[], []]);
        return body;
    } finally {
        await page.close();
    }
}

async function layout(browser, origin, calls, fixedBody, width, dir, theme) {
    const { page, goto, requests, external, errors } = await openPage(browser, origin, width, dir, theme);
    try {
        await goto();
        const input = query(page);
        const order = sort(page);
        const reset = finder(page).getByRole('button', { name: 'بازنشانی', exact: true });
        await input.waitFor();
        await page.evaluate(() => document.fonts.ready);
        assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [dir, theme]);
        assert.ok(await reset.isDisabled());
        const initialStorage = await storage(page);
        const start = requests.length;
        const apiStart = calls.length;
        const search = async (value, ids) => {
            await input.fill(value);
            assert.deepEqual(await visibleIds(page), ids, value);
        };
        await search('اِشتراك ويژه سرو ٢٤', ['unlimited']);
        await search('آرمان كلاسيك', ['equal']);
        await search('٤٠٫٥ گیگ ۷۳٬۵۰۰', ['second']);
        await search('۲ کاربر', ['offer']);
        await search('نامحدود', ['second', 'unlimited']);
        await search('fixture-hidden-description', []);
        await search('fixture-second', []);
        await search('ناموجود', []);
        assert.equal(await finder(page).getByRole('status').innerText(), '۰ از ۸ پلن');
        assert.ok(await page.getByText('پلنی با این جست‌وجو پیدا نشد.', { exact: false }).isVisible());
        await input.press('Escape');
        assert.equal(await input.inputValue(), '');
        assert.deepEqual(await visibleIds(page), source);

        assert.ok(await finder(page).evaluate(el => el.scrollWidth <= el.clientWidth + 1
            && document.documentElement.scrollWidth <= innerWidth));
        await input.press('Tab');
        assert.equal(await order.evaluate(el => el === document.activeElement && el.matches(':focus-visible')), true);
        await order.selectOption('duration:-1');
        assert.deepEqual(await visibleIds(page), ['unlimited', 'offer', 'equal', 'second', 'duplicate', 'DUPLICATE', 'zero', 'unknown']);
        assert.match(await finder(page).locator('#catalog-sort-note').innerText(), /نامحدود.*نامشخص/);
        if (width === 390) {
            for (const [mode, ids] of [
                ['price:1', ['zero', 'offer', 'equal', 'duplicate', 'DUPLICATE', 'second', 'unlimited', 'unknown']],
                ['price:-1', ['unlimited', 'second', 'duplicate', 'DUPLICATE', 'offer', 'equal', 'zero', 'unknown']],
                ['traffic:1', ['zero', 'duplicate', 'DUPLICATE', 'offer', 'equal', 'second', 'unlimited', 'unknown']],
                ['traffic:-1', ['unlimited', 'second', 'offer', 'equal', 'duplicate', 'DUPLICATE', 'zero', 'unknown']],
                ['duration:1', ['zero', 'second', 'duplicate', 'DUPLICATE', 'offer', 'equal', 'unlimited', 'unknown']],
            ]) {
                await order.selectOption(mode);
                assert.deepEqual(await visibleIds(page), ids, mode);
            }
            assert.equal(await offer(page, 'unknown').locator('.amt').innerText(), '—');
            assert.equal(await offer(page, 'zero').locator('.amt').innerText(), '0 تومان');
        }
        await input.fill('آرمان');
        await reset.press('Enter');
        assert.deepEqual(await visibleIds(page), source);
        assert.equal(await input.inputValue(), '');
        assert.equal(await order.inputValue(), 'default');
        assert.ok(await input.evaluate(el => el === document.activeElement));
        for (const id of ['duplicate', 'DUPLICATE']) {
            assert.equal(await toggle(page, id).count(), 0);
            assert.ok(await offer(page, id).isEnabled());
        }

        await toggle(page, 'offer').press('Enter');
        await order.selectOption('price:-1');
        await toggle(page, 'second').press('Enter');
        await search('۲۰ گیگ', ['offer', 'equal']);
        const compare = comparison(page);
        assert.match(await compare.getByRole('status').innerText(), /۲ از ۳.*۱ پلن در نتایج/);
        await compare.getByRole('button', { name: 'نمایش مقایسه', exact: true }).press('Enter');
        const first = compare.getByRole('article').filter({ hasText: 'پلن ۱' });
        const second = compare.getByRole('article').filter({ hasText: 'پلن ۲' });
        assert.equal(await first.locator('.catalog-compare-price dd').innerText(), '50,000 تومان');
        assert.equal(await second.locator('.catalog-compare-price dd').innerText(), '73,500 تومان');
        assert.equal(await first.getByText('خارج از نتایج جست‌وجو').isVisible(), false);
        assert.equal(await second.getByText('خارج از نتایج جست‌وجو').isVisible(), true);
        if (width === 390 || width === 1024) await capture(page, `exp018-after-${width}-${dir}-${theme}`);
        assert.deepEqual(await storage(page), initialStorage);
        assert.deepEqual(requests.slice(start), []);
        assert.deepEqual(calls.slice(apiStart), []);

        if (width === 390) {
            await second.getByRole('button', { name: /انتخاب پلن/ }).press('Enter');
            const confirmation = page.getByRole('heading', { name: 'بررسی سفارش' });
            assert.ok(await confirmation.evaluate(el => el === document.activeElement));
            assert.equal(await page.locator('#buy-price').innerText(), '73,500 تومان');
            assert.deepEqual(await purchase(page, calls, 'exp018-fixed'), fixedBody);
        }
        assert.deepEqual([errors, external], [[], []]);
    } finally {
        await page.close();
    }
}

async function recover(browser, origin, calls) {
    const { page, goto, requests } = await openPage(browser, origin, 390, 'rtl', 'dark');
    const mode = name => page.getByRole('group', { name: 'نوع پلن' }).getByRole('button', { name, exact: true });
    let release;
    try {
        const mark = calls.length;
        await goto('standard&experience-failure=services');
        await page.getByRole('button', { name: 'تلاش مجدد' }).press('Enter');
        await query(page).waitFor();
        assert.deepEqual(calls.slice(mark).filter(call => call.action === 'services').map(call => call.method), ['GET', 'GET']);
        await toggle(page, 'offer').press('Space');
        await query(page).fill('آرمان');
        await sort(page).selectOption('duration:1');
        await mode('حجم سفارشی').press('Enter');
        await page.locator('#pick-custom:enabled').waitFor();
        assert.equal(await finder(page).count(), 0);
        const isServices = url => url.searchParams.get('actions') === 'services';
        const pause = new Promise(resolve => { release = resolve; });
        await page.route(isServices, async route => {
            await pause;
            await route.continue();
        }, { times: 1 });
        const pending = page.waitForRequest(request => isServices(new URL(request.url())));
        await mode('کاتالوگ').press('Enter');
        await pending;
        await mode('حجم سفارشی').press('Enter');
        await page.locator('#pick-custom:enabled').waitFor();
        const response = page.waitForResponse(item => isServices(new URL(item.url())));
        release();
        await (await response).finished();
        assert.equal(await finder(page).count(), 0);
        assert.equal(await comparison(page).count(), 0);
        await page.locator('#t-range').press('End');
        await page.locator('#pick-custom:enabled').press('Enter');
        assert.deepEqual(await purchase(page, calls, 'exp018-custom'), { actions: 'purchase', country_id: 'rb',
            custom_service: { traffic_gb: 20, time_days: 7 }, custom_username: 'exp018-custom',
            discount_code: 'FIXTURE-DISCOUNT', fx_quote: 'fixture-custom-quote' });
        assert.equal(requests.filter(path => path.endsWith('/catalog-discovery.js')).length, 1);

        await goto('context');
        await page.getByRole('button', { name: /ربکا/ }).press('Enter');
        await page.getByRole('button', { name: 'دستهٔ منتخب' }).press('Enter');
        await page.getByRole('button', { name: 'دورهٔ کوتاه' }).press('Enter');
        await query(page).fill('آرمان');
        await sort(page).selectOption('duration:1');
        await page.getByRole('button', { name: 'بازگشت', exact: true }).press('Enter');
        await page.getByRole('button', { name: /همه مدت‌ها/ }).press('Enter');
        await query(page).waitFor();
        assert.equal(await query(page).inputValue(), '');
        assert.equal(await sort(page).inputValue(), 'default');
        assert.deepEqual(await visibleIds(page), source);
    } finally {
        release?.();
        await page.close();
    }
}

async function measure(browser, origin, calls) {
    const { page, goto, requests } = await openPage(browser, origin, 1024, 'ltr', 'light');
    try {
        await goto('large');
        await query(page).waitFor();
        const start = requests.length;
        const apiStart = calls.length;
        const timings = await page.evaluate(() => {
            const input = document.querySelector('#catalog-find');
            const select = document.querySelector('#catalog-sort');
            const catalog = document.querySelector('#buy-catalog-results');
            const run = (control, event, a, b) => Array.from({ length: 10 }, (_, i) => {
                const start = performance.now();
                control.value = i % 2 === 0 ? a : b;
                control.dispatchEvent(new Event(event, { bubbles: true }));
                // Force the affected layout to be computed during each sample.
                const height = catalog.offsetHeight;
                return { ms: performance.now() - start, height };
            }).map(sample => sample.ms).sort((a, b) => a - b);
            return { total: catalog.childElementCount, sort: run(select, 'change', 'price:1', 'default'),
                search: run(input, 'input', '', 'دارای فیلتر') };
        });
        assert.equal(timings.total, 500);
        assert.equal((await visibleIds(page)).length, 100);
        assert.deepEqual(requests.slice(start), []);
        assert.deepEqual(calls.slice(apiStart), []);
        const median = samples => ((samples[4] + samples[5]) / 2).toFixed(2);
        console.log(`EXP-018 500 rows, 10 samples with forced layout: search median ${median(timings.search)} ms; sort median ${median(timings.sort)} ms.`);
    } finally {
        await page.close();
    }
}

async function testCatalogDiscovery(browser, origin, calls, baseline = false) {
    const fixedBody = await directPurchase(browser, origin, calls, baseline);
    if (baseline) return;
    for (const [width, dir, theme] of [[320, 'ltr', 'light'], [390, 'rtl', 'dark'],
        [1024, 'ltr', 'light'], [1280, 'rtl', 'dark']]) {
        await layout(browser, origin, calls, fixedBody, width, dir, theme);
    }
    await recover(browser, origin, calls);
    await measure(browser, origin, calls);
    console.log('EXP-018 passed four layouts, normalized search, six stable sorts, hidden comparison identity, fixed/custom purchase parity, reset, retry and late catalog handling.');
}

module.exports = { testCatalogDiscovery };
