import { open, readJson, seal } from './protocol.mjs';

const reply = (status, obj = {}) => Response.json({ status: status === 200, obj }, {
    status, headers: { 'Cache-Control': 'no-store' },
});
const noticeCopy = Object.freeze({
    welcome: 'به فروشگاه اشتراک خوش آمدید.',
    purchase: 'اشتراک شما آماده شد. لینک را در سفارش‌های من ببینید.',
    renewal: 'تمدید اشتراک شما انجام شد.',
});

async function checkout(request, url) {
    const proof = request.headers.get('X-Telegram-Init-Data');
    if (!proof || proof.length > 8192) return null;
    const version = request.headers.get('X-YASB-Checkout-Version');
    if (version && version !== '1') return null;
    const fields = [...url.searchParams].filter(([key]) => key !== 'channel');
    const selector = Object.fromEntries(fields);
    if (Object.keys(selector).length !== fields.length) return null;
    if (request.method === 'POST' && fields.length === 0) {
        if (request.headers.get('Content-Type')?.split(';')[0] !== 'application/json') return null;
        return { method: 'POST', selector, proof, body: await readJson(request, 2048) };
    }
    if (request.method !== 'GET' || fields.length !== 1
        || !('invoiceId' in selector || ['brand', 'offers', 'loyalty'].includes(selector.view))) return null;
    return { method: 'GET', selector, proof };
}

function privateStart(update) {
    const { message, update_id: updateId } = update;
    const chat = message?.chat;
    if (chat?.type !== 'private' || !Number.isSafeInteger(chat.id) || chat.id <= 0
        || message.from?.id !== chat.id || !Number.isSafeInteger(updateId) || updateId <= 0
        || !/^\/start(?: [A-Za-z0-9_-]{1,64})?$/.test(message.text ?? '')) return null;
    return { chatId: chat.id, updateId };
}

function telegramUserId(proof) {
    const users = new URLSearchParams(proof).getAll('user');
    if (users.length !== 1) return null;
    try { return JSON.parse(users[0])?.id; } catch { return null; }
}

const primaryMiniAppActions = new Map([
    ['countries', 'GET'],
    ['categories', 'GET'],
    ['time_ranges', 'GET'],
    ['services', 'GET'],
    ['custom_price', 'GET'],
    ['service_renew_options', 'GET'],
    ['service_renew_preview', 'POST'],
    ['purchase', 'POST'],
    ['service_renew_confirm', 'POST'],
]);

async function primaryMiniApp(request, url, call) {
    const action = url.searchParams.get('actions');
    if (primaryMiniAppActions.get(action) !== request.method) return reply(404);
    const token = request.headers.get('Authorization')?.match(/^Bearer ([0-9a-f]{64})$/i)?.[1];
    if (!token || !/^[0-9a-f]{64}$/.test(token)) return reply(401);
    const query = Object.fromEntries(url.searchParams);
    if (url.search.length > 2048 || Object.keys(query).length !== url.searchParams.size) return reply(400);

    let payload = query;
    if (request.method === 'POST') {
        if (url.searchParams.size !== 1 || request.headers.get('Content-Type')?.split(';')[0] !== 'application/json') {
            return reply(400);
        }
        try { payload = await readJson(request, 4096); } catch { return reply(400); }
        if (payload.actions !== action) return reply(400);
        if (['purchase', 'service_renew_confirm'].includes(action) && (typeof payload.operation_id !== 'string'
            || !/^[A-Za-z0-9_-]{16,64}$/.test(payload.operation_id))) return reply(400);
    }

    try {
        return coreResponse(await call('primary-miniapp', 'primary', { method: request.method, payload, token }));
    } catch {
        return reply(503);
    }
}

function coreResponse(result) {
    if (result.status >= 300 && result.status < 400) return reply(502);
    const headers = { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store' };
    const version = result.headers.get('X-YASB-Checkout-Version');
    if (version === '1') headers['X-YASB-Checkout-Version'] = version;
    return new Response(result.body, { status: result.status, headers });
}

export function createEdge({ peer, channels, callCore, sendBot, allowTester, enablePrimaryMiniApp = false }) {
    const call = async (kind, channel, data) => callCore(await seal(peer, 'core', kind, channel, data), kind);

    async function notify(envelope) {
        let request;
        try {
            request = await open(peer, 'edge', envelope);
        } catch {
            return reply(401);
        }
        const { channel, data } = request;
        if (request.kind !== 'notice' || !Object.hasOwn(channels, channel) || typeof data?.id !== 'string') return reply(400);
        const claim = await call('notice-claim', channel, { id: data.id });
        if (!claim.ok) return reply(claim.status);
        const { obj } = await claim.json();
        if (!Number.isSafeInteger(obj?.chatId) || !Object.hasOwn(noticeCopy, obj.kind)) return reply(502);
        let outcome = 'review';
        try {
            if (await sendBot(channel, obj.chatId, noticeCopy[obj.kind], obj.kind)) outcome = 'sent';
        } catch {
            // An uncertain Bot API response requires reconciliation. Never send it again automatically.
        }
        const ack = await call('notice-ack', channel, { id: data.id, claim: obj.claim, outcome });
        return ack.ok ? reply(200, { outcome }) : reply(502);
    }

    return async request => {
        const url = new URL(request.url);
        if (enablePrimaryMiniApp && url.pathname === '/api/miniapp.php') {
            return primaryMiniApp(request, url, call);
        }
        if (url.pathname === '/notify' && request.method === 'POST' && !url.search) {
            let envelope;
            try { envelope = await readJson(request); } catch { return reply(400); }
            try { return await notify(envelope); } catch { return reply(503); }
        }
        const channel = url.searchParams.get('channel');
        if (url.searchParams.getAll('channel').length !== 1 || !Object.hasOwn(channels, channel)) return reply(404);
        let kind;
        let payload;
        try {
            if (url.pathname === '/api/checkout-draft.php') {
                kind = 'checkout';
                payload = await checkout(request, url);
                if (!payload) return reply(400);
                // The core still authenticates the complete signed Telegram payload.
                if (allowTester && !allowTester(channel, telegramUserId(payload.proof))) return reply(403);
            } else if (url.pathname === '/webhook' && request.method === 'POST' && [...url.searchParams].length === 1) {
                if (!channels[channel].webhookSecret
                    || request.headers.get('X-Telegram-Bot-Api-Secret-Token') !== channels[channel].webhookSecret) return reply(401);
                kind = 'start';
                payload = privateStart(await readJson(request, 65536));
                if (!payload) return reply(200);
                if (allowTester && !allowTester(channel, payload.chatId)) return reply(200);
            } else {
                return reply(404);
            }
        } catch {
            return reply(400);
        }
        try {
            return coreResponse(await call(kind, channel, payload));
        } catch {
            return reply(503);
        }
    };
}

export function botSender(channels) {
    return async (channel, chatId, text, kind) => {
        const { botToken, storeUrl } = channels[channel];
        if (!/^[1-9][0-9]*:[A-Za-z0-9_-]+$/.test(botToken ?? '')) return false;
        const body = { chat_id: chatId, text };
        if (kind === 'welcome' && storeUrl) {
            const url = new URL(storeUrl);
            if (url.protocol !== 'https:' || url.username || url.password) return false;
            body.reply_markup = { inline_keyboard: [[{ text: 'باز کردن فروشگاه', web_app: { url: url.href } }]] };
        }
        const result = await fetch('https://api.telegram.org/bot' + botToken + '/sendMessage', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body), redirect: 'manual', signal: AbortSignal.timeout(6000),
        });
        return result.ok && (await result.json()).ok === true;
    };
}
