const assert = require('node:assert/strict');
const { randomUUID } = require('node:crypto');
const http = require('node:http');
const { once } = require('node:events');

module.exports = async function migration({ browser, origin, key, shop, customer, tgApi, invoice, telegramInvoice, linkApi, fixture, botPort }) {
    const device = await browser.newContext({ ignoreHTTPSErrors: true });
    const old = await browser.newContext({ ignoreHTTPSErrors: true });
    const endpoint = origin + '/api/storefront.php?channel=alpha&';
    const action = (name, data = {}, headers = {}, client = device.request) =>
        client.post(endpoint + 'session=' + name, { headers: { Origin: origin, ...headers }, data });
    const get = query => device.request.get(endpoint + query);
    const link = (name, data) => linkApi(device.request, 'alpha', name, data);
    const messages = [];
    const bot = http.createServer(async (req, res) => {
        let body = '';
        for await (const chunk of req) body += chunk;
        if (req.url.endsWith('/sendMessage')) messages.push(JSON.parse(body));
        res.end('{"ok":true}');
    });
    try {
        fixture('primary-link');
        fixture('enable-migration');
        const ticketId = randomUUID().replaceAll('-', '');
        const ticket = 'tickets=customer&ticketId=' + ticketId;
        assert.equal((await tgApi('alpha', 'tickets=customer', { method: 'POST',
            data: { id: ticketId, subject: 'اشتراک', body: 'پیگیری' } })).status(), 200);
        const prior = fixture('financial-snapshot');
        const credentials = { username: 'owner_' + randomUUID().slice(0, 8), password: randomUUID() };
        const headers = { 'X-Fixture-Web-Login': 'alpha:' + key };
        assert.equal((await action('migrate', credentials)).status(), 403);
        assert.equal((await action('start', {}, headers, old.request)).status(), 200);
        assert.equal((await action('start', {}, headers)).status(), 200);
        const view = (await get('view=brand')).headers()['x-store-view'];
        const stale = (await old.request.get(endpoint + 'view=brand')).headers()['x-store-view'];
        if (process.env.YASB_LINK_PROOF) {
            const page = await device.newPage();
            await page.setViewportSize({ width: 390, height: 1100 });
            await page.goto(origin + '/app/storefront.php?channel=alpha');
            await page.getByRole('button', { name: 'حساب', exact: true }).click();
            await page.locator('[data-auth=migrate]').click();
            await page.locator('#seller-content').screenshot({ path: process.env.YASB_LINK_PROOF + '/migrate.png' });
            await page.close();
        }
        const before = (await (await get('view=subscriptions')).json()).obj;
        assert.ok(before.items.some(row => row.invoice_id === invoice));
        assert.equal((await action('migrate', credentials, { 'X-Store-View': 'stale' })).status(), 403);
        assert.equal((await action('migrate', credentials, { 'X-Store-View': view })).status(), 200);
        const rejected = { ...credentials, username: 'duplicate_' + randomUUID().slice(0, 8) };
        assert.equal((await action('migrate', rejected, { 'X-Store-View': stale }, old.request)).status(), 409);
        assert.equal((await action('login', rejected, {}, old.request)).status(), 401);
        assert.equal((await old.request.get(endpoint + 'view=brand')).status(), 401);
        assert.equal((await action('start', {}, headers, old.request)).status(), 409);
        assert.equal((await action('end')).status(), 200);
        assert.equal((await action('login', credentials)).status(), 200);
        assert.deepEqual((await (await get('view=subscriptions')).json()).obj, before);
        assert.equal((await get('invoiceId=' + invoice)).status(), 200);
        assert.equal((await link('begin', { password: randomUUID() })).status(), 401);
        assert.equal((await link('begin', { initData: 'unverified', password: credentials.password })).status(), 403);
        const request = (await (await link('begin', { password: credentials.password })).json()).obj;
        const url = new URL(request.telegramUrl);
        assert.equal(url.pathname, '/alpha_fixture_bot');
        const chat = { type: 'private', id: customer };
        let updateId = 100;
        bot.listen(botPort, '127.0.0.1');
        await once(bot, 'listening');
        const hook = async update => {
            const response = await device.request.post(origin + '/api/seller-bot.php?channel=alpha', {
                headers: { 'X-Telegram-Bot-Api-Secret-Token': shop.webhookSecret }, data: { update_id: ++updateId, ...update },
            });
            assert.equal(response.status(), 200);
        };
        await hook({ message: { from: chat, chat, text: '/start' } });
        assert.equal((await link('status')).status(), 200);
        assert.equal((await (await link('status')).json()).obj.state, 'unlinked');
        messages.length = 0;
        await hook({ message: { from: chat, chat, text: '/start ' + url.searchParams.get('start') } });
        const challenge = { challenge: request.challenge };
        assert.equal((await link('preview', challenge)).status(), 409);
        assert.ok(messages[0].text.includes(request.matchCode));
        const data = messages[0].reply_markup.inline_keyboard[0][0].callback_data;
        await hook({ callback_query: { from: chat, message: { chat }, data, id: '731' } });
        const preview = async () => (await (await link('preview', challenge)).json()).obj;
        const approve = summary => link('redeem', { ...challenge, approved: true, digest: summary.digest });
        const first = await preview();
        assert.ok(first.web.paid > 0 && first.telegram.paid > 0);
        assert.equal((await get('invoiceId=' + telegramInvoice)).status(), 404);
        assert.equal(fixture('financial-snapshot'), prior);
        fixture('change-observation');
        assert.equal((await approve(first)).status(), 409);
        const afterUsage = fixture('financial-snapshot');
        assert.equal((await get(ticket)).status(), 404);
        assert.equal((await approve(await preview())).status(), 200);
        assert.equal((await get(ticket)).status(), 200);
        assert.deepEqual((await (await get('view=loyalty')).json()).obj,
            (await (await tgApi('alpha', 'view=loyalty')).json()).obj);
        assert.equal((await get('invoiceId=' + telegramInvoice)).status(), 200);
        assert.equal((await link('disconnect')).status(), 200);
        assert.equal((await get('invoiceId=' + telegramInvoice)).status(), 404);
        assert.equal((await get('invoiceId=' + invoice)).status(), 200);
        assert.equal((await get(ticket)).status(), 404);
        assert.equal((await tgApi('alpha', ticket)).status(), 200);
        assert.equal(fixture('financial-snapshot'), afterUsage);
        await require('./storefront-recovery-pwa.cjs')({ browser, origin, credentials, invoice, device });
        assert.equal(fixture('financial-snapshot'), afterUsage);
        const rate = { username: 'limit_' + randomUUID().slice(0, 8), password: randomUUID() };
        for (let i = 0; i < 10; ++i) assert.equal((await action('login', rate)).status(), 401);
        assert.equal((await action('login', { ...rate, username: rate.username.toUpperCase() })).status(), 429);
        console.log('Legacy migration, private bot Start and callback, stale usage preview, shared history and disconnect passed.');
    } finally {
        bot.close();
        await old.close();
        await device.close();
    }
};
