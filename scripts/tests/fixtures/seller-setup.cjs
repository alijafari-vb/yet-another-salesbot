const { chromium, expect } = require('playwright/test');
const { readFileSync } = require('node:fs');

async function run() {
    const [base, proof] = JSON.parse(readFileSync(0, 'utf8'));
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN, args: ['--no-proxy-server'] });
    try {
        const page = await browser.newPage({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
        await page.route('**/*', route => new URL(route.request().url()).origin === new URL(base).origin
            ? route.continue() : route.abort());
        const launch = new URLSearchParams({ tgWebAppData: proof, tgWebAppPlatform: 'weba', tgWebAppVersion: '8.0' });
        await page.goto(base + '/app/seller.php?channel=second&section=transfer&workspace=owner/settings#' + launch);
        await page.locator('#workspace3 [data-slot=n26]').click();
        const cardForm = page.locator('[data-transfer=register]');
        await cardForm.getByLabel('شماره کارت').fill('۴۰۰۰ ۰۰۰۰ ۰۰۰۰ ۰۰۰۲');
        await cardForm.getByLabel('نام صاحب کارت').fill('فروشگاه دوم');
        const registered = page.waitForResponse(response => response.url().includes('card=register'));
        await cardForm.getByRole('button', { name: 'ثبت کارت', exact: true }).click();
        expect((await registered).status()).toBe(200);
        await expect(page.locator('.transfer-inbox')).toContainText('به نام فروشگاه دوم');
        await page.getByText('پشتیبانی تلگرام · تنظیم نشده', { exact: true }).click();
        const supportForm = page.locator('[data-transfer=support]');
        await supportForm.getByLabel('آیدی عمومی پشتیبانی').fill('@SecondDesk');
        const saved = page.waitForResponse(response => response.url().includes('support=direct'));
        await supportForm.getByRole('button', { name: 'ذخیره آیدی' }).click();
        expect((await saved).status()).toBe(200);
        await page.reload();
        await expect(page.locator('.transfer-inbox')).toContainText('به نام فروشگاه دوم');
        await expect(page.locator('.transfer-inbox summary').filter({ hasText: '@SecondDesk' })).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    } finally {
        await browser.close();
    }
}

run().catch(error => { console.error(error.message.slice(0, 400)); process.exitCode = 1; });
