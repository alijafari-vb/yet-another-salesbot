import assert from 'node:assert/strict';
import { spawn, execFile, execFileSync } from 'node:child_process';
import { createHmac, randomBytes } from 'node:crypto';
import { once } from 'node:events';
import { readFileSync, writeFileSync, mkdtempSync, mkdirSync, copyFileSync, rmSync, existsSync } from 'node:fs';
import http from 'node:http';
import https from 'node:https';
import { createRequire } from 'node:module';
import path from 'node:path';
import os from 'node:os';
import { setTimeout as pause } from 'node:timers/promises';
import { promisify } from 'node:util';
import { fileURLToPath } from 'node:url';
import { testProxy } from './fixtures/gateway-proxy.mjs';
import { seal } from '../../gateway/protocol.mjs';

const root = fileURLToPath(new URL('../..', import.meta.url));
const gatewayRequire = createRequire(new URL('../../gateway/package.json', import.meta.url));
const { Miniflare } = gatewayRequire('miniflare');
const run = promisify(execFile);
const php = process.env.FAOXIMA_TEST_PHP || 'php';
const lab = mkdtempSync(path.join(os.tmpdir(), 'yasb-gateway-p1-'));
const children = new Set();
const nonce = () => randomBytes(32).toString('hex');
const peer = { name: 'fixture', key: nonce() };
const tunnelKey = nonce();
const names = ['alpha', 'beta'];
const shops = Object.fromEntries(names.map((name, index) => [name, {
    independentStore: true, sellerId: 21 + index, botToken: `${101 + index}:${nonce()}`, webhookSecret: nonce(), paymentSigningKey: nonce(), reportKey: nonce(),
    brand: { name, mark: name[0], accent: '#64a8e8' },
    offers: { standard: { target: 'standard', label: 'اشتراک ۳۰ روزه', finalPrice: 89000, wholesalePrice: 54000,
        loyaltyPoints: 11, renewalPrice: 45000, renewalWholesalePrice: 28000, renewalLoyaltyPoints: 7 } },
}]));
const routes = Object.fromEntries(names.map((name, i) => [21 + i, { standard: { driver: 'rebecca',
    panelCode: name, rebeccaAdminId: 51 + i, serviceId: 71 + i, durationDays: 30, dataLimitBytes: 10737418240 } }]));
const channels = Object.fromEntries(names.map(name => [name, { botToken: shops[name].botToken, webhookSecret: shops[name].webhookSecret,
    storeUrl: `https://web.fixture.test/app/seller.php?channel=${name}` }]));
const env = { ...process.env, FAOXIMA_CHECKOUT_DRAFT_CHANNELS: JSON.stringify(shops),
    FAOXIMA_CHECKOUT_DELIVERY_ROUTES: JSON.stringify(routes), YASB_SELLER_FIXTURE_PATH: lab,
    YASB_TEST_GATEWAY_CREDIT: '1', YASB_LEGACY_FORAPP_KEY: nonce(),
    FAOXIMA_CHECKOUT_GATEWAY_PEERS: JSON.stringify({ fixture: { key: peer.key, channels: names } }) };
const fixture = 'scripts/tests/fixtures/seller-bots.php';
const certFile = path.join(lab, 'cert.pem');
const keyFile = path.join(lab, 'key.pem');
const statePath = path.join(lab, 'rebecca.json');

async function spawnListen(file, args, vars, parse) {
    const process = spawn(file, args, { cwd: root, env: vars });
    children.add(process);
    const port = await new Promise((resolve, reject) => {
        const timer = setTimeout(() => reject(new Error('Fixture listener did not start')), 8000);
        const stream = parse ? process.stdout : process.stderr;
        stream.on('data', chunk => {
            const match = parse ? String(chunk).match(/"listening":([0-9]+)/) : String(chunk).match(/127\.0\.0\.1:([0-9]+)/);
            if (match) { clearTimeout(timer); resolve(Number(match[1])); }
            if (String(chunk).includes('[checkout-gateway]')) globalThis.process.stderr.write(chunk);
        });
        process.once('error', error => { clearTimeout(timer); reject(error); });
        process.once('exit', code => { clearTimeout(timer); reject(new Error(`Fixture exited with ${code}`)); });
    });
    return { child: process, port };
}

async function stop(node) {
    if (node.child.exitCode === null && node.child.signalCode === null) {
        const exited = once(node.child, 'exit');
        node.child.kill();
        await exited;
    }
    children.delete(node.child);
}

async function cli(args, options = {}) {
    const result = await run(php, args, { cwd: root, env: { ...env, ...options } });
    return result.stdout;
}

async function listening(server) {
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    return `http://127.0.0.1:${server.address().port}`;
}

function tlsRequest(url, method = 'GET', body, headers = {}) {
    return new Promise((resolve, reject) => {
        const request = https.request(url, { method, ca: readFileSync(certFile), headers }, response => {
            response.setEncoding('utf8');
            let text = '';
            response.on('data', chunk => { text += chunk; });
            response.on('end', () => resolve(new Response(text, { status: response.statusCode, headers: response.headers })));
        });
        request.on('error', reject);
        request.setTimeout(15000, () => request.destroy(new Error('TLS fixture timed out')));
        request.end(body);
    });
}

async function waitFor(check) {
    for (let i = 0; i < 50; i++) {
        if (await check()) return;
        await pause(100);
    }
    throw new Error('Expected gateway route state was not reached');
}

function proof(token) {
    const fields = { auth_date: String(Math.floor(Date.now() / 1000)), user: JSON.stringify({ id: 710000010002 }) };
    fields.hash = createHmac('sha256', createHmac('sha256', 'WebAppData').update(token).digest())
        .update(`auth_date=${fields.auth_date}\nuser=${fields.user}`).digest('hex');
    return new URLSearchParams(fields).toString();
}

function beginNode(config, botOrigin) {
    return spawnListen(process.execPath, ['--import', './scripts/tests/fixtures/gateway-fetch.mjs', 'gateway/node.mjs'], {
        PATH: process.env.PATH, NODE_EXTRA_CA_CERTS: certFile, YASB_TEST_BOT_ORIGIN: botOrigin,
        YASB_NODE_CONFIG: JSON.stringify({ peer, tunnelKey, channels, certFile, keyFile, caFile: certFile, ...config }),
    }, true);
}

function botEndpoint(sent) {
    return http.createServer(async (req, res) => {
        const channel = names.find(name => req.url === `/bot${shops[name].botToken}/sendMessage`);
        if (!channel || req.method !== 'POST') return res.writeHead(404).end();
        const chunks = [];
        for await (const chunk of req) chunks.push(chunk);
        sent.push({ channel, ...JSON.parse(Buffer.concat(chunks).toString()) });
        res.writeHead(200, { 'Content-Type': 'application/json' }).end('{"ok":true,"result":{"message_id":12}}');
    });
}

async function runGatewayCases() {
    // All clients are confined to the dedicated fixture database and provider processes.
    assert.match(process.env.FAOXIMA_TEST_DSN ?? '', /^mysql:host=127\.0\.0\.1;dbname=yasb_seller_[a-z0-9_]+;charset=utf8mb4$/);
    execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
        '-subj', '/CN=localhost', '-addext', 'subjectAltName=IP:127.0.0.1,DNS:localhost',
        '-keyout', keyFile, '-out', certFile], { stdio: 'ignore' });
    await cli([fixture, 'setup']);
    const app = await spawnListen(php, ['-S', '127.0.0.1:0', '-t', root, fixture], env);
    const origin = `http://127.0.0.1:${app.port}`;
    writeFileSync(statePath, JSON.stringify(Object.fromEntries(names.map(name =>
        [name, { accounts: {}, creates: 0, readUnavailable: false, loseRenewalReply: true }]))));
    writeFileSync(statePath + '.release', '');
    const provider = await spawnListen(php, ['-S', '127.0.0.1:0', '-t', root, 'scripts/tests/fixtures/checkout-rebecca.php'],
        { ...env, FAOXIMA_MARZBAN_FIXTURE_STATE: statePath });
    await cli([fixture, 'panels', `http://127.0.0.1:${provider.port}`]);
    const sent = [];
    const bot = botEndpoint(sent);
    const botOrigin = await listening(bot);
    const cases = [];
    const workerCli = path.join(lab, 'scripts', 'checkout-delivery.php');
    const notifyCli = path.join(lab, 'scripts', 'checkout-gateway-notify.php');

    async function prepareCli() {
        if (!existsSync(workerCli)) {
            mkdirSync(path.dirname(workerCli), { recursive: true });
            copyFileSync(path.join(root, 'scripts', 'checkout-delivery.php'), workerCli);
            copyFileSync(path.join(root, 'scripts', 'checkout-gateway-notify.php'), notifyCli);
        }
    }

    async function checkoutCase(label, request, notifyOrigin, updates = true, interrupt = null) {
        const index = cases.length;
        const initialMessages = sent.length;
        const times = [];
        for (const [channel, shop] of Object.entries(shops)) {
            const headers = { 'X-Telegram-Init-Data': proof(shop.botToken), 'Content-Type': 'application/json', 'X-YASB-Checkout-Version': '1' };
            const query = `/api/checkout-draft.php?channel=${channel}`;
            const api = (suffix = '', body) => request(query + suffix, body ? 'POST' : 'GET', body && JSON.stringify(body), headers);
            const local = (suffix = '', body) => fetch(origin + query + suffix, { method: body ? 'POST' : 'GET',
                headers, ...(body ? { body: JSON.stringify(body) } : {}) });
            const call = async response => {
                const r = await response;
                const body = await r.json();
                assert.equal(r.status, 200, JSON.stringify(body));
                return body.obj;
            };
            const cross = await request(query + '&view=offers', 'GET', undefined, { ...headers,
                'X-Telegram-Init-Data': proof(shops[channel === 'alpha' ? 'beta' : 'alpha'].botToken) });
            assert.equal(cross.status, 401, await cross.text());

            assert.deepEqual(await call(api('&view=offers')), await call(local('&view=offers')));
            if (updates) {
                const webhookBody = JSON.stringify({ update_id: index + 35000,
                    message: { text: '/start', from: { id: 710000010002 }, chat: { id: 710000010002, type: 'private' } } });
                const hook = secret => request(`/webhook?channel=${channel}`, 'POST', webhookBody,
                    { 'Content-Type': 'application/json', 'X-Telegram-Bot-Api-Secret-Token': secret });
                assert.equal((await hook('wrong')).status, 401);
                assert.equal((await hook(shop.webhookSecret)).status, 200);
                assert.equal((await hook(shop.webhookSecret)).status, 200);
            }
            let purchase;
            for (const [kind, price] of [['purchase', 89000], ['renewal', 45000]]) {
                const pointsBefore = await call(local('&view=loyalty'));
                assert.deepEqual(await call(api('&view=loyalty')), pointsBefore);
                const order = { offer: 'standard', requestReference: `p1-${index}-${kind}`, ...(purchase ? { renewalOf: purchase } : {}) };
                const started = performance.now();
                const quote = await call(api('', order));
                times.push(performance.now() - started);
                assert.equal(quote.finalPrice, price);
                assert.deepEqual(quote, await call(local('', order)));
                const invoice = await call(api('', { draftId: quote.draftId }));
                assert.deepEqual(invoice, await call(api('', { draftId: quote.draftId })));
                const id = invoice.invoiceId;
                const before = purchase ? JSON.parse(readFileSync(statePath, 'utf8'))[channel].accounts[purchase] : null;
                const pay = async () => {
                    const body = JSON.stringify({ invoiceId: id, paymentId: `${index}-${kind}`, amountToman: price });
                    const key = Buffer.from(shop.paymentSigningKey, 'hex');
                    const signature = createHmac('sha256', key).update(`yasb.checkout.payment.v1\n${channel}\n${body}`).digest('hex');
                    return call(fetch(`${origin}${query}&event=payment`, {
                        method: 'POST', body, headers: { 'Content-Type': 'application/json', 'X-Checkout-Payment-Signature': signature },
                    }));
                };
                assert.equal((await pay()).status, 'ready_for_delivery');
                await prepareCli();
                try { await cli([workerCli, String(shop.sellerId), id]); }
                catch (error) {
                    assert.equal(error.code, 3);
                    assert.equal(JSON.parse(error.stdout).status, 'retry');
                }
                assert.equal(JSON.parse(await cli([workerCli, String(shop.sellerId), id])).status, 'delivered');
                assert.equal((await pay()).status, 'delivered');
                if (interrupt && channel === 'alpha' && kind === 'purchase') {
                    // Disconnect after delivery and before the customer reads the result. The local shop must still work
                    // while the external edge is down, and a retry must not grant points twice.
                    const restore = await interrupt();
                    assert.equal((await api(`&invoiceId=${id}`)).status, 503);
                    assert.equal((await call(local(`&invoiceId=${id}`))).status, 'delivered');
                    await restore();
                    assert.equal((await pay()).status, 'delivered');
                    assert.equal((await call(api(`&invoiceId=${id}`))).status, 'delivered');
                }
                const pointsAfter = await call(api('&view=loyalty'));
                assert.deepEqual(pointsAfter, await call(local('&view=loyalty')));
                assert.equal(Number(pointsAfter.earnedPoints) - Number(pointsBefore.earnedPoints), kind === 'purchase' ? 11 : 7);
                assert.equal(pointsAfter.earnEvents, pointsBefore.earnEvents + 1);
                const result = await call(api(`&invoiceId=${id}`));
                assert.equal(result.status, 'delivered');
                assert.deepEqual(result, await call(local(`&invoiceId=${id}`)));
                if (purchase) {
                    const after = JSON.parse(readFileSync(statePath, 'utf8'))[channel].accounts[purchase];
                    assert.equal(result.renewalOf, purchase);
                    assert.equal(after.id, before.id);
                    assert.equal(after.data_limit, before.data_limit);
                    assert.equal(after.expire - before.expire, 30 * 86400);
                } else {
                    purchase = id;
                }
            }
        }
        assert.equal(sent.length, initialMessages);
        for (const channel of names) {
            const send = async () => JSON.parse(await cli(['-d', `curl.cainfo=${certFile}`, notifyCli, peer.name, channel],
                { FAOXIMA_CHECKOUT_GATEWAY_NOTIFY: notifyOrigin + '/notify' }));
            assert.deepEqual(await send(), { pending: updates ? 3 : 2, sent: updates ? 3 : 2, review: 0, unconfirmed: 0 });
            assert.deepEqual(await send(), { pending: 0, sent: 0, review: 0, unconfirmed: 0 });
        }
        if (updates) {
            assert.equal(sent.slice(initialMessages).filter(x => x.text.includes('خوش آمدید')).length, 2);
        }
        cases.push({ label, checkout: 4, notices: sent.length - initialMessages, quoteMs: times.map(x => Math.round(x)) });
        console.log(JSON.stringify(cases.at(-1)));
    }

    try {
        const badProof = await seal(peer, 'core', 'checkout', 'alpha',
            { method: 'GET', selector: { view: 'offers' }, proof: proof(shops.beta.botToken) });
        const directCore = await fetch(origin + '/api/checkout-gateway.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(badProof),
        });
        assert.equal(directCore.status, 401, await directCore.text());
        const mf = new Miniflare({
            modules: true, scriptPath: path.join(root, 'gateway/worker.mjs'), modulesRoot: path.join(root, 'gateway'),
            compatibilityDate: '2026-07-30',
            bindings: { GATEWAY_PEER: peer.name, GATEWAY_KEY: peer.key, GATEWAY_CHANNELS: JSON.stringify(channels),
                CORE_GATEWAY_URL: 'https://core.fixture.test/api/checkout-gateway.php' },
            outboundService: async request => {
                const url = new URL(request.url);
                const host = { 'core.fixture.test': origin, 'api.telegram.org': botOrigin }[url.hostname];
                if (!host) return new Response(null, { status: 403 });
                try {
                    const response = await fetch(host + url.pathname, { method: request.method,
                        headers: { 'Content-Type': 'application/json' }, body: await request.arrayBuffer() });
                    return response;
                } catch (error) {
                    console.error('Worker fixture outbound request failed', error);
                    throw error;
                }
            },
        });
        try {
            const worker = (await mf.ready).origin;
            const sender = (route, method, body, headers) => fetch(worker + route, { method, body, headers });
            const forged = await sender('/notify', 'POST', JSON.stringify(await seal({ ...peer, key: nonce() },
                'edge', 'notice', 'alpha', { id: 'start:1' })));
            assert.equal(forged.status, 401);
            await checkoutCase('cloudflare-workerd', sender, worker);
        } finally { await mf.dispose(); }

        for (const initiator of ['edge', 'core']) {
            for (const proxyType of [null, 'http', 'socks']) {
                const targetRole = initiator === 'core' ? 'edge' : 'core';
                const coreUrl = origin + '/api/checkout-gateway.php';
                const target = await beginNode({ role: targetRole, coreUrl }, botOrigin);
                const proxy = proxyType ? await testProxy(proxyType, target.port) : null;
                const connect = `wss://127.0.0.1:${target.port}/bridge`;
                const health = node => `https://127.0.0.1:${node.port}/health`;
                let connector;
                try {
                    if (proxy) {
                        connector = await beginNode({ role: initiator, coreUrl, connect, proxy: proxy.url('rejected') }, botOrigin);
                        await waitFor(() => proxy.counters().attempts > 0);
                        assert.equal((await (await tlsRequest(health(connector))).json()).connected, false);
                        assert.equal(proxy.counters().connections, 0);
                        await stop(connector);
                    }
                    connector = await beginNode({ role: initiator, coreUrl, connect, ...(proxy ? { proxy: proxy.url() } : {}) }, botOrigin);
                    await waitFor(async () => (await (await tlsRequest(health(connector))).json()).connected);
                    const edgeOrigin = `https://127.0.0.1:${(initiator === 'edge' ? connector : target).port}`;
                    const notifyOrigin = `https://127.0.0.1:${(initiator === 'core' ? connector : target).port}`;
                    const interrupt = proxy ? async () => {
                        const before = proxy.counters().connections;
                        assert.ok(before >= 1);
                        proxy.disconnect();
                        const connected = async node => (await (await tlsRequest(health(node))).json()).connected;
                        await waitFor(async () => !(await connected(connector)) && !(await connected(target)));
                        return async () => {
                            proxy.restore();
                            await waitFor(async () => await connected(connector) && await connected(target));
                            assert.ok(proxy.counters().connections > before);
                        };
                    } : null;
                    await checkoutCase(`vps-${initiator}-${proxyType ?? 'direct'}`,
                        (route, method, body, headers) => tlsRequest(edgeOrigin + route, method, body, headers), notifyOrigin, true, interrupt);
                } finally {
                    if (connector) await stop(connector);
                    proxy?.close();
                    await stop(target);
                }
            }
        }
        const snapshot = JSON.parse(await cli([fixture, 'snapshot']));
        assert.equal(snapshot.payments, 28);
        assert.equal(snapshot.botUpdates, 14);
        assert.equal(sent.length, 42);
        const accounts = JSON.parse(readFileSync(statePath, 'utf8'));
        for (const name of names) {
            assert.equal(accounts[name].creates, 7);
            assert.equal(accounts[name].renewals, 7);
            const report = await fetch(`${origin}/api/checkout-draft.php?channel=${name}&export=seller-credit`, {
                headers: { Authorization: 'Bearer ' + shops[name].reportKey },
            });
            assert.deepEqual(
                Object.fromEntries(Object.entries((await report.json()).obj).filter(([key]) => ['outstandingToman', 'reservedToman', 'reconciled'].includes(key))),
                { outstandingToman: 574000, reservedToman: 0, reconciled: true });
        }
        console.log('P1: Worker workerd and 6 TLS VPS cases passed; 14 purchases, 14 renewals, 42 notices, no duplicate effect.');
    } finally { bot.close(); }
}

try {
    await runGatewayCases();
} finally {
    await Promise.all([...children].map(child => stop({ child })));
    rmSync(lab, { recursive: true, force: true });
}
