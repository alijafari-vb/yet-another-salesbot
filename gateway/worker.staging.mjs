import { createEdge, botSender } from './edge.mjs';
import { chatReceipt } from './chat-receipt.mjs';
import { configuredUrl } from './protocol.mjs';
import { stagingRecipientPolicy, stagingTesterPolicy } from './staging-recipient-policy.mjs';

export default {
    async fetch(request, env) {
        try {
            const channels = JSON.parse(env.GATEWAY_CHANNELS);
            const pendingSeller = env.STAGING_MANAGED_SELLER_PENDING === '1';
            if (!channels || typeof channels !== 'object' || Array.isArray(channels)
                || !Object.hasOwn(channels, 'primary') || Object.keys(channels).length !== (pendingSeller ? 1 : 2)
                || (!pendingSeller && !Object.hasOwn(channels, 'seller'))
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
            const allowTester = stagingTesterPolicy(env.STAGING_TESTER_IDS);
            const authorization = 'Basic ' + btoa(`${env.GATEWAY_PEER}:${env.CORE_GATEWAY_PASSWORD}`);
            const edge = createEdge({
                peer: { name: env.GATEWAY_PEER, key: env.GATEWAY_KEY },
                channels,
                callCore: (envelope, kind) => fetch(address, {
                    method: 'POST', headers: { 'Content-Type': 'application/json', Authorization: authorization },
                    body: JSON.stringify(envelope),
                    redirect: 'manual',
                    signal: AbortSignal.timeout(['primary-miniapp', 'telegram-update', 'seller-receipt'].includes(kind) ? 25000 : 6000),
                }),
                enablePrimaryMiniApp: true,
                enableSellerSupport: true,
                enableSellerCards: true,
                enableSellerPlans: true,
                chatReceipt,
                enableTelegramUpdates: env.ENABLE_TELEGRAM_UPDATES === '1',
                allowTester,
                sendBot: stagingRecipientPolicy(allowTester, botSender(channels)),
            });
            return await edge(request);
        } catch {
            return Response.json({ status: false }, { status: 503, headers: { 'Cache-Control': 'no-store' } });
        }
    },
};
