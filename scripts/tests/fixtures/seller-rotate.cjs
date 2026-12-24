const { chromium, expect } = require('playwright/test');
const { readFileSync } = require('node:fs');

async function run() {
    const [base, proof, heldId] = JSON.parse(readFileSync(0, 'utf8'));
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN, args: ['--no-proxy-server'] });
    try {
        const page = await browser.newPage({ viewport: { width: 390, height: 844 }, isMobile: true });
        await page.route('**/*', route => new URL(route.request().url()).origin === new URL(base).origin
            ? route.continue() : route.abort());
        const params = new URLSearchParams({ tgWebAppData: proof, tgWebAppPlatform: 'weba', tgWebAppVersion: '8.0' });
        await page.goto(base + '/app/seller.php?channel=seller&section=transfer&workspace=owner/manage&ui=design#' + params);
        const dashboard = page.locator('#workspace3');
        await expect(dashboard.locator('h1')).toHaveText('مدیریت فروشگاه آزمایشی');
        await dashboard.locator('[data-intent=creditHub]').click({timeout:5000});
        const credit = page.locator('#workspace3');
        await expect(credit.locator('h1')).toHaveText('اعتبار نمایندگی');
        await expect(credit).toContainText('پیش‌پرداخت');
        if (process.env.YASB_MINI_CREDIT_SCREEN) await credit.screenshot({path:process.env.YASB_MINI_CREDIT_SCREEN});
        await credit.locator('[data-intent=wcNew]').click();
        if (heldId) {
            const status = credit.getByRole('region', {name:'پیگیری شارژ'});
            await expect(credit.locator('.notice[role=status]')).toContainText('دوباره واریز نکنید');
            await expect(status).toContainText(heldId);
            await expect(status.getByRole('button', {name:'کپی شماره کارت'})).toHaveCount(0);
            await expect(credit.locator('[name=wAmount]')).toBeDisabled();
            await status.getByRole('button',{name:'استعلام دوباره'}).click();
            await expect(credit.locator('.notice[role=status]')).toContainText('دوباره واریز نکنید');
            if (process.env.YASB_BANK_LATE_SCREEN) {
                await status.getByText(heldId,{exact:true}).evaluate(el => {el.textContent = 'شناسه آزمایشی';});
                await credit.screenshot({path:process.env.YASB_BANK_LATE_SCREEN});
            }
            return;
        }
        await credit.locator('[name=wAmount]').fill('۲۵۰۰۰');
        await credit.locator('[data-slot=n30]').click();
        await credit.locator('[data-intent=wcCreate]').click();
        await credit.locator('[data-confirm]').click();
        await expect(credit).toContainText('در انتظار تأیید وصول بانکی');
        await expect(credit.locator('[aria-label="پیگیری شارژ"]')).toContainText('مرکز آزمایشی');
        await credit.locator('[data-intent=back]').click();
        await expect(credit.locator('h1')).toHaveText('اعتبار نمایندگی');
        await credit.locator('[data-intent=back]').click();
        await expect(credit.locator('h1')).toHaveText('مدیریت فروشگاه آزمایشی');
        await page.locator('.top .nav').getByRole('button', { name: 'تنظیمات' }).click();
        await dashboard.locator('[data-intent=localPolicy]').click({timeout:5000});
        const policy = page.locator('#workspace3');
        const setting = policy.locator('[name=set3_card]');
        await expect(setting).toBeEnabled();
        const original = await setting.inputValue();
        const proposed = original === 'inherit' ? 'off' : 'inherit';
        if (process.env.YASB_POLICY_SCREEN) await policy.screenshot({path:process.env.YASB_POLICY_SCREEN});
        await setting.selectOption(proposed);
        await policy.locator('[data-intent=preview3]').click();
        await expect(policy.locator('[data-confirm]')).toBeVisible();
        await policy.locator('[data-edit]').click();
        await expect(setting).toHaveValue(proposed);
        await policy.locator('[data-intent=bank]').click();
        await expect(policy.locator('[name=cardNo]')).toBeVisible();
        await policy.locator('[data-intent=back]').click();
        await expect(setting).toHaveValue(original);
        await policy.locator('[data-intent=back]').click();
        await dashboard.locator('[data-intent=bank]').click({timeout:5000});
        const cardChange = page.locator('#workspace3');
        const form = cardChange.locator('form');
        await expect(form).toContainText('سفارش‌های قبلی');
        await expect(form.locator('[name=mins]')).toBeDisabled();
        await expect(form.locator('[name=support]')).toBeDisabled();
        if (process.env.YASB_ROTATE_SCREEN) {
            await cardChange.evaluate(el => el.scrollIntoView({block: 'center'}));
            await cardChange.screenshot({path: process.env.YASB_ROTATE_SCREEN});
        }
        await form.locator('[name=cardNo]').fill('۵۵۵۵ ۵۵۵۵ ۵۵۵۵ ۴۴۴۴');
        await form.locator('[name=holder]').fill('نام دوم');
        await form.locator('[data-intent=verify]').click();
        await expect(cardChange.locator('[data-confirm]')).toBeVisible();
        let first;
        await page.route('**/*workspace=1*', async route=>{
            if(route.request().postDataJSON().phase!=='commit')return route.continue();
            const response=await route.fetch();
            expect(response.status()).toBe(200);
            const command=(await response.json()).obj.verificationCommand;
            if(!first){ first=command; return route.abort(); }
            expect(command===first).toBe(true);
            return route.fulfill({response});
        });
        await cardChange.locator('[data-confirm]').click();
        await cardChange.locator('[data-retry]').click({timeout:5000});
        await expect(cardChange).toContainText('کارت هنوز تغییر نکرده است');
        await expect(form.locator('[name=cardNo]')).toHaveCount(0);
        const command = await cardChange.locator('input[readonly]').inputValue();
        expect(/^\/verifycard [0-9a-f]{32}$/.test(command)).toBe(true);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
        await form.locator('[data-intent=back]').click();
        await expect(dashboard.locator('h1')).toHaveText('تنظیمات');
        process.stdout.write(command);
    } finally {
        await browser.close();
    }
}

run().catch(error => { console.error(error.message.slice(0, 400)); process.exitCode = 1; });
