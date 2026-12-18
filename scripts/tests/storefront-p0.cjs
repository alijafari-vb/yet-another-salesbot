const assert = require('node:assert/strict');
const { spawn, spawnSync, execFileSync } = require('node:child_process');
const { createHmac, randomBytes } = require('node:crypto');
const { once } = require('node:events');
const fs = require('node:fs');
const http = require('node:http');
const https = require('node:https');
const os = require('node:os');
const path = require('node:path');
const { chromium, expect } = require('playwright/test');

const root = path.resolve(__dirname, '../..');
const php = process.env.FAOXIMA_TEST_PHP || 'php';
const lab = fs.mkdtempSync(path.join(os.tmpdir(), 'yasb-storefront-'));
const screenshotDir = process.env.YASB_STOREFRONT_SCREENSHOTS;
const token = () => randomBytes(32).toString('hex');
const shops = Object.fromEntries(['alpha', 'beta'].map((name, i) => [name, {
    sellerId: 21 + i, botToken: `${101 + i}:${token()}`, reportKey: token(),
    forappKey: token(), forappAccount: `${name}-web-collection`,
    paymentInstructions: 'مبلغ فاکتور را طبق اطلاعات پرداخت فروشنده واریز کنید.',
    brand: { name: i === 0 ? 'فروشگاه اصلی' : 'فروشگاه نماینده', mark: i === 0 ? 'ا' : 'ن', accent: i === 0 ? '#64a8e8' : '#7fc987' },
    offers: { standard: { target: 'standard', label: 'اشتراک ۳۰ روزه', finalPrice: 89000, wholesalePrice: 54000,
        renewalPrice: 45000, renewalWholesalePrice: 28000 } },
}]));
const routes = Object.fromEntries(['alpha', 'beta'].map((name, i) => [21 + i, { standard: { driver: 'rebecca',
    panelCode: name, rebeccaAdminId: 51 + i, serviceId: 71 + i, durationDays: 30, dataLimitBytes: 10737418240 } }]));
const routeFile = 'scripts/tests/fixtures/seller-bots.php';
const key = token();
const customer = 710000010002;

async function startPhp(env, router) {
    const child = spawn(php, ['-d', `session.save_path=${lab}`, '-S', '127.0.0.1:0', '-t', root, router], { cwd: root, env });
    const output = /http:\/\/127\.0\.0\.1:[0-9]+/;
    const url = await new Promise((resolve, reject) => {
        child.once('error', reject);
        child.once('exit', () => reject(new Error('Fixture PHP server exited')));
        child.stderr.on('data', chunk => {
            if (String(chunk).includes('[checkout-draft]')) process.stderr.write(chunk);
            const match = String(chunk).match(output);
            if (match) resolve(match[0]);
        });
    });
    return { child, url };
}

function runPhp(env, args, expectedExit = 0) {
    const execution = spawnSync(php, args, { cwd: root, env, encoding: 'utf8' });
    assert.equal(execution.status, expectedExit, execution.stderr);
    return execution.stdout;
}

function listen(server) {
    server.listen(0, '127.0.0.1');
    return once(server, 'listening').then(() => server.address().port);
}

function initData(botToken) {
    const fields = { auth_date: String(Math.floor(Date.now() / 1000)), user: JSON.stringify({ id: customer }) };
    fields.hash = createHmac('sha256', createHmac('sha256', 'WebAppData').update(botToken).digest())
        .update(`auth_date=${fields.auth_date}\nuser=${fields.user}`).digest('hex');
    return new URLSearchParams(fields).toString();
}

(async () => {
    assert.match(process.env.FAOXIMA_TEST_DSN ?? '', /^mysql:host=127\.0\.0\.1;dbname=yasb_seller_[a-z0-9_]+;charset=utf8mb4$/);
    execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
        '-subj', '/CN=localhost', '-keyout', path.join(lab, 'key.pem'), '-out', path.join(lab, 'cert.pem')], { stdio: 'ignore' });
    const unreachable = http.createServer();
    const botPort = await listen(unreachable);
    await new Promise(resolve => unreachable.close(resolve));
    const bot = `http://127.0.0.1:${botPort}`;
    await assert.rejects(fetch(bot), /fetch failed/);

    const upstreams = new Map();
    const gateway = https.createServer({ key: fs.readFileSync(path.join(lab, 'key.pem')), cert: fs.readFileSync(path.join(lab, 'cert.pem')) }, (req, res) => {
        const upstream = upstreams.get(req.headers.host);
        if (!upstream) return res.writeHead(421).end();
        const upstreamRequest = http.request(upstream + req.url, { method: req.method, headers: req.headers }, response => {
            res.writeHead(response.statusCode, response.headers);
            response.pipe(res);
        });
        upstreamRequest.on('error', () => res.writeHead(502).end());
        req.pipe(upstreamRequest);
    });
    const port = await listen(gateway);
    const origin = `https://127.0.0.1:${port}`;
    const alternateOrigin = `https://localhost:${port}`;
    const env = { ...process.env, FAOXIMA_CHECKOUT_DRAFT_CHANNELS: JSON.stringify(shops),
        FAOXIMA_CHECKOUT_DELIVERY_ROUTES: JSON.stringify(routes), FAOXIMA_STOREFRONT_WEB_ORIGIN: origin, FAOXIMA_STOREFRONT_WEB_ISSUER: 'fixture-local',
        FAOXIMA_SELLER_BOT_FIXTURE_API: bot, YASB_SELLER_FIXTURE_PATH: lab,
        YASB_STOREFRONT_FIXTURE_KEY: key, YASB_LEGACY_FORAPP_KEY: token() };
    let browser, app, alternateApp, provider;
    try {
        runPhp(env, [routeFile, 'setup']);
        app = await startPhp(env, routeFile);
        upstreams.set(new URL(origin).host, app.url);
        alternateApp = await startPhp({ ...env, FAOXIMA_STOREFRONT_WEB_ORIGIN: alternateOrigin }, routeFile);
        upstreams.set(new URL(alternateOrigin).host, alternateApp.url);
        const statePath = path.join(lab, 'rebecca.json');
        fs.writeFileSync(statePath, JSON.stringify(Object.fromEntries(['alpha', 'beta'].map(name =>
            [name, { accounts: {}, creates: 0, readUnavailable: false, loseRenewalReply: true }]))));
        fs.writeFileSync(statePath + '.release', '');
        provider = await startPhp({ ...env, FAOXIMA_MARZBAN_FIXTURE_STATE: statePath }, 'scripts/tests/fixtures/checkout-rebecca.php');
        runPhp(env, [routeFile, 'panels', provider.url]);
        const bin = process.env.CHROMIUM_BIN;
        browser = await chromium.launch({ executablePath: bin, args: ['--no-sandbox'] });
        const context = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 390, height: 900 } });
        const foreignRequests = [];
        await context.route('**/*', route => {
            if (new URL(route.request().url()).origin === origin) return route.continue();
            foreignRequests.push(route.request().url());
            return route.abort();
        });
        const page = await context.newPage();
        const api = (name, query, options) => context.request.fetch(
            `${origin}/api/storefront.php?channel=${name}${query ? '&' + query : ''}`, options);
        const post = (name, body) => api(name, '', { method: 'POST', headers: { Origin: origin }, data: body });
        const worker = path.join(lab, 'scripts', 'checkout-delivery.php');
        const sales = [];
        let firstCookie;
        const renewals = [];
        for (const [index, [name, shop]] of Object.entries(shops).entries()) {
            await page.setViewportSize({ width: index === 0 ? 390 : 1440, height: 900 });
            await page.emulateMedia({ colorScheme: index === 0 ? 'dark' : 'light' });
            await page.goto(`${origin}/app/storefront.php?channel=${name}`);
            await expect(page.getByRole('button', { name: 'ورود به فروشگاه' })).toBeVisible();
            assert.equal((await api(name, 'view=offers')).status(), 401);
            assert.equal((await api(name, 'session=start', { method: 'POST', headers: {
                Origin: origin, 'X-FAOXIMA-AUTHENTICATED-SUBJECT': 'forged', 'X-FAOXIMA-AUTHENTICATED-SELLER': String(shop.sellerId),
                'X-Telegram-Init-Data': initData(shop.botToken),
            } })).status(), 401);
            const authorization = name + ':' + key;
            assert.equal((await api(name, 'session=start', { method: 'POST', headers: {
                Origin: 'https://other.invalid', 'X-Fixture-Web-Login': authorization,
            } })).status(), 403);
            await page.route('**/api/storefront.php?*session=start*', route => route.continue({
                headers: { ...route.request().headers(), 'X-Fixture-Web-Login': authorization },
            }));
            await page.getByRole('button', { name: 'ورود به فروشگاه' }).click();
            await expect(page.getByRole('heading', { name: shop.brand.name })).toBeVisible();
            assert.equal(await page.evaluate(() => Boolean(window.Telegram)), false);
            if (index === 1) {
                assert.equal((await api('alpha', 'view=offers')).status(), 200, 'A second seller login rotated the first seller session');
                assert.equal((await (await api('alpha', 'view=brand')).json()).obj.name, shops.alpha.brand.name);
            }
            const cookie = (await context.cookies(origin)).find(c => c.name.startsWith('__Host-yasb_storefront_')
                && c.name !== firstCookie?.name);
            assert.ok(cookie?.secure && cookie.httpOnly && cookie.sameSite === 'Strict'
                && cookie.domain === '127.0.0.1' && cookie.path === '/', 'Web login should install a host-only storefront cookie');
            if (index === 0) firstCookie = cookie;
            const offerResponse = await api(name, 'view=offers');
            assert.equal(offerResponse.headers()['x-yasb-checkout-version'], '1');
            assert.match(offerResponse.headers()['cache-control'] ?? '', /\bno-store\b/);
            assert.equal((await api(name, 'view=offers', { headers: { 'X-YASB-Checkout-Version': '2' } })).status(), 400);
            const offers = await offerResponse.json();
            const botOffers = await (await context.request.get(`${origin}/api/checkout-draft.php?channel=${name}&view=offers`, {
                headers: { 'X-Telegram-Init-Data': initData(shop.botToken) },
            })).json();
            assert.deepEqual(offers.obj, botOffers.obj);

            await page.getByRole('button', { name: /اشتراک ۳۰ روزه/ }).click();
            const invoice = page.locator('[data-invoice-id]');
            await expect(page.getByRole('heading', { name: 'سفارش ثبت شد' })).toBeVisible();
            const purchased = await invoice.getAttribute('data-invoice-id');
            assert.match(purchased, /^[0-9a-f]{32}$/);
            if (!fs.existsSync(worker)) {
                fs.mkdirSync(path.dirname(worker));
                fs.copyFileSync(path.join(root, 'scripts', 'checkout-delivery.php'), worker);
            }
            const pay = async (invoiceId, paymentId, amountToman, delivery) => {
                const reference = `${name}-${paymentId}`;
                const response = await context.request.post(`${origin}/payment/forapp.php?account=${shop.forappAccount}`, {
                    headers: { 'X-API-Key': shop.forappKey, 'Idempotency-Key': reference },
                    data: { id: reference, amount: amountToman, unit: 'toman', test: false, is_deposit: true,
                        sender: 'Fixture Bank', body: `Fixture SMS ${reference}`, received_at_ms: collectionTimes[paymentId] },
                });
                assert.equal(response.status(), 200);
                assert.deepEqual((await response.json()).payment, { status: delivery, invoice_id: invoiceId });
            };
            const collectionTimes = {};
            await expect(page.locator('.seller-payment')).toContainText('مبلغ فاکتور');
            if (screenshotDir && index === 0) {
                fs.mkdirSync(screenshotDir, { recursive: true });
                await page.screenshot({ path: path.join(screenshotDir, 'alpha-web-purchase.png'), animations: 'disabled', fullPage: true });
            }
            await new Promise(resolve => setTimeout(resolve, 1100));
            collectionTimes.buy = Date.now();
            await pay(purchased, 'buy', 89000, 'ready_for_delivery');
            if (index === 0) assert.equal(JSON.parse(runPhp(env, [worker, String(shop.sellerId), purchased], 3)).status, 'retry');
            assert.equal(JSON.parse(runPhp(env, [worker, String(shop.sellerId), purchased])).status, 'delivered');
            const before = JSON.parse(fs.readFileSync(statePath, 'utf8'))[name].accounts[purchased];
            const purchaseDetail = await api(name, `invoiceId=${purchased}`);
            assert.equal(purchaseDetail.status(), 200, await purchaseDetail.text());
            await page.getByRole('button', { name: 'بررسی وضعیت سفارش' }).click();
            await expect(page.getByRole('button', { name: /تمدید ۳۰ روزه/ })).toBeVisible();
            await page.getByRole('button', { name: /تمدید ۳۰ روزه/ }).click();
            await expect(invoice).not.toHaveAttribute('data-invoice-id', purchased);
            const renewed = await invoice.getAttribute('data-invoice-id');
            const quoteRequest = { requestReference: 'another-attempt', offer: 'standard', renewalOf: purchased };
            const otherQuote = await post(name, quoteRequest);
            assert.equal(otherQuote.status(), 200);
            const second = await post(name, { draftId: (await otherQuote.json()).obj.draftId });
            assert.equal(second.status(), 409);
            await expect(page.locator('.seller-payment')).toContainText('مبلغ فاکتور');
            await new Promise(resolve => setTimeout(resolve, 1100));
            collectionTimes.renew = Date.now();
            await pay(renewed, 'renew', 45000, 'ready_for_delivery');
            assert.equal(JSON.parse(runPhp(env, [worker, String(shop.sellerId), renewed], 3)).status, 'retry');
            assert.equal(JSON.parse(runPhp(env, [worker, String(shop.sellerId), renewed])).status, 'delivered');
            assert.equal(JSON.parse(runPhp(env, [worker, String(shop.sellerId), renewed])).status, 'delivered');
            await pay(renewed, 'renew', 45000, 'delivered');
            const state = JSON.parse(fs.readFileSync(statePath, 'utf8'))[name];
            assert.equal(state.creates, 1);
            assert.equal(state.renewals, 1);
            assert.equal(state.accounts[purchased].expire, before.expire + 30 * 86400);
            assert.equal(state.accounts[purchased].data_limit, before.data_limit);
            assert.equal(state.accounts[purchased].id, before.id);
            await page.getByRole('button', { name: 'بررسی وضعیت سفارش' }).click();
            await expect(page.getByText('تمدید انجام شد')).toBeVisible();
            await expect(page.getByRole('heading', { name: 'جزئیات سفارش' })).toBeFocused();
            await expect(page.getByRole('textbox', { name: 'لینک اشتراک' })).toHaveValue(`${provider.url}/${name}/sub/${purchased}`);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
            if (screenshotDir) {
                fs.mkdirSync(screenshotDir, { recursive: true });
                await page.screenshot({ path: path.join(screenshotDir, `${name}-web-renewal.png`), animations: 'disabled', fullPage: true });
            }
            const other = index === 0 ? 'beta' : 'alpha';
            assert.equal((await api(other, `invoiceId=${renewed}`)).status(), index === 0 ? 401 : 404);
            if (index === 1) {
                assert.equal((await api(name, `invoiceId=${sales[0]}`)).status(), 404);
                assert.equal((await post(name, { requestReference: 'other-seller', offer: 'standard', renewalOf: sales[0] })).status(), 404);
            }
            const miniAppAccess = await context.request.get(`${origin}/api/checkout-draft.php?channel=${name}&invoiceId=${purchased}`, {
                headers: { 'X-Telegram-Init-Data': initData(shop.botToken) },
            });
            assert.equal(miniAppAccess.status(), 404);
            sales.push(purchased);
            renewals.push(renewed);
        }
        assert.equal(new Set(sales).size, 2);

        const alternateUrl = `${alternateOrigin}/api/storefront.php?channel=alpha`;
        const alt = (query, options) => context.request.fetch(`${alternateUrl}&${query}`, options);
        assert.equal((await context.cookies(alternateOrigin)).length, 0, 'Primary hostname cookies must not reach the other origin');
        assert.equal((await alt('view=offers')).status(), 401);
        const alternateLogin = { method: 'POST', headers: { Origin: alternateOrigin, 'X-Fixture-Web-Login': `alpha:${key}` }, data: {} };
        assert.equal((await alt('session=start', alternateLogin)).status(), 200);
        const [aliasCookie] = await context.cookies(alternateOrigin);
        assert.ok(aliasCookie.name.startsWith('__Host-yasb_storefront_') && aliasCookie.name !== firstCookie.name);
        const alternateOrder = await alt(`invoiceId=${sales[0]}`);
        assert.equal(alternateOrder.status(), 200, 'The same verified customer should see their invoice on the other host');
        assert.match(alternateOrder.headers()['cache-control'] ?? '', /\bno-store\b/);
        const unboundBrowser = await browser.newContext({ ignoreHTTPSErrors: true });
        try {
            const response = await unboundBrowser.request.get(`${alternateUrl}&invoiceId=${sales[0]}`, {
                headers: { Cookie: `${aliasCookie.name}=${firstCookie.value}` },
            });
            assert.equal(response.status(), 401, 'A session saved for another origin must fail server-side');
            const isolatedLogin = await unboundBrowser.request.fetch(`${alternateUrl}&session=start`, {
                ...alternateLogin,
                headers: { ...alternateLogin.headers, Cookie: `${aliasCookie.name}=${firstCookie.value}` },
            });
            assert.equal(isolatedLogin.status(), 200);
            assert.equal((await api('alpha', `invoiceId=${sales[0]}`)).status(), 200,
                'Logging in on another origin must not rotate a foreign session');
        } finally {
            await unboundBrowser.close();
        }
        assert.equal((await alt('session=end', { method: 'POST', headers: { Origin: alternateOrigin }, data: {} })).status(), 200);
        assert.equal((await alt(`invoiceId=${sales[0]}`)).status(), 401);
        assert.equal((await api('alpha', `invoiceId=${sales[0]}`)).status(), 200);
        assert.equal((await api('beta', `invoiceId=${sales[1]}`)).status(), 200);
        assert.deepEqual(foreignRequests, []);
        assert.equal(JSON.parse(runPhp(env, [routeFile, 'snapshot'])).payments, 4);
        runPhp(env, [routeFile, 'expire', renewals[1]]);
        const accountSwapQuote = await post('beta', { requestReference: 'replacement-guard', offer: 'standard', renewalOf: sales[1] });
        assert.equal(accountSwapQuote.status(), 200);
        const accountSwapInvoice = await post('beta', { draftId: (await accountSwapQuote.json()).obj.draftId });
        assert.equal(accountSwapInvoice.status(), 200);
        const guarded = (await accountSwapInvoice.json()).obj.invoiceId;
        await new Promise(resolve => setTimeout(resolve, 1100));
        const receipt = await context.request.post(`${origin}/payment/forapp.php?account=${shops.beta.forappAccount}`, {
            headers: { 'X-API-Key': shops.beta.forappKey, 'Idempotency-Key': 'replacement-guard-payment' },
            data: { id: 'replacement-guard-payment', amount: 45000, unit: 'toman', test: false, is_deposit: true,
                sender: 'Fixture Bank', body: 'fixture renewal with replaced account', received_at_ms: Date.now() },
        });
        const guardReceipt = (await receipt.json()).payment;
        assert.deepEqual(guardReceipt, { status: 'ready_for_delivery', invoice_id: guarded });
        const data = JSON.parse(fs.readFileSync(statePath, 'utf8'));
        data.beta.accounts[sales[1]].id++;
        fs.writeFileSync(statePath, JSON.stringify(data));
        assert.equal(JSON.parse(runPhp(env, [worker, '22', guarded], 3)).status, 'review_required');
        assert.equal(JSON.parse(runPhp(env, [worker, '22', guarded], 3)).status, 'review_required');
        assert.equal(JSON.parse(fs.readFileSync(statePath, 'utf8')).beta.renewals, 1);
        assert.equal((await (await api('beta', `invoiceId=${guarded}`)).json()).obj.status, 'review_required');
        assert.equal(JSON.parse(runPhp(env, [routeFile, 'snapshot'])).payments, 5);
        for (const [name, shop] of Object.entries(shops)) {
            const report = await context.request.get(`${origin}/api/checkout-draft.php?channel=${name}&export=seller-credit`, {
                headers: { Authorization: `Bearer ${shop.reportKey}` },
            });
            assert.equal(report.status(), 200);
            const balance = (await report.json()).obj;
            assert.equal(balance.outstandingToman, 82000);
            assert.equal(balance.reservedToman, name === 'beta' ? 28000 : 0);
            assert.equal(balance.reconciled, true);
        }
        await page.getByRole('button', { name: 'خروج' }).click();
        await expect(page.getByRole('button', { name: 'ورود به فروشگاه' })).toBeVisible();
        assert.equal((await api('beta', `invoiceId=${sales[1]}`)).status(), 401);
        assert.equal((await api('alpha', `invoiceId=${sales[0]}`)).status(), 200, 'Beta logout must preserve Alpha in the same browser');
        assert.equal((await context.cookies(origin)).find(cookie => cookie.name === firstCookie.name)?.value, firstCookie.value);
        const alphaTab = await context.newPage();
        await alphaTab.goto(`${origin}/app/storefront.php?channel=alpha`);
        await expect(alphaTab.getByRole('heading', { name: shops.alpha.brand.name })).toBeVisible();
        if (screenshotDir) {
            for (const [tab, file] of [[alphaTab, 'alpha-session-active.png'], [page, 'beta-session-ended.png']]) {
                await tab.setViewportSize({ width: 390, height: 760 });
                await tab.emulateMedia({ colorScheme: 'dark', reducedMotion: 'reduce' });
                await tab.screenshot({ path: path.join(screenshotDir, file), animations: 'disabled', fullPage: true });
            }
        }
        await alphaTab.close();
        console.log('Storefront browser sessions: two sellers on one hostname and one seller on two HTTPS hostnames, scoped cookies, origin binding, independent logout, and no-store passed.');
        console.log('Storefront P0: 2 independent web shops, 2 purchases and 2 single-effect renewals, 4 verified payments, 0 foreign browser requests with Bot API offline; provider account replacement held for review without a mutation.');
    } finally {
        await browser?.close();
        for (const process of [app?.child, alternateApp?.child, provider?.child]) process?.kill();
        gateway.close();
        fs.rmSync(lab, { recursive: true, force: true });
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
