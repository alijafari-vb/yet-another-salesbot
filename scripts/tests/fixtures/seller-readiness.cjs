const { chromium, expect } = require('playwright/test');
const { readFileSync } = require('node:fs');

async function run() {
    const [base, proof, invoice] = JSON.parse(readFileSync(0, 'utf8'));
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN, args: ['--no-proxy-server'] });
    try {
        const page = await browser.newPage({ viewport: { width: 360, height: 800 }, isMobile: true });
        await page.route('**/*', route => new URL(route.request().url()).origin === new URL(base).origin
            ? route.continue() : route.abort());
        const params = new URLSearchParams({ tgWebAppData: proof, tgWebAppPlatform: 'weba', tgWebAppVersion: '8.0' });
        await page.goto(base + '/app/seller.php?channel=seller&section=orders&invoice=' + invoice + '#' + params);
        const form = page.locator('[data-transfer="upload"]');
        await expect(form).toContainText('واریز نکنید');
        await expect(form.locator('input[type=file]')).toBeAttached();
        await expect(page.locator('[data-transfer-copy]')).toHaveCount(0);
        await expect(page.locator('body')).not.toContainText('4111111111111111');
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
        if (process.env.YASB_READINESS_SCREEN) await form.screenshot({path: process.env.YASB_READINESS_SCREEN});
    } finally {
        await browser.close();
    }
}

run().catch(error => { console.error(error.message.slice(0, 250)); process.exitCode = 1; });
