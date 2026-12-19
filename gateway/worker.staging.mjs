import { createEdge } from './edge.mjs';
import { configuredUrl } from './protocol.mjs';

const channels = Object.freeze({ primary: Object.freeze({}), seller: Object.freeze({}) });
const unavailable = () => Response.json({ status: false }, { status: 503, headers: { 'Cache-Control': 'no-store' } });
const notFound = () => Response.json({ status: false }, { status: 404, headers: { 'Cache-Control': 'no-store' } });

export default {
    async fetch(request, env) {
        try {
            // Only checkout is bridged at the staging edge. Telegram ingress and
            // notification delivery stay in the guarded server-side bridge.
            const url = new URL(request.url);
            if (url.pathname !== '/api/checkout-draft.php') return notFound();
            const address = configuredUrl(env.CORE_GATEWAY_URL);
            if (address.pathname !== '/api/checkout-gateway.php') throw new Error('Invalid core gateway path');
            if (typeof env.GATEWAY_PEER !== 'string' || !/^[a-z][a-z0-9-]{0,63}$/.test(env.GATEWAY_PEER)
                || typeof env.GATEWAY_KEY !== 'string' || !/^[0-9a-f]{64}$/.test(env.GATEWAY_KEY)) {
                throw new Error('Invalid staging peer');
            }
            const edge = createEdge({
                peer: { name: env.GATEWAY_PEER, key: env.GATEWAY_KEY },
                channels,
                callCore: envelope => fetch(address, {
                    method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(envelope),
                    redirect: 'manual', signal: AbortSignal.timeout(6000),
                }),
                sendBot: async () => false,
            });
            return await edge(request);
        } catch {
            return unavailable();
        }
    },
};
