const assert = require('node:assert/strict');
const { copyFile, mkdtemp, rm, writeFile } = require('node:fs/promises');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
const { pathToFileURL } = require('node:url');
const { after, before, beforeEach, test } = require('node:test');

const source = join(__dirname, '../../app/assets/v1.3.5');
const storage = new Map();
const calls = [];
const gates = [];
const steps = [];
const authError = { status: false, msg: 'Token invalid or expired' };
const denied = { status: false, msg: 'Denied', obj: { code: 'permission_denied', order_id: 'order-fixture' } };
const success = { status: true, obj: { id: 'fixture' } };
const forceJoin = 'برای ادامه در کانال‌های الزامی عضو شوید.';
const initialSession = 'existing-fixture-token';
const refreshedSession = 'refreshed-fixture-token';

let directory;
let api;
let state;
let onTokenSet;

function respond(status, body) {
    return () => Response.json(body, { status });
}

function permitLogin() {
    return respond(200, { status: true, token: refreshedSession });
}

function trace() {
    return calls.map(call => [call.endpoint, call.method, call.token]);
}

function assertApiError(action, expected) {
    return assert.rejects(action, error => {
        assert.ok(error instanceof api.ApiError);
        for (const [key, value] of Object.entries(expected)) assert.deepEqual(error[key], value, key);
        return true;
    });
}

before(async () => {
    directory = await mkdtemp(join(tmpdir(), 'yasb-exp-002-'));
    await Promise.all([
        copyFile(join(source, 'api.js'), join(directory, 'api.js')),
        copyFile(join(source, 'state.js'), join(directory, 'state.js')),
        writeFile(join(directory, 'package.json'), '{"type":"module"}'),
        writeFile(join(directory, 'telegram.js'), [
            'export const waitForSDK = async () => true;',
            'export const waitForInitData = async () => "synthetic-init-data";',
            'export const getInitData = () => "";',
            'export const diagnostics = () => ({});',
        ].join('\n')),
    ]);
    global.window = { __handleForceJoinGate: error => gates.push(error) };
    Object.defineProperty(global, 'sessionStorage', {
        configurable: true,
        value: {
            getItem: key => storage.get(key) ?? null,
            setItem: (key, value) => {
                storage.set(key, value);
                onTokenSet?.(value);
            },
            removeItem: key => storage.delete(key),
        },
    });
    [api, state] = await Promise.all(['api.js', 'state.js'].map(file => import(pathToFileURL(join(directory, file)))));
    global.fetch = async (target, options) => {
        const url = new URL(target, 'https://fixture.invalid');
        const endpoint = url.searchParams.get('actions') ?? url.pathname.split('/').pop();
        calls.push({
            endpoint,
            method: options.method ?? 'GET',
            token: options.headers.Authorization ?? null,
            body: options.body,
            orderId: url.searchParams.get('order_id'),
        });
        const step = steps.shift();
        assert.ok(step, `Unexpected dispatch: ${endpoint}`);
        return step(options);
    };
});

after(async () => {
    if (directory) await rm(directory, { recursive: true, force: true });
});

beforeEach(() => {
    storage.clear();
    calls.length = 0;
    gates.length = 0;
    steps.length = 0;
    onTokenSet = null;
    state.setToken(initialSession);
});

test('403 preserves the session and error envelope for JSON, multipart and Blob', async t => {
    const transports = [
        ['JSON', 'purchase', 'POST', () => api.call('purchase', { method: 'POST' })],
        ['multipart', 'ticket_reply', 'POST', () => api.callForm('ticket_reply', { t: 'ticket-fixture' })],
        ['Blob', 'ticket_media', 'GET', () => api.callBlob('ticket_media', { params: { id: 1 } })],
    ];

    for (const [label, endpoint, method, send] of transports) {
        await t.test(label, async () => {
            calls.length = 0;
            steps.push(respond(403, denied));
            await assertApiError(send, { status: 403, message: 'Denied', data: denied });
            assert.deepEqual(trace(), [[endpoint, method, `Bearer ${initialSession}`]]);
            assert.equal(state.getToken(), initialSession);
            assert.deepEqual(gates, []);
        });
    }
});

test('legacy membership 403 opens the Force Join screen without verification or replay', async () => {
    const gate = { status: false, msg: forceJoin };
    steps.push(respond(403, gate));
    await assertApiError(() => api.callForm('ticket_create'), { status: 403, code: 'FORCE_JOIN', data: gate });
    assert.equal(gates.length, 1);
    assert.deepEqual(gates[0].data, gate);
    assert.deepEqual(trace(), [['ticket_create', 'POST', `Bearer ${initialSession}`]]);
    assert.equal(state.getToken(), initialSession);
});

test('structured Force Join denial preserves channel links and the token', async () => {
    const gate = { status: false, gate: 'force_join', msg: 'Join first', channels: [{ title: 'Fixture channel' }] };
    steps.push(respond(403, gate));
    await assertApiError(() => api.callBlob('ticket_media'), { status: 403, code: 'FORCE_JOIN', data: gate });
    assert.deepEqual(gates.map(error => error.data), [gate]);
    assert.deepEqual(trace(), [['ticket_media', 'GET', `Bearer ${initialSession}`]]);
    assert.equal(state.getToken(), initialSession);
});

test('a safe GET retries exactly once on HTTP 401 with the refreshed token', async () => {
    steps.push(respond(401, authError), permitLogin(), respond(200, success));
    assert.deepEqual(await api.call('ticket_departments'), success);
    assert.deepEqual(trace(), [
        ['ticket_departments', 'GET', `Bearer ${initialSession}`],
        ['verify.php', 'POST', null],
        ['ticket_departments', 'GET', `Bearer ${refreshedSession}`],
    ]);
});

test('Force Join from a 401 refresh opens the gate and prevents even the safe read retry', async () => {
    const gate = { status: false, gate: 'force_join', msg: 'Join first', channels: [{ title: 'Fixture channel' }] };
    steps.push(respond(401, authError), respond(200, gate));
    await assertApiError(() => api.call('ticket_departments'), { code: 'FORCE_JOIN', data: gate });
    assert.deepEqual(calls.map(call => call.endpoint), ['ticket_departments', 'verify.php']);
    assert.deepEqual(gates.map(error => error.data), [gate]);
});

test('a 401 from a private Blob read does not retarget it to a concurrent session', async () => {
    steps.push(() => {
        state.setToken('replacement-session');
        return Response.json(authError, { status: 401 });
    });
    await assertApiError(() => api.callBlob('ticket_media', { params: { id: 1 } }), { code: 'SESSION_CHANGED' });
    assert.deepEqual(trace(), [['ticket_media', 'GET', `Bearer ${initialSession}`]]);
    assert.equal(state.getToken(), 'replacement-session');
});

test('a normal 401 refresh retries a private Blob read with its own issued token', async () => {
    steps.push(respond(401, authError), permitLogin(),
        () => new Response(new Blob(['fixture image'], { type: 'image/png' })));
    const blob = await api.callBlob('ticket_media', { params: { id: 1 } });
    assert.equal(blob.type, 'image/png');
    assert.equal(await blob.text(), 'fixture image');
    assert.deepEqual(trace(), [
        ['ticket_media', 'GET', `Bearer ${initialSession}`],
        ['verify.php', 'POST', null],
        ['ticket_media', 'GET', `Bearer ${refreshedSession}`],
    ]);
});

test('a replacement during refresh prevents dispatch of the old read and survives verification', async () => {
    steps.push(respond(401, authError), () => {
        state.setToken('replacement-session');
        return permitLogin()();
    });
    await assertApiError(() => api.call('ticket_departments'), { code: 'SESSION_CHANGED' });
    assert.deepEqual(calls.map(call => call.endpoint), ['ticket_departments', 'verify.php']);
    assert.equal(state.getToken(), 'replacement-session');
});

test('a session replacement during initial authentication stops both JSON and multipart intents', async () => {
    const body = { order_id: 'order-fixture', operation_id: 'operation-fixture' };
    const transports = [
        () => api.call('purchase', { method: 'POST', body }),
        () => api.callForm('payment_reset', body),
    ];
    for (const send of transports) {
        state.clearToken();
        calls.length = 0;
        steps.push(() => {
            state.setToken('replacement-session');
            return permitLogin()();
        });
        await assertApiError(send, { code: 'SESSION_CHANGED', requestContext: body });
        assert.deepEqual(trace(), [['verify.php', 'POST', null]]);
        assert.equal(state.getToken(), 'replacement-session');
    }
});

test('the first dispatch rechecks the issued token after asynchronous authentication', async () => {
    state.clearToken();
    onTokenSet = token => {
        if (token === refreshedSession) queueMicrotask(() => state.setToken('replacement-session'));
    };
    steps.push(permitLogin());
    await assertApiError(() => api.call('purchase', { method: 'POST' }), { code: 'SESSION_CHANGED' });
    assert.deepEqual(calls.map(call => call.endpoint), ['verify.php']);
    assert.equal(state.getToken(), 'replacement-session');
});

test('logout while a 401 refresh is in flight leaves the session empty and stops the retry', async () => {
    steps.push(respond(401, authError), () => {
        assert.equal(state.getToken(), initialSession);
        state.clearToken();
        return permitLogin()();
    });
    await assertApiError(() => api.call('ticket_departments'), { code: 'SESSION_CHANGED' });
    assert.deepEqual(calls.map(call => call.endpoint), ['ticket_departments', 'verify.php']);
    assert.equal(state.getToken(), '');
});

test('explicit verification cannot restore a session cleared while authentication is in flight', async () => {
    steps.push(() => {
        state.clearToken();
        return permitLogin()();
    });
    await assertApiError(() => api.verify(), { code: 'SESSION_CHANGED' });
    assert.deepEqual(calls.map(call => call.endpoint), ['verify.php']);
    assert.equal(state.getToken(), '');
});

test('a Force Join gate from a replaced session is discarded', async () => {
    state.clearToken();
    steps.push(() => {
        state.setToken('replacement-session');
        return respond(200, { status: false, gate: 'force_join', msg: 'Join first' })();
    });
    await assertApiError(() => api.call('purchase', { method: 'POST' }), { code: 'SESSION_CHANGED' });
    assert.deepEqual(calls.map(call => call.endpoint), ['verify.php']);
    assert.deepEqual(gates, []);
    assert.equal(state.getToken(), 'replacement-session');
});

test('second 401 from a safe read is terminal', async () => {
    steps.push(respond(401, authError), permitLogin(), respond(401, authError));
    await assertApiError(() => api.call('ticket_departments'), { status: 401, data: authError });
    assert.deepEqual(calls.map(call => call.endpoint), ['ticket_departments', 'verify.php', 'ticket_departments']);
    assert.equal(state.getToken(), '');
});

test('retry false preserves a single dispatch for a safe read', async () => {
    steps.push(respond(401, authError));
    await assertApiError(() => api.call('ticket_departments', { retry: false }), { status: 401, data: authError });
    assert.deepEqual(calls.map(call => call.endpoint), ['ticket_departments']);
});

test('401 does not re-dispatch JSON and multipart, and an older reply cannot clear a newer token', async () => {
    const fields = { operation_id: 'existing-operation', order_id: 'order-fixture' };
    steps.push(respond(401, authError));
    await assertApiError(() => api.call('purchase', { method: 'POST', body: fields }), {
        status: 401, data: authError, requestContext: fields,
    });
    assert.equal(state.getToken(), '');
    assert.deepEqual(JSON.parse(calls[0].body), { actions: 'purchase', ...fields });

    state.setToken(initialSession);
    steps.push(() => {
        state.setToken('concurrent-token');
        return Response.json(authError, { status: 401 });
    });
    await assertApiError(() => api.callForm('payment_reset', fields), {
        status: 401, data: authError, requestContext: fields,
    });
    assert.equal(calls[1].body.get('order_id'), 'order-fixture');
    assert.deepEqual(calls.map(call => call.endpoint), ['purchase', 'payment_reset']);
    assert.equal(state.getToken(), 'concurrent-token');
});

test('unknown GET, mutating GET, and changed query action fail closed after 401', async () => {
    for (const action of ['unknown_action', 'ticket_thread', 'user_info', 'services']) {
        state.setToken(initialSession);
        steps.push(respond(401, authError));
        await assertApiError(() => api.call(action), { status: 401, data: authError });
    }
    state.setToken(initialSession);
    steps.push(respond(401, authError));
    await assertApiError(() => api.call('ticket_departments', { params: { actions: 'ticket_thread' } }), { status: 401 });
    assert.deepEqual(calls.map(call => call.endpoint), ['unknown_action', 'ticket_thread', 'user_info', 'services', 'ticket_thread']);
});

test('payment status recovery continues on the next caller-scheduled poll with the original order', async () => {
    const params = { order_id: 'order-fixture' };
    steps.push(respond(401, authError));
    await assertApiError(() => api.call('payment_status', { params }), { status: 401, requestContext: params });
    assert.deepEqual(calls.map(call => call.endpoint), ['payment_status']);

    const pending = { status: true, obj: { payment_status: 'pending', ...params } };
    steps.push(permitLogin(), respond(200, pending));
    assert.deepEqual(await api.call('payment_status', { params }), pending);
    assert.deepEqual(calls.filter(call => call.endpoint === 'payment_status').map(call => call.orderId),
        ['order-fixture', 'order-fixture']);
    assert.deepEqual(trace(), [
        ['payment_status', 'GET', `Bearer ${initialSession}`],
        ['verify.php', 'POST', null],
        ['payment_status', 'GET', `Bearer ${refreshedSession}`],
    ]);
});

test('timeout, network, malformed, interrupted and unknown mutation responses cannot replay', async () => {
    const body = { operation_id: 'existing-operation' };
    const scenarios = [
        ['TIMEOUT', 0, ({ signal }) => new Promise((_, reject) => {
            signal.addEventListener('abort', () => reject(signal.reason), { once: true });
        })],
        ['NETWORK', 0, () => { throw new TypeError('Fixture disconnected'); }],
        ['BAD_JSON', 200, () => new Response('<html>truncated</html>')],
        ['EMPTY_BODY', 200, () => new Response('')],
        ['NETWORK', 200, () => ({
            status: 200, ok: true, text: async () => { throw new TypeError('Fixture interrupted body'); },
        })],
        [null, 503, respond(503, { status: false, msg: 'Unknown outcome', obj: body })],
    ];
    for (const [code, status, step] of scenarios) {
        steps.push(step);
        const first = calls.length;
        await assertApiError(() => api.call('purchase', { method: 'POST', body, timeoutMs: 5 }), {
            code, status, requestContext: body,
        });
        assert.equal(calls.length, first + 1);
        assert.equal(JSON.parse(calls[first].body).operation_id, body.operation_id);
        assert.equal(state.getToken(), initialSession);
    }
});

test('missing token authenticates before sending each transport once', async () => {
    const transports = [
        ['purchase', 'POST', respond(200, success), () => api.call('purchase', { method: 'POST' })],
        ['ticket_reply', 'POST', respond(200, success), () => api.callForm('ticket_reply')],
        ['ticket_media', 'GET', () => new Response(new Blob(['fixture'])), () => api.callBlob('ticket_media')],
    ];
    for (const [endpoint, method, result, send] of transports) {
        state.clearToken();
        calls.length = 0;
        steps.push(permitLogin(), result);
        await send();
        assert.deepEqual(trace(), [
            ['verify.php', 'POST', null],
            [endpoint, method, `Bearer ${refreshedSession}`],
        ]);
    }
});

test('a Force Join authentication response blocks the first mutation and keeps channel information', async () => {
    state.clearToken();
    const gate = { status: false, gate: 'force_join', msg: 'Join first', channels: [{ title: 'Fixture channel' }] };
    steps.push(respond(200, gate));
    await assertApiError(() => api.call('purchase', { method: 'POST' }), { code: 'FORCE_JOIN', data: gate });
    assert.deepEqual(calls.map(call => call.endpoint), ['verify.php']);
    assert.deepEqual(gates.map(error => error.data), [gate]);
});

test('normal JSON responses, application errors and multipart file payloads retain their shapes', async () => {
    steps.push(respond(200, success), respond(200, denied), respond(200, success), () => new Response(null, { status: 204 }));
    assert.deepEqual(await api.call('ticket_departments', { params: null }), success);
    await assertApiError(() => api.call('ticket_departments'), { status: 200, data: denied });
    const file = new Blob(['fixture attachment'], { type: 'text/plain' });
    assert.deepEqual(await api.callForm('ticket_reply', { t: 'ticket-fixture' }, [file]), success);
    assert.equal(calls[2].body.get('t'), 'ticket-fixture');
    assert.equal(await calls[2].body.get('media[]').text(), 'fixture attachment');
    assert.deepEqual(await api.callForm('ticket_close'), { status: true, obj: null });
});
