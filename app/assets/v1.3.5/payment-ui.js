import { bankDestinationHtml, paymentAmountHtml, paymentResultHtml } from './payment-view.js?v=2';
import { escapeHtml, copyToClipboard, toast, blobToDataUrl, rialCopyValue } from './utils.js?v=0.0.53';
import { hapticImpact, hapticNotify, isDesktopPlatform } from './telegram.js?v=0.0.52';
import { icon } from './icons.js?v=0.0.52';
import { isCurrentSession } from './state.js';
import {
    isVerifyPayment, verifyAmountHtml, verifyReceiptNoteHtml, wireVerify, showVerifyPending,
    paymentOrderId, paymentContext, showRecovery, validCardImage, receiptForm, postCardForm,
} from './card-verify.js?v=0.0.9';

export function iconForMethod(m) {
    const id = String(m.id || '').toLowerCase();
    if (id.startsWith('carttocart'))   return 'creditCard';
    if (id === 'iranpay2')             return 'tronado';
    if (id === 'tonpay')               return 'tronado';
    if (id === 'rialit')               return 'tronado';
    if (id === 'tetraminator')         return 'tronado';
    if (id === 'cubepay')              return 'tronado';
    if (id === 'blupal')               return 'tronado';
    if (id === 'variza')               return 'tronado';
    if (id === 'abangateway')          return 'tronado';
    if (id === 'atlaspay')             return 'tronado';
    if (id.startsWith('iranpay'))      return 'flower';
    if (id === 'zarinpal')             return 'coin';
    if (id === 'plisio')               return 'exchange';
    if (id === 'nowpayment')           return 'exchange';
    if (id === 'digitaltron')          return 'exchange';
    if (id === 'paymentnotverify')     return 'checkCircle';
    if (id === 'startelegrams')        return 'star';
    return 'creditCard';
}

export function methodLabel(m) {
    const id = String(m || '').toLowerCase();
    if (id === 'plisio')                    return 'Plisio';
    if (id === 'nowpayment')                return 'NowPayments';
    if (id === 'digitaltron')               return 'هش‌چکر';
    if (id === 'arze digital offline')      return 'هش‌چکر';
    if (id === 'cart to cart' || id === 'carttocart_pv') return 'کارت‌به‌کارت';
    if (id === 'iranpay2')                  return 'ترونادو';
    if (id === 'tonpay')                    return 'تون‌پی';
    if (id === 'rialit')                    return '💚 ریالیت';
    if (id === 'tetraminator')              return '💎 تترامیناتور';
    if (id === 'cubepay')                   return 'کیوب‌پی';
    if (id === 'blupal')                    return 'بلوپال';
    if (id === 'variza')                    return 'واریزا';
    if (id === 'abangateway')               return 'آبان گیت وی';
    if (id === 'atlaspay')                  return 'اطلس‌پی';
    if (id === 'zarinpal')                  return 'زرین‌پال';
    return m || 'پرداخت';
}


export function exchangeSvgIcon(extraClass = 'ico-accent') {
    return `<svg viewBox="0 0 16 16" xmlns="http://www.w3.org/2000/svg" class="ico ${extraClass}" fill="currentColor" aria-hidden="true"><path d="M0 5a5.002 5.002 0 0 0 4.027 4.905 6.46 6.46 0 0 1 .544-2.073C3.695 7.536 3.132 6.864 3 5.91h-.5v-.426h.466V5.05c0-.046 0-.093.004-.135H2.5v-.427h.511C3.236 3.24 4.213 2.5 5.681 2.5c.316 0 .59.031.819.085v.733a3.46 3.46 0 0 0-.815-.082c-.919 0-1.538.466-1.734 1.252h1.917v.427h-1.98c-.003.046-.003.097-.003.147v.422h1.983v.427H3.93c.118.602.468 1.03 1.005 1.229a6.5 6.5 0 0 1 4.97-3.113A5.002 5.002 0 0 0 0 5zm16 5.5a5.5 5.5 0 1 1-11 0 5.5 5.5 0 0 1 11 0zm-7.75 1.322c.069.835.746 1.485 1.964 1.562V14h.54v-.62c1.259-.086 1.996-.74 1.996-1.69 0-.865-.563-1.31-1.57-1.54l-.426-.1V8.374c.54.06.884.347.966.745h.948c-.07-.804-.779-1.433-1.914-1.502V7h-.54v.629c-1.076.103-1.808.732-1.808 1.622 0 .787.544 1.288 1.45 1.493l.358.085v1.78c-.554-.08-.92-.376-1.003-.787H8.25zm1.96-1.895c-.532-.12-.82-.364-.82-.732 0-.41.311-.719.824-.809v1.54h-.005zm.622 1.044c.645.145.943.38.943.796 0 .474-.37.8-1.02.86v-1.674l.077.018z"/></svg>`;
}

export function stripEmoji(s) {
    return String(s || '')
        .replace(/^[\u{1F000}-\u{1FFFF}\u{2600}-\u{27BF}\u{2300}-\u{23FF}\u{1F300}-\u{1F9FF}\s]+/u, '')
        .replace(/[\u{1F000}-\u{1FFFF}\u{2600}-\u{27BF}\u{2300}-\u{23FF}\u{1F300}-\u{1F9FF}]+$/u, '')
        .trim();
}

export function fmtNum(n) {
    return Number(n || 0).toLocaleString('fa-IR');
}

export function openLink(url, opts) {
    const tg = window.Telegram && window.Telegram.WebApp;
    const u = String(url || '');
    if (!u) return;
    if (isDesktopPlatform()) {
        if (tg && typeof tg.openLink === 'function') {
            tg.openLink(u);
        } else {
            window.open(u, '_blank', 'noopener');
        }
        return;
    }
    const keepMiniAppOpen = !!(opts && opts.keepMiniAppOpen);
    const isTme = u.startsWith('https://t.me/') || u.startsWith('http://t.me/');
    if (!keepMiniAppOpen && tg && isTme && typeof tg.openTelegramLink === 'function') {
        tg.openTelegramLink(u);
    } else if (tg && typeof tg.openLink === 'function') {
        tg.openLink(u);
    } else {
        window.open(u, '_blank', 'noopener');
    }
}


export function renderMethodCard(m) {
    const key = iconForMethod(m);
    const visual = (key === 'exchange')
        ? exchangeSvgIcon('ico-accent')
        : icon(key, 'class="ico ico-accent"');
    return `
        <button type="button" class="pay-card" data-method="${escapeHtml(m.id)}">
            ${visual}
            <span class="pay-label">${escapeHtml(stripEmoji(m.label))}</span>
            ${icon('chevronLeft', 'class="ico pay-arrow"')}
        </button>`;
}

export function renderCardToCard(d) {
    const fmtCard = (full, last4) => {
        const raw = String(full || '').replace(/\s+/g, '');
        if (raw) return raw.replace(/(\d{4})(?=\d)/g, '$1 ');
        return last4 ? '**** **** **** ' + String(last4) : '—';
    };
    const copyVal = (full, last4) => String(full || '').replace(/\s+/g, '') || String(last4 || '');

    const ordinals = ['اول', 'دوم', 'سوم', 'چهارم', 'پنجم', 'ششم', 'هفتم', 'هشتم', 'نهم', 'دهم'];
    const cardLabel = (i) => 'کارت ' + (ordinals[i] || String(i + 1));

    const isDirect = d.display_mode === 'direct';

    let cards = Array.isArray(d.cards) ? d.cards.filter((c) => c && (c.number || c.last4)) : [];
    if (!cards.length) {
        cards = [{ number: d.card_number, last4: d.card_number_last4, name: d.name_card }];
    }
    const isMulti = isDirect && cards.length >= 2;

    const cardBlock = isMulti
        ? `<div class="pay-bank-stack">${cards.map((c, i) => bankDestinationHtml(fmtCard(c.number, c.last4), c.name, copyVal(c.number, c.last4), cardLabel(i))).join('')}</div>`
        : bankDestinationHtml(fmtCard(cards[0].number, cards[0].last4), cards[0].name, copyVal(cards[0].number, cards[0].last4), 'کارت مقصد', 'card-num-display');

    return `
        <div class="card-section cart-info-card payment-detail">
            <div class="cart-banner">
                ${icon('creditCard', 'class="ico ico-xxl ico-accent"')}
                <h3>کارت‌به‌کارت — اطلاعات واریز</h3>
                <p class="muted center" style="font-size:12px">${escapeHtml(d.message || 'مبلغ را به کارت زیر واریز کنید.')}</p>
            </div>

            ${cardBlock}

            ${isVerifyPayment(d) ? verifyAmountHtml(d) : `
            ${paymentAmountHtml(d)}

            ${d.auto_confirm ? `
                <div class="callout mt-md">
                    ${icon('info', 'class="ico ico-leading"')}
                    <span>مبلغ دقیقاً همانطور که نمایش داده شده واریز شود — تأیید خودکار است.</span>
                </div>` : ''}`}

            <div class="card-section mt-md receipt-upload-zone">
                <p class="section-title">${icon('fileText')} ارسال رسید پرداخت</p>
                <p class="muted" style="font-size:13px">پس از واریز، عکس رسید را آپلود کنید تا برای ادمین ارسال شود.</p>${isVerifyPayment(d) ? verifyReceiptNoteHtml(d) : ''}

                <input type="file" id="receipt-file" accept="image/*" style="display:none" />
                <button type="button" id="receipt-pick" class="btn btn-primary btn-block mt-sm">
                    ${icon('download', 'class="ico ico-leading"')}
                    <span>انتخاب عکس رسید</span>
                </button>

                <div id="receipt-preview" class="hidden mt-sm">
                    <img id="receipt-preview-img" alt="پیش‌نمایش" class="receipt-preview-img" />
                    <button type="button" id="receipt-submit" class="btn btn-primary btn-block mt-sm">
                        ${icon('send', 'class="ico ico-leading"')}
                        <span class="receipt-submit-label">ارسال رسید برای ادمین</span>
                    </button>
                </div>

                <p class="muted mono mt-md" style="font-size:11px">کد پیگیری: ${escapeHtml(d.order_id)}</p>
            </div>
        </div>`;
}

export function wireCardToCard(view, d, opts = {}) {
    if (isVerifyPayment(d)) return wireVerify(view, d, opts);

    const orderId = paymentOrderId(d.order_id);
    const host = view.querySelector('#pay-result-host') || view;
    const owner = view.querySelector('.receipt-upload-zone');
    if (!orderId || !owner) return () => {};
    const context = paymentContext(owner);
    const successCta = opts.successCta || { href: '#/account', label: 'بازگشت به حساب' };
    const input = owner.querySelector('#receipt-file');
    const pick = owner.querySelector('#receipt-pick');
    const preview = owner.querySelector('#receipt-preview');
    const image = owner.querySelector('#receipt-preview-img');
    const submit = owner.querySelector('#receipt-submit');
    let previewFile = null;
    let writing = false;

    function stopLeaveReset() {
        window.removeEventListener('hashchange', onLeaveReset);
        window.removeEventListener('pagehide', onLeaveReset);
    }

    function onLeaveReset() {
        stopLeaveReset();
        // Keep the idle legacy abandon command bound to the session that opened this form.
        if (writing || !view.contains(owner) || !isCurrentSession(context.session) || !context.session.token) return;
        const body = new FormData();
        body.append('order_id', orderId);
        const apiUrl = window.__APP_CONFIG__?.apiUrl || '/api';
        void fetch(`${apiUrl}/miniapp.php?actions=payment_reset`, {
            method: 'POST', headers: { Authorization: `Bearer ${context.session.token}` }, body, keepalive: true,
        }).catch(() => {});
    }

    window.addEventListener('hashchange', onLeaveReset);
    window.addEventListener('pagehide', onLeaveReset);

    function checkSession() {
        if (context.current()) return true;
        stopLeaveReset();
        if (context.mounted()) showRecovery(host, '', 'نشست تغییر کرده است', 'پرداخت را از حساب فعلی باز کنید.');
        return false;
    }

    view.querySelectorAll('.copy-btn-cart, .copy-btn-amount').forEach(button => {
        button.addEventListener('click', async () => {
            if (!checkSession()) return;
            const copied = await copyToClipboard(button.dataset.copy || '');
            if (checkSession()) toast(copied ? 'کپی شد' : 'کپی ممکن نیست', copied ? 'success' : 'error', 3000);
        });
    });

    submit.disabled = true;
    pick.addEventListener('click', () => { if (!writing && checkSession()) input.click(); });
    input.addEventListener('change', async () => {
        if (writing || !checkSession()) return;
        const file = input.files[0];
        previewFile = null;
        submit.disabled = true;
        preview.classList.add('hidden');
        image.removeAttribute('src');
        if (!file) return;
        if (!validCardImage(file)) {
            input.value = '';
            toast('یک تصویر معتبر تا حجم ۸ مگابایت انتخاب کنید.', 'warn', 4000);
            return;
        }
        try {
            const url = await blobToDataUrl(file);
            if (!checkSession() || input.files[0] !== file || writing) return;
            previewFile = file;
            image.src = url;
            preview.classList.remove('hidden');
            submit.disabled = false;
        } catch (_) {
            if (checkSession() && input.files[0] === file) toast('نمایش پیش‌نمایش تصویر ممکن نیست', 'error', 3000);
        }
    });

    submit.addEventListener('click', async () => {
        if (writing || !checkSession() || !previewFile || input.files[0] !== previewFile) return;
        const body = receiptForm(orderId, previewFile, opts.cardEvidence);
        if (!body) {
            toast('تصویر معتبر کارت و چهار رقم آخر را بررسی کنید.', 'warn', 4000);
            return;
        }
        writing = true;
        submit.disabled = true;
        pick.disabled = true;
        submit.querySelector('.receipt-submit-label').textContent = 'در حال ارسال…';
        // Once the receipt is dispatched, abandon must not issue an overlapping reset.
        stopLeaveReset();
        let envelope;
        try {
            envelope = await postCardForm('payment_receipt', body, context, orderId);
        } catch (_) {
            if (checkSession()) showRecovery(host, orderId, 'نتیجهٔ ارسال رسید مشخص نیست', 'ابتدا وضعیت همین پرداخت را بررسی کنید.');
            return;
        }
        if (!checkSession()) return;
        hapticNotify('success');
        const text = opts.successText || 'رسید برای بررسی ارسال شد. نتیجهٔ پرداخت جداگانه بررسی می‌شود.';
        host.innerHTML = paymentResultHtml({
            tone: 'receipt', title: 'رسیدت با موفقیت ارسال شد', text, orderId,
            actions: [{ href: successCta.href, label: successCta.label }, { href: '#/', label: 'خانه' }],
        });
        const form = view.querySelector('#pay-form-host');
        if (form) form.innerHTML = '';
        opts.onSuccess?.(envelope);
    });
    return stopLeaveReset;
}

let _gatewayWatchModulePromise = null;
function loadGatewayWatch() {
    if (_gatewayWatchModulePromise) return _gatewayWatchModulePromise;
    _gatewayWatchModulePromise = import('./pages/gateway-watch.js?v=4');
    return _gatewayWatchModulePromise;
}

let _successModulePromise = null;
function loadSuccessModule() {
    if (_successModulePromise) return _successModulePromise;
    const cfg = (typeof window !== 'undefined' && window.__APP_CONFIG__) || {};
    const ver = (cfg.version || cfg.cacheBust || Date.now()).toString();
    try {
        const url = new URL('./pages/service-success.js', import.meta.url);
        url.searchParams.set('v', ver);
        _successModulePromise = import(url.href).catch(() => {
            _successModulePromise = null;
            return import('./pages/service-success.js');
        });
    } catch (e) {
        _successModulePromise = import('./pages/service-success.js');
    }
    return _successModulePromise;
}


function isAutoConfirmGateway(methodId) {
    const id = String(methodId || '').toLowerCase();
    return (
        id === 'plisio' || id === 'nowpayment' || id === 'digitaltron' ||
        id.startsWith('iranpay') || id === 'tonpay' || id === 'rialit' || id === 'tetraminator' || id === 'cubepay' ||
        id === 'zarinpal' || id === 'blupal' || id === 'variza' || id === 'abangateway' || id === 'atlaspay'
    );
}

function isCryptoMethod(methodId) {
    const id = String(methodId || '').toLowerCase();
    return id === 'plisio' || id === 'nowpayment' || id === 'digitaltron';
}

function gatewayTimeoutSec(methodId) {
    const id = String(methodId || '').toLowerCase();
    if (id === 'cubepay') return 3600;
    if (id === 'variza') return 3600;
    if (id === 'atlaspay') return 1200;
    if (id === 'tonpay') return 86400;
    if (id === 'rialit') return 1800;
    if (id === 'tetraminator') return 3600;
    return 1800;
}


function renderGatewaySuccess(view, statusObj, opts) {
    const isDirectBuy = !!opts.purchaseUsername;
    if (isDirectBuy) {
        if (statusObj.is_service_ready && statusObj.service) {
            loadSuccessModule().then((mod) => {
                if (mod && typeof mod.renderServiceSuccess === 'function') {
                    mod.renderServiceSuccess(view, {
                        order_id: statusObj.order_id,
                        service: statusObj.service,
                    }, {
                        productName: statusObj.service.product_name || '',
                        panelName: statusObj.service.panel_name || '',
                    });
                } else {
                    renderFulfillmentPending(view, statusObj);
                }
            }).catch(() => renderFulfillmentPending(view, statusObj));
        } else {
            renderFulfillmentPending(view, statusObj);
        }
        return;
    }

    renderGenericSuccess(view, statusObj, opts);
}

function renderFulfillmentPending(view, statusObj) {
    view.innerHTML = `
        <article class="payment-flow gateway-result payment-outcome" data-outcome="warning">
            <header class="card-window-bar">
                <span class="dots"><span></span><span></span><span></span></span>
                <span class="window-url">faoxima/payment/pending</span>
            </header>
            <div class="card-body" style="text-align:center;padding:22px">
                <div style="font-size:42px;line-height:1;color:var(--yellow);margin:4px 0 10px">
                    ${icon('hourglass', 'class="ico ico-xxl ico-warn"')}
                </div>
                <h2 style="margin:6px 0;font-size:18px">پرداخت تایید شد</h2>
                <p class="muted">اشتراک شما در حال آماده‌سازی است و هنوز فعال‌شدن آن تایید نشده است. نتیجه نهایی در بخش سفارش‌های شما نمایش داده می‌شود.</p>
                <div class="kv mt-md">
                    <span class="kv-label">کد پیگیری</span>
                    <span class="kv-value mono gold">${escapeHtml(statusObj.order_id || '—')}</span>
                </div>
                <div class="row-spread mt-md stack-on-mobile" style="gap:10px">
                    <a href="#/account" class="btn btn-primary btn-block" style="flex:1">حساب من</a>
                    <a href="#/buy" class="btn btn-ghost btn-block" style="flex:1">خرید اشتراک</a>
                </div>
            </div>
        </article>`;
}

function renderGenericSuccess(view, statusObj, opts) {
    const amount = Number(statusObj.amount || 0).toLocaleString('en-US');
    view.innerHTML = `
        <article class="payment-flow gateway-result payment-outcome" data-outcome="success">
            <header class="card-window-bar">
                <span class="dots"><span></span><span></span><span></span></span>
                <span class="window-url">faoxima/payment/success</span>
            </header>
            <div class="card-body" style="text-align:center;padding:22px">
                <div style="font-size:42px;line-height:1;color:var(--green);margin:4px 0 10px">
                    ${icon('checkCircle', 'class="ico ico-xxl ico-success"')}
                </div>
                <h2 style="margin:6px 0;font-size:18px">پرداخت تایید شد</h2>
                <p class="muted">مبلغ ${escapeHtml(amount)} تومان به حساب شما اضافه شد.</p>
                <div class="kv mt-md">
                    <span class="kv-label">کد پیگیری</span>
                    <span class="kv-value mono gold">${escapeHtml(statusObj.order_id || '—')}</span>
                </div>
                <div class="row-spread mt-md stack-on-mobile" style="gap:10px">
                    <a href="#/account" class="btn btn-primary btn-block" style="flex:1">حساب من</a>
                    <a href="#/buy" class="btn btn-ghost btn-block" style="flex:1">خرید اشتراک</a>
                </div>
            </div>
        </article>`;
}

function renderGatewayFail(view, statusObj, opts) {
    const reason = statusObj.reason || 'پرداخت تایید نشد';
    view.innerHTML = `
        <article class="payment-flow gateway-result payment-outcome" data-outcome="danger">
            <header class="card-window-bar">
                <span class="dots"><span></span><span></span><span></span></span>
                <span class="window-url">faoxima/payment/fail</span>
            </header>
            <div class="card-body" style="text-align:center;padding:22px">
                <div style="font-size:42px;line-height:1;color:var(--red);margin:4px 0 10px">
                    ${icon('xCircle', 'class="ico ico-xxl ico-warn"')}
                </div>
                <h2 style="margin:6px 0;font-size:18px">پرداخت ناموفق بود</h2>
                <p class="muted">${escapeHtml(reason)}</p>
                <p class="muted mt-sm" style="font-size:12px">
                    کد پیگیری: <span class="mono">${escapeHtml(statusObj.order_id || '—')}</span>
                </p>
                <div class="row-spread mt-md stack-on-mobile" style="gap:10px">
                    <a href="#/recharge" class="btn btn-primary btn-block" style="flex:1">تلاش مجدد</a>
                    <a href="#/" class="btn btn-ghost btn-block" style="flex:1">بازگشت به خانه</a>
                </div>
            </div>
        </article>`;
}

function renderGatewayTimeout(view, opts) {
    view.innerHTML = `
        <article class="payment-flow gateway-result payment-outcome" data-outcome="warning">
            <header class="card-window-bar">
                <span class="dots"><span></span><span></span><span></span></span>
                <span class="window-url">faoxima/payment/timeout</span>
            </header>
            <div class="card-body" style="text-align:center;padding:22px">
                <div style="font-size:42px;line-height:1;color:var(--yellow);margin:4px 0 10px">
                    ${icon('clock', 'class="ico ico-xxl ico-warn"')}
                </div>
                <h2 style="margin:6px 0;font-size:18px">زمان انتظار به پایان رسید</h2>
                <p class="muted">پرداخت در ۳۰ دقیقه‌ی گذشته تایید نشد. اگر پول از حساب شما کسر شده، با پشتیبانی تماس بگیرید.</p>
                <div class="row-spread mt-md stack-on-mobile" style="gap:10px">
                    <a href="#/recharge" class="btn btn-primary btn-block" style="flex:1">تلاش مجدد</a>
                    <a href="#/" class="btn btn-ghost btn-block" style="flex:1">بازگشت به خانه</a>
                </div>
            </div>
        </article>`;
}


let _tonpayCustomModulePromise = null;
function loadTonpayCustom() {
    if (_tonpayCustomModulePromise) return _tonpayCustomModulePromise;
    _tonpayCustomModulePromise = import('./pages/tonpay-custom.js?v=0.0.11');
    return _tonpayCustomModulePromise;
}

export function startTonpayCustomFlow(rootView, obj, opts = {}) {
    const orderId = String(obj.order_id || '');
    if (!rootView || !orderId) return;
    loadTonpayCustom().then((mod) => {
        if (!mod || typeof mod.startTonpayCustom !== 'function') return;
        const cleanup = mod.startTonpayCustom(rootView, orderId, {
            mode: opts.purchaseUsername ? 'direct_buy' : 'recharge',
            initialView: obj.view || null,
            onSuccess: (statusObj) => renderGatewaySuccess(rootView, statusObj, opts),
            onFail: (statusObj) => renderGatewayFail(rootView, statusObj, opts),
        });
        if (typeof cleanup === 'function' && opts.onCleanup) opts.onCleanup(cleanup);
    }).catch((err) => {
        console.warn('[payment-ui] tonpay-custom load failed', err);
    });
}


let _atlaspayCustomModulePromise = null;
function loadAtlaspayCustom() {
    if (_atlaspayCustomModulePromise) return _atlaspayCustomModulePromise;
    _atlaspayCustomModulePromise = import('./pages/atlaspay-custom.js?v=0.0.4');
    return _atlaspayCustomModulePromise;
}

export function startAtlaspayCustomFlow(rootView, obj, opts = {}) {
    const orderId = String(obj.order_id || '');
    if (!rootView || !orderId) return;
    loadAtlaspayCustom().then((mod) => {
        if (!mod || typeof mod.startAtlaspayCustom !== 'function') return;
        const cleanup = mod.startAtlaspayCustom(rootView, orderId, {
            mode: opts.purchaseUsername ? 'direct_buy' : 'recharge',
            initialView: obj.view || null,
            onSuccess: (statusObj) => renderGatewaySuccess(rootView, statusObj, opts),
            onFail: (statusObj) => renderGatewayFail(rootView, statusObj, opts),
        });
        if (typeof cleanup === 'function' && opts.onCleanup) opts.onCleanup(cleanup);
    }).catch((err) => {
        console.warn('[payment-ui] atlaspay-custom load failed', err);
    });
}


export function startUrlGatewayFlow(rootView, methodId, obj, opts = {}) {
    const orderId = String(obj.order_id || '');
    const url = String(obj.url || '');
    if (url) openLink(url);


    const watchHost = rootView || (opts.host ? opts.host : null);
    if (!watchHost || !orderId) return;

    loadGatewayWatch().then((mod) => {
        if (!mod || typeof mod.startGatewayWatch !== 'function') return;
        const cleanup = mod.startGatewayWatch(watchHost, {
            orderId,
            title: isCryptoMethod(methodId) ? 'در انتظار تایید پرداخت ارزی…' : 'در انتظار تایید پرداخت…',
            subtitle: 'به‌محض تایید درگاه، صفحه به‌روزرسانی می‌شود.',
            gatewayUrl: url,
            isCrypto: isCryptoMethod(methodId),
            mode: opts.purchaseUsername ? 'direct_buy' : 'recharge',
            method: methodId,
            timeoutSec: gatewayTimeoutSec(methodId),
            expiresAtSec: (methodId === 'rialit' || methodId === 'tetraminator') ? Number(obj.expires_at || 0) : 0,
            pollEverySec: 5,
            onSuccess: (statusObj) => renderGatewaySuccess(watchHost, statusObj, opts),
            onFail: (statusObj) => renderGatewayFail(watchHost, statusObj, opts),
            onTimeout: () => renderGatewayTimeout(watchHost, opts),
        });
        if (typeof cleanup === 'function' && opts.onCleanup) opts.onCleanup(cleanup);
    }).catch((err) => {
        console.warn('[payment-ui] gateway-watch load failed', err);
    });
}


function renderCardSelectStep(d) {
    const cards = d.verified_cards || [];
    const rows = cards.map(l4 => `
        <button type="button" class="btn btn-ghost btn-block mt-sm cv-select-btn" aria-pressed="false" data-last4="${escapeHtml(l4)}"
            style="display:flex;align-items:center;gap:10px;justify-content:flex-start;text-align:right">
            <span class="cv-radio" style="font-size:16px;min-width:20px">◯</span>
            <span class="identity-card-number" dir="ltr">**** **** **** ${escapeHtml(l4)}</span>
        </button>`).join('');
    return `
        <div class="card-section cart-info-card payment-detail identity-page" id="card-select-zone">
            <div class="cart-banner">
                ${icon('creditCard', 'class="ico ico-xxl ico-accent"')}
                <h3>با کدام کارت پرداخت می‌کنی؟</h3>
            </div>
            <div class="callout mt-md" style="flex-direction:column;align-items:flex-start;gap:8px">
                <p style="margin:0;font-weight:600">کارت‌های تأییدشدهٔ تو</p>
                <p style="margin:0;font-size:12px;color:var(--text-muted)">یکی از کارت‌های زیر را انتخاب کنید یا با کارت جدید پرداخت کنید.</p>
            </div>
            ${rows}
            <button type="button" id="cv-continue-btn" disabled class="btn btn-primary btn-block mt-md" style="opacity:.45;transition:opacity .2s">
                ${icon('send', 'class="ico ico-leading"')}
                <span>ادامه با کارت انتخابی</span>
            </button>
            <button type="button" class="btn btn-ghost btn-block mt-sm" id="cv-new-card-btn">
                ${icon('download', 'class="ico ico-leading"')}
                <span>تأیید کارت جدید</span>
            </button>
            <p class="muted mono mt-md" style="font-size:11px">کد پیگیری: ${escapeHtml(d.order_id)}</p>
        </div>`;
}

function wireCardSelectStep(view, d, opts) {
    const host = view.querySelector('#pay-result-host');
    const owner = host.querySelector('#card-select-zone');
    const context = paymentContext(owner);
    const orderId = paymentOrderId(d.order_id);
    const next = owner.querySelector('#cv-continue-btn');
    const newCard = owner.querySelector('#cv-new-card-btn');
    const choices = [...owner.querySelectorAll('.cv-select-btn')];
    let selectedLast4 = '';
    let writing = false;
    const checkSession = () => {
        if (context.current()) return true;
        if (context.mounted()) showRecovery(host, '', 'نشست تغییر کرده است', 'پرداخت را از حساب فعلی باز کنید.');
        return false;
    };

    for (const button of choices) {
        button.addEventListener('click', () => {
            if (writing || !checkSession() || !/^\d{4}$/.test(button.dataset.last4)) return;
            for (const choice of choices) {
                const selected = choice === button;
                choice.setAttribute('aria-pressed', String(selected));
                choice.querySelector('.cv-radio').textContent = selected ? '✓' : '◯';
                choice.style.borderColor = selected ? 'var(--accent)' : '';
            }
            selectedLast4 = button.dataset.last4;
            next.disabled = false;
            next.style.opacity = '1';
            hapticImpact('light');
        });
    }

    next.addEventListener('click', async () => {
        if (writing || !selectedLast4 || !orderId || !checkSession()) return;
        writing = true;
        [next, newCard, ...choices].forEach(button => { button.disabled = true; });
        next.querySelector('span').textContent = 'در حال پردازش…';
        const last4 = selectedLast4;
        const body = new FormData();
        body.append('order_id', orderId);
        body.append('last4', last4);
        let response;
        try {
            response = await postCardForm('card_select', body, context, orderId);
            if (response.obj.used_last4 !== last4) throw new Error('Card selection outcome unavailable');
        } catch (_) {
            if (checkSession()) showRecovery(host, orderId, 'نتیجهٔ انتخاب کارت مشخص نیست', 'ابتدا وضعیت همین پرداخت را بررسی کنید.');
            return;
        }
        if (!checkSession()) return;
        hapticNotify('success');
        const cardData = { ...d, ...response.obj, card_verify_required: false };
        host.innerHTML = renderCardToCard(cardData);
        wireCardToCard(view, cardData, { ...opts, cardEvidence: () => ({ last4 }) });
        focusCardHeading(host);
    });

    newCard.addEventListener('click', () => {
        if (writing || !checkSession()) return;
        host.innerHTML = renderCardVerifyStep(d);
        wireCardVerifyStep(view, d, opts);
        focusCardHeading(host);
    });
}

function renderCardVerifyStep(d) {
    const cardNumber = String(d.card_number || '').replace(/\s+/g, '');
    const formatted = cardNumber.replace(/(\d{4})(?=\d)/g, '$1 ');
    const amount = Number(d.amount || 0);
    return `
        <div class="card-section cart-info-card payment-detail identity-page" id="card-verify-zone">
            <div class="cart-banner">
                ${icon('creditCard', 'class="ico ico-xxl ico-accent"')}
                <h3>تأیید کارت پرداخت</h3>
            </div>
            <div class="callout mt-md" style="flex-direction:column;align-items:flex-start;gap:10px">
                <p style="margin:0;font-weight:600">برای ادامه، کارت پرداخت را تأیید کن</p>
                <p style="margin:0">تصویر کارت بانکی‌ای را انتخاب کن که با آن واریز می‌کنی؛ بعد ۴ رقم آخرش را وارد کن.</p>
            </div>
            <input type="file" id="card-photo-file" accept="image/*" style="display:none" />
            <div id="card-photo-drop" class="identity-upload" role="button" tabindex="0" aria-label="انتخاب تصویر کارت بانکی" style="border:2px dashed var(--accent);border-radius:12px;padding:28px 16px;text-align:center;cursor:pointer;margin-top:14px;transition:background .2s">
                ${icon('download', 'style="width:30px;height:30px;color:var(--accent)"')}
                <p style="margin:8px 0 0;font-size:13px;font-weight:600">انتخاب تصویر کارت بانکی</p>
                <p style="margin:4px 0 0;font-size:11px;color:var(--text-muted)">روی این ناحیه کلیک کنید</p>
            </div>
            <div class="mt-md">
                <label style="font-size:13px;font-weight:600;display:block;margin-bottom:6px">۴ رقم آخر کارت پرداخت</label>
                <input type="tel" id="card-last4-input" aria-label="چهار رقم آخر کارت پرداخت" maxlength="4" pattern="\\d{4}" inputmode="numeric" placeholder="مثال: ۱۲۳۴" style="width:100%;box-sizing:border-box;padding:12px;border-radius:10px;border:1.5px solid var(--border);background:var(--surface);color:var(--text);font-size:20px;text-align:center;letter-spacing:6px;font-weight:700" />
            </div>
            <div class="callout mt-sm" style="font-size:12px;color:var(--text-muted)">
                جهت حفظ حریم خصوصی، می‌توانید به جز نام و ۴ رقم آخر کارت، مابقی اطلاعات را بپوشانید.
            </div>
            <div id="card-dest-section" class="hidden" style="margin-top:16px;border-top:1px solid var(--border);padding-top:16px">
                <div class="callout" style="background:rgba(76,175,80,.08)">
                    ${icon('checkCircle', 'style="width:18px;height:18px;color:#4caf50;flex-shrink:0"')}
                    <span style="font-weight:600;font-size:13px">اطلاعات واریز:</span>
                </div>
                ${bankDestinationHtml(formatted || '—', d.name_card, cardNumber)}
                ${isVerifyPayment(d) ? verifyAmountHtml(d) : `<div class="kv mt-sm"><span class="kv-label">مبلغ دقیق</span><span class="kv-value mono accent" style="font-size:18px;font-weight:700">${fmtNum(amount)} تومان</span></div>
                <button type="button" class="btn btn-ghost btn-block mt-sm copy-btn-amount" data-copy="${rialCopyValue(d)}">${icon('copy', 'class="ico ico-leading"')}<span>کپی مبلغ به ریال</span></button>`}
                <div class="card-section mt-md receipt-upload-zone">
                    <p class="section-title">${icon('fileText')} ارسال رسید پرداخت</p>
                    <p class="muted" style="font-size:13px">پس از واریز، عکس رسید را آپلود کنید تا برای ادمین ارسال شود.</p>${isVerifyPayment(d) ? verifyReceiptNoteHtml(d) : ''}
                    <input type="file" id="receipt-file" accept="image/*" style="display:none" />
                    <button type="button" id="receipt-pick" class="btn btn-primary btn-block mt-sm">${icon('download', 'class="ico ico-leading"')}<span>انتخاب عکس رسید</span></button>
                    <div id="receipt-preview" class="hidden mt-sm">
                        <img id="receipt-preview-img" alt="پیش‌نمایش" class="receipt-preview-img" />
                        <button type="button" id="receipt-submit" class="btn btn-primary btn-block mt-sm">${icon('send', 'class="ico ico-leading"')}<span class="receipt-submit-label">ارسال رسید برای ادمین</span></button>
                    </div>
                    <p class="muted mono mt-md" style="font-size:11px">کد پیگیری: ${escapeHtml(d.order_id)}</p>
                </div>
            </div>
        </div>`;
}

function focusCardHeading(host) {
    const heading = host.querySelector('h3');
    if (heading) {
        heading.tabIndex = -1;
        heading.focus({ preventScroll: true });
    }
}

function wireCardVerifyStep(view, d, opts) {
    const host = view.querySelector('#pay-result-host');
    const owner = host.querySelector('#card-verify-zone');
    const input = owner.querySelector('#card-photo-file');
    const drop = owner.querySelector('#card-photo-drop');
    const last4Input = owner.querySelector('#card-last4-input');
    const destination = owner.querySelector('#card-dest-section');
    const context = paymentContext(owner);
    const initialPrompt = drop.innerHTML;
    let photo = null;
    let receiptWired = false;
    const checkSession = () => {
        if (context.current()) return true;
        if (context.mounted()) showRecovery(host, '', 'نشست تغییر کرده است', 'پرداخت را از حساب فعلی باز کنید.');
        return false;
    };
    const cardEvidence = () => {
        const last4 = last4Input.value.trim();
        return context.current() && photo && input.files[0] === photo && /^\d{4}$/.test(last4) ? { photo, last4 } : null;
    };

    function syncDestination() {
        const ready = Boolean(cardEvidence());
        destination.classList.toggle('hidden', !ready);
        if (ready && !receiptWired) {
            receiptWired = true;
            wireCardToCard(view, d, { ...opts, cardEvidence });
        }
    }
    function openPicker() { if (checkSession()) input.click(); }
    drop.addEventListener('click', openPicker);
    drop.addEventListener('keydown', event => {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            openPicker();
        }
    });
    input.addEventListener('change', async () => {
        if (!checkSession()) return;
        const file = input.files[0];
        photo = null;
        drop.innerHTML = initialPrompt;
        syncDestination();
        if (!file) return;
        if (!validCardImage(file)) {
            input.value = '';
            toast('یک تصویر معتبر تا حجم ۸ مگابایت انتخاب کنید.', 'warn', 4000);
            return;
        }
        try {
            const url = await blobToDataUrl(file);
            if (!checkSession() || input.files[0] !== file) return;
            const image = document.createElement('img');
            image.src = url;
            image.alt = 'پیش‌نمایش تصویر کارت';
            image.style.cssText = 'width:100%;max-height:220px;object-fit:contain;display:block';
            const label = document.createElement('span');
            label.textContent = 'تصویر کارت انتخاب شد. برای تغییر، دوباره انتخاب کنید.';
            drop.replaceChildren(image, label);
            photo = file;
            syncDestination();
        } catch (_) {
            if (checkSession() && input.files[0] === file) toast('نمایش پیش‌نمایش تصویر ممکن نیست', 'error', 3000);
        }
    });
    last4Input.addEventListener('input', () => { if (checkSession()) syncDestination(); });
}

export function handleInitResult(view, methodId, obj, opts = {}) {
    const $result = view.querySelector('#pay-result-host');
    const $form = view.querySelector('#pay-form-host');
    if (!$result) return;

    if (obj.kind === 'active_invoice') {
        if ($form) $form.innerHTML = '';
        $result.innerHTML = `
            <div class="card-section">
                <div class="empty">
                    ${icon('clock', 'class="ico ico-xxl ico-warn"')}
                    <h3>فاکتور فعال تترامیناتور</h3>
                    <p class="muted">${escapeHtml(obj.message || '')}</p>
                    <a class="btn btn-primary mt-md" href="#/watch/${encodeURIComponent(String(obj.order_id || ''))}">
                        ${icon('arrowLeft', 'class="ico ico-leading"')}
                        <span>ادامه یا انصراف از پرداخت قبلی</span>
                    </a>
                </div>
            </div>`;
        return;
    }

    if (obj.kind === 'url' && (obj.url || methodId === 'rialit' || methodId === 'tetraminator')) {

        if ($form) $form.innerHTML = '';


        const rootView = opts.rootView && opts.rootView instanceof HTMLElement ? opts.rootView : view;

        if (isAutoConfirmGateway(methodId)) {
            startUrlGatewayFlow(rootView, methodId, obj, opts);
            return;
        }


        openLink(obj.url);
        $result.innerHTML = `
            <div class="card-section">
                <div class="empty">
                    ${icon('checkCircle', 'class="ico ico-xxl ico-success"')}
                    <h3>به درگاه پرداخت منتقل می‌شوید</h3>
                    <p class="muted">${escapeHtml(obj.message || 'برای تکمیل پرداخت، به درگاه منتقل می‌شوید.')}</p>
                    <a class="btn btn-primary mt-md" href="${escapeHtml(obj.url)}" target="_blank" rel="noopener">
                        ${icon('arrowLeft', 'class="ico ico-leading"')}
                        <span>باز کردن درگاه</span>
                    </a>
                </div>
            </div>`;
        return;
    }

    if (obj.kind === 'tonpay_custom') {
        if ($form) $form.innerHTML = '';
        const customRoot = opts.rootView && opts.rootView instanceof HTMLElement ? opts.rootView : view;
        startTonpayCustomFlow(customRoot, obj, opts);
        return;
    }

    if (obj.kind === 'atlaspay_custom') {
        if ($form) $form.innerHTML = '';
        const customRoot = opts.rootView && opts.rootView instanceof HTMLElement ? opts.rootView : view;
        startAtlaspayCustomFlow(customRoot, obj, opts);
        return;
    }

    if (obj.kind === 'carttocart') {
        if ($form) $form.innerHTML = '';
        if (!paymentOrderId(obj.order_id)) {
            showRecovery($result, '', 'نتیجهٔ آغاز پرداخت مشخص نیست', 'وضعیت پرداخت را از حساب بررسی کنید.');
            return;
        }
        if (obj.card_verify_required) {
            if (Array.isArray(obj.verified_cards) && obj.verified_cards.length) {
                $result.innerHTML = renderCardSelectStep(obj);
                wireCardSelectStep(view, obj, opts);
            } else {
                $result.innerHTML = renderCardVerifyStep(obj);
                wireCardVerifyStep(view, obj, opts);
            }
        } else {
            $result.innerHTML = renderCardToCard(obj);
            wireCardToCard(view, obj, opts);
        }
        focusCardHeading($result);
        return;
    }

    if (obj.kind === 'manual') {
        $result.innerHTML = `
            <div class="card-section">
                <div class="empty">
                    ${icon('checkCircle', 'class="ico ico-xxl ico-success"')}
                    <h3>درخواست شما ثبت شد</h3>
                    <p class="muted">${escapeHtml(obj.message || 'ادمین پس از بررسی، حساب شما را شارژ می‌کند.')}</p>
                    ${obj.order_id ? `<p class="muted mono mt-sm" style="font-size:12px">کد پیگیری: ${escapeHtml(obj.order_id)}</p>` : ''}
                </div>
            </div>`;
        return;
    }


    $result.innerHTML = `
        <div class="card-section">
            <div class="empty">
                ${icon('info', 'class="ico ico-xxl ico-muted"')}
                <h3>${escapeHtml(obj.message || 'انجام شد')}</h3>
            </div>
        </div>`;
}


export function inlinePaymentSummaryHtml(pay, opts = {}) {
    const username = String(pay.username || pay.purchase_username || '');
    const amount = Number(pay.amount_due || 0);
    return `<header class="direct-checkout-heading"><span>${icon('wallet')}</span><div><small>تکمیل سفارش</small><h3>${escapeHtml(opts.bannerTitle || 'یک قدم تا تکمیل خرید')}</h3></div><span class="direct-checkout-badge">پرداخت مستقیم</span></header><div class="direct-checkout-total"><span>مبلغ قابل پرداخت</span><strong>${fmtNum(amount)} <small>تومان</small></strong><p>${escapeHtml(opts.bannerHint || 'روش پرداخت را انتخاب کن؛ پس از تأیید پرداخت، سفارش ادامه پیدا می‌کند.')}</p></div><details class="direct-checkout-details"><summary>${icon('fileText')} جزئیات سفارش ${icon('chevronDown')}</summary>${opts.showBreakdown !== false ? `<div class="kv"><span class="kv-label">موجودی کیف پول</span><span class="kv-value">${fmtNum(pay.balance)} تومان</span></div><div class="kv"><span class="kv-label">قیمت سفارش</span><span class="kv-value">${fmtNum(pay.price)} تومان</span></div>` : ''}${walletBreakdownHtml(pay.checkout)}${username ? `<div class="kv"><span class="kv-label">نام اشتراک</span><span class="kv-value" dir="ltr">${escapeHtml(username)}</span></div>` : ''}</details><div class="direct-method-heading"><h4>انتخاب روش پرداخت</h4><span>یک روش را برای ادامه انتخاب کن</span></div>`;
}

export async function renderInlinePayment(rootView, host, pay, opts = {}) {
    const callFn = opts.callFn;
    if (typeof callFn !== 'function') {
        console.error('[renderInlinePayment] opts.callFn (api call helper) is required');
        return;
    }

    const amountDue = Number(pay.amount_due || 0);
    const username  = String(pay.username || pay.purchase_username || '');
    const balance   = Number(pay.balance || 0);
    const price     = Number(pay.price || 0);
    const showBreakdown = opts.showBreakdown !== false;
    const bannerTitle = opts.bannerTitle || 'پرداخت مبلغ کسری';
    const bannerHint  = opts.bannerHint  || 'موجودی شما کافی نیست. مبلغ کسری را پرداخت کنید؛ پس از تأیید ادمین، عملیات به‌صورت خودکار انجام خواهد شد.';

    host.innerHTML = `
        <div class="direct-checkout">
            ${inlinePaymentSummaryHtml(pay, opts)}
            <div class="payment-methods" id="inline-pay-list"></div>
            <div id="pay-form-host"></div>
            <div id="pay-result-host"></div>
        </div>
    `;

    const $list = host.querySelector('#inline-pay-list');
    let methods = [];
    try {
        const r = await callFn('payment_methods');
        methods = Array.isArray(r?.obj?.methods) ? r.obj.methods : [];
    } catch (err) {
        $list.innerHTML = `
            <div class="empty">
                ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                <h3>خطا در دریافت روش‌های پرداخت</h3>
                <p class="muted">${escapeHtml(err.message || '')}</p>
            </div>`;
        return;
    }

    if (!methods.length) {
        $list.innerHTML = `
            <div class="empty">
                ${icon('info', 'class="ico ico-xxl ico-muted"')}
                <h3>روش پرداختی فعال نیست</h3>
            </div>`;
        return;
    }

    $list.innerHTML = methods.map(renderMethodCard).join('');
    $list.addEventListener('click', async (e) => {
        const card = e.target.closest('[data-method]');
        if (!card) return;
        $list.querySelectorAll('.pay-card').forEach((c) => c.classList.remove('is-selected'));
        card.classList.add('is-selected');
        hapticImpact('light');

        const method = methods.find((m) => m.id === card.dataset.method);
        if (!method) return;

        if (method.kind === 'url' && method.url) {
            openLink(method.url);
            return;
        }

        try {
            const r = await callFn('payment_init', {
                method: 'POST',
                body: {
                    method: method.id,
                    amount: amountDue,
                    purchase_username: username,
                    checkout_id: pay.checkout_id || '',
                },
            });
            const obj = r?.obj || {};


            const $methods = host.querySelector('#inline-pay-list');
            if ($methods) $methods.style.display = 'none';
            const $title = $methods ? $methods.previousElementSibling : null;
            if ($title && $title.classList && ($title.classList.contains('section-title') || $title.classList.contains('direct-method-heading'))) {
                $title.style.display = 'none';
            }

            handleInitResult(host, method.id, obj, {
                rootView,
                purchaseUsername: username,
                successText: opts.successText || 'پس از تأیید پرداخت، عملیات به‌صورت خودکار انجام خواهد شد.',
                successCta:  opts.successCta || { href: '#/', label: 'بازگشت به خانه' },
                onSuccess:   opts.onSuccess,
            });
        } catch (err) {
            if (showVerifyPending(host, err)) return;
            hapticNotify('error');
            toast(err.message || 'خطا در آغاز پرداخت', 'error', 4000);
        }
    });
}


export function walletBreakdownHtml(checkout) {
    if (!checkout || Number(checkout.wallet_amount || 0) <= 0) return '';
    return `
        <div class="kv mt-md">
            <span class="kv-label">${icon('wallet')} سهم کیف پول (پس از تأیید پرداخت کسر می‌شود)</span>
            <span class="kv-value mono">${escapeHtml(fmtNum(checkout.wallet_amount))} تومان</span>
        </div>
        <div class="kv">
            <span class="kv-label">${icon('coin')} قیمت نهایی</span>
            <span class="kv-value mono">${escapeHtml(fmtNum(checkout.final_price))} تومان</span>
        </div>`;
}

export function renderWalletChoice(host, checkout, opts = {}) {
    const callFn = opts.callFn;
    return new Promise((resolve) => {
        if (!host || typeof callFn !== 'function') {
            resolve(null);
            return;
        }
        let ck = checkout;
        let picked = null;
        let busy = false;

        const balanceRows = () => `
            <div class="kv mt-md">
                <span class="kv-label">${icon('coin')} قیمت نهایی</span>
                <span class="kv-value mono accent" style="font-size:18px;font-weight:700">${fmtNum(ck.final_price)} تومان</span>
            </div>
            <div class="kv">
                <span class="kv-label">${icon('wallet')} موجودی کیف پول</span>
                <span class="kv-value mono">${fmtNum(ck.recorded_balance)} تومان</span>
            </div>
            <div class="kv">
                <span class="kv-label">${icon('wallet')} موجودی قابل استفاده</span>
                <span class="kv-value mono">${fmtNum(ck.available_balance)} تومان</span>
            </div>`;

        const setBusy = (flag) => {
            busy = flag;
            host.querySelectorAll('button').forEach((b) => { b.disabled = flag; });
        };

        const drawChoice = (notice) => {
            host.innerHTML = `
                <div class="card-section cart-info-card payment-detail">
                    <div class="cart-banner">
                        ${icon('wallet', 'class="ico ico-xxl ico-accent"')}
                        <h3>استفاده از کیف پول در این پرداخت؟</h3>
                        ${notice ? `<p class="muted center" style="font-size:12px">${escapeHtml(notice)}</p>` : ''}
                    </div>
                    ${balanceRows()}
                    <div class="mt-md" style="display:flex;flex-direction:column;gap:8px">
                        ${ck.can_use_wallet ? `<button class="btn btn-primary btn-wrap" type="button" data-ck="use">استفاده از کیف پول (${fmtNum(ck.use_wallet.wallet_amount)} از کیف پول + ${fmtNum(ck.use_wallet.external_amount)} پرداخت خارجی)</button>` : ''}
                        <button class="btn btn-wrap" type="button" data-ck="none">پرداخت بدون کیف پول (${fmtNum(ck.final_price)} تومان به‌صورت کامل)</button>
                        <button class="btn btn-danger btn-wrap" type="button" data-ck="cancel">لغو خرید</button>
                    </div>
                </div>`;
            host.querySelectorAll('[data-ck]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const act = btn.dataset.ck;
                    if (act === 'cancel') return doCancel();
                    picked = act;
                    drawSummary();
                });
            });
        };

        const drawSummary = () => {
            const amounts = picked === 'use' ? ck.use_wallet : ck.no_wallet;
            host.innerHTML = `
                <div class="card-section cart-info-card payment-detail">
                    <div class="cart-banner">
                        ${icon('creditCard', 'class="ico ico-xxl ico-accent"')}
                        <h3>خلاصه پرداخت</h3>
                        <p class="muted center" style="font-size:12px">${picked === 'use'
                            ? 'سهم کیف پول تا زمان تأیید پرداخت کسر نمی‌شود. اگر هنگام تأیید موجودی کافی نباشد، مبلغ پرداخت‌شده به کیف پول شما اضافه می‌شود و خرید انجام نمی‌شود.'
                            : 'کل مبلغ از روش پرداخت انتخابی دریافت می‌شود و موجودی کیف پول شما تغییری نمی‌کند.'}</p>
                    </div>
                    <div class="kv mt-md">
                        <span class="kv-label">${icon('coin')} قیمت نهایی</span>
                        <span class="kv-value mono">${fmtNum(ck.final_price)} تومان</span>
                    </div>
                    <div class="kv">
                        <span class="kv-label">${icon('wallet')} سهم کیف پول</span>
                        <span class="kv-value mono">${fmtNum(amounts.wallet_amount)} تومان</span>
                    </div>
                    <div class="kv">
                        <span class="kv-label">${icon('alert')} مبلغ پرداخت خارجی</span>
                        <span class="kv-value mono accent" style="font-size:18px;font-weight:700">${fmtNum(amounts.external_amount)} تومان</span>
                    </div>
                    <div class="mt-md" style="display:flex;flex-direction:column;gap:8px">
                        <button class="btn btn-primary btn-wrap" type="button" data-ck="confirm">تأیید و ادامه</button>
                        <button class="btn btn-wrap" type="button" data-ck="back">تغییر انتخاب</button>
                        <button class="btn btn-danger btn-wrap" type="button" data-ck="cancel">لغو خرید</button>
                    </div>
                </div>`;
            host.querySelectorAll('[data-ck]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const act = btn.dataset.ck;
                    if (act === 'back') return drawChoice('');
                    if (act === 'cancel') return doCancel();
                    return doConfirm(amounts);
                });
            });
        };

        const doConfirm = async (amounts) => {
            if (busy) return;
            setBusy(true);
            try {
                const r = await callFn('checkout_confirm', {
                    method: 'POST',
                    body: {
                        checkout_id: ck.checkout_id,
                        choice: picked,
                        expected_wallet_amount: Number(amounts.wallet_amount || 0),
                        expected_external_amount: Number(amounts.external_amount || 0),
                    },
                });
                const confirmed = r?.obj?.checkout;
                if (!confirmed) throw new Error('پاسخ سرور نامعتبر است');
                hapticNotify('success');
                resolve(confirmed);
            } catch (err) {
                hapticNotify('error');
                const data = err && err.data && err.data.obj;
                if (err && err.status === 409 && data && data.code === 'refresh_required' && data.checkout) {
                    ck = data.checkout;
                    picked = null;
                    busy = false;
                    drawChoice(err.message || 'موجودی شما تغییر کرده است. لطفاً دوباره انتخاب کنید.');
                    return;
                }
                toast(err.message || 'خطا در تأیید پرداخت', 'error', 5000);
                if (err && err.status === 409) {
                    busy = false;
                    resolve(null);
                    return;
                }
                setBusy(false);
            }
        };

        const doCancel = async () => {
            if (busy) return;
            setBusy(true);
            try {
                await callFn('checkout_cancel', { method: 'POST', body: { checkout_id: ck.checkout_id } });
                toast('خرید لغو شد و مبلغی از کیف پول شما کسر نشد.', 'info', 4000);
            } catch (err) {
                toast(err.message || 'لغو انجام نشد', 'error', 4000);
            }
            busy = false;
            resolve(null);
        };

        drawChoice('');
    });
}

export async function resolveWalletChoice(host, res, callFn) {
    if (!res || !res.requires_wallet_choice || !res.checkout) return res;
    const confirmed = await renderWalletChoice(host, res.checkout, { callFn });
    if (!confirmed) return null;
    return Object.assign({}, res, {
        checkout: confirmed,
        checkout_id: confirmed.checkout_id,
        requires_wallet_choice: false,
        amount_due: Number(confirmed.external_amount || 0),
    });
}
