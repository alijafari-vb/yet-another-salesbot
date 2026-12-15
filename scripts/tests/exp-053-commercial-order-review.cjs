'use strict';

const assert = require('node:assert/strict');
const {chromium, expect} = require('@playwright/test');

const [, , origin] = process.argv;
const overview = '/panel/commercial_overview.php';
const exact = overview + '?owner=12001&checkout=fixture-mixed&invoice=invoice-mixed';
const layouts = [[320, 'rtl', 'dark'], [390, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']];
assert.match(origin ?? '', /^http:\/\/127\.0\.0\.1:[0-9]+$/);

async function reviewLayout(browser, width, direction, theme) {
    const context = await browser.newContext({baseURL: origin, viewport: {width, height: 900}});
    try {
        const page = await context.newPage();
        const requests = [];
        page.on('request', request => { requests.push([request.method(), request.url()]); });
        await context.route('**/*', route => route.request().url().startsWith(origin + '/') ? route.continue() : route.abort());
        await page.addInitScript(({theme, direction}) => {
            localStorage.setItem('faoxima_theme', theme);
            document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = direction; });
        }, {theme, direction});
        assert.equal((await context.request.get('/fixture-login?role=admin')).status(), 204);

        await page.goto(overview);
        const workspace = page.getByRole('main');
        const entry = workspace.getByRole('link', {name: 'ورود شناسه‌های سفارش'});
        await expect(workspace.locator('form')).toHaveCount(0);
        await entry.focus();
        await page.keyboard.press('Enter');
        await expect(workspace.locator('form')).toHaveAttribute('method', 'get');
        const owner = workspace.getByRole('textbox', {name: 'شناسهٔ مالک'});
        await expect(owner).toBeFocused();
        await page.keyboard.type('12001');
        await page.keyboard.press('Tab');
        await expect(workspace.getByRole('textbox', {name: 'شناسهٔ checkout'})).toBeFocused();
        await page.keyboard.type('fixture-mixed');
        await page.keyboard.press('Tab');
        await expect(workspace.getByRole('textbox', {name: 'شناسهٔ فاکتور'})).toBeFocused();
        await page.keyboard.type('invoice-mixed');
        await page.keyboard.press('Enter');

        await expect(page).toHaveURL(origin + exact + '#order-result');
        const result = page.locator('#order-result');
        await expect(result).toBeFocused();
        await expect(result.locator('[data-order-commitment]')).toHaveText('۹٬۰۰۷٬۱۹۹٬۲۵۴٬۷۴۱٬۹۹۳ تومان');
        await expect(result.locator('[data-order-external]')).toContainText('۹٬۰۰۷٬۱۹۹٬۲۵۴٬۷۴۰٬۹۹۳٫۰۰۰۰۰۰ تومان');
        await expect(result.locator('[data-order-debit]')).toHaveText('۱٬۰۰۰ تومان');
        await expect(result.locator('[data-order-stock]')).toHaveAttribute('data-order-stock', 'delivered');
        await expect(result.locator('[data-order-refund]')).toHaveAttribute('data-order-refund', 'unverified');
        await expect(page.locator('[data-manual-state]')).toBeVisible();
        await expect(page.locator('[data-wallet-state]')).toBeVisible();
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        await expect(page.locator('html')).toHaveAttribute('dir', direction);
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth),
            `Horizontal overflow at ${width}px, ${direction}, ${theme}`);

        await page.reload();
        await expect(result.locator('[data-order-stock]')).toHaveAttribute('data-order-stock', 'delivered');
        await expect(result).not.toContainText('private-fixture');
        if (width === 320) {
            await owner.fill('12002');
            await owner.press('Enter');
            await expect(page.locator('[data-order-review]')).toHaveAttribute('data-order-review', 'absent');
            await expect(result.getByRole('status')).toContainText('تأیید نشد');
            await expect(result.locator('[data-order-commitment]')).toHaveCount(0);
            await page.goto(overview + '?owner=12001&checkout=fixture-refund');
            await expect(result.locator('[data-order-refund-amount]')).toHaveText('۱٬۳۰۰ تومان');
            await expect(result.locator('[data-order-stock]')).toHaveAttribute('data-order-stock', 'known_empty');
        }
        assert(requests.every(([method, url]) => method === 'GET' && url.startsWith(origin + '/')), JSON.stringify(requests));
    } finally {
        await context.close();
    }
}

async function main() {
    const browser = await chromium.launch(process.env.CHROMIUM_BIN ? {executablePath: process.env.CHROMIUM_BIN} : {});
    try {
        for (const [width, direction, theme] of layouts) await reviewLayout(browser, width, direction, theme);
        const page = await browser.newPage({baseURL: origin, viewport: {width: 320, height: 900}});
        await page.goto(exact);
        await expect(page).toHaveURL(/\/panel\/login\.php\?/);
        for (const role of ['support', 'seller']) {
            assert.equal((await page.request.get('/fixture-login?role=' + role)).status(), 204);
            assert.equal((await page.goto(exact)).status(), 403);
            await expect(page.locator('#order-result')).toHaveCount(0);
        }
        console.log('EXP-053 Chromium: keyboard entry and result focus, four responsive directions/themes, replay, mismatch, refund and access passed.');
    } finally {
        await browser.close();
    }
}

main().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
