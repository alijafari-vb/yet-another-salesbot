const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('playwright');

const baseline = process.env.CORE023_BASE === '1';
const origin = 'http://127.0.0.1:' + (baseline ? 38224 : 38223);
const screenshots = process.env.CORE023_SCREENSHOTS;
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
        await context.addInitScript(theme => localStorage.setItem('faoxima_theme', theme), mode.theme);
        const anonymous = await context.request.get(origin + '/panel/discounts.php', { maxRedirects: 0 });
        assert.equal(anonymous.status(), 303);
        for (const role of ['support', 'seller']) {
            const forbidden = await context.request.get(origin + '/fixture-session?role=' + role);
            assert.equal(forbidden.status(), 403);
        }
        const page = await context.newPage();
        await page.goto(origin + '/fixture-session');
        await page.waitForFunction(theme => document.documentElement.dataset.theme === theme, mode.theme);
        if (mode.dir === 'ltr') await page.evaluate(() => { document.documentElement.dir = 'ltr'; });
        const discounts = page.locator('#discountsTable');
        const gifts = page.locator('#giftsTable');
        const ids = table => table.locator('tbody input[name="ids[]"]').evaluateAll(nodes => nodes.map(node => Number(node.value)));
        const box = table => table.locator('xpath=ancestor::div[contains(concat(" ", normalize-space(@class), " "), " invoice-results ")][1]');
        const high = [8, 7, 6, 5, 4], low = [3, 2, 1];
        assert.deepEqual(await ids(discounts), high);
        assert.deepEqual(await ids(gifts), high);
        if (!baseline) {
            assert.deepEqual(await box(discounts).locator('[data-code-count]').allTextContents(), ['۲', '۱', '۲']);
            assert.deepEqual(await box(gifts).locator('[data-code-count]').allTextContents(), ['۲', '۲', '۲']);
            const freeDate = gifts.locator('tr[data-detail-row]').nth(1).locator('.code-lifecycle');
            assert.match(await freeDate.innerText(), /بدون انقضا[\s\S]*بدون سقف[\s\S]*۰/);
            const unknown = gifts.locator('tr[data-detail-row]').nth(2).locator('.code-lifecycle');
            assert.equal(await unknown.locator('dd').filter({ hasText: 'نامشخص' }).count(), 3);
            const expired = discounts.locator('tr[data-detail-row]').first().locator('.code-lifecycle');
            assert.equal(await expired.getByText('انقضا گذشته').isVisible(), true);
            assert.equal(await expired.getByText('سقف پرشده').isVisible(), true);
            assert.match(await expired.locator('time').getAttribute('datetime'), /^2025-06-15T.*\+03:30$/);
        }
        await page.evaluate(() => document.fonts.ready);
        if (screenshots) {
            for (const [table, kind] of [[discounts, 'discount'], [gifts, 'gift']]) {
                await box(table).evaluate(el => {
                    const top = el.getBoundingClientRect().top + scrollY;
                    window.scrollTo(0, top - 75);
                });
                await page.screenshot({ path: path.join(screenshots, `${baseline ? 'base' : 'head'}-${mode.name}-${kind}.png`), animations: 'disabled' });
            }
        }

        const editButton = 'button[data-id="8"][onclick="editDiscount(this)"]';
        if (mode.width < 768) {
            await discounts.getByText('FIX-D-OLD', { exact: true }).click();
            await page.locator('#detail-sheet').locator(editButton).click();
        } else {
            const edit = discounts.locator(editButton);
            await edit.focus();
            await edit.press('Enter');
        }
        assert.equal(await page.locator('#ed_code').inputValue(), 'FIX-D-OLD');
        assert.equal(await page.locator('#ed_price').inputValue(), '25');
        await page.locator('#modal-edit-discount .modal-close').click();

        const dPager = page.locator('#bulk-scope-1 .mdt-pager');
        await dPager.locator('a[href*="p1=2"]').first().click();
        await page.waitForLoadState('domcontentloaded');
        assert.deepEqual(await ids(discounts), low);
        assert.deepEqual(await ids(gifts), high);
        await page.locator('#bulk-scope-2 .mdt-pager a[href*="p2=2"]').first().click();
        await page.waitForLoadState('domcontentloaded');
        assert.deepEqual(await ids(discounts), low);
        assert.deepEqual(await ids(gifts), low);

        if (!baseline) {
            const encoded = 'fixture+%26+target';
            await page.goto(origin + '/panel/discounts.php?p1=2&p2=2&q1=' + encoded + '&q2=' + encoded);
            const reset = page.getByRole('link', { name: 'بازنشانی فهرست تخفیف' });
            await reset.focus();
            assert.equal(await reset.evaluate(el => el === document.activeElement), true);
            await reset.press('Enter');
            await page.waitForURL(url => url.hash === '#discount-codes');
            await page.waitForLoadState('domcontentloaded');
            assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams), { q2: 'fixture & target', p2: '2' });
            assert.equal(new URL(page.url()).hash, '#discount-codes');
            assert.deepEqual(await ids(discounts), high);
            assert.deepEqual(await ids(gifts), low);
            await page.goto(origin + '/panel/discounts.php?p2=2&q2=' + encoded + '&q1=FIX-D-OLD&dfrom1=1404%2F03%2F24&dto1=1404%2F03%2F26');
            await page.getByRole('link', { name: 'بازنشانی فهرست هدیه' }).press('Enter');
            await page.waitForURL(url => url.hash === '#gift-codes');
            await page.waitForLoadState('domcontentloaded');
            assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams),
                { q1: 'FIX-D-OLD', dfrom1: '1404/03/24', dto1: '1404/03/26' });
            assert.deepEqual(await ids(discounts), [8]);
            assert.deepEqual(await ids(gifts), high);
        }
        await page.goto(origin + '/panel/discounts.php?q1=fixture-absent&q2=fixture-absent');
        assert.deepEqual(await ids(discounts), []);
        assert.deepEqual(await ids(gifts), []);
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
