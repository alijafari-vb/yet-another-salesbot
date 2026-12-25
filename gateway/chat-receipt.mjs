import { readJson } from './protocol.mjs';

const limit = 1048576;
const positive = n => Number.isSafeInteger(n) && n > 0;
const fields = new Set(['message_id', 'date', 'from', 'chat', 'photo', 'reply_to_message', 'caption',
    'caption_entities', 'has_protected_content']);

async function download(token, fileId) {
    const api = 'https://api.telegram.org/';
    const options = { redirect: 'error', signal: AbortSignal.timeout(8000) };
    const meta = await fetch(api + 'bot' + token + '/getFile', {
        ...options, method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ file_id: fileId }),
    });
    if (!meta.ok) {
        await meta.body?.cancel();
        if (meta.status === 400) return null;
        throw new Error('Telegram unavailable');
    }
    const { ok, result } = await readJson(meta, 4096);
    if (ok !== true || !/^photos\/[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)$/i.test(result?.file_path)
        || result.file_size > limit) return null;
    const file = await fetch(api + 'file/bot' + token + '/' + result.file_path, options);
    if (file.status !== 200 || !file.body) {
        await file.body?.cancel();
        throw new Error('Photo unavailable');
    }
    const reader = file.body.getReader();
    let binary = '';
    while (true) {
        const { done, value } = await reader.read();
        if (done) return binary ? btoa(binary) : null;
        if (binary.length + value.length > limit) {
            await reader.cancel();
            return null;
        }
        for (let i = 0; i < value.length; i += 8192) binary += String.fromCharCode(...value.subarray(i, i + 8192));
    }
}

async function submit(call, kind, data, channel) {
    const response = await call(kind, channel, data);
    if (response.status === 200) return (await readJson(response, 4096)).obj;
    await response.body?.cancel();
    if (response.status >= 500 || response.status === 429) throw new Error('Core unavailable');
    return null;
}

export async function chatReceipt(update, token, allowTester, call, sendBot, channel = 'seller') {
    const { message: m, update_id: updateId } = update;
    const chatId = m.chat?.id;
    const reply = m.reply_to_message;
    const botId = /^([1-9][0-9]*):[A-Za-z0-9_-]+$/.exec(token)?.[1];
    const invoice = /^فاکتور ([a-f0-9]{32})\n/.exec(reply?.text)?.[1];
    if (Object.keys(update).length !== 2 || Object.keys(m).some(key => !fields.has(key))
        || m.chat?.type !== 'private' || !positive(chatId) || m.from?.id !== chatId || m.from.is_bot !== false
        || !allowTester?.(channel, chatId) || !invoice || !botId || reply.chat?.id !== chatId
        || reply.chat.type !== 'private' || reply.from?.is_bot !== true || String(reply.from.id) !== botId
        || reply.forward_origin || reply.via_bot || !Array.isArray(m.photo) || !m.photo.length || m.photo.length > 10) return 200;
    const data = { botId, chatId, updateId, invoice };
    if ((await submit(call, 'receipt-check', data, channel))?.ready !== true) return 200;

    const best = m.photo.filter(p => positive(p?.width) && positive(p.height) && p.width * p.height <= 12000000
        && (p.file_size === undefined || (positive(p.file_size) && p.file_size <= limit))
        && typeof p.file_id === 'string' && /^[A-Za-z0-9_-]{1,512}$/.test(p.file_id))
        .sort((a, b) => b.width * b.height - a.width * a.height)[0];
    const photo = best && await download(token, best.file_id);
    const result = photo && await submit(call, 'chat-receipt', { ...data, photo }, channel);
    if (result?.stored === false) return 200;
    const text = result?.stored === true
        ? 'رسید ثبت شد و در انتظار بررسی نماینده است. دوباره واریز نکنید.'
        : 'ثبت عکس انجام نشد. وضعیت فاکتور را در مینی‌اپ بررسی کنید و دوباره واریز نکنید.';
    // A failed acknowledgement must never replay a committed receipt.
    try { await sendBot(channel, chatId, text, 'chat-receipt'); } catch {}
    return 200;
}
