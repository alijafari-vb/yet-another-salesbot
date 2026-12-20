const assert = require('node:assert/strict');
const { expect } = require('playwright/test');
const { randomInt, randomUUID } = require('node:crypto');
const path = require('node:path');
const http = require('node:http');
const { once } = require('node:events');

async function mailbox(socket) {
    const messages = new Map();
    const server = http.createServer(async (req, res) => {
        let body = '';
        for await (const chunk of req) body += chunk;
        const { action, scope, email, challenge, code } = JSON.parse(body);
        const reply = data => res.end(JSON.stringify(data));
        if (action === 'send') {
            const id = randomUUID();
            messages.set(id, { scope, email, code: String(randomInt(100000, 999999)) });
            return reply({ challenge: id });
        }
        const item = messages.get(challenge);
        if (!item || scope !== item.scope || code !== item.code) return res.writeHead(401).end();
        messages.delete(challenge);
        reply({ subject: item.email });
    });
    server.listen(socket);
    await once(server, 'listening');
    return { server, messages };
}

async function newCustomer({ browser, origin, messages, shops, key, snapshot, settle, addImport, setUsage }) {
    const admin = await browser.newPage({ ignoreHTTPSErrors: true });
    await admin.route('**/*', route => {
        if (new URL(route.request().url()).origin !== origin) return route.abort();
        return route.continue({ headers: { ...route.request().headers(), 'X-Fixture-Admin': key } });
    });
    await admin.goto(origin + '/panel/shopsettings.php');
    for (const width of [390, 1440]) {
        await admin.setViewportSize({ width, height: 900 });
        if (process.env.YASB_WEB_PROOF) await admin.screenshot({ fullPage: true, path: path.join(process.env.YASB_WEB_PROOF, 'settings-' + width + '.png') });
    }
    const disabled = await admin.request.post(origin + '/api/storefront.php?channel=alpha&session=send',
        { headers: { Origin: origin }, data: { email: 'test@example.invalid' } });
    assert.equal(disabled.status(), 404);
    assert.equal(messages.size, 0);
    for (const name of Object.keys(shops)) {
        await admin.getByText(new RegExp('ورود وب.*' + name)).click();
    }
    await admin.getByRole('button', { name: 'ذخیره' }).click();
    await expect(admin.locator('[name^="f_web_email_"]:checked')).toHaveCount(2);
    await admin.close();
    const context = await browser.newContext({ ignoreHTTPSErrors: true });
    await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    const page = await context.newPage();
    const capture = async (name, mask = []) => {
        if (!process.env.YASB_WEB_PROOF) return;
        const size = page.viewportSize();
        const height = await page.evaluate(() => document.documentElement.scrollHeight);
        // Keep the fixed tab bar below the last action in tall evidence captures.
        if (height > size.height) await page.setViewportSize({ width: size.width, height });
        await page.screenshot({ animations: 'disabled', mask, path: path.join(process.env.YASB_WEB_PROOF, name + '.png') });
        if (height > size.height) await page.setViewportSize(size);
    };
    for (const [name, shop] of Object.entries(shops)) {
        const width = name === 'alpha' ? 390 : 1440;
        await page.setViewportSize({ width, height: 900 });
        await page.goto(origin + '/' + name + '/');
        const email = page.getByLabel('ایمیل');
        await expect(email).toBeVisible();
        await capture('login-' + width);
        await email.fill('test@example.invalid');
        await page.getByRole('button', { name: 'دریافت کد' }).click();
        const code = page.getByLabel('کد تأیید');
        await expect(code).toBeVisible();
        const repeat = await context.request.post(origin + '/api/storefront.php?channel=' + name + '&session=send',
            { headers: { Origin: origin }, data: { email: 'test@example.invalid' } });
        assert.equal(repeat.status(), 429);
        await code.fill('000000');
        const verify = page.getByRole('button', { name: 'تأیید و ورود' });
        await verify.click();
        await expect(page.getByText(/کد معتبر نیست/)).toBeVisible();
        assert.equal(messages.size, 1);
        const valid = [...messages.values()][0].code;
        const replay = seller => context.request.post(origin + '/api/storefront.php?channel=' + seller + '&session=verify',
            { headers: { Origin: origin }, data: { code: valid } });
        assert.equal((await replay(name === 'alpha' ? 'beta' : 'alpha')).status(), 401);
        await code.fill(valid);
        await verify.click();
        await expect(page.getByRole('heading', { name: shop.brand.name })).toBeVisible();
        await expect(page.locator('.seller-nav')).toBeVisible();
        assert.equal((await replay(name)).status(), 401);
        await expect(page.locator('.home-action-grid a')).toHaveCount(4);
        await capture('home-' + width);
        await page.getByRole('link', { name: /خرید اشتراک/ }).click();
        await expect(page.getByRole('button', { name: /اشتراک ۳۰ روزه/ })).toBeVisible();
        await capture('shop-' + width);
        const pick = page.getByRole('button', { name: /اشتراک ۳۰ روزه/ });
        await pick.click();
        await expect(page.getByRole('heading', { name: 'مرور سفارش' })).toBeVisible();
        await capture('review-' + width);
        await page.getByRole('button', { name: 'بازگشت به پلن‌ها' }).click();
        await expect(pick).toBeVisible();
        const count = name === 'alpha' ? 0 : 2;
        assert.equal(snapshot().invoices.length, count);
        await pick.click();
        const confirm = page.getByRole('button', { name: 'تأیید و صدور فاکتور' });
        if (!count) {
            await page.route('**/api/storefront.php?*', async route => {
                if (route.request().postDataJSON()?.draftId) {
                    const result = await route.fetch();
                    assert.ok(result.ok());
                    return route.abort();
                }
                return route.continue();
            });
            await confirm.click();
            await expect(page.getByText(/ارتباط با فروشگاه برقرار نشد/)).toBeVisible();
            await page.unroute('**/api/storefront.php?*');
            assert.equal(snapshot().invoices.length, 1);
        }
        await confirm.click();
        await expect(page.getByRole('heading', { name: 'سفارش ثبت شد' })).toBeVisible();
        const invoice = await page.locator('[data-invoice-id]').getAttribute('data-invoice-id');
        const state = snapshot();
        assert.equal(state.invoices.length, count + 1);
        assert.equal(state.payments, count);
        assert.equal(state.invoices[count].invoiceId, invoice);
        await page.getByRole('button', { name: 'حساب', exact: true }).click();
        await page.getByRole('button', { name: 'خروج' }).click();
        await expect(email).toBeVisible();
        await page.reload();
        await email.fill('test@example.invalid');
        await page.getByRole('button', { name: 'دریافت کد' }).click();
        await expect(code).toBeVisible();
        assert.equal(messages.size, 1);
        await code.fill([...messages.values()][0].code);
        await verify.click();
        await page.getByRole('button', { name: 'سفارش‌های من' }).click();
        await expect(page.locator('[data-invoice]')).toHaveCount(1);
        await page.locator('[data-invoice]').click();
        await expect(page.locator('[data-invoice-id]')).toHaveAttribute('data-invoice-id', invoice);
        await capture('invoice-' + width);
        const transfer = page.getByText('واریز بانکی', { exact: true });
        await transfer.click({ timeout: 5000 });
        await expect(page.locator('.seller-payment')).toContainText('TEST-' + name);
        await expect(page.getByText('89,000 تومان', { exact: true }).first()).toBeVisible();
        await expect(page.locator('.seller-transfer')).toContainText('890,000 ریال');
        await capture('transfer-' + width);
        await settle(name, invoice);
        await page.getByRole('button', { name: 'بررسی وضعیت سفارش' }).click();
        await expect(page.getByRole('button', { name: 'کپی لینک اشتراک' })).toBeVisible();
        await expect(page.getByRole('button', { name: /تمدید ۳۰ روزه/ })).toBeVisible();
        await expect(transfer).toHaveCount(0);
        const delivered = snapshot();
        assert.equal(delivered.payments, count + 1);
        assert.equal(delivered.forapp.filter(row => row.invoiceId === invoice).length, 1);
        assert.equal(delivered.invoices[count].state, 'delivered');
        await page.getByText('راهنمای اتصال', { exact: true }).click();
        await expect(page.getByText(/در برنامهٔ اتصال/)).toBeVisible();
        await capture('guide-' + width, [page.locator('input[readonly]')]);
        await expect(page.getByRole('button', { name: 'پشتیبانی این سفارش' })).toBeVisible();
        const renew = page.getByRole('button', { name: /تمدید ۳۰ روزه/ });
        await renew.click();
        await expect(page.getByRole('heading', { name: 'مرور تمدید' })).toBeVisible();
        await capture('renew-' + width);
        await page.getByRole('button', { name: 'بازگشت به سفارش' }).click();
        await expect(renew).toBeVisible();
        assert.equal(snapshot().invoices.length, count + 1);
        await renew.click();
        await confirm.click();
        await expect(page.getByRole('heading', { name: 'سفارش ثبت شد' })).toBeVisible();
        const renewal = await page.locator('[data-invoice-id]').getAttribute('data-invoice-id');
        assert.notEqual(renewal, invoice);
        await transfer.click();
        await expect(page.locator('.seller-transfer')).toContainText('450,000 ریال');
        await settle(name, renewal, true);
        await page.getByRole('button', { name: 'بررسی وضعیت سفارش' }).click();
        await expect(page.getByText('تمدید انجام شد', { exact: true })).toBeVisible();
        const renewed = snapshot();
        assert.equal(renewed.payments, count + 2);
        assert.equal(renewed.invoices.length, count + 2);
        await page.getByRole('button', { name: 'خانه' }).click();
        await expect(page.locator('.home-action-grid')).toBeVisible();
        await capture('active-home-' + width);
        if (width === 1440) {
            const size = page.viewportSize();
            await page.setViewportSize({ width: 390, height: 844 });
            await capture('representative-mobile');
            await page.setViewportSize(size);
        }
        await page.getByRole('link', { name: /اشتراک‌های من/ }).click();
        await expect(page.locator('[data-invoice]')).toHaveCount(1);
        const bought = page.locator('.service-preview[data-invoice]');
        await expect(bought).toContainText('ربکا');
        await expect(bought).toContainText('2 GB');
        await expect(bought).toContainText('8 GB');
        await expect(bought).not.toContainText('زمان نامشخص');
        addImport(shop.sellerId, renewed.invoices[count].customer_id);
        await page.getByRole('button', { name: 'سرویس‌ها' }).click();
        const imported = page.locator('article.service-preview');
        await expect(imported).toHaveCount(1);
        await expect(imported).toContainText('اشتراک وارداتی');
        await expect(imported).toContainText('وضعیت نامشخص');
        await expect(imported).toContainText('زمان نامشخص');
        await expect(imported).not.toContainText(/0 B|فعال/);
        await expect(page.locator('[data-invoice]')).toHaveCount(1);
        setUsage(name, invoice);
        await bought.click();
        await page.getByRole('button', { name: 'به‌روزرسانی مصرف و وضعیت' }).click();
        await expect(bought).toContainText('3 GB');
        await expect(bought).toContainText('7 GB');
        await capture('services-' + width);
        await page.locator('[data-invoice]').click();
        await page.getByRole('button', { name: 'پشتیبانی این سفارش' }).click();
        await page.getByLabel('موضوع').fill('اتصال به سرویس ' + name);
        await page.getByLabel('متن پیام').fill('برای اتصال راهنمایی می‌خواهم.');
        const file = page.locator('input[type=file]');
        await file.setInputFiles({ name: 'sample.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\nSynthetic attachment\n') });
        const send = page.getByRole('button', { name: 'ارسال تیکت' });
        const lost = async route => {
            const result = await route.fetch();
            assert.equal(result.status(), 200);
            return route.abort();
        };
        await page.route('**/api/storefront.php?*tickets=customer*', lost, { times: 1 });
        await send.click();
        await expect(page.getByText(/پاسخ دریافت نشد/)).toBeVisible();
        await send.click();
        await expect(page.getByRole('link', { name: 'دریافت پیوست' })).toBeVisible();
        const attachment = page.getByRole('link', { name: 'دریافت پیوست' });
        const received = page.waitForEvent('download');
        await attachment.click();
        const download = await received;
        assert.equal(download.suggestedFilename(), 'ticket-attachment.pdf');
        assert.equal(require('node:fs').readFileSync(await download.path(), 'utf8'), '%PDF-1.4\nSynthetic attachment\n');
        const id = await attachment.getAttribute('data-for');
        const url = new URL(origin + '/api/storefront.php?tickets=customer&ticketId=' + id + '&attachmentId=' + await attachment.getAttribute('data-file'));
        const other = name === 'alpha' ? 'beta' : 'alpha';
        url.searchParams.set('channel', other);
        assert.equal((await context.request.get(url.href)).status(), name === 'alpha' ? 401 : 404);
        const staff = origin + '/api/checkout-draft.php?channel=' + name + '&tickets=seller';
        const auth = { Authorization: 'Bearer ' + shop.supportKey };
        assert.equal((await (await context.request.get(staff, { headers: auth })).json()).obj.items.length, 1);
        assert.equal((await context.request.post(staff + '&ticketId=' + id, { headers: auth,
            data: { id: randomUUID().replaceAll('-', ''), body: 'اشتراک را به‌روز کنید.' } })).status(), 200);
        await page.reload();
        await page.getByRole('link', { name: /پشتیبانی/ }).click();
        await expect(page.getByText('اتصال به سرویس ' + other)).toHaveCount(0);
        await page.getByText('اتصال به سرویس ' + name).click();
        await expect(page.getByText('اشتراک را به‌روز کنید.')).toBeVisible();
        await page.getByLabel('متن پیام').fill('اتصال برقرار شد.');
        await page.getByRole('button', { name: 'ارسال پاسخ' }).click();
        await expect(page.getByText('اتصال برقرار شد.')).toBeVisible();
        await capture('thread-' + width);
        await page.getByText('بستن تیکت', { exact: true }).click();
        await page.getByRole('button', { name: 'تأیید بستن' }).click();
        await expect(page.getByText('تیکت بسته شده است.')).toBeVisible();
        await expect(page.getByLabel('متن پیام')).toHaveCount(0);
        await page.getByRole('button', { name: 'حساب', exact: true }).click();
        await expect(page.getByText('18 امتیاز', { exact: true })).toBeVisible();
        await capture('account-' + width);
        await page.getByRole('button', { name: 'تاریخچهٔ امتیازها' }).click();
        await expect(page.locator('[data-invoice]')).toHaveCount(2);
        await expect(page.locator('[data-invoice="' + invoice + '"]')).toBeVisible();
        await expect(page.locator('[data-invoice="' + renewal + '"]')).toBeVisible();
        await capture('points-' + width);
        assert.deepEqual(snapshot(), renewed);
        const api = origin + '/api/storefront.php?channel=' + name;
        const previous = await context.request.get(api + '&view=subscriptions');
        assert.equal((await previous.json()).obj.items.length, 2);
        const oldView = previous.headers()['x-store-view'];
        assert.ok(oldView);
        if (shop.webOnly) {
            assert.equal((await context.request.get(origin + '/app/seller.php?channel=' + name)).status(), 404);
            assert.equal((await context.request.get(origin + '/api/checkout-draft.php?channel=' + name + '&view=subscriptions')).status(), 404);
            assert.equal(await page.evaluate(() => typeof window.Telegram), 'undefined');
        }
        const sibling = await context.newPage();
        await sibling.goto(origin + '/' + name + '/');
        await expect(sibling.locator('.service-preview')).toHaveCount(2);
        await page.getByRole('button', { name: 'حساب', exact: true }).click();
        await page.getByRole('button', { name: 'خروج' }).click();
        await expect(sibling.getByLabel('ایمیل')).toBeVisible();
        await expect(sibling.locator('.service-preview')).toHaveCount(0);
        await email.fill('other@example.invalid');
        await page.getByRole('button', { name: 'دریافت کد' }).click();
        await expect(code).toBeVisible();
        await code.fill([...messages.values()][0].code);
        await verify.click();
        await expect(page.locator('.empty')).toBeVisible();
        await expect(sibling.locator('.empty')).toBeVisible();
        await sibling.close();
        await capture('switched-' + width);
        assert.equal((await context.request.get(api + '&view=subscriptions', { headers: { 'X-Store-View': oldView } })).status(), 401);
        assert.equal((await context.request.get(api + '&invoiceId=' + invoice)).status(), 404);
        assert.equal((await context.request.post(api, { headers: { Origin: origin }, data: { refreshSubscription: invoice } })).status(), 404);
        url.searchParams.set('channel', name);
        assert.equal((await context.request.get(url.href)).status(), 404);
        assert.deepEqual((await (await context.request.get(api + '&view=subscriptions')).json()).obj.items, []);
        assert.deepEqual(snapshot(), renewed);


    }

    await context.close();
}
module.exports = { mailbox, newCustomer };
