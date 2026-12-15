import { home } from './pages/home.js?v=0.0.105';
import { services as servicesPage } from './pages/services.js?v=0.0.59';

import { buy as buyPage } from './pages/buy.js?v=0.0.79';
import { account as accountPage } from './pages/account.js?v=0.0.61';
import { settings as settingsPage } from './pages/settings.js?v=0.0.53';
import { recharge as rechargePage } from './pages/recharge.js?v=0.0.76';
import { escapeHtml } from './utils.js?v=0.0.53';
import { icon } from './icons.js?v=0.0.52';
import { methodLabel, handleInitResult, renderCardToCard } from './payment-ui.js?v=0.0.77';
import { isVerifyPayment, mountVerifiedCard, paymentOrderId, mountSpecializedPayment, mountCryptoContinuation, paymentContext } from './card-verify.js?v=0.0.9';
import { call } from './api.js?v=0.0.53';
import { getSession, isCurrentSession } from './state.js';

let _watchModulePromise = null;
function loadWatchPage() {
    if (_watchModulePromise) return _watchModulePromise;
    _watchModulePromise = import('./pages/gateway-watch.js?v=9').catch(error => {
        _watchModulePromise = null;
        throw error;
    });
    return _watchModulePromise;
}

function watchOutcome(view, orderId, outcome, refresh, focus = true, continuation) {
    const { kind, title, text, receipt, flow, href } = outcome;
    const succeeded = ['ready', 'applied', 'recharged'].includes(kind);
    const closed = ['canceled', 'expired', 'rejected'].includes(kind);
    const support = ['review', 'failed', 'unknown', 'unavailable', 'wallet-credit', 'refunded'].includes(kind);
    const tone = succeeded ? 'success' : closed ? 'danger' : support ? 'warning' : 'pending';
    const recharge = flow === 'recharge' || (flow == null && kind === 'expired');
    const accountLabel = succeeded && recharge ? 'حساب من' : 'بازگشت به حساب';
    const retry = refresh && !succeeded && !closed && !['wallet-credit', 'refunded'].includes(kind);
    view.innerHTML = `
        <article class="payment-flow gateway-result payment-outcome payment-recovery" data-outcome="${tone}" data-recovery="${kind}">
            <span class="payment-result-symbol" aria-hidden="true">${icon(succeeded ? 'checkCircle' : closed ? 'xCircle' : 'hourglass', 'class="ico"')}</span>
            <h2 tabindex="-1">${escapeHtml(title)}</h2>
            <p class="muted">${escapeHtml(text)}</p>
            ${receipt && !text.startsWith(receipt) ? `<p class="payment-recovery-evidence">${escapeHtml(receipt)}</p>` : ''}
            ${orderId ? `<div class="payment-result-tracking"><span>کد پیگیری پرداخت</span><bdi>${escapeHtml(orderId)}</bdi></div>` : ''}
            <div class="payment-result-actions">
                ${href ? `<a href="${escapeHtml(href)}" class="btn btn-primary" data-ready-service>مشاهدهٔ همین اشتراک</a>` : ''}
                ${continuation ? `<button type="button" class="btn btn-primary" ${continuation.attribute}>${escapeHtml(continuation.label)}</button>` : ''}
                ${retry ? '<button type="button" class="btn btn-primary" data-refresh-payment>بررسی دوباره</button>' : ''}
                ${closed && recharge ? '<a href="#/recharge" class="btn btn-ghost">تلاش مجدد</a>' : ''}
                <a href="#/account" class="btn btn-ghost">${accountLabel}</a>
                ${flow === 'direct_buy' || flow === 'pending_action' ? '<a href="#/services" class="btn btn-ghost">اشتراک‌های من</a>' : ''}
                ${support ? '<a href="#/tickets" class="btn btn-ghost">پشتیبانی</a>' : ''}
            </div>
        </article>`;
    view.querySelector('[data-refresh-payment]')?.addEventListener('click', refresh, { once: true });
    if (continuation) view.querySelector(`[${continuation.attribute}]`).addEventListener('click', continuation.open, { once: true });
    const serviceLink = view.querySelector('[data-ready-service]');
    if (serviceLink) {
        const session = getSession();
        serviceLink.addEventListener('click', event => {
            if (isCurrentSession(session)) return;
            event.preventDefault();
            watchOutcome(view, '', {
                kind: 'session-changed', title: 'نشست تغییر کرده است', text: 'این پرداخت را از حساب فعلی باز کنید.',
            });
        });
    }
    if (focus) view.querySelector('h2').focus({ preventScroll: true });
}

async function watchResumePage(view, encodedOrderId) {
    const session = getSession();
    const route = window.location.hash;
    const onRoute = () => view.isConnected && window.location.hash === route;
    const isCurrent = () => onRoute() && isCurrentSession(session);
    const refresh = () => { if (isCurrent()) dispatch(); else sessionChanged(); };
    const sessionChanged = () => {
        if (onRoute()) watchOutcome(view, '', {
            kind: 'session-changed', title: 'نشست تغییر کرده است', text: 'این پرداخت را از حساب فعلی باز کنید.',
        });
    };
    let orderId;
    try { orderId = decodeURIComponent(encodedOrderId || ''); }
    catch (_) { orderId = ''; }
    if (!paymentOrderId(orderId)) {
        watchOutcome(view, '', { kind: 'unknown', title: 'نشانی پرداخت معتبر نیست', text: 'پرداخت را از حساب باز کنید.' });
        return;
    }
    view.innerHTML = '<p class="journey-status" role="status">در حال دریافت وضعیت پرداخت…</p>';
    let status;
    let describePayment;
    let offlineCryptoContinuation;
    try {
        const [response, presentation] = await Promise.all([
            call('payment_status', { params: { order_id: orderId } }),
            import('./pending-payment-view.js?v=3'),
        ]);
        if (!isCurrent()) return sessionChanged();
        status = response?.obj;
        describePayment = presentation.describePayment;
        offlineCryptoContinuation = presentation.offlineCryptoContinuation;
    } catch (_) {
        if (!isCurrent()) return sessionChanged();
        watchOutcome(view, orderId, { kind: 'unavailable', title: 'وضعیت پرداخت در دسترس نیست',
            text: 'نتیجهٔ این پرداخت دریافت نشد. بررسی دوباره فقط وضعیت همین پرداخت را می‌خواند.' }, refresh);
        return;
    }
    const outcome = describePayment(status, orderId);
    const crypto = offlineCryptoContinuation(status, orderId);
    if (crypto?.action && ['waiting', 'rejected'].includes(outcome.kind)) {
        const source = paymentContext(view);
        let cleanup;
        watchOutcome(view, orderId, outcome, refresh, true, {
            attribute: 'data-resume-crypto',
            label: crypto.action === 'receipt' ? 'ارسال تصویر رسید' : status.payment_status === 'Unpaid' ? 'ثبت هش تراکنش' : 'ارسال هش جدید',
            open: async () => {
                if (!isCurrent()) return sessionChanged();
                try {
                    cleanup = await mountCryptoContinuation(view, status, source);
                    if (!isCurrent()) sessionChanged();
                } catch (_) {
                    if (isCurrent()) watchOutcome(view, orderId, { kind: 'unavailable', title: 'ادامهٔ پرداخت ممکن نشد',
                        text: 'وضعیت همین پرداخت را دوباره بررسی کنید.' }, refresh);
                }
            },
        });
        return () => cleanup?.();
    }
    if (crypto?.receiptReceived) {
        watchOutcome(view, orderId, outcome, refresh);
        return;
    }
    if (!['waiting', 'settling', 'receipt'].includes(outcome.kind) || status.read_only === true) {
        watchOutcome(view, orderId, outcome, refresh);
        return;
    }

    const flow = status.flow;
    const method = typeof status.method === 'string' ? status.method.toLowerCase() : '';
    const isCard = method === 'cart to cart' && Boolean(status.verify);
    if (outcome.kind === 'waiting' && isCard && status.payment_status === 'Unpaid' && status.verify.verify_status === 'waiting') {
        async function resumeCard() {
            if (!isCurrent()) return sessionChanged();
            view.innerHTML = '<article class="verify-payment-page"><div class="card-body"><div id="pay-form-host"></div><div id="pay-result-host"></div></div></article>';
            try {
                const response = await call('payment_init', { method: 'POST', body: { method: 'carttocart', resume_order_id: orderId } });
                if (!isCurrent()) return sessionChanged();
                const payment = response?.obj;
                if (payment?.order_id !== orderId || payment.kind !== 'carttocart' || !isVerifyPayment(payment)) {
                    throw new Error('Invalid verified payment');
                }
                if (mountVerifiedCard(view, payment, renderCardToCard, { flow })) return;
                handleInitResult(view, 'carttocart', payment, { flow,
                    successCta: { href: '#/account', label: 'بازگشت به حساب' },
                    onSuccess: info => {
                        if (isCurrent() && info?.order_id === orderId) {
                            watchOutcome(view, orderId, describePayment(info, orderId, flow), refresh);
                        }
                    },
                });
            } catch (_) {
                if (!isCurrent()) return sessionChanged();
                watchOutcome(view, orderId, { kind: 'unavailable', title: 'ادامهٔ پرداخت ممکن نشد',
                    text: 'پیش از هر اقدام، وضعیت همین پرداخت را بررسی کنید.' }, refresh);
            }
        }
        watchOutcome(view, orderId, outcome, refresh, true, {
            attribute: 'data-resume-card', label: 'ادامهٔ پرداخت کارت‌به‌کارت', open: resumeCard,
        });
        return;
    }

    const custom = status.tonpay_custom || status.atlaspay_custom;
    if (custom && custom.order_id === orderId) {
        return mountSpecializedPayment(view, {
            kind: status.tonpay_custom ? 'tonpay_custom' : 'atlaspay_custom', order_id: orderId, view: custom,
        }, flow, paymentContext(view));
    }

    const mod = await loadWatchPage();
    if (!isCurrent()) return sessionChanged();
    const isCrypto = /digital|arze|crypto/.test(method);
    const external = ['iranpay2', 'tonpay', 'rialit', 'tetraminator', 'cubepay', 'blupal', 'variza', 'abangateway', 'atlaspay'];
    const windows = { cubepay: 3600, tetraminator: 3600, atlaspay: 1200, tonpay: 86400 };
    const windowSec = windows[method] || 1800;
    const nowSec = Math.floor(Date.now() / 1000);
    const waitForGateway = status.rialit?.awaiting_result || status.tetraminator?.awaiting_result;
    const expiresAt = Number(status.expires_at);
    const hashAt = Number(status.hash_at);
    const expiresAtSec = waitForGateway ? nowSec
        : hashAt > 0 ? hashAt + windowSec : expiresAt > 0 ? Math.min(expiresAt, nowSec + windowSec) : nowSec + windowSec;
    const label = isCrypto ? 'ارز آفلاین' : methodLabel(method);
    return mod.startGatewayWatch(view, {
        orderId,
        title: `بررسی پرداخت ${label}…`,
        subtitle: outcome.text || outcome.title,
        mode: isCrypto && flow === 'direct_buy' ? 'crypto_offline' : flow,
        method,
        isCrypto,
        gatewayUrl: isCard ? '' : status.gateway_url,
        keepMiniAppOpen: external.includes(method),
        expiresAtSec: isCard ? Number(status.verify.expires_at || nowSec) + 900 : expiresAtSec,
        timeoutSec: isCard ? Math.max(900, Number(status.verify.expires_at || nowSec) - nowSec + 900)
            : method === 'variza' ? 3600 : windowSec,
        pollEverySec: isCard ? 8 : 5,
        resumed: {
            initialStatus: status,
            isCurrent,
            statusOnly: isCard || Boolean(custom),
            onSessionChanged: sessionChanged,
            onOutcome: result => {
                watchOutcome(view, orderId, result, refresh, document.activeElement === document.body || view.contains(document.activeElement));
            },
        },
        onCancel: () => { window.location.hash = '#/account'; },
    });
}


let _serviceModulePromise = null;
function loadServicePage() {
    if (_serviceModulePromise) return _serviceModulePromise;
    const cfg = (typeof window !== 'undefined' && window.__APP_CONFIG__) || {};
    const hardR = (typeof location !== 'undefined') ? new URLSearchParams(location.search).get('_r') : null;
    const ver = (hardR || cfg.version || cfg.cacheBust || Date.now()).toString();


    const url = new URL('./pages/service.js', import.meta.url);
    url.searchParams.set('v', `${ver}-0.0.88`);
    _serviceModulePromise = import(url.href).catch((err) => {


        console.warn('[router] dynamic import of service.js with cache-bust failed, retrying plain', err);
        _serviceModulePromise = null;
        return import('./pages/service.js');
    });
    return _serviceModulePromise;
}


async function serviceDetailPage(view, ...params) {
    const mod = await loadServicePage();
    return mod.service(view, ...params);
}

let _usertestModulePromise = null;
function loadUsertestPage() {
    if (_usertestModulePromise) return _usertestModulePromise;
    _usertestModulePromise = import('./pages/usertest.js?v=0.0.73');
    return _usertestModulePromise;
}
async function usertestPage(view) {
    const mod = await loadUsertestPage();
    return mod.usertest(view);
}

let _ticketsModulePromise = null;
function loadTicketsPage() {
    if (_ticketsModulePromise) return _ticketsModulePromise;
    _ticketsModulePromise = import('./pages/tickets.js?v=3');
    return _ticketsModulePromise;
}
async function ticketsPage(view) {
    const mod = await loadTicketsPage();
    return mod.tickets(view);
}
async function ticketNewPage(view, order) {
    const mod = await loadTicketsPage();
    return mod.ticketNew(view, order);
}
async function ticketDetailPage(view, ...params) {
    const mod = await loadTicketsPage();
    return mod.ticketDetail(view, ...params);
}

let _historyModulePromise = null;
function loadHistoryPage() {
    if (_historyModulePromise) return _historyModulePromise;
    _historyModulePromise = import('./pages/history.js?v=4');
    return _historyModulePromise;
}
async function historyPage(view) {
    const mod = await loadHistoryPage();
    return mod.history(view);
}

let _transferModulePromise = null;
function loadTransferPage() {
    if (_transferModulePromise) return _transferModulePromise;
    _transferModulePromise = import('./pages/transfer.js?v=0.0.4');
    return _transferModulePromise;
}
async function transferPage(view) {
    const mod = await loadTransferPage();
    return mod.transfer(view);
}

const routes = [
    { pattern: /^\/?$/,                         render: home,              key: '/' },
    { pattern: /^\/services\/?$/,               render: servicesPage,      key: '/services' },
    { pattern: /^\/services\/([^/]+)(?:\/([^/]+))?\/?$/,      render: serviceDetailPage, key: '/services' },
    { pattern: /^\/buy\/?$/,                    render: buyPage,           key: '/buy' },
    { pattern: /^\/usertest\/?$/,                render: usertestPage,      key: '/buy' },
    { pattern: /^\/account\/?$/,                render: accountPage,       key: '/account' },
    { pattern: /^\/settings\/?$/,               render: settingsPage,      key: '/account' },
    { pattern: /^\/recharge\/?$/,               render: rechargePage,      key: '/account' },
    { pattern: /^\/tickets\/?$/,                render: ticketsPage,       key: '/account' },
    { pattern: /^\/tickets\/new(?:\/([^/]+))?\/?$/,           render: ticketNewPage,     key: '/account' },
    { pattern: /^\/tickets\/([^/]+)\/?$/,       render: ticketDetailPage,  key: '/account' },
    { pattern: /^\/watch\/([^/]+)\/?$/,         render: watchResumePage,   key: '/account' },
    { pattern: /^\/history\/?$/,                render: historyPage,       key: '/account' },
    { pattern: /^\/transfer\/?$/,               render: transferPage,      key: '/account' },
];

let currentCleanup = null;


function readPath() {
    let raw = window.location.hash || '';
    if (raw.startsWith('#')) raw = raw.slice(1);

    if (!raw || /^tgWebApp[A-Z][A-Za-z]+=/.test(raw)) {
        return new URLSearchParams(window.location.search).get('view') === 'services' ? '/services' : '/';
    }

    raw = raw.split('?')[0].split('&')[0];
    if (!raw || raw === '/') return '/';
    if (!raw.startsWith('/')) raw = '/' + raw;
    return raw;
}

function notFound(view) {
    view.innerHTML = `
        <div class="empty">
            ${icon('xCircle', 'class="ico ico-xxl ico-muted"')}
            <h3>صفحه پیدا نشد</h3>
            <p class="muted">آدرس درخواستی موجود نیست.</p>
            <a href="#/" class="btn btn-primary mt-md">${icon('home', 'class="ico ico-leading"')}<span>بازگشت به خانه</span></a>
        </div>
    `;
}

async function dispatch() {
    const previousView = document.getElementById('view');
    if (!previousView) return;

    const path = readPath();
    const view = previousView.cloneNode(false);

    if (typeof currentCleanup === 'function') {
        try { currentCleanup(); } catch (_) {}
        currentCleanup = null;
    }
    previousView.replaceWith(view);

    let matched = null;
    let params = [];
    for (const r of routes) {
        const m = path.match(r.pattern);
        if (m) {
            matched = r;
            params = m.slice(1);
            break;
        }
    }

    document.querySelectorAll('.tab').forEach((t) => {
        const isActive = matched && t.dataset.route === matched.key;
        t.classList.toggle('is-active', !!isActive);
        if (isActive) t.setAttribute('aria-current', 'page');
        else t.removeAttribute('aria-current');
    });

    if (!matched) {
        notFound(view);
        return;
    }

    try {
        const cleanup = await matched.render(view, ...params);
        if (!view.isConnected) {
            if (typeof cleanup === 'function') cleanup();
            return;
        }
        if (typeof cleanup === 'function') currentCleanup = cleanup;
    } catch (err) {
        if (!view.isConnected) return;
        console.error('[route] render failed:', err);
        view.innerHTML = `
            <div class="empty">
                ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                <h3>خطا در بارگذاری صفحه</h3>
                <p class="muted">${escapeHtml(err && err.message ? err.message : 'unknown')}</p>
                <button class="btn btn-ghost mt-md" onclick="location.reload()">${icon('refresh', 'class="ico ico-leading"')}<span>تلاش مجدد</span></button>
            </div>
        `;
    }

    try { window.scrollTo({ top: 0, behavior: 'instant' in window ? 'instant' : 'auto' }); } catch (_) {}
}

export function start() {
    window.addEventListener('hashchange', dispatch);
    dispatch();
}

export function navigate(path) {
    if (!path.startsWith('#')) path = '#' + (path.startsWith('/') ? path : '/' + path);
    if (window.location.hash !== path) {
        window.location.hash = path;
    } else {
        dispatch();
    }
}

export function refresh() {
    dispatch();
}
