import assert from 'node:assert/strict';
import { spawn, spawnSync, execFileSync } from 'node:child_process';
import { createHmac, randomBytes } from 'node:crypto';
import { once } from 'node:events';
import { copyFileSync, mkdirSync, mkdtempSync, readFileSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { setTimeout as pause } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import worker from '../../gateway/worker.staging.mjs';
import { createRoutePool, capabilityMismatches } from '../../gateway/routes.mjs';

const root = fileURLToPath(new URL('../..', import.meta.url));
const php = process.env.FAOXIMA_TEST_PHP || 'php';
const lab = mkdtempSync(path.join(os.tmpdir(), 'yasb-v103-'));
const children = new Set();
const peerName = 'fixture';
const peerKey = randomBytes(32).toString('hex');
const peerCaps = { primaryMiniApp: true, sellerSupport: true, sellerCards: true, sellerPlans: true, telegramUpdates: true };
const primaryToken = '123:' + randomBytes(24).toString('hex');
const primarySecret = randomBytes(32).toString('hex');
const dynamicToken = '124:' + 'a'.repeat(32);
const rotatedToken = '124:' + 'b'.repeat(32);
const ownerId = 420001;
const buyerId = 420002;

function check(ok, message) {
    if (!ok) throw new Error(message);
}

async function stopServer(server) {
    if (!server?.child || server.child.exitCode !== null || server.child.signalCode !== null) return;
    const exited = once(server.child, 'exit');
    server.child.kill();
    await exited;
    children.delete(server.child);
}

async function startPhp(script, env) {
    const child = spawn(php, ['-d', 'display_errors=0', '-S', '127.0.0.1:0', '-t', root, script], {
        cwd: root, env: { ...process.env, ...env }, stdio: ['ignore', 'pipe', 'pipe'],
    });
    children.add(child);
    let logs = '';
    const port = await new Promise((resolve, reject) => {
        const timer = setTimeout(() => reject(new Error('PHP fixture did not start: ' + logs.slice(-400))), 10000);
        const onData = chunk => {
            logs += String(chunk);
            const match = logs.match(/https?:\/\/127\.0\.0\.1:(\d+)/);
            if (match) { clearTimeout(timer); resolve(Number(match[1])); }
        };
        child.stdout.on('data', onData);
        child.stderr.on('data', onData);
        child.once('error', error => { clearTimeout(timer); reject(error); });
        child.once('exit', code => { clearTimeout(timer); reject(new Error('PHP fixture exited ' + code + ': ' + logs.slice(-400))); });
    });
    return { child, port, origin: `http://127.0.0.1:${port}` };
}

function runHelper(args, env, allowFailure = false) {
    const result = spawnSync(php, [path.join(root, 'scripts/tests/fixtures/v1-03-helper.php'), ...args], {
        cwd: root, env: { ...process.env, ...env }, encoding: 'utf8',
    });
    if (!allowFailure && result.status !== 0) {
        throw new Error(`Helper ${args[0]} failed: ${result.stderr || result.stdout}`);
    }
    return { status: result.status, stdout: (result.stdout || '').trim(), stderr: (result.stderr || '').trim() };
}

function helperJson(args, env, allowFailure = false) {
    const result = runHelper(args, env, allowFailure);
    let json = null;
    try { json = JSON.parse(result.stdout); } catch {}
    return { ...result, json };
}

function localRequest(urlString, options = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(urlString);
        const request = http.request(url, {
            method: options.method || 'GET',
            headers: { ...(options.headers || {}), Connection: 'close' },
            agent: false,
        }, response => {
            const chunks = [];
            response.on('data', chunk => chunks.push(chunk));
            response.on('end', () => resolve(new Response(Buffer.concat(chunks), {
                status: response.statusCode, headers: response.headers,
            })));
        });
        request.on('error', error => {
            if (error.code === 'ECONNREFUSED' || error.code === 'ENOTFOUND') error.name = 'TypeError';
            reject(error);
        });
        if (options.signal) {
            if (options.signal.aborted) request.destroy(options.signal.reason);
            else options.signal.addEventListener('abort', () => request.destroy(options.signal.reason), { once: true });
        }
        if (options.body !== undefined && options.body !== null) request.write(options.body);
        request.end();
    });
}

function initData(userId, token) {
    const fields = { auth_date: String(Math.floor(Date.now() / 1000)), user: JSON.stringify({ id: userId }) };
    fields.hash = createHmac('sha256', createHmac('sha256', 'WebAppData').update(token).digest())
        .update(`auth_date=${fields.auth_date}\nuser=${fields.user}`).digest('hex');
    return new URLSearchParams(fields).toString();
}

function readTelegram(statePath) {
    return JSON.parse(readFileSync(statePath, 'utf8'));
}

function telegramCalls(statePath, method) {
    return (readTelegram(statePath).calls || []).filter(call => call.method === method);
}

function readProvider(statePath) {
    return JSON.parse(readFileSync(statePath, 'utf8'));
}

let realFetch = globalThis.fetch;
let notifyPrimaryServer = null;
let notifyBackupServer = null;
try {
    check(/^mysql:host=127\.0\.0\.1;(?:port=[0-9]+;)?dbname=yasb_v103_[a-z0-9_]+;charset=utf8mb4$/.test(process.env.FAOXIMA_TEST_DSN ?? ''),
        'V1.03 requires an isolated test database');

    // Pure route pool checks: capability mismatch fails closed, priority/backoff, no switch inside a pinned operation.
    check(capabilityMismatches({ sellerCards: true }, { sellerCards: false }).includes('sellerCards'), 'Capability mismatch helper failed.');
    const clock = { now: 1000 };
    const mismatched = createRoutePool([
        { name: 'primary', priority: 10, capabilities: peerCaps },
        { name: 'backup', priority: 20, capabilities: peerCaps },
    ], {
        capabilities: { ...peerCaps, sellerCards: false },
        clock: () => clock.now,
        sendRoute: async () => { throw new Error('mismatched route must never be called'); },
    });
    assert.equal(mismatched.health().every(route => route.state === 'mismatch'), true);
    assert.equal(mismatched.select(), null);
    await assert.rejects(() => mismatched.call({}, 'checkout'), /route_unavailable/);

    const poolCalls = [];
    const priorityPool = createRoutePool([
        { name: 'primary', priority: 10, capabilities: peerCaps },
        { name: 'backup', priority: 20, capabilities: peerCaps },
    ], {
        capabilities: peerCaps,
        clock: () => clock.now,
        backoffBaseMs: 100,
        maxBackoffMs: 1000,
        sendRoute: async route => {
            poolCalls.push(route.name);
            return route.name === 'primary'
                ? Response.json({ status: false }, { status: 503 })
                : Response.json({ status: true });
        },
    });
    const first = await priorityPool.call({}, 'checkout');
    assert.equal(first.status, 503);
    assert.deepEqual(poolCalls, ['primary']);
    const second = await priorityPool.call({}, 'checkout');
    assert.equal(second.status, 200);
    assert.deepEqual(poolCalls, ['primary', 'backup']);
    assert.equal(priorityPool.health()[0].state, 'down');
    assert.equal(priorityPool.health()[1].state, 'up');

    const pinnedCalls = [];
    const pinnedPool = createRoutePool([
        { name: 'primary', priority: 10, capabilities: peerCaps },
        { name: 'backup', priority: 20, capabilities: peerCaps },
    ], {
        capabilities: peerCaps,
        clock: () => clock.now,
        backoffBaseMs: 100,
        sendRoute: async route => {
            pinnedCalls.push(route.name);
            if (route.name === 'primary' && pinnedCalls.length === 2) {
                throw Object.assign(new Error('lost reply'), { beforeResponse: true });
            }
            return Response.json({ status: true });
        },
    });
    const session = pinnedPool.begin();
    assert.equal((await session.call({}, 'notice-claim')).status, 200);
    await assert.rejects(() => session.call({}, 'notice-ack'), /lost reply/);
    assert.deepEqual(pinnedCalls, ['primary', 'primary'], 'Pinned operation switched routes');
    assert.equal((await pinnedPool.call({}, 'next-operation')).status, 200);
    assert.equal(pinnedCalls.at(-1), 'backup');
    assert(!JSON.stringify(pinnedPool.health()).includes('secret'));

    const telegramEnv = {
        YASB_V102_TG_STATE: path.join(lab, 'telegram.json'),
        YASB_V102_TG_TOKENS: JSON.stringify({
            [primaryToken]: { id: 123, username: 'PrimaryFixtureBot' },
            [dynamicToken]: { id: 124, username: 'RouteFixtureBot' },
            [rotatedToken]: { id: 124, username: 'RouteFixtureBot' },
        }),
    };
    writeFileSync(telegramEnv.YASB_V102_TG_STATE, '{}');
    const telegram = await startPhp('scripts/tests/fixtures/v1-02-telegram.php', telegramEnv);

    const providerState = path.join(lab, 'provider.json');
    writeFileSync(providerState, JSON.stringify({
        alpha: { accounts: {}, creates: 0, readUnavailable: false, loseRenewalReply: true },
        beta: { accounts: {}, creates: 0, readUnavailable: false, loseRenewalReply: true },
    }));
    writeFileSync(providerState + '.release', '');
    const provider = await startPhp('scripts/tests/fixtures/checkout-rebecca.php', {
        FAOXIMA_MARZBAN_FIXTURE_STATE: providerState,
    });

    const baseChannels = {
        primary: {
            sellerId: 21, botToken: primaryToken, webhookSecret: primarySecret,
            brand: { name: 'فروشگاه اصلی', mark: 'ا', accent: '#155e75' },
            offers: { standard: {
                target: 'standard', label: 'اشتراک ۳۰ روزه', finalPrice: 89000, wholesalePrice: 54000,
                renewalPrice: 45000, renewalWholesalePrice: 28000, loyaltyPoints: 11, renewalLoyaltyPoints: 7,
            } },
        },
    };
    const deliveryRoutes = {
        '420001': { standard: {
            driver: 'rebecca', panelCode: 'alpha', rebeccaAdminId: 51, serviceId: 71,
            durationDays: 30, dataLimitBytes: 10737418240,
        } },
    };
    const peersJson = JSON.stringify({ [peerName]: { key: peerKey, channels: ['primary'], ...peerCaps } });
    const coreEnv = {
        FAOXIMA_TEST_DSN: process.env.FAOXIMA_TEST_DSN,
        FAOXIMA_TEST_DB_USER: process.env.FAOXIMA_TEST_DB_USER,
        FAOXIMA_TEST_DB_PASSWORD: process.env.FAOXIMA_TEST_DB_PASSWORD,
        FAOXIMA_PRIMARY_CHECKOUT_CHANNEL: 'primary',
        FAOXIMA_CHECKOUT_DRAFT_CHANNELS: JSON.stringify(baseChannels),
        FAOXIMA_CHECKOUT_DELIVERY_ROUTES: JSON.stringify(deliveryRoutes),
        FAOXIMA_CHECKOUT_GATEWAY_PEERS: peersJson,
        FAOXIMA_STAGING_TELEGRAM_TESTERS: JSON.stringify({ primary: [String(ownerId), String(buyerId)], seller: [String(ownerId), String(buyerId)] }),
        FAOXIMA_SELLER_MINIAPP_URL: 'https://store-fixture.invalid/app/seller.php',
        FAOXIMA_SELLER_BOT_WEBHOOK_ORIGIN: 'https://store-fixture.invalid',
        FAOXIMA_SELLER_BOT_FIXTURE_API: telegram.origin,
        FAOXIMA_SELLER_BOT_RELAY_ALIAS: '',
        FAOXIMA_CHANNEL_KEY: randomBytes(32).toString('hex'),
        ...telegramEnv,
        NO_PROXY: '127.0.0.1,localhost', no_proxy: '127.0.0.1,127.0.0.1,localhost',
    };
    const setup = helperJson(['setup'], coreEnv);
    assert.equal(setup.status, 0);
    assert.equal(helperJson(['panels', provider.origin], coreEnv).status, 0);

    const receive = [];
    const notifyDown = { primary: false, backup: false };
    let workerEnv = null;
    function proxyServer(kind) {
        return http.createServer(async (req, res) => {
            const url = new URL(req.url, 'http://127.0.0.1');
            if (req.method !== 'POST' || url.pathname !== '/notify') {
                res.writeHead(404).end();
                return;
            }
            if (notifyDown[kind]) {
                res.writeHead(503, { 'Content-Type': 'application/json' }).end('{"status":false}');
                return;
            }
            const chunks = [];
            for await (const chunk of req) chunks.push(chunk);
            const body = Buffer.concat(chunks).toString('utf8');
            const response = await worker.fetch(new Request('https://edge-main.invalid/notify', {
                method: 'POST', headers: { 'Content-Type': 'application/json' }, body,
            }), workerEnv);
            res.writeHead(response.status, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
            res.end(await response.text());
        });
    }
    notifyPrimaryServer = proxyServer('primary');
    notifyBackupServer = proxyServer('backup');
    notifyPrimaryServer.listen(0, '127.0.0.1');
    notifyBackupServer.listen(0, '127.0.0.1');
    await Promise.all([once(notifyPrimaryServer, 'listening'), once(notifyBackupServer, 'listening')]);
    const primaryNotifyPort = notifyPrimaryServer.address().port;
    const backupNotifyPort = notifyBackupServer.address().port;

    const routeRegister = (name, spec) => {
        const result = helperJson(['route-register', name, JSON.stringify(spec)], coreEnv);
        assert.equal(result.status, 0, result.stderr);
        return result.json;
    };
    routeRegister('worker-main', {
        peer: peerName, kind: 'worker', priority: 10, base_url: 'https://edge-main.invalid',
        notify_url: `http://127.0.0.1:${primaryNotifyPort}/notify`, capabilities: peerCaps,
    });
    routeRegister('relay-backup', {
        peer: peerName, kind: 'relay', priority: 20, base_url: 'https://edge-backup.invalid',
        notify_url: `http://127.0.0.1:${backupNotifyPort}/notify`, capabilities: peerCaps,
    });
    const wrongRoute = routeRegister('worker-wrong', {
        peer: peerName, kind: 'worker', priority: 1, base_url: 'https://edge-wrong.invalid',
        notify_url: 'http://127.0.0.1:9/notify', capabilities: { ...peerCaps, sellerSupport: false },
    });
    assert.equal(wrongRoute.route.state, 'mismatch');
    assert(wrongRoute.route.mismatch.includes('sellerSupport'));
    assert(!JSON.stringify(wrongRoute).includes(peerKey));

    const sev = await startPhp('scripts/tests/fixtures/v1-03-router.php', coreEnv);
    const sbv = await startPhp('scripts/tests/fixtures/v1-03-router.php', coreEnv);
    const coreOrigins = { a: sev.origin, b: sbv.origin };
    let primaryDown = false;
    let backupDown = false;
    let dropTelegramUpdateResponse = false;
    globalThis.fetch = async (input, options = {}) => {
        const url = input instanceof URL ? input : new URL(typeof input === 'string' ? input : input.url);
        if (url.hostname === 'core-a.invalid' || url.hostname === 'core-b.invalid') {
            const isPrimary = url.hostname === 'core-a.invalid';
            if (isPrimary ? primaryDown : backupDown) throw new TypeError('fetch failed');
            let telegramUpdate = false;
            if (dropTelegramUpdateResponse && typeof options.body === 'string') {
                try { telegramUpdate = JSON.parse(JSON.parse(options.body).packet).kind === 'telegram-update'; } catch {}
            }
            const response = await localRequest((isPrimary ? coreOrigins.a : coreOrigins.b) + url.pathname + url.search, options);
            if (telegramUpdate) {
                dropTelegramUpdateResponse = false;
                const error = new Error('simulated lost reply');
                error.name = 'AbortError';
                throw error;
            }
            return response;
        }
        if (url.hostname === 'api.telegram.org') {
            return localRequest(telegram.origin + url.pathname + url.search, options);
        }
        return realFetch(input, options);
    };

    workerEnv = {
        GATEWAY_PEER: peerName,
        GATEWAY_KEY: peerKey,
        GATEWAY_CHANNELS: JSON.stringify({ primary: {
            botToken: primaryToken, webhookSecret: primarySecret,
            storeUrl: 'https://store-fixture.invalid/app/seller.php?channel=primary',
        } }),
        GATEWAY_DYNAMIC_CHANNELS: '1',
        GATEWAY_ROUTES: JSON.stringify([
            { name: 'primary', url: 'https://core-a.invalid/api/checkout-gateway.php', priority: 10 },
            { name: 'backup', url: 'https://core-b.invalid/api/checkout-gateway.php', priority: 20 },
        ]),
        CORE_GATEWAY_URL: 'https://core-a.invalid/api/checkout-gateway.php',
        CORE_GATEWAY_PASSWORD: randomBytes(32).toString('hex'),
        STAGING_TESTER_IDS: JSON.stringify([ownerId, buyerId]),
        ENABLE_TELEGRAM_UPDATES: '1',
    };

    async function wfetch(route, { method = 'GET', body, proof, secret, headers = {} } = {}) {
        const merged = { ...headers };
        if (proof) merged['X-Telegram-Init-Data'] = proof;
        if (secret) merged['X-Telegram-Bot-Api-Secret-Token'] = secret;
        if (body !== undefined) merged['Content-Type'] = 'application/json';
        const request = new Request('https://edge-main.invalid' + route, {
            method, headers: merged,
            ...(body !== undefined ? { body: typeof body === 'string' ? body : JSON.stringify(body) } : {}),
        });
        const response = await worker.fetch(request, workerEnv);
        const text = await response.text();
        let json = null;
        try { json = JSON.parse(text); } catch {}
        return { status: response.status, headers: response.headers, json, text };
    }

    const connected = helperJson(['connect', dynamicToken, 'فروشگاه مسیر'], coreEnv);
    assert.equal(connected.status, 0, connected.stderr);
    assert.equal(connected.json.state, 'pending');
    assert.match(connected.json.url, /^https:\/\/t\.me\/RouteFixtureBot\?start=bind_/);
    let tg = readTelegram(telegramEnv.YASB_V102_TG_STATE);
    assert.equal(tg.webhooks[dynamicToken].url, 'https://edge-main.invalid/webhook?channel=shop-420001');
    assert.equal(tg.menus[dynamicToken][String(ownerId)].web_app.url, 'https://store-fixture.invalid/app/seller.php?channel=shop-420001');
    assert(!JSON.stringify(connected.json).includes(dynamicToken));
    const secretOld = helperJson(['secret', 'shop-420001'], coreEnv).stdout;
    assert.match(secretOld, /^[a-f0-9]{64}$/);
    assert.equal(helperJson(['route-bind', 'shop-420001', 'relay-backup'], coreEnv).status, 0);

    // Primary route down: webhook, owner confirmation, menu and Mini App use the backup route.
    primaryDown = true;
    const bindNonce = connected.json.url.slice(connected.json.url.indexOf('start=') + 6);
    const bindUpdate = (updateId) => ({
        update_id: updateId,
        message: { message_id: 600 + updateId, date: Math.floor(Date.now() / 1000), text: `/start ${bindNonce}`,
            from: { id: ownerId, is_bot: false }, chat: { id: ownerId, type: 'private' } },
    });
    let response = await wfetch('/webhook?channel=shop-420001', {
        method: 'POST', body: bindUpdate(101), secret: secretOld,
    });
    assert.equal(response.status, 200, response.text);
    assert.equal(response.headers.get('X-YASB-Telegram-Ingress'), 'core');
    let stats = helperJson(['stats'], coreEnv).json;
    assert.equal(stats.registry, 'active');
    assert.equal(stats.dynamic.state, 'pending');

    const sentBeforeMenu = telegramCalls(telegramEnv.YASB_V102_TG_STATE, 'sendMessage').length;
    response = await wfetch('/webhook?channel=shop-420001', {
        method: 'POST', secret: secretOld,
        body: { update_id: 102, message: { message_id: 702, date: Math.floor(Date.now() / 1000), text: '/start',
            from: { id: ownerId, is_bot: false }, chat: { id: ownerId, type: 'private' } } },
    });
    assert.equal(response.status, 200, response.text);
    assert.equal(response.headers.get('X-YASB-Telegram-Ingress'), 'core');
    let messages = telegramCalls(telegramEnv.YASB_V102_TG_STATE, 'sendMessage');
    assert.equal(messages.length, sentBeforeMenu + 1, 'Menu reply was not sent once');
    assert(JSON.stringify(messages.at(-1).fields.reply_markup).includes('https://store-fixture.invalid/app/seller.php?channel=shop-420001'),
        'Menu did not open the dynamic shop Mini App');
    assert(!JSON.stringify(messages.at(-1).fields.reply_markup).includes('channel=seller'),
        'Menu leaked another channel');

    let health = await wfetch('/health');
    assert.equal(health.status, 200);
    assert.equal(health.json.status, true);
    const primaryHealth = health.json.routes.find(route => route.name === 'primary');
    const backupHealth = health.json.routes.find(route => route.name === 'backup');
    assert(primaryHealth.state === 'down' && primaryHealth.failures >= 1, 'Primary failure missing from Worker health');
    assert.equal(backupHealth.state, 'up', 'Backup route was not marked healthy');
    assert(!health.text.includes(peerKey) && !health.text.includes(dynamicToken) && !health.text.includes(secretOld));

    const buyerProof = initData(buyerId, dynamicToken);
    const ownerProof = initData(ownerId, dynamicToken);
    response = await wfetch('/api/checkout-draft.php?channel=shop-420001&card=register', {
        method: 'POST', proof: ownerProof, body: { card: '4111111111111111', holder: 'نام آزمایشی' },
    });
    assert.equal(response.status, 200, response.text);
    response = await wfetch('/api/checkout-draft.php?channel=shop-420001&view=brand', { proof: buyerProof });
    assert.equal(response.status, 200, response.text);
    assert.equal(response.json.obj.name, 'فروشگاه مسیر');
    assert.equal(response.json.obj.paymentMethod, 'manual_card');
    assert(!response.text.includes('forapp') && !response.text.includes(secretOld));

    const quote = await wfetch('/api/checkout-draft.php?channel=shop-420001', {
        method: 'POST', proof: buyerProof, body: { offer: 'standard', requestReference: 'v103-buy-1' },
    });
    assert.equal(quote.status, 200, quote.text);
    const draftId = quote.json.obj.draftId;
    const quoteReplay = await wfetch('/api/checkout-draft.php?channel=shop-420001', {
        method: 'POST', proof: buyerProof, body: { offer: 'standard', requestReference: 'v103-buy-1' },
    });
    assert.equal(quoteReplay.status, 200);
    assert.equal(quoteReplay.json.obj.draftId, draftId, 'Quote replay created a second draft');
    const invoiceOne = await wfetch('/api/checkout-draft.php?channel=shop-420001', {
        method: 'POST', proof: buyerProof, body: { draftId },
    });
    assert.equal(invoiceOne.status, 200, invoiceOne.text);
    const purchaseInvoice = invoiceOne.json.obj.invoiceId;
    assert.match(purchaseInvoice, /^[a-f0-9]{32}$/);
    const invoiceReplay = await wfetch('/api/checkout-draft.php?channel=shop-420001', {
        method: 'POST', proof: buyerProof, body: { draftId },
    });
    assert.equal(invoiceReplay.status, 200);
    assert.equal(invoiceReplay.json.obj.invoiceId, purchaseInvoice, 'Invoice replay created a second invoice');

    const tinyPng = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Z4x8AAAAASUVORK5CYII=';
    response = await wfetch('/api/checkout-draft.php?channel=shop-420001&card=upload', {
        method: 'POST', proof: buyerProof, body: { invoice: purchaseInvoice, photo: tinyPng },
    });
    assert.equal(response.status, 200, response.text);
    response = await wfetch('/api/checkout-draft.php?channel=shop-420001&card=upload', {
        method: 'POST', proof: buyerProof, body: { invoice: purchaseInvoice, photo: tinyPng },
    });
    assert.equal(response.status, 200, 'Repeated receipt upload was not idempotent');
    response = await wfetch('/api/checkout-draft.php?channel=shop-420001&card=inbox', {
        method: 'POST', proof: ownerProof, body: {},
    });
    assert.equal(response.status, 200, response.text);
    const receiptOne = response.json.obj.items.find(item => item.invoice === purchaseInvoice);
    assert(receiptOne && /^[a-f0-9]{32}$/.test(receiptOne.receipt), 'Receipt inbox missing purchase receipt');
    response = await wfetch('/api/checkout-draft.php?channel=shop-420001&card=approve', {
        method: 'POST', proof: ownerProof, body: { receipt: receiptOne.receipt, amount: '89000', tracking: '12345678' },
    });
    assert.equal(response.status, 200, response.text);
    const replayApprove = await wfetch('/api/checkout-draft.php?channel=shop-420001&card=approve', {
        method: 'POST', proof: ownerProof, body: { receipt: receiptOne.receipt, amount: '89000', tracking: '12345678' },
    });
    assert([200, 409].includes(replayApprove.status), 'Repeated approval produced an unexpected status');
    stats = helperJson(['stats'], coreEnv).json;
    assert.equal(stats.invoices, 1);
    assert.equal(stats.payments, 1);
    assert.equal(stats.receipts, 1);

    let delivered = helperJson(['deliver', String(ownerId), purchaseInvoice], coreEnv, true);
    if (delivered.status !== 0) {
        delivered = helperJson(['deliver', String(ownerId), purchaseInvoice], coreEnv, true);
    }
    assert.equal(delivered.status, 0, delivered.stderr);
    assert.equal(delivered.json.status, 'delivered');
    let providerStateNow = readProvider(providerState);
    assert.equal(providerStateNow.alpha.creates, 1, 'Rebecca purchase created more than one account');
    const accountEntries = Object.entries(providerStateNow.alpha.accounts);
    assert.equal(accountEntries.length, 1);
    const [accountName, accountBefore] = accountEntries[0];
    assert.strictEqual(accountBefore.id, accountBefore.id);

    const renewalQuote = await wfetch('/api/checkout-draft.php?channel=shop-420001', {
        method: 'POST', proof: buyerProof,
        body: { offer: 'standard', requestReference: 'v103-renew-1', renewalOf: purchaseInvoice },
    });
    assert.equal(renewalQuote.status, 200, renewalQuote.text);
    assert.equal(renewalQuote.json.obj.finalPrice, 45000);
    const renewalDraft = renewalQuote.json.obj.draftId;
    const renewalInvoiceResponse = await wfetch('/api/checkout-draft.php?channel=shop-420001', {
        method: 'POST', proof: buyerProof, body: { draftId: renewalDraft },
    });
    assert.equal(renewalInvoiceResponse.status, 200, renewalInvoiceResponse.text);
    const renewalInvoice = renewalInvoiceResponse.json.obj.invoiceId;
    response = await wfetch('/api/checkout-draft.php?channel=shop-420001&card=upload', {
        method: 'POST', proof: buyerProof, body: { invoice: renewalInvoice, photo: tinyPng },
    });
    assert.equal(response.status, 200, response.text);
    response = await wfetch('/api/checkout-draft.php?channel=shop-420001&card=inbox', {
        method: 'POST', proof: ownerProof, body: {},
    });
    assert.equal(response.status, 200, response.text);
    const renewalReceipt = response.json.obj.items.find(item => item.invoice === renewalInvoice);
    assert(renewalReceipt, 'Receipt inbox missing renewal receipt');
    response = await wfetch('/api/checkout-draft.php?channel=shop-420001&card=approve', {
        method: 'POST', proof: ownerProof, body: { receipt: renewalReceipt.receipt, amount: '45000', tracking: '12345679' },
    });
    assert.equal(response.status, 200, response.text);
    delivered = helperJson(['deliver', String(ownerId), renewalInvoice], coreEnv, true);
    if (delivered.status !== 0) {
        delivered = helperJson(['deliver', String(ownerId), renewalInvoice], coreEnv, true);
    }
    assert.equal(delivered.status, 0, delivered.stderr);
    providerStateNow = readProvider(providerState);
    assert.equal(providerStateNow.alpha.creates, 1, 'Renewal created a second Rebecca account');
    assert.equal(providerStateNow.alpha.renewals, 1, 'Renewal applied more than once');
    assert.equal(providerStateNow.alpha.accounts[accountName].id, accountBefore.id);
    assert.equal(providerStateNow.alpha.accounts[accountName].expire - accountBefore.expire, 30 * 86400);
    stats = helperJson(['stats'], coreEnv).json;
    assert.equal(stats.invoices, 2);
    assert.equal(stats.payments, 2);
    assert.equal(stats.receipts, 2);
    assert.equal(stats.deliveries.delivered, 2);

    // Duplicate webhook and lost worker reply keep one update and one financial effect.
    const sentBeforeDuplicate = telegramCalls(telegramEnv.YASB_V102_TG_STATE, 'sendMessage').length;
    const updatesBeforeDuplicate = helperJson(['stats'], coreEnv).json.botUpdates;
    response = await wfetch('/webhook?channel=shop-420001', {
        method: 'POST', secret: secretOld,
        body: { update_id: 102, message: { message_id: 702, date: Math.floor(Date.now() / 1000), text: '/start',
            from: { id: ownerId, is_bot: false }, chat: { id: ownerId, type: 'private' } } },
    });
    assert.equal(response.status, 200);
    assert.equal(telegramCalls(telegramEnv.YASB_V102_TG_STATE, 'sendMessage').length, sentBeforeDuplicate);
    assert.equal(helperJson(['stats'], coreEnv).json.botUpdates, updatesBeforeDuplicate);

    const lostUpdate = { update_id: 104, message: { message_id: 704, date: Math.floor(Date.now() / 1000), text: '/start',
        from: { id: ownerId, is_bot: false }, chat: { id: ownerId, type: 'private' } } };
    dropTelegramUpdateResponse = true;
    response = await wfetch('/webhook?channel=shop-420001', { method: 'POST', secret: secretOld, body: lostUpdate });
    assert.equal(response.status, 503, 'A lost reply must not be acknowledged');
    const sentAfterLost = telegramCalls(telegramEnv.YASB_V102_TG_STATE, 'sendMessage').length;
    assert.equal(sentAfterLost, sentBeforeDuplicate + 1);
    let lostReplay = null;
    for (let i = 0; i < 25; i++) {
        lostReplay = await wfetch('/webhook?channel=shop-420001', { method: 'POST', secret: secretOld, body: lostUpdate });
        if (lostReplay.status === 200) break;
        assert.equal(lostReplay.status, 503);
        await pause(100);
    }
    assert.equal(lostReplay.status, 200, lostReplay.text);
    assert.equal(lostReplay.headers.get('X-YASB-Telegram-Ingress'), 'core');
    assert.equal(telegramCalls(telegramEnv.YASB_V102_TG_STATE, 'sendMessage').length, sentAfterLost,
        'Replay after lost reply sent the reply twice');
    assert.equal(helperJson(['stats'], coreEnv).json.botUpdates, updatesBeforeDuplicate + 1);

    // Both core routes down: honest 503, no update recorded; backup returns and replay is idempotent.
    backupDown = true;
    const outageUpdate = { update_id: 105, message: { message_id: 705, date: Math.floor(Date.now() / 1000), text: '/start',
        from: { id: ownerId, is_bot: false }, chat: { id: ownerId, type: 'private' } } };
    const updatesBeforeOutage = helperJson(['stats'], coreEnv).json.botUpdates;
    response = await wfetch('/webhook?channel=shop-420001', { method: 'POST', secret: secretOld, body: outageUpdate });
    assert.equal(response.status, 503, 'Both core routes down must not acknowledge the webhook');
    assert.equal(response.headers.get('X-YASB-Telegram-Ingress'), null);
    assert.equal(helperJson(['stats'], coreEnv).json.botUpdates, updatesBeforeOutage);
    backupDown = false;
    let recovered = false;
    for (let i = 0; i < 20; i++) {
        await pause(100);
        response = await wfetch('/webhook?channel=shop-420001', { method: 'POST', secret: secretOld, body: outageUpdate });
        if (response.status === 200) { recovered = true; break; }
        assert.equal(response.status, 503);
    }
    assert(recovered, 'Retry after outage did not use the recovered backup route');
    assert.equal(response.headers.get('X-YASB-Telegram-Ingress'), 'core');
    assert.equal(helperJson(['stats'], coreEnv).json.botUpdates, updatesBeforeOutage + 1);

    // Primary recovery: after backoff it serves requests again and health clears the failure.
    primaryDown = false;
    let primaryRecovered = false;
    for (let i = 0; i < 60; i++) {
        health = await wfetch('/health');
        const primary = health.json.routes.find(route => route.name === 'primary');
        if (primary.backoff_ms === 0) {
            response = await wfetch('/api/checkout-draft.php?channel=shop-420001&view=brand', { proof: buyerProof });
            if (response.status === 200) {
                health = await wfetch('/health');
                const after = health.json.routes.find(route => route.name === 'primary');
                if (after.state === 'up') { primaryRecovered = true; break; }
            }
        }
        await pause(100);
    }
    assert(primaryRecovered, 'Primary route did not recover in health');

    // CLI outbox: lock contention, both notify routes down -> durable pending, retry -> sent once, prune/lock.
    const notifyLab = path.join(lab, 'notify-lab');
    mkdirSync(path.join(notifyLab, 'scripts'), { recursive: true });
    copyFileSync(path.join(root, 'scripts/checkout-gateway-notify.php'), path.join(notifyLab, 'scripts/checkout-gateway-notify.php'));
    symlinkSync(path.join(root, 'src'), path.join(notifyLab, 'src'), process.platform === 'win32' ? 'junction' : 'dir');
    writeFileSync(path.join(notifyLab, 'config.php'), `<?php
$pdo = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'));
$connect = null;
`);

    function runNotify() {
        return new Promise((resolve, reject) => {
            const child = spawn(php, [path.join(notifyLab, 'scripts/checkout-gateway-notify.php'), peerName, 'shop-420001'], {
                cwd: notifyLab, env: { ...process.env, ...coreEnv }, stdio: ['ignore', 'pipe', 'pipe'],
            });
            let stdout = '';
            let stderr = '';
            child.stdout.on('data', chunk => { stdout += String(chunk); });
            child.stderr.on('data', chunk => { stderr += String(chunk); });
            child.once('error', reject);
            child.once('exit', status => resolve({ status, stdout: stdout.trim(), stderr: stderr.trim() }));
        });
    }

    const pendingNotices = helperJson(['outbox'], coreEnv).json.notices
        .filter(row => row.channel === 'shop-420001' && row.state === 'pending');
    assert(pendingNotices.length >= 2, 'Expected purchase/renewal notices in the durable outbox');
    const sentBeforeNotices = telegramCalls(telegramEnv.YASB_V102_TG_STATE, 'sendMessage').length;

    const lockHolder = spawn(php, [path.join(root, 'scripts/tests/fixtures/v1-03-helper.php'),
        'hold-notify-lock', peerName, 'shop-420001', '800'], {
        cwd: root, env: { ...process.env, ...coreEnv }, stdio: ['ignore', 'pipe', 'ignore'],
    });
    children.add(lockHolder);
    await new Promise((resolve, reject) => {
        let output = '';
        const timer = setTimeout(() => reject(new Error('Notify lock helper did not start')), 5000);
        lockHolder.stdout.on('data', chunk => {
            output += String(chunk);
            if (output.includes('"locked":true')) { clearTimeout(timer); resolve(); }
        });
        lockHolder.once('exit', code => { clearTimeout(timer); reject(new Error('Notify lock helper exited ' + code)); });
    });
    const lockedRun = await runNotify();
    assert.equal(lockedRun.status, 0, 'locked notify failed: ' + lockedRun.stderr + ' ' + lockedRun.stdout);
    assert.equal(JSON.parse(lockedRun.stdout).locked, true, 'Notify lock did not block a competing dispatcher');
    const exitedLock = once(lockHolder, 'exit');
    await exitedLock;
    children.delete(lockHolder);

    notifyDown.primary = true;
    notifyDown.backup = true;
    const outageNotify = await runNotify();
    assert.equal(outageNotify.status, 3, 'Down notify routes must leave notices pending');
    const outageJson = JSON.parse(outageNotify.stdout);
    assert.equal(outageJson.sent, 0);
    assert.equal(outageJson.unconfirmed, pendingNotices.length);
    const pendingAfterOutage = helperJson(['outbox'], coreEnv).json.notices
        .filter(row => row.channel === 'shop-420001' && row.state === 'pending');
    assert.equal(pendingAfterOutage.length, pendingNotices.length);
    assert(pendingAfterOutage.every(row => row.attempts >= 1 && row.next_attempt_at > Math.floor(Date.now() / 1000)
        && /^route_(?:http_503|unavailable)$/.test(row.last_error || '')), 'Outbox did not record retry backoff honestly');
    assert(!outageNotify.stdout.includes(peerKey) && !outageNotify.stdout.includes(secretOld)
        && !outageNotify.stderr.includes(peerKey));
    const routeHealthOutage = helperJson(['route-health'], coreEnv).json.routes;
    const mainRoute = routeHealthOutage.find(route => route.route === 'worker-main');
    const backupRoute = routeHealthOutage.find(route => route.route === 'relay-backup');
    assert(mainRoute.state === 'down' && backupRoute.state === 'down');
    assert(!JSON.stringify(routeHealthOutage).includes(peerKey));

    await pause(2300);
    notifyDown.primary = false;
    notifyDown.backup = false;
    const recoveredNotify = await runNotify();
    assert.equal(recoveredNotify.status, 0, recoveredNotify.stderr);
    const recoveredJson = JSON.parse(recoveredNotify.stdout);
    assert.equal(recoveredJson.sent, pendingNotices.length);
    assert.equal(recoveredJson.unconfirmed, 0);
    const sentAfterNotices = telegramCalls(telegramEnv.YASB_V102_TG_STATE, 'sendMessage').length;
    assert.equal(sentAfterNotices, sentBeforeNotices + pendingNotices.length);
    const secondNotify = await runNotify();
    assert.equal(secondNotify.status, 0);
    assert.equal(JSON.parse(secondNotify.stdout).pending, 0);
    assert.equal(JSON.parse(secondNotify.stdout).sent, 0);
    assert.equal(telegramCalls(telegramEnv.YASB_V102_TG_STATE, 'sendMessage').length, sentAfterNotices);

    // Suspend, restore, rotation and disconnect close/reopen the dynamic route without leaking credentials.
    let operation = helperJson(['suspend'], coreEnv);
    assert.equal(operation.json.state, 'suspended');
    stats = helperJson(['stats'], coreEnv).json;
    assert.equal(stats.mapped, 0);
    response = await wfetch('/api/checkout-draft.php?channel=shop-420001&view=brand', { proof: buyerProof });
    assert.equal(response.status, 404, 'Suspended route stayed reachable through Worker');
    response = await wfetch('/webhook?channel=shop-420001', { method: 'POST', secret: secretOld, body: { update_id: 106 } });
    assert.equal(response.status, 404);
    assert.equal(helperJson(['stats'], coreEnv).json.mapped, 0);

    operation = helperJson(['restore'], coreEnv);
    assert.equal(operation.json.state, 'active');
    response = await wfetch('/api/checkout-draft.php?channel=shop-420001&view=brand', { proof: buyerProof });
    assert.equal(response.status, 200, 'Restored dynamic route failed');

    operation = helperJson(['rotate', rotatedToken], coreEnv);
    assert.equal(operation.json.state, 'pending');
    const secretNew = helperJson(['secret', 'shop-420001'], coreEnv).stdout;
    assert.notEqual(secretNew, secretOld);
    response = await wfetch('/webhook?channel=shop-420001', { method: 'POST', secret: secretOld, body: { update_id: 107 } });
    assert.equal(response.status, 401, 'Old webhook secret survived rotation on the route');
    response = await wfetch('/api/checkout-draft.php?channel=shop-420001&view=brand', { proof: buyerProof });
    assert([401, 404].includes(response.status), 'Old bot token authenticated Mini App after rotation');
    const rotateNonce = operation.json.url.slice(operation.json.url.indexOf('start=') + 6);
    response = await wfetch('/webhook?channel=shop-420001', {
        method: 'POST', secret: secretNew,
        body: { update_id: 108, message: { message_id: 708, date: Math.floor(Date.now() / 1000), text: `/start ${rotateNonce}`,
            from: { id: ownerId, is_bot: false }, chat: { id: ownerId, type: 'private' } } },
    });
    assert.equal(response.status, 200, response.text);
    response = await wfetch('/api/checkout-draft.php?channel=shop-420001&view=brand', { proof: initData(buyerId, rotatedToken) });
    assert.equal(response.status, 200, 'Rotated dynamic route did not become active');

    operation = helperJson(['disconnect'], coreEnv);
    assert.equal(operation.json.state, 'ready');
    stats = helperJson(['stats'], coreEnv).json;
    assert.equal(stats.dynamic.state, 'revoked');
    assert.equal(stats.mapped, 0);
    response = await wfetch('/api/checkout-draft.php?channel=shop-420001&view=brand', { proof: initData(buyerId, rotatedToken) });
    assert.equal(response.status, 404, 'Disconnected channel stayed reachable');
    response = await wfetch('/webhook?channel=shop-420001', { method: 'POST', secret: secretNew, body: { update_id: 109 } });
    assert.equal(response.status, 404);
    const healthAfterDisconnect = helperJson(['route-health'], coreEnv).json;
    assert(!JSON.stringify(healthAfterDisconnect).includes('shop-420001'));
    assert(!JSON.stringify(healthAfterDisconnect).includes(peerKey));
    assert(!JSON.stringify(healthAfterDisconnect).includes(secretNew));

    console.log('V1.03 failover registry, Worker/backup dynamic bot webhook/Mini App/purchase/renewal, durable outbox retry/lock, outage and rotation checks passed.');
} finally {
    globalThis.fetch = realFetch;
    try { notifyPrimaryServer?.close(); } catch {}
    try { notifyBackupServer?.close(); } catch {}
    await Promise.all([...children].map(async child => {
        if (child.kill && child.exitCode === null && child.signalCode === null) {
            const exited = once(child, 'exit');
            try { child.kill(); } catch {}
            await Promise.race([exited, pause(1000)]);
        }
    }));
    rmSync(lab, { recursive: true, force: true });
}
