// Run against a test panel with an administrator's Playwright storage state.
const assert = require('node:assert/strict');
const { chromium } = require('playwright');

async function run() {
    const { FAOXIMA_TEST_PANEL_URL: baseURL, FAOXIMA_TEST_PANEL_STATE: storageState } = process.env;
    assert.ok(baseURL && storageState, 'Set FAOXIMA_TEST_PANEL_URL (ending in /panel/) and FAOXIMA_TEST_PANEL_STATE.');
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM_BIN || undefined});
    try {
        const page = await browser.newPage({baseURL, storageState, viewport: {width: 1280, height: 900}});
        const nav = page.locator('#panel-sidebar');
        const main = page.locator('#main-content');
        const group = name => nav.locator('summary').filter({hasText: name});
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));

        await page.goto('workspace.php');
        await group('مالی و پرداخت').click();
        assert.ok(await nav.locator('.panel-nav-children a[href="receipts.php"]').isVisible());
        await group('فروش و اشتراک‌ها').focus();
        await page.keyboard.press('Enter');
        assert.equal(await nav.locator('details[open]').count(), 1);
        assert.ok(await nav.locator('.panel-nav-children a[href="subscriptions.php"]').isVisible());

        const filter = main.getByRole('searchbox');
        await filter.fill('كد تخفیف');
        assert.equal(await main.locator('[data-tool-group]:visible').count(), 1);
        const pin = main.locator('[data-favorite="discounts.php"]');
        const initial = await pin.getAttribute('aria-pressed') === 'true';
        await pin.click();
        await page.reload();
        assert.equal(await nav.locator('.panel-favorites a[href="discounts.php"]').count(), initial ? 0 : 1);
        await filter.fill('تخفیف');
        await pin.click();
        await filter.fill('no-such-tool-12345');
        assert.equal(await main.locator('[data-tool-group]:visible').count(), 0);

        const search = page.locator('#hdrSearchInput');
        const cleanup = page.locator('#hdrSearchResults a[href="settings.php?section=schedule#cleanup-settings"]');
        await page.keyboard.press('Control+KeyK');
        assert.ok(await search.evaluate(node => node === document.activeElement));
        for (const term of ['حذف', 'پاك‌سازي', 'إنقضا']) {
            const response = page.waitForResponse(item => item.url().endsWith('index.php?ajax=search')
                && new URLSearchParams(item.request().postData()).get('q') === term);
            await search.fill(term);
            assert.ok((await response).ok());
            await cleanup.waitFor();
        }
        await search.press('Tab');
        assert.ok(await cleanup.evaluate(node => node === document.activeElement));
        await page.keyboard.press('Enter');
        await page.waitForURL('**/settings.php?section=schedule#cleanup-settings');
        assert.ok(await main.locator('#cleanup-settings').isVisible());

        await page.setViewportSize({width: 375, height: 812});
        await page.goto('workspace.php');
        const mobileSearch = page.locator('#hdrSearchMob');
        await mobileSearch.click();
        await search.fill('پاک سازی');
        await cleanup.click();
        await page.waitForURL('**/settings.php?section=schedule#cleanup-settings');
        assert.ok(await main.locator('#cleanup-settings').isVisible());
        await page.keyboard.press('Control+KeyK');
        assert.ok(await search.evaluate(node => node === document.activeElement));
        await page.keyboard.press('Escape');
        assert.ok(await mobileSearch.evaluate(node => node === document.activeElement));

        await page.goto('settings.php?section=app');
        const toggle = page.locator('#panel-menu-toggle');
        await toggle.click();
        assert.equal(await nav.getAttribute('aria-modal'), 'true');
        assert.equal(await nav.locator('details[open] a[aria-current="page"]').getAttribute('href'), 'settings.php');
        await nav.locator('[data-close-menu]').focus();
        await page.keyboard.press('Shift+Tab');
        assert.equal(await page.evaluate(() => document.activeElement.tagName), 'A');
        await page.keyboard.press('Tab');
        assert.ok(await nav.locator('[data-close-menu]').evaluate(node => node === document.activeElement));
        await page.keyboard.press('Escape');
        assert.ok(await toggle.evaluate(node => node === document.activeElement));
        for (const section of ['settings.php?section=app', 'finance.php?section=payments']) {
            await page.goto(section);
            const selector = main.locator('.panel-section-switch');
            assert.equal(await selector.evaluate(el => el.open), false);
            await selector.locator('summary').click();
            assert.ok(await selector.locator('a[aria-current="page"]').isVisible());
        }
        for (const width of [320, 360, 390, 768, 992, 993, 1024, 1440]) {
            await page.setViewportSize({width, height: 900});
            await page.goto('settings.php?section=reporting');
            await page.waitForFunction(() => document.getElementById('panel-menu-toggle').hasAttribute('aria-expanded'));
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `settings overflow at ${width}px`);
            assert.equal(await page.locator('.hdr-context__title').evaluate(el => getComputedStyle(el).textDecorationLine), 'none');
            if (width <= 992) {
                assert.ok((await main.boundingBox()).width >= width * .95, `unused mobile space at ${width}px`);
                assert.equal(await nav.evaluate(el => el.inert), true);
            } else {
                const [drawerRect, mainRect] = await Promise.all([nav.boundingBox(), main.boundingBox()]);
                assert.ok(mainRect.x + mainRect.width <= drawerRect.x + 1, `desktop content overlaps the sidebar at ${width}px`);
            }
        }
        await page.locator('#panel-menu-toggle').click();
        await page.waitForFunction(() => document.getElementById('main-content').getBoundingClientRect().width >= innerWidth * .95);
        assert.equal(await nav.evaluate(el => el.inert), true);

        for (const width of [320, 390, 768, 1024, 1440]) {
            await page.setViewportSize({width, height: 900});
            await page.goto('index.php');
            await main.getByRole('heading', {name: 'نمای کلی مدیریت'}).waitFor();
            const queues = main.locator('.dashboard-queue__disclosure');
            if (await queues.count()) {
                const emptyQueue = queues.locator('.dashboard-queue__item').first();
                assert.equal(await emptyQueue.isVisible(), false);
                await queues.locator('summary').click();
                assert.ok(await emptyQueue.isVisible());
            }
            assert.ok(await main.getByRole('link', {name: 'ابزارهای مدیریت', exact: true}).isVisible());
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `dashboard overflow at ${width}px`);
        }
        assert.deepEqual(errors, []);
        console.log('Admin navigation, favorites, keyboard drawer, settings, dashboard and widths 320–1440px passed.');
    } finally {
        await browser.close();
    }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
