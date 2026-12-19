import { test } from 'node:test';
import assert from 'node:assert/strict';
import { stagingRecipientPolicy, stagingTesterPolicy } from './staging-recipient-policy.mjs';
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
