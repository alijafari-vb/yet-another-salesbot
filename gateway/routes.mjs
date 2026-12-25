export const CAPABILITY_KEYS = ['primaryMiniApp', 'sellerSupport', 'sellerCards', 'sellerPlans', 'telegramUpdates'];

export class RouteUnavailableError extends Error {
    constructor(code = 'route_unavailable') {
        super(code);
        this.code = code;
    }
}

export function capabilityMismatches(expected, actual) {
    if (!expected || !actual) return [];
    const keys = new Set([...Object.keys(expected), ...Object.keys(actual)]);
    const mismatches = [];
    for (const key of keys) {
        if (!CAPABILITY_KEYS.includes(key)) continue;
        if ((expected[key] === true) !== (actual[key] === true)) mismatches.push(key);
    }
    return mismatches;
}

function errorCode(error) {
    if (error?.code && /^[a-z0-9_]+$/.test(error.code)) return error.code;
    if (error?.name === 'TimeoutError' || error?.name === 'AbortError') return 'timeout';
    return 'transport';
}

export function createRoutePool(entries, options = {}) {
    if (!Array.isArray(entries) || entries.length === 0) throw new Error('Route registry is empty');
    const clock = options.clock ?? (() => Date.now());
    const baseBackoff = options.backoffBaseMs ?? 500;
    const maxBackoff = options.maxBackoffMs ?? 30000;
    const actualCapabilities = options.capabilities ?? null;
    const sendRoute = options.sendRoute;
    if (typeof sendRoute !== 'function') throw new Error('Route sender is required');
    const names = new Set();
    const routes = entries.map((raw, index) => {
        if (!raw || typeof raw !== 'object' || typeof raw.name !== 'string'
            || !/^[a-z][a-z0-9-]{0,63}$/.test(raw.name) || names.has(raw.name)) {
            throw new Error('Invalid route entry');
        }
        names.add(raw.name);
        const priority = raw.priority ?? 100;
        if (!Number.isInteger(priority)) throw new Error('Invalid route priority');
        const route = { ...raw, priority, order: index };
        const mismatch = capabilityMismatches(route.capabilities, actualCapabilities);
        route.state = mismatch.length ? 'mismatch' : 'unknown';
        route.mismatch = mismatch;
        route.failures = 0;
        route.backoffUntil = 0;
        route.lastOkAt = 0;
        route.lastErrorAt = 0;
        route.lastError = mismatch.length ? 'capability_mismatch' : null;
        return route;
    }).sort((a, b) => a.priority - b.priority || a.order - b.order);

    function available(route, now) {
        if (route.state === 'mismatch') return false;
        if (options.isAvailable && !options.isAvailable(route)) return false;
        if (route.backoffUntil > now) return false;
        return true;
    }

    function eligible(filter = {}, now = clock()) {
        return routes.filter(route => {
            if (!available(route, now)) return false;
            if (filter.channel && Array.isArray(route.channels) && !route.channels.includes(filter.channel)) return false;
            if (filter.capabilities && capabilityMismatches(filter.capabilities, route.capabilities).length) return false;
            return true;
        });
    }

    function select(filter = {}) {
        const list = eligible(filter);
        return list.find(route => route.state !== 'down') ?? list[0] ?? null;
    }

    function success(route, now = clock()) {
        if (route.state === 'mismatch') return;
        route.state = 'up';
        route.failures = 0;
        route.backoffUntil = 0;
        route.lastOkAt = now;
        route.lastError = null;
    }

    function failure(route, code, now = clock()) {
        if (route.state === 'mismatch') return;
        route.state = 'down';
        route.failures = Math.min(8, route.failures + 1);
        const backoff = Math.min(maxBackoff, baseBackoff * (2 ** Math.max(0, route.failures - 1)));
        route.backoffUntil = now + backoff;
        route.lastErrorAt = now;
        route.lastError = String(code).replace(/[^a-z0-9_.:-]/g, '_').slice(0, 48);
    }

    async function send(route, envelope, kind) {
        try {
            const response = await sendRoute(route, envelope, kind);
            const now = clock();
            if (!response || typeof response.status !== 'number') throw Object.assign(new Error('Invalid route response'), {
                code: 'invalid_response', beforeResponse: false,
            });
            if (response.status >= 500) {
                failure(route, 'http_' + response.status, now);
            } else {
                success(route, now);
            }
            return response;
        } catch (error) {
            const now = clock();
            failure(route, errorCode(error), now);
            if (!error || typeof error !== 'object') throw error;
            if (error.beforeResponse === undefined) error.beforeResponse = false;
            throw error;
        }
    }

    async function call(envelope, kind, filter = {}) {
        const failover = filter.failoverOnConnect !== false;
        const candidates = eligible(filter);
        if (candidates.length === 0) throw new RouteUnavailableError('route_unavailable');
        let index = 0;
        for (;;) {
            const route = candidates[index];
            try {
                const response = await send(route, envelope, kind);
                if (response.status >= 500 && filter.retryHttp === true && index + 1 < candidates.length) {
                    index++;
                    continue;
                }
                return response;
            } catch (error) {
                if (failover && error?.beforeResponse === true && index + 1 < candidates.length) {
                    index++;
                    continue;
                }
                throw error;
            }
        }
    }

    function begin(filter = {}) {
        const route = select(filter);
        if (!route) throw new RouteUnavailableError('route_unavailable');
        return {
            route: route.name,
            call: (envelope, kind) => send(route, envelope, kind),
        };
    }

    function markCapabilityMismatch(mismatches = []) {
        for (const route of routes) {
            route.state = 'mismatch';
            route.mismatch = Array.isArray(mismatches) ? mismatches.slice() : [];
            route.lastError = 'capability_mismatch';
            route.lastErrorAt = clock();
        }
    }

    function health() {
        const now = clock();
        return routes.map(route => ({
            name: route.name,
            priority: route.priority,
            kind: route.kind ?? 'unknown',
            state: route.state,
            failures: route.failures,
            backoff_ms: Math.max(0, route.backoffUntil - now),
            last_ok_at: route.lastOkAt,
            last_error_at: route.lastErrorAt,
            last_error: route.lastError,
            mismatch: route.mismatch,
            available: available(route, now),
        }));
    }

    return {
        routes,
        select,
        call,
        begin,
        health,
        failure,
        success,
        markCapabilityMismatch,
        connected: () => routes.some(route => route.state !== 'mismatch'
            && (!options.isAvailable || options.isAvailable(route))),
    };
}
