const { chromium, expect } = require('playwright/test');
const { readFileSync } = require('node:fs');

async function run() {
    const [base, proof] = JSON.parse(readFileSync(0, 'utf8'));
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN, args: ['--no-proxy-server'] });
    try {
        const page = await browser.newPage({ viewport: { width: 360, height: 800 }, isMobile: true });
        page.setDefaultTimeout(6000);
        await page.route('**/*', route => new URL(route.request().url()).origin === new URL(base).origin
            ? route.continue() : route.abort());
        const params = new URLSearchParams({ tgWebAppData: proof, tgWebAppPlatform: 'weba', tgWebAppVersion: '8.0' });
        await page.goto(base + '/app/seller.php?channel=seller&section=transfer#' + params);
        const click = action => page.locator('[data-plan="' + action + '"]').first().click();
        const editor = page.locator('[data-plan-editor]');
        const submit = editor.locator('button[type=submit]');
        const rows = page.locator('#seller-content section');
        await click('list');
        await click('new');
        await editor.locator('[name=gb]').fill('۱۰');
        await editor.locator('[name=days]').fill('۳۰');
        await editor.locator('[name=price]').fill('۵۰۰۰۰');
        await expect(submit).toBeDisabled();
        await expect(editor).toContainText('زیان');
        await editor.locator('[name=price]').fill('۷۰۰۰۰');
        await expect(editor).toContainText('16,000');
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
        if (process.env.YASB_PLAN_SCREEN) await editor.screenshot({path: process.env.YASB_PLAN_SCREEN});
        await submit.click();
        await expect(rows).toHaveCount(3);
        const manage = async (index, action) => {
            const row = rows.nth(index);
            await row.locator('summary').first().click();
            if (action === 'archive') await row.locator('summary').last().click();
            await row.locator('[data-plan="' + action + '"]').click();
        };
        await manage(2, 'edit');
        await editor.locator('[name=price]').fill('79000');
        await submit.click();
        await expect(rows.last()).toContainText('79,000');
        await manage(2, 'up');
        await expect(rows.nth(1)).toContainText('79,000');
        await manage(1, 'toggle');
        await expect(rows.nth(1)).toContainText('متوقف');
        await manage(1, 'clone');
        await expect(rows).toHaveCount(4);
        await manage(3, 'archive');
        await expect(rows).toHaveCount(3);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    } finally {
        await browser.close();
    }
}

run().catch(error => { console.error(error.message.slice(0, 350)); process.exitCode = 1; });
