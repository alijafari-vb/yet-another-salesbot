const assert = require('node:assert/strict');
const { expect } = require('playwright/test');
const { randomUUID } = require('node:crypto');

module.exports = async function telegramAuth({ browser, origin, credentials, invoice, device, shop, chat, hook, messages, link }) {
    const endpoint = origin + '/api/storefront.php?channel=alpha&';
    const session = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 390, height: 844 } });
    const post = (action, data, client = session.request, channel = 'alpha') =>
        client.post(endpoint.replace('alpha', channel) + 'session=' + action, { headers: { Origin: origin }, data });
    const denied = async response => {
        const status = (await response).status();
        assert.ok(status >= 400 && status < 500, 'Unexpected proof response ' + status);
    };
    const approve = async (request, purpose, before) => {
        const url = new URL(request.url);
        assert.equal(url.origin + url.pathname, 'https://t.me/alpha_fixture_bot');
        messages.length = 0;
        await hook({ message: { from: chat, chat, text: '/start ' + url.searchParams.get('start') } });
        const prompt = messages.at(-1);
        assert.ok(prompt?.text.includes(request.device));
        assert.ok(prompt.text.includes(shop.brand.name));
        assert.ok(prompt.text.includes(purpose === 'login' ? 'ورود' : 'تغییر رمز'));
        assert.ok(!prompt.text.includes(credentials.password));
        if (before) await before();
        const data = prompt.reply_markup.inline_keyboard[0][0].callback_data;
        await hook({ callback_query: { from: chat, message: { chat }, data, id: String(Date.now()) } });
    };
    try {
        assert.equal((await (await link('status')).json()).obj.authEnabled, true);
        const page = await session.newPage();
        await page.addInitScript(() => { window.open = () => null; });
        await page.goto(origin + '/app/storefront.php?channel=alpha');
        const begin = async purpose => {
            const response = page.waitForResponse(r => r.url().includes('session=tg-start'));
            await page.locator('[data-tg-start=' + purpose + ']').click();
            const request = (await (await response).json()).obj;
            await expect(page.locator('[data-tg-pending] a')).toBeVisible();
            assert.ok(await page.locator('[data-tg-pending] a').getAttribute('href') === request.url);
            assert.ok(await page.locator('[data-tg-device]').textContent() === request.device);
            if (process.env.YASB_LINK_PROOF) await page.screenshot({ animations: 'disabled',
                mask: [page.locator('[data-tg-device]')], path: process.env.YASB_LINK_PROOF + '/telegram-' + purpose + '.png' });
            return request;
        };
        const cancelled = await begin('reset');
        await page.locator('[data-tg-cancel]').click();
        await expect(page.locator('[data-tg-start=login]')).toBeVisible();
        await denied(post('tg-poll', { purpose: 'reset', challenge: cancelled.challenge }));
        const request = await begin('login');
        await page.reload();
        await expect(page.locator('[data-tg-device]')).toHaveText(request.device);
        const proof = { challenge: request.challenge, purpose: 'login' };
        const order = () => session.request.get(endpoint + 'invoiceId=' + invoice);
        await approve(request, 'login', async () => {
            assert.equal((await order()).status(), 401);
            assert.equal((await (await post('tg-poll', proof)).json()).obj.state, 'pending');
            await denied(post('tg-poll', proof, device.request));
            await denied(post('tg-poll', proof, session.request, 'beta'));
            await denied(post('tg-poll', { ...proof, purpose: 'reset' }));
        });
        await page.evaluate(() => window.dispatchEvent(new Event('focus')));
        await expect(page.locator('.home-action-grid')).toBeVisible({ timeout: 10000 });
        await expect(page.locator('.telegram-offer')).toHaveCount(0);
        assert.equal((await order()).status(), 200);
        await denied(post('tg-poll', proof));
        await denied(post('tg-start', { purpose: 'reset' }));
        await require('./storefront-recovery-pwa.cjs')({ browser, origin, credentials, invoice, device, approve });
        assert.equal((await order()).status(), 401);
        const reset = (await (await post('tg-start', { purpose: 'reset' })).json()).obj;
        await approve(reset, 'reset');
        const pending = { challenge: reset.challenge, purpose: 'reset' };
        assert.equal((await (await post('tg-poll', pending)).json()).obj.state, 'approved');
        assert.equal((await link('disconnect')).status(), 200);
        await denied(post('tg-reset', { ...pending, password: randomUUID() }));
        await page.reload();
        const unlinked = await begin('login');
        await approve(unlinked, 'login');
        await expect(page.getByText('حساب متصلی پیدا نشد')).toBeVisible({ timeout: 10000 });
        await expect(page.locator('[data-auth=register]')).toBeVisible();
        assert.equal((await order()).status(), 401);
        assert.equal((await (await link('status')).json()).obj.state, 'unlinked');
        const home = await device.newPage();
        await home.goto(origin + '/app/storefront.php?channel=alpha');
        await expect(home.locator('.telegram-offer')).toHaveCount(1);
        await home.close();
        console.log('Telegram login, private confirmation, browser, purpose and seller binding, cancellation, disconnect and unlinked fallback passed.');
    } finally {
        await session.close();
    }
};
