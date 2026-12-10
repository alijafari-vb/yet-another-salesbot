const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('playwright');

const baseline = process.env.CORE019_BASE === '1';
const origin = 'http://127.0.0.1:' + (baseline ? 38192 : 38191);
const output = process.env.CORE019_SCREENSHOTS;
const numberRows = '#requestsTable tbody tr[data-detail-row]';
const modes = [
    { name: 'desktop-rtl-dark', width: 1280, height: 960, dir: 'rtl', theme: 'dark' },
    { name: 'mobile-rtl-light', width: 390, height: 844, dir: 'rtl', theme: 'light' },
    { name: 'desktop-ltr-light', width: 1280, height: 960, dir: 'ltr', theme: 'light' },
    { name: 'mobile-ltr-dark', width: 390, height: 844, dir: 'ltr', theme: 'dark' },
];

async function browserJourney(browser, mode) {
    const context = await browser.newContext({ viewport: { width: mode.width, height: mode.height } });
    try {
        await context.addInitScript(theme => localStorage.setItem('faoxima_theme', theme), mode.theme);
        let reviewUrl = '';
        await context.route('**/*', route => {
            const req = route.request();
            if (req.method() !== 'GET' || !req.url().startsWith(origin + '/')) {
                return route.abort();
            }
            if (new URL(req.url()).pathname === '/panel/refund_review.php') {
                reviewUrl = req.url();
                return route.fulfill({ contentType: 'text/plain', body: 'Synthetic review destination capture' });
            }
            return route.continue();
        });

        const anonymous = await context.request.get(origin + '/panel/cancelService.php', { maxRedirects: 0 });
        assert.equal(anonymous.status(), 303);
        for (const role of ['staff', 'seller']) {
            const forbidden = await context.request.get(origin + '/fixture-session?role=' + role);
            assert.equal(forbidden.status(), 403);
        }
        const page = await context.newPage();
        await page.goto(origin + '/fixture-session');
        await page.locator(numberRows).nth(4).waitFor();
        await page.waitForFunction(theme => document.documentElement.dataset.theme === theme, mode.theme);
        if (mode.dir === 'ltr') {
            await page.evaluate(() => { document.documentElement.dir = 'ltr'; });
        }
        const region = page.getByRole('region', { name: 'مسیرهای بررسی در این صفحه' });
        const row = id => page.locator(numberRows + `[data-detail-title=${JSON.stringify(id)}]`);
        const counts = () => region.locator('[data-review-count]').allTextContents();
        assert.equal(await page.locator(numberRows).count(), 5);
        assert.equal(await page.locator('input[name="ids[]"]').count(), 2);
        const master = page.locator('#check-all');
        if (await master.isVisible()) {
            await master.check();
            assert.equal(await page.locator('input[name="ids[]"]:checked').count(), 2);
            await master.uncheck();
        }
        if (!baseline) {
            assert.deepEqual(await counts(), ['۱', '۱', '۱', '۲', '۰']);
            assert.equal(await row('sms &/02').getByRole('link', { name: /تطبیق فوراپ/ }).count(), 1);
            assert.equal(await region.evaluate(el => el.scrollWidth <= el.clientWidth), true);
            await region.evaluate(el => el.scrollIntoView({ block: 'start' }));
        }
        await page.evaluate(() => document.fonts.ready);
        if (output) {
            await page.screenshot({ path: path.join(output, `${baseline ? 'base' : 'head'}-${mode.name}.png`), animations: 'disabled' });
        }

        await page.locator('.mdt-pager a[href$="p=2"]').first().click();
        await row('C8').waitFor();
        assert.match(await page.locator('.invoice-overview__main strong').innerText(), /۱۰/);
        if (!baseline) {
            assert.deepEqual(await counts(), ['۱', '۰', '۱', '۱', '۲']);
            assert.equal(await row('6').getByText('بررسی در ربات مدیر').count(), 1);
            assert.equal(await row('C8').getByText('بدون مسیر بررسی وب').count(), 1);
        }

        await page.goto(origin + '/panel/cancelService.php?type=receipt&q=404&status=wait&dfrom=1404%2F03%2F24&dto=1404%2F03%2F26&p=99');
        await row('manual &/09').waitFor();
        const target = baseline ? page.locator('.fx-filter-drawer') : region;
        if (baseline) await target.locator('summary').click();
        const shortcut = target.locator('a[href*="type=refund"][href*="status=wait"]').first();
        await shortcut.focus();
        assert.equal(await shortcut.evaluate(el => document.activeElement === el), true);
        await shortcut.press('Enter');
        await row('C10').waitFor();
        assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams), {
            q: '404', status: 'wait', dfrom: '1404/03/24', dto: '1404/03/26', type: 'refund',
        });
        if (!baseline) {
            assert.equal(await region.locator('a[aria-current="page"]').innerText(), 'استرداد اشتراک');
        }
        const review = row('C10').locator('a[href="refund_review.php?id=10"]');
        await review.focus();
        await review.press('Enter');
        await page.getByText('Synthetic review destination capture').waitFor();
        assert.equal(reviewUrl, origin + '/panel/refund_review.php?id=10');

        await page.goto(origin + '/panel/cancelService.php?q=fixture-absent');
        assert.equal(await page.locator(numberRows).count(), 0);
        if (!baseline) assert.deepEqual(await counts(), []);
        console.log(`${baseline ? 'base' : 'head'} ${mode.name} passed`);
    } finally {
        await context.close();
    }
}

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });
    try {
        for (const mode of modes) await browserJourney(browser, mode);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
