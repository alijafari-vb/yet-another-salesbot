import { waitForSDK, waitForInitData, getInitData, diagnostics } from './telegram.js?v=0.0.52';
import { getToken, setToken, clearToken } from './state.js';

const cfg = window.__APP_CONFIG__ || {};
const API_URL = cfg.apiUrl || '/api';

// Some legacy GET actions perform writes or reconciliation. Only replay audited reads.
const retryableReads = new Set([
    'brand_info', 'categories', 'countries', 'ticket_departments',
    'ticket_media', 'tickets', 'time_ranges', 'transactions',
]);
const forceJoinMessage = 'برای ادامه در کانال‌های الزامی عضو شوید.';


export async function configFileUrl(username, index = 0, clientType = '', downloadType = '', orderId = '') {
    let dlToken = null;
    try {
        const res = await call('config_dl_token');
        dlToken = res && res.obj ? res.obj.dl_token : null;
    } catch (_) {
        dlToken = null;
    }
    if (!dlToken) {
        dlToken = getToken();
    }
    if (!dlToken) return null;
    const qs = new URLSearchParams({
        actions: 'config_file',
        username: String(username || ''),
        i: String(index),
        download_type: downloadType,
        dl_token: dlToken,
    });
    if (orderId) qs.set('order_id', String(orderId));
    if (clientType && clientType !== 'links') {
        qs.set('client_type', String(clientType));
    }
    const base = /^https?:\/\//i.test(API_URL) ? API_URL : `${location.origin}${API_URL}`;
    return `${base}/miniapp.php?${qs.toString()}`;
}

class ApiError extends Error {
    constructor(message, { status = 0, data = null, code = null, requestContext = null } = {}) {
        super(message);
        this.name = 'ApiError';
        this.status = status;
        this.data = data;
        this.code = code;
        if (requestContext) this.requestContext = requestContext;
    }
}

async function readEnvelope(res) {
    let text = '';
    try {
        text = await res.text();
    } catch (_) {
        return { body: null, text: '', parseError: null, bodyReadFailed: true };
    }
    if (!text) {
        return { body: null, text: '', parseError: null };
    }
    try {
        const body = JSON.parse(text);
        return { body, text, parseError: null };
    } catch (err) {
        return { body: null, text, parseError: err };
    }
}

function requireCurrentToken(expectedToken, requestContext) {
    if (getToken() !== expectedToken) {
        throw new ApiError('نشست تغییر کرده است. وضعیت را در نشست فعلی بررسی کنید.', {
            code: 'SESSION_CHANGED', requestContext,
        });
    }
}

export function verify() {
    return verifySession(getToken());
}

async function verifySession(expectedToken, requestContext) {
    const sdkLoaded = await waitForSDK(4000);
    requireCurrentToken(expectedToken, requestContext);
    if (!sdkLoaded) {
        const diag = diagnostics();
        console.error('[verify] Telegram SDK never loaded', diag);
        throw new ApiError('Telegram SDK failed to load.', {
            status: 0,
            code: 'NO_SDK',
            data: { diag },
        });
    }

    let initData = await waitForInitData(1500);
    requireCurrentToken(expectedToken, requestContext);
    if (!initData) initData = getInitData();

    if (!initData) {
        const diag = diagnostics();
        console.error('[verify] initData empty', diag);
        throw new ApiError('initData unavailable. Open this page from Telegram.', {
            status: 0,
            code: 'NO_INIT_DATA',
            data: { diag },
        });
    }

    const url = `${API_URL}/verify.php`;
    let res;
    try {
        res = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-Telegram-Init-Data': initData,
            },
            body: JSON.stringify({ initData }),
        });
    } catch (err) {
        requireCurrentToken(expectedToken, requestContext);
        console.error('[verify] network error', err);
        throw new ApiError('اتصال به سرور برقرار نشد.', { status: 0, code: 'NETWORK' });
    }

    const { body, text, parseError } = await readEnvelope(res);
    requireCurrentToken(expectedToken, requestContext);

    if (res.ok && body && body.status === true && body.token) {
        setToken(body.token);
        return body.token;
    }

    if (res.ok && body && body.status === false && body.gate === 'phone_required') {
        throw new ApiError(body.msg || 'برای ادامه، شمارهٔ موبایل خود را تأیید کنید.', {
            status: res.status,
            code: 'PHONE_REQUIRED',
            data: body,
        });
    }

    if (res.ok && body && body.status === false && body.gate === 'force_join') {
        throw new ApiError(body.msg || 'برای استفاده از مینی‌اپ، ابتدا در کانال‌های زیر عضو شوید.', {
            status: res.status,
            code: 'FORCE_JOIN',
            data: body,
        });
    }

    let msg;
    let code = null;

    if (body && typeof body.msg === 'string' && body.msg !== '') {
        msg = body.msg;
    } else if (parseError) {
        msg = `پاسخ سرور قابل خواندن نبود (HTTP ${res.status}).`;
        code = 'BAD_JSON';
    } else if (res.ok && !text) {
        msg = `پاسخ سرور خالی بود (HTTP ${res.status}).`;
        code = 'EMPTY_BODY';
    } else if (body && body.status === true && !body.token) {
        msg = `سرور توکن صادر نکرد (HTTP ${res.status}).`;
        code = 'NO_TOKEN';
    } else {
        msg = `Verification failed (${res.status})`;
    }

    const data = body !== null
        ? body
        : (text ? { rawBody: text.length > 500 ? text.slice(0, 500) + '…' : text } : null);

    throw new ApiError(msg, { status: res.status, code, data });
}

export async function submitPhone(contactResponse) {
    const sdkLoaded = await waitForSDK(4000);
    if (!sdkLoaded) {
        throw new ApiError('Telegram SDK failed to load.', { status: 0, code: 'NO_SDK' });
    }

    let initData = await waitForInitData(1500);
    if (!initData) initData = getInitData();
    if (!initData) {
        throw new ApiError('initData unavailable. Open this page from Telegram.', { status: 0, code: 'NO_INIT_DATA' });
    }

    if (typeof contactResponse !== 'string' || contactResponse === '') {
        throw new ApiError('اطلاعات شماره دریافت نشد.', { status: 0, code: 'NO_CONTACT' });
    }

    const url = `${API_URL}/phone.php`;
    let res;
    try {
        res = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-Telegram-Init-Data': initData,
            },
            body: JSON.stringify({ initData, contact_response: contactResponse }),
        });
    } catch (err) {
        throw new ApiError('اتصال به سرور برقرار نشد.', { status: 0, code: 'NETWORK' });
    }

    const { body, text, parseError } = await readEnvelope(res);

    if (res.ok && body && body.status === true && body.token) {
        setToken(body.token);
        return body.token;
    }

    let msg;
    if (body && typeof body.msg === 'string' && body.msg !== '') {
        msg = body.msg;
    } else if (parseError) {
        msg = `پاسخ سرور قابل خواندن نبود (HTTP ${res.status}).`;
    } else {
        msg = `تأیید شماره ناموفق بود (${res.status}).`;
    }

    const data = body !== null
        ? body
        : (text ? { rawBody: text.length > 500 ? text.slice(0, 500) + '…' : text } : null);

    throw new ApiError(msg, { status: res.status, code: 'PHONE_SUBMIT_FAILED', data });
}

function notifyForceJoin(error) {
    if (error.code === 'FORCE_JOIN' && typeof window.__handleForceJoinGate === 'function') {
        window.__handleForceJoinGate(error);
    }
}

async function authenticate(expectedToken, requestContext) {
    try {
        return await verifySession(expectedToken, requestContext);
    } catch (error) {
        requireCurrentToken(expectedToken, requestContext);
        notifyForceJoin(error);
        throw error;
    }
}

function clearRejectedToken(token) {
    if (getToken() === token) clearToken();
}

function canRetryRead(action, query) {
    // Match the serialized action and exclude ambiguous PHP query keys.
    return retryableReads.has(action) && query.get('actions') === action
        && Array.from(query.keys()).every(key => /^[A-Za-z0-9_]+$/.test(key));
}

function operationContext(payload, query = {}) {
    const context = {};
    for (const key of ['order_id', 'operation_id', 'resume_order_id']) {
        const value = payload?.[key] ?? query?.[key];
        if (typeof value === 'string' || typeof value === 'number') context[key] = String(value);
    }
    return Object.keys(context).length ? context : null;
}

async function fetchWithSession(url, init, { retryRead = false, timeoutMs = 0, requestContext = null } = {}) {
    const startingToken = getToken();
    let token = startingToken || await authenticate(startingToken, requestContext);

    async function send() {
        requireCurrentToken(token, requestContext);
        const request = { ...init, headers: { ...init.headers, Authorization: `Bearer ${token}` } };
        let timer = null;
        if (timeoutMs > 0) {
            const controller = new AbortController();
            request.signal = controller.signal;
            timer = setTimeout(() => controller.abort(), timeoutMs);
        }
        try {
            return await fetch(url, request);
        } catch (error) {
            if (error?.name === 'AbortError') {
                throw new ApiError('پاسخ سرور بیش از حد طول کشید.', { code: 'TIMEOUT', requestContext });
            }
            throw new ApiError('اتصال به سرور برقرار نشد.', { code: 'NETWORK', requestContext });
        } finally {
            if (timer !== null) clearTimeout(timer);
        }
    }

    const response = await send();
    if (response.status !== 401) return response;

    if (!retryRead || !startingToken) {
        clearRejectedToken(token);
        return response;
    }

    // Keep the rejected token until verification finishes so a concurrent logout is visible.
    requireCurrentToken(token, requestContext);
    try {
        token = await authenticate(token, requestContext);
    } catch (error) {
        clearRejectedToken(token);
        throw error;
    }

    const retried = await send();
    if (retried.status === 401) clearRejectedToken(token);
    return retried;
}

function httpError(response, envelope, data, requestContext) {
    const needsJoin = response.status === 403
        && (envelope?.gate === 'force_join' || envelope?.msg === forceJoinMessage);
    const error = new ApiError(envelope?.msg || `Request failed (${response.status})`, {
        status: response.status, data, code: needsJoin ? 'FORCE_JOIN' : null, requestContext,
    });
    notifyForceJoin(error);
    return error;
}

function rawBodyData(text) {
    return text ? { rawBody: text.length > 500 ? text.slice(0, 500) + '…' : text } : null;
}

async function readResult(response, requestContext, { includeRawBody = false, allowEmpty = false } = {}) {
    const { body: envelope, text, parseError, bodyReadFailed } = await readEnvelope(response);
    const raw = includeRawBody ? rawBodyData(text) : null;

    if (!response.ok) throw httpError(response, envelope, envelope ?? raw, requestContext);

    if (bodyReadFailed) {
        throw new ApiError('پاسخ سرور کامل دریافت نشد.', {
            status: response.status, code: 'NETWORK', requestContext,
        });
    }
    if (parseError) {
        throw new ApiError(`پاسخ سرور قابل خواندن نبود (HTTP ${response.status}).`, {
            status: response.status, code: 'BAD_JSON', data: raw, requestContext,
        });
    }
    if (!text && !allowEmpty && response.status !== 204) {
        throw new ApiError(`پاسخ سرور خالی بود (HTTP ${response.status}).`, {
            status: response.status, code: 'EMPTY_BODY', requestContext,
        });
    }
    if (envelope?.status === false) {
        throw new ApiError(envelope.msg || 'Operation failed', {
            status: response.status, data: envelope, requestContext,
        });
    }
    return envelope || { status: true, obj: null };
}

export async function call(action, { method = 'GET', params = {}, body = null, retry = true, timeoutMs = 0 } = {}) {
    const qs = new URLSearchParams({ actions: action, ...params });
    const url = `${API_URL}/miniapp.php?${qs.toString()}`;
    const init = { method, headers: { Accept: 'application/json' } };
    const readMethod = method === 'GET' || method === 'HEAD';
    const payload = readMethod ? null : { actions: action, ...(body || {}) };
    const requestContext = operationContext(payload, params);
    if (payload) {
        init.headers['Content-Type'] = 'application/json';
        init.body = JSON.stringify(payload);
    }

    const response = await fetchWithSession(url, init, {
        retryRead: retry && method === 'GET' && canRetryRead(action, qs), timeoutMs, requestContext,
    });
    return readResult(response, requestContext, { includeRawBody: true, allowEmpty: readMethod });
}

export async function callForm(action, fields = {}, files = null) {
    const fd = new FormData();
    fd.append('actions', action);
    Object.keys(fields || {}).forEach((k) => {
        const v = fields[k];
        if (v !== undefined && v !== null) fd.append(k, String(v));
    });
    if (files) {
        const arr = (typeof files !== 'string' && files.length !== undefined) ? Array.from(files) : [files];
        arr.slice(0, 5).forEach((f) => { if (f) fd.append('media[]', f); });
    }

    const requestContext = operationContext(fields);
    const url = `${API_URL}/miniapp.php?actions=${encodeURIComponent(action)}`;
    const response = await fetchWithSession(url, {
        method: 'POST', headers: { Accept: 'application/json' }, body: fd,
    }, { requestContext });
    return readResult(response, requestContext);
}

export async function callBlob(action, { params = {}, retry = true } = {}) {
    const qs = new URLSearchParams({ actions: action, ...params });
    const url = `${API_URL}/miniapp.php?${qs.toString()}`;
    const requestContext = operationContext(null, params);
    const response = await fetchWithSession(url, {}, { retryRead: retry && canRetryRead(action, qs), requestContext });
    if (response.status === 403) {
        const { body: envelope } = await readEnvelope(response);
        throw httpError(response, envelope, envelope, requestContext);
    }
    if (!response.ok) {
        throw new ApiError(`Request failed (${response.status})`, { status: response.status, requestContext });
    }
    return await response.blob();
}

export { ApiError };

