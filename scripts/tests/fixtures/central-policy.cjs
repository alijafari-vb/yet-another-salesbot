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
        await mode.selectOption('off');
        if (process.env.YASB_RULE_SCREEN) await rules.screenshot({path:process.env.YASB_RULE_SCREEN});
        await rules.locator('[data-intent=preview3]').click({timeout:5000});
        await expect(rules.locator('[data-confirm]')).toHaveText('ثبت نسخه');
        if (process.env.YASB_RULE_REVIEW) await rules.screenshot({path:process.env.YASB_RULE_REVIEW});
        await rules.locator('[data-confirm]').click({timeout:5000});
        await expect(rules.locator('.pill.gold:visible')).toHaveText('بسته');
        await page.reload();
        await page.locator('[data-go="rules"]').click({timeout:8000});
        await expect(mode).toHaveValue('off');
        if (process.env.YASB_RULE_SAVED) await rules.screenshot({path:process.env.YASB_RULE_SAVED});
    } finally { await browser.close(); }
}
run().catch(error=>{console.error(error);process.exitCode=1;});
