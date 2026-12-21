import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import worker from '../../../gateway/worker.staging.mjs';

const { port, key, limitedKey, owner, customer, wrongBot } = JSON.parse(readFileSync(0, 'utf8'));
assert(Number.isInteger(port) && port > 0 && port < 65536);
const env = {
    GATEWAY_CHANNELS: JSON.stringify({ primary: {}, seller: {} }),
    GATEWAY_PEER: 'stage-peer', GATEWAY_KEY: key, CORE_GATEWAY_PASSWORD: 'b'.repeat(64),
    CORE_GATEWAY_URL: 'https://core.fixture.invalid/api/checkout-gateway.php',
    STAGING_TESTER_IDS: '[420001,420002]',
};
const limited = { ...env, GATEWAY_PEER: 'limited-peer', GATEWAY_KEY: limitedKey };

// Only replace the transport. The actual staging handler signs the request and PHP validates it.
const transport = globalThis.fetch;
globalThis.fetch = (url, options) => {
    assert.equal(url.href, env.CORE_GATEWAY_URL);
    assert.equal(options.redirect, 'manual');
    return transport('http://127.0.0.1:' + port + url.pathname, {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: options.body,
        redirect: 'error', signal: options.signal,
    });
};
async function call(proof, username, expected, config = env) {
    const read = username === undefined;
    const url = 'https://edge.fixture.invalid/api/checkout-draft.php?channel=seller&' + (read ? 'view=brand' : 'support=direct');
    const result = await worker.fetch(new Request(url, {
        method: read ? 'GET' : 'POST',
        headers: { 'X-Telegram-Init-Data': proof, 'Content-Type': 'application/json' },
        body: read ? undefined : JSON.stringify({ username }),
    }), config);
    assert.equal(result.status, expected);
    assert.equal(result.headers.get('cache-control'), 'no-store');
    return (await result.json()).obj;
}
const settings = await call(owner, undefined, 200);
assert.equal(settings.gatewaySupport, true);
assert.equal(settings.pendingReceipts, undefined);
assert.equal((await call(owner, undefined, 200, limited)).gatewaySupport, false);
const buyer = await call(customer, undefined, 200);
assert.equal(buyer.gatewaySupport, undefined);
assert.equal(buyer.handoff, false);
await call(owner, '@DisabledFixture', 404, limited);
await call(customer, '@CustomerFixture', 403);
await call(wrongBot, '@WrongFixture', 401);
await call(owner, '@bad', 409);
assert.equal((await call(customer, undefined, 200)).directSupport, '');
assert.equal((await call(owner, '@WorkerFixture', 200)).username, 'WorkerFixture');
assert.equal((await call(customer, undefined, 200)).directSupport, 'WorkerFixture');
await call(owner, '', 200);
assert.equal((await call(customer, undefined, 200)).directSupport, '');
