import { createEdge, botSender } from './edge.mjs';
import { chatReceipt } from './chat-receipt.mjs';
import { configuredUrl } from './protocol.mjs';
import { stagingRecipientPolicy, stagingTesterPolicy } from './staging-recipient-policy.mjs';
import { poolFor, resolveChannels, health } from './worker-core.mjs';

function validChannelName(name) {
    return /^[a-z][a-z0-9-]{0,63}$/.test(name);
}

export default {
    async fetch(request, env) {
        try {
            const channels = JSON.parse(env.GATEWAY_CHANNELS);
            const dynamic = env.GATEWAY_DYNAMIC_CHANNELS === '1';
            const pendingSeller = env.STAGING_MANAGED_SELLER_PENDING === '1';
            if (!channels || typeof channels !== 'object' || Array.isArray(channels)
                || !Object.hasOwn(channels, 'primary')
                || (!dynamic && (Object.keys(channels).length !== (pendingSeller ? 1 : 2)
                    || (!pendingSeller && !Object.hasOwn(channels, 'seller'))))
                || (dynamic && (Object.keys(channels).some(name => !validChannelName(name))
                    || (!pendingSeller && !Object.hasOwn(channels, 'seller')
                        && env.GATEWAY_DYNAMIC_CHANNELS !== '1')))
                || (pendingSeller && env.ENABLE_TELEGRAM_UPDATES !== '1')) {
                throw new Error('Invalid staging channel configuration');
            }
            const address = configuredUrl(env.CORE_GATEWAY_URL);
            if (address.pathname !== '/api/checkout-gateway.php') throw new Error('Invalid core gateway path');
            if (!/^[a-z][a-z0-9-]{0,63}$/.test(env.GATEWAY_PEER ?? '')
                || !/^[0-9a-f]{64}$/.test(env.GATEWAY_KEY ?? '')
                || !/^[0-9a-f]{64}$/.test(env.CORE_GATEWAY_PASSWORD ?? '')) {
                throw new Error('Invalid core gateway credentials');
            }
            const pool = poolFor(env, {
                fallbackUrl: env.CORE_GATEWAY_URL,
                staging: true,
                headers: current => ({ Authorization: 'Basic ' + btoa(`${current.GATEWAY_PEER}:${current.CORE_GATEWAY_PASSWORD}`) }),
                timeoutFor: kind => ['primary-miniapp', 'telegram-update', 'seller-receipt'].includes(kind) ? 25000 : 6000,
            });
            if (request.method === 'GET' && new URL(request.url).pathname === '/health') {
                return Response.json(health(env, pool, true), { headers: { 'Cache-Control': 'no-store' } });
            }
            const peer = { name: env.GATEWAY_PEER, key: env.GATEWAY_KEY };
            const activeChannels = await resolveChannels(env, channels, pool, peer, true);
            const allowTester = stagingTesterPolicy(env.STAGING_TESTER_IDS, Object.keys(activeChannels));
            const callCore = (envelope, kind) => pool.call(envelope, kind, { failoverOnConnect: true });
            callCore.begin = () => {
                const session = pool.begin();
                return { call: (envelope, kind) => session.call(envelope, kind) };
            };
            const edge = createEdge({
                peer,
                channels: activeChannels,
                callCore,
                enablePrimaryMiniApp: true,
                enableSellerSupport: true,
                enableSellerCards: true,
                enableSellerPlans: true,
                chatReceipt,
                enableTelegramUpdates: env.ENABLE_TELEGRAM_UPDATES === '1',
                allowTester,
                sendBot: stagingRecipientPolicy(allowTester, botSender(activeChannels)),
            });
            return await edge(request);
        } catch {
            return Response.json({ status: false }, { status: 503, headers: { 'Cache-Control': 'no-store' } });
        }
    },
};
