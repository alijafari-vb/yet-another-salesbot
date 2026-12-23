import assert from 'node:assert/strict';
import { createEdge } from '../../gateway/edge.mjs';
import { open, seal } from '../../gateway/protocol.mjs';

// The PHP parity fixture exercises the database transitions independently.
const peer = { name: 'fixture', key: '37'.repeat(32) };
const id = 'a'.repeat(32);
const claim = 'b'.repeat(32);
for (const outcome of ['sent', 'review']) {
    let connected = false;
    let state = 'pending';
    const sends = [];
    const edge = createEdge({
        peer,
        channels: { seller: {}, primary: {} },
        callCore: async envelope => {
            const packet = await open(peer, 'core', envelope);
            assert.equal(packet.channel, 'seller');
            assert.equal(packet.data.id, id);
            if (packet.kind === 'notice-claim') {
                if (!connected) return new Response(null, { status: 404 });
                if (state !== 'pending') return new Response(null, { status: 409 });
                state = 'sending';
                return Response.json({ obj: { claim, chatId: 420001, kind: 'purchase' } });
            }
            assert.equal(packet.kind, 'notice-ack');
            assert.equal(state, 'sending');
            assert.deepEqual(packet.data, { id, claim, outcome });
            state = outcome;
            return Response.json({ status: true });
        },
        sendBot: async (channel, chat, text, kind) => {
            sends.push([channel, chat, kind]);
            connected = false;
            if (outcome === 'review') throw new Error('Uncertain send result');
            return true;
        },
    });
    const dispatch = async () => edge(new Request('https://fixture.invalid/notify', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(await seal(peer, 'edge', 'notice', 'seller', { id })),
    }));
    assert.equal((await dispatch()).status, 404);
    assert.deepEqual(sends, []);
    connected = true;
    const result = await dispatch();
    assert.equal(result.status, 200);
    assert.equal((await result.json()).obj.outcome, outcome);
    assert.equal(state, outcome);
    connected = true;
    assert.equal((await dispatch()).status, 409);
    assert.deepEqual(sends, [['seller', 420001, 'purchase']]);
}
console.log('Worker pause, reconnect, single send, late acknowledgement and uncertain outcome passed.');
