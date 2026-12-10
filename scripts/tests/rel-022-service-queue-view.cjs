'use strict';

const assert = require('node:assert/strict');
const {mkdir} = require('node:fs/promises');
const {join} = require('node:path');
const {chromium} = require('playwright');

const route = '/panel/service.php';
const term = 'موج & + # <نمونه>';
const filters = {q: term, status: 'extend_user', dpreset: '1w'};
const first = ['#18', '#17', '#16', '#FXM-15', '#14'];
const open = ['#16', '#FXM-15', '#13', '#FXT-12', '#8'];

function fixtureOrigin(value) {
    const url = new URL(value);
    assert.ok(url.protocol === 'http:' && url.hostname === '127.0.0.1' && url.port && url.pathname === '/'
        && !url.search && !url.hash && !url.username && !url.password, 'Use the disposable loopback fixture');
    return url.origin;
}

function looksLike(url, params) {
    assert.equal(url.pathname, route);
    assert.deepEqual(Object.fromEntries(url.searchParams), params);
}

async function setup(browser, baseURL, width, direction, theme, javaScriptEnabled = true) {
    const context = await browser.newContext({
        baseURL, viewport: {width, height: 900}, colorScheme: theme, reducedMotion: 'reduce', javaScriptEnabled,
    });
    const unexpected = [];
    await context.route('**/*', request => {
        const input = request.request();
        const url = new URL(input.url());
        if (url.origin === baseURL && input.method() === 'GET') return request.continue();
        unexpected.push([input.method(), url.origin]);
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

async function seed(context, role = 'admin') {
    assert.equal((await context.request.get('/fixture-session', {params: {role}})).status(), 204);
}

async function capture(page, name) {
    const folder = process.env.FAOXIMA_QUEUE_SCREENSHOTS;
    if (!folder) return;
    await mkdir(folder, {recursive: true});
    await page.evaluate(async () => {
        await document.fonts.ready;
        window.scrollTo({top: 0, behavior: 'instant'});
    });
    await page.screenshot({path: join(folder, name + '.png'), animations: 'disabled', fullPage: true});
}

function views(page) {
    const tabs = page.getByRole('navigation', {name: 'دامنهٔ عملیات', exact: true});
    return {
        all: tabs.getByRole('link', {name: 'همهٔ عملیات', exact: true}),
        open: tabs.getByRole('link', {name: 'عملیات معلق', exact: true}),
    };
}

async function rowRefs(page) {
    const rows = page.locator('#servicesTable tbody .invoice-reference');
    await rows.first().waitFor({state: 'attached'});
    return rows.allTextContents();
}

function noExtraRequests(requests) {
    assert.deepEqual(requests.filter(row => ['fetch', 'xhr'].includes(row[2])).map(row => row.slice(0, 2)),
        [['GET', '/panel/ad_api.php?action=modal']]);
}

async function stateCounts(page) {
    return page.locator('[data-overview-group]').evaluateAll(nodes => Object.fromEntries(nodes.map(el => [
        el.dataset.overviewGroup, el.querySelector('dd').textContent.trim(),
    ])));
}

async function typeCounts(page) {
    return page.locator('[aria-labelledby="service-queue-types"] > div').evaluateAll(nodes => Object.fromEntries(nodes.map(el => [
        el.querySelector('dt').textContent.trim(), el.querySelector('dd').textContent.trim(),
    ])));
}

async function formContracts(page) {
    return page.locator('#main-content form[method=post i]').evaluateAll(forms => forms.map(form => ({
        id: form.id, method: form.getAttribute('method'), action: form.getAttribute('action'), onsubmit: form.getAttribute('onsubmit'),
        controls: Array.from(form.elements, el => ({
            tag: el.tagName, type: el.type, name: el.name, value: el.name === '_csrf' ? Boolean(el.value) : el.value,
            form: el.getAttribute('form'), onclick: el.getAttribute('onclick'),
        })),
    })));
}

async function operationLinks(page) {
    return page.locator('#servicesTable tbody a, [aria-label="خرید و عملیات اشتراک"] a:not([href="service.php"]):not([href="service.php?state=open"])')
        .evaluateAll(links => links.map(el => [el.getAttribute('href'), el.textContent.trim()]));
}

async function baseline(browser, origin) {
    const {context, page, unexpected, errors, requests} = await setup(browser, origin, 1280, 'rtl', 'light');
    try {
        await seed(context);
        await page.goto(route);
        await page.waitForLoadState('networkidle');
        assert.deepEqual(await rowRefs(page), first);
        noExtraRequests(requests);
        assert.deepEqual(unexpected, []);
        assert.deepEqual(errors, []);
        await capture(page, 'rel022-before-1280-rtl-light');
        const result = {allForms: await formContracts(page), allLinks: await operationLinks(page)};
        await page.goto(route + '?state=open&status=transfertouser');
        result.filteredForms = await formContracts(page);
        result.filteredLinks = await operationLinks(page);
        assert.ok(result.filteredForms.find(form => form.id === 'fx-filter-delete-form'));
        return result;
    } finally {
        await context.close();
    }
}

async function layouts(browser, origin, before) {
    for (const [width, direction, theme] of [[1280, 'rtl', 'light'], [390, 'rtl', 'dark'], [320, 'ltr', 'light'], [1024, 'ltr', 'dark']]) {
        const {context, page, unexpected, errors, requests} = await setup(browser, origin, width, direction, theme);
        try {
            await seed(context);
            const response = await page.goto(route);
            assert.equal(response.status(), 200);
            assert.match(response.headers()['cache-control'], /no-store/);
            await page.waitForLoadState('networkidle');
            noExtraRequests(requests);
            assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [direction, theme]);
            assert.deepEqual(await rowRefs(page), first);
            assert.deepEqual(await formContracts(page), before.allForms, 'CSRF, bulk delete and reconciliation markup remain exact');
            assert.deepEqual(await operationLinks(page), before.allLinks);
            assert.equal(await page.locator('#service-queue-total').innerText(), '۱۸');
            assert.deepEqual(await stateCounts(page), {processing: '۱', review: '۱', paid: '۱', completed: '۱', failed: '۰', unknown: '۱'});
            assert.deepEqual(await typeCounts(page), {'تمدید اشتراک': '۳', 'تغییر موقعیت': '۱', '<b>fixture-type</b>': '۱'});
            const {all, open: openLink} = views(page);
            assert.equal(await all.getAttribute('aria-current'), 'page');
            assert.equal(await openLink.getAttribute('aria-current'), null);
            assert.ok(await page.locator('#service-queue .fx-ops-tabs a').evaluateAll(nodes => nodes.every(el => el.getBoundingClientRect().height >= 44)));
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
            assert.ok(await page.locator('.fx-service-queue').evaluateAll(nodes => nodes.every(el => el.scrollWidth <= el.clientWidth)));
            if (width !== 1024) await capture(page, 'rel022-after-' + width + '-' + direction + '-' + theme);

            await all.focus();
            await page.keyboard.press('Tab');
            assert.ok(await openLink.evaluate(el => el.matches(':focus-visible')));
            await Promise.all([page.waitForURL('**/panel/service.php?state=open'), page.keyboard.press('Enter')]);
            assert.equal(await openLink.getAttribute('aria-current'), 'page');
            assert.deepEqual(await rowRefs(page), open);
            assert.deepEqual(await stateCounts(page), {processing: '۴', review: '۱', paid: '۰', completed: '۰', failed: '۰', unknown: '۰'});
            const drawer = page.locator('.fx-filter-drawer');
            await drawer.locator('summary').focus();
            await page.keyboard.press('Enter');
            assert.equal(await drawer.getAttribute('open'), '');
            assert.ok(await drawer.locator('input[name=q]').isVisible());
            assert.equal(await drawer.locator('input[name=state]').first().inputValue(), 'open');
            if (width === 390) await capture(page, 'rel022-open-390-rtl-dark');

            await page.goto(route + '?state=open&status=transfertouser');
            assert.deepEqual(await formContracts(page), before.filteredForms, 'Filtered deletion and transfer form markup remain exact');
            assert.deepEqual(await operationLinks(page), before.filteredLinks);
            assert.deepEqual(unexpected, []);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    }
}

async function navigation(browser, origin) {
    const {context, page, unexpected, errors} = await setup(browser, origin, 390, 'rtl', 'dark');
    try {
        await seed(context);
        const initial = new URLSearchParams({...filters, p: '2', dfrom: 'ignored'});
        await page.goto(route + '?' + initial);
        const {all, open: openLink} = views(page);
        await openLink.click();
        looksLike(new URL(page.url()), {...filters, state: 'open'});
        assert.deepEqual(await rowRefs(page), ['#16', '#13', '#8', '#6', '#5']);
        assert.equal(await page.locator('#service-queue-total').innerText(), '۷');
        const details = page.locator('.fx-service-queue__context');
        assert.ok(await details.getByText(term, {exact: true}).isVisible());
        assert.ok(await details.getByText('۱ هفته اخیر', {exact: true}).isVisible());
        await page.getByRole('link', {name: 'بعدی', exact: true}).click();
        looksLike(new URL(page.url()), {...filters, state: 'open', p: '2'});
        assert.deepEqual(await rowRefs(page), ['#4', '#3']);
        assert.deepEqual(await typeCounts(page), {'تمدید اشتراک': '۲'});
        await capture(page, 'rel022-filtered-page-2-390-rtl-dark');
        await all.click();
        looksLike(new URL(page.url()), filters);
        assert.deepEqual(await rowRefs(page), ['#17', '#16', '#13', '#9', '#8']);

        for (const q of ['https://fixture.invalid/sub/example', '600f383a-dc8b-4181-a558-a552246d4960']) {
            await page.goto(route + '?' + new URLSearchParams({...filters, q}));
            assert.ok(await details.getByText('هنگام تغییر نما پاک می‌شود.').isVisible());
            looksLike(new URL(await openLink.getAttribute('href'), origin + route), {status: 'extend_user', dpreset: '1w', state: 'open'});
            assert.equal(await page.locator('#order-overview nav').count(), 0);
        }

        await page.goto(route + '?status=extend_user&state=open&ddays=7&dpreset=1m&dfrom=ignored');
        looksLike(new URL(await all.getAttribute('href'), origin + route), {status: 'extend_user', ddays: '7'});
        await page.getByRole('link', {name: 'پاک‌کردن فیلترها', exact: true}).click();
        looksLike(new URL(page.url()), {state: 'open'});
        await page.goto(route + '?status=extend_user&dpreset=1w&dfrom=1405%2F09%2F01&dto=1405%2F09%2F21');
        looksLike(new URL(await openLink.getAttribute('href'), origin + route), {status: 'extend_user', dfrom: '1405/09/01', dto: '1405/09/21', state: 'open'});
        await page.goto(route + '?q=absent&status=transfertouser&state=open');
        assert.ok(await page.getByText('هیچ عملیاتی با این نما و فیلترها پیدا نشد.', {exact: false}).isVisible());
        assert.equal(await page.locator('#service-queue-total').innerText(), '۰');
        assert.deepEqual(await typeCounts(page), {});
        await capture(page, 'rel022-empty-390-rtl-dark');
        assert.deepEqual(unexpected, []);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
}

async function roles(browser, origin) {
    const {context, page, unexpected} = await setup(browser, origin, 390, 'rtl', 'dark', false);
    try {
        const guest = await context.request.get(route, {maxRedirects: 0});
        assert.equal(guest.status(), 303);
        assert.match(guest.headers().location, /^login\.php/);
        await seed(context, 'staff');
        assert.equal((await page.goto(route + '?state=open')).status(), 200);
        assert.deepEqual(await rowRefs(page), open);
        assert.equal(await page.locator('#servicesTable button[form=reconcileMove], #servicesTable input[name="ids[]"]').count(), 0);
        assert.equal(await page.locator('#servicesTable a[href^="subscriptions.php"]').count(), 0);
        await views(page).all.click();
        assert.equal(await views(page).all.getAttribute('aria-current'), 'page');
        assert.deepEqual(await rowRefs(page), first);
        assert.deepEqual(unexpected, []);
    } finally {
        await context.close();
    }
}

(async () => {
    const origin = fixtureOrigin(process.argv[2]);
    const before = fixtureOrigin(process.argv[3]);
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM_BIN || undefined});
    try {
        const original = await baseline(browser, before);
        await layouts(browser, origin, original);
        await navigation(browser, origin);
        await roles(browser, origin);
        console.log('REL-022 Chromium queue navigation, pagination, responsive views, role gates and unchanged form markup passed.');
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
