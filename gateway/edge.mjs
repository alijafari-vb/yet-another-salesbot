import { open, readJson, seal, webhookSecretMatches, webhookTagMatches } from './protocol.mjs';

const reply = (status, obj = {}, headers = {}) => Response.json({ status: status === 200, obj }, {
    status, headers: { 'Cache-Control': 'no-store', ...headers },
});
const noticeCopy = Object.freeze({
    agent: 'درخواست نمایندگی جدید دارید. در پنل اصلی، بخش «درخواست‌های نمایندگی» را بررسی کنید.',
    receipt: 'رسید کارت‌به‌کارت جدید برای بررسی دارید. پیش از تأیید، واریز را در حساب بانکی بررسی کنید.',
    welcome: 'به فروشگاه اشتراک خوش آمدید.',
    purchase: 'اشتراک شما آماده شد. لینک را در سفارش‌های من ببینید.',
    renewal: 'تمدید اشتراک شما انجام شد.',
});

const cardFields = Object.freeze({
    register: ['card', 'holder'], rotate: ['card', 'holder'], inbox: [], upload: ['invoice', 'photo'], photo: ['receipt'],
    reject: ['receipt'], approve: ['receipt', 'amount', 'tracking'],
});

async function checkout(request, url, sellerSupport, sellerCards, sellerPlans) {
    const proof = request.headers.get('X-Telegram-Init-Data');
    if (!proof || proof.length > 8192) return null;
    const version = request.headers.get('X-YASB-Checkout-Version');
    if (version && version !== '1') return null;
    const fields = [...url.searchParams].filter(([key]) => key !== 'channel');
    const selector = Object.fromEntries(fields);
    if (Object.keys(selector).length !== fields.length) return null;
    if (request.method === 'POST') {
        if (request.headers.get('Content-Type')?.split(';')[0] !== 'application/json') return null;
        if (sellerCards && fields.length === 1 && selector.workspace === '1') {
            const body = await readJson(request, 2048);
            const routes = ['owner/bank','owner/localPolicy','owner/creditHub','owner/manage','owner/settings',
                'owner/ownerView','owner/orders','owner/setup','owner/agencyFund','owner/fundStatus',
                'owner/report','owner/expense','owner/people','owner/customer','owner/caseSubs','owner/caseMoney',
                'owner/broadcast','owner/inbox','owner/receipt','owner/receiptDesk'];
            if (sellerPlans) routes.push('owner/products','owner/editor');
            if (!routes.includes(body.route)) return null;
            return { method: 'POST', selector, proof, body };
        }
        if (sellerCards && fields.length === 1 && Object.hasOwn(selector, 'card')) {
            if (!Object.hasOwn(cardFields, selector.card)) return null;
            const keys = cardFields[selector.card];
            const body = await readJson(request, selector.card === 'upload' ? 1450000 : 2048);
            if (Object.keys(body).length !== keys.length || keys.some(key => typeof body[key] !== 'string')) return null;
            return { method: 'POST', selector, proof, body };
        }
        if (fields.length && (!sellerSupport || fields.length !== 1 || selector.support !== 'direct')) return null;
        const body = await readJson(request, 2048);
        if (fields.length && (Object.keys(body).length !== 1 || typeof body.username !== 'string')) return null;
        return { method: 'POST', selector, proof, body };
    }
    if (request.method !== 'GET' || fields.length !== 1
        || !('invoiceId' in selector || ['brand', 'offers', 'loyalty', 'guide'].includes(selector.view))) return null;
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

function privateTelegramSender(update, channel) {
    const { message, callback_query: callback } = update;
    if (Object.keys(update).length !== 2 || Boolean(message) === Boolean(callback)) return null;
    const event = message ?? callback;
    const sender = event?.from;
    if (sender?.is_bot !== false || !Number.isSafeInteger(sender.id) || sender.id <= 0) return null;
    const chat = (message ?? callback.message)?.chat;
    if (chat?.type !== 'private' || chat.id !== sender.id) return null;
    if (message) {
        if (Object.hasOwn(message, 'managed_bot_created')) {
            const bot = message.managed_bot_created?.bot;
            return channel === 'primary' && bot?.is_bot === true && Number.isSafeInteger(bot.id) && bot.id > 0
                && Object.keys(message).every(key => ['message_id', 'date', 'from', 'chat', 'managed_bot_created'].includes(key))
                ? sender.id : null;
        }
        if (typeof message.text !== 'string' || !message.text || Array.from(message.text).length > 4096
            || ['contact', 'photo', 'successful_payment', 'refunded_payment', 'web_app_data', 'passport_data',
                'forward_origin', 'via_bot', 'business_connection_id'].some(field => Object.hasOwn(message, field))) return null;
    } else if (typeof callback.id !== 'string' || !/^[0-9]{1,32}$/.test(callback.id)
        || Object.hasOwn(callback, 'inline_message_id') || typeof callback.data !== 'string'
        || !callback.data || new TextEncoder().encode(callback.data).byteLength > 64) {
        return null;
    }
    return sender.id;
}

function telegramUserId(proof) {
    const users = new URLSearchParams(proof).getAll('user');
    if (users.length !== 1) return null;
    try { return JSON.parse(users[0])?.id; } catch { return null; }
}

const primaryMiniAppActions = new Map([
    ['agent_status', 'GET'],
    ['agent_apply', 'POST'],
    ['agent_services', 'POST'],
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

export function createEdge({ peer, channels, callCore, sendBot, allowTester, enablePrimaryMiniApp = false, enableTelegramUpdates = false, enableSellerSupport = false, enableSellerCards = false, enableSellerPlans = false, chatReceipt }) {
    function makeCaller() {
        if (callCore && typeof callCore.begin === 'function') {
            const session = callCore.begin();
            return async (kind, channel, data) => session.call(
                await seal(peer, 'core', kind, channel, data), kind);
        }
        return async (kind, channel, data) => callCore(await seal(peer, 'core', kind, channel, data), kind);
    }

    async function webhookMatches(channelConfig, provided) {
        if (typeof channelConfig?.webhookTag === 'string') {
            return webhookTagMatches(peer, channelConfig.webhookTag, provided);
        }
        return webhookSecretMatches(peer, channelConfig?.webhookSecret, provided);
    }

    async function notify(envelope, call) {
        let request;
        try {
            request = await open(peer, 'edge', envelope);
        } catch {
            return reply(401);
        }
        const { channel, data } = request;
        if (request.kind !== 'notice' || !Object.hasOwn(channels, channel) || typeof data?.id !== 'string') return reply(400);
        const agent = data.id.startsWith('agent:');
        if (agent && (channel !== 'primary' || !enablePrimaryMiniApp)) return reply(404);
        const claim = await call('notice-claim', channel, { id: data.id });
        if (!claim.ok) return reply(claim.status);
        const { obj } = await claim.json();
        if (!Number.isSafeInteger(obj?.chatId) || !Object.hasOwn(noticeCopy, obj.kind) || agent !== (obj.kind === 'agent')) return reply(502);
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
            try {
                return await primaryMiniApp(request, url, makeCaller());
            } catch {
                return reply(503);
            }
        }
        if (url.pathname === '/notify' && request.method === 'POST' && !url.search) {
            let envelope;
            try { envelope = await readJson(request); } catch { return reply(400); }
            let caller;
            try { caller = makeCaller(); } catch { return reply(503); }
            try { return await notify(envelope, caller); } catch { return reply(503); }
        }
        const channel = url.searchParams.get('channel');
        if (url.searchParams.getAll('channel').length !== 1 || !Object.hasOwn(channels, channel)) return reply(404);
        let kind;
        let payload;
        try {
            if (url.pathname === '/api/checkout-draft.php') {
                kind = 'checkout';
                const stagingSeller = (channel === 'seller' || channels[channel]?.seller === true) && !!allowTester;
                payload = await checkout(request, url, stagingSeller && enableSellerSupport, stagingSeller && enableSellerCards,
                    stagingSeller && enableSellerPlans);
                if (payload?.selector.card === 'upload') kind = 'seller-receipt';
                if (!payload) return reply(400);
                // The core still authenticates the complete signed Telegram payload.
                if (allowTester && !allowTester(channel, telegramUserId(payload.proof))) return reply(403);
            } else if (url.pathname === '/webhook' && request.method === 'POST' && [...url.searchParams].length === 1) {
                if (!await webhookMatches(channels[channel], request.headers.get('X-Telegram-Bot-Api-Secret-Token'))) return reply(401);
                const update = await readJson(request, 65536);
                if (enableTelegramUpdates) {
                    if (!Number.isSafeInteger(update.update_id) || update.update_id <= 0) return reply(400);
                    if (chatReceipt && enableSellerCards
                        && (channel === 'seller' || channels[channel]?.seller === true) && update.message?.photo) {
                        try {
                            return reply(await chatReceipt(update, channels[channel].botToken, allowTester, makeCaller(), sendBot, channel));
                        } catch {
                            return reply(503);
                        }
                    }
                    const sender = privateTelegramSender(update, channel);
                    if (sender === null || !allowTester?.(channel, sender)) return reply(200);
                    kind = 'telegram-update';
                    payload = { update: JSON.stringify(update) };
                    if (new TextEncoder().encode(payload.update).byteLength > 65536) return reply(413);
                } else {
                    kind = 'start';
                    payload = privateStart(update);
                    if (!payload || (allowTester && !allowTester(channel, payload.chatId))) return reply(200);
                }
            } else {
                return reply(404);
            }
        } catch {
            return reply(400);
        }
        try {
            const caller = makeCaller();
            const result = await caller(kind, channel, payload);
            if (kind === 'telegram-update') {
                if (result.body) await result.body.cancel();
                return result.status === 200 ? reply(200, {}, { 'X-YASB-Telegram-Ingress': 'core' }) : reply(503);
            }
            return coreResponse(result);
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
        if ((kind === 'welcome' || kind === 'receipt') && storeUrl) {
            const url = new URL(storeUrl);
            if (url.protocol !== 'https:' || url.username || url.password) return false;
            if (kind === 'receipt') {
                url.searchParams.set('section', 'transfer');
                url.searchParams.set('workspace', 'owner/inbox');
            }
            body.reply_markup = { inline_keyboard: [[{ text: kind === 'receipt' ? 'بررسی رسیدها' : 'باز کردن فروشگاه', web_app: { url: url.href } }]] };
        }
        const result = await fetch('https://api.telegram.org/bot' + botToken + '/sendMessage', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body), redirect: 'manual', signal: AbortSignal.timeout(6000),
        });
        return result.ok && (await result.json()).ok === true;
    };
}
