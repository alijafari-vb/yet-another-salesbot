import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import worker from '../../../gateway/worker.staging.mjs';

const { channels, port, key, pendingUpdate, wrongOwner, owner, callback, proof } = JSON.parse(readFileSync(0, 'utf8'));
assert(Number.isInteger(port) && port > 0 && port < 65536);
const env = {
    GATEWAY_CHANNELS: JSON.stringify(channels), GATEWAY_PEER: 'stage-peer', GATEWAY_KEY: key,
    CORE_GATEWAY_PASSWORD: 'b'.repeat(64), CORE_GATEWAY_URL: 'https://core.fixture.invalid/api/checkout-gateway.php',
    STAGING_TESTER_IDS: '[420001,420002]', ENABLE_TELEGRAM_UPDATES: '1',
    STAGING_MANAGED_SELLER_PENDING: pendingUpdate ? '1' : '0',
};
const fetchCore = globalThis.fetch;
globalThis.fetch = (url, options) => {
    assert.equal(url.href, env.CORE_GATEWAY_URL);
    assert.equal(options.redirect, 'manual');
    return fetchCore('http://127.0.0.1:' + port + url.pathname, {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: options.body,
        redirect: 'error', signal: options.signal,
    });
};

const update = (event, channel, secret = channels[channel].webhookSecret) =>
    worker.fetch(new Request('https://edge.fixture.invalid/webhook?channel=' + channel, {
        method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Telegram-Bot-Api-Secret-Token': secret },
        body: JSON.stringify(event),
    }), env);
const brand = () => worker.fetch(new Request('https://edge.fixture.invalid/api/checkout-draft.php?channel=seller&view=brand', {
    headers: { 'X-Telegram-Init-Data': proof },
}), env);

if (pendingUpdate) {
    assert.equal((await update(pendingUpdate, 'seller', channels.primary.webhookSecret)).status, 404);
    assert.equal((await update(pendingUpdate, 'primary')).headers.get('X-YASB-Telegram-Ingress'), 'core');
} else {
    assert.equal((await update(owner, 'seller', channels.primary.webhookSecret)).status, 401);
    assert.equal((await update(wrongOwner, 'seller')).headers.get('X-YASB-Telegram-Ingress'), 'core');
    assert.equal((await brand()).status, 404);
    assert.equal((await update(owner, 'seller')).headers.get('X-YASB-Telegram-Ingress'), 'core');
    const result = await brand();
    assert.equal(result.status, 200);
    assert.equal(result.headers.get('Cache-Control'), 'no-store');
    assert.equal((await result.json()).obj.name, 'فروشگاه آزمایشی');
    assert.equal((await update(callback, 'seller')).headers.get('X-YASB-Telegram-Ingress'), 'core');
    console.log('Prepared Worker passed webhook, owner confirmation, callback and authenticated Mini App readback.');
}
