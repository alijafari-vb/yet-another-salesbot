const { expect } = require('playwright/test');
const { randomUUID } = require('node:crypto');
const path = require('node:path');

module.exports = async ({ browser, origin, key, fund }) => {
    const admin = await browser.newPage({ ignoreHTTPSErrors: true });
    const settings = origin + '/panel/shopsettings.php';
    await admin.route('**/*', route => new URL(route.request().url()).origin === origin
        ? route.continue({ headers: { ...route.request().headers(), 'X-Fixture-Admin': key } }) : route.abort());
    await admin.goto(settings);
    await admin.getByText(/ورود وب.*alpha/).click();
    await admin.getByRole('button', { name: 'ذخیره' }).click();
    await expect(admin.locator('[name^="f_web_password_"]:checked')).toHaveCount(1);
    const capture = async (page, name) => {
        if (!process.env.YASB_WEB_PROOF) return;
        const height = await page.evaluate(() => document.documentElement.scrollHeight);
        const size = page.viewportSize();
        if (height > size.height) await page.setViewportSize({ width: size.width, height });
        await page.screenshot({ animations: 'disabled',
            path: path.join(process.env.YASB_WEB_PROOF, 'review-' + name + '.png') });
        if (height > size.height) await page.setViewportSize(size);
    };
    for (const action of ['reject', 'withdraw', 'approve']) {
        const page = await browser.newPage({ ignoreHTTPSErrors: true, viewport: { width: 390, height: 900 } });
        await page.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
        const username = 'review_' + action;
        const password = randomUUID();
        const api = origin + '/api/storefront.php?channel=alpha';
        const registered = await page.request.post(api + '&session=register', { headers: { Origin: origin }, data: { username, password } });
        expect(registered.status()).toBe(200);
        const headers = { Origin: origin, 'X-Store-View': (await page.request.get(api + '&view=brand')).headers()['x-store-view'] };
        const status = async () => (await (await page.request.post(api + '&session=seller', { headers, data: {} })).json()).obj;
        expect(await status()).toMatchObject({ state: 'eligible', manual: true, fee: 1200, balance: 0 });
        const changedFee = await page.request.post(api + '&session=seller-apply', { headers,
            data: { password, terms: 'manual-v1', sample: '54000', fee: '0' } });
        expect(changedFee.status()).toBe(409);
        fund(username);
        const click = name => page.getByRole('button', { name, exact: true }).click();
        await page.goto(origin + '/alpha/');
        await click('حساب');
        await click('شروع فروشندگی');
        await expect(page.getByText(/۱٬۲۰۰/).first()).toBeVisible();
        if (action === 'reject') await capture(page, 'terms');
        await page.getByLabel('رمز عبور').fill(password);
        await click('ثبت درخواست');
        await expect(page.getByRole('heading', { name: 'در انتظار بررسی' })).toBeVisible();
        const pending = await status();
        expect(pending.state).toBe('pending');
        if (action === 'withdraw') {
            await click('انصراف از درخواست');
            await click('تأیید انصراف');
            await expect(page.getByText('درخواست لغو شد')).toBeVisible();
            expect((await status()).state).toBe('withdrawn');
        } else {
            await admin.goto(settings);
            const form = admin.locator('form').filter({ has: admin.locator('input[name=seller_review][value="' + pending.reference + '"]') });
            await expect(form).toContainText(username);
            if (action === 'reject') {
                const invalid = await admin.request.post(settings, { headers: { 'X-Fixture-Admin': key },
                    form: { seller_review: pending.reference, decision: 'approve', reason: 'آزمایشی', _csrf: 'invalid' } });
                expect(invalid.status()).toBe(403);
                expect((await status()).state).toBe('pending');
                await capture(admin, 'queue');
            }
            await form.getByLabel('دلیل تصمیم').fill('نتیجه بررسی آزمایشی');
            await form.getByRole('button', { name: action === 'approve' ? 'تأیید درخواست' : 'رد درخواست' }).click();
            await expect(form).toHaveCount(0);
            await click('حساب شخصی');
            if (action === 'reject') {
                await click('پیگیری درخواست');
                await expect(page.getByText(/نتیجه بررسی آزمایشی/)).toBeVisible();
                await capture(page, 'rejected');
                expect((await status()).state).toBe('rejected');
            } else {
                await click('فروشگاه من');
                await expect(page.getByLabel('نام فروشگاه')).toBeVisible();
                expect((await status()).state).toBe('draft');
            }
        }
        await page.close();
    }
    await admin.getByText(/ورود وب.*alpha/).click();
    await admin.getByRole('button', { name: 'ذخیره' }).click();
    await expect(admin.locator('[name^="f_web_password_"]:checked')).toHaveCount(0);
    await admin.close();
    console.log('Seller review UI: rejected with reason, withdrawn and approved to private draft.');
};
