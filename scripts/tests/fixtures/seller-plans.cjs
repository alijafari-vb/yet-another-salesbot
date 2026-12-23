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
        await page.goto(base + '/app/seller.php?channel=seller&ui=design&section=transfer&workspace=owner/manage#' + params);
        const workspace = page.locator('#workspace3');
        const intent = key => workspace.locator('button[data-intent="'+key+'"]:visible');
        const plans = intent('edit');
        await intent('products').click();
        await expect(plans).toHaveCount(2);
        await intent('create').click();
        const field = name => workspace.locator('[name="'+name+'"]');
        await field('vol').fill('۱۰');
        await field('days').fill('۳۰');
        await field('sale').fill('۵۰۰۰۰');
        await expect(intent('savePlan')).toBeDisabled();
        await expect(workspace).toContainText('زیان');
        await field('sale').fill('۷۰۰۰۰');
        await expect(workspace).toContainText('۱۶٬۰۰۰');
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
        if (process.env.YASB_NATIVE_PLAN_SCREEN) await page.screenshot({path: process.env.YASB_NATIVE_PLAN_SCREEN, fullPage:true});
        const confirmPlan = async (action, count) => {
            await action.click();
            await workspace.locator('[data-confirm]').click();
            await expect(plans).toHaveCount(count);
        };
        await confirmPlan(intent('savePlan'), 3);
        await plans.last().click();
        await field('sale').fill('۷۹۰۰۰');
        await confirmPlan(intent('savePlan'), 3);
        await expect(plans.last()).toContainText('۷۹٬۰۰۰');
        await plans.last().click();
        await confirmPlan(intent('reorder').first(), 3);
        await expect(plans.nth(1)).toContainText('۷۹٬۰۰۰');
        await plans.nth(1).click();
        await confirmPlan(intent('stopPlan'), 3);
        await expect(plans.nth(1)).toContainText('متوقف');
        await plans.nth(1).click();
        await confirmPlan(intent('clone'), 4);
        await plans.last().click();
        await confirmPlan(intent('archive'), 3);
        await plans.nth(1).click();
        await confirmPlan(intent('archive'), 2);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);

        // Explicit recovery mode must still preserve the original operations.
        await page.goto(base + '/app/seller.php?channel=seller&section=transfer&legacy=1#' + params);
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
