const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('playwright');

const baseline = process.env.CORE024_BASE === '1';
const origin = 'http://127.0.0.1:' + (baseline ? 38226 : 38225);
const screenshots = process.env.CORE024_SCREENSHOTS;
const query = 'period=custom&from=2025-06-14&to=2025-06-16';
const sales = origin + '/panel/reports.php?tab=sales&group_by=product&kind=purchase&dimension=Fixture+%2B+%26+Plan&' + query;
const modes = [
    { name: 'desktop-rtl-dark', width: 1280, height: 960, dir: 'rtl', theme: 'dark' },
    { name: 'mobile-rtl-light', width: 390, height: 844, dir: 'rtl', theme: 'light' },
    { name: 'desktop-ltr-light', width: 1280, height: 960, dir: 'ltr', theme: 'light' },
    { name: 'mobile-ltr-dark', width: 390, height: 844, dir: 'ltr', theme: 'dark' },
];

async function journey(browser, mode) {
    const context = await browser.newContext({ viewport: { width: mode.width, height: mode.height } });
    try {
        await context.route('**/*', route =>
            route.request().method() === 'GET' && route.request().url().startsWith(origin + '/') ? route.continue() : route.abort());
        await context.addInitScript(({ theme, dir }) => {
            localStorage.setItem('faoxima_theme', theme);
            document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = dir; });
        }, mode);

        const anon = await context.request.get(origin + '/panel/reports.php', { maxRedirects: 0 });
        assert.equal(anon.status(), 303);
        for (const role of ['support', 'seller']) {
            const forbidden = await context.request.get(origin + '/fixture-session?role=' + role);
            assert.equal(forbidden.status(), 403);
        }
        const page = await context.newPage();
        await page.goto(origin + '/fixture-session');
        await page.goto(sales);
        await page.waitForFunction(theme => document.documentElement.dataset.theme === theme, mode.theme);
        const facts = page.locator('#report-summary');
        const records = page.locator('#report-records');
        const row = records.locator('tbody tr');
        assert.equal(await page.locator('.aw-metric').first().locator('strong').innerText(), '۲۵');
        if (!baseline) {
            assert.equal(await facts.locator('[data-context="group"]').innerText(), 'پلن');
            assert.equal(await facts.locator('[data-context="kind"]').innerText(), 'خرید اولیه');
            assert.equal(await facts.locator('[data-context="dimension"]').innerText(), 'Fixture + & Plan');
            assert.equal(await facts.evaluate(el => el.scrollWidth <= el.clientWidth), true);
        }
        const shot = async (label, target) => {
            if (!screenshots) return;
            await page.evaluate(() => document.fonts.ready);
            await target.evaluate(el => window.scrollTo(0, el.getBoundingClientRect().top + scrollY - 75));
            await page.screenshot({ path: path.join(screenshots, `${baseline ? 'base' : 'head'}-${mode.name}-${label}.png`), animations: 'disabled' });
        };
        await shot('summary', baseline ? page.locator('.aw-metrics') : facts);
        const drill = page.locator('.aw-metric').first();
        await drill.focus();
        await drill.press('Enter');
        await page.waitForURL(url => url.searchParams.get('view') === 'records');
        await row.first().waitFor();
        assert.equal(await row.count(), 20);
        const pageTwo = records.locator('.mdt-pager a[href*="p=2"]').first();
        await pageTwo.click();
        await page.waitForURL(url => url.searchParams.get('p') === '2');
        await row.first().waitFor();
        assert.equal(await row.count(), 5);
        assert.equal(await row.first().locator('a[href^="invoice.php"]').count(), 1);
        await shot('records', records);
        const back = baseline ? records.getByRole('link', { name: 'بستن جزئیات' }) : facts.getByRole('link', { name: 'بازگشت به خلاصهٔ گزارش' });
        await back.focus();
        assert.equal(await back.evaluate(el => el === document.activeElement), true);
        await back.press('Enter');
        await page.waitForURL(url => !url.searchParams.has('view') && !url.searchParams.has('p'));
        assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams), {
            tab: 'sales', kind: 'purchase', dimension: 'Fixture + & Plan', group_by: 'product',
            period: 'custom', from: '2025-06-14', to: '2025-06-16',
        });

        for (const tab of ['manual_sales', 'payments', 'wallet', 'users', 'activity', 'cohorts']) {
            await page.goto(origin + '/panel/reports.php?' + query + '&tab=' + tab);
            assert.equal(await page.locator('nav[aria-label="نوع گزارش"] a[aria-current="page"]').count(), 1);
            if (tab === 'cohorts') {
                assert.equal(await page.locator('main a[href*="download="], main a[href*="view=records"]').count(), 0);
                assert.equal(await page.locator('.aw-cohorts__table').count(), 1);
            } else {
                assert.ok(await page.locator('.aw-metric').count() >= 2);
            }
        }
        const denied = await page.goto(origin + '/panel/reports.php?tab=cohorts&view=records&' + query);
        assert.equal(denied.status(), 400);
        assert.equal(await page.locator('main a[href*="download="], main a[href*="view=records"]').count(), 0);

        await page.goto(origin + '/panel/reports.php?tab=manual_sales&fixture=unavailable&' + query);
        if (!baseline) {
            assert.equal(await page.getByText('منبع فروش دستی برای محاسبهٔ گزارش در دسترس نیست.').isVisible(), true);
            assert.deepEqual(await page.locator('.aw-metric strong bdi').allTextContents(), ['—', '—', '—']);
        }
        await page.goto(origin + '/panel/reports.php?tab=sales&dimension=Unknown&view=records&' + query);
        if (!baseline) {
            assert.equal(await page.getByText(/ردیفی در این نما ثبت نشده است/).isVisible(), true);
            assert.equal(await facts.locator('[data-report-return]').count(), 1);
        }
        await page.goto(origin + '/panel/reports.php?tab=activity&fixture=unavailable&' + query);
        assert.equal(await page.getByText('دریافت گزارش ممکن نشد. دوباره تلاش کنید.').isVisible(), true);
        console.log(`${baseline ? 'base' : 'head'} ${mode.name} passed`);
    } finally {
        await context.close();
    }
}

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });
    try {
        for (const mode of modes) await journey(browser, mode);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
