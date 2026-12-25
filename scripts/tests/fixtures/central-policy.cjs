const { chromium, expect } = require('playwright/test');
const { readFileSync } = require('node:fs');

async function run() {
    const [base, proof] = JSON.parse(readFileSync(0,'utf8'));
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN, args:['--no-proxy-server'] });
    try {
        const page = await browser.newPage({ viewport:{ width:390, height:844 }, isMobile:true });
        await page.route('**/*', route => new URL(route.request().url()).origin === new URL(base).origin
            ? route.continue() : route.abort());
        const params = new URLSearchParams({ tgWebAppData:proof, tgWebAppPlatform:'weba', tgWebAppVersion:'8.0' });
        await page.goto(base + '/app/seller.php?channel=primary&legacy=1&ui=legacy&workspace=admin%2Frules#' + params);
        const rules = page.locator('#workspace3');
        const mode = rules.locator('[name=set3_card]');
        await expect(mode).toHaveValue('on');
        await page.goto(base + '/app/seller.php?channel=primary&ui=design&section=account#' + params);
        await page.locator('[data-go="rules"]').click({timeout:8000});
        await expect(mode).toHaveValue('on');
        await expect(rules.locator('.setting3')).toHaveCount(17);
        await rules.locator('[data-scope=main]').click();
        await expect(rules.locator('[data-scope=main]')).toHaveAttribute('aria-pressed','true');
        await rules.locator('[data-scope=default]').click();
        await expect(rules.locator('[data-scope=default]')).toHaveAttribute('aria-pressed','true');
        await mode.selectOption('off');
        await expect(rules.locator('[data-slot=n141]')).toHaveText('بسته');
        if (process.env.YASB_RULE_SCREEN) await rules.screenshot({path:process.env.YASB_RULE_SCREEN});
        await rules.locator('[data-intent=preview3]').click({timeout:5000});
        await expect(rules.locator('[data-confirm]')).toHaveText('ثبت نسخه');
        if (process.env.YASB_RULE_REVIEW) await rules.locator('dialog[open]').screenshot({path:process.env.YASB_RULE_REVIEW});
        await rules.locator('[data-confirm]').click({timeout:5000});
        await expect(rules.locator('[data-slot=n141].pill.gold:visible')).toHaveText('بسته');
        await page.reload();
        await page.waitForSelector('#workspace3 [name=set3_card], [data-go="rules"]', {timeout:8000});
        if (!(await page.locator('#workspace3 [name=set3_card]').count())) {
            await page.locator('[data-go="rules"]').click({timeout:8000});
        }
        await expect(mode).toHaveValue('off');
        if (process.env.YASB_RULE_SAVED) await rules.screenshot({path:process.env.YASB_RULE_SAVED});
    } finally { await browser.close(); }
}
run().catch(error=>{console.error(error);process.exitCode=1;});
