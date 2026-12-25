import { configuredUrl, seal } from './protocol.mjs';
import { createRoutePool } from './routes.mjs';

const pools = new Map();

export function capabilitiesFor(env, staging = false) {
    const flag = name => env[name] === '1';
    if (staging) {
        return {
            primaryMiniApp: true,
            sellerSupport: true,
            sellerCards: true,
            sellerPlans: true,
            telegramUpdates: flag('ENABLE_TELEGRAM_UPDATES'),
        };
    }
    return {
        primaryMiniApp: flag('ENABLE_PRIMARY_MINIAPP'),
        sellerSupport: flag('ENABLE_SELLER_SUPPORT'),
        sellerCards: flag('ENABLE_SELLER_CARDS'),
        sellerPlans: flag('ENABLE_SELLER_PLANS'),
        telegramUpdates: flag('ENABLE_TELEGRAM_UPDATES'),
    };
}

function buildRoutes(env, fallbackUrl) {
    if (!env.GATEWAY_ROUTES) {
        return [{ name: 'main', priority: 10, kind: 'worker', url: configuredUrl(fallbackUrl) }];
    }
    const parsed = JSON.parse(env.GATEWAY_ROUTES);
    if (!Array.isArray(parsed) || parsed.length === 0) throw new Error('Invalid gateway routes');
    const names = new Set();
    return parsed.map((entry, index) => {
        if (!entry || typeof entry !== 'object' || typeof entry.name !== 'string'
            || !/^[a-z][a-z0-9-]{0,63}$/.test(entry.name) || names.has(entry.name)) {
            throw new Error('Invalid gateway route entry');
        }
        names.add(entry.name);
        const url = configuredUrl(entry.url);
        if (url.pathname !== '/api/checkout-gateway.php') throw new Error('Invalid core gateway path');
        const priority = entry.priority ?? (index + 1) * 10;
        if (!Number.isInteger(priority)) throw new Error('Invalid gateway route priority');
        const route = { name: entry.name, url, priority, kind: entry.kind ?? 'worker' };
        if (entry.capabilities && typeof entry.capabilities === 'object') route.capabilities = entry.capabilities;
        if (Array.isArray(entry.channels)) route.channels = entry.channels.filter(name => typeof name === 'string');
        return route;
    });
}

export function poolFor(env, { fallbackUrl, staging = false, headers, timeoutFor }) {
    const address = configuredUrl(fallbackUrl);
    if (address.pathname !== '/api/checkout-gateway.php') throw new Error('Invalid core gateway path');
    const routes = buildRoutes(env, configuredUrl(fallbackUrl));
    const capabilities = capabilitiesFor(env, staging);
    const cacheKey = JSON.stringify({
        routes: routes.map(route => ({ ...route, url: route.url.href })), fallback: address.href,
        peer: env.GATEWAY_PEER, key: env.GATEWAY_KEY,
        password: env.CORE_GATEWAY_PASSWORD, capabilities, staging,
    });
    const existing = pools.get(cacheKey);
    if (existing) return existing;
    const pool = createRoutePool(routes, {
        capabilities,
        sendRoute: async (route, envelope, kind) => {
            try {
                const requestHeaders = { 'Content-Type': 'application/json', ...(headers ? headers(env) : {}) };
                return await fetch(route.url, {
                    method: 'POST', headers: requestHeaders, body: JSON.stringify(envelope),
                    redirect: 'manual',
                    signal: AbortSignal.timeout(timeoutFor(kind)),
                });
            } catch (error) {
                if (error && typeof error === 'object') {
                    error.beforeResponse = error.name === 'TypeError';
                }
                throw error;
            }
        },
    });
    pools.set(cacheKey, pool);
    return pool;
}

export async function resolveChannels(env, channels, pool, peer, staging = false) {
    if (env.GATEWAY_DYNAMIC_CHANNELS !== '1') return channels;
    const capabilities = capabilitiesFor(env, staging);
    const envelope = await seal(peer, 'core', 'channel-registry', 'registry', { capabilities });
    let response;
    try {
        response = await pool.call(envelope, 'channel-registry', { failoverOnConnect: true });
    } catch (error) {
        throw Object.assign(new Error('channel_registry_unavailable'), { code: 'channel_registry_unavailable' });
    }
    let body;
    try {
        body = await response.json();
    } catch {
        throw new Error('Invalid channel registry response');
    }
    if (response.status === 409) {
        const mismatches = Array.isArray(body?.obj?.mismatches) ? body.obj.mismatches : [];
        pool.markCapabilityMismatch(mismatches);
        throw Object.assign(new Error('capability_mismatch'), { code: 'capability_mismatch', mismatches });
    }
    const registered = body?.obj?.channels;
    if (response.status !== 200 || body?.status !== true || !registered
        || typeof registered !== 'object' || (Array.isArray(registered) && registered.length !== 0)) {
        throw new Error('Channel registry unavailable');
    }
    const merged = { ...channels };
    for (const [name, config] of Object.entries(registered)) {
        if (!/^[a-z][a-z0-9-]{0,63}$/.test(name) || !config || typeof config !== 'object') continue;
        if (typeof config.botToken !== 'string' || typeof config.webhookTag !== 'string') continue;
        merged[name] = { ...(merged[name] && typeof merged[name] === 'object' ? merged[name] : {}), ...config };
    }
    return merged;
}

export function health(env, pool, staging = false, extra = {}) {
    return { status: true, routes: pool.health(), capabilities: capabilitiesFor(env, staging), ...extra };
}
