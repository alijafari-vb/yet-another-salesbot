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
        await page.goto(base + '/app/seller.php?channel=second&section=transfer&workspace=owner/settings&ui=design#' + launch);
        await page.locator('#workspace3 [data-slot=n26]').click();
        const cardForm = page.locator('[data-card-form]');
        await cardForm.locator('[name=card]').fill('۴۰۰۰ ۰۰۰۰ ۰۰۰۰ ۰۰۰۲');
        await cardForm.locator('[name=holder]').fill('فروشگاه دوم');
        const registered = page.waitForResponse(response => response.url().includes('card=register'));
        await cardForm.getByRole('button', { name: 'ثبت کارت', exact: true }).click();
        expect((await registered).status()).toBe(200);
        await expect(cardForm.locator('[data-card-status]')).toContainText('کارت ثبت شد');
        const supportForm = page.locator('[data-support-form]');
        await supportForm.locator('[name=username]').fill('@SecondDesk');
        const saved = page.waitForResponse(response => response.url().includes('support=direct'));
        await supportForm.getByRole('button', { name: 'ذخیره پشتیبانی', exact: true }).click();
        expect((await saved).status()).toBe(200);
        await expect(supportForm.locator('[data-support-status]')).toContainText('@SecondDesk');
        await page.reload();
        await page.waitForSelector('#workspace3 [data-slot=n26], #workspace3 [data-setup-back]', {timeout:8000});
        if (!(await page.locator('#workspace3 [data-slot=n26]').count())) {
            await page.locator('#workspace3 [data-setup-back]').click();
        }
        await page.locator('#workspace3 [data-slot=n26]').click();
        const bank = page.locator('#workspace3');
        await expect(bank).toContainText('سفارش‌های قبلی');
        await expect(bank).toContainText('0002');
        await expect(bank.locator('[name=support]')).toHaveValue('@SecondDesk');
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    } finally {
        await browser.close();
    }
}

run().catch(error => { console.error(error.message.slice(0, 400)); process.exitCode = 1; });
