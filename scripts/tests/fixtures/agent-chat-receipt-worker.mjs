import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import worker from '../../../gateway/worker.staging.mjs';

const input = JSON.parse(readFileSync(0, 'utf8'));
const { port, peer, key, channels, testers, update, photoBase64, filePath } = input;
assert(Number.isInteger(port) && port > 0 && port < 65536);
assert(/^[0-9a-f]{64}$/.test(key));
assert(Array.isArray(testers) && testers.length > 0);
const bytes = Buffer.from(photoBase64, 'base64');
assert(bytes.length > 0);

const env = {
    GATEWAY_CHANNELS: JSON.stringify(channels),
    GATEWAY_PEER: peer,
    GATEWAY_KEY: key,
    CORE_GATEWAY_PASSWORD: 'b'.repeat(64),
    CORE_GATEWAY_URL: 'https://core.fixture.invalid/api/checkout-gateway.php',
    STAGING_TESTER_IDS: JSON.stringify(testers),
    ENABLE_TELEGRAM_UPDATES: '1',
};
const origin = 'http://127.0.0.1:' + port;
const realFetch = globalThis.fetch;
const calls = [];
const sends = [];
const token = channels.seller.botToken;

globalThis.fetch = async (url, options = {}) => {
    const href = typeof url === 'string' ? url : url instanceof URL ? url.href : url.url;
    if (href === env.CORE_GATEWAY_URL) {
        const envelope = JSON.parse(options.body);
        const packet = JSON.parse(envelope.packet);
        const response = await realFetch(origin + '/api/checkout-gateway.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: options.body, redirect: 'error', signal: options.signal,
        });
        calls.push('core:' + packet.kind + ':' + response.status);
        return response;
    }
    if (href.startsWith('https://api.telegram.org/')) {
        const path = new URL(href).pathname;
        if (path === `/bot${token}/getFile`) {
            const request = JSON.parse(options.body);
            assert.equal(request.file_id, 'AgACAgQAAxkBAAIBY2Zk_receipt_large');
            calls.push('getFile');
            return Response.json({ ok: true, result: { file_path: filePath, file_size: bytes.length } });
        }
        if (path === `/file/bot${token}/${filePath}`) {
            calls.push('file');
            return new Response(bytes, { status: 200, headers: { 'Content-Type': 'image/png' } });
        }
        if (path === `/bot${token}/sendMessage`) {
            calls.push('sendMessage');
            sends.push(JSON.parse(options.body));
            return Response.json({ ok: true, result: { message_id: 999 } });
        }
    }
    throw new Error('Unexpected fetch ' + href);
};

const response = await worker.fetch(new Request('https://edge.fixture.invalid/webhook?channel=seller', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Telegram-Bot-Api-Secret-Token': channels.seller.webhookSecret },
    body: JSON.stringify(update),
}), env);
const raw = await response.text();
let body = null;
try { body = JSON.parse(raw); } catch { body = { raw: raw.slice(0, 200) }; }
console.log(JSON.stringify({ status: response.status, body, calls, sends }));
