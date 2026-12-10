const assert = require('node:assert/strict');
const { mkdir } = require('node:fs/promises');
const { join } = require('node:path');

const offer = (page, id) => page.locator(`#prod-host .plan[data-id="${id}"]`);
const toggle = (page, id) => offer(page, id).locator('+ .catalog-compare-toggle');
const panel = page => page.getByRole('region', { name: 'مقایسهٔ پلن‌ها' });
const display = page => panel(page).getByRole('button', { name: 'نمایش مقایسه', exact: true });
const card = (page, index) => panel(page).getByRole('article').filter({ hasText: `پلن ${index}` });
const exactFact = (plan, label) => plan.locator('dl div').filter({
    has: plan.page().getByText(label, { exact: true }),
}).locator('dd').innerText();
const isFocused = locator => locator.evaluate(el => el === document.activeElement);
const storage = page => page.evaluate(() => [Object.entries(sessionStorage), Object.entries(localStorage)]);

async function openPage(browser, origin, { width = 390, direction = 'rtl', theme = 'dark' } = {}) {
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
    page.on('request', req => {
        requests.push({ method: req.method(), path: new URL(req.url()).pathname, kind: req.resourceType() });
    });
    page.on('pageerror', error => errors.push(error.message));
    await page.addInitScript(({ direction }) => {
        document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = direction; });
    }, { direction });
    return {
        page, requests, external, errors,
        async goto(query) {
            await page.goto(`${origin}/?experience-package=catalog-compare&catalog-compare=${query}#/buy`);
            await page.evaluate(async (mode) => {
                const theme = await import('/v1.3.5/theme.js?v=0.0.52');
                theme.applyMode(mode);
            }, theme);
        },
    };
}

async function capture(page, name) {
    const folder = process.env.EXP017_COMPARE_SCREENSHOTS;
    if (!folder) return;
    await mkdir(folder, { recursive: true });
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({ path: join(folder, name + '.png'), animations: 'disabled', fullPage: true });
}

async function confirmPurchase(page, calls, name) {
    await page.getByRole('heading', { name: 'بررسی سفارش' }).waitFor();
    await page.locator('#custom-username').fill(name);
    await page.locator('#buy-discount').fill('FIXTURE-DISCOUNT');
    const start = calls.length;
    page.once('dialog', dialog => dialog.accept());
    await page.locator('#do-purchase').press('Enter');
    await page.locator('#ss-connection').waitFor();
    const actions = calls.slice(start);
    const submit = actions.filter(call => call.action === 'purchase');
    assert.equal(submit.length, 1);
    const { operation_id: operationId, ...body } = submit[0].data;
    assert.match(operationId, /^[0-9a-f]{32}$/);
    assert.equal(submit[0].method, 'POST');
    return { body, actions };
}

async function directPurchase(browser, origin, calls, baseline) {
    const { page, goto, requests, external, errors } = await openPage(browser, origin);
    try {
        const start = calls.length;
        await goto('standard');
        await offer(page, 'second').waitFor();
        if (!baseline) await display(page).waitFor();
        await page.evaluate(() => document.fonts.ready);
        const catalogActions = calls.slice(start).map(({ action }) => action);
        assert.deepEqual(catalogActions, ['countries', 'categories', 'time_ranges', 'services']);
        if (baseline) await capture(page, 'exp017-before-catalog-390-rtl-dark');
        const modules = requests.filter(req => req.path.endsWith('/catalog-compare.js')).length;
        assert.equal(modules, baseline ? 0 : 1);
        console.log(`EXP-017 ${baseline ? 'baseline' : 'candidate'} cold catalog: ${requests.length} requests, ${catalogActions.length} API reads, ${modules} comparison module.`);
        await offer(page, 'second').press('Enter');
        assert.equal(await isFocused(page.getByRole('heading', { name: 'بررسی سفارش' })), true);
        const { body, actions } = await confirmPurchase(page, calls, 'exp017-fixture');
        assert.deepEqual(body, { actions: 'purchase', country_id: 'rb', service_id: 'second', custom_username: 'exp017-fixture',
            discount_code: 'FIXTURE-DISCOUNT', fx_quote: 'fixture-second' });
        assert.deepEqual(actions.map(({ action }) => action), ['purchase']);
        assert.deepEqual([errors, external], [[], []]);
        return body;
    } finally {
        await page.close();
    }
}

async function compareLayout(browser, origin, calls, baselineBody, width, direction, theme) {
    const { page, goto, requests, external, errors } = await openPage(browser, origin, { width, direction, theme });
    try {
        await goto('standard');
        await display(page).waitFor();
        assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [direction, theme]);
        assert.ok(await display(page).isDisabled());
        assert.match(await panel(page).getByRole('status').innerText(), /تا ۳ پلن/);
        const initialStorage = await storage(page);
        const start = requests.length;
        const compare = id => toggle(page, id).press('Space');
        await compare('offer');
        assert.equal(await toggle(page, 'offer').getAttribute('aria-pressed'), 'true');
        assert.ok(await isFocused(toggle(page, 'offer')));
        assert.ok(await toggle(page, 'offer').evaluate(el => el.matches(':focus-visible')));
        await compare('second');
        await compare('unlimited');
        await compare('partial');
        assert.equal(await toggle(page, 'partial').getAttribute('aria-pressed'), 'false');
        assert.equal(await toggle(page, 'partial').getAttribute('aria-disabled'), 'true');
        assert.match(await panel(page).getByRole('status').innerText(), /۳ از ۳.*حذف کنید/);
        for (const id of ['duplicate', 'DUPLICATE', '']) {
            assert.equal(await toggle(page, id).count(), 0);
            assert.ok(await offer(page, id).isEnabled());
            assert.match(await offer(page, id).locator('+ .catalog-compare-unavailable').innerText(), /در دسترس نیست/);
        }
        await display(page).press('Enter');
        assert.ok(await isFocused(panel(page).getByRole('heading', { name: 'جزئیات پلن‌های انتخاب‌شده' })));
        assert.equal(await panel(page).getByRole('article').count(), 3);
        const first = card(page, '۱');
        const second = card(page, '۲');
        const unlimited = card(page, '۳');
        assert.match(await first.getByRole('heading').innerText(), /پلن نمونه/);
        assert.match(await second.getByRole('heading').innerText(), /پلن نمونه/);
        assert.equal(await exactFact(first, 'تعداد کاربر مجاز'), '2 کاربر');
        assert.equal(await exactFact(second, 'تعداد کاربر مجاز'), 'نامحدود');
        assert.equal(await exactFact(second, 'محدودیت دستگاه'), '3 دستگاه');
        assert.equal(await exactFact(second, 'قیمت فعلی'), '73,500 تومان');
        assert.equal(await exactFact(second, 'حجم'), '۴۰٫۵ گیگ');
        assert.equal(await exactFact(second, 'مدت'), '۳۰ روز');
        assert.equal(await exactFact(unlimited, 'تعداد کاربر مجاز'), '—');
        assert.equal(await exactFact(unlimited, 'محدودیت دستگاه'), '—');
        assert.equal(await exactFact(unlimited, 'حجم'), 'نامحدود');
        assert.equal(await exactFact(unlimited, 'مدت'), 'نامحدود');
        assert.match(await unlimited.getByRole('heading').innerText(), /<em>ویژه<\/em>/);
        assert.equal(await unlimited.locator('em').count(), 0);
        assert.ok(await panel(page).evaluate(el => el.scrollWidth <= el.clientWidth + 1
            && document.documentElement.scrollWidth <= innerWidth));
        const positions = await panel(page).getByRole('article').evaluateAll(cards => cards.map(el => {
            const rect = el.getBoundingClientRect();
            return [rect.left, rect.top];
        }));
        if (width <= 620) assert.ok(positions.every(([x, y], i) => x === positions[0][0] && (!i || y > positions[i - 1][1])));
        else assert.ok(positions.every(([x, y], i) => y === positions[0][1]
            && (!i || (direction === 'rtl' ? x < positions[i - 1][0] : x > positions[i - 1][0]))));
        if (width === 390 || width === 1024) await capture(page, `exp017-compared-${width}-${direction}-${theme}`);

        await first.getByRole('button', { name: /حذف/ }).press('Enter');
        assert.ok(await isFocused(second.getByRole('button', { name: /حذف/ })));
        assert.equal(await toggle(page, 'offer').getAttribute('aria-pressed'), 'false');
        await compare('partial');
        assert.equal(await exactFact(card(page, '۴'), 'حجم'), '—');
        assert.equal(await exactFact(card(page, '۴'), 'مدت'), '—');
        assert.equal(await exactFact(card(page, '۴'), 'قیمت فعلی'), '0 تومان');
        await panel(page).getByRole('button', { name: 'بستن مقایسه', exact: true }).press('Enter');
        assert.ok(await isFocused(display(page)));
        await display(page).press('Enter');
        await card(page, '۴').getByRole('button', { name: /حذف/ }).press('Enter');
        await unlimited.getByRole('button', { name: /حذف/ }).press('Enter');
        await second.getByRole('button', { name: /حذف/ }).press('Enter');
        assert.ok(await isFocused(panel(page).getByRole('heading', { name: 'مقایسهٔ پلن‌ها' })));
        assert.ok(await display(page).isDisabled());
        assert.equal(await panel(page).getByRole('article').count(), 0);
        assert.deepEqual(await storage(page), initialStorage);
        assert.deepEqual(requests.slice(start), [], 'Comparison controls initiate no network traffic');

        if (width === 390) {
            await compare('second');
            await display(page).press('Enter');
            await second.getByRole('button', { name: /انتخاب پلن/ }).press('Enter');
            assert.ok(await isFocused(page.getByRole('heading', { name: 'بررسی سفارش' })));
            assert.equal(await page.locator('#buy-price').innerText(), '73,500 تومان');
            assert.deepEqual((await confirmPurchase(page, calls, 'exp017-fixture')).body, baselineBody);
        }
        assert.deepEqual([errors, external], [[], []]);
    } finally {
        await page.close();
    }
}

async function holdNextRead(page, action) {
    let release;
    const pause = new Promise(resolve => { release = resolve; });
    const matches = url => url.searchParams.get('actions') === action;
    await page.route(matches, async route => {
        await pause;
        await route.continue();
    }, { times: 1 });
    const requested = page.waitForRequest(req => matches(new URL(req.url())));
    return { requested, release, matches };
}

async function compareRefresh(browser, origin, calls) {
    const { page, goto, requests, external, errors } = await openPage(browser, origin);
    const mode = name => page.getByRole('group', { name: 'نوع پلن' }).getByRole('button', { name, exact: true });
    const back = () => page.getByRole('button', { name: 'بازگشت', exact: true }).press('Enter');
    const emptySelection = async () => {
        await display(page).waitFor();
        assert.ok(await display(page).isDisabled());
        assert.equal(await page.locator('.catalog-compare-toggle[aria-pressed="true"]').count(), 0);
    };
    try {
        const start = calls.length;
        await goto('standard&experience-failure=services');
        const retry = page.getByRole('button', { name: 'تلاش مجدد' });
        await retry.waitFor();
        assert.equal(await panel(page).count(), 0);
        await retry.press('Enter');
        await emptySelection();
        assert.deepEqual(calls.slice(start).filter(call => call.action === 'services').map(call => call.method), ['GET', 'GET']);
        await toggle(page, 'offer').press('Enter');
        const lateCustom = await holdNextRead(page, 'custom_price');
        await mode('حجم سفارشی').press('Enter');
        await lateCustom.requested;
        assert.equal(await panel(page).count(), 0);
        await mode('کاتالوگ').press('Enter');
        await emptySelection();
        const customResponse = page.waitForResponse(res => lateCustom.matches(new URL(res.url())));
        lateCustom.release();
        await (await customResponse).finished();
        assert.ok(await display(page).isVisible());
        assert.equal(await page.locator('#t-range').count(), 0);

        const lateCatalog = await holdNextRead(page, 'services');
        await mode('حجم سفارشی').press('Enter');
        await page.locator('#pick-custom:enabled').waitFor();
        await mode('کاتالوگ').press('Enter');
        await lateCatalog.requested;
        await mode('حجم سفارشی').press('Enter');
        await page.locator('#pick-custom:enabled').waitFor();
        const catalogResponse = page.waitForResponse(res => lateCatalog.matches(new URL(res.url())));
        lateCatalog.release();
        await (await catalogResponse).finished();
        assert.equal(await panel(page).count(), 0);
        await page.locator('#t-range').press('End');
        const volume = Number(await page.locator('#t-range').inputValue());
        assert.equal(volume, 20);
        await page.locator('#pick-custom:enabled').press('Enter');
        await back();
        await emptySelection();
        assert.equal(requests.filter(req => req.path.endsWith('/catalog-compare.js')).length, 1);
        await toggle(page, 'offer').press('Enter');
        await mode('حجم سفارشی').press('Enter');
        await page.locator('#t-range').press('End');
        assert.equal(Number(await page.locator('#t-range').inputValue()), volume);
        await page.locator('#pick-custom:enabled').press('Enter');
        const { body, actions } = await confirmPurchase(page, calls, 'exp017-custom');
        assert.deepEqual(body, { actions: 'purchase', country_id: 'rb', custom_service: { traffic_gb: volume, time_days: 7 }, custom_username: 'exp017-custom',
            discount_code: 'FIXTURE-DISCOUNT', fx_quote: 'fixture-custom-quote' });
        assert.deepEqual(actions.map(({ action, method }) => [action, method]), [['custom_price', 'GET'], ['purchase', 'POST']]);
        assert.equal(actions[0].data.discount_code, 'FIXTURE-DISCOUNT');

        await goto('context');
        const choose = name => page.getByRole('button', { name: new RegExp(name) }).first().press('Enter');
        await choose('ربکا');
        await choose('دستهٔ منتخب');
        await choose('دورهٔ کوتاه');
        await emptySelection();
        await toggle(page, 'offer').press('Enter');
        await back();
        await choose('همه مدت‌ها');
        await emptySelection();
        assert.ok(calls.some(call => call.action === 'services' && call.data.country_id === 'rb'
            && call.data.category_id === 'cat' && call.data.time_range_day === '30'));
        await toggle(page, 'offer').press('Enter');
        await page.reload();
        await emptySelection();
        await back();
        await choose('همه دسته‌ها');
        await choose('دورهٔ کوتاه');
        await emptySelection();
        await back();
        await back();
        await choose('موقعیت دوم');
        await choose('همه دسته‌ها');
        await choose('همه مدت‌ها');
        await emptySelection();
        assert.equal(calls.findLast(call => call.action === 'services').data.country_id, 'alternate');
        await goto('empty');
        await page.getByRole('heading', { name: 'پلنی یافت نشد' }).waitFor();
        assert.equal(await panel(page).count(), 0);
        assert.deepEqual([errors, external], [[], []]);
    } finally {
        await page.close();
    }
}

async function testCatalogCompare(browser, origin, calls, baseline = false) {
    const direct = await directPurchase(browser, origin, calls, baseline);
    if (baseline) return;
    for (const [width, direction, theme] of [[320, 'ltr', 'light'], [390, 'rtl', 'dark'],
        [1024, 'ltr', 'light'], [1280, 'rtl', 'dark']]) {
        await compareLayout(browser, origin, calls, direct, width, direction, theme);
    }
    await compareRefresh(browser, origin, calls);
    const { page, goto } = await openPage(browser, origin);
    try {
        await page.route('**/catalog-compare.js?*', route => route.fulfill({ status: 404 }));
        const missing = page.waitForResponse(res => new URL(res.url()).pathname.endsWith('/catalog-compare.js'));
        await goto('standard');
        assert.equal((await missing).status(), 404);
        await offer(page, 'second').press('Enter');
        await page.getByRole('heading', { name: 'بررسی سفارش' }).waitFor();
        assert.equal(await panel(page).count(), 0);
        assert.equal(await page.locator('#buy-price').innerText(), '73,500 تومان');
    } finally {
        await page.close();
    }
    console.log('EXP-017 passed four layouts, limit and focus states, exact fixed purchase fields, custom repricing, catalog refresh/retry, and stale responses in both directions.');
}

module.exports = { testCatalogCompare };
