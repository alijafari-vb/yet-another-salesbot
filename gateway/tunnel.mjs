import { randomUUID, timingSafeEqual } from 'node:crypto';
import { WebSocket, WebSocketServer } from 'ws';
import { HttpsProxyAgent } from 'https-proxy-agent';
import { SocksProxyAgent } from 'socks-proxy-agent';
import { configuredUrl } from './protocol.mjs';

const maxInFlight = 16;
const timeoutMs = 12000;

function proxyAgent(proxy) {
    if (!proxy) return undefined;
    const url = new URL(proxy);
    if (['http:', 'https:'].includes(url.protocol)) return new HttpsProxyAgent(url);
    if (['socks5:', 'socks5h:'].includes(url.protocol)) return new SocksProxyAgent(url);
    throw new Error('Unsupported gateway proxy type');
}

export function tunnel(server, key, handle, { connect, proxy, ca } = {}) {
    if (!/^[0-9a-f]{64}$/.test(key)) throw new Error('Invalid gateway tunnel key');
    if (!connect && proxy) throw new Error('Proxy is only available to the connection initiator');
    const pending = new Map();
    const authorization = 'Bearer ' + key;
    let socket;
    let opening;
    let reconnect;
    let closed = false;
    let incoming = 0;
    const listener = new WebSocketServer({ noServer: true, maxPayload: 65536, perMessageDeflate: false });

    function attach(ws) {
        socket = ws;
        let alive = true;
        const heartbeat = setInterval(() => {
            if (!alive) return ws.terminate();
            alive = false;
            ws.ping();
        }, 15000).unref();
        ws.on('pong', () => { alive = true; });
        ws.on('error', () => ws.terminate());
        ws.on('close', () => {
            clearInterval(heartbeat);
            if (socket !== ws) return;
            socket = undefined;
            for (const [id, request] of pending) {
                pending.delete(id);
                clearTimeout(request.timer);
                request.reject(new Error('Gateway tunnel disconnected'));
            }
        });
        ws.on('message', async bytes => {
            let frame;
            try { frame = JSON.parse(String(bytes)); } catch { return ws.close(1007); }
            if (!frame || typeof frame.id !== 'string' || !/^[0-9a-f-]{36}$/.test(frame.id)) return ws.close(1007);
            if (frame.type === 'result') {
                const request = pending.get(frame.id);
                if (!request) return;
                pending.delete(frame.id);
                clearTimeout(request.timer);
                if (!Number.isInteger(frame.status) || frame.status < 200 || frame.status > 599
                    || [204, 205, 304].includes(frame.status) || typeof frame.body !== 'string') {
                    return request.reject(new Error('Invalid tunnel result'));
                }
                request.resolve(new Response(frame.body, { status: frame.status, headers: frame.version === '1' ? { 'X-YASB-Checkout-Version': '1' } : {} }));
                return;
            }
            if (frame.type !== 'call' || !frame.envelope || typeof frame.envelope !== 'object') return ws.close(1007);
            if (incoming >= maxInFlight) return ws.send(JSON.stringify({ type: 'result', id: frame.id, status: 503, body: '{}' }));
            incoming++;
            let reply = { type: 'result', id: frame.id, status: 502, body: '{}' };
            try {
                const response = await handle(frame.envelope);
                const body = await response.text();
                if (body.length < 32768) {
                    reply = { ...reply, status: response.status, body, version: response.headers.get('X-YASB-Checkout-Version') };
                }
            } catch {
                // In-flight requests can be retried by the original caller using the same operation reference.
            } finally {
                incoming--;
            }
            if (ws.readyState === WebSocket.OPEN) ws.send(JSON.stringify(reply));
        });
    }

    if (connect) {
        const address = configuredUrl(connect, 'wss:');
        if (address.pathname !== '/bridge') throw new Error('Gateway bridge path is required');
        const agent = proxyAgent(proxy);
        function dial() {
            if (closed) return;
            const ws = new WebSocket(address, { agent, ca, headers: { Authorization: authorization },
                maxPayload: 65536, perMessageDeflate: false, handshakeTimeout: 4000 });
            opening = ws;
            ws.once('open', () => attach(ws));
            ws.once('error', () => ws.terminate());
            ws.once('close', () => {
                if (!closed) reconnect = setTimeout(dial, 1000).unref();
            });
        }
        dial();
    } else {
        server.on('upgrade', (request, connection, head) => {
            const provided = Buffer.from(request.headers.authorization ?? '');
            const expected = Buffer.from(authorization);
            const authenticated = provided.length === expected.length && timingSafeEqual(provided, expected);
            if (request.url !== '/bridge' || !authenticated || socket) {
                connection.end('HTTP/1.1 403 Forbidden\r\nConnection: close\r\n\r\n');
                return;
            }
            listener.handleUpgrade(request, connection, head, attach);
        });
    }

    return {
        connected: () => socket?.readyState === WebSocket.OPEN,
        call(envelope) {
            if (socket?.readyState !== WebSocket.OPEN || pending.size >= maxInFlight) throw new Error('Gateway tunnel unavailable');
            return new Promise((resolve, reject) => {
                const id = randomUUID();
                const timer = setTimeout(() => {
                    pending.delete(id);
                    reject(new Error('Gateway response timed out'));
                }, timeoutMs).unref();
                pending.set(id, { resolve, reject, timer });
                socket.send(JSON.stringify({ type: 'call', id, envelope }));
            });
        },
        close() {
            closed = true;
            clearTimeout(reconnect);
            (socket ?? opening)?.terminate();
            listener.close();
        },
    };
}
