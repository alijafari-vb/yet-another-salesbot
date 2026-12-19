import { createEdge, botSender } from './edge.mjs';
import { configuredUrl } from './protocol.mjs';
import { stagingRecipientPolicy } from './staging-recipient-policy.mjs';

export default {
    async fetch(request, env) {
        try {
            const channels = JSON.parse(env.GATEWAY_CHANNELS);
            if (!channels || typeof channels !== 'object' || Array.isArray(channels)
                || Object.keys(channels).sort().join(',') !== 'primary,seller') {
                throw new Error('Invalid staging channel configuration');
            }
            const address = configuredUrl(env.CORE_GATEWAY_URL);
            if (address.pathname !== '/api/checkout-gateway.php') throw new Error('Invalid core gateway path');
            const edge = createEdge({
                peer: { name: env.GATEWAY_PEER, key: env.GATEWAY_KEY },
                channels,
                callCore: envelope => fetch(address, {
                    method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(envelope),
                    redirect: 'manual', signal: AbortSignal.timeout(6000),
                }),
                sendBot: stagingRecipientPolicy(env.STAGING_TESTER_IDS, botSender(channels)),
            });
            return await edge(request);
        } catch {
            return Response.json({ status: false }, { status: 503, headers: { 'Cache-Control': 'no-store' } });
        }
    },
};
