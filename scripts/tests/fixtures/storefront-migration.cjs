const assert = require('node:assert/strict');
const { randomUUID } = require('node:crypto');
const http = require('node:http');
const { once } = require('node:events');

module.exports = async function migration({ browser, origin, key, shop, customer, tgApi, invoice, telegramInvoice, linkApi, fixture, botPort, deliver, provider }) {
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
        const ui = await device.newPage();
        await ui.setViewportSize({ width: 390, height: 1100 });
        await ui.goto(origin + '/app/storefront.php?channel=alpha');
        const click = name => ui.getByRole('button', { name, exact: true }).click({ timeout: 5000 });
        const account = () => click('حساب');
        await account();
        await click('پیوند حساب');
        if (process.env.YASB_LINK_PROOF) await ui.locator('#seller-content').screenshot({
            path: process.env.YASB_LINK_PROOF + '/later.png' });
        await click('بعداً');
        await click('لغو یادآوری پیوند');
        await ui.getByText('یادآوری لغو شد.').waitFor({ timeout: 5000 });
        fixture('due-reminder');
        assert.equal((await (await link('reminder')).json()).obj.state, 'off');
        await click('پیوند حساب');
        await click('بعداً');
        await ui.getByText('لغو یادآوری پیوند').waitFor();
        fixture('due-reminder');
        await account();
        await ui.getByText('یادآوری پیوند با تلگرام').waitFor({ timeout: 5000 });
        if (process.env.YASB_LINK_PROOF) await ui.locator('#seller-content').screenshot({
            path: process.env.YASB_LINK_PROOF + '/reminder.png' });
        assert.equal((await (await link('reminder')).json()).obj.state, 'off');
        await ui.setViewportSize({ width: 390, height: 844 });
        await click('پیوند حساب');
        await ui.locator('[data-identity-form] [name=password]').fill(credentials.password);
        const identityResponse = action => ui.waitForResponse(response =>
            response.url().includes('/api/storefront-identity.php') && response.request().postDataJSON()?.action === action,
            { timeout: 5000 });
        const started = identityResponse('begin');
        await click('ساخت درخواست پیوند');
        const request = (await (await started).json()).obj;
        const url = new URL(request.telegramUrl);
        assert.equal(url.pathname, '/alpha_fixture_bot');
        const chat = { type: 'private', id: customer };
        let updateId = 100;
        bot.listen(botPort, '127.0.0.1');
        await once(bot, 'listening');
        const hook = async update => {
            const response = await old.request.post(origin + '/api/seller-bot.php?channel=alpha', {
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
        assert.equal((await action('login', credentials, {}, old.request)).status(), 200);
        assert.equal((await linkApi(old.request, 'alpha', 'preview', challenge)).status(), 409);
        const { web, bot: telegram, issue, settle, crm, renew } = require('./storefront-linked-orders.cjs')({
            device, endpoint, origin, shop, tgApi, deliver, provider,
        });
        assert.equal(fixture('financial-snapshot'), prior);
        const arriving = await issue(web);
        const displayed = identityResponse('preview');
        await click('بررسی سوابق');
        const first = (await (await displayed).json()).obj;
        assert.ok(first.web.paid > 0 && first.telegram.paid > 0);
        assert.equal((await get('invoiceId=' + telegramInvoice)).status(), 404);
        await settle(arriving, 89000);
        const conflict = identityResponse('redeem');
        const updated = identityResponse('preview');
        await click('تأیید و تکمیل پیوند');
        assert.equal((await conflict).status(), 409);
        const refreshed = (await (await updated).json()).obj;
        await ui.getByText('سوابق به‌روز شد.', { exact: false }).waitFor({ timeout: 5000 });
        assert.ok((await ui.locator('#seller-content').innerText()).includes(refreshed.web.paid.toLocaleString('en-US')));
        assert.equal((await (await link('status')).json()).obj.state, 'unlinked');
        if (process.env.YASB_LINK_PROOF) await ui.locator('#seller-content').screenshot({
            mask: [ui.locator('#seller-content bdi')], path: process.env.YASB_LINK_PROOF + '/link-refreshed.png' });
        await ui.close();
        assert.equal(refreshed.web.paid, first.web.paid + 89000);
        fixture('change-observation');
        assert.equal((await approve(refreshed)).status(), 409);
        await new Promise(resolve => setTimeout(resolve, 1100));
        const separate = await crm();
        const [funds] = (await crm('cohorts')).cohorts;
        assert.equal(funds.customers, 2);
        assert.equal(funds.payingCustomers, 2);
        assert.equal(separate.cohortSize, 2);
        const { owner, expected, checkLedger } = require('./storefront-linked-orders.cjs');
        const webOwner = () => owner(get);
        const botOwner = () => owner(query => tgApi('alpha', query));
        const originalWeb = await webOwner();
        const originalBot = await botOwner();
        const afterUsage = fixture('financial-snapshot');
        assert.equal((await get(ticket)).status(), 404);
        assert.equal((await approve(await preview())).status(), 200);
        assert.equal((await get(ticket)).status(), 200);
        assert.deepEqual((await (await get('view=loyalty')).json()).obj,
            (await (await tgApi('alpha', 'view=loyalty')).json()).obj);
        assert.equal((await get('invoiceId=' + telegramInvoice)).status(), 200);
        assert.equal(fixture('financial-snapshot'), afterUsage);
        // asOf excludes the current second. Keep a reproducible snapshot between link and unlink.
        const nextReportSecond = () => new Promise(resolve => setTimeout(resolve, 1050 - Date.now() % 1000));
        await nextReportSecond();
        assert.deepEqual(await crm('funnel', separate.asOf), separate);
        const combined = await crm();
        assert.equal(combined.cohortSize, 1);
        assert.deepEqual(combined.events, separate.events);
        assert.deepEqual((await crm('cohorts')).cohorts, [{ ...funds, customers: 1, payingCustomers: 1 }]);
        const linkedFunds = await crm('cohorts', combined.asOf);
        const webRenewal = await renew(web, telegramInvoice);
        const botRenewal = await renew(telegram, arriving);
        const reply = () => ({ id: randomUUID().replaceAll('-', ''), body: 'پیگیری دوباره' });
        assert.equal((await web(reply(), ticket)).status(), 200);
        assert.equal((await telegram(reply(), ticket)).status(), 200);
        const ledger = fixture('financial-snapshot');
        assert.equal((await link('disconnect')).status(), 200);
        await nextReportSecond();
        assert.equal((await crm()).cohortSize, 2);
        assert.deepEqual(await crm('funnel', combined.asOf), combined);
        assert.deepEqual(await crm('cohorts', combined.asOf), linkedFunds);
        assert.equal((await get('invoiceId=' + webRenewal)).status(), 404);
        assert.equal((await get('invoiceId=' + botRenewal)).status(), 200);
        assert.equal((await tgApi('alpha', 'invoiceId=' + webRenewal)).status(), 200);
        assert.equal((await tgApi('alpha', 'invoiceId=' + botRenewal)).status(), 404);
        assert.equal((await web(reply(), ticket)).status(), 404);
        assert.equal((await get('invoiceId=' + telegramInvoice)).status(), 404);
        assert.equal((await get('invoiceId=' + invoice)).status(), 200);
        assert.equal((await get(ticket)).status(), 404);
        assert.equal((await tgApi('alpha', ticket)).status(), 200);
        assert.equal(fixture('financial-snapshot'), ledger);
        checkLedger(JSON.parse(afterUsage), JSON.parse(ledger), [webRenewal, botRenewal], 45000, 28000);
        const accounts = provider().accounts;
        const renewedWeb = expected(originalWeb, accounts, arriving, botRenewal, 7);
        const renewedBot = expected(originalBot, accounts, telegramInvoice, webRenewal, 7);
        assert.deepEqual(await webOwner(), renewedWeb);
        assert.deepEqual(await botOwner(), renewedBot);
        const draft = (await (await web({ requestReference: randomUUID(), offer: 'standard' })).json()).obj;
        const withheld = fixture('financial-snapshot');
        assert.equal((await web({ draftId: draft.draftId })).status(), 503);
        assert.equal(fixture('financial-snapshot'), withheld);
        fixture('extend-credit');
        const fresh = (await (await web({ draftId: draft.draftId })).json()).obj.invoiceId;
        assert.ok(fresh);
        await settle(fresh, 89000);
        assert.equal((await tgApi('alpha', 'invoiceId=' + fresh)).status(), 404);
        const final = fixture('financial-snapshot');
        checkLedger(JSON.parse(withheld), JSON.parse(final), [fresh], 89000, 54000);
        assert.deepEqual(await webOwner(), expected(renewedWeb, provider().accounts, fresh, fresh, 11));
        assert.deepEqual(await botOwner(), renewedBot);
        await require('./storefront-recovery-pwa.cjs')({ browser, origin, credentials, invoice: fresh, device });
        assert.equal(fixture('financial-snapshot'), final);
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
