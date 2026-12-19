import assert from 'node:assert/strict';
import { createEdge } from '../../gateway/edge.mjs';
import { open, seal } from '../../gateway/protocol.mjs';

const key = '24'.repeat(32);
const peer = { name: 'fixture', key };
const purchase = { method: 'POST', selector: {}, proof: 'fixture', body: { offer: 'standard', requestReference: 'test' } };

const sealed = await seal(peer, 'core', 'checkout', 'alpha', purchase);
assert.deepEqual((await open(peer, 'core', sealed)).data, purchase);
await assert.rejects(open(peer, 'edge', sealed), /signature/);
await assert.rejects(open(peer, 'core', { ...sealed, packet: sealed.packet.replace('standard', 'other') }), /signature/);

const exchanges = [];
const edge = createEdge({
    peer,
    channels: { alpha: { webhookSecret: 'fixture-secret' } },
    callCore: async envelope => {
        exchanges.push(await open(peer, 'core', envelope));
        return Response.json({ status: true, obj: { draftId: '4' } });
    },
    sendBot: async () => { throw new Error('Checkout should never call Bot API'); },
});
const response = await edge(new Request('https://fixture.invalid/api/checkout-draft.php?channel=alpha', {
    method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Telegram-Init-Data': 'fixture' },
    body: JSON.stringify(purchase.body),
}));
assert.equal(response.status, 200);
assert.deepEqual(exchanges[0].data, purchase);
const rejected = await edge(new Request('https://fixture.invalid/api/checkout-draft.php?channel=alpha&event=payment', {
    method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Telegram-Init-Data': 'fixture' },
    body: '{}',
}));
assert.equal(rejected.status, 400);
assert.equal(exchanges.length, 1);
console.log('Gateway envelope, fixed checkout routes, and independent checkout passed.');
