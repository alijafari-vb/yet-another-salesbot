'use strict';

const assert = require('node:assert/strict');
const {mkdir} = require('node:fs/promises');
const {join} = require('node:path');
const {chromium} = require('playwright');

const route = '/panel/readiness.php';
const journey = ['پنل فروش', 'اتصال پنل', 'پلن و قیمت', 'تنظیمات تحویل', 'دریافت پرداخت', 'دسترسی مشتری'];
const priority = [1, 3, 2, 5, 0, 4].map(index => journey[index]);
const actions = ['providers.php', 'service_health.php', 'product.php', 'providers.php', 'finance.php', 'settings.php'];
const xhr = [['GET', '/panel/ad_api.php?action=modal']];

function originOf(raw) {
    const url = new URL(raw);
    assert.ok(url.protocol === 'http:' && url.hostname === '127.0.0.1' && url.port && url.pathname === '/'
        && !url.search && !url.hash && !url.username && !url.password, 'Use only the prepared loopback fixture');
    return url.origin;
}

async function setup(browser, baseURL, width, direction, theme, javaScriptEnabled = true) {
    const context = await browser.newContext({
        baseURL, viewport: {width, height: 900}, colorScheme: theme, reducedMotion: 'reduce', javaScriptEnabled,
    });
    const unexpected = [];
    await context.route('**/*', request => {
        const url = new URL(request.request().url());
        if (url.origin === baseURL) return request.continue();
        unexpected.push(url.origin);
        return request.abort();
    });
    const page = await context.newPage();
    page.setDefaultTimeout(6000);
    await page.addInitScript(({direction, theme}) => {
        localStorage.setItem('faoxima_theme', theme);
        document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = direction; }, {once: true});
    }, {direction, theme});
    const requests = [];
    const errors = [];
    page.on('request', request => {
        const url = new URL(request.url());
        requests.push([request.method(), url.pathname + url.search, request.resourceType()]);
    });
    page.on('pageerror', error => errors.push(error.message));
    return {context, page, unexpected, requests, errors};
}

async function seed(context, scenario, role = 'admin') {
    const response = await context.request.get('/fixture-session', {params: {case: scenario, role}});
    assert.equal(response.status(), 204);
    return response.headers()['x-fixture-observation'];
}

async function capture(page, name) {
    const folder = process.env.FAOXIMA_READINESS_SCREENSHOTS;
    if (!folder) return;
    await mkdir(folder, {recursive: true});
    await page.evaluate(async () => {
        await document.fonts.ready;
        window.scrollTo({top: 0, behavior: 'instant'});
    });
    await page.screenshot({path: join(folder, name + '.png'), animations: 'disabled', fullPage: true});
}

function markup(page) {
    const main = page.getByRole('main');
    const stages = main.locator('h3');
    const details = main.locator('details');
    const select = main.getByLabel('ترتیب مراحل', {exact: true});
    const form = main.locator('form');
    return {main, stages, details, select, form};
}

async function formContract(form) {
    return form.evaluate(el => ({
        method: el.getAttribute('method'),
        action: el.getAttribute('action'),
        fields: Array.from(el.elements, field => [field.tagName, field.type, field.name, field.type === 'hidden' ? Boolean(field.value) : field.value]),
    }));
}

function dynamicRequests(requests) {
    return requests.filter(row => ['fetch', 'xhr'].includes(row[2])).map(row => row.slice(0, 2));
}

async function baseline(browser, origin) {
    const {context, page, unexpected, requests, errors} = await setup(browser, origin, 1280, 'rtl', 'light');
    try {
        await seed(context, 'recorded');
        assert.equal((await page.goto(route)).status(), 200);
        await page.waitForLoadState('networkidle');
        const {main, stages, form} = markup(page);
        assert.deepEqual(await stages.allTextContents(), journey);
        assert.equal(await main.getByText('مسیر فروش کامل نیست', {exact: true}).count(), 1);
        assert.deepEqual(await dynamicRequests(requests), xhr);
        assert.deepEqual(unexpected, []);
        assert.deepEqual(errors, []);
        await capture(page, 'rel019-before-1280-rtl-light');
        return await formContract(form);
    } finally {
        await context.close();
    }
}

async function explore(browser, origin, baselineContract) {
    for (const [width, direction, theme] of [[1280, 'rtl', 'light'], [390, 'rtl', 'dark'], [320, 'ltr', 'light'], [1024, 'ltr', 'dark']]) {
        const {context, page, unexpected, requests, errors} = await setup(browser, origin, width, direction, theme);
        try {
            const observed = await seed(context, 'recorded');
            const response = await page.goto(route + '?order=journey');
            assert.equal(response.status(), 200);
            assert.match(response.headers()['cache-control'], /no-store/);
            await page.waitForLoadState('networkidle');
            assert.deepEqual(await dynamicRequests(requests), xhr);
            assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [direction, theme]);
            const {main, stages, details, select, form} = markup(page);
            assert.ok(await main.getByText('نتیجهٔ ثبت‌شدهٔ بررسی زنده', {exact: true}).isVisible());
            assert.ok(await main.getByText('مرحلهٔ پرداخت بر اساس تنظیمات ثبت شده است.').isVisible());
            assert.equal(await main.locator('time').getAttribute('datetime'), observed);
            assert.equal(await main.getByText('مسیر فروش کامل نیست', {exact: true}).count(), 1);
            assert.deepEqual(await formContract(form), baselineContract);
            assert.deepEqual(await stages.allTextContents(), priority, 'Ignore query order and show issues first');
            assert.deepEqual(await main.locator('li.aw-checkline .aw-status').evaluateAll(nodes => nodes.map(node => node.dataset.state)),
                ['fail', 'fail', 'pending', 'pending', 'ok', 'ok']);
            assert.deepEqual(await main.locator('.aw-readiness-action').evaluateAll(links => links.map(link => link.getAttribute('href'))),
                [1, 3, 2, 5, 0, 4].map(index => actions[index]));
            assert.ok(await main.evaluate(el => el.scrollWidth <= el.clientWidth && document.documentElement.scrollWidth <= innerWidth));
            assert.ok(await main.locator('.aw-readiness-action, select, summary').evaluateAll(elements => elements.every(
                control => control.getBoundingClientRect().height >= 44)));
            assert.ok(await main.locator('select, .aw-status').evaluateAll(elements => elements.every(element => {
                const luminance = color => color.match(/\d+/g).slice(0, 3).map(value => value / 255)
                    .map(value => value <= .04045 ? value / 12.92 : ((value + .055) / 1.055) ** 2.4)
                    .reduce((sum, value, index) => sum + value * [.2126, .7152, .0722][index], 0);
                const {color, backgroundColor} = getComputedStyle(element);
                const [low, high] = [luminance(color), luminance(backgroundColor)].sort((a, b) => a - b);
                return (high + .05) / (low + .05) >= 4.5;
            })), 'Native control and status labels meet 4.5:1 contrast');

            const count = requests.length;
            await form.getByRole('button', {name: 'بررسی زنده', exact: true}).focus();
            await page.keyboard.press('Tab');
            assert.ok(await select.evaluate(el => el.matches(':focus-visible')));
            await page.keyboard.press('Tab');
            assert.ok(await main.getByRole('link', {name: 'سلامت موقعیت‌ها', exact: true}).evaluate(el => el.matches(':focus-visible')));
            const summary = details.first().locator('summary');
            assert.match(await summary.innerText(), /Atlas <نمونه>/);
            await summary.focus();
            await page.keyboard.press('Enter');
            assert.equal(await details.first().getAttribute('open'), '');
            assert.ok(await main.evaluate(el => el.scrollWidth <= el.clientWidth && document.documentElement.scrollWidth <= innerWidth));
            const pathStages = details.first().locator('li[data-position]');
            const ordered = () => pathStages.evaluateAll(nodes => nodes.map(el => Number(el.dataset.position)));
            assert.deepEqual(await ordered(), [1, 3, 2, 0]);
            if (width === 1280 || width === 390 || width === 320) {
                await capture(page, 'rel019-after-' + width + '-' + direction + '-' + theme);
            }
            await select.focus();
            await page.keyboard.press('ArrowDown');
            assert.equal(await select.inputValue(), 'journey');
            assert.deepEqual(await stages.allTextContents(), journey);
            assert.deepEqual(await ordered(), [0, 1, 2, 3]);
            assert.equal(await details.first().getAttribute('open'), '', 'Keep disclosure state during order change');
            assert.deepEqual(await main.locator('.aw-readiness-action').evaluateAll(links => links.map(link => link.getAttribute('href'))), actions);
            if (width === 390) await capture(page, 'rel019-journey-390-rtl-dark');
            await page.keyboard.press('ArrowUp');
            assert.deepEqual(await stages.allTextContents(), priority);
            assert.equal(requests.length, count, 'Ordering and disclosure create no network requests');
            assert.deepEqual(unexpected, []);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    }
}

async function cases(browser, origin) {
    const {context, page, unexpected, errors} = await setup(browser, origin, 390, 'rtl', 'dark');
    try {
        for (const scenario of ['config', 'missing', 'stale', 'unknown', 'empty', 'error', 'flash']) {
            await seed(context, scenario);
            assert.equal((await page.goto(route + '?case=' + scenario)).status(), 200);
            await page.waitForLoadState('networkidle');
            const {main, stages, select} = markup(page);
            if (['config', 'missing', 'stale'].includes(scenario)) {
                assert.ok(await main.getByText('بررسی تنظیمات بدون اتصال زنده').isVisible());
                assert.ok(await main.getByText('بررسی زنده انجام نشد.').count());
                assert.ok(await main.locator('time').isVisible());
                assert.equal(await main.getByText('نتیجهٔ ثبت‌شدهٔ بررسی زنده').count(), 0);
                if (scenario === 'config') await capture(page, 'rel019-configuration-390-rtl-dark');
            } else if (scenario === 'unknown') {
                assert.ok(await main.getByText('منشأ نتیجه نامشخص است.').isVisible());
                assert.ok(await main.getByText('در انتظار تأیید').isVisible());
                assert.equal(await main.locator('.aw-checkline > .aw-status[data-state=unknown]').count(), 2);
            } else if (scenario === 'empty') {
                assert.ok(await main.getByText('هیچ مرحله‌ای در این نتیجه ثبت نشده است.').isVisible());
                assert.equal(await stages.count(), 0);
                assert.equal(await select.count(), 0);
            } else if (scenario === 'error') {
                assert.ok(await main.getByRole('alert').getByText('دریافت وضعیت آمادگی فروش ممکن نشد.').isVisible());
                assert.equal(await main.locator('time').count(), 0);
                assert.equal(await select.count(), 0);
                await capture(page, 'rel019-error-390-rtl-dark');
            } else {
                assert.ok(await main.getByRole('alert').getByText('بررسی زنده تکمیل نشد.').isVisible());
                assert.ok(await main.getByText('نتیجهٔ ثبت‌شدهٔ بررسی زنده').isVisible());
                await page.reload();
                assert.equal(await main.getByRole('alert').count(), 0, 'Existing flash appears once');
            }
        }
        assert.deepEqual(unexpected, []);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
}

async function contracts(browser, origin) {
    const {context, page} = await setup(browser, origin, 390, 'rtl', 'dark', false);
    try {
        const get = () => context.request.get(route, {maxRedirects: 0});
        const guest = await get();
        assert.equal(guest.status(), 303);
        assert.match(guest.headers().location, /^login\.php/);
        await seed(context, 'config', 'staff');
        assert.equal((await get()).status(), 403);
        const observed = await seed(context, 'recorded');
        assert.equal((await page.goto(route)).status(), 200);
        const {main, stages, select, form} = markup(page);
        assert.deepEqual(await stages.allTextContents(), priority);
        assert.equal(await select.isVisible(), false);
        assert.equal(await main.locator('time').getAttribute('datetime'), observed);
        assert.equal(await main.locator('.aw-readiness-action').count(), 6);

        const post = (values, headers = {}) => context.request.post(route, {form: values, headers, maxRedirects: 0});
        const _csrf = await form.locator('input[name="_csrf"]').inputValue();
        assert.equal((await post({action: 'check'})).status(), 403);
        assert.equal((await post({_csrf, action: 'check'}, {origin: 'http://example.invalid'})).status(), 403);
        assert.equal((await post({_csrf, action: 'unknown'})).status(), 400);

        // Submit only against the fixture's already-throttled session.
        const submission = page.waitForResponse(response => response.request().method() === 'POST');
        await form.getByRole('button', {name: 'بررسی زنده', exact: true}).click();
        const redirect = await submission;
        assert.equal(redirect.status(), 303);
        assert.equal(redirect.headers().location, 'readiness.php');
        assert.deepEqual(Object.fromEntries(new URLSearchParams(redirect.request().postData())), {_csrf, action: 'check'});
        await main.getByRole('alert').getByText('چند لحظه صبر کنید و دوباره بررسی کنید.').waitFor({state: 'visible'});
        assert.equal(await main.locator('time').getAttribute('datetime'), observed, 'Throttle preserves recorded result');
        await page.reload();
        assert.equal(await main.getByRole('alert').count(), 0);
    } finally {
        await context.close();
    }
}

async function benchmark(browser, origin) {
    const {context, page, requests} = await setup(browser, origin, 1280, 'rtl', 'light');
    try {
        await seed(context, 'many');
        await page.goto(route);
        await page.waitForLoadState('networkidle');
        const count = requests.length;
        const result = await markup(page).select.evaluate(select => {
            const values = [];
            for (let i = 0; i < 21; i++) {
                select.value = i % 2 === 0 ? 'journey' : 'priority';
                const start = performance.now();
                select.dispatchEvent(new Event('change'));
                // Include layout for this interaction.
                document.getElementById('aw-readiness-results').getBoundingClientRect();
                values.push(performance.now() - start);
            }
            values.sort((a, b) => a - b);
            return {median: values[10], lists: document.querySelectorAll('[data-readiness-steps]').length};
        });
        assert.equal(result.lists, 201);
        assert.equal(requests.length, count);
        console.log('200 paths: median Chromium DOM order update plus layout ' + result.median.toFixed(2) + ' ms.');
    } finally {
        await context.close();
    }
}

(async () => {
    const origin = originOf(process.argv[2]);
    const before = originOf(process.argv[3]);
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM_BIN || undefined});
    try {
        const contract = await baseline(browser, before);
        await explore(browser, origin, contract);
        await cases(browser, origin);
        await contracts(browser, origin);
        await benchmark(browser, origin);
        console.log('REL-019 Chromium readiness, safe POST, accessibility and zero-request ordering passed.');
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
