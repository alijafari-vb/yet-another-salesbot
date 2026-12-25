import { createEdge, botSender } from './edge.mjs';
import { configuredUrl } from './protocol.mjs';
import { poolFor, resolveChannels, health } from './worker-core.mjs';

export default {
    async fetch(request, env) {
        try {
            const channels = JSON.parse(env.GATEWAY_CHANNELS);
            const address = configuredUrl(env.CORE_GATEWAY_URL);
            if (address.pathname !== '/api/checkout-gateway.php') throw new Error('Invalid core gateway path');
            const pool = poolFor(env, {
                fallbackUrl: env.CORE_GATEWAY_URL,
                timeoutFor: () => 6000,
            });
            if (request.method === 'GET' && new URL(request.url).pathname === '/health') {
                return Response.json(health(env, pool, false), { headers: { 'Cache-Control': 'no-store' } });
            }
            const peer = { name: env.GATEWAY_PEER, key: env.GATEWAY_KEY };
            const activeChannels = await resolveChannels(env, channels, pool, peer, false);
            const callCore = (envelope, kind) => pool.call(envelope, kind, { failoverOnConnect: true });
            callCore.begin = () => {
                const session = pool.begin();
                return { call: (envelope, kind) => session.call(envelope, kind) };
            };
            const edge = createEdge({
                peer,
                channels: activeChannels,
                callCore,
                sendBot: botSender(activeChannels),
            });
            return await edge(request);
        } catch {
            return Response.json({ status: false }, { status: 503, headers: { 'Cache-Control': 'no-store' } });
        }
    },
};
