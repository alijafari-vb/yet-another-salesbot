'use strict';

const assert = require('node:assert/strict');
const {mkdir} = require('node:fs/promises');
const {join} = require('node:path');
const {chromium} = require('playwright');

const route = '/panel/maintenance.php';
const allNames = [
    'وضعیت روزانه', 'boundary clocks', 'claimed unknown', '<b>fixture-job</b>', 'ارسال پیام',
    'وضعیت روزانه', 'pending local', 'failed run', 'not in issue filter',
    ...Array.from({length: 6}, (_, i) => 'Earlier task ' + (i + 1)),
];
const issueNames = [
    'وضعیت روزانه', 'boundary clocks', 'ارسال پیام', 'failed run',
    ...Array.from({length: 11}, (_, i) => 'Earlier task ' + (i + 1)),
];

function fixtureOrigin(value) {
    const url = new URL(value);
    assert.ok(url.protocol === 'http:' && url.hostname === '127.0.0.1' && url.port && url.pathname === '/'
        && !url.search && !url.hash && !url.username && !url.password, 'Use only the disposable loopback fixture');
    return url.origin;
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

async function capture(page, name, section) {
    const folder = process.env.FAOXIMA_MAINTENANCE_SCREENSHOTS;
    if (!folder) return;
    await mkdir(folder, {recursive: true});
    await page.evaluate(async () => {
        await document.fonts.ready;
        window.scrollTo({top: 0, behavior: 'instant'});
    });
    if (section) {
        await section.evaluate(el => window.scrollTo({top: el.getBoundingClientRect().top + scrollY - 78, behavior: 'instant'}));
    }
    await page.screenshot({path: join(folder, name + '.png'), animations: 'disabled'});
}

function regions(page) {
    return {
        main: page.getByRole('main'),
        jobs: page.getByRole('region', {name: 'سوابق پردازشگرها'}),
        backups: page.getByRole('region', {name: 'تحویل نسخهٔ پشتیبان'}),
        issue: page.getByRole('link', {name: 'نیازمند پیگیری', exact: true}),
        all: page.getByRole('link', {name: 'همه', exact: true}),
    };
}

async function names(page) {
    const cells = page.locator('td[data-label="کار"]');
    await cells.first().waitFor({state: 'attached'});
    return cells.evaluateAll(nodes => nodes.map(cell => cell.firstChild.textContent.trim()));
}

async function links(page) {
    return page.getByRole('main').locator('a').evaluateAll(nodes => nodes.map(el => [el.getAttribute('href'), el.textContent.trim()]));
}

function xhr(requests) {
    return requests.filter(row => ['fetch', 'xhr'].includes(row[2])).map(row => row.slice(0, 2));
}

async function baseline(browser, origin) {
    const {context, page, unexpected, requests, errors} = await setup(browser, origin, 1280, 'rtl', 'light');
    try {
        await seed(context);
        await page.goto(route);
        await page.waitForLoadState('networkidle');
        assert.deepEqual(await names(page), allNames);
        const allLinks = await links(page);
        assert.deepEqual(xhr(requests), [['GET', '/panel/ad_api.php?action=modal']]);
        await capture(page, 'rel023-before-1280-rtl-light');
        await page.goto(route + '?view=issues');
        assert.deepEqual(await names(page), issueNames);
        const issueLinks = await links(page);
        assert.deepEqual(unexpected, []);
        assert.deepEqual(errors, []);
        return {allLinks, issueLinks};
    } finally {
        await context.close();
    }
}

async function layouts(browser, origin, before) {
    for (const [width, direction, theme] of [[1280, 'rtl', 'light'], [390, 'rtl', 'dark'], [320, 'ltr', 'light'], [1024, 'ltr', 'dark']]) {
        const {context, page, unexpected, requests, errors} = await setup(browser, origin, width, direction, theme);
        try {
            await seed(context);
            const response = await page.goto(route);
            assert.equal(response.status(), 200);
            assert.equal(response.headers()['cache-control'], 'no-store');
            await page.waitForLoadState('networkidle');
            assert.deepEqual(xhr(requests), [['GET', '/panel/ad_api.php?action=modal']]);
            assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [direction, theme]);
            const {main, jobs, backups, issue, all} = regions(page);
            assert.deepEqual(await names(page), allNames);
            assert.deepEqual(await links(page), before.allLinks);
            assert.equal(await all.getAttribute('aria-current'), 'page');
            assert.equal(await main.locator('.aw-page-title time').count(), 1);
            const observation = Date.parse(await main.locator('.aw-page-title time').getAttribute('datetime'));
            assert.ok(Number.isFinite(observation));
            assert.ok(await backups.getByText('تأیید بازیابی برای این سوابق در دست نیست.', {exact: false}).isVisible());
            assert.equal(await backups.locator('tbody tr').count(), 5);
            assert.deepEqual(await backups.locator('tbody .aw-status').allTextContents(),
                ['در صف ارسال', 'نامشخص', 'در حال ارسال', 'تحویل‌شده', 'جایگزین‌شده']);
            assert.equal(await page.locator('#maintenance-total').innerText(), '۲۴');
            assert.equal(await page.locator('#maintenance-shown').innerText(), '۱۵');
            assert.equal(await page.locator('#maintenance-expired').innerText(), '۱');
            const expired = jobs.locator('tr').filter({has: page.locator('[data-lease="expired"]')});
            assert.equal(await expired.locator('[data-job-state]').innerText(), 'در حال اجرا');
            const leaseTime = Date.parse(await expired.locator('[data-lease] time').getAttribute('datetime'));
            assert.ok(leaseTime < observation);
            assert.equal(await jobs.locator('[data-lease=unknown]').innerText(), 'مهلت نامشخص');
            assert.equal(await jobs.locator('[data-job-state=unknown]').innerText(), 'نامشخص');
            assert.equal(await jobs.locator('td b').count(), 0, 'Unknown fixture labels stay as text');
            assert.ok(await main.evaluate(el => el.scrollWidth <= el.clientWidth && document.documentElement.scrollWidth <= innerWidth));
            assert.ok(await main.locator('.aw-tabs a, .aw-page-title a, .aw-card__head a').evaluateAll(elements => elements.every(
                control => control.getBoundingClientRect().height >= 44)));
            if (width !== 1024) await capture(page, 'rel023-after-' + width + '-' + direction + '-' + theme);

            await all.focus();
            await page.keyboard.press('Tab');
            assert.ok(await issue.evaluate(el => el.matches(':focus-visible')));
            await Promise.all([page.waitForURL('**/panel/maintenance.php?view=issues'), page.keyboard.press('Enter')]);
            assert.equal(await issue.getAttribute('aria-current'), 'page');
            assert.deepEqual(await names(page), issueNames);
            assert.deepEqual(await links(page), before.issueLinks);
            assert.ok(await jobs.getByText('فهرست پیگیری از ساعت پایگاه داده استفاده می‌کند.', {exact: false}).isVisible());
            assert.equal(await page.locator('#maintenance-total').innerText(), '۱۹');
            assert.equal(await jobs.locator('tr').filter({hasText: 'boundary clocks'}).locator('[data-lease]').getAttribute('data-lease'), 'remaining');
            if (width === 390) await capture(page, 'rel023-issues-390-rtl-dark', jobs);
            await Promise.all([page.waitForURL('**/panel/maintenance.php?view=issues&p=2'),
                jobs.getByRole('link', {name: 'بعدی', exact: true}).click()]);
            assert.deepEqual(await names(page), ['Earlier task 12', 'Earlier task 13', 'Earlier task 14', 'Earlier task 15']);
            assert.equal(await page.locator('#maintenance-total').innerText(), '۱۹');
            assert.equal(await page.locator('#maintenance-shown').innerText(), '۴');
            assert.equal(await jobs.locator('[data-job-count=failed] dd').innerText(), '۴');
            if (width === 1280) await capture(page, 'rel023-issues-page-2-1280-rtl-light', jobs);
            assert.deepEqual(unexpected, []);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    }
}

async function failures(browser, origin) {
    const {context, page, unexpected, errors} = await setup(browser, origin, 390, 'rtl', 'dark');
    try {
        await seed(context);
        const {jobs, backups} = regions(page);
        for (const scenario of ['empty', 'count', 'job-list', 'history', 'backup-summary', 'backup-list']) {
            assert.equal((await page.goto(route + '?fixture=' + scenario)).status(), 200);
            if (scenario === 'empty') {
                assert.equal(await page.locator('#maintenance-total').innerText(), '۰');
                assert.equal(await page.locator('#maintenance-shown').innerText(), '۰');
                assert.ok(await jobs.getByText('موردی در این صفحه ثبت نشده است.').isVisible());
                assert.ok(await backups.getByText('هنوز هیچ رکوردی برای تحویل ثبت نشده است.').isVisible());
                assert.equal(await backups.locator('dd time').count(), 0);
                await capture(page, 'rel023-empty-390-rtl-dark');
            } else if (scenario === 'count') {
                assert.equal(await page.locator('#maintenance-total').innerText(), 'در دسترس نیست');
                assert.equal(await page.locator('#maintenance-shown').innerText(), '۱۵');
                assert.equal(await jobs.locator('.mdt-pager').count(), 0);
            } else if (scenario === 'job-list') {
                assert.equal(await page.locator('#maintenance-total').innerText(), '۲۴');
                assert.equal(await page.locator('#maintenance-shown').innerText(), 'در دسترس نیست');
                assert.ok(await jobs.getByText('سوابق اجرا در دسترس نیست.').isVisible());
            } else if (scenario === 'history') {
                assert.equal(await jobs.locator('tbody td[data-label="آخرین اجرای موفق"]').first().innerText(), 'در دسترس نیست');
                assert.equal(await jobs.locator('tbody tr').count(), 15);
            } else {
                assert.ok(await backups.getByText('سوابق تحویل در دسترس نیست.').isVisible());
                assert.equal(await backups.locator('dd time').count(), scenario === 'backup-list' ? 2 : 0);
                if (scenario === 'backup-list') await capture(page, 'rel023-partial-read-390-rtl-dark');
            }
        }
        assert.deepEqual(unexpected, []);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
}

async function access(browser, origin) {
    const {context, page, unexpected} = await setup(browser, origin, 390, 'rtl', 'dark', false);
    try {
        const guest = await context.request.get(route, {maxRedirects: 0});
        assert.equal(guest.status(), 303);
        assert.match(guest.headers().location, /^login\.php/);
        await seed(context, 'staff');
        assert.equal((await context.request.get(route, {maxRedirects: 0})).status(), 403);
        await seed(context);
        await page.goto(route);
        const {issue, jobs} = regions(page);
        await Promise.all([page.waitForURL('**/panel/maintenance.php?view=issues'), issue.click()]);
        assert.deepEqual(await names(page), issueNames);
        assert.equal(await jobs.locator('[data-lease=expired]').count(), 1);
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
        await failures(browser, origin);
        await access(browser, origin);
        console.log('REL-023 Chromium maintenance, original links, responsive keyboard navigation and partial-read cases passed.');
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
