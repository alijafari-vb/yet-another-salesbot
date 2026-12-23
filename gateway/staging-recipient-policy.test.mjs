import { test } from 'node:test';
import assert from 'node:assert/strict';
import { stagingRecipientPolicy, stagingTesterPolicy } from './staging-recipient-policy.mjs';
import { open, seal } from './protocol.mjs';
import normalWorker from './worker.mjs';
import worker from './worker.staging.mjs';

const env = {
    GATEWAY_CHANNELS: JSON.stringify({ primary: { webhookSecret: 'primary-fixture' }, seller: { webhookSecret: 'seller-fixture' } }),
    GATEWAY_PEER: 'fixture-peer',
    GATEWAY_KEY: 'a'.repeat(64),
    CORE_GATEWAY_URL: 'https://core.fixture.invalid/api/checkout-gateway.php',
    CORE_GATEWAY_PASSWORD: 'b'.repeat(64),
    STAGING_TESTER_IDS: '[101]',
};

test('recipient scope is mandatory and valid', () => {
    for (const raw of [undefined, '', '[]', '{}', '[0]', '[-1]', '["1"]', '[1,1]']) {
        assert.throws(() => stagingTesterPolicy(raw));
    }
});

test('only fixed roles and synthetic approved recipients reach sender', async () => {
    const sent = [];
    const send = stagingRecipientPolicy(stagingTesterPolicy('[101,202]'), (...args) => { sent.push(args); return true; });
    assert.equal(await send('primary', 101, 'fixture'), true);
    assert.equal(await send('seller', 202, 'fixture'), true);
    assert.equal(await send('primary', 303, 'fixture'), false);
    assert.equal(await send('other', 101, 'fixture'), false);
    assert.equal(await send('primary', '101', 'fixture'), false);
    assert.deepEqual(sent, [['primary', 101, 'fixture'], ['seller', 202, 'fixture']]);
});

test('unconfigured staging worker fails closed without a network call', async () => {
    const response = await worker.fetch(new Request('https://fixture.invalid/'), {});
    assert.equal(response.status, 503);
    assert.equal(response.headers.get('cache-control'), 'no-store');
    assert.deepEqual(await response.json(), { status: false });
});

test('staging entry requires the tester policy and a core ingress credential', async () => {
    const request = new Request('https://fixture.invalid/');
    assert.equal((await worker.fetch(request, { ...env, STAGING_TESTER_IDS: undefined })).status, 503);
    assert.equal((await worker.fetch(request, { ...env, CORE_GATEWAY_PASSWORD: undefined })).status, 503);
    assert.equal((await worker.fetch(request, env)).status, 404);
});

test('a pending managed seller leaves only the manager ingress reachable', async t => {
    const calls = [];
    const peer = { name: env.GATEWAY_PEER, key: env.GATEWAY_KEY };
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        assert.equal(url.href, env.CORE_GATEWAY_URL);
        calls.push(await open(peer, 'core', JSON.parse(options.body)));
        return Response.json({ status: true });
    });
    const initial = { ...env, STAGING_MANAGED_SELLER_PENDING: '1', ENABLE_TELEGRAM_UPDATES: '1',
        GATEWAY_CHANNELS: JSON.stringify({ primary: { webhookSecret: 'primary-fixture' } }) };
    const created = (channel, owner, secret = 'primary-fixture', settings = initial) => {
        const update = { update_id: 1, message: { chat: { type: 'private', id: owner }, from: { id: owner, is_bot: false },
            managed_bot_created: { bot: { id: 202, is_bot: true } } } };
        return worker.fetch(new Request(`https://edge.fixture.invalid/webhook?channel=${channel}`, {
            method: 'POST', headers: { 'X-Telegram-Bot-Api-Secret-Token': secret }, body: JSON.stringify(update),
        }), settings);
    };
    assert.equal((await created('primary', 101, 'wrong')).status, 401);
    assert.equal((await created('primary', 303)).headers.get('X-YASB-Telegram-Ingress'), null);
    assert.equal((await created('seller', 101)).status, 404);
    assert.equal((await created('primary', 101, 'primary-fixture', { ...initial, ENABLE_TELEGRAM_UPDATES: '0' })).status, 503);
    assert.equal((await created('primary', 101, 'primary-fixture', { ...initial, STAGING_MANAGED_SELLER_PENDING: '0' })).status, 503);
    assert.equal((await created('primary', 101, 'primary-fixture', { ...env, STAGING_MANAGED_SELLER_PENDING: '1',
        ENABLE_TELEGRAM_UPDATES: '1' })).status, 503);
    const sellerApp = new Request('https://edge.fixture.invalid/api/checkout-draft.php?channel=seller&view=brand');
    assert.equal((await worker.fetch(sellerApp, initial)).status, 404);
    assert.equal(calls.length, 0);

    const accepted = await created('primary', 101);
    assert.equal(accepted.status, 200);
    assert.equal(accepted.headers.get('X-YASB-Telegram-Ingress'), 'core');
    assert.equal(calls.length, 1);
    assert.equal(calls[0].kind, 'telegram-update');
    assert.equal(calls[0].channel, 'primary');
    assert.equal(JSON.parse(calls[0].data.update).message.managed_bot_created.bot.id, 202);

    const linked = (channel, owner, botId) => worker.fetch(new Request(`https://edge.fixture.invalid/webhook?channel=${channel}`, {
        method: 'POST', headers: { 'X-Telegram-Bot-Api-Secret-Token': 'primary-fixture' },
        body: JSON.stringify({ update_id: 2, managed_bot: { user: { id: owner, is_bot: false }, bot: { id: botId, is_bot: true } } }),
    }), initial);
    assert.equal((await linked('seller', 101, 203)).status, 404);
    assert.equal((await linked('primary', 303, 203)).headers.get('X-YASB-Telegram-Ingress'), null);
    assert.equal(calls.length, 1);
    const forwardedLink = await linked('primary', 101, 203);
    assert.equal(forwardedLink.headers.get('X-YASB-Telegram-Ingress'), 'core');
    assert.equal(calls.length, 2);
    assert.equal(JSON.parse(calls[1].data.update).managed_bot.bot.id, 203);
});

test('the staging worker gates both channels and forwards only to the authenticated core', async t => {
    const forwarded = [];
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        forwarded.push([url.href, options]);
        return Response.json({ status: true });
    });
    const checkout = (channel, id) => new Request(`https://edge.fixture.invalid/api/checkout-draft.php?channel=${channel}&view=brand`, {
        headers: { 'X-Telegram-Init-Data': new URLSearchParams({ user: JSON.stringify({ id }) }).toString() },
    });
    const start = (channel, id) => new Request(`https://edge.fixture.invalid/webhook?channel=${channel}`, {
        method: 'POST', headers: { 'X-Telegram-Bot-Api-Secret-Token': `${channel}-fixture` },
        body: JSON.stringify({ update_id: 1, message: { chat: { type: 'private', id }, from: { id }, text: '/start' } }),
    });
    for (const channel of ['primary', 'seller']) {
        let count = forwarded.length;
        assert.equal((await worker.fetch(start(channel, 303), env)).status, 200);
        assert.equal((await worker.fetch(checkout(channel, 303), env)).status, 403);
        assert.equal(forwarded.length, count);
        assert.equal((await worker.fetch(start(channel, 101), env)).status, 200);
        assert.equal((await worker.fetch(checkout(channel, 101), env)).status, 200);
        assert.deepEqual(forwarded.slice(count).map(([url, request]) => [url, request.method,
            request.headers.Authorization, request.redirect]), [
            [env.CORE_GATEWAY_URL, 'POST', 'Basic ' + btoa(`${env.GATEWAY_PEER}:${env.CORE_GATEWAY_PASSWORD}`), 'manual'],
            [env.CORE_GATEWAY_URL, 'POST', 'Basic ' + btoa(`${env.GATEWAY_PEER}:${env.CORE_GATEWAY_PASSWORD}`), 'manual'],
        ]);
    }
});

test('the staging Worker forwards only approved primary Mini App operations', async t => {
    const calls = [];
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        const packet = await open({ name: env.GATEWAY_PEER, key: env.GATEWAY_KEY }, 'core', JSON.parse(options.body));
        calls.push({ address: url.href, packet, headers: options.headers });
        return Response.json({ status: true, obj: ['existing checkout response'] }, {
            headers: { 'Set-Cookie': 'upstream=discard' },
        });
    });
    const token = 'a'.repeat(64);
    const buy = '/api/miniapp.php?actions=purchase';
    const request = (path, body, bearer = token) => new Request('https://edge.fixture.invalid' + path, {
        method: body === undefined ? 'GET' : 'POST',
        headers: { Authorization: 'Bearer ' + bearer, 'Content-Type': 'application/json', Cookie: 'stage=private' },
        body: JSON.stringify(body),
    });
    const operation_id = 'checkout_fixture_123';
    const purchase = { actions: 'purchase', operation_id, custom_service: { traffic_gb: 10, time_days: 30 } };
    const renew = { actions: 'service_renew_confirm', operation_id, username: 'fixture', order_id: '1234' };
    assert.equal((await worker.fetch(request(buy, purchase, 'invalid'), env)).status, 401);
    assert.equal((await worker.fetch(request(buy, { ...purchase, operation_id: '' }), env)).status, 400);
    assert.equal((await worker.fetch(request(buy, renew), env)).status, 400);
    assert.equal((await worker.fetch(request(buy + '&actions=purchase', purchase), env)).status, 400);
    assert.equal((await worker.fetch(request('/api/miniapp.php?actions=payment_init', purchase), env)).status, 404);
    assert.equal((await normalWorker.fetch(request(buy, purchase), env)).status, 404);
    assert.equal(calls.length, 0);

    const statusPath = '/api/miniapp.php?actions=agent_status';
    const applyPath = '/api/miniapp.php?actions=agent_apply';
    const application = { actions: 'agent_apply', description: 'fixture', terms: 'b'.repeat(64), fee: '50000' };
    assert.equal((await worker.fetch(request(applyPath), env)).status, 404);
    assert.equal((await worker.fetch(request(statusPath, application), env)).status, 404);
    assert.equal((await normalWorker.fetch(request(applyPath, application), env)).status, 404);
    assert.equal(calls.length, 0);
    assert.equal((await worker.fetch(request(statusPath), env)).status, 200);
    assert.equal((await worker.fetch(request(applyPath, application), env)).status, 200);
    assert.deepEqual(calls.splice(0).map(({ packet }) => packet.data), [
        { method: 'GET', payload: { actions: 'agent_status' }, token },
        { method: 'POST', payload: application, token },
    ]);

    const setupPath = '/api/miniapp.php?actions=agent_services';
    const setup = { actions: 'agent_services', operation: 'activate', title: 'فروشگاه آزمایشی',
        logo: '_'.repeat(1536), proof: 'a'.repeat(64) };
    assert.equal((await normalWorker.fetch(request(setupPath, setup), env)).status, 404);
    assert.equal((await worker.fetch(request(setupPath, setup), env)).status, 200);
    assert.deepEqual(calls.splice(0).map(({ packet }) => packet.data), [{ method: 'POST', payload: setup, token }]);

    const result = await worker.fetch(request(buy, purchase), env);
    assert.equal(result.status, 200);
    assert.equal(result.headers.get('cache-control'), 'no-store');
    assert.equal(result.headers.get('set-cookie'), null);
    assert.deepEqual(await result.json(), { status: true, obj: ['existing checkout response'] });
    assert.equal((await worker.fetch(request('/api/miniapp.php?actions=service_renew_confirm', renew), env)).status, 200);
    assert.deepEqual(calls.map(({ address, packet, headers }) => [
        address, packet.kind, packet.channel, packet.data, Object.keys(headers).sort(),
    ]), [purchase, renew].map(payload => [
        env.CORE_GATEWAY_URL, 'primary-miniapp', 'primary', { method: 'POST', payload, token }, ['Authorization', 'Content-Type'],
    ]));
});

test('primary agent alerts carry fixed copy and an uncertain send is held for review', async t => {
    const peer = { name: env.GATEWAY_PEER, key: env.GATEWAY_KEY };
    const settings = { ...env, GATEWAY_CHANNELS: JSON.stringify({ primary: { botToken: '101:fixture' }, seller: {} }) };
    const id = 'agent:' + 'b'.repeat(32);
    const claim = 'a'.repeat(32);
    const sent = [], acknowledgements = [];
    let recipient = 101;
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        if (typeof url === 'string') {
            assert.equal(url, 'https://api.telegram.org/bot101:fixture/sendMessage');
            sent.push(JSON.parse(options.body));
            if (sent.length === 2) throw new Error('uncertain response');
            return Response.json({ ok: true });
        }
        const packet = await open(peer, 'core', JSON.parse(options.body));
        assert.equal(packet.channel, 'primary');
        if (packet.kind === 'notice-claim') {
            assert.deepEqual(packet.data, { id });
            return Response.json({ obj: { chatId: recipient, kind: 'agent', claim } });
        }
        assert.equal(packet.kind, 'notice-ack');
        acknowledgements.push(packet.data);
        return Response.json({ status: true });
    });
    const notify = async channel => worker.fetch(new Request('https://edge.fixture.invalid/notify', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(await seal(peer, 'edge', 'notice', channel, { id })),
    }), settings);
    assert.equal((await notify('seller')).status, 404);
    assert.equal((await notify('primary')).status, 200);
    assert.equal((await notify('primary')).status, 200);
    recipient = 202;
    assert.equal((await notify('primary')).status, 200);
    assert.deepEqual(acknowledgements, ['sent', 'review', 'review'].map(outcome => ({ id, claim, outcome })));
    assert.equal(sent.length, 2);
    assert.deepEqual(sent[0], { chat_id: 101, text: 'درخواست نمایندگی جدید دارید. در پنل اصلی، بخش «درخواست‌های نمایندگی» را بررسی کنید.' });
});

test('only staging seller support forwards a single username from an approved tester', async t => {
    const calls = [];
    t.mock.method(globalThis, 'fetch', async (_, options) => {
        calls.push(await open({ name: env.GATEWAY_PEER, key: env.GATEWAY_KEY }, 'core', JSON.parse(options.body)));
        return Response.json({ status: true });
    });
    const path = 'seller&support=direct';
    const proof = id => new URLSearchParams({ user: JSON.stringify({ id }) }).toString();
    const update = (query = path, body = { username: '@ShopHelp' }, id = 101) =>
        new Request('https://edge.fixture.invalid/api/checkout-draft.php?channel=' + query, {
            method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Telegram-Init-Data': proof(id) },
            body: JSON.stringify(body),
        });
    for (const query of ['primary&support=direct', path + '&support=direct', path + '&card=inbox',
        'seller&card=approve', 'seller&card=other', 'seller&support=other']) {
        assert.equal((await worker.fetch(update(query), env)).status, 400);
    }
    for (const body of [{}, { username: 1 }, { username: 'name', owner: 'other' }, { username: 'x'.repeat(2048) }]) {
        assert.equal((await worker.fetch(update(path, body), env)).status, 400);
    }
    assert.equal((await worker.fetch(update(path, undefined, 303), env)).status, 403);
    assert.equal((await normalWorker.fetch(update(), env)).status, 400);
    assert.equal(calls.length, 0);
    for (const username of ['@ShopHelp', '']) {
        const response = await worker.fetch(update(path, { username }), env);
        assert.equal(response.status, 200);
        assert.equal(response.headers.get('cache-control'), 'no-store');
        const packet = calls.pop();
        assert.equal(packet.channel, 'seller');
        assert.equal(packet.kind, 'checkout');
        assert.deepEqual(packet.data, { method: 'POST', selector: { support: 'direct' }, proof: proof(101), body: { username } });
    }
});

test('seller receipts use a separate size limit, fixed fields and staging tester policy', async t => {
    const packets = [];
    t.mock.method(globalThis, 'fetch', async (_, options) => {
        packets.push(await open({ name: env.GATEWAY_PEER, key: env.GATEWAY_KEY }, 'core', JSON.parse(options.body)));
        return Response.json({ status: true });
    });
    const send = (action, data, channel = 'seller', id = 101) => new Request(
        `https://edge.fixture.invalid/api/checkout-draft.php?channel=${channel}&card=${action}`, {
            method: 'POST', headers: { 'Content-Type': 'application/json',
                'X-Telegram-Init-Data': new URLSearchParams({ user: JSON.stringify({ id }) }).toString() },
            body: JSON.stringify(data),
        });
    const upload = { invoice: 'a'.repeat(32), photo: 'A'.repeat(1398104) };
    assert.equal((await normalWorker.fetch(send('upload', upload), env)).status, 400);
    assert.equal((await worker.fetch(send('inbox', {}, 'primary'), env)).status, 400);
    assert.equal((await worker.fetch(send('inbox', {}, 'seller', 303), env)).status, 403);
    for (const [action, data] of [['register', { card: '0' }], ['register', { card: '0', holder: 'test', owner: 'other' }], ['inbox', { owner: 'other' }],
        ['photo', { receipt: 'a'.repeat(4096) }], ['approve', {}], ['upload', { ...upload, photo: 'x'.repeat(1450001) }],
        ['upload&card=inbox', upload], ['refund', {}]]) {
        assert.equal((await worker.fetch(send(action, data), env)).status, 400);
    }
    assert.equal(packets.length, 0);
    assert.equal((await worker.fetch(send('upload', upload), env)).status, 200);
    assert.equal((await worker.fetch(send('inbox', {}), env)).status, 200);
    assert.deepEqual(packets.map(p => p.kind), ['seller-receipt', 'checkout']);
    assert.equal(packets[0].data.body.photo.length, upload.photo.length);
});

test('seller chat only downloads eligible private replies and bounds the actual stream', async t => {
    const original = globalThis.fetch;
    t.after(() => { globalThis.fetch = original; });
    const config = { ...env, ENABLE_TELEGRAM_UPDATES: '1', GATEWAY_CHANNELS: JSON.stringify({
        primary: {}, seller: { botToken: '124:test', webhookSecret: 'seller-fixture' },
    }) };
    const chat = { type: 'private', id: 101 };
    const reply = { chat, from: { id: 124, is_bot: true }, text: 'فاکتور ' + 'b'.repeat(32) + '\nprivate' };
    const post = (patch, settings = config) => worker.fetch(new Request('https://edge.invalid/webhook?channel=seller', {
        method: 'POST', headers: { 'X-Telegram-Bot-Api-Secret-Token': 'seller-fixture' },
        body: JSON.stringify({ update_id: 44, message: { from: { id: 101, is_bot: false }, chat,
            photo: [{ width: 100, height: 100, file_id: 'photo' }], reply_to_message: reply, caption: 'private', ...patch } }),
    }), settings);
    const calls = [];
    let path = 'photos/file.jpg';
    globalThis.fetch = async (url, options) => {
        if (url.href === env.CORE_GATEWAY_URL) {
            const packet = JSON.parse(JSON.parse(options.body).packet);
            calls.push(packet.kind);
            assert.deepEqual(packet.data, { chatId: 101, updateId: 44, botId: '124', invoice: 'b'.repeat(32) });
            return Response.json({ obj: { ready: true } });
        }
        calls.push(url.split('/').pop());
        if (url.endsWith('/sendMessage')) return Response.json({ ok: true });
        assert.equal(options.redirect, 'error');
        if (url.endsWith('/getFile')) return Response.json({ ok: true, result: { file_path: path } });
        return new Response(new Uint8Array(1048577));
    };
    await post({ reply_to_message: { ...reply, from: { id: 125, is_bot: true } } });
    await post({ media_group_id: 'album' });
    await post({ text: '/start' });
    await post({}, { ...config, ENABLE_TELEGRAM_UPDATES: '0' });
    assert.deepEqual(calls, []);
    assert.equal((await post({})).status, 200);
    assert.deepEqual(calls.splice(0), ['receipt-check', 'getFile', 'file.jpg', 'sendMessage']);
    path = 'photos/../file.jpg';
    assert.equal((await post({})).status, 200);
    assert.deepEqual(calls, ['receipt-check', 'getFile', 'sendMessage']);
});
