import { paymentResultHtml } from './payment-view.js?v=2';
import { escapeHtml, copyToClipboard, blobToDataUrl, toast } from './utils.js?v=0.0.53';
import { hapticImpact, hapticNotify, showConfirm } from './telegram.js?v=0.0.52';
import { icon } from './icons.js?v=0.0.52';
import { call, callForm } from './api.js?v=0.0.53';

import { getSession, isCurrentSession } from './state.js';

const POLL_MS = 8000;
const SETTLE_LIMIT_MS = 10 * 60 * 1000;
const AFTER_DEADLINE_SEC = 15 * 60;

export function verifyPendingFromError(err) {
    const obj = err && err.data && err.data.obj;
    if (err && err.status === 409 && obj && obj.code === 'verify_pending' && paymentOrderId(obj.pending?.order_id)) {
        return obj.pending;
    }
    return null;
}

export function renderVerifyPendingBanner(p, message) {
    const skew = Number(p.server_now || 0) > 0 ? Number(p.server_now) - Math.floor(Date.now() / 1000) : 0;
    const left = Math.max(0, Number(p.expires_at || 0) - (Math.floor(Date.now() / 1000) + skew));
    return `
        <div class="pending-banner" data-sbv-pending="${escapeHtml(p.order_id)}">
            <div class="pending-banner-head">
                ${icon('hourglass', 'class="ico ico-leading"')}
                <span>${escapeHtml(message || 'شما یک پرداخت ناتمام دارید. برای ایجاد پرداخت جدید، ابتدا پرداخت قبلی را تکمیل یا لغو کنید.')}</span>
            </div>
            <div class="pending-banner-grid">
                <div><span class="muted">کد پیگیری</span><span class="mono">${escapeHtml(p.order_id)}</span></div>
                <div><span class="muted">مبلغ قابل واریز</span><span class="mono accent">${fmt(p.payable_toman)} تومان</span></div>
                <div><span class="muted">باقی‌مانده</span><span class="mono">${p.resumable ? mmss(left) : '—'}</span></div>
            </div>
            <p class="muted" style="font-size:12px;margin:0 0 10px">${escapeHtml(p.status_label || '')}</p>
            <div class="pending-banner-actions">
                <button type="button" class="btn btn-primary btn-block" data-sbv-resume="${escapeHtml(p.order_id)}">
                    ${icon('arrowLeft', 'class="ico ico-leading"')}
                    <span>${p.resumable ? 'ادامه پرداخت قبلی' : 'مشاهده پرداخت قبلی'}</span>
                </button>
                ${p.cancellable ? `
                <button type="button" class="btn btn-ghost btn-block" data-sbv-cancel="${escapeHtml(p.order_id)}">
                    ${icon('close', 'class="ico ico-leading"')}
                    <span>لغو پرداخت قبلی</span>
                </button>` : ''}
            </div>
        </div>`;
}

export function paymentOrderId(value) {
    return typeof value === 'string' && value.trim() !== '' && !/[\uD800-\uDFFF]/u.test(value) ? value : '';
}

export function watchHref(orderId) {
    return `#/watch/${encodeURIComponent(orderId)}`;
}

export function wireStatusLink(link, onCurrent) {
    link.addEventListener('click', event => {
        if (!onCurrent()) {
            event.preventDefault();
        } else if (location.hash === link.getAttribute('href')) {
            event.preventDefault();
            window.dispatchEvent(new HashChangeEvent('hashchange'));
        }
    });
}

export function isSpecializedPayment(payment) {
    return ['tonpay_custom', 'atlaspay_custom'].includes(payment?.kind);
}

export async function mountSpecializedPayment(host, payment, flow, source) {
    const tonpay = payment.kind === 'tonpay_custom';
    const orderId = paymentOrderId(payment.order_id);
    if (!source.current() || !host.isConnected || !orderId) return;
    try {
        const module = tonpay ? await import('./pages/tonpay-custom.js?v=0.0.12') : await import('./pages/atlaspay-custom.js?v=0.0.5');
        if (!source.current() || !host.isConnected) {
            if (source.mounted() && host.isConnected) showRecovery(host, '', 'نشست تغییر کرده است', 'پرداخت را از حساب فعلی باز کنید.');
            return;
        }
        const view = document.createElement('div');
        host.replaceChildren(view);
        const start = tonpay ? module.startTonpayCustom : module.startAtlaspayCustom;
        return start(view, orderId, { mode: flow, initialView: payment.view });
    } catch (_) {
        if (source.current() && host.isConnected) showRecovery(host, orderId,
            'صفحهٔ پرداخت در دسترس نیست', 'وضعیت همین پرداخت را بررسی کنید.');
    }
}

export async function mountCryptoContinuation(host, status, source) {
    if (!source.current() || !host.isConnected || !paymentOrderId(status.order_id)) return;
    const module = await import('./pages/crypto-offline.js?v=7');
    if (!source.current() || !host.isConnected) return;
    return module.renderCryptoOffline(host, { resumedStatus: status });
}

export function paymentContext(anchor) {
    const session = getSession();
    const route = window.location.hash;
    const mounted = () => anchor.isConnected && route === window.location.hash;
    return { session, mounted, current: () => mounted() && Boolean(session.token) && isCurrentSession(session) };
}

function recoveryHtml(orderId, title, description, support) {
    return paymentResultHtml({
        tone: 'warning', title, text: description, orderId,
        actions: [
            ...(orderId ? [{ href: watchHref(orderId), label: 'بررسی همین پرداخت' }] : []),
            ...(support && orderId ? [{ href: '#/tickets', label: 'تماس با پشتیبانی' }] : []),
            { href: '#/account?payments=1', label: 'پیگیری پرداخت‌ها' },
            ...(!orderId ? [{ href: '#/history', label: 'تاریخچهٔ تراکنش‌ها' }] : []),
        ],
    });
}

export function showRecovery(host, orderId, title, description, { support = false } = {}) {
    host.innerHTML = recoveryHtml(orderId, title, description, support);
    if (orderId) {
        const session = getSession();
        wireStatusLink(host.querySelector('a'), () => {
            if (isCurrentSession(session)) return true;
            showRecovery(host, '', 'نشست تغییر کرده است', 'پرداخت را از حساب فعلی باز کنید.');
            return false;
        });
    }
    const heading = host.querySelector('h2, h3');
    if (heading) {
        heading.tabIndex = -1;
        heading.focus({ preventScroll: true });
    }
}

export async function cancelVerifyPayment(orderId) {
    if (!paymentOrderId(orderId)) throw new Error('Invalid payment reference');
    const response = await callForm('payment_reset', { order_id: orderId });
    if (response?.obj?.order_id !== orderId) throw new Error('Cancellation outcome unavailable');
}

function wireCancel(button, command) {
    if (!button) return;
    let active = false;
    button.addEventListener('click', async () => {
        if (active || button.disabled || !command.canStart()) return;
        active = true;
        button.disabled = true;
        hapticImpact('light');
        const confirmed = await showConfirm('این پرداخت لغو شود؟ اگر مبلغ را واریز کرده‌اید، لغو نکنید.').catch(() => false);
        if (!confirmed || !button.isConnected || !command.canStart()) {
            active = false;
            if (button.isConnected) button.disabled = false;
            return;
        }
        command.beforeSend();
        try {
            await cancelVerifyPayment(command.orderId);
            if (command.current()) command.done();
        } catch (_) {
            if (command.current()) command.unknown();
        } finally {
            command.checkSession();
        }
    });
}

export function wireCardCancellation(button, host, value, context, onCancelled) {
    const orderId = paymentOrderId(value);
    if (!orderId) return;
    const checkSession = () => {
        if (context.current()) return true;
        if (context.mounted()) showRecovery(host, '', 'نشست تغییر کرده است', 'پرداخت را از حساب فعلی باز کنید.');
        return false;
    };
    wireCancel(button, {
        orderId, canStart: checkSession, beforeSend: () => {}, current: context.current, checkSession,
        done: onCancelled,
        unknown: () => showRecovery(host, orderId, 'نتیجهٔ لغو مشخص نیست', 'ابتدا وضعیت همین پرداخت را بررسی کنید.'),
    });
}

const MAX_CARD_IMAGE_BYTES = 8 * 1024 * 1024;

export function validCardImage(file) {
    return file instanceof File && file.type.startsWith('image/') && file.size > 0 && file.size <= MAX_CARD_IMAGE_BYTES;
}

export function receiptForm(orderId, receipt, readCardEvidence) {
    const evidence = readCardEvidence?.();
    if (readCardEvidence && (!evidence || !/^\d{4}$/.test(evidence.last4)
        || (evidence.photo && !validCardImage(evidence.photo)))) return null;
    const form = new FormData();
    form.append('order_id', orderId);
    form.append('photo', receipt);
    if (evidence?.photo) form.append('card_photo', evidence.photo);
    if (evidence) form.append('card_last4', evidence.last4);
    return form;
}

export async function postCardForm(action, requestBody, context, orderId) {
    if (!context.current()) throw new Error('Card form context changed');
    const apiUrl = window.__APP_CONFIG__?.apiUrl || '/api';
    const response = await fetch(`${apiUrl}/miniapp.php?actions=${action}`, {
        method: 'POST', headers: { Authorization: `Bearer ${context.session.token}` }, body: requestBody,
    });
    const envelope = await response.json();
    if (!context.current() || !response.ok || envelope?.status !== true || envelope.obj?.order_id !== orderId) {
        throw new Error('Card command outcome unavailable');
    }
    return envelope;
}

const wiredBanners = new WeakSet();

export function wireVerifyPendingBanner(root, opts = {}) {
    root.querySelectorAll('[data-sbv-pending]').forEach(banner => {
        const orderId = paymentOrderId(banner.dataset.sbvPending);
        if (!orderId || wiredBanners.has(banner)) return;
        wiredBanners.add(banner);
        const context = paymentContext(banner);
        const checkSession = () => {
            if (context.current()) return true;
            if (context.mounted()) showRecovery(banner, '', 'نشست تغییر کرده است', 'پرداخت را از حساب فعلی باز کنید.');
            return false;
        };
        banner.querySelector('[data-sbv-resume]')?.addEventListener('click', () => {
            if (checkSession()) window.location.hash = watchHref(orderId);
        });
        wireCancel(banner.querySelector('[data-sbv-cancel]'), {
            orderId, canStart: checkSession, beforeSend: () => {}, current: context.current, checkSession,
            done: () => {
                hapticNotify('success');
                toast('پرداخت قبلی لغو شد.', 'success', 4000);
                banner.remove();
                opts.onCancelled?.();
            },
            unknown: () => showRecovery(banner, orderId, 'نتیجهٔ لغو مشخص نیست', 'ابتدا وضعیت همین پرداخت را بررسی کنید.'),
        });
    });
}

export function showVerifyPending(host, err, opts = {}) {
    const p = verifyPendingFromError(err);
    if (!p || !host) return false;
    const target = host.querySelector('#pay-result-host') || host;
    const wrap = document.createElement('div');
    wrap.innerHTML = renderVerifyPendingBanner(p, err.message);
    const old = target.querySelector('[data-sbv-pending]');
    if (old) old.remove();
    const banner = wrap.firstElementChild;
    target.prepend(banner);
    wireVerifyPendingBanner(target, opts);
    hapticNotify('warning');
    return true;
}

export function isVerifyPayment(d) {
    return !!(d && d.verify && typeof d.verify === 'object' && Number(d.verify.payable_rial) > 0);
}

function fmt(n) {
    return Number(n || 0).toLocaleString('en-US');
}

function mmss(sec) {
    const s = Math.max(0, Math.floor(sec));
    const m = Math.floor(s / 60);
    const r = s % 60;
    return `${m}:${String(r).padStart(2, '0')}`;
}

export function verifyAmountHtml(d) {
    const v = d.verify;
    const rial = String(Math.round(Number(v.payable_rial) || 0));
    const canCancel = String(v.state || '') === 'open' && String(v.verify_status || '') === 'waiting';
    return `
        <section class="sbv-box sbv-compact">
            <div class="sbv-heading"><span class="sbv-live-dot"></span><span>تأیید خودکار واریز</span><span class="sbv-expiry" title="زمان باقی‌مانده تا انقضای پرداخت">${icon('clock')} مهلت <b data-sbv-left>—</b></span></div>
            <div class="sbv-payable"><span>دقیقاً این مبلغ را واریز کن</span><strong>${fmt(v.payable_rial)} <small>ریال</small></strong><span class="sbv-toman">${fmt(v.payable_toman)} تومان</span></div>
            <button type="button" class="btn btn-primary btn-block sbv-copy-rial" data-copy="${escapeHtml(rial)}">${icon('copy')} <span>کپی مبلغ به ریال</span></button>
            <p class="sbv-short-notice">${icon('info')} مبلغ را یکجا و دقیق واریز کن؛ واریز کمتر، بیشتر یا چندمرحله‌ای خودکار تأیید نمی‌شود.</p>
            <details class="sbv-breakdown"><summary>جزئیات مبلغ و کارمزد ${icon('chevronDown')}</summary><div class="sbv-breakdown-row"><span>مبلغ شارژ / سفارش</span><b>${fmt(v.principal_toman)} تومان</b></div><div class="sbv-breakdown-row"><span>کارمزد شناسایی</span><b>${fmt(v.fee_toman)} تومان</b></div><p>کارمزد شناسایی به موجودی یا مبلغ سفارش اضافه نمی‌شود و بازگردانده نمی‌شود.</p><div class="sbv-breakdown-row"><span>مهلت واریز</span><b>تا ساعت ${escapeHtml(v.expires_at_clock || '')}</b></div><div class="sbv-breakdown-row"><span>کد پیگیری</span><b dir="ltr">${escapeHtml(d.order_id || '')}</b></div></details>
            <p class="sbv-fee-note">شامل ${fmt(v.fee_toman)} تومان کارمزد شناساییِ غیرقابل‌برگشت</p>
            <div class="sbv-bottom"><span data-sbv-status role="status">در انتظار واریز · بررسی خودکار فعال</span>${canCancel ? `<button type="button" class="sbv-cancel-pay" data-order="${escapeHtml(d.order_id || '')}">لغو پرداخت</button>` : ''}</div>
            ${paymentOrderId(d.order_id) ? `<a class="btn btn-ghost btn-block mt-sm" href="${watchHref(d.order_id)}" data-sbv-status-link>بررسی همین پرداخت</a>` : ''}
        </section>`;
}

export function verifyReceiptNoteHtml(d) {
    const v = d.verify;
    return `<p class="muted" style="font-size:13px" data-sbv-receipt-note>اگر پرداخت شما تا ساعت ${escapeHtml(v.receipt_after_clock || '')} به‌صورت خودکار تأیید نشد، می‌توانید رسید را ارسال کنید.</p>`;
}

function createTracker(orderId, context, opts) {
    let timer;
    let polling = false;
    let stopped = false;
    let settlingSince = null;
    let lastKind = '';
    let deadline = Number(opts.expiresAt);
    const statusView = import('./pending-payment-view.js?v=3');

    function stop() {
        stopped = true;
        clearInterval(timer);
        window.removeEventListener('hashchange', stop);
    }

    async function poll() {
        if (stopped) return;
        if (!opts.checkSession()) return stop();
        if (polling || opts.busy()) return;
        polling = true;
        try {
            const [response, { describePayment }] = await Promise.all([
                call('payment_status', { params: { order_id: orderId } }), statusView,
            ]);
            if (stopped || !opts.checkSession() || opts.busy()) return;
            const info = response?.obj;
            const outcome = describePayment(info, orderId, opts.flow);
            const { kind } = outcome;
            deadline = Number(info?.verify?.expires_at) || deadline;
            const settling = kind === 'settling' || kind === 'processing';
            const awaitingReceipt = kind === 'waiting' || kind === 'receipt';
            if (settling && lastKind !== kind) settlingSince = Date.now();
            if ((settling && Date.now() - settlingSince > SETTLE_LIMIT_MS)
                || (awaitingReceipt && deadline > 0 && Date.now() / 1000 > deadline + AFTER_DEADLINE_SEC)) {
                stop();
                opts.finish(null, 'پیگیری خودکار متوقف شد', 'برای دریافت نتیجه، وضعیت همین پرداخت را بررسی کنید.');
                return;
            }
            if (settling || awaitingReceipt) {
                opts.update(outcome, lastKind !== kind);
                lastKind = kind;
                return;
            }
            stop();
            opts.finish(outcome);
        } catch (_) {
            if (!stopped && opts.checkSession()) opts.readFailed();
        } finally {
            polling = false;
        }
    }

    if (context.current()) {
        timer = setInterval(poll, POLL_MS);
        window.addEventListener('hashchange', stop);
        void poll();
    }
    return stop;
}

function resultHtml(orderId, outcome, reviewSamePayment) {
    const { kind, title, text, receipt, href, flow } = outcome;
    const success = ['ready', 'applied', 'recharged'].includes(kind);
    return paymentResultHtml({
        tone: success ? 'success' : 'warning',
        title, text: [receipt, text].filter(Boolean).join(' '), orderId,
        actions: [
            ...(href ? [{ href, label: 'مشاهدهٔ همین اشتراک' }] : []),
            ...(reviewSamePayment && !success ? [{ href: watchHref(orderId), label: 'بررسی همین پرداخت' }] : []),
            ...(!href && flow && flow !== 'recharge' ? [{ href: '#/services', label: 'اشتراک‌های من' }] : []),
            { href: '#/account?payments=1', label: 'پیگیری پرداخت‌ها' },
        ],
    });
}

export function showPaymentOutcome(host, orderId, outcome, context, reviewSamePayment = false) {
    host.innerHTML = resultHtml(orderId, outcome, reviewSamePayment);
    const heading = host.querySelector('h2, h3');
    if (heading) {
        heading.tabIndex = -1;
        heading.focus({ preventScroll: true });
    }
    for (const link of host.querySelectorAll('a[href^="#/services/"], a[href^="#/watch/"]')) wireStatusLink(link, () => {
        if (context.current()) return true;
        if (context.mounted()) showRecovery(host, '', 'نشست تغییر کرده است', 'پرداخت را از حساب فعلی باز کنید.');
        return false;
    });
}

export function wireVerify(view, d, opts = {}) {
    const orderId = paymentOrderId(d.order_id);
    const owner = view.querySelector('.sbv-box');
    if (!orderId || !owner) return () => {};
    const context = paymentContext(owner);
    const host = view.querySelector('#pay-result-host') || view;
    const v = d.verify;
    const skew = Number(v.server_now || 0) > 0 ? Number(v.server_now) - Math.floor(Date.now() / 1000) : 0;
    const now = () => Math.floor(Date.now() / 1000) + skew;
    const $left = owner.querySelector('[data-sbv-left]');
    const $status = owner.querySelector('[data-sbv-status]');
    const note = view.querySelector('[data-sbv-receipt-note]');
    const pick = view.querySelector('#receipt-pick');
    const submit = view.querySelector('#receipt-submit');
    const cancel = owner.querySelector('.sbv-cancel-pay');
    const zone = pick?.closest('.receipt-upload-zone');
    zone?.classList.add('sbv-receipt-zone');
    let busy = false;
    let evidenceLocked = false;
    let previewFile = null;
    let inputMessage = '';
    let clock;
    let stopTracker = () => {};

    function stop() {
        stopTracker();
        clearInterval(clock);
        window.removeEventListener('hashchange', stop);
    }

    function checkSession() {
        if (context.current()) return true;
        stop();
        if (context.mounted()) showRecovery(host, '', 'نشست تغییر کرده است', 'پرداخت را از حساب فعلی باز کنید.');
        return false;
    }
    const statusLink = owner.querySelector('[data-sbv-status-link]');
    if (statusLink) wireStatusLink(statusLink, () => checkSession() && !busy);

    const canUpload = () => !busy && !evidenceLocked && v.state === 'open' && v.verify_status === 'waiting'
        && now() >= Number(v.receipt_after) && now() < Number(v.expires_at);
    const canCancel = () => cancel?.isConnected && !busy && !evidenceLocked && now() < Number(v.expires_at);

    function renderClock() {
        if (!checkSession()) return;
        const left = Number(v.expires_at) - now();
        if ($left) $left.textContent = left > 0 ? mmss(left) : 'پایان مهلت';
        const enabled = canUpload();
        if (zone) zone.dataset.receiptReady = String(enabled);
        if (pick) pick.disabled = !enabled;
        if (submit) submit.disabled = !enabled || !previewFile;
        if (cancel && left <= 0) cancel.remove();
        if (note && !evidenceLocked) {
            const wait = Number(v.receipt_after) - now();
            const text = left <= 0 ? 'مهلت این پرداخت به پایان رسیده است.'
                : wait > 0 ? `ارسال رسید تا ${mmss(wait)} دیگر فعال می‌شود.`
                    : inputMessage || 'اگر پرداخت هنوز تأیید نشده است، می‌توانید رسید را ارسال کنید.';
            if (note.textContent !== text) note.textContent = text;
        }
    }

    function unknown(title) {
        stop();
        showRecovery(host, orderId, title, 'پیش از اقدام دیگری، وضعیت همین پرداخت را بررسی کنید.');
    }

    wireCancel(cancel, {
        orderId, current: context.current, checkSession,
        canStart: () => checkSession() && canCancel(),
        beforeSend: () => { busy = true; renderClock(); },
        done: () => {
            stop();
            hapticNotify('success');
            showRecovery(host, orderId, 'پرداخت لغو شد', 'این پرداخت دیگر قابل واریز نیست.');
        },
        unknown: () => unknown('نتیجهٔ لغو مشخص نیست'),
    });

    view.querySelectorAll('.sbv-copy-rial, .copy-btn-cart').forEach(button => {
        button.addEventListener('click', async () => {
            if (!checkSession()) return;
            const copied = await copyToClipboard(button.dataset.copy || '');
            if (checkSession()) toast(copied ? 'کپی شد' : 'کپی ممکن نیست', copied ? 'success' : 'error', 3000);
        });
    });

    if (zone && submit) {
        const input = zone.querySelector('[type="file"]');
        const preview = zone.querySelector('#receipt-preview');
        const image = zone.querySelector('#receipt-preview-img');
        pick.addEventListener('click', () => { if (checkSession() && canUpload()) input.click(); });
        input.addEventListener('change', async () => {
            previewFile = null;
            inputMessage = '';
            preview.classList.add('hidden');
            image.removeAttribute('src');
            renderClock();
            if (!checkSession() || !canUpload()) return;
            const file = input.files[0];
            if (!file) return;
            if (!validCardImage(file)) {
                input.value = '';
                inputMessage = 'یک تصویر معتبر تا حجم ۸ مگابایت انتخاب کنید.';
                renderClock();
                return;
            }
            try {
                const url = await blobToDataUrl(file);
                if (!checkSession() || !canUpload() || input.files[0] !== file) return;
                previewFile = file;
                image.src = url;
                preview.classList.remove('hidden');
                renderClock();
            } catch (_) {
                if (checkSession() && input.files[0] === file) toast('نمایش پیش‌نمایش تصویر ممکن نیست', 'error', 3000);
            }
        });
        submit.addEventListener('click', async () => {
            if (!checkSession() || !canUpload() || !previewFile || input.files[0] !== previewFile) return;
            const body = receiptForm(orderId, previewFile, opts.cardEvidence);
            if (!body) {
                toast('تصویر معتبر کارت و چهار رقم آخر را بررسی کنید.', 'warn', 4000);
                return;
            }
            busy = true;
            renderClock();
            try {
                await postCardForm('payment_receipt', body, context, orderId);
                if (!checkSession()) return;
                evidenceLocked = true;
                previewFile = null;
                input.value = '';
                image.removeAttribute('src');
                preview.classList.add('hidden');
                cancel?.remove();
                if (note) note.textContent = 'رسید برای بررسی ارسال شد. نتیجهٔ پرداخت جداگانه بررسی می‌شود.';
                $status.textContent = 'رسید ارسال شد';
                hapticNotify('success');
            } catch (_) {
                if (checkSession()) unknown('نتیجهٔ ارسال رسید مشخص نیست');
            } finally {
                busy = false;
                if (context.current()) renderClock();
            }
        });
    }

    renderClock();
    clock = setInterval(renderClock, 1000);
    window.addEventListener('hashchange', stop);
    stopTracker = createTracker(orderId, context, {
        flow: opts.flow || (opts.purchaseUsername ? 'direct_buy' : undefined), expiresAt: v.expires_at,
        checkSession, busy: () => busy,
        update(outcome, changed) {
            if (outcome.kind === 'waiting' && evidenceLocked) return;
            if (outcome.kind !== 'waiting') {
                evidenceLocked = true;
                cancel?.remove();
                if (note) note.textContent = outcome.text || outcome.title;
                renderClock();
            }
            if (changed && $status) $status.textContent = outcome.title;
        },
        finish(outcome, title, description) {
            stop();
            if (!outcome || outcome.kind === 'unknown') {
                showRecovery(host, orderId, title || outcome.title, description || outcome.text);
                return;
            }
            const restoreFocus = host.contains(document.activeElement);
            host.innerHTML = resultHtml(orderId, outcome);
            const heading = host.querySelector('h2, h3');
            if (restoreFocus && heading) {
                heading.tabIndex = -1;
                heading.focus({ preventScroll: true });
            }
            host.querySelectorAll('a[href^="#/services/"]').forEach(link => link.addEventListener('click', event => {
                if (isCurrentSession(context.session)) return;
                event.preventDefault();
                showRecovery(host, '', 'نشست تغییر کرده است', 'پرداخت را از حساب فعلی باز کنید.');
            }));
            if (['ready', 'applied', 'recharged'].includes(outcome.kind)) opts.onSuccess?.();
        },
        readFailed() {
            if ($status) $status.textContent = 'وضعیت تازه دریافت نشد. پیگیری ادامه دارد.';
        },
    });
    return stop;
}

export function mountVerifiedCard(view, payment, renderCard, options = {}) {
    if (payment?.kind !== 'carttocart' || !isVerifyPayment(payment)
        || payment.card_verify_required || !paymentOrderId(payment.order_id)) return false;
    const host = view.querySelector('#pay-result-host');
    if (!host) return false;
    host.innerHTML = renderCard(payment);
    wireVerify(view, payment, options);
    const heading = host.querySelector('h2, h3');
    if (heading) {
        heading.tabIndex = -1;
        heading.focus({ preventScroll: true });
    }
    return true;
}
