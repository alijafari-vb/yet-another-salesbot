const assert = require('node:assert/strict');
const { copyFile, mkdir, mkdtemp, rm, writeFile } = require('node:fs/promises');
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
const fixtureOrigin = 'https://fixture.invalid';
const downloadGrant = '73421.2000000000.' + 'a'.repeat(32);

let directory;
let api;
let state;
let appState;
let download;
let onTokenSet;
let denyStorage;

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
    const downloadDirectory = join(directory, 'download');
    await mkdir(downloadDirectory);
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
        ...['download.js', 'telegram.js', 'utils.js'].map(file => copyFile(join(source, file), join(downloadDirectory, file))),
    ]);
    global.window = { __handleForceJoinGate: error => gates.push(error) };
    global.location = { origin: fixtureOrigin };
    Object.defineProperty(global, 'sessionStorage', {
        configurable: true,
        value: {
            getItem: key => {
                if (denyStorage) throw new DOMException('Fixture storage disabled', 'SecurityError');
                return storage.get(key) ?? null;
            },
            setItem: (key, value) => {
                if (denyStorage) throw new DOMException('Fixture storage disabled', 'SecurityError');
                storage.set(key, value);
                onTokenSet?.(value);
            },
            removeItem: key => {
                if (denyStorage) throw new DOMException('Fixture storage disabled', 'SecurityError');
                storage.delete(key);
            },
        },
    });
    const appStateUrl = pathToFileURL(join(directory, 'state.js'));
    appStateUrl.search = '?v=0.0.52';
    [api, state, appState] = await Promise.all([
        import(pathToFileURL(join(directory, 'api.js'))),
        import(pathToFileURL(join(directory, 'state.js'))),
        import(appStateUrl),
    ]);
    download = await import(pathToFileURL(join(downloadDirectory, 'download.js')));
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
    delete global.location;
    if (directory) await rm(directory, { recursive: true, force: true });
});

beforeEach(() => {
    storage.clear();
    calls.length = 0;
    gates.length = 0;
    steps.length = 0;
    onTokenSet = null;
    denyStorage = false;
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
        code: 'SESSION_CHANGED', data: null, requestContext: fields,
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

test('the app state alias invalidates an empty session before verification can dispatch', async () => {
    assert.notEqual(appState, state);
    state.clearToken();
    steps.push(permitLogin());
    const result = api.verify();
    appState.clearToken();
    await assertApiError(result, { code: 'SESSION_CHANGED', data: null });
    assert.deepEqual(calls, []);
    assert.equal(state.getToken(), '');
});

test('an empty logout during the verification body read cannot restore the session', async () => {
    state.clearToken();
    steps.push(() => ({
        ok: true, status: 200, text: async () => {
            appState.clearToken();
            return JSON.stringify({ status: true, token: refreshedSession });
        },
    }));
    await assertApiError(api.verify(), { code: 'SESSION_CHANGED', data: null });
    assert.deepEqual(calls.map(call => call.endpoint), ['verify.php']);
    assert.equal(state.getToken(), '');
});

test('same-token ABA during refresh prevents replay of the original read', async () => {
    steps.push(respond(401, authError), () => {
        appState.setToken('temporary-session');
        appState.setToken(initialSession);
        return permitLogin()();
    });
    await assertApiError(api.call('ticket_departments'), { code: 'SESSION_CHANGED' });
    assert.deepEqual(calls.map(call => call.endpoint), ['ticket_departments', 'verify.php']);
    assert.equal(state.getToken(), initialSession);
});

test('a same-token refresh from the verifier allows the original bounded read', async () => {
    const before = appState.getSession();
    steps.push(respond(401, authError), respond(200, { status: true, token: initialSession }), respond(200, success));
    assert.deepEqual(await api.call('ticket_departments'), success);
    assert.deepEqual(trace(), [
        ['ticket_departments', 'GET', `Bearer ${initialSession}`],
        ['verify.php', 'POST', null],
        ['ticket_departments', 'GET', `Bearer ${initialSession}`],
    ]);
    assert.equal(appState.isCurrentSession(before), false);
});

test('late successful mutation headers are discarded without consuming or replaying the response', async () => {
    const body = { order_id: 'order-fixture', operation_id: 'existing-operation' };
    let consumed = false;
    steps.push(() => {
        appState.clearToken();
        appState.setToken(initialSession);
        return {
            ok: true, status: 200, text: async () => {
                consumed = true;
                return JSON.stringify(success);
            },
        };
    });
    await assertApiError(api.call('purchase', { method: 'POST', body }), {
        code: 'SESSION_CHANGED', data: null, requestContext: body,
    });
    assert.equal(consumed, false);
    assert.deepEqual(trace(), [['purchase', 'POST', `Bearer ${initialSession}`]]);
    assert.equal(JSON.parse(calls[0].body).operation_id, body.operation_id);
});

test('late JSON, multipart, gated and Blob bodies do not reach the new session', async t => {
    const gate = { status: false, gate: 'force_join', msg: 'Join first' };
    const ctx = { order_id: 'order-fixture' };
    const cases = [
        ['JSON', () => api.call('payment_status', { params: ctx }), 'text', JSON.stringify(success), 200],
        ['multipart', () => api.callForm('ticket_reply', ctx), 'text', JSON.stringify(success), 200],
        ['late gate', () => api.callBlob('ticket_media', { params: ctx }), 'text', JSON.stringify(gate), 403],
        ['successful Blob', () => api.callBlob('ticket_media', { params: ctx }), 'blob', new Blob(['fixture image']), 200],
    ];
    for (const [label, send, consume, result, status] of cases) {
        await t.test(label, async () => {
            calls.length = 0;
            steps.push(() => ({
                ok: status === 200, status, [consume]: async () => {
                    appState.setToken(initialSession);
                    return result;
                },
            }));
            await assertApiError(send(), { code: 'SESSION_CHANGED', data: null, requestContext: ctx });
            assert.equal(calls.length, 1);
            assert.deepEqual(gates, []);
        });
    }
});

test('a same-session auth install completes phone verification and invalidates older reads', async () => {
    let completeRead;
    steps.push(() => new Promise(resolve => { completeRead = resolve; }), permitLogin());
    const read = api.call('ticket_departments');
    assert.equal(await api.submitPhone('synthetic-contact-response'), refreshedSession);
    completeRead(Response.json(success));
    await assertApiError(read, { code: 'SESSION_CHANGED', data: null });
    assert.deepEqual(calls.map(call => call.endpoint), ['ticket_departments', 'phone.php']);
    assert.equal(appState.getToken(), refreshedSession);
});

test('the phone gate cannot dispatch a captured contact after invalidation', async () => {
    const session = appState.getSession();
    appState.clearToken();
    steps.push(permitLogin());
    await assertApiError(api.submitPhone('synthetic-contact-response', session), { code: 'SESSION_CHANGED' });
    assert.deepEqual(calls, []);
});

test('phone response after an ABA change cannot install a token', async () => {
    steps.push(() => ({
        ok: true, status: 200, text: async () => {
            appState.clearToken();
            appState.setToken(initialSession);
            return JSON.stringify({ status: true, token: refreshedSession });
        },
    }));
    await assertApiError(api.submitPhone('synthetic-contact-response'), { code: 'SESSION_CHANGED', data: null });
    assert.equal(state.getToken(), initialSession);
    assert.deepEqual(trace(), [['phone.php', 'POST', null]]);
});

test('download grant failures never return a URL or retry', async t => {
    const cases = [
        ['unavailable', respond(503, { status: false, msg: 'Download token unavailable' })],
        ['forbidden', respond(403, denied)],
        ['missing', respond(200, { status: true, obj: {} })],
        ['non-string', respond(200, { status: true, obj: { dl_token: [downloadGrant] } })],
        ['bearer-shaped response', respond(200, { status: true, obj: { dl_token: initialSession } })],
        ['initData-shaped response', respond(200, { status: true, obj: { dl_token: 'user=fixture&hash=synthetic' } })],
        ['trailing newline', respond(200, { status: true, obj: { dl_token: downloadGrant + '\n' } })],
        ['noncanonical identifier', respond(200, { status: true, obj: { dl_token: '0' + downloadGrant } })],
    ];
    for (const [label, step] of cases) {
        await t.test(label, async () => {
            calls.length = 0;
            steps.push(step);
            assert.equal(await api.configFileUrl('fixture-user', 0, '', 'file', 'order-fixture'), null);
            assert.deepEqual(trace(), [['config_dl_token', 'GET', `Bearer ${initialSession}`]]);
            assert.equal(state.getToken(), initialSession);
        });
    }
});

test('native URL contains the signed grant and exact download selection', async () => {
    steps.push(respond(200, { status: true, obj: { dl_token: downloadGrant, ttl: 300 } }));
    const url = new URL(await api.configFileUrl('fixture user&', 2, 'singbox', 'config', 'order-fixture'));
    assert.equal(url.origin, fixtureOrigin);
    assert.equal(url.pathname, '/api/miniapp.php');
    assert.deepEqual(Object.fromEntries(url.searchParams), {
        actions: 'config_file', username: 'fixture user&', i: '2', download_type: 'config',
        dl_token: downloadGrant, order_id: 'order-fixture', client_type: 'singbox',
    });
    assert.equal(url.href.includes(initialSession), false);
    assert.deepEqual(trace(), [['config_dl_token', 'GET', `Bearer ${initialSession}`]]);
});

test('even a correctly shaped bearer echoed by the endpoint cannot become a grant URL', async () => {
    state.setToken(downloadGrant);
    steps.push(respond(200, { status: true, obj: { dl_token: downloadGrant } }));
    assert.equal(await api.configFileUrl('fixture-user'), null);
    assert.deepEqual(trace(), [['config_dl_token', 'GET', `Bearer ${downloadGrant}`]]);
});

test('a late valid grant is discarded after session replacement, with order context', async () => {
    steps.push(() => ({
        ok: true, status: 200, text: async () => {
            appState.setToken('replacement-session');
            return JSON.stringify({ status: true, obj: { dl_token: downloadGrant } });
        },
    }));
    await assertApiError(api.configFileUrl('fixture-user', 0, '', 'config', 'order-fixture'), {
        code: 'SESSION_CHANGED', data: null, requestContext: { order_id: 'order-fixture' },
    });
    assert.deepEqual(trace(), [['config_dl_token', 'GET', `Bearer ${initialSession}`]]);
});

test('a direct storage replacement that can be observed discards the old result', async () => {
    steps.push(() => {
        sessionStorage.setItem('faoxima.token', 'replacement-session');
        return Response.json(success);
    });
    await assertApiError(api.call('ticket_departments'), { code: 'SESSION_CHANGED', data: null });
    assert.equal(appState.getToken(), 'replacement-session');
});

test('storage denial cannot preserve a stale session or start a protected request', async () => {
    const original = appState.getSession();
    denyStorage = true;
    appState.clearToken();
    steps.push(permitLogin());
    await assertApiError(api.call('purchase', { method: 'POST' }), { code: 'SESSION_UNAVAILABLE' });
    assert.deepEqual(calls.map(call => call.endpoint), ['verify.php']);
    denyStorage = false;
    assert.equal(storage.get('faoxima.token'), initialSession);
    assert.equal(state.getToken(), '');
    assert.equal(state.isCurrentSession(original), false);
    steps.push(permitLogin());
    assert.equal(await api.verify(), refreshedSession);
    assert.equal(appState.getToken(), refreshedSession);
});

test('the phone result is discarded when a replacement follows the token install', async () => {
    onTokenSet = token => {
        if (token === refreshedSession) queueMicrotask(() => appState.setToken('replacement-session'));
    };
    steps.push(permitLogin());
    await assertApiError(api.submitPhone('synthetic-contact-response'), { code: 'SESSION_CHANGED', data: null });
    assert.equal(state.getToken(), 'replacement-session');
});

test('a terminal 401 only clears its own session and drops a body completed after replacement', async () => {
    const body = { order_id: 'order-fixture', operation_id: 'existing-operation' };
    steps.push(() => ({
        ok: false, status: 401, text: async () => {
            assert.equal(appState.getToken(), '');
            appState.setToken('replacement-session');
            return JSON.stringify(authError);
        },
    }));
    await assertApiError(api.call('purchase', { method: 'POST', body }), {
        code: 'SESSION_CHANGED', data: null, requestContext: body,
    });
    assert.deepEqual(trace(), [['purchase', 'POST', `Bearer ${initialSession}`]]);
    assert.equal(state.getToken(), 'replacement-session');
});

function downloadFixture(t, { platform = 'android', nativeAvailable = true, nativeThrows = false,
    browserBlocked = false, anchorBlocked = false } = {}) {
    const activity = { native: [], browser: [], navigation: [], clicks: [], revoked: [], toasts: [], copied: [] };
    const attached = new Set();
    const localUrl = `blob:${fixtureOrigin}/owned-fixture`;
    const browserLocation = { origin: fixtureOrigin };
    Object.defineProperty(browserLocation, 'href', {
        set(value) {
            if (browserBlocked) throw Error('Fixture navigation blocked');
            activity.navigation.push(value);
        },
    });
    const webApp = {
        platform, isVersionAtLeast: () => nativeAvailable,
        downloadFile(options, callback) {
            activity.native.push({ options, callback });
            if (nativeThrows) throw Error('Fixture native outcome unknown');
        },
    };
    t.mock.property(global, 'window', {
        Telegram: { WebApp: webApp }, location: browserLocation,
        open(url) {
            activity.browser.push(url);
            return browserBlocked ? null : {};
        },
    });
    const document = {
        createElement(tag) {
            return {
                tag, style: {}, remove() { attached.delete(this); },
                click() {
                    if (anchorBlocked) throw Error('Fixture anchor blocked');
                    activity.clicks.push([this.href, this.download]);
                },
                select() { activity.copied.push(this.value); },
            };
        },
        getElementById() {
            return { appendChild(element) { activity.toasts.push([element.className, element.textContent]); } };
        },
        body: {
            appendChild(element) { attached.add(element); },
            removeChild(element) { attached.delete(element); },
        },
        execCommand(command) { return command === 'copy'; },
    };
    Object.defineProperty(global, 'document', { configurable: true, value: document });
    t.after(() => { delete global.document; });
    const createUrl = t.mock.method(URL, 'createObjectURL', () => localUrl);
    t.mock.method(URL, 'revokeObjectURL', url => activity.revoked.push(url));
    t.mock.timers.enable({ apis: ['setTimeout'] });
    return { activity, attached, localUrl, createUrl, webApp };
}

test('download URL validation rejects unsupported and ambiguous forms before any handoff', async t => {
    const { activity } = downloadFixture(t);
    for (const input of [
        'javascript:void(0)', 'data:text/plain,fixture', 'file:///fixture.conf', 'mailto:fixture@example.invalid',
        '//example.invalid/file', 'https:example.invalid/file', 'https://', 'https://user@example.invalid/file',
        'https://example.invalid\\file', 'https://example.invalid/fi\nle', 'blob:null/fixture',
        'blob:https://elsewhere.invalid/fixture',
    ]) {
        const result = download.downloadFromUrl(input, 'fixture.conf');
        activity.native.at(-1)?.callback(true);
        assert.equal(await result, false, JSON.stringify(input));
    }
    assert.deepEqual([activity.native, activity.browser, activity.navigation, activity.clicks], [[], [], [], []]);
    assert.ok(activity.toasts.every(([kind]) => kind === 'toast is-error'));
});

test('native SDK acceptance hands off exactly once', async t => {
    const { activity } = downloadFixture(t);
    const url = `${fixtureOrigin}/file.conf?file=1`;
    const result = download.downloadFromUrl(url, 'fixture.conf');
    assert.deepEqual(activity.native[0].options, { url, file_name: 'fixture.conf' });
    activity.native[0].callback(true);
    assert.equal(await result, true);
    assert.equal(activity.native.length, 1);
    assert.deepEqual([activity.browser, activity.navigation, activity.clicks], [[], [], []]);
    assert.equal(activity.toasts[0][0], 'toast is-success');
});

test('native decline leaves the browser idle and permits an explicit retry', async t => {
    const { activity } = downloadFixture(t);
    const url = `${fixtureOrigin}/file.conf`;
    const first = download.downloadFromUrl(url, 'fixture.conf');
    activity.native[0].callback(false);
    assert.equal(await first, false);
    assert.deepEqual([activity.browser, activity.navigation, activity.clicks, activity.toasts], [[], [], [], []]);
    const retry = download.downloadFromUrl(url, 'fixture.conf');
    activity.native[1].callback(true);
    assert.equal(await retry, true);
    assert.equal(activity.native.length, 2);
});

test('ambiguous native timeout discards late callbacks and offers retry without opening a second path', async t => {
    const { activity } = downloadFixture(t);
    const result = download.downloadFromUrl(`${fixtureOrigin}/file.conf`, 'fixture.conf');
    t.mock.timers.tick(15000);
    assert.equal(await result, false);
    activity.native[0].callback(true);
    assert.deepEqual([activity.browser, activity.navigation, activity.clicks], [[], [], []]);
    assert.equal(activity.toasts.length, 1);
    assert.match(activity.toasts[0][1], /دوباره/);
});

test('an exception during native handoff reports failure without opening a browser', async t => {
    const { activity } = downloadFixture(t, { nativeThrows: true });
    assert.equal(await download.downloadFromUrl(`${fixtureOrigin}/file.conf`, 'fixture.conf'), false);
    assert.equal(activity.native.length, 1);
    assert.deepEqual([activity.browser, activity.navigation, activity.clicks], [[], [], []]);
    assert.equal(activity.toasts[0][0], 'toast is-error');
});

test('unsupported Telegram versions use the browser handoff once', async t => {
    const { activity, webApp } = downloadFixture(t, { nativeAvailable: false });
    // Older versions still expose downloadFile, which throws before dispatch.
    const native = t.mock.method(webApp, 'downloadFile', () => { throw Error('WebAppMethodUnsupported'); });
    const url = `${fixtureOrigin}/file.conf`;
    assert.equal(await download.downloadFromUrl(url, 'fixture.conf'), true);
    assert.deepEqual(activity.browser, [url]);
    assert.equal(native.mock.calls.length, 0);
    assert.deepEqual(activity.navigation, []);
    assert.equal(activity.toasts[0][0], 'toast is-success');
});

test('a legacy HTTP file uses only the browser path, even inside Telegram', async t => {
    const { activity } = downloadFixture(t);
    const url = 'http://example.invalid/file.conf?format=legacy';
    const result = download.downloadFromUrl(url, 'fixture.conf');
    if (activity.native.length) activity.native[0].callback(true);
    assert.equal(await result, true);
    assert.deepEqual(activity.browser, [url]);
    assert.deepEqual([activity.native, activity.navigation, activity.clicks], [[], [], []]);
});

test('a failed browser opener produces no success toast', async t => {
    const { activity } = downloadFixture(t, { platform: 'web', browserBlocked: true });
    const url = `${fixtureOrigin}/file.conf`;
    assert.equal(await download.downloadFromUrl(url, 'fixture.conf'), false);
    assert.deepEqual(activity.browser, [url]);
    assert.deepEqual(activity.toasts.map(([kind]) => kind), ['toast is-error']);
});

test('same-origin Blob URLs use one browser anchor and keep caller ownership', async t => {
    const { activity, attached } = downloadFixture(t);
    const url = `blob:${fixtureOrigin}/caller-fixture`;
    const result = download.downloadFromUrl(url, 'fixture.conf');
    if (activity.native.length) activity.native[0].callback(true);
    assert.equal(await result, true);
    assert.deepEqual(activity.clicks, [[url, 'fixture.conf']]);
    assert.deepEqual([activity.native, activity.browser, activity.revoked], [[], [], []]);
    assert.equal(attached.size, 0);
});

test('a generated Blob goes straight to one browser anchor and revokes its object URL', async t => {
    const { activity, attached, localUrl, createUrl } = downloadFixture(t);
    const blob = new Blob(['fixture content']);
    const result = download.downloadBlob(blob, 'fixture.conf');
    if (activity.native.length) activity.native[0].callback(true);
    assert.equal(await result, true);
    assert.equal(createUrl.mock.calls.length, 1);
    assert.deepEqual(activity.clicks, [[localUrl, 'fixture.conf']]);
    assert.deepEqual([activity.native, activity.browser, activity.revoked], [[], [], []]);
    assert.equal(attached.size, 0);
    t.mock.timers.tick(4000);
    assert.deepEqual(activity.revoked, [localUrl]);
});

test('a failed local anchor is removed and revoked before the clipboard fallback', async t => {
    const { activity, attached, localUrl, createUrl } = downloadFixture(t, { platform: 'web', anchorBlocked: true });
    const text = 'fixture content';
    assert.equal(await download.downloadBlob(new Blob([text]), 'fixture.conf', { fallbackText: text }), false);
    assert.equal(createUrl.mock.calls.length, 1);
    assert.deepEqual(activity.revoked, [localUrl]);
    assert.deepEqual(activity.copied, [text]);
    assert.equal(attached.size, 0);
    assert.match(activity.toasts[0][1], /متن فایل کپی شد/);
});
