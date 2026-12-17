import { normalizeDigits } from '../../app/assets/v1.3.5/utils.js?v=0.0.53';

const root = document.getElementById('identity');
const endpoint = new URL(root.dataset.api, location.href);
const byId = id => document.getElementById(id);
const views = ['new', 'pending', 'linked', 'connected', 'retry'].map(byId);
const title = byId('page-title');
const description = byId('description');
const feedback = byId('feedback');
const input = byId('telegram-id');
const inputError = byId('id-error');
let pending = null;
let busy = false;
let renderedState;

class RequestError extends Error {
    constructor(status) {
        super(`Customer identity request failed (${status}).`);
        this.status = status;
    }
}

async function request(action, fields = {}) {
    if (endpoint.origin !== location.origin) throw new RequestError(403);
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 12000);
    try {
        const response = await fetch(endpoint, { method: 'POST', credentials: 'same-origin', cache: 'no-store',
            redirect: 'error', signal: controller.signal, headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action, ...fields }) });
        if (!response.ok) throw new RequestError(response.status);
        return response.status === 204 ? null : await response.json();
    } finally {
        clearTimeout(timer);
    }
}

function showMessage(message = '') {
    feedback.textContent = message;
}

function render(data, message = '') {
    let active = data.state;
    pending = null;
    switch (active) {
        case 'expired':
            message = 'مهلت درخواست قبلی تمام شد. یک پیوند تازه بسازید.';
            // The same form starts a fresh request.
            active = 'new';
            // falls through
        case 'new':
            title.textContent = 'اتصال حساب تلگرام';
            description.textContent = 'برای ورود به حساب فاکسیما در وب، اتصال را در تلگرام تأیید کنید.';
            break;
        case 'pending':
        case 'confirmed': {
            const confirmed = active === 'confirmed';
            active = 'pending';
            pending = data;
            title.textContent = confirmed ? 'تأیید تلگرام ثبت شد' : 'تأیید در تلگرام';
            description.textContent = confirmed ? 'ورود را در همین مرورگر کامل کنید.'
                : 'در تلگرام کد تطبیق را بررسی کنید و پس از تأیید به همین صفحه برگردید.';
            byId('pending-id').textContent = data.telegramId;
            byId('match-code').textContent = data.matchCode;
            const telegram = new URL(`https://t.me/${root.dataset.telegramApp}`);
            telegram.searchParams.set('startapp', data.startParam);
            byId('open-telegram').href = telegram.href;
            byId('open-telegram').hidden = confirmed;
            byId('complete').textContent = confirmed ? 'تکمیل ورود' : 'بررسی تأیید تلگرام';
            byId('complete').className = confirmed ? 'primary' : 'secondary';
            break;
        }
        case 'linked':
            title.textContent = 'ورود به حساب مشتری';
            description.textContent = 'حساب تلگرام شما متصل است. برای ورود در این مرورگر ادامه دهید.';
            break;
        case 'connected':
            title.textContent = 'به حساب وب وارد شدید';
            description.textContent = 'نشست حساب فاکسیما در این مرورگر فعال است.';
            byId('connected-id').textContent = data.telegramId;
            break;
        default:
            active = 'retry';
            title.textContent = 'وضعیت اتصال در دسترس نیست';
            description.textContent = 'وضعیت حساب را دوباره بررسی کنید.';
    }
    for (const view of views) view.hidden = view.id !== active;
    showMessage(message);
    if (renderedState !== data.state) title.focus({ preventScroll: true });
    renderedState = data.state;
}

async function update(message) {
    render(await request('browser-status'), message);
}

async function run(operation, onPolicyFailure) {
    if (busy) return;
    busy = true;
    const focused = document.activeElement;
    root.setAttribute('aria-busy', 'true');
    for (const control of root.querySelectorAll('button, input')) control.disabled = true;
    try {
        await operation();
    } catch (error) {
        if (error.status === 403 && onPolicyFailure) {
            showMessage(onPolicyFailure);
        } else {
            const message = error.status === 401 ? 'دوباره از درگاه وب وارد شوید.'
                : 'پاسخ قطعی دریافت نشد. پیش از تلاش دوباره، وضعیت را بررسی کنید.';
            render({ state: 'retry' }, message);
        }
    } finally {
        busy = false;
        root.removeAttribute('aria-busy');
        for (const control of root.querySelectorAll('button, input')) control.disabled = false;
        if (document.activeElement === document.body && root.contains(focused) && !focused.closest('[hidden]')) {
            focused.focus({ preventScroll: true });
        }
    }
}

function showInputError(invalid) {
    inputError.hidden = !invalid;
    input.setAttribute('aria-describedby', invalid ? 'id-error id-hint' : 'id-hint');
    if (invalid) input.setAttribute('aria-invalid', 'true');
    else input.removeAttribute('aria-invalid');
}

input.addEventListener('input', () => showInputError(false));

byId('new').addEventListener('submit', event => {
    event.preventDefault();
    const id = normalizeDigits(input.value.trim());
    if (!/^[1-9]\d{0,15}$/.test(id) || !Number.isSafeInteger(Number(id))) {
        showMessage();
        showInputError(true);
        input.focus();
        return;
    }
    showInputError(false);
    run(async () => render(await request('begin', { telegramId: Number(id) })));
});

byId('complete').addEventListener('click', () => run(async () => {
    const expected = pending?.challenge;
    const status = await request('browser-status');
    if (status.state === 'confirmed' && status.challenge === expected) {
        render(status);
        await request('redeem', { challenge: expected });
        await update();
    } else {
        render(status, status.state === 'pending' ? 'تأیید تلگرام هنوز ثبت نشده است.' : '');
    }
}, 'شرایط ورود حساب را در تلگرام بررسی کنید و دوباره تلاش کنید.'));

byId('cancel').addEventListener('click', () => run(async () => {
    await request('cancel', { challenge: pending.challenge });
    await update('درخواست لغو شد.');
}));

byId('issue').addEventListener('click', () => run(async () => {
    await request('issue');
    await update();
}, 'شرایط ورود حساب را در تلگرام بررسی کنید و دوباره تلاش کنید.'));

byId('logout').addEventListener('click', () => run(async () => {
    await request('logout');
    await update('از حساب وب خارج شدید.');
}));

byId('retry-status').addEventListener('click', () => run(() => update()));
run(() => update());
