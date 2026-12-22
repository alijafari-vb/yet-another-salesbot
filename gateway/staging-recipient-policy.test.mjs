import { test } from 'node:test';
import assert from 'node:assert/strict';
import { stagingRecipientPolicy } from './staging-recipient-policy.mjs';
import worker from './worker.staging.mjs';

test('recipient scope is mandatory and valid', () => {
    for (const raw of [undefined, '', '[]', '{}', '[0]', '[-1]', '["1"]', '[1,1]']) {
        assert.throws(() => stagingRecipientPolicy(raw, () => true));
    }
});

test('only fixed roles and synthetic approved recipients reach sender', async () => {
    const sent = [];
    const send = stagingRecipientPolicy('[101,202]', (...args) => { sent.push(args); return true; });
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

test('staging entry requires the recipient policy even with other fixture configuration present', async () => {
    const env = {
        GATEWAY_CHANNELS: JSON.stringify({ primary: {}, seller: {} }),
        CORE_GATEWAY_URL: 'https://fixture.invalid/api/checkout-gateway.php',
    };
    const request = new Request('https://fixture.invalid/');
    const denied = await worker.fetch(request, env);
    assert.equal(denied.status, 503);
    const allowed = await worker.fetch(request, { ...env, STAGING_TESTER_IDS: '[101]' });
    assert.equal(allowed.status, 404);
});
