import { waitForSDK, waitForInitData, getInitData, diagnostics } from './telegram.js?v=0.0.52';
import { getSession, isCurrentSession, setToken, clearToken } from './state.js';

const cfg = window.__APP_CONFIG__ || {};
const API_URL = cfg.apiUrl || '/api';

// Some legacy GET actions perform writes or reconciliation. Only replay audited reads.
const retryableReads = new Set([
    'brand_info', 'categories', 'countries', 'ticket_departments',
    'ticket_media', 'tickets', 'time_ranges', 'transactions',
]);
const forceJoinMessage = 'برای ادامه در کانال‌های الزامی عضو شوید.';
// ConfigFileHandler issues user ID, expiry, and 32 lowercase hex signature characters.
const downloadGrantFormat = /^[1-9][0-9]{0,18}\.[1-9][0-9]{0,18}\.[a-f0-9]{32}$/;

export async function configFileUrl(username, index = 0, clientType = '', downloadType = '', orderId = '', session = getSession()) {
    const requestContext = operationContext({ order_id: orderId || undefined });
    let dlToken;
    try {
        const res = await callWithSession(session, 'config_dl_token', {});
        dlToken = res?.obj?.dl_token;
    } catch (_) {}
    requireCurrentSession(session, requestContext);
    if (typeof dlToken !== 'string' || dlToken === session.token || !downloadGrantFormat.test(dlToken)) return null;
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

function requireCurrentSession(session, requestContext) {
    if (!isCurrentSession(session)) {
        throw new ApiError('نشست تغییر کرده است. وضعیت را در نشست فعلی بررسی کنید.', {
            code: 'SESSION_CHANGED', requestContext,
        });
    }
}

function installVerifiedToken(session, token, requestContext) {
    requireCurrentSession(session, requestContext);
    // Only the operation that received this token adopts the new generation.
    Object.assign(session, setToken(String(token)));
    if (!session.token) {
        throw new ApiError('ذخیرهٔ نشست مینی‌اپ ممکن نبود.', { code: 'SESSION_UNAVAILABLE', requestContext });
    }
    return session.token;
}

export async function verify(session = getSession()) {
    try {
        return await verifySession(session);
    } finally {
        requireCurrentSession(session);
    }
}

async function verifySession(session, requestContext) {
    const sdkLoaded = await waitForSDK(4000);
    requireCurrentSession(session, requestContext);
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
    requireCurrentSession(session, requestContext);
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
    requireCurrentSession(session, requestContext);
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
        requireCurrentSession(session, requestContext);
        console.error('[verify] network error', err);
        throw new ApiError('اتصال به سرور برقرار نشد.', { status: 0, code: 'NETWORK' });
    }

    requireCurrentSession(session, requestContext);
    const { body, text, parseError } = await readEnvelope(res);
    requireCurrentSession(session, requestContext);

    if (res.ok && body && body.status === true && body.token) {
        return installVerifiedToken(session, body.token, requestContext);
    }

    if (res.ok && body && body.status === false && body.gate === 'phone_required') {
        throw new ApiError(body.msg || 'برای ادامه، شمارهٔ موبایل خود را تأیید کنید.', {
            status: res.status,
            code: 'PHONE_REQUIRED',
            data: body,
        });
    }

    if (res.ok && body && body.status === false && body.gate === 'force_join') {
        const error = new ApiError(body.msg || 'برای استفاده از مینی‌اپ، ابتدا در کانال‌های زیر عضو شوید.', {
            status: res.status,
            code: 'FORCE_JOIN',
            data: body,
        });
        error.sessionGeneration = session.generation;
        throw error;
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

export async function submitPhone(contactResponse, session = getSession()) {
    try {
        return await submitPhoneForSession(contactResponse, session);
    } finally {
        requireCurrentSession(session);
    }
}

async function submitPhoneForSession(contactResponse, session) {
    requireCurrentSession(session);
    const sdkLoaded = await waitForSDK(4000);
    requireCurrentSession(session);
    if (!sdkLoaded) {
        throw new ApiError('Telegram SDK failed to load.', { status: 0, code: 'NO_SDK' });
    }

    let initData = await waitForInitData(1500);
    requireCurrentSession(session);
    if (!initData) initData = getInitData();
    if (!initData) {
        throw new ApiError('initData unavailable. Open this page from Telegram.', { status: 0, code: 'NO_INIT_DATA' });
    }

    if (typeof contactResponse !== 'string' || contactResponse === '') {
        throw new ApiError('اطلاعات شماره دریافت نشد.', { status: 0, code: 'NO_CONTACT' });
    }

    const url = `${API_URL}/phone.php`;
    let res;
    requireCurrentSession(session);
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
        requireCurrentSession(session);
        throw new ApiError('اتصال به سرور برقرار نشد.', { status: 0, code: 'NETWORK' });
    }

    requireCurrentSession(session);
    const { body, text, parseError } = await readEnvelope(res);
    requireCurrentSession(session);

    if (res.ok && body && body.status === true && body.token) {
        return installVerifiedToken(session, body.token);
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

async function authenticate(session, requestContext) {
    try {
        await verifySession(session, requestContext);
    } catch (error) {
        requireCurrentSession(session, requestContext);
        if (session.token) Object.assign(session, clearToken());
        if (error.code === 'FORCE_JOIN') error.sessionGeneration = session.generation;
        notifyForceJoin(error);
        throw error;
    }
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

async function fetchWithSession(session, url, init, { retryRead = false, timeoutMs = 0, requestContext = null } = {}) {
    const hadToken = !!session.token;
    if (!hadToken) await authenticate(session, requestContext);

    async function send() {
        requireCurrentSession(session, requestContext);
        const request = { ...init, headers: { ...init.headers, Authorization: `Bearer ${session.token}` } };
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
            requireCurrentSession(session, requestContext);
        }
    }

    let response = await send();
    requireCurrentSession(session, requestContext);
    if (response.status === 401 && retryRead && hadToken) {
        await authenticate(session, requestContext);
        response = await send();
        requireCurrentSession(session, requestContext);
    }
    if (response.status === 401) Object.assign(session, clearToken());
    return response;
}

function httpError(session, response, envelope, data, requestContext) {
    const needsJoin = response.status === 403
        && (envelope?.gate === 'force_join' || envelope?.msg === forceJoinMessage);
    const error = new ApiError(envelope?.msg || `Request failed (${response.status})`, {
        status: response.status, data, code: needsJoin ? 'FORCE_JOIN' : null, requestContext,
    });
    if (needsJoin) error.sessionGeneration = session.generation;
    notifyForceJoin(error);
    return error;
}

function rawBodyData(text) {
    return text ? { rawBody: text.length > 500 ? text.slice(0, 500) + '…' : text } : null;
}

async function readResult(session, response, requestContext, { includeRawBody = false, allowEmpty = false } = {}) {
    requireCurrentSession(session, requestContext);
    const { body: envelope, text, parseError, bodyReadFailed } = await readEnvelope(response);
    requireCurrentSession(session, requestContext);
    const raw = includeRawBody ? rawBodyData(text) : null;

    if (!response.ok) throw httpError(session, response, envelope, envelope ?? raw, requestContext);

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

async function requestResult(session, url, init, options, resultOptions) {
    try {
        const response = await fetchWithSession(session, url, init, options);
        return await readResult(session, response, options.requestContext, resultOptions);
    } finally {
        requireCurrentSession(session, options.requestContext);
    }
}

export function call(action, options = {}) {
    return callWithSession(getSession(), action, options);
}

async function callWithSession(session, action, { method = 'GET', params = {}, body = null, retry = true, timeoutMs = 0 }) {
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

    return requestResult(session, url, init, {
        retryRead: retry && method === 'GET' && canRetryRead(action, qs), timeoutMs, requestContext,
    }, { includeRawBody: true, allowEmpty: readMethod });
}

export async function callForm(action, fields = {}, files = null) {
    const session = getSession();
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
    return requestResult(session, url, {
        method: 'POST', headers: { Accept: 'application/json' }, body: fd,
    }, { requestContext });
}

export async function callBlob(action, { params = {}, retry = true } = {}) {
    const session = getSession();
    const qs = new URLSearchParams({ actions: action, ...params });
    const url = `${API_URL}/miniapp.php?${qs.toString()}`;
    const requestContext = operationContext(null, params);
    try {
        const response = await fetchWithSession(session, url, {}, {
            retryRead: retry && canRetryRead(action, qs), requestContext,
        });
        requireCurrentSession(session, requestContext);
        if (response.status === 403) {
            const { body: envelope } = await readEnvelope(response);
            requireCurrentSession(session, requestContext);
            throw httpError(session, response, envelope, envelope, requestContext);
        }
        if (!response.ok) {
            throw new ApiError(`Request failed (${response.status})`, { status: response.status, requestContext });
        }
        return await response.blob();
    } finally {
        requireCurrentSession(session, requestContext);
    }
}

export { ApiError };

