const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { createHmac, randomBytes } = require('node:crypto');
const { once } = require('node:events');
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');
const { chromium, expect } = require('playwright/test');

const root = path.resolve(__dirname, '../..');
const php = process.env.FAOXIMA_TEST_PHP || 'php';
const screenshots = process.env.YASB_SELLER_SCREENSHOTS;
const lab = fs.mkdtempSync(path.join(os.tmpdir(), 'yasb-seller-'));
const customer = 710000000001;
const idempotentUpdate = { update_id: 18001, message: { text: '/start', chat: { id: customer, type: 'private' }, from: { id: customer } } };
const freshSecret = () => randomBytes(32).toString('hex');
const alpha = { independentStore: true, sellerId: 21, botToken: `101:${freshSecret()}`, webhookSecret: freshSecret(), supportKey: freshSecret(), paymentSigningKey: freshSecret(), reportKey: freshSecret(),
    forappAccount: 'alpha-collection', forappKey: freshSecret(),
    brand: { name: 'آلفا نت', mark: 'آ', accent: '#64a8e8' }, offers: {
        standard: { target: 'alpha-standard', label: 'اشتراک ۳۰ روزه', finalPrice: 89000, wholesalePrice: 54000 },
        plus: { target: 'alpha-plus', label: 'اشتراک ۶۰ روزه', finalPrice: 158000, wholesalePrice: 95000 },
    } };
const beta = { independentStore: true, sellerId: 22, botToken: `202:${freshSecret()}`, webhookSecret: freshSecret(), supportKey: freshSecret(), paymentSigningKey: freshSecret(), reportKey: freshSecret(),
    forappAccount: 'beta-collection', forappKey: freshSecret(),
    brand: { name: 'بتا ارتباط', mark: 'ب', accent: '#7fc987' }, offers: {
        standard: { target: 'beta-standard', label: 'اشتراک ۳۰ روزه', finalPrice: 89000, wholesalePrice: 60000 },
        plus: { target: 'beta-plus', label: 'اشتراک ۹۰ روزه', finalPrice: 279000, wholesalePrice: 160000 },
    } };
const channels = { alpha, beta };
const legacyCollector = freshSecret();
const boughtRoutes = {
    21: { 'alpha-standard': { driver: 'rebecca', panelCode: 'alpha', rebeccaAdminId: 51, serviceId: 71, durationDays: 30, dataLimitBytes: 10737418240 },
        'alpha-plus': { driver: 'rebecca', panelCode: 'alpha', rebeccaAdminId: 51, serviceId: 71, durationDays: 60, dataLimitBytes: 21474836480 } },
    22: { 'beta-standard': { driver: 'rebecca', panelCode: 'beta', rebeccaAdminId: 52, serviceId: 72, durationDays: 30, dataLimitBytes: 21474836480 },
        'beta-plus': { driver: 'rebecca', panelCode: 'beta', rebeccaAdminId: 52, serviceId: 72, durationDays: 90, dataLimitBytes: 42949672960 } },
};
const sent = [];
const acknowledgements = [];
let rateLimitedChannel = null;
const mockBotApi = http.createServer(async (request, response) => {
    const channel = Object.keys(channels).find(key => request.url.startsWith(`/bot${channels[key].botToken}/`));
    const method = request.url.split('/').at(-1);
    if (!channel || request.method !== 'POST' || !['sendMessage', 'answerCallbackQuery'].includes(method)) {
        return response.writeHead(404).end();
    }
    const chunks = [];
    for await (const chunk of request) chunks.push(chunk);
    const message = JSON.parse(Buffer.concat(chunks).toString());
    if (method === 'sendMessage' && rateLimitedChannel === channel) {
        rateLimitedChannel = null;
        return response.writeHead(429, { 'Content-Type': 'application/json' }).end('{"ok":false,"error_code":429}');
    }
    (method === 'sendMessage' ? sent : acknowledgements).push({ channel, message });
    response.writeHead(200, { 'Content-Type': 'application/json' }).end('{"ok":true,"result":{"message_id":17}}');
});

function initData(token) {
    const fields = { auth_date: String(Math.floor(Date.now() / 1000)), user: JSON.stringify({ id: customer, first_name: 'آزمایشی' }) };
    const secret = createHmac('sha256', 'WebAppData').update(token).digest();
    fields.hash = createHmac('sha256', secret).update(`auth_date=${fields.auth_date}\nuser=${fields.user}`).digest('hex');
    return new URLSearchParams(fields).toString();
}

function launchUrl(url, proof) {
    return `${url}#${new URLSearchParams({ tgWebAppData: proof, tgWebAppPlatform: 'weba', tgWebAppVersion: '8.0',
        tgWebAppThemeParams: JSON.stringify({ bg_color: '#1b1b1d' }) })}`;
}

async function startFixture(env, router = 'scripts/tests/fixtures/seller-bots.php') {
    const server = spawn(php, ['-S', '127.0.0.1:0', '-t', root, router],
        { cwd: root, env, stdio: ['ignore', 'ignore', 'pipe'] });
    const origin = await new Promise((resolve, reject) => {
        server.once('error', reject);
        server.once('exit', () => reject(new Error('Seller PHP fixture exited')));
        let output = '';
        server.stderr.on('data', chunk => {
            output = (output + chunk).slice(-4096);
            const address = output.match(/http:\/\/127\.0\.0\.1:[0-9]+/);
            if (address) resolve(address[0]);
        });
    });
    return { server, origin };
}

async function runPhp(args, env, expected = 0) {
    const child = spawn(php, args, { cwd: root, env, stdio: ['ignore', 'pipe', 'pipe'] });
    let stdout = '';
    let stderr = '';
    child.stdout.on('data', chunk => { stdout += chunk; });
    child.stderr.on('data', chunk => { stderr += chunk; });
    assert.equal((await once(child, 'close'))[0], expected, stderr);
    return stdout;
}

async function inViewport(page, width) {
    assert.equal(await page.locator('html').getAttribute('dir'), 'rtl');
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
    assert.equal((await page.viewportSize()).width, width);
}

async function setHostTheme(page, light) {
    await page.evaluate(bg => window.Telegram.WebView.receiveEvent('theme_changed', { theme_params: { bg_color: bg } }),
        light ? '#eef2f8' : '#1b1b1d');
    await expect(page.locator('html')).toHaveAttribute('data-theme', light ? 'light' : 'dark');
}

(async () => {
    mockBotApi.listen(0, '127.0.0.1');
    await once(mockBotApi, 'listening');
    let browser, server, provider;
    try {
        assert.match(process.env.FAOXIMA_TEST_DSN ?? '', /^mysql:host=127\.0\.0\.1;dbname=yasb_seller_[a-z0-9_]+;charset=utf8mb4$/);
        const env = { ...process.env, YASB_STOREFRONT_UI: 'legacy', FAOXIMA_CHECKOUT_DRAFT_CHANNELS: JSON.stringify(channels),
            FAOXIMA_CHECKOUT_DELIVERY_ROUTES: JSON.stringify(boughtRoutes),
            YASB_LEGACY_FORAPP_KEY: legacyCollector,
            FAOXIMA_SELLER_BOT_FIXTURE_API: `http://127.0.0.1:${mockBotApi.address().port}`, YASB_SELLER_FIXTURE_PATH: lab };
        await runPhp(['scripts/tests/fixtures/seller-bots.php', 'setup'], env);
        let origin;
        ({ server, origin } = await startFixture(env));
        const hook = (channel, secret, update = idempotentUpdate) => fetch(`${origin}/api/seller-bot.php?channel=${channel}`, {
            method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Telegram-Bot-Api-Secret-Token': secret }, body: JSON.stringify(update),
        });
        assert.equal((await hook('alpha', beta.webhookSecret)).status, 401);
        assert.equal((await hook('beta', alpha.webhookSecret)).status, 401);
        assert.equal((await hook('alpha', alpha.webhookSecret, { ...idempotentUpdate, message: {
            ...idempotentUpdate.message, chat: { id: -10, type: 'group' },
        } })).status, 200);
        assert.deepEqual(sent, []);
        for (const [channel, config] of Object.entries(channels)) {
            assert.equal((await hook(channel, config.webhookSecret)).status, 200);
            assert.equal((await hook(channel, config.webhookSecret)).status, 200);
        }
        assert.deepEqual(sent.map(({ channel }) => channel), ['alpha', 'beta']);
        for (const [index, [channel, config]] of Object.entries(channels).entries()) {
            assert.equal(sent[index].message.chat_id, customer);
            assert.match(sent[index].message.text, new RegExp(config.brand.name));
            const link = new URL(sent[index].message.reply_markup.inline_keyboard[0][0].web_app.url);
            assert.equal(link.pathname + link.search, `/app/seller.php?channel=${channel}`);
        }

        browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN || undefined, args: ['--no-proxy-server'] });
        const context = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
        await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
        const page = await context.newPage();
        const pageErrors = [];
        page.on('pageerror', error => pageErrors.push(error.message));
        if (screenshots) fs.mkdirSync(screenshots, { recursive: true });
        const capture = async name => {
            if (screenshots) await page.screenshot({ path: path.join(screenshots, `${name}.png`), fullPage: true, animations: 'disabled' });
        };
        const invoiceIds = [];
        for (const [index, [channel, config]] of Object.entries(channels).entries()) {
            const link = new URL(sent[index].message.reply_markup.inline_keyboard[0][0].web_app.url);
            const ordersLink = new URL(sent[index].message.reply_markup.inline_keyboard[0][1].web_app.url);
            const width = index === 0 ? 390 : 360;
            await page.setViewportSize({ width, height: 844 });
            const menu = sent[index].message.reply_markup.inline_keyboard.flat();
            assert.ok(menu.some(button => button.callback_data === 'ys:v:0'));
            assert.ok(!menu.some(button => ['requestagent', 'agentpanel', 'admin'].includes(button.callback_data)));
            for (const section of ['services', 'account', 'tickets', 'campaigns']) {
                const target = new URL(menu.find(button => button.web_app?.url.endsWith('&section=' + section)).web_app.url);
                assert.equal(target.searchParams.get('channel'), channel);
                await page.goto(launchUrl(origin + target.pathname + target.search, initData(config.botToken)));
                await page.locator('#seller-content[aria-busy="false"]').waitFor();
                if (section === 'account') {
                    await expect(page.locator('#seller-content [data-section="tickets"]')).toBeVisible();
                } else {
                    const title = { services: 'اشتراک‌های من', tickets: 'پشتیبانی', campaigns: 'پیام‌های فروشگاه' }[section];
                    await expect(page.getByRole('heading', { name: title })).toBeVisible();
                }
            }
            let catalogAttempts = 0;
            const failCatalog = route => {
                if (new URL(route.request().url()).searchParams.get('view') !== 'offers') return route.fallback();
                catalogAttempts++;
                return route.fulfill({ status: 503 });
            };
            const checkoutRoute = '**/api/checkout-draft.php?*';
            await page.route(checkoutRoute, failCatalog);
            await page.goto(launchUrl(origin + ordersLink.pathname + ordersLink.search, initData(config.botToken)));
            await page.locator('#seller-content[aria-busy="false"]').waitFor();
            await expect(page.getByRole('heading', { name: 'سفارش‌های من' })).toBeVisible();
            await expect(page.locator('.seller-nav [data-section=account]')).toHaveAttribute('aria-current', 'location');
            await expect(page.getByText('هنوز سفارشی ثبت نکرده‌اید.')).toBeVisible();
            assert.equal(catalogAttempts, 0, 'Opening orders must not depend on the catalog');
            await page.unroute(checkoutRoute, failCatalog);
            await page.goto(launchUrl(origin + link.pathname + link.search, initData(config.botToken)));
            await expect(page.getByRole('heading', { name: config.brand.name })).toBeVisible();
            await expect(page.locator('.brand-mark')).toHaveText(config.brand.mark);
            assert.equal(await page.evaluate(() => document.documentElement.style.getPropertyValue('--accent')), config.brand.accent);
            await page.setViewportSize({ width: 320, height: 700 });
            await inViewport(page, 320);
            await page.setViewportSize({ width, height: 844 });
            await inViewport(page, width);
            await expect(page.locator('.home-action-grid a')).toHaveCount(4);
            await setHostTheme(page, false);
            await capture(`${channel}-mobile-dark`);
            await setHostTheme(page, true);
            await page.keyboard.press('Tab');
            await expect(page.getByRole('button', { name: 'پروفایل' })).toBeFocused();
            await page.keyboard.press('Tab');
            await page.keyboard.press('Tab');
            await expect(page.getByRole('link', { name: /خرید اشتراک/ })).toBeFocused();
            await capture(`${channel}-mobile-light`);
            if (index === 0) await require('./fixtures/design-navigation.cjs')(page, setHostTheme, screenshots);
            await page.locator('button[data-section="orders"], .home-action-grid a[href="#/orders"]').click();
            await expect(page.getByText('هنوز سفارشی ثبت نکرده‌اید.')).toBeVisible();
            await page.getByRole('button', { name: 'خرید اشتراک' }).click();
            await page.evaluate(({ channel, customer }) =>
                sessionStorage.setItem(`checkout.request.${channel}.${customer}.standard`, 'shared-purchase'), { channel, customer });
            await page.getByRole('button', { name: /اشتراک ۳۰ روزه/ }).click();
            await expect(page.getByRole('heading', { name: 'مرور سفارش' })).toBeVisible();
            const confirm = page.getByRole('button', { name: 'تأیید و صدور فاکتور' });
            if (index === 0) {
                const lostResponse = async route => {
                    const body = route.request().postDataJSON();
                    if (route.request().method() !== 'POST' || !body?.draftId) return route.fallback();
                    assert.equal((await route.fetch()).status(), 200);
                    await route.abort();
                    await page.unroute('**/api/checkout-draft.php?*', lostResponse);
                };
                await page.route('**/api/checkout-draft.php?*', lostResponse);
                await confirm.click();
                await expect(page.getByRole('status')).toContainText('دوباره تلاش کنید');
                await capture('alpha-retry-mobile');
            }
            await confirm.click();
            await expect(page.getByRole('heading', { name: 'سفارش ثبت شد' })).toBeVisible();
            await expect(page.getByText('در انتظار پرداخت', { exact: true })).toBeVisible();
            const invoiceId = await page.locator('[data-invoice-id]').getAttribute('data-invoice-id');
            assert.match(invoiceId, /^[0-9a-f]{32}$/);
            invoiceIds.push(invoiceId);
            if (channel === 'beta') await capture('beta-order-mobile');
            await page.locator('.seller-nav [data-section=account]').click();
            await page.locator('button[data-section="orders"], .home-action-grid a[href="#/orders"]').click();
            await expect(page.getByText(invoiceId, { exact: true })).toBeVisible();
            if (index !== 0) await expect(page.getByText(invoiceIds[0], { exact: true })).toHaveCount(0);
        }
        assert.notEqual(invoiceIds[0], invoiceIds[1]);
        const soldPlansChanged = structuredClone(boughtRoutes);
        const fixtureRoutes = path.join(lab, 'routes.json');
        Object.assign(soldPlansChanged[21]['alpha-standard'], { durationDays: 7, dataLimitBytes: 1073741824 });
        fs.writeFileSync(fixtureRoutes, JSON.stringify(soldPlansChanged));
        await new Promise(resolve => setTimeout(resolve, 1100));
        const received = Date.now();
        const receipt = (id, amount = 890000) => ({ id, amount, unit: 'rial', test: false, is_deposit: true,
            sender: 'Fixture Bank', body: `Fixture SMS ${id}`, received_at_ms: received });
        const postReceipt = (config, payload, key = config.forappKey) => fetch(`${origin}/payment/forapp.php${config.forappAccount ? `?account=${config.forappAccount}` : ''}`, {
            method: 'POST', headers: { 'Content-Type': 'application/json', 'X-API-Key': key, 'Idempotency-Key': payload.id }, body: JSON.stringify(payload),
        });
        assert.equal((await postReceipt(alpha, receipt('foreign-collector'), beta.forappKey)).status, 401);
        const mismatched = await postReceipt(alpha, receipt('mismatched-amount', 890001));
        assert.equal(mismatched.status, 200);
        assert.equal((await mismatched.json()).payment.status, 'review');
        const differentAmount = await postReceipt(alpha, receipt('other-amount', 880000));
        assert.equal((await differentAmount.json()).payment.reason, 'no_matching_invoice');
        const testProbe = await postReceipt(alpha, { ...receipt('probe'), test: true });
        assert.equal((await testProbe.json()).payment.status, 'ignored');
        await runPhp(['scripts/tests/fixtures/seller-bots.php', 'fault-on'], env);
        const interrupted = await postReceipt(alpha, receipt('alpha-bank-event'));
        assert.equal(interrupted.status, 503);
        assert.equal(JSON.parse(await runPhp(['scripts/tests/fixtures/seller-bots.php', 'snapshot'], env)).payments, 0);
        await runPhp(['scripts/tests/fixtures/seller-bots.php', 'fault-off'], env);
        for (const [index, [name, config]] of Object.entries(channels).entries()) {
            const headers = { 'X-Telegram-Init-Data': initData(config.botToken) };
            const invoice = await fetch(`${origin}/api/checkout-draft.php?channel=${name}&invoiceId=${invoiceIds[index]}`, { headers });
            assert.equal(invoice.status, 200);
            assert.equal((await invoice.json()).obj.finalPrice, config.offers.standard.finalPrice);
            const other = await fetch(`${origin}/api/checkout-draft.php?channel=${name}&invoiceId=${invoiceIds[1 - index]}`, { headers });
            assert.equal(other.status, 404);
            const crossedCursor = await fetch(`${origin}/api/checkout-draft.php?channel=${name}&export=invoices&after=${invoiceIds[1 - index]}`, { headers });
            assert.equal(crossedCursor.status, 404);
            const event = index === 0 ? receipt(`${name}-bank-event`) : { ...receipt(`${name}-bank-event`, 89000), unit: 'toman' };
            if (index === 1) {
                assert.equal((await postReceipt(beta, receipt('alpha-bank-event'))).status, 409);
                assert.equal((await (await postReceipt({}, receipt('alpha-bank-event'), legacyCollector)).json()).payment.status, 'ignored');
                const legacyFirst = { ...receipt('legacy-first'), test: true };
                assert.equal((await postReceipt({}, legacyFirst, legacyCollector)).status, 200);
                assert.equal((await postReceipt(beta, legacyFirst)).status, 409);
            }
            for (let attempt = 0; attempt < 2; attempt++) {
                const paid = await postReceipt(config, event);
                assert.equal(paid.status, 200);
                const result = (await paid.json()).payment;
                assert.equal(result.status, 'ready_for_delivery');
                assert.equal(result.invoice_id, invoiceIds[index]);
            }
            const sameSms = await postReceipt(config, { ...event, id: `${name}-sms-replay` });
            assert.equal((await sameSms.json()).payment.invoice_id, invoiceIds[index]);
        }
        Object.assign(soldPlansChanged[22]['beta-standard'], { durationDays: 14, dataLimitBytes: 2147483648, serviceId: 73 });
        fs.writeFileSync(fixtureRoutes, JSON.stringify(soldPlansChanged));

        const providerState = path.join(lab, 'rebecca.json');
        const empty = { accounts: {}, creates: 0, readUnavailable: false };
        fs.writeFileSync(providerState, JSON.stringify({ alpha: empty, beta: empty }));
        fs.writeFileSync(`${providerState}.release`, '');
        const providerFixture = await startFixture({ ...env, FAOXIMA_MARZBAN_FIXTURE_STATE: providerState },
            'scripts/tests/fixtures/checkout-rebecca.php');
        provider = providerFixture.server;
        await runPhp(['scripts/tests/fixtures/seller-bots.php', 'panels', providerFixture.origin], env);
        fs.mkdirSync(path.join(lab, 'scripts'));
        const worker = path.join(lab, 'scripts/checkout-delivery.php');
        fs.copyFileSync(path.join(root, 'scripts/checkout-delivery.php'), worker);
        const workerEnv = { ...env, FAOXIMA_CHECKOUT_DELIVERY_ROUTES: JSON.stringify(soldPlansChanged) };
        assert.deepEqual(JSON.parse(await runPhp([worker, '21', invoiceIds[1]], workerEnv, 3)), { status: 'not_found' });
        assert.deepEqual(JSON.parse(await runPhp([worker, '21', invoiceIds[0]], workerEnv, 3)), { status: 'retry' });
        for (const [index, [name, config]] of Object.entries(channels).entries()) {
            for (let attempt = 0; attempt < 2; attempt++) {
                assert.deepEqual(JSON.parse(await runPhp([worker, String(config.sellerId), invoiceIds[index]], workerEnv)), { status: 'delivered' });
            }
            const state = JSON.parse(fs.readFileSync(providerState, 'utf8'))[name];
            assert.deepEqual(Object.keys(state.accounts), [invoiceIds[index]]);
            assert.equal(state.creates, 1);
            assert.equal(state.accounts[invoiceIds[index]].admin_id, 51 + index);
            assert.equal(state.accounts[invoiceIds[index]].service_id, 71 + index);
            const bought = boughtRoutes[config.sellerId][`${name}-standard`];
            assert.equal(state.accounts[invoiceIds[index]].data_limit, bought.dataLimitBytes,
                'Rebecca must receive the volume promised before payment, even on the first attempt');
            assert.ok(Math.abs(state.accounts[invoiceIds[index]].expire - Math.floor(Date.now() / 1000) - bought.durationDays * 86400) < 60,
                'Rebecca must receive the duration promised before payment');
            await page.goto(launchUrl(`${origin}/app/seller.php?channel=${name}&section=orders`, initData(config.botToken)));
            await expect(page.getByRole('heading', { name: 'سفارش‌های من' })).toBeVisible();
            await page.getByRole('button', { name: /آمادهٔ استفاده/ }).click();
            await expect(page.getByRole('textbox', { name: 'لینک اشتراک' })).toHaveValue(`${providerFixture.origin}/${name}/sub/${invoiceIds[index]}`);
            await page.getByText('راهنمای اتصال', { exact: true }).click();
            await expect(page.getByText(/در برنامهٔ اتصال/)).toBeVisible();
            await page.getByRole('button', { name: 'پشتیبانی این سفارش' }).click();
            await page.getByLabel('موضوع').fill('اتصال ' + name);
            await page.getByLabel('متن پیام').fill('سرویس را چطور راه‌اندازی کنم؟');
            await page.getByRole('button', { name: 'ارسال تیکت' }).click();
            await expect(page.getByText(/سرویس را چطور/)).toBeVisible();
            await page.getByRole('button', { name: 'خانه' }).click();
            await expect(page.locator('.home-action-grid')).toBeVisible();
            await expect(page.locator('[data-invoice]')).toHaveCount(1);
            await capture(name + '-after-delivery');
            await page.getByRole('link', { name: /پشتیبانی/ }).click();
            await expect(page.getByText('اتصال ' + name)).toBeVisible();
            await expect(page.locator('[data-thread]')).toHaveCount(1);
            await page.getByRole('button', { name: 'اشتراک‌ها', exact: true }).click();
            const subscription = page.locator('.service-preview[data-invoice]');
            await expect(subscription).toContainText('ربکا');
            await expect(subscription).toContainText('2 GB');
            await expect(subscription).toContainText(index === 0 ? '8 GB' : '18 GB');
            await capture(name + '-subscriptions');
            await page.locator('[data-invoice]').click();
            await expect(page.getByRole('textbox', { name: 'لینک اشتراک' })).toBeVisible();
            if (index === 1) {
                await page.setViewportSize({ width: 1024, height: 800 });
                await inViewport(page, 1024);
                await capture('beta-delivered-desktop');
            }
        }
        const snapshot = JSON.parse(await runPhp(['scripts/tests/fixtures/seller-bots.php', 'snapshot'], env));
        assert.equal(snapshot.payments, 2);
        assert.equal(snapshot.botUpdates, 2);
        assert.deepEqual(snapshot.forapp.map(row => [Number(row.tenant_id), row.checkout_account, Number(row.amount_rial),
            Number(row.amount_toman), row.invoiceId]), [
            [21, alpha.forappAccount, 890000, 89000, invoiceIds[0]],
            [22, beta.forappAccount, 890000, 89000, invoiceIds[1]],
        ]);
        assert.deepEqual(snapshot.invoices.map(row => [Number(row.tenant_id), String(row.customer_id), row.request_reference,
            row.operation_key, Number(row.final_price), row.state, row.invoiceId]), [
            [21, String(customer), 'shared-purchase', 'getconfigafterpay|alpha-standard', 89000, 'delivered', invoiceIds[0]],
            [22, String(customer), 'shared-purchase', 'getconfigafterpay|beta-standard', 89000, 'delivered', invoiceIds[1]],
        ]);
        const alphaOrder = async (offer, requestReference) => {
            const request = body => fetch(`${origin}/api/checkout-draft.php?channel=alpha`, { method: 'POST',
                headers: { 'X-Telegram-Init-Data': initData(alpha.botToken), 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
            const draft = await request({ offer, requestReference });
            assert.equal(draft.status, 200);
            const invoice = await request({ draftId: (await draft.json()).obj.draftId });
            assert.equal(invoice.status, 200);
            return (await invoice.json()).obj.invoiceId;
        };
        await alphaOrder('standard', 'ambiguous-amount');
        const expired = await alphaOrder('plus', 'late-receipt');
        await runPhp(['scripts/tests/fixtures/seller-bots.php', 'expire', expired], env);
        await new Promise(resolve => setTimeout(resolve, 1100));
        const ambiguous = await postReceipt(alpha, { ...receipt('overlapping-invoices'), received_at_ms: Date.now() });
        assert.equal((await ambiguous.json()).payment.reason, 'ambiguous_amount');
        const late = await postReceipt(alpha, { ...receipt('late-event', 1580000), received_at_ms: Date.now() });
        assert.equal((await late.json()).payment.status, 'review');
        assert.equal(JSON.parse(await runPhp(['scripts/tests/fixtures/seller-bots.php', 'snapshot'], env)).payments, 2);
        await page.goto(launchUrl(`${origin}/app/seller.php?channel=alpha`, initData(alpha.botToken)));
        await expect(page.getByRole('heading', { name: alpha.brand.name })).toBeVisible();
        await page.goto(launchUrl(`${origin}/app/seller.php?channel=beta`, initData(beta.botToken)));
        await expect(page.getByRole('heading', { name: beta.brand.name })).toBeVisible();
        await page.goBack();
        await expect(page.getByRole('heading', { name: alpha.brand.name })).toBeVisible();
        await page.locator('button[data-section="orders"], .home-action-grid a[href="#/orders"]').click();
        await expect(page.getByText(invoiceIds[0], { exact: true })).toBeVisible();

        const campaignScreen = name => launchUrl(`${origin}/app/seller.php?channel=${name}&section=campaigns`, initData(channels[name].botToken));
        await page.goto(campaignScreen('alpha'));
        await expect(page.getByRole('heading', { name: 'پیام‌های فروشگاه' })).toBeVisible();
        await page.getByRole('button', { name: 'عضویت در پیام‌ها', exact: true }).click();
        await expect(page.getByRole('button', { name: 'لغو دریافت پیام‌ها', exact: true })).toBeVisible();
        await page.goto(campaignScreen('beta'));
        await expect(page.getByRole('button', { name: 'عضویت در پیام‌ها', exact: true })).toBeVisible();
        await page.goto(campaignScreen('alpha'));
        await page.getByRole('button', { name: 'لغو دریافت پیام‌ها', exact: true }).click();
        await expect(page.getByText('دریافت پیام‌های تبلیغاتی غیرفعال است.', { exact: true })).toBeVisible();
        await page.reload();
        await expect(page.getByRole('button', { name: 'عضویت در پیام‌ها', exact: true })).toBeVisible();
        await expect(page.getByText(invoiceIds[1], { exact: true })).toHaveCount(0);

        const credit = path.join(lab, 'scripts', 'checkout-seller-credit.php');
        fs.copyFileSync(path.join(root, 'scripts', 'checkout-seller-credit.php'), credit);
        const sellerReport = (name, key, query) => fetch(
            `${origin}/api/checkout-draft.php?channel=${name}&${query}`, { headers: { Authorization: `Bearer ${key}` } });
        const saleQuery = id => `export=seller-invoices&invoiceId=${id}`;
        const credited = await runPhp([credit, 'settle', 'alpha', 'fixture-alpha-settled', '54000'], env);
        assert.equal(JSON.parse(credited).status, 'recorded');
        for (const [index, [name, config]] of Object.entries(channels).entries()) {
            const invoiceId = invoiceIds[index];
            const foreignId = invoiceIds[1 - index];
            assert.equal((await sellerReport(name, config.reportKey, saleQuery(foreignId))).status, 404);
            assert.equal((await sellerReport(name, index === 0 ? beta.reportKey : alpha.reportKey, saleQuery(invoiceId))).status, 401);
            const sale = (await (await sellerReport(name, config.reportKey, saleQuery(invoiceId))).json()).obj;
            assert.equal(sale.payment.amountToman, 89000);
            assert.match(sale.payment.reference, /^forapp:/);
            const amount = index === 0 ? 33000 : 89000;
            const label = index === 0 ? 'بازپرداخت جزئی' : 'بازپرداخت کامل';
            const refund = ['refund', name, invoiceId, sale.payment.reference, 'fixture-confirmed-refund', String(amount)];
            await runPhp([credit, 'refund', name, foreignId, sale.payment.reference, 'foreign-invoice', '1'], env, 3);
            assert.equal(JSON.parse(await runPhp([credit, ...refund], env)).status, 'recorded');
            assert.equal(JSON.parse(await runPhp([credit, ...refund], env)).status, 'replayed');
            const reported = (await (await sellerReport(name, config.reportKey, saleQuery(invoiceId))).json()).obj;
            assert.deepEqual(reported.refund, { status: index === 0 ? 'partial' : 'full', amountToman: amount });
            const creditReport = (await (await sellerReport(name, config.reportKey, 'export=seller-credit')).json()).obj;
            assert.equal(creditReport.prepaidToman, index === 0 ? 20022 : 0);
            assert.equal(creditReport.refundedWholesaleToman, index === 0 ? 20022 : 60000);
            assert.equal(creditReport.outstandingToman, 0);
            assert.equal(creditReport.reconciled, true);

            await page.setViewportSize({ width: index === 0 ? 390 : 1440, height: 900 });
            // Start a new document so changing launch data cannot schedule a second navigation during the theme assertion.
            const refundView = `${origin}/app/seller.php?channel=${name}&fixtureView=refund`;
            await page.goto(launchUrl(refundView, initData(config.botToken)));
            await expect(page.getByRole('heading', { name: config.brand.name })).toBeVisible();
            await setHostTheme(page, index !== 0);
            await page.locator('button[data-section="orders"], .home-action-grid a[href="#/orders"]').click();
            await expect(page.getByRole('button', { name: new RegExp(label) })).toBeVisible();
            await page.getByRole('button', { name: new RegExp(label) }).click();
            await expect(page.getByRole('heading', { name: 'جزئیات سفارش' })).toBeFocused();
            await expect(page.locator('.seller-refund')).toContainText(label);
            await expect(page.getByText(foreignId, { exact: true })).toHaveCount(0);
            await inViewport(page, index === 0 ? 390 : 1440);
            await capture(index === 0 ? 'alpha-partial-refund-mobile' : 'beta-full-refund-desktop');
        }

        const rotatedAlpha = { ...alpha, botToken: `101:${freshSecret()}`, webhookSecret: freshSecret() };
        const fixtureConfig = path.join(lab, 'channels.json');
        fs.writeFileSync(fixtureConfig, JSON.stringify({ alpha: rotatedAlpha, beta }));
        assert.equal((await hook('alpha', alpha.webhookSecret)).status, 401);
        assert.equal((await hook('alpha', rotatedAlpha.webhookSecret)).status, 200);
        assert.equal(sent.length, 2);
        const brandUrl = `${origin}/api/checkout-draft.php?channel=alpha&view=brand`;
        const getBrand = config => fetch(brandUrl, { headers: { 'X-Telegram-Init-Data': initData(config.botToken) } });
        assert.equal((await getBrand(alpha)).status, 401);
        assert.deepEqual((await (await getBrand(rotatedAlpha)).json()).obj, alpha.brand);
        fs.writeFileSync(fixtureConfig, JSON.stringify({ alpha: { ...rotatedAlpha, brand: undefined }, beta }));
        assert.equal((await getBrand(rotatedAlpha)).status, 404);
        fs.writeFileSync(fixtureConfig, JSON.stringify({ alpha: { ...rotatedAlpha, brand: { ...alpha.brand, accent: 'invalid' } }, beta }));
        assert.equal((await getBrand(rotatedAlpha)).status, 503);
        await page.goto(launchUrl(`${origin}/app/seller.php?channel=alpha`, initData(rotatedAlpha.botToken)));
        await expect(page.getByRole('heading', { name: 'فروشگاه در دسترس نیست' })).toBeVisible();
        await expect(page.getByRole('heading', { name: beta.brand.name })).toHaveCount(0);
        const denied = page.waitForResponse(response => response.url().includes('view=brand') && response.status() === 401);
        await page.goto(launchUrl(`${origin}/app/seller.php?channel=alpha`, initData(beta.botToken)));
        await denied;
        await expect(page.getByRole('heading', { name: 'فروشگاه در دسترس نیست' })).toBeVisible();
        await expect(page.getByRole('button', { name: /اشتراک ۳۰ روزه/ })).toHaveCount(0);
        assert.deepEqual(pageErrors, []);

        fs.writeFileSync(fixtureConfig, JSON.stringify(channels));
        const nativeUpdate = (id, value, callback = false, customerId = customer) => {
            const from = { id: customerId, is_bot: false };
            const message = { chat: { id: customerId, type: 'private' } };
            return callback
                ? { update_id: id, callback_query: { id: String(id), from, message, data: value } }
                : { update_id: id, message: { ...message, from, text: value } };
        };
        const callbacks = message => message.reply_markup.inline_keyboard.flat().map(button => button.callback_data).filter(Boolean);
        const nativeIds = [];
        for (const [name, config] of Object.entries(channels)) {
            const native = async (update, status = 200) => assert.equal((await hook(name, config.webhookSecret, update)).status, status);
            const prior = [sent.length, acknowledgements.length];
            await native(nativeUpdate(19100, 'درخواست نمایندگی'));
            await native(nativeUpdate(19101, '/start requestagent'));
            await native(nativeUpdate(19102, 'requestagent', true));
            await native(nativeUpdate(19103, 'agentpanel', true));
            await native(nativeUpdate(19104, 'admin', true));
            await native(nativeUpdate(19105, 'ys:v:bad', true));
            assert.deepEqual([sent.length, acknowledgements.length], prior);
            await native(nativeUpdate(19106, '/services'));
            const services = sent.at(-1).message;
            assert.match(services.text, /سرویس‌های من/);
            assert.ok(callbacks(services).includes('ys:o:' + invoiceIds[nativeIds.length]));
            assert.ok(!callbacks(services).includes('ys:o:' + invoiceIds[1 - nativeIds.length]));
            await native(nativeUpdate(19107, 'ys:v:0', true, customer + 1));
            assert.ok(!callbacks(sent.at(-1).message).some(value => value.startsWith('ys:o:')));
            await native(nativeUpdate(19108, '/account'));
            assert.ok(sent.at(-1).message.text.includes(String(customer)));
            await native(nativeUpdate(19109, '/support'));
            assert.ok(sent.at(-1).message.text.includes('پشتیبانی'));
            await native(nativeUpdate(19110, '/help'));
            assert.ok(sent.at(-1).message.text.includes('/services'));
            await native(nativeUpdate(19001, '/shop'));
            assert.match(sent.at(-1).message.text, new RegExp(config.brand.name));
            const quoteButton = callbacks(sent.at(-1).message).find(value => value.startsWith('ys:q:'));
            assert.ok(quoteButton, 'The seller catalog must support a native quote');
            await native(nativeUpdate(19002, quoteButton, true));
            assert.match(sent.at(-1).message.text, /89,000 تومان/);
            const confirm = callbacks(sent.at(-1).message).find(value => value.startsWith('ys:p:'));
            assert.ok(confirm, 'The quote must require a separate confirmation');

            const issue = nativeUpdate(19003, confirm, true);
            const previousResponses = sent.length;
            rateLimitedChannel = name;
            await native(issue, 503);
            await native(issue);
            await native(issue);
            assert.equal(sent.length, previousResponses + 1);
            assert.match(sent.at(-1).message.text, /در انتظار پرداخت/);
            assert.ok(acknowledgements.some(entry => entry.channel === name && entry.message.callback_query_id === '19003'));
            const id = sent.at(-1).message.text.match(/\b[0-9a-f]{32}\b/)[0];
            nativeIds.push(id);
            const direct = new URL(sent.at(-1).message.reply_markup.inline_keyboard.flat()
                .find(button => button.web_app?.url.includes('&invoice=')).web_app.url);
            assert.equal(direct.searchParams.get('channel'), name);
            assert.equal(direct.searchParams.get('invoice'), id);
            await page.goto(launchUrl(origin + direct.pathname + direct.search, initData(config.botToken)));
            await expect(page.locator('[data-invoice-id]')).toHaveAttribute('data-invoice-id', id);
            direct.searchParams.set('invoice', invoiceIds[1 - (nativeIds.length - 1)]);
            await page.goto(launchUrl(origin + direct.pathname + direct.search, initData(config.botToken)));
            await expect(page.getByRole('heading', { name: 'سفارش در دسترس نیست' })).toBeVisible();
            await expect(page.locator('[data-invoice-id]')).toHaveCount(0);
            await native(nativeUpdate(19004, '/orders'));
            assert.ok(callbacks(sent.at(-1).message).includes('ys:o:' + id));
            await native(nativeUpdate(19005, 'ys:o:' + id, true, customer + 1));
            assert.match(sent.at(-1).message.text, /در دسترس نیست/);
            assert.ok(!sent.at(-1).message.text.includes(id));
        }
        assert.notEqual(nativeIds[0], nativeIds[1]);
        for (const [index, [name, config]] of Object.entries(channels).entries()) {
            const foreignId = nativeIds[1 - index];
            assert.equal((await hook(name, config.webhookSecret, nativeUpdate(19006, 'ys:o:' + foreignId, true))).status, 200);
            assert.match(sent.at(-1).message.text, /در دسترس نیست/);
            assert.ok(!sent.at(-1).message.text.includes(foreignId));
        }
        const finalSnapshot = JSON.parse(await runPhp(['scripts/tests/fixtures/seller-bots.php', 'snapshot'], env));
        const createdByBot = finalSnapshot.invoices.filter(order => order.request_reference.startsWith('bot:'));
        assert.deepEqual(createdByBot.map(order => Number(order.tenant_id)), [21, 22]);
        assert.equal(finalSnapshot.payments, 2);
        console.log('Two seller shops and native bots: scoped orders, explicit confirmation, retry-safe issuance, completed deliveries, refunds and campaign consent passed.');
    } finally {
        await browser?.close();
        for (const child of [server, provider]) {
            if (child && child.exitCode === null) {
                const exited = once(child, 'exit');
                child.kill();
                await exited;
            }
        }
        mockBotApi.close();
        fs.rmSync(lab, { recursive: true, force: true });
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
