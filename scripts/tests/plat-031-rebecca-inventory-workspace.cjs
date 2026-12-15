'use strict';

const assert = require('node:assert/strict');
const {mkdir} = require('node:fs/promises');
const {join} = require('node:path');
const {chromium} = require('playwright');

const entry = '/panel/rebecca_inventory.php';
const candidate = new URL(process.env.PLAT031_URL);
assert.equal(candidate.protocol, 'http:');
assert.equal(candidate.hostname, '127.0.0.1');
assert.ok(candidate.port && candidate.pathname === '/' && !candidate.search && !candidate.hash
    && !candidate.username && !candidate.password);
const origin = candidate.origin;
const screenshots = process.env.PLAT031_SCREENSHOTS;

async function open(browser, {width = 1280, dir = 'rtl', theme = 'dark', role = 'admin'} = {}) {
    const context = await browser.newContext({baseURL: origin, viewport: {width, height: 900}, reducedMotion: 'reduce', colorScheme: theme});
    const external = [];
    await context.route('**/*', route => {
        if (new URL(route.request().url()).origin === origin) return route.continue();
        external.push(route.request().url());
        return route.abort();
    });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.addInitScript(({dir, theme}) => {
        localStorage.setItem('faoxima_theme', theme);
        document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = dir; }, {once: true});
    }, {dir, theme});
    if (role !== 'guest') {
        const login = await page.request.get('/panel/fixture-login.php?role=' + role);
        assert.equal(login.status(), 204);
    }
    return {context, page, external, errors};
}

const cards = page => page.locator('.inventory-row');
const byName = (page, username) => cards(page).filter({has: page.getByRole('heading', {name: username, exact: true})});

async function capture(locator, name) {
    if (!screenshots) return;
    await mkdir(screenshots, {recursive: true});
    await locator.screenshot({path: join(screenshots, name + '.png'), animations: 'disabled'});
}

async function layouts(browser) {
    for (const [width, dir, theme] of [[320, 'rtl', 'dark'], [425, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
        const {page, context, external, errors} = await open(browser, {width, dir, theme});
        try {
            const response = await page.goto(entry + '?panel=main');
            assert.equal(response.status(), 200);
            assert.equal(response.headers()['x-inventory-binding-reads'], '2');
            assert.doesNotMatch(await response.text(), /fixture-only|private-fixture|synthetic-private/);
            assert.equal(await cards(page).count(), 25);
            assert.equal(await byName(page, 'alpha-manual').locator('.inventory-id').textContent(), '9007199254740993');
            assert.match(await byName(page, 'gamma-both').innerText(), /اتصال مشترک تأییدشده/);
            assert.match(await byName(page, 'delta-conflict').innerText(), /اتصال مبهم یا متعارض/);
            assert.equal(await byName(page, 'delta-conflict').getByRole('button').count(), 0);
            const filter = page.getByRole('button', {name: /^وضعیت اتصال در این صفحه،/});
            const submit = page.getByRole('button', {name: 'نمایش حساب‌ها'});
            await filter.focus();
            await page.keyboard.press('ArrowDown');
            await page.keyboard.press('ArrowDown');
            await page.keyboard.press('Enter');
            assert.equal(await page.locator('#inventory-filter').inputValue(), 'manual');
            await page.keyboard.press('Tab');
            assert.equal(await submit.evaluate(button => button === document.activeElement && button.matches(':focus-visible')
                && button.getBoundingClientRect().height >= 44), true);
            await Promise.all([page.waitForURL(url => url.searchParams.get('filter') === 'manual'), page.keyboard.press('Enter')]);
            assert.deepEqual(await cards(page).getByRole('heading').allTextContents(), ['alpha-manual', 'mike-mirror']);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
            assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [dir, theme]);
            await capture(page.locator('.inventory'), `inventory-${width}-${dir}-${theme}`);

            await page.getByRole('link', {name: 'بعدی', exact: true}).click();
            assert.equal(new URL(page.url()).searchParams.get('p'), '1');
            assert.equal(new URL(page.url()).searchParams.get('filter'), 'manual');
            assert.deepEqual(await cards(page).getByRole('heading').allTextContents(), ['zulu-staged']);
            assert.equal(await page.getByRole('link', {name: 'بعدی', exact: true}).count(), 0);
            const detail = await byName(page, 'zulu-staged').getByRole('link', {name: 'بازبینی هویت و عملیات محلی'}).getAttribute('href');
            assert.equal(detail, entry.split('/').pop() + '?view=claims&panel=main&claim_id=90');
            await page.getByRole('link', {name: 'سوابق هویت', exact: true}).click();
            const exact = page.getByLabel('مرجع دقیق سفارش');
            await exact.fill('2000000000000001');
            await Promise.all([page.waitForURL(url => url.searchParams.has('reference')), exact.press('Enter')]);
            assert.match(await page.getByRole('heading', {name: /سوابق هویت ربکای آزمایشی/}).innerText(), /سوابق هویت/);
            assert.match(await page.locator('main').innerText(), /18446744073709551615/);
            assert.match(await page.locator('[data-effect="order_renewal"]').innerText(), /تعیین تکلیف نشده/);
            assert.match(await page.locator('[data-effect="rename"]').innerText(), /تعیین تکلیف نشده/);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
            await capture(page.locator('.inventory'), `claims-order-${width}-${dir}-${theme}`);
            assert.deepEqual(external, []);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    }
}

async function accessAndReview(browser) {
    for (const [role, code] of [['guest', 303], ['support', 403], ['seller', 403]]) {
        const {page, context} = await open(browser, {role});
        try {
            for (const search of ['?panel=main', '?panel=main&view=claims&claim_id=9007199254740993']) {
                const response = await page.request.get(entry + search, {maxRedirects: 0});
                assert.equal(response.status(), code);
                assert.equal(response.headers()['x-inventory-catalog-reads'], '0');
                assert.equal(response.headers()['x-inventory-claim-reads'], '0');
            }
        } finally {
            await context.close();
        }
    }

    const fresh = await open(browser, {width: 425});
    const {page, context, external, errors} = fresh;
    const foreign = await open(browser, {role: 'owner'});
    try {
        await page.goto(entry + '?panel=main');
        const noCsrf = await page.request.post(entry + '?panel=main', {
            form: {_action: 'preview', id: '7', username: 'golf-unbound'}, maxRedirects: 0, headers: {origin},
        });
        assert.equal(noCsrf.status(), 403);
        assert.equal(noCsrf.headers()['x-inventory-catalog-reads'], '0');

        const row = byName(page, 'golf-unbound');
        const token = await row.locator('input[name="_csrf"]').inputValue();
        const review = row.getByRole('button', {name: 'بازبینی ثبت', exact: true});
        await review.focus();
        await Promise.all([page.waitForURL(url => url.searchParams.has('review')), page.keyboard.press('Enter')]);
        assert.match(await page.getByRole('heading', {name: 'بازبینی ثبت بدون هزینه'}).innerText(), /بازبینی/);
        assert.match(await page.locator('main').innerText(), /جدایی این حساب.*قابل اثبات نیست/);
        assert.equal(await page.getByRole('button', {name: 'ثبت بدون هزینه', exact: true}).isDisabled(), true);
        assert.equal((await foreign.page.request.get(page.url())).status(), 409);
        await capture(page.locator('.inventory'), 'review-blocked');

        const responses = await Promise.all([1, 2].map(() => page.request.post(entry + '?panel=main', {
            form: {_csrf: token, _action: 'confirm', id: '7'}, headers: {origin},
        })));
        assert.deepEqual(responses.map(response => response.status()), [409, 409]);
        assert.deepEqual(responses.map(response => response.headers()['x-inventory-catalog-reads']), ['0', '0']);

        const stale = await page.request.post(entry + '?panel=main', {form: {
            _csrf: token, _action: 'preview', id: '7', username: 'stale-fixture',
        }, headers: {origin}});
        assert.equal(stale.status(), 409);
        assert.match(await stale.text(), /نام حساب از زمان نمایش فهرست تغییر کرده است/);
        await page.getByRole('link', {name: 'بازگشت به فهرست'}).click();

        const empty = await page.goto(entry + '?panel=empty');
        assert.equal(empty.status(), 200);
        assert.match(await page.locator('main').innerText(), /حسابی از ربکا دریافت نشد/);
        assert.equal(await cards(page).count(), 0);
        const unavailable = await page.goto(entry + '?panel=unavailable');
        assert.equal(unavailable.status(), 503);
        assert.match(await page.getByRole('alert').innerText(), /خواندن فهرست از ربکا ممکن نشد/);
        assert.doesNotMatch(await unavailable.text(), /synthetic-private/);
        assert.equal(await page.getByRole('link', {name: 'تلاش دوباره'}).count(), 1);
        assert.deepEqual(external, []);
        assert.deepEqual(errors, []);
    } finally {
        await Promise.all([context.close(), foreign.context.close()]);
    }
}

async function reconcile(browser) {
    const {page, context, external, errors} = await open(browser, {width: 425, dir: 'rtl'});
    try {
        await page.goto(entry + '?panel=main');
        assert.equal(await page.getByRole('navigation', {name: 'مسیر فروش و تطبیق'})
            .getByRole('link', {name: 'دفتر اشخاص'}).getAttribute('href'), 'manual_sales_people.php');
        const search = page.getByLabel('شناسهٔ دقیق حساب در موقعیت انتخاب‌شده');
        await search.fill('9007199254740993');
        await Promise.all([page.waitForURL(url => url.searchParams.has('account')), search.press('Enter')]);
        assert.match(await page.getByRole('heading', {name: 'جزئیات شناسهٔ حساب'}).innerText(), /جزئیات/);
        assert.equal(await page.locator('main .inventory-id').innerText(), '9007199254740993');
        const evidence = page.getByRole('link', {name: 'بازبینی هویت و عملیات محلی'});
        await evidence.focus();
        await Promise.all([page.waitForURL(url => url.searchParams.has('claim_id')), page.keyboard.press('Enter')]);
        assert.equal(new URL(page.url()).searchParams.get('claim_id'), '9007199254740993');
        assert.equal(await page.getByRole('link', {name: /بازبینی سفارش 2000000000000001/}).count(), 1);
        await page.goBack();
        await capture(page.locator('.inventory'), 'exact-detail');
        await page.getByRole('link', {name: 'بازگشت به فهرست'}).click();
        await page.getByRole('link', {name: 'شواهد محلی', exact: true}).click();
        assert.match(await page.getByRole('heading', {name: /شواهد محلی ربکای آزمایشی/}).innerText(), /شواهد محلی/);
        const count = await cards(page).count();
        assert.ok(count > 0 && count <= 25);
        const invoices = await page.goto(entry + '?panel=main&view=local&source=invoice&filter=unverified');
        assert.equal(invoices.status(), 200);
        assert.equal(invoices.headers()['x-inventory-catalog-reads'], '1');
        const legacy = cards(page).filter({hasText: 'old-01'});
        assert.match(await legacy.innerText(), /شناسه یا شواهد محلی تأیید نشده/);
        const legacyReview = legacy.getByRole('link', {name: 'بازبینی سفارش محلی'});
        assert.equal(await legacy.getByRole('link').count(), 1);
        await Promise.all([page.waitForURL(url => url.searchParams.get('reference') === 'old-01'), legacyReview.click()]);
        assert.match(await page.locator('main').innerText(), /سابقهٔ قدیمی بدون ثبت هویت قابل تطبیق/);
        assert.equal(await page.getByRole('link', {name: 'سفارش ثبت‌شدهٔ ربات'}).getAttribute('href'), 'invoice.php?q=order%3Aold-01');
        await page.goBack();
        await capture(page.locator('.inventory'), 'local-unverified');
        await page.getByRole('link', {name: 'بعدی', exact: true}).click();
        assert.equal(await cards(page).count(), 7);
        assert.equal(new URL(page.url()).searchParams.get('filter'), 'unverified');
        const missing = await page.goto(entry + '?panel=main&account=900');
        assert.equal(missing.status(), 404);
        assert.equal(await page.getByRole('heading', {name: 'حساب در ربکا یافت نشد'}).count(), 1);
        assert.equal(await page.getByRole('alert').count(), 0);
        const ambiguous = await page.goto(entry + '?panel=main&account=901');
        assert.equal(ambiguous.status(), 503);
        assert.equal(await page.getByRole('alert').count(), 1);
        const claims = await page.goto(entry + '?panel=main&view=claims');
        assert.equal(claims.headers()['x-inventory-claim-reads'], '1');
        assert.equal(claims.headers()['x-inventory-schema-writes'], '0');
        assert.equal(await cards(page).count(), 25);
        await page.getByRole('button', {name: /^وضعیت ثبت هویت،/}).click();
        await page.getByRole('option', {name: 'نیازمند بازبینی', exact: true}).click();
        await page.getByRole('button', {name: 'نمایش سوابق'}).click();
        await page.getByRole('link', {name: 'بعدی', exact: true}).click();
        assert.equal(new URL(page.url()).searchParams.get('filter'), 'review');
        assert.equal(await cards(page).count(), 1);
        const claim = page.getByLabel('شناسهٔ دقیق حساب در سوابق هویت');
        await claim.fill('9007199254740993');
        await Promise.all([page.waitForURL(url => url.searchParams.has('claim_id')), claim.press('Enter')]);
        assert.match(await cards(page).innerText(), /تأیید ثبت‌شده.*تطبیق با ثبت محلی/s);
        assert.equal(await cards(page).locator('.inventory-id').innerText(), '9007199254740993');
        assert.equal(await page.getByRole('button', {name: 'ثبت بدون هزینه', exact: true}).count(), 0);
        await page.getByRole('link', {name: 'بازخوانی در ربکا'}).click();
        assert.equal(new URL(page.url()).searchParams.get('account'), '9007199254740993');
        assert.match(await page.getByRole('heading', {name: 'جزئیات شناسهٔ حساب'}).innerText(), /جزئیات/);

        await page.goto(entry + '?panel=main&view=claims&reference=2000000000000001');
        const people = page.locator('section.inventory-detail').filter({has: page.getByRole('heading', {name: 'شواهد دفتر اشخاص'})});
        assert.match(await people.innerText(), /شخص فعلی اشتراک.*بدهکار تاریخی سفارش/s);
        const paths = await people.getByRole('link').evaluateAll(links => links.map(link => link.getAttribute('href')));
        assert.equal(paths.length, 2);
        assert.match(paths[0], /^manual_sales_people\.php\?person=[a-f0-9]{16}$/);
        assert.match(paths[1], /^manual_sales_people\.php\?person=[a-f0-9]{16}&order=2000000000000001$/);
        assert.notEqual(new URL(paths[0], origin).searchParams.get('person'), new URL(paths[1], origin).searchParams.get('person'));
        const exactOrderRef = '20000000000000aa';
        await page.goto(entry + '?view=claims&panel=main&claim_id=9223372036854775807');
        await page.getByRole('link', {name: new RegExp('بازبینی سفارش ' + exactOrderRef)}).click();
        assert.match(await page.locator('[data-effect="manual_payment"]').innerText(), /دریافت ثبت‌شده.*دریافت ابطال‌شده/s);
        await people.getByRole('link').nth(1).click();
        assert.equal(new URL(page.url()).searchParams.get('order'), exactOrderRef);
        await page.getByRole('link', {name: 'بازبینی هویت و عملیات ربکا'}).click();
        assert.equal(new URL(page.url()).searchParams.get('reference'), exactOrderRef);
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
        await capture(page.locator('.inventory'), 'historical-reconciliation');
        const other = await page.goto(entry + '?panel=other&view=claims&reference=2000000000000001');
        assert.equal(other.status(), 200);
        assert.match(await page.locator('main').innerText(), /مرجع با موقعیت انتخاب‌شده منطبق نیست/);
        assert.doesNotMatch(await other.text(), /18446744073709551615|manual_sales_people\.php\?person/);
        assert.deepEqual(external, []);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
}

async function delivery(browser, width, dir, theme) {
    const {page, context, external, errors} = await open(browser, {width, dir, theme});
    try {
        for (const [id, verified] of [['1000000000000190', true], ['1000000000000191', false]]) {
            await page.goto(origin + '/panel/manual_sales.php?subscription=' + id);
            await Promise.all([
                page.waitForURL(url => url.searchParams.get('delivery') === '1'),
                page.getByRole('link', {name: /لینک و QR/}).press('Enter'),
            ]);
            const delivery = page.locator('#delivery');
            await delivery.waitFor();
            if (verified) {
                assert.match(await delivery.locator('#subscription-url').inputValue(), /\/verified-fresh$/);
            } else {
                assert.match(await delivery.innerText(), /لینک فعلی اشتراک در دسترس نیست/);
                assert.equal(await delivery.locator('input, img, [data-copy-subscription]').count(), 0);
                assert.doesNotMatch(await page.content(), /saved-191/);
            }
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
        }
        assert.deepEqual(external, []);
        assert.deepEqual(errors, []);
    } finally { await context.close(); }
}

(async () => {
    const browser = await chromium.launch(process.env.CHROMIUM_BIN ? {executablePath: process.env.CHROMIUM_BIN} : {});
    try {
        await layouts(browser);
        await accessAndReview(browser);
        await reconcile(browser);
        await delivery(browser, 320, 'rtl', 'dark');
        await delivery(browser, 1280, 'ltr', 'light');
        console.log('PLAT-031/032/036 Chromium passed four layouts, exact ID and order searches, pending effects, historical dossier navigation, role/CSRF, refusal and distinct read failures.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
