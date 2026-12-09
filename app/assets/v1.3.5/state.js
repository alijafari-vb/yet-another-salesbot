const TOKEN_KEY = 'faoxima.token';
const buyDraftKey = 'faoxima.buyDraft';

function storedToken() {
    try { return sessionStorage.getItem(TOKEN_KEY) || ''; } catch (_) { return null; }
}

function initialSession() {
    const stored = storedToken();
    return { generation: 0, token: stored || '', stored };
}

// Versioned imports of this file share the document's authentication context.
const sessionKey = Symbol.for('faoxima.miniapp.session');
const session = globalThis[sessionKey] ??= initialSession();

const memory = {
    user: null,
    settings: null,
};

function snapshot() {
    return { generation: session.generation, token: session.token };
}

export function getSession() {
    const stored = storedToken();
    if (stored === null) {
        if (session.token) {
            session.generation++;
            session.token = '';
        }
    } else if (stored !== session.stored) {
        // If storage was unavailable at startup, the first readable value is only a baseline.
        if (session.stored !== null) {
            session.generation++;
            session.token = stored;
        }
        session.stored = stored;
    }
    return snapshot();
}

export function isCurrentSession(expected) {
    const current = getSession();
    return current.generation === expected.generation && current.token === expected.token;
}

export function getToken() {
    return getSession().token;
}

export function setToken(token) {
    getSession();
    session.generation++;
    session.token = '';
    try {
        if (token) sessionStorage.setItem(TOKEN_KEY, token);
        else sessionStorage.removeItem(TOKEN_KEY);
        session.stored = token;
        session.token = token;
    } catch (_) {}
    return snapshot();
}

export function clearToken() {
    return setToken('');
}

export function getUser() { return memory.user; }
export function setUser(u) { memory.user = u; }


export function getBuyDraft() {
    try {
        const raw = sessionStorage.getItem(buyDraftKey);
        return raw ? JSON.parse(raw) : { step: 1 };
    } catch (_) { return { step: 1 }; }
}
export function setBuyDraft(draft) {
    try { sessionStorage.setItem(buyDraftKey, JSON.stringify(draft)); } catch (_) {}
}
export function clearBuyDraft() {
    try { sessionStorage.removeItem(buyDraftKey); } catch (_) {}
}

