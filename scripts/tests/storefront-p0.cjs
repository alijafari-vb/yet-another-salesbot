const assert = require('node:assert/strict');
const { spawn, spawnSync, execFileSync } = require('node:child_process');
const { createHash, createHmac, randomBytes } = require('node:crypto');
const { once } = require('node:events');
const fs = require('node:fs');
const http = require('node:http');
const https = require('node:https');
const os = require('node:os');
const path = require('node:path');
const { chromium, expect } = require('playwright/test');
const { exerciseStorefrontPwa } = require('./fixtures/storefront-pwa.cjs');
const { storefrontNoticeFixture } = require('./fixtures/storefront-rename.cjs');
const { accessibilitySuite, themes, widths } = require('./fixtures/accessibility.cjs');

const checkout = path.resolve(__dirname, '../..');
const php = process.env.FAOXIMA_TEST_PHP || 'php';
const lab = fs.mkdtempSync(path.join(process.env.YASB_STOREFRONT_WORK_DIR || os.tmpdir(), 'yasb-storefront-'));
const root = path.join(lab, 'product');
const screenshotDir = process.env.YASB_STOREFRONT_SCREENSHOTS;
const accessibility = accessibilitySuite('storefront');
const token = () => randomBytes(32).toString('hex');
const shops = Object.fromEntries(['alpha', 'beta'].map((name, i) => [name, {
    independentStore: true, sellerId: 21 + i, botToken: `${101 + i}:${token()}`, reportKey: token(),
    identityApp: `${name}_fixture_bot/shop`, paymentSigningKey: token(),
    forappKey: token(), forappAccount: `${name}-web-collection`,
    paymentInstructions: `مبلغ فاکتور را به مقصد آزمایشی TEST-${name} واریز کنید.`,
    brand: { name: i === 0 ? 'فروشگاه اصلی' : 'فروشگاه نماینده', mark: i === 0 ? 'ا' : 'ن', accent: i === 0 ? '#64a8e8' : '#7fc987' },
    offers: { standard: { target: 'standard', label: 'اشتراک ۳۰ روزه', finalPrice: 89000, wholesalePrice: 54000,
        loyaltyPoints: i === 0 ? 11 : 13, renewalPrice: 45000, renewalWholesalePrice: 28000, renewalLoyaltyPoints: i === 0 ? 7 : 5 } },
}]));
const routes = Object.fromEntries(['alpha', 'beta'].map((name, i) => [21 + i, { standard: { driver: 'rebecca',
    panelCode: name, rebeccaAdminId: 51 + i, serviceId: 71 + i, durationDays: 30, dataLimitBytes: 10737418240 } }]));
const routeFile = 'scripts/tests/fixtures/seller-bots.php';
const key = token();
const noticePeer = { name: 'storefront-fixture', key: token() };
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

function initData(botToken, startParam, userId = customer, authDate = Math.floor(Date.now() / 1000)) {
    const fields = { auth_date: String(authDate), user: JSON.stringify({ id: userId }) };
    if (startParam) fields.start_param = startParam;
    const payload = Object.keys(fields).sort().map(key => `${key}=${fields[key]}`).join('\n');
    fields.hash = createHmac('sha256', createHmac('sha256', 'WebAppData').update(botToken).digest())
        .update(payload).digest('hex');
    return new URLSearchParams(fields).toString();
}

function miniAppUrl(origin, channel, proof) {
    return `${origin}/app/seller.php?channel=${channel}#${new URLSearchParams({
        tgWebAppData: proof, tgWebAppPlatform: 'weba', tgWebAppVersion: '8.0',
        tgWebAppThemeParams: JSON.stringify({ bg_color: '#1b1b1d' }),
    })}`;
}

(async () => {
    assert.match(process.env.FAOXIMA_TEST_DSN ?? '', /^mysql:host=127\.0\.0\.1;dbname=yasb_seller_[a-z0-9_]+;charset=utf8mb4$/);
    fs.cpSync(checkout, root, { recursive: true,
        filter: file => !['.git', 'node_modules'].includes(path.basename(file)) });
    execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
        '-subj', '/CN=localhost', '-addext', 'subjectAltName=DNS:localhost,IP:127.0.0.1',
        '-keyout', path.join(lab, 'key.pem'), '-out', path.join(lab, 'cert.pem')], { stdio: 'ignore' });
    const publicKey = execFileSync('openssl', ['x509', '-in', path.join(lab, 'cert.pem'), '-pubkey', '-noout']);
    const pin = createHash('sha256').update(execFileSync('openssl', ['pkey', '-pubin', '-outform', 'DER'], { input: publicKey })).digest('base64');
    const unreachable = http.createServer();
    const botPort = await listen(unreachable);
    await new Promise(resolve => unreachable.close(resolve));
    const bot = `http://127.0.0.1:${botPort}`;
    await assert.rejects(fetch(bot), /fetch failed/);

    const upstreams = new Map();
    let unavailableAsset = false;
    let requireAssetCookie = false;
    const gateway = https.createServer({ key: fs.readFileSync(path.join(lab, 'key.pem')), cert: fs.readFileSync(path.join(lab, 'cert.pem')) }, (req, res) => {
        const upstream = upstreams.get(req.headers.host);
        if (!upstream) return res.writeHead(421).end();
        if (requireAssetCookie && ['/app/assets/css/seller-store.css?', '/app/storefront-manifest.php?']
            .some(prefix => req.url.startsWith(prefix))
            && !req.headers.cookie?.split('; ').includes('fixture_asset_gate=allowed')) {
            return res.writeHead(303, { Location: '/fixture-gate-login' }).end();
        }
        if (unavailableAsset && req.url.startsWith('/app/assets/css/seller-store.css?')) return res.writeHead(503).end();
        if (req.url === '/alpha/' || req.url === '/beta/') {
            return res.writeHead(302, { Location: '/app/storefront.php?channel=' + req.url.split('/')[1] }).end();
        }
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
    const env = { ...process.env, YASB_STOREFRONT_UI: 'legacy', YASB_INDIVIDUAL_GATEWAY: '1', FAOXIMA_CHECKOUT_DRAFT_CHANNELS: JSON.stringify(shops),
        FAOXIMA_CHECKOUT_GATEWAY_PEERS: JSON.stringify({ [noticePeer.name]: { key: noticePeer.key, channels: Object.keys(shops) } }),
        FAOXIMA_CHECKOUT_DELIVERY_ROUTES: JSON.stringify(routes), FAOXIMA_STOREFRONT_WEB_ORIGIN: origin, FAOXIMA_STOREFRONT_WEB_ISSUER: 'fixture-local',
        FAOXIMA_SELLER_BOT_FIXTURE_API: bot, YASB_SELLER_FIXTURE_PATH: lab,
        YASB_STOREFRONT_FIXTURE_KEY: key, YASB_LEGACY_FORAPP_KEY: token(), YASB_TEST_LINK_ORIGIN: origin };
    if (!process.env.YASB_WEB_CUSTOMER) {
        env.YASB_WEB_LOGIN_SOCKET = path.join(lab, 'legacy.sock');
        shops.alpha.webhookSecret = token();
        shops.alpha.supportKey = token();
        env.FAOXIMA_CHECKOUT_DRAFT_CHANNELS = JSON.stringify(shops);
    }
    let browser, app, alternateApp, provider;
    const customerTest = require('./fixtures/storefront-customer.cjs');
    try {
        runPhp(env, [routeFile, 'setup']);
        if (process.env.YASB_TEST_DESIGN === '1') {
            env.YASB_STOREFRONT_UI = 'design';
            env.YASB_INDIVIDUAL_GATEWAY = '0';
            env.FAOXIMA_PRIMARY_CHECKOUT_CHANNEL = 'alpha';
            runPhp(env, [routeFile, 'enable-migration']);
        }
        if (process.env.YASB_WEB_CUSTOMER) {
            for (const shop of Object.values(shops)) shop.supportKey = token();
            shops.alpha.registrationOwner = 710000010002;
            shops.alpha.webhookSecret = token();
            shops.beta.platformSupportKey = token();
            delete shops.beta.botToken;
            delete shops.beta.identityApp;
            shops.beta.webOnly = true;
            const slot = { ...shops.beta, sellerId: 23, publicationSource: 'alpha',
                forappKey: token(), forappAccount: 'slot-collection', paymentSigningKey: token(),
                supportKey: token(), platformSupportKey: token(), reportKey: token(),
                brand: { ...shops.beta.brand, name: 'جایگاه وب' } };
            env.FAOXIMA_CHECKOUT_DRAFT_CHANNELS = JSON.stringify({ ...shops, slot });
            env.FAOXIMA_CHECKOUT_DELIVERY_ROUTES = JSON.stringify({ ...routes,
                23: { standard: { ...routes[22].standard, panelCode: 'gamma', rebeccaAdminId: 53, serviceId: 73 } } });
            env.YASB_INDIVIDUAL_GATEWAY = '0';
            env.YASB_FREE_SELLER_AUTO = JSON.stringify({ origin, channel: 'alpha', seller: 21, wholesaleToman: 54000 });
            delete env.YASB_WEB_LOGIN_SOCKET;
            runPhp(env, [routeFile, 'web-admin']);
            const enrollment = 'scripts/tests/fixtures/seller-enrollment.php';
            const owner = token().slice(0, 32);
            runPhp(env, [enrollment, 'setup', owner]);
            const apply = () => require('node:util').promisify(require('node:child_process').execFile)(
                php, [enrollment, 'apply', owner], { cwd: root, env });
            const applications = await Promise.all([apply(), apply()]);
            assert.match(applications[0].stdout, /^[A-F0-9]{32}$/);
            assert.equal(applications[0].stdout, applications[1].stdout);
            runPhp(env, [enrollment, 'verify', owner]);
            await require('./fixtures/seller-review.cjs')(php, root, env);
            console.log('Seller application: same reference, one membership, one draft, stale writes and revoked access rejected.');
            // Only the disposable panel copy uses a simulated administrator and a minimal shell.
            fs.writeFileSync(path.join(root, 'config.php'), `<?php
                $pdo = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'));`);
            fs.writeFileSync(path.join(root, 'panel/header.php'), '');
            fs.writeFileSync(path.join(root, 'panel/lib/ad_boot.php'), `<?php
                if (!hash_equals(getenv('YASB_STOREFRONT_FIXTURE_KEY'), $_SERVER['HTTP_X_FIXTURE_ADMIN'] ?? '')) {
                    http_response_code(403);
                    exit;
                }
                $_SESSION['user'] = 'fixture-admin';`);
        }
        app = await startPhp(env, routeFile);
        upstreams.set(new URL(origin).host, app.url);
        const alternateEnv = { ...env, FAOXIMA_STOREFRONT_WEB_ORIGIN: alternateOrigin };
        if (process.env.YASB_WEB_CUSTOMER) {
            delete alternateEnv.YASB_FREE_SELLER_AUTO;
            alternateEnv.YASB_MANUAL_SELLER = JSON.stringify({ origin: alternateOrigin, channel: 'alpha', seller: 21,
                wholesaleToman: 54000, feeToman: 1200 });
            alternateEnv.YASB_SELLER_REVIEWERS = JSON.stringify(['fixture-admin']);
            // The router writes config.php and copies the endpoint on every request.
            // Race the same unique key in SQL, never truncate another PHP worker's files.
            alternateEnv.YASB_SELLER_FIXTURE_PATH = fs.mkdtempSync(path.join(lab, 'alternate-'));
        }
        alternateApp = await startPhp(alternateEnv, routeFile);
        upstreams.set(new URL(alternateOrigin).host, alternateApp.url);
        const statePath = path.join(lab, 'rebecca.json');
        const fixturePanels = process.env.YASB_WEB_CUSTOMER ? ['alpha', 'beta', 'gamma'] : ['alpha', 'beta'];
        fs.writeFileSync(statePath, JSON.stringify(Object.fromEntries(fixturePanels.map(name =>
            [name, { accounts: {}, creates: 0, readUnavailable: false, loseRenewalReply: true }]))));
        fs.writeFileSync(statePath + '.release', '');
        provider = await startPhp({ ...env, FAOXIMA_MARZBAN_FIXTURE_STATE: statePath }, 'scripts/tests/fixtures/checkout-rebecca.php');
        runPhp(env, [routeFile, 'panels', provider.url, ...fixturePanels]);
        const bin = process.env.CHROMIUM_BIN;
        browser = await chromium.launch({ executablePath: bin, channel: bin ? undefined : 'chromium',
            args: ['--no-sandbox', '--no-proxy-server', '--ignore-certificate-errors-spki-list=' + pin] });
        if (process.env.YASB_TEST_DESIGN === '1') {
            await require('./v3-auth-smoke.cjs')({ browser, origin, root,
                mini: miniAppUrl(origin, 'alpha', initData(shops.alpha.botToken)) });
            return;
        }
        const worker = path.join(lab, 'scripts', 'checkout-delivery.php');
        const credit = path.join(lab, 'scripts', 'checkout-seller-credit.php');
        fs.mkdirSync(path.dirname(worker), { recursive: true });
        fs.copyFileSync(path.join(root, 'scripts', 'checkout-delivery.php'), worker);
        fs.copyFileSync(path.join(root, 'scripts', 'checkout-seller-credit.php'), credit);
        const setUsage = (name, invoice) => {
            const state = JSON.parse(fs.readFileSync(statePath, 'utf8'));
            state[name].accounts[invoice].used_traffic = 3221225472;
            fs.writeFileSync(statePath, JSON.stringify(state));
        };
        if (process.env.YASB_WEB_CUSTOMER) {
            const bank = await browser.newContext({ ignoreHTTPSErrors: true });
            // Simulate only the bank/Forapp boundary. No payment API credentials enter the storefront.
            const settle = async (name, invoiceId, renewal = false) => {
                const shop = shops[name];
                const reference = name + (renewal ? '-web-renew' : '-web-bank');
                if (name === 'alpha') {
                    const review = async (action, data) => {
                        const reply = await bank.request.post(origin + '/api/checkout-draft.php?channel=alpha&card=' + action, {
                            headers: { 'X-Telegram-Init-Data': initData(shop.botToken, null, shop.registrationOwner) }, data,
                        });
                        assert.equal(reply.status(), 200, action);
                        return (await reply.json()).obj;
                    };
                    if (!invoiceId) return review('register', { card: '4111111111111111' });
                    const [item] = (await review('inbox', {})).items;
                    assert.equal(item.invoice, invoiceId);
                    await review('approve', { receipt: item.receipt, amount: String(item.amount), tracking: renewal ? '34567890' : '12345678' });
                } else {
                    // A receipt in the invoice's own second must stay in review, never be credited automatically.
                    const issued = Number(runPhp(env, [routeFile, 'issued-at', invoiceId])) * 1000;
                    assert.ok(issued > 0);
                    const notify = (reference, observed) => bank.request.post(origin + '/payment/forapp.php?account=' + shop.forappAccount, {
                        headers: { 'X-API-Key': shop.forappKey, 'Idempotency-Key': reference },
                        data: { id: reference, amount: renewal ? 450000 : 890000, unit: 'rial', test: false, is_deposit: true,
                            sender: 'Fixture Bank', body: 'Fixture SMS ' + reference, received_at_ms: observed },
                    });
                    const boundary = await notify(reference + '-boundary', issued);
                    assert.deepEqual((await boundary.json()).payment, { status: 'review', reason: 'no_matching_invoice' });
                    await new Promise(resolve => setTimeout(resolve, Math.max(0, issued + 1001 - Date.now())));
                    const observed = Date.now();
                    const first = await notify(reference, observed);
                    assert.equal(first.status(), 200);
                    assert.equal((await first.json()).payment.invoice_id, invoiceId);
                    assert.equal((await notify(reference, observed)).status(), 200);
                }
                const command = [worker, String(shop.sellerId), invoiceId];
                if (renewal || name === 'alpha') assert.equal(JSON.parse(runPhp(env, command, 3)).status, 'retry');
                for (let attempt = 0; attempt < 2; attempt++) {
                    assert.equal(JSON.parse(runPhp(env, command)).status, 'delivered');
                }
                assert.equal(JSON.parse(fs.readFileSync(statePath, 'utf8'))[name].creates, 1);
                const capture = JSON.parse(runPhp(env, [credit, 'journal', name, 'capture', invoiceId]));
                const expected = renewal ? '28000' : '54000';
                assert.deepEqual(capture.lines.map(line => line.amountToman), [expected, expected]);
                if (renewal) assert.equal(JSON.parse(fs.readFileSync(statePath, 'utf8'))[name].renewals, 1);
            };

            await require('./fixtures/seller-review-ui.cjs')({ browser, origin: alternateOrigin, key,
                shop: shops.beta,
                bridge: mode => {
                    const flag = path.join(alternateEnv.YASB_SELLER_FIXTURE_PATH, 'main-agent');
                    if (!mode) return fs.unlinkSync(flag);
                    if (mode === 'approve') runPhp(alternateEnv, [routeFile, 'main-agent-link']);
                    fs.writeFileSync(flag, '');
                },
                bind: ref => JSON.parse(runPhp(alternateEnv, ['scripts/checkout-seller-credit.php', 'bind-membership', 'beta', ref])),
                fund: username => runPhp(env, [routeFile, 'application-credit', username]) });
            await customerTest.newCustomer({ browser, origin, alternateOrigin, shops, key, settle,
                setUsage,
                deliverPublished: invoiceId => {
                    for (let attempt = 0; attempt < 2; attempt++) {
                        assert.equal(JSON.parse(runPhp(env, [worker, '23', invoiceId])).status, 'delivered');
                    }
                    assert.equal(JSON.parse(fs.readFileSync(statePath, 'utf8')).gamma.creates, 1);
                },
                addImport: (seller, owner) => runPhp(env, [routeFile, 'import-service', String(seller), owner]),
                snapshot: () => JSON.parse(runPhp(env, [routeFile, 'snapshot'])) });
            await bank.close();
            console.log('Customer UI passed: two isolated shops, password signup and seller-scoped change, re-entry, invoice recovery, simulated Forapp and single delivery.');
            return;
        }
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
        const saleReport = async (name, invoiceId, type = 'seller-invoices') => {
            const response = await context.request.get(`${origin}/api/checkout-draft.php?channel=${name}&export=${type}&invoiceId=${invoiceId}`, {
                headers: { Authorization: `Bearer ${shops[name].reportKey}` },
            });
            assert.equal(response.status(), 200, await response.text());
            assert.match(response.headers()['cache-control'] ?? '', /\bno-store\b/);
            return (await response.json()).obj;
        };
        const pointsReport = (name, invoiceId) => saleReport(name, invoiceId, 'seller-loyalty');
        const pointsBalance = (earned, reversed, earnEvents, refundEvents) => ({ unit: 'points', earnedPoints: String(earned),
            reversedPoints: String(reversed), balancePoints: String(earned - reversed), earnEvents, refundEvents });
        const buyerPoints = async name => {
            const response = await api(name, 'view=loyalty');
            assert.equal(response.status(), 200, await response.text());
            assert.match(response.headers()['cache-control'] ?? '', /\bno-store\b/);
            return (await response.json()).obj;
        };
        const repriced = Object.fromEntries(Object.entries(shops).map(([name, shop]) => [name, {
            ...shop, offers: { standard: { ...shop.offers.standard,
                finalPrice: 97000, wholesalePrice: 61000, loyaltyPoints: 99,
                renewalPrice: 52000, renewalWholesalePrice: 32000, renewalLoyaltyPoints: 77 } },
        }]));
        const repricedEnv = { ...env, FAOXIMA_CHECKOUT_DRAFT_CHANNELS: JSON.stringify(repriced) };
        const priceFile = path.join(lab, 'channels.json');
        const withCatalog = async (catalog, check) => {
            fs.writeFileSync(priceFile, JSON.stringify(catalog));
            try {
                return await check();
            } finally {
                fs.rmSync(priceFile);
            }
        };
        const withRepricedCatalog = check => withCatalog(repriced, check);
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
            await expect(page.locator('.seller-nav')).toBeVisible();
            if (accessibility && index === 0) {
                for (const theme of themes) {
                    await page.emulateMedia({ colorScheme: theme, reducedMotion: 'reduce' });
                    for (const width of widths) {
                        await page.setViewportSize({ width, height: 900 });
                        await page.reload();
                        await expect(page.locator('#seller-content')).toHaveAttribute('aria-busy', 'false');
                        await accessibility.scan(page, 'home', theme);
                        await page.getByRole('link', { name: /خرید اشتراک/ }).click();
                        await expect(page.getByRole('button', { name: /اشتراک ۳۰ روزه/ })).toBeVisible();
                        await accessibility.scan(page, 'catalog', theme);
                    }
                }
                await page.setViewportSize({ width: 390, height: 900 });
                await page.emulateMedia({ colorScheme: 'dark', reducedMotion: 'reduce' });
                await page.reload();
            }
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

            await page.getByRole('link', { name: /خرید اشتراک/ }).click();
            await page.getByRole('button', { name: /اشتراک ۳۰ روزه/ }).click();
            await page.getByRole('button', { name: 'تأیید و صدور فاکتور' }).click();
            const invoice = page.locator('[data-invoice-id]');
            await expect(page.getByRole('heading', { name: 'سفارش ثبت شد' })).toBeVisible();
            const purchased = await invoice.getAttribute('data-invoice-id');
            assert.match(purchased, /^[0-9a-f]{32}$/);
            const postReceipt = (paymentId, amount, unit, observedAt) => {
                const reference = `${name}-${paymentId}`;
                return context.request.post(`${origin}/payment/forapp.php?account=${shop.forappAccount}`, {
                    headers: { 'X-API-Key': shop.forappKey, 'Idempotency-Key': reference },
                    data: { id: reference, amount, unit, test: false, is_deposit: true,
                        sender: 'Fixture Bank', body: `Fixture SMS ${reference}`, received_at_ms: observedAt },
                });
            };
            const pay = async (invoiceId, paymentId, amountToman, delivery) => {
                const rial = index === 1;
                const response = await postReceipt(paymentId, rial ? amountToman * 10 : amountToman,
                    rial ? 'rial' : 'toman', collectionTimes[paymentId]);
                assert.equal(response.status(), 200);
                const receipt = await response.json();
                assert.deepEqual(receipt.payment, { status: delivery, invoice_id: invoiceId });
                return `forapp:${receipt.id}`;
            };
            const collectionTimes = {};
            const verifyIssuedPrice = async (invoiceId, kind, expected, wholesale, renewalOf) => withRepricedCatalog(async () => {
                const newOffer = repriced[name].offers.standard;
                const newPrice = renewalOf ? newOffer.renewalPrice : newOffer.finalPrice;
                if (renewalOf) {
                    assert.equal((await (await api(name, `invoiceId=${renewalOf}`)).json()).obj.renewalOffer.finalPrice, newPrice);
                } else {
                    assert.equal((await (await api(name, 'view=offers')).json()).obj[0].finalPrice, newPrice);
                }
                const order = await api(name, `invoiceId=${invoiceId}`);
                const invoiceData = (await order.json()).obj;
                assert.equal(invoiceData.finalPrice, expected);
                assert.equal(invoiceData.reconciliation, undefined);
                const pending = await saleReport(name, invoiceId);
                assert.equal(pending.payment, null);
                assert.deepEqual(pending.reconciliation, { unit: 'whole_toman', status: 'unpaid',
                    wholesalePriceToman: String(wholesale), priceDifferenceToman: null, netToman: '0' });
                const wrong = await postReceipt(`${kind}-new-price`, newPrice * 10, 'rial', collectionTimes[kind]);
                assert.deepEqual((await wrong.json()).payment, { status: 'review', reason: 'no_matching_invoice' });
                const fractional = await postReceipt(`${kind}-fraction`, expected * 10 + 1, 'rial', collectionTimes[kind]);
                assert.deepEqual((await fractional.json()).payment, { status: 'review', reason: 'amount_or_time_unverified' });
                assert.equal((await saleReport(name, invoiceId)).payment, null);
                const reference = await pay(invoiceId, kind, expected, 'ready_for_delivery');
                const report = await saleReport(name, invoiceId);
                assert.equal(report.payment.reference, reference);
                assert.equal(report.payment.amountToman, expected);
                assert.equal(report.finalPrice, expected);
                assert.equal(report.renewalOf, renewalOf);
                assert.deepEqual(report.reconciliation, { unit: 'whole_toman', status: 'matched',
                    wholesalePriceToman: String(wholesale), priceDifferenceToman: '0', netToman: String(expected) });
                assert.deepEqual(await pointsReport(name, invoiceId), pointsBalance(0, 0, 0, 0));
                const command = [worker, String(shop.sellerId), invoiceId];
                if (index === 0 || renewalOf) {
                    assert.equal(JSON.parse(runPhp(repricedEnv, command, 3)).status, 'retry');
                    assert.deepEqual(await pointsReport(name, invoiceId), pointsBalance(0, 0, 0, 0));
                }
                assert.equal(JSON.parse(runPhp(repricedEnv, command)).status, 'delivered');
                assert.equal(JSON.parse(runPhp(repricedEnv, command)).status, 'delivered');
                const award = renewalOf ? shop.offers.standard.renewalLoyaltyPoints : shop.offers.standard.loyaltyPoints;
                assert.deepEqual(await pointsReport(name, invoiceId), pointsBalance(award, 0, 1, 0));
                const capture = JSON.parse(runPhp(repricedEnv, [credit, 'journal', name, 'capture', invoiceId]));
                assert.deepEqual(capture.lines.map(line => line.amountToman), [String(wholesale), String(wholesale)]);
            });
            await expect(page.locator('.seller-payment')).toContainText('مبلغ فاکتور');
            if (screenshotDir && index === 0) {
                fs.mkdirSync(screenshotDir, { recursive: true });
                await page.screenshot({ path: path.join(screenshotDir, 'alpha-web-purchase.png'), animations: 'disabled', fullPage: true });
            }
            await new Promise(resolve => setTimeout(resolve, 1100));
            collectionTimes.buy = Date.now();
            await verifyIssuedPrice(purchased, 'buy', 89000, 54000);
            const before = JSON.parse(fs.readFileSync(statePath, 'utf8'))[name].accounts[purchased];
            const purchaseDetail = await api(name, `invoiceId=${purchased}`);
            assert.equal(purchaseDetail.status(), 200, await purchaseDetail.text());
            await page.getByRole('button', { name: 'بررسی وضعیت سفارش' }).click();
            await expect(page.getByRole('button', { name: /تمدید ۳۰ روزه/ })).toBeVisible();
            await page.getByRole('button', { name: /تمدید ۳۰ روزه/ }).click();
            await page.getByRole('button', { name: 'تأیید و صدور فاکتور' }).click();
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
            await verifyIssuedPrice(renewed, 'renew', 45000, 28000, purchased);
            await pay(renewed, 'renew', 45000, 'delivered');
            assert.deepEqual(await buyerPoints(name), pointsBalance(18, 0, 2, 0));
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
        assert.deepEqual(await pointsReport('beta', guarded), pointsBalance(0, 0, 0, 0));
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
        await withRepricedCatalog(async () => {
            for (const [index, name] of ['alpha', 'beta'].entries()) {
                const cases = index === 0 ? [
                    { invoiceId: sales[index], price: 89000, wholesale: 54000, refund: 33000, net: 56000, wholesaleRefund: 20022, award: 11, reversal: 4 },
                    { invoiceId: renewals[index], price: 45000, wholesale: 28000, refund: 45000, net: 0, wholesaleRefund: 28000, award: 7, reversal: 7 },
                ] : [
                    { invoiceId: sales[index], price: 89000, wholesale: 54000, refund: 89000, net: 0, wholesaleRefund: 54000, award: 13, reversal: 13 },
                    { invoiceId: renewals[index], price: 45000, wholesale: 28000, refund: 12000, net: 33000, wholesaleRefund: 7466, award: 5, reversal: 1 },
                ];
                for (const { invoiceId, price, wholesale, refund, net, wholesaleRefund, award, reversal } of cases) {
                    const sale = await saleReport(name, invoiceId);
                    const reference = `fixture-refund-${price}`;
                    const refundArgs = [credit, 'refund', name, invoiceId, sale.payment.reference, reference, String(refund)];
                    assert.equal(JSON.parse(runPhp(repricedEnv, refundArgs)).status, 'recorded');
                    assert.equal(JSON.parse(runPhp(repricedEnv, refundArgs)).status, 'replayed');
                    assert.deepEqual(await pointsReport(name, invoiceId), pointsBalance(award, reversal, 1, 1));
                    const after = await saleReport(name, invoiceId);
                    assert.equal(after.finalPrice, price);
                    assert.deepEqual(after.payment, sale.payment);
                    assert.deepEqual(after.refund, { status: refund === price ? 'full' : 'partial', amountToman: refund });
                    assert.deepEqual(after.reconciliation, { unit: 'whole_toman', status: 'matched',
                        wholesalePriceToman: String(wholesale), priceDifferenceToman: '0', netToman: String(net) });
                    const wholesaleDoc = JSON.parse(runPhp(repricedEnv, [credit, 'journal', name, 'refund', reference]));
                    assert.equal(wholesaleDoc.invoiceId, invoiceId);
                    assert.deepEqual(wholesaleDoc.lines.map(line => line.amountToman), [String(wholesaleRefund), String(wholesaleRefund)]);
                    const customerOrder = (await (await api(name, `invoiceId=${invoiceId}`)).json()).obj;
                    assert.equal(customerOrder.finalPrice, price);
                    assert.deepEqual(customerOrder.refund, after.refund);
                    assert.equal(customerOrder.reconciliation, undefined);
                }
                const reversed = index === 0 ? 11 : 14;
                assert.deepEqual(await buyerPoints(name), pointsBalance(18, reversed, 2, 2));
                const history = (await (await api(name, 'view=loyalty-history')).json()).obj;
                assert.equal(history.items.length, 2);
                assert.equal(history.items.reduce((sum, item) => sum + Number(item.earned), 0), 18);
                assert.equal(history.items.reduce((sum, item) => sum + Number(item.reversed), 0), Number(reversed));
                assert.equal((await api(name, 'view=loyalty-history&before=0')).status(), 400);
            }
        });
        const otherSellerPoints = await context.request.get(`${origin}/api/checkout-draft.php?channel=alpha&export=seller-loyalty&invoiceId=${sales[1]}`, {
            headers: { Authorization: `Bearer ${shops.alpha.reportKey}` },
        });
        assert.equal(otherSellerPoints.status(), 404);
        const wrongReportKey = await context.request.get(`${origin}/api/checkout-draft.php?channel=alpha&export=seller-loyalty`, {
            headers: { Authorization: `Bearer ${shops.beta.reportKey}` },
        });
        assert.equal(wrongReportKey.status(), 401);
        console.log('Seller loyalty: two purchases and two renewals keep their original award, with zero before delivery, no repeated award and balances of seven and four points after refunds.');
        console.log('Seller price reconciliation: two purchases and two renewals keep issued retail and wholesale amounts after repricing; exact rial/toman collection, wrong and fractional receipts, partial/full refunds, and matched net amounts passed.');
        runPhp(env, [routeFile, 'identity-fixture']);
        const notices = await storefrontNoticeFixture({ origin, shops, peer: noticePeer, request: context.request });
        const tgOrder = {};
        const tgApi = (name, query, options = {}) => context.request.fetch(
            `${origin}/api/checkout-draft.php?channel=${name}${query ? '&' + query : ''}`, {
                ...options, headers: { 'X-Telegram-Init-Data': initData(shops[name].botToken), ...options.headers },
            });
        for (const [name, shop] of Object.entries(shops)) {
            const quote = await tgApi(name, '', { method: 'POST', data: { requestReference: `telegram-history-${name}`, offer: 'standard' } });
            assert.equal(quote.status(), 200);
            const issued = await notices.issue(name, initData(shop.botToken), (await quote.json()).obj.draftId);
            assert.equal(issued.status, 200);
            const invoiceId = (await issued.json()).obj.invoiceId;
            tgOrder[name] = invoiceId;
            assert.equal((await notices.notify(name, invoiceId)).status, 409, 'Delivery is still pending');
            const body = JSON.stringify({ invoiceId, paymentId: `telegram-history-${name}`, amountToman: 89000 });
            const signature = createHmac('sha256', Buffer.from(shop.paymentSigningKey, 'hex'))
                .update(`yasb.checkout.payment.v1\n${name}\n${body}`).digest('hex');
            const paid = await context.request.post(`${origin}/api/checkout-draft.php?channel=${name}&event=payment`, {
                headers: { 'Content-Type': 'application/json', 'X-Checkout-Payment-Signature': signature }, data: body,
            });
            assert.equal((await paid.json()).obj.status, 'ready_for_delivery');
            const result = runPhp(env, [worker, String(shop.sellerId), invoiceId], name === 'alpha' ? 3 : 0);
            if (JSON.parse(result).status === 'retry') runPhp(env, [worker, String(shop.sellerId), invoiceId]);
        }
        const financialBefore = runPhp(env, [routeFile, 'financial-snapshot']);
        assert.deepEqual(JSON.parse(financialBefore).wallet.map(row => Number(row.Balance)), [321000, 7000]);
        const linkApi = (client, name, action, data = {}, headers = {}) => client.post(
            `${origin}/api/storefront-identity.php?channel=${name}`, {
                headers: { Origin: origin, ...headers }, data: { action, ...data },
            });
        const webTabs = {};
        const miniTabs = {};
        const redeemed = {};
        for (const [index, [name, shop]] of Object.entries(shops).entries()) {
            const other = name === 'alpha' ? 'beta' : 'alpha';
            assert.equal((await api(name, `invoiceId=${tgOrder[name]}`)).status(), 404);
            assert.equal((await tgApi(name, `invoiceId=${sales[index]}`)).status(), 404);
            const webTab = await context.newPage();
            webTabs[name] = webTab;
            await webTab.setViewportSize({ width: index === 0 ? 390 : 768, height: 844 });
            await webTab.emulateMedia({ colorScheme: 'dark', reducedMotion: 'reduce' });
            await webTab.goto(`${origin}/app/storefront.php?channel=${name}`);
            await webTab.getByRole('button', { name: 'حساب', exact: true }).click();
            await expect(webTab.locator('[name=telegramId]')).toHaveCount(0);
            await webTab.addInitScript(() => { window.open = () => null; });
            await webTab.evaluate(() => { window.open = () => null; });
            if (index === 0) {
                // Older API clients may still pin an ID. A different signed account must fail.
                const pinned = (await (await linkApi(context.request, name, 'begin', { telegramId: String(customer) })).json()).obj;
                const wrong = initData(shop.botToken, new URL(pinned.telegramUrl).searchParams.get('start'), customer + 1);
                assert.equal((await linkApi(context.request, name, 'confirm', { initData: wrong, approved: true })).status(), 409);
            }
            const startResponse = webTab.waitForResponse(response => response.url().includes('/api/storefront-identity.php') && response.status() === 201);
            await webTab.getByRole('button', { name: 'اتصال به تلگرام' }).click();
            const { obj: requested } = await (await startResponse).json();
            const param = new URL(requested.telegramUrl).searchParams.get('start');
            assert.equal(await webTab.getByRole('link', { name: 'باز کردن تلگرام' }).getAttribute('href'), requested.telegramUrl);
            await expect(webTab.locator('.seller-match')).toHaveText(requested.matchCode);
            if (process.env.YASB_LINK_PROOF) await webTab.locator('#seller-content').screenshot({
                mask: [webTab.locator('.seller-match')], path: path.join(process.env.YASB_LINK_PROOF, 'link-' + name + '.png') });
            // Keep the initiating request for the replay check without a stranded
            // response waiter masking a prior UI failure during browser teardown.
            let completed;
            webTab.on('response', response => {
                if (response.url().includes('/api/storefront-identity.php') && response.status() === 200
                    && response.request().postDataJSON()?.action === 'complete') completed = response.request();
            });
            if (index === 0) {
                const expected = { challenge: requested.challenge };
                assert.equal((await linkApi(context.request, name, 'redeem', expected)).status(), 409);
                assert.equal((await linkApi(context.request, other, 'review', { initData: initData(shops[other].botToken, param) })).status(), 409);
                assert.equal((await linkApi(context.request, name, 'review', { initData: initData(shops[other].botToken, param) })).status(), 401);
                const view = (await api(name, 'view=brand')).headers()['x-store-view'];
                assert.equal((await linkApi(context.request, name, 'complete', expected)).status(), 403);
                const waiting = await linkApi(context.request, name, 'complete', expected, { 'X-Store-View': view });
                assert.equal((await waiting.json()).obj.state, 'pending');
                assert.equal((await linkApi(context.request, name, 'review', { initData: initData(shop.botToken, param) }, { Origin: 'https://other.invalid' })).status(), 403);
                const wrongBrowser = await browser.newContext({ ignoreHTTPSErrors: true });
                try {
                    const login = await wrongBrowser.request.post(`${origin}/api/storefront.php?channel=${name}&session=start`, {
                        headers: { Origin: origin, 'X-Fixture-Web-Login': `${name}:${key}` }, data: {},
                    });
                    assert.equal(login.status(), 200);
                    const proof = initData(shop.botToken, param);
                    assert.equal((await linkApi(context.request, name, 'confirm', { initData: proof })).status(), 400);
                    const mini = await context.newPage();
                    miniTabs[name] = mini;
                    await mini.setViewportSize({ width: 360, height: 844 });
                    await mini.goto(miniAppUrl(origin, name, proof));
                    await expect(mini.locator('.seller-match')).toHaveText(requested.matchCode);
                    if (screenshotDir) {
                        await webTab.screenshot({ path: path.join(screenshotDir, 'storefront-link-web.png'), animations: 'disabled', fullPage: true });
                        await mini.screenshot({ path: path.join(screenshotDir, 'storefront-link-miniapp.png'), animations: 'disabled', fullPage: true });
                    }
                    await mini.getByRole('button', { name: 'تأیید اتصال' }).click();
                    await expect(mini.getByText('تأیید شد. به فروشگاه برگردید.')).toBeVisible();
                    assert.equal((await linkApi(wrongBrowser.request, name, 'preview', expected)).status(), 409);
                } finally {
                    await wrongBrowser.close();
                }
            } else {
                const mini = await context.newPage();
                miniTabs[name] = mini;
                await mini.goto(miniAppUrl(origin, name, initData(shop.botToken, param)));
                await expect(mini.locator('.seller-match')).toHaveText(requested.matchCode);
                await mini.getByRole('button', { name: 'تأیید اتصال' }).click();
                await expect(mini.getByText('تأیید شد. به فروشگاه برگردید.')).toBeVisible();
            }
            await webTab.bringToFront();
            await expect(webTab.getByText('تلگرام متصل است')).toBeVisible({ timeout: 12000 });
            assert.ok(completed, 'The same browser must complete the link automatically');
            redeemed[name] = completed.postDataJSON();
            assert.equal(redeemed[name].challenge, requested.challenge);
            assert.equal((await linkApi(context.request, name, 'complete', redeemed[name], {
                'X-Store-View': completed.headers()['x-store-view'],
            })).status(), 409);
            if (process.env.YASB_LINK_PROOF) await webTab.locator('#seller-content').screenshot({
                path: path.join(process.env.YASB_LINK_PROOF, 'connected-' + name + '.png') });
            assert.equal((await api(name, `invoiceId=${tgOrder[name]}`)).status(), 200);
            const oldWebOrder = await tgApi(name, `invoiceId=${sales[index]}`);
            assert.equal(oldWebOrder.status(), 200);
            assert.equal((await oldWebOrder.json()).obj.renewalOffer.finalPrice, 45000);
            assert.equal((await api(name, `invoiceId=${tgOrder[other]}`)).status(), 404);
            for (const fetchPage of [api, tgApi]) {
                const services = (await (await fetchPage(name, 'view=subscriptions')).json()).obj.items;
                const ids = services.map(item => item.invoice_id);
                assert.ok(ids.includes(sales[index]) && ids.includes(tgOrder[name]) && !ids.includes(tgOrder[other]));
            }
            const visible = (await (await api(name, 'export=invoices')).json()).obj.invoices.map(order => order.invoiceId);
            assert.ok(visible.includes(sales[index]) && visible.includes(tgOrder[name]) && !visible.includes(tgOrder[other]));
            await miniTabs[name].locator('.seller-nav [data-section=account]').click();
            await miniTabs[name].locator('button[data-section="orders"], .home-action-grid a[href="#/orders"]').click();
            await expect(miniTabs[name].locator(`button[data-invoice="${sales[index]}"]`)).toBeVisible();
        }
        assert.equal(runPhp(env, [routeFile, 'financial-snapshot']), financialBefore);
        const competitor = await browser.newContext({ ignoreHTTPSErrors: true });
        let pendingProof;
        try {
            const start = () => competitor.request.post(`${origin}/api/storefront.php?channel=alpha&session=start`, {
                headers: { Origin: origin, 'X-Fixture-Web-Login': `alpha-other:${key}` }, data: {},
            });
            assert.equal((await start()).status(), 200);
            const challenge = (await (await linkApi(competitor.request, 'alpha', 'begin', { telegramId: String(customer) })).json()).obj;
            const startParam = new URL(challenge.telegramUrl).searchParams.get('start');
            pendingProof = initData(shops.alpha.botToken, startParam);
            assert.equal((await linkApi(context.request, 'alpha', 'confirm', {
                initData: pendingProof, approved: true,
            })).status(), 409);
            assert.equal((await linkApi(competitor.request, 'alpha', 'preview', { challenge: challenge.challenge })).status(), 409);
            assert.equal((await api('alpha', `invoiceId=${tgOrder.alpha}`)).status(), 200);
        } finally {
            await competitor.close();
        }

        const registrations = path.join(lab, 'channels.json');
        fs.writeFileSync(registrations, JSON.stringify({ ...shops, alpha: { ...shops.alpha, botToken: `303:${token()}` } }));
        try {
            assert.equal((await api('alpha', `invoiceId=${tgOrder.alpha}`)).status(), 404, 'Replacing a bot changes the link scope');
            assert.equal((await api('alpha', `invoiceId=${sales[0]}`)).status(), 200);
        } finally {
            fs.unlinkSync(registrations);
        }
        const tgDisconnect = await linkApi(context.request, 'alpha', 'telegram-disconnect', {
            initData: initData(shops.alpha.botToken), approved: true,
        });
        assert.equal(tgDisconnect.status(), 200);
        // The outstanding request in the other web session must not become eligible after unlink.
        assert.equal((await linkApi(context.request, 'alpha', 'confirm', {
            initData: pendingProof, approved: true,
        })).status(), 409);
        assert.equal((await api('alpha', `invoiceId=${tgOrder.alpha}`)).status(), 404);
        assert.equal((await api('alpha', `invoiceId=${sales[0]}`)).status(), 200);
        assert.equal((await tgApi('alpha', `invoiceId=${tgOrder.alpha}`)).status(), 200);
        assert.equal((await api('beta', `invoiceId=${tgOrder.beta}`)).status(), 200);
        assert.equal((await linkApi(context.request, 'alpha', 'complete', redeemed.alpha, {
            'X-Store-View': (await api('alpha', 'view=brand')).headers()['x-store-view'],
        })).status(), 409);
        const pending = (await (await linkApi(context.request, 'alpha', 'begin', { telegramId: String(customer) })).json()).obj;
        runPhp(env, [routeFile, 'expire-identity']);
        const expiredProof = initData(shops.alpha.botToken, new URL(pending.telegramUrl).searchParams.get('start'));
        assert.equal((await linkApi(context.request, 'alpha', 'review', { initData: expiredProof })).status(), 409);
        const cancel = (await (await linkApi(context.request, 'alpha', 'begin', { telegramId: String(customer) })).json()).obj;
        assert.equal((await linkApi(context.request, 'alpha', 'cancel')).status(), 200);
        const canceledProof = initData(shops.alpha.botToken, new URL(cancel.telegramUrl).searchParams.get('start'));
        assert.equal((await linkApi(context.request, 'alpha', 'confirm', { initData: canceledProof, approved: true })).status(), 409);
        const sessionLink = (await (await linkApi(context.request, 'alpha', 'begin', { telegramId: String(customer) })).json()).obj;
        const sessionProof = initData(shops.alpha.botToken, new URL(sessionLink.telegramUrl).searchParams.get('start'));
        assert.equal((await linkApi(context.request, 'alpha', 'confirm', { initData: sessionProof, approved: true })).status(), 200);
        const approvedPreview = await linkApi(context.request, 'alpha', 'preview', { challenge: sessionLink.challenge });
        assert.equal(approvedPreview.status(), 200);
        const { digest } = (await approvedPreview.json()).obj;
        assert.ok(digest);
        assert.equal((await api('alpha', 'session=end', { method: 'POST', headers: { Origin: origin }, data: {} })).status(), 200);
        assert.equal((await api('alpha', 'session=start', {
            method: 'POST', headers: { Origin: origin, 'X-Fixture-Web-Login': `alpha:${key}` }, data: {},
        })).status(), 200);
        assert.equal((await linkApi(context.request, 'alpha', 'redeem', { challenge: sessionLink.challenge, approved: true, digest })).status(), 409);
        assert.equal((await api('alpha', `invoiceId=${sales[0]}`)).status(), 200);
        assert.equal(runPhp(env, [routeFile, 'financial-snapshot']), financialBefore);
        await Promise.all([...Object.values(webTabs), ...Object.values(miniTabs)].map(tab => tab.close()));
        console.log('Seller account linking: two verified web sessions, signed Telegram approvals, historical orders and all financial records preserved, cross-seller access/replay/expiry/cancellation rejected.');
        await page.getByRole('button', { name: 'حساب', exact: true }).click();
        await page.getByRole('button', { name: 'خروج' }).click();
        await expect(page.getByRole('button', { name: 'ورود به فروشگاه' })).toBeVisible();
        assert.equal((await api('beta', `invoiceId=${sales[1]}`)).status(), 401);
        assert.equal((await api('alpha', `invoiceId=${sales[0]}`)).status(), 200, 'Beta logout must preserve Alpha in the same browser');
        const activeAlpha = (await context.cookies(origin)).find(cookie => cookie.name === firstCookie.name);
        assert.ok(activeAlpha?.value && activeAlpha.value !== firstCookie.value, 'Only the explicit Alpha re-login rotates Alpha');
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
        const gatedContext = await browser.newContext({ ignoreHTTPSErrors: true });
        try {
            requireAssetCookie = true;
            const denied = await gatedContext.request.get(origin + '/app/assets/css/seller-store.css?v=gate', { maxRedirects: 0 });
            assert.equal(denied.status(), 303);
            await gatedContext.addCookies([{ name: 'fixture_asset_gate', value: 'allowed', url: origin, secure: true, httpOnly: true }]);
            const gatedPage = await gatedContext.newPage();
            assert.equal((await gatedPage.goto(`${origin}/app/storefront.php?channel=alpha`)).status(), 200);
            await gatedPage.waitForFunction(() => !!navigator.serviceWorker.controller);
            const devtools = await gatedContext.newCDPSession(gatedPage);
            const manifest = await devtools.send('Page.getAppManifest');
            assert.deepEqual(manifest.errors, []);
            assert.equal(JSON.parse(manifest.data).name, shops.alpha.brand.name);
            await devtools.detach();
        } finally {
            requireAssetCookie = false;
            await gatedContext.close();
        }
        console.log('Storefront PWA: worker activates and Chromium parses the manifest behind a same-origin cookie gate.');
        await exerciseStorefrontPwa({
            browser, origin, shops, key, root, customer, initData, sales, tgOrder, miniAppUrl, withCatalog, notices,
            setAssetUnavailable: value => { unavailableAsset = value; },
        });
        // Renewal must refresh the Telegram service to 3 GiB while web services stay at 2 GiB.
        setUsage('alpha', tgOrder.alpha);
        await require('./fixtures/storefront-migration.cjs')({
            browser, origin, key, shop: shops.alpha, customer, tgApi, invoice: sales[0], telegramInvoice: tgOrder.alpha,
            provider: () => JSON.parse(fs.readFileSync(statePath, 'utf8')).alpha,
            deliver: id => {
                const args = [worker, '21', id];
                if (JSON.parse(runPhp(env, args, 3)).status === 'retry') runPhp(env, args);
            },
            linkApi, fixture: action => runPhp(env, [routeFile, action]), botPort,
        });
        runPhp(env, [routeFile, 'enable-email']);
        await require('./fixtures/storefront-legacy-email.cjs')({ browser, origin, socket: env.YASB_WEB_LOGIN_SOCKET });
        accessibility?.finish();
        console.log('Storefront browser sessions: two sellers on one hostname and one seller on two HTTPS hostnames, scoped cookies, origin binding, independent logout, and no-store passed.');
        console.log('Storefront P0: 2 independent web shops, 2 purchases and 2 single-effect renewals, 4 verified payments, 0 foreign browser requests with Bot API offline; provider account replacement held for review without a mutation.');
    } finally {
        await browser?.close();
        for (const process of [app?.child, alternateApp?.child, provider?.child]) process?.kill();
        gateway.close();
        fs.rmSync(lab, { recursive: true, force: true });
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
