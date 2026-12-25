import { createServer } from 'node:http';
import { createServer as httpsServer } from 'node:https';
import { Readable } from 'node:stream';
import { readFileSync } from 'node:fs';
import { once } from 'node:events';
import { pathToFileURL } from 'node:url';
import { botSender, createEdge } from './edge.mjs';
import { open, readJson } from './protocol.mjs';
import { tunnel } from './tunnel.mjs';
import { createRoutePool } from './routes.mjs';

export async function startGatewayNode(config, sendBot = null) {
    const { role, peer, channels, listen = {} } = config;
    if (!['core', 'edge'].includes(role)) throw new Error('Invalid gateway node role');
    const edgeRole = role === 'edge';
    const tls = config.certFile && config.keyFile
        ? { cert: readFileSync(config.certFile), key: readFileSync(config.keyFile) } : null;
    const coreUrl = edgeRole ? null : new URL(config.coreUrl);
    if (coreUrl && (coreUrl.pathname !== '/api/checkout-gateway.php' || coreUrl.username || coreUrl.password
        || coreUrl.search || coreUrl.hash || !(coreUrl.protocol === 'https:' || coreUrl.protocol === 'http:'
        && coreUrl.hostname === '127.0.0.1'))) throw new Error('Invalid core gateway URL');
    const host = listen.host ?? '127.0.0.1';
    if (!tls && host !== '127.0.0.1') throw new Error('External node listeners require TLS');

    async function serve(req, res) {
        try {
            const origin = tls ? 'https://localhost' : 'http://localhost';
            const url = new URL(req.url, origin);
            if (url.origin !== origin) { res.writeHead(400).end(); return; }
            const request = new Request(url, { method: req.method, headers: req.headers,
                ...(req.method === 'POST' ? { body: Readable.toWeb(req), duplex: 'half' } : {}) });
            let response;
            if (url.pathname === '/health' && req.method === 'GET') {
                const detail = link.health ? link.health() : { connected: link.connected(), routes: [] };
                response = Response.json({ connected: link.connected(), routes: detail.routes ?? [] },
                    { headers: { 'Cache-Control': 'no-store' } });
            } else if (edgeRole) {
                response = await edge(request);
            } else if (url.pathname === '/notify' && !url.search && req.method === 'POST') {
                const envelope = await readJson(request);
                const packet = await open(peer, 'edge', envelope);
                response = packet.kind === 'notice' ? await link.call(envelope) : new Response(null, { status: 400 });
            } else {
                response = new Response(null, { status: 404 });
            }
            res.writeHead(response.status, Object.fromEntries(response.headers));
            if (response.body) Readable.fromWeb(response.body).pipe(res);
            else res.end();
        } catch {
            if (!res.headersSent) res.writeHead(503, { 'Cache-Control': 'no-store' });
            res.end();
        }
    }

    const server = tls ? httpsServer(tls, serve) : createServer(serve);
    const ca = config.caFile ? readFileSync(config.caFile) : undefined;
    const forward = envelope => {
        if (edgeRole) {
            return edge(new Request('https://localhost/notify', { method: 'POST', body: JSON.stringify(envelope) }));
        }
        return fetch(coreUrl, { method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(envelope), redirect: 'error', signal: AbortSignal.timeout(6000) });
    };
    const routeSpecs = Array.isArray(config.routes) && config.routes.length > 0
        ? config.routes
        : (Array.isArray(config.connect)
            ? config.connect.map((connect, index) => ({
                name: `route-${index + 1}`, priority: (index + 1) * 10, connect,
                ...(config.proxies?.[index] ? { proxy: config.proxies[index] } : {}),
            }))
            : null);
    let link;
    if (routeSpecs) {
        const names = new Set();
        const entries = routeSpecs.map((spec, index) => {
            if (!spec || typeof spec !== 'object' || typeof spec.name !== 'string'
                || !/^[a-z][a-z0-9-]{0,63}$/.test(spec.name) || names.has(spec.name)) {
                throw new Error('Invalid gateway node route');
            }
            names.add(spec.name);
            const connect = spec.connect ?? spec.url;
            if (typeof connect !== 'string') throw new Error('Gateway node route requires connect');
            const route = {
                name: spec.name,
                priority: spec.priority ?? (index + 1) * 10,
                kind: spec.kind ?? 'relay',
                connect,
                proxy: spec.proxy ?? config.proxy,
                capabilities: spec.capabilities,
            };
            if (route.capabilities && typeof route.capabilities !== 'object') throw new Error('Invalid route capabilities');
            route.client = tunnel(server, config.tunnelKey, forward, {
                connect: route.connect, proxy: route.proxy, ca,
            });
            return route;
        });
        const pool = createRoutePool(entries, {
            capabilities: config.capabilities ?? null,
            isAvailable: route => route.client.connected(),
            sendRoute: async (route, envelope) => {
                try {
                    return await route.client.call(envelope);
                } catch (error) {
                    if (error && typeof error === 'object') error.beforeResponse = false;
                    throw error;
                }
            },
        });
        link = {
            connected: () => pool.connected(),
            call: envelope => pool.call(envelope, 'tunnel'),
            begin: () => pool.begin(),
            health: () => ({ connected: pool.connected(), routes: pool.health() }),
            close: () => {
                for (const route of entries) route.client.close();
                server.close();
            },
        };
    } else {
        const single = tunnel(server, config.tunnelKey, forward, { connect: config.connect, proxy: config.proxy, ca });
        link = {
            connected: () => single.connected(),
            call: envelope => single.call(envelope),
            begin: () => ({ call: envelope => single.call(envelope) }),
            health: () => ({ connected: single.connected(),
                routes: [{ name: 'main', priority: 100, kind: config.role, state: single.connected() ? 'up' : 'down',
                    available: single.connected(), failures: 0, mismatch: [] }] }),
            close: () => { single.close(); server.close(); },
        };
    }
    const callCore = envelope => link.call(envelope);
    callCore.begin = () => link.begin();
    const edge = edgeRole ? createEdge({ peer, channels, callCore,
        sendBot: sendBot ?? botSender(channels) }) : null;
    server.listen(listen.port ?? 0, host);
    await once(server, 'listening');
    return { server, close: () => { link.close(); server.close(); } };
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    try {
        const node = await startGatewayNode(JSON.parse(process.env.YASB_NODE_CONFIG));
        console.log(JSON.stringify({ listening: node.server.address().port }));
        process.once('SIGTERM', node.close);
        process.once('SIGINT', node.close);
    } catch {
        process.stderr.write('Gateway node could not start\n');
        process.exitCode = 1;
    }
}
