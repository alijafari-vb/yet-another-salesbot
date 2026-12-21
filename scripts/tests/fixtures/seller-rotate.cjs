const { chromium, expect } = require('playwright/test');
const { readFileSync } = require('node:fs');

async function run() {
    const [base, proof] = JSON.parse(readFileSync(0, 'utf8'));
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN, args: ['--no-proxy-server'] });
    try {
        const page = await browser.newPage({ viewport: { width: 390, height: 844 }, isMobile: true });
        await page.route('**/*', route => new URL(route.request().url()).origin === new URL(base).origin
            ? route.continue() : route.abort());
        const params = new URLSearchParams({ tgWebAppData: proof, tgWebAppPlatform: 'weba', tgWebAppVersion: '8.0' });
        await page.goto(base + '/app/seller.php?channel=seller&section=transfer#' + params);
        const cardChange = page.locator('.card-change');
        await cardChange.locator('summary').click();
        const form = cardChange.locator('[data-transfer="rotate"]');
        await expect(form).toContainText('سفارش‌های قبلی');
        if (process.env.YASB_ROTATE_SCREEN) {
            await cardChange.evaluate(el => el.scrollIntoView({block: 'center'}));
            await cardChange.screenshot({path: process.env.YASB_ROTATE_SCREEN});
        }
        await form.locator('[name=card]').fill('۵۵۵۵ ۵۵۵۵ ۵۵۵۵ ۴۴۴۴');
        await form.locator('[name=holder]').fill('نام دوم');
        await form.locator('button[type=submit]').click();
        await expect(cardChange).toContainText('کارت هنوز تغییر نکرده است');
        await expect(form).toHaveCount(0);
        const command = await cardChange.locator('#verify-card').inputValue();
        expect(/^\/verifycard [0-9a-f]{32}$/.test(command)).toBe(true);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
        process.stdout.write(command);
    } finally {
        await browser.close();
    }
}

run().catch(() => { console.error('Seller card change UI failed'); process.exitCode = 1; });
