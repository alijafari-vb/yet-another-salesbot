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

async function newCustomer({ browser, origin, messages, shops, key, snapshot, settle }) {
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
    const capture = async name => {
        if (process.env.YASB_WEB_PROOF) await page.screenshot({ path: path.join(process.env.YASB_WEB_PROOF, name + '.png') });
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
        assert.equal((await replay(name)).status(), 401);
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

    }

    await context.close();
}
module.exports = { mailbox, newCustomer };
