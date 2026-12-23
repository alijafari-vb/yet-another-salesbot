const { chromium, expect } = require('playwright/test');
const { readFileSync } = require('node:fs');

async function run() {
    const [base, proof, invoice] = JSON.parse(readFileSync(0, 'utf8'));
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN, args: ['--no-proxy-server'] });
    try {
        const page = await browser.newPage({ viewport: { width: 320, height: 800 }, isMobile: true });
        let uploads = 0;
        await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            if (url.origin !== new URL(base).origin) return route.abort();
            if (url.searchParams.get('card') !== 'upload') return route.continue();
            // The core receives the file, but the client loses the acknowledgement.
            const response = await route.fetch();
            if (response.status() === 200) uploads++;
            await route.abort();
        });
        const params = new URLSearchParams({ tgWebAppData: proof, tgWebAppPlatform: 'weba', tgWebAppVersion: '8.0' });
        await page.goto(base + '/app/seller.php?channel=seller&section=orders&invoice=' + invoice + '#' + params);
        const order = page.locator('[data-invoice-id]');
        const form = order.locator('[data-transfer="upload"]');
        const picker = form.locator('input[type=file]');
        await expect(order).toHaveAttribute('data-invoice-id', invoice);
        await expect(form).toContainText('دوباره واریز نکنید');
        await expect(order.locator('.transfer-number,[data-transfer-copy]')).toHaveCount(0);
        await picker.setInputFiles({ name: 'invalid.png', mimeType: 'image/png', buffer: Buffer.from('not an image') });
        await form.locator('button[type=submit]').click();
        await expect(form.locator('[role=alert]')).toBeVisible();
        await expect(picker).toBeFocused();
        await picker.setInputFiles({ name: 'test.png', mimeType: 'image/png',
            buffer: await page.screenshot({clip: {x: 0, y: 0, width: 10, height: 10}}) });
        await form.locator('button[type=submit]').click();
        await expect(order.locator('[role=status]')).toContainText('وضعیت ارسال رسید مشخص نیست');
        await expect(form).toHaveCount(0);
        await order.locator('[data-invoice]').click();
        await expect(order.locator('[role=status]')).toContainText('در انتظار تأیید');
        await expect(order).toHaveAttribute('data-invoice-id', invoice);
        await expect(order.locator('.transfer-number,[data-transfer-copy],input[type=file]')).toHaveCount(0);
        expect(uploads).toBe(1);
        for (const width of [320, 390, 768, 1360]) {
            await page.setViewportSize({width, height: 800});
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
        }
        if (process.env.YASB_LATE_SCREEN) {
            await page.setViewportSize({width: 390, height: 844});
            await order.screenshot({path: process.env.YASB_LATE_SCREEN});
        }
    } finally {
        await browser.close();
    }
}

run().catch(error => { console.error(error.message.slice(0, 250)); process.exitCode = 1; });
