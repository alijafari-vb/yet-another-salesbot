import assert from 'node:assert/strict';
import { once } from 'node:events';
import http from 'node:http';
import net from 'node:net';

const user = 'fixture';
const password = 'private-test-route';

export async function testProxy(type, port) {
    const sockets = new Set();
    let offline = false;
    let attempts = 0;
    let connections = 0;
    const target = '127.0.0.1';
    const server = type === 'http' ? http.createServer((_, response) => response.writeHead(405).end()) : net.createServer();
    const track = socket => {
        if (offline) {
            socket.destroy();
            return socket;
        }
        sockets.add(socket);
        socket.on('error', () => socket.destroy());
        socket.on('close', () => sockets.delete(socket));
        return socket;
    };
    server.on('connection', track);

    function relay(client, welcome, head = Buffer.alloc(0)) {
        const upstream = track(net.connect({ host: target, port }, () => {
            connections++;
            client.write(welcome);
            if (head.length) upstream.write(head);
            client.pipe(upstream);
            upstream.pipe(client);
        }));
        client.on('close', () => upstream.destroy());
        upstream.on('close', () => client.destroy());
    }

    if (type === 'http') {
        server.on('connect', (request, socket, head) => {
            attempts++;
            const proof = 'Basic ' + Buffer.from(user + ':' + password).toString('base64');
            if (request.headers['proxy-authorization'] !== proof || request.url !== target + ':' + port) {
                socket.end('HTTP/1.1 407 Proxy Authentication Required\r\nConnection: close\r\n\r\n');
                return;
            }
            relay(socket, 'HTTP/1.1 200 Connection Established\r\n\r\n', head);
        });
    } else {
        server.on('connection', socket => {
            let buffer = Buffer.alloc(0);
            let phase = 'methods';
            const consume = chunk => {
                buffer = Buffer.concat([buffer, chunk]);
                if (phase === 'methods' && buffer.length >= 2 && buffer.length >= 2 + buffer[1]) {
                    if (buffer[0] !== 5 || !buffer.subarray(2, 2 + buffer[1]).includes(2)) return socket.end(Buffer.from([5, 255]));
                    buffer = buffer.subarray(2 + buffer[1]);
                    phase = 'auth';
                    socket.write(Buffer.from([5, 2]));
                }
                if (phase === 'auth' && buffer.length >= 2 && buffer.length > 2 + buffer[1]) {
                    const passwordAt = 2 + buffer[1];
                    const size = passwordAt + 1 + buffer[passwordAt];
                    if (buffer.length < size) return;
                    attempts++;
                    if (buffer[0] !== 1 || buffer.subarray(2, passwordAt).toString() !== user
                        || buffer.subarray(passwordAt + 1, size).toString() !== password) return socket.end(Buffer.from([1, 1]));
                    buffer = buffer.subarray(size);
                    phase = 'connect';
                    socket.write(Buffer.from([1, 0]));
                }
                if (phase === 'connect' && buffer.length >= 10) {
                    const requested = Buffer.from([5, 1, 0, 1, 127, 0, 0, 1, port >> 8, port & 255]);
                    if (!buffer.subarray(0, 10).equals(requested)) return socket.end(Buffer.from([5, 2, 0, 1, 0, 0, 0, 0, 0, 0]));
                    socket.off('data', consume);
                    relay(socket, Buffer.from([5, 0, 0, 1, 127, 0, 0, 1, 0, 0]), buffer.subarray(10));
                }
            };
            socket.on('data', consume);
        });
    }

    server.listen(0, target);
    await once(server, 'listening');
    assert.ok(server.address().port > 0);
    return {
        url: (value = password) => `${type === 'http' ? 'http' : 'socks5h'}://${user}:${value}@${target}:${server.address().port}`,
        counters: () => ({ attempts, connections }),
        disconnect() {
            offline = true;
            for (const socket of sockets) socket.destroy();
        },
        restore() { offline = false; },
        close: () => { for (const socket of sockets) socket.destroy(); server.close(); },
    };
}
