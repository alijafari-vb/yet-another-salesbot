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

const testerId = 420001;
const sender = { id: testerId, is_bot: false };
const chat = { id: testerId, type: 'private' };
const callback = { update_id: 7, callback_query: { id: '32', data: 'seller:help', from: sender, message: { chat } } };
const message = { update_id: 7, message: { from: sender, chat, text: '/shop' } };
let upstream = 200;
const telegramEdge = createEdge({
    peer,
    channels: { primary: { webhookSecret: 'primary-fixture' }, seller: { webhookSecret: 'seller-fixture' } },
    enableTelegramUpdates: true,
    allowTester: (_, id) => id === testerId,
    callCore: async envelope => {
        exchanges.push(await open(peer, 'core', envelope));
        return new Response('private core response', { status: upstream });
    },
});
const hook = (channel, secret, update) => telegramEdge(new Request('https://fixture.invalid/webhook?channel=' + channel, {
    method: 'POST', headers: { 'X-Telegram-Bot-Api-Secret-Token': secret },
    body: JSON.stringify(update),
}));
assert.equal((await hook('primary', 'seller-fixture', message)).status, 401);
assert.equal((await hook('primary', 'primary-fixture', { ...message, update_id: '7' })).status, 400);
assert.equal((await hook('primary', 'primary-fixture', {
    ...message, message: { ...message.message, from: { ...sender, id: testerId + 1 }, chat: { ...chat, id: testerId + 1 } },
})).status, 200);
assert.equal((await hook('primary', 'primary-fixture', { ...message, callback_query: callback.callback_query })).status, 200);
assert.equal(exchanges.length, 1);
// Acknowledgement does not imply delivery of unsupported Telegram media.
for (const channel of ['primary', 'seller']) {
    for (const media of [{ photo: [{ file_id: 'fixture' }] }, { contact: { user_id: testerId } }]) {
        for (const text of [undefined, '/start']) {
            const response = await hook(channel, channel + '-fixture', {
                update_id: 33, message: { from: sender, chat, text, ...media },
            });
            assert.equal(response.status, 200);
            assert.equal(exchanges.length, 1);
        }
    }
}
const ticketReply = { update_id: 31, message: { from: sender, chat, text: 'پاسخ آزمایشی',
    reply_to_message: { from: { id: 101, is_bot: true }, chat, message_id: 29, text: 'درخواست پاسخ' } } };
const olderMessage = { update_id: 32, callback_query: { ...callback.callback_query,
    data: 'ys:t:view:' + 'b'.repeat(32) + ':' + '1'.repeat(19) } };
for (const [channel, update] of [['primary', message], ['seller', callback],
    ['primary', ticketReply], ['seller', ticketReply], ['primary', olderMessage], ['seller', olderMessage]]) {
    const delivered = await hook(channel, channel + '-fixture', update);
    assert.equal(delivered.status, 200);
    assert.equal(delivered.headers.get('X-YASB-Telegram-Ingress'), 'core');
    assert.deepEqual(await delivered.json(), { status: true, obj: {} });
    const last = exchanges.at(-1);
    assert.equal(last.kind, 'telegram-update');
    assert.equal(last.channel, channel);
    assert.deepEqual(JSON.parse(last.data.update), update);
}
const created = { update_id: 8, message: { from: sender, chat, managed_bot_created: { bot: { id: 802, is_bot: true } } } };
const beforeCreation = exchanges.length;
for (const unsafe of [{ ...created.message, forward_origin: {} }, { ...created.message, text: '/start' },
    { ...created.message, managed_bot_created: { bot: sender } }]) {
    await hook('primary', 'primary-fixture', { ...created, message: unsafe });
}
await hook('seller', 'seller-fixture', created);
assert.equal(exchanges.length, beforeCreation);
await hook('primary', 'primary-fixture', created);
assert.equal(exchanges.length, beforeCreation + 1);
assert.deepEqual(JSON.parse(exchanges.at(-1).data.update), created);
const managed = { update_id: 9, managed_bot: { user: { ...sender, first_name: 'Owner' }, bot: { id: 803, is_bot: true } } };
const beforeManaged = exchanges.length;
for (const unsafe of [
    { ...managed, managed_bot: { ...managed.managed_bot, user: { ...sender, is_bot: true } } },
    { ...managed, managed_bot: { ...managed.managed_bot, bot: { id: 803, is_bot: false } } },
    { ...managed, managed_bot: { ...managed.managed_bot, bot: { id: '803', is_bot: true } } },
    { ...managed, managed_bot: { user: sender } },
    { ...managed, managed_bot: 'fixture' },
    { ...managed, message: message.message },
    { ...managed, managed_bot: { user: { ...sender, id: testerId + 1 }, bot: { id: 803, is_bot: true } } },
]) {
    await hook('primary', 'primary-fixture', unsafe);
}
await hook('seller', 'seller-fixture', managed);
assert.equal(exchanges.length, beforeManaged);
await hook('primary', 'primary-fixture', managed);
assert.equal(exchanges.length, beforeManaged + 1);
assert.deepEqual(JSON.parse(exchanges.at(-1).data.update), managed);
upstream = 503;
assert.equal((await hook('seller', 'seller-fixture', callback)).status, 503);
upstream = 302;
assert.equal((await hook('seller', 'seller-fixture', callback)).status, 503);
assert.equal((await hook('primary', 'primary-fixture', {
    ...message, message: { ...message.message, text: 'ا'.repeat(32768) },
})).status, 400);
console.log('Gateway envelope, fixed checkout routes, Telegram message/callback, channel isolation, and retry passed.');

await import('./gateway-reconnect.mjs');
