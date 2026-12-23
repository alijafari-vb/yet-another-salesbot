import assert from 'node:assert/strict';
import { botSender } from '../../../../gateway/edge.mjs';
import { stagingRecipientPolicy, stagingTesterPolicy } from '../../../../gateway/staging-recipient-policy.mjs';

const original = globalThis.fetch;
const messages = [];
try {
    globalThis.fetch = async (url, init) => {
        assert.equal(new URL(url).pathname.endsWith('/sendMessage'), true);
        messages.push(JSON.parse(init.body));
        return Response.json({ ok: true });
    };
    const send = stagingRecipientPolicy(stagingTesterPolicy('[420001]'), botSender({
        seller: { botToken: '124:fixture', storeUrl: 'https://fixture.invalid/app/seller.php?channel=seller' },
    }));
    assert.equal(await send('seller', 420002, 'receipt', 'receipt'), false);
    assert.equal(await send('seller', 420001, 'receipt', 'receipt'), true);
    assert.deepEqual(messages, [{ chat_id: 420001, text: 'receipt',
        reply_markup: { inline_keyboard: [[{ text: 'بررسی رسیدها', web_app: {
            url: 'https://fixture.invalid/app/seller.php?channel=seller&section=transfer',
        } }]] } }]);
    console.log('One allowed receipt notice, correct review link, no external traffic.');
} finally {
    globalThis.fetch = original;
}
