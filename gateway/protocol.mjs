const bytes = new TextEncoder();
const hex = /^[0-9a-f]{64}$/;
const routeName = /^[a-z][a-z0-9-]{0,63}$/;
const packetLimit = kind => ['seller-receipt', 'chat-receipt'].includes(kind) ? 1470000 : kind === 'telegram-update' ? 132000 : 24000;
const toBytes = value => Uint8Array.from(value.match(/../g), octet => parseInt(octet, 16));

async function signingKey(secret, usages) {
    if (!hex.test(secret)) throw new Error('Invalid gateway key');
    return crypto.subtle.importKey('raw', toBytes(secret), { name: 'HMAC', hash: 'SHA-256' }, false, usages);
}

function authenticatedBytes(peer, destination, packet) {
    return bytes.encode(['yasb-gateway-v1', destination, peer, packet].join('\n'));
}

export async function seal(peer, destination, kind, channel, data) {
    const packet = JSON.stringify({ version: 1, time: Math.floor(Date.now() / 1000), nonce: crypto.randomUUID(), kind, channel, data });
    if (bytes.encode(packet).byteLength > packetLimit(kind)) {
        throw new Error('Gateway packet too large');
    }
    const key = await signingKey(peer.key, ['sign']);
    const signature = await crypto.subtle.sign('HMAC', key, authenticatedBytes(peer.name, destination, packet));
    const mac = Array.from(new Uint8Array(signature), byte => byte.toString(16).padStart(2, '0')).join('');
    return { peer: peer.name, packet, mac };
}

export async function open(peer, destination, envelope) {
    if (!envelope || envelope.peer !== peer.name || typeof envelope.packet !== 'string' || bytes.encode(envelope.packet).byteLength > packetLimit('seller-receipt')
        || typeof envelope.mac !== 'string' || !hex.test(envelope.mac)) throw new Error('Invalid envelope');
    const key = await signingKey(peer.key, ['verify']);
    if (!await crypto.subtle.verify('HMAC', key, toBytes(envelope.mac),
        authenticatedBytes(peer.name, destination, envelope.packet))) throw new Error('Invalid signature');
    const packet = JSON.parse(envelope.packet);
    if (packet.version !== 1 || !Number.isInteger(packet.time) || Math.abs(Date.now() / 1000 - packet.time) > 61
        || bytes.encode(envelope.packet).byteLength > packetLimit(packet.kind)
        || !routeName.test(packet.channel) || !/^[0-9a-f-]{36}$/.test(packet.nonce ?? '')) throw new Error('Invalid packet');
    return packet;
}

export async function webhookSecretMatches(peer, expected, provided) {
    if (typeof expected !== 'string' || !expected || !provided || provided.length > 256) return false;
    const key = await signingKey(peer.key, ['sign', 'verify']);
    const tag = await crypto.subtle.sign('HMAC', key, bytes.encode('yasb-telegram-webhook\n' + expected));
    return crypto.subtle.verify('HMAC', key, tag, bytes.encode('yasb-telegram-webhook\n' + provided));
}

export async function webhookTagMatches(peer, tag, provided) {
    if (typeof tag !== 'string' || !hex.test(tag) || !provided || provided.length > 256) return false;
    const key = await signingKey(peer.key, ['sign', 'verify']);
    return crypto.subtle.verify('HMAC', key, toBytes(tag), bytes.encode('yasb-telegram-webhook\n' + provided));
}

export async function readJson(request, limit = 32768) {
    const reader = request.body?.getReader();
    if (!reader) throw new Error('Missing body');
    const decoder = new TextDecoder('utf-8', { fatal: true, ignoreBOM: false });
    let text = '';
    let size = 0;
    while (true) {
        const { done, value } = await reader.read();
        if (done) break;
        size += value.byteLength;
        if (size > limit) {
            void reader.cancel();
            throw new Error('Body too large');
        }
        text += decoder.decode(value, { stream: true });
    }
    const result = JSON.parse(text + decoder.decode());
    if (result === null || typeof result !== 'object' || Array.isArray(result)) throw new Error('Invalid body');
    return result;
}

export function configuredUrl(value, protocol = 'https:') {
    const url = new URL(value);
    if (url.protocol !== protocol || url.username || url.password || url.search || url.hash) {
        throw new Error('Invalid gateway transport destination');
    }
    return url;
}
