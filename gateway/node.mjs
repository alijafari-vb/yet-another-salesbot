import { createServer } from 'node:http';
import { createServer as httpsServer } from 'node:https';
import { Readable } from 'node:stream';
import { readFileSync } from 'node:fs';
import { once } from 'node:events';
import { pathToFileURL } from 'node:url';
import { botSender, createEdge } from './edge.mjs';
import { open, readJson } from './protocol.mjs';
import { tunnel } from './tunnel.mjs';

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
                response = Response.json({ connected: link.connected() });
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
    const link = tunnel(server, config.tunnelKey, envelope => {
        if (edgeRole) {
            return edge(new Request('https://localhost/notify', { method: 'POST', body: JSON.stringify(envelope) }));
        }
        return fetch(coreUrl, { method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(envelope), redirect: 'error', signal: AbortSignal.timeout(6000) });
    }, { connect: config.connect, proxy: config.proxy, ca: config.caFile ? readFileSync(config.caFile) : undefined });
    const edge = edgeRole ? createEdge({ peer, channels, callCore: envelope => link.call(envelope),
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
