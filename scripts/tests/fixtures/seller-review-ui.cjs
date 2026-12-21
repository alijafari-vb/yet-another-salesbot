const { expect } = require('playwright/test');
const { randomUUID } = require('node:crypto');
const path = require('node:path');

module.exports = async ({ browser, origin, key, fund, shop, bind, bridge }) => {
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
            bridge(action);
            await click('حساب شخصی');
            await click('درخواست نمایندگی');
            await click('بررسی یا انصراف از درخواست قبلی وب');
            await click('انصراف از درخواست');
            await click('تأیید انصراف');
            await expect(page.getByText('درخواست لغو شد')).toBeVisible();
            bridge(null);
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
                const draft = await status();
                expect(draft.state).toBe('draft');
                expect(draft.membership).toMatchObject({ status: 'active', level: 'standard', support: 'platform', revision: 1 });
                const request = session => page.request.post(api + '&session=' + session, { headers, data: {} });
                expect(draft.membership.wholesaleBound).toBe(false);
                expect((await request('seller-credit')).status()).toBe(409);
                expect(bind(draft.reference).status).toBe('bound');
                expect((await status()).membership.wholesaleBound).toBe(true);
                expect((await (await request('seller-credit')).json()).obj).toEqual({
                    availableToman: 250000, reservedToman: 0, outstandingToman: 0, suspended: false,
                });
                expect((await request('seller-inbox-card')).status()).toBe(409);
                await click('حساب شخصی');
                await expect(page.locator('[data-section="transfer"]')).toHaveCount(0);
                await click('صورتحساب عمده');
                await expect(page.getByText('ماندهٔ اعتبار عمده')).toBeVisible();
                await click('فروشگاه من');
                await expect(page.getByLabel('نام فروشگاه')).toBeVisible();
                const member = admin.locator('.seller-membership-form').filter({ hasText: username });
                const change = async (operation, revision) => {
                    await member.locator('[name=operation]').selectOption(operation);
                    await member.getByLabel('دلیل تغییر').fill('بازبینی عضویت آزمایشی');
                    await member.getByRole('button', { name: 'ثبت تغییر عضویت' }).click();
                    await expect(member.locator('[name=revision]')).toHaveValue(String(revision));
                    return (await status()).membership;
                };
                const inbox = origin + '/api/checkout-draft.php?channel=beta&tickets=seller';
                const support = async seller => {
                    for (const [credential, allowed] of [[shop.supportKey, seller], [shop.platformSupportKey, !seller]]) {
                        const reply = await page.request.get(inbox, { headers: { Authorization: 'Bearer ' + credential } });
                        expect(reply.status()).toBe(allowed ? 200 : 401);
                    }
                };
                await support(false);
                expect((await change('plus', 2)).level).toBe('plus');
                await support(true);
                const renewed = await change('renew', 3);
                expect(renewed.expiresAt).toBeGreaterThan(Date.now() / 1000);
                expect((await change('suspend', 4)).status).toBe('suspended');
                await support(false);
                await click('حساب شخصی');
                await click('فروشگاه من');
                await expect(page.locator('.seller-membership')).toContainText('تعلیق‌شده');
                await expect(page.locator('.seller-membership')).toContainText('پشتیبانی پلتفرم');
                await capture(page, 'membership');
                await capture(admin, 'membership-panel');
                expect((await change('resume', 5)).expiresAt).toBe(renewed.expiresAt);
                await support(true);
                bridge(action);
                await click('حساب شخصی');
                await expect(page.locator('[data-section="wholesale"]')).toBeVisible();
                await click('نمایندگی من');
                await expect(page.getByText(/نمایندهٔ پیشرفته/)).toBeVisible();
                await expect(page.getByLabel('نام فروشگاه')).toHaveCount(0);
                await capture(page, 'main-role');
                expect((await request('seller-credit')).status()).toBe(200);
                expect((await status()).state).toBe('agent-member');
                bridge(null);
                console.log('Seller membership UI and exclusive support operator handoff passed.');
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
