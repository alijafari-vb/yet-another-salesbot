import { call } from '../api.js?v=0.0.53';
import { escapeHtml, copyToClipboard, toast, blobToDataUrl } from '../utils.js?v=0.0.52';
import { icon } from '../icons.js?v=0.0.52';
import { hapticImpact, hapticNotify, showConfirm } from '../telegram.js?v=0.0.52';
import { startGatewayWatch } from './gateway-watch.js?v=9';
import { describePayment, offlineCryptoContinuation, OFFLINE_CRYPTO_METHOD } from '../pending-payment-view.js?v=3';
import { paymentContext, paymentOrderId, postCardForm, receiptForm, showPaymentOutcome, showRecovery, validCardImage, watchHref, wireStatusLink } from '../card-verify.js?v=0.0.9';


function iconForCurrency(code) {
    const c = String(code || '').toUpperCase();
    if (c === 'TRX') return 'tron';
    if (c === 'TON') return 'ton';
    if (c.startsWith('USDT')) return 'tether';
    return 'coin';
}

function colorForCurrency(code) {
    const c = String(code || '').toUpperCase();
    if (c === 'TRX') return '#e53935';
    if (c === 'TON') return '#0098ea';
    if (c.startsWith('USDT')) return '#26a17b';
    return 'var(--gold)';
}


function svgForCurrency(code) {
    const c = String(code || '').toUpperCase();
    if (c === 'TRX') return '<svg viewBox="0 0 32 32" class="crypto-svg" aria-hidden="true"><circle fill="#EF0027" cx="16" cy="16" r="16"/><path d="M21.932 9.913L7.5 7.257l7.595 19.112 10.583-12.894-3.746-3.562zm-.232 1.17l2.208 2.099-6.038 1.093 3.83-3.192zm-5.142 2.973l-6.364-5.278 10.402 1.914-4.038 3.364zm-.453.934l-1.038 8.58L9.472 9.487l6.633 5.502zm.96.455l6.687-1.21-7.67 9.343.983-8.133z" fill="#FFF"/></svg>';
    if (c === 'TON') return '<svg viewBox="0 0 56 56" class="crypto-svg" aria-hidden="true"><circle fill="#0088CC" cx="28" cy="28" r="28"/><path fill="#FFF" d="M20.2 18.5h15.7c1.3 0 2.4.6 3 1.6.7 1.1.7 2.5.1 3.7l-9.9 17a1.3 1.3 0 0 1-2.2 0l-9.7-17c-.7-1.2-.8-2.4-.2-3.6.6-1.2 1.8-1.7 3.2-1.7zm6.6 2.4h-6.6c-.7 0-1 .1-1.2.5-.1.3 0 .6.3 1.1l7.5 13V20.9zm2.4 0v14.7l7.6-13.1c.3-.6.1-1.1-.2-1.3-.2-.2-.4-.3-.8-.3h-6.6z"/></svg>';
    if (c.startsWith('USDT')) return '<svg viewBox="0 0 32 32" class="crypto-svg" aria-hidden="true"><circle cx="16" cy="16" r="16" fill="#26A17B"/><path fill="#FFF" d="M17.922 17.383c-.11.008-.677.042-1.942.042-1.01 0-1.721-.03-1.971-.042-3.888-.171-6.79-.848-6.79-1.658 0-.809 2.902-1.486 6.79-1.66v2.644c.254.018.982.061 1.988.061 1.207 0 1.812-.05 1.925-.06v-2.643c3.88.173 6.775.85 6.775 1.658 0 .81-2.895 1.485-6.775 1.657m0-3.59v-2.366h5.414V7.819H8.595v3.608h5.414v2.365c-4.4.202-7.709 1.074-7.709 2.118 0 1.044 3.309 1.915 7.709 2.118v7.582h3.913v-7.584c4.393-.202 7.694-1.073 7.694-2.116 0-1.043-3.301-1.914-7.694-2.117"/></svg>';
    return '';
}


function exchangeIcon(extraClass = '') {
    return `<svg viewBox="0 0 16 16" xmlns="http://www.w3.org/2000/svg" class="ico ${extraClass}" fill="currentColor" aria-hidden="true"><path d="M0 5a5.002 5.002 0 0 0 4.027 4.905 6.46 6.46 0 0 1 .544-2.073C3.695 7.536 3.132 6.864 3 5.91h-.5v-.426h.466V5.05c0-.046 0-.093.004-.135H2.5v-.427h.511C3.236 3.24 4.213 2.5 5.681 2.5c.316 0 .59.031.819.085v.733a3.46 3.46 0 0 0-.815-.082c-.919 0-1.538.466-1.734 1.252h1.917v.427h-1.98c-.003.046-.003.097-.003.147v.422h1.983v.427H3.93c.118.602.468 1.03 1.005 1.229a6.5 6.5 0 0 1 4.97-3.113A5.002 5.002 0 0 0 0 5zm16 5.5a5.5 5.5 0 1 1-11 0 5.5 5.5 0 0 1 11 0zm-7.75 1.322c.069.835.746 1.485 1.964 1.562V14h.54v-.62c1.259-.086 1.996-.74 1.996-1.69 0-.865-.563-1.31-1.57-1.54l-.426-.1V8.374c.54.06.884.347.966.745h.948c-.07-.804-.779-1.433-1.914-1.502V7h-.54v.629c-1.076.103-1.808.732-1.808 1.622 0 .787.544 1.288 1.45 1.493l.358.085v1.78c-.554-.08-.92-.376-1.003-.787H8.25zm1.96-1.895c-.532-.12-.82-.364-.82-.732 0-.41.311-.719.824-.809v1.54h-.005zm.622 1.044c.645.145.943.38.943.796 0 .474-.37.8-1.02.86v-1.674l.077.018z"/></svg>`;
}


function cryptoHeading(title, stage = '') {
    return `<header class="crypto-heading"><span class="crypto-heading-icon">${icon('globe')}</span><div><span class="pay-eyebrow">پرداخت با رمزارز${stage ? ' · ' + escapeHtml(stage) : ''}</span><h1>${escapeHtml(title)}</h1></div></header>`;
}

export function renderCryptoOffline(view, opts = {}) {

    const context = paymentContext(view);
    if (!context.current()) return;
    const resumed = opts.resumedStatus;
    const flow = resumed?.flow ?? (opts.purchaseUsername ? 'direct_buy' : opts.pendingKind ? 'pending_action' : 'recharge');
    let writing = false;
    function current(control = view) {
        if (!control.isConnected || !context.mounted()) return false;
        if (context.current()) return true;
        state.cleanup?.();
        showRecovery(view, '', 'نشست تغییر کرده است', 'پرداخت را از حساب فعلی باز کنید.');
        return false;
    }

    function unknown(title, orderId = '') {
        state.cleanup?.();
        showRecovery(view, orderId, title, 'پیش از اقدام دیگری وضعیت پرداخت را بررسی کنید.');
    }

    function receiptUnconfirmed(orderId) {
        showRecovery(view, orderId, 'نتیجهٔ ارسال رسید مشخص نیست',
            'ابتدا وضعیت همین پرداخت را بررسی کنید. اگر نتیجه مشخص نشد، کد پیگیری را به پشتیبانی بدهید.', { support: true });
    }

    const state = {
        amount: Number(opts.amount || 0),
        checkoutId: opts.checkoutId || '',
        purchaseUsername: opts.purchaseUsername || null,
        pendingKind: opts.pendingKind || null,
        pendingOne: opts.pendingOne || null,
        currency: null,
        invoice: null,
        cleanup: null,
    };

    async function checkAction(control, action) {
        const orderId = state.invoice.order_id;
        const response = await call('payment_status', { params: { order_id: orderId } });
        if (!current(control)) return null;
        const info = response?.obj;
        const proof = offlineCryptoContinuation(info, orderId, flow);
        if (action === 'cancel' ? proof?.canCancel : proof?.action === action) return proof;
        showPaymentOutcome(view, orderId, describePayment(info, orderId, flow), context, true);
        return null;
    }

    function setupBack(onClick) {
        const $back = view.querySelector('#crypto-back');
        if ($back) $back.addEventListener('click', (e) => { e.preventDefault(); if (!writing && current($back)) onClick(); });
    }

    async function cancelInvoice(control, onCancelled, verifyUnpaid = false) {
        if (writing || !current(control)) return;
        const orderId = state.invoice.order_id;
        writing = true;
        try {
            const ok = await showConfirm('فاکتور لغو شود؟ این فاکتور به‌صورت خودکار باطل می‌شود و نمی‌توانید با همان مبلغ مجدداً پرداخت کنید.').catch(() => false);
            if (!ok || !current(control)) return;
            if (verifyUnpaid && (!await checkAction(control, 'cancel') || !current(control))) return;
            const response = await call('crypto_cancel_invoice', { method: 'POST', body: { order_id: orderId } });
            if (!current(control)) return;
            if (response?.obj?.kind === 'cancelled' && (response.obj.order_id == null || response.obj.order_id === orderId)) {
                onCancelled();
            } else {
                unknown('نتیجهٔ لغو پرداخت مشخص نیست', orderId);
            }
        } catch (_) {
            if (current(control)) unknown('نتیجهٔ لغو پرداخت مشخص نیست', orderId);
        } finally {
            writing = false;
        }
    }


    async function step1Currencies(focus = false) {
        view.innerHTML = `
            <a href="#" class="page-back" id="crypto-back">
                ${icon('chevronRight', 'class="ico"')}
                <span>بازگشت</span>
            </a>
            <article class="payment-flow crypto-page">
                ${cryptoHeading('ارز و شبکه را انتخاب کن', '۱ از ۳')}
                <div class="crypto-body">
                    <p class="crypto-helper">ارز و شبکه‌ای را انتخاب کن که در کیف پولت در دسترس است.</p>
                    <div id="crypto-list" class="list mt-md" aria-busy="true">
                        <div class="skeleton skeleton-row"></div>
                        <div class="skeleton skeleton-row"></div>
                        <div class="skeleton skeleton-row"></div>
                    </div>
                </div>
            </article>`;
        setupBack(() => opts.onBack && opts.onBack());

        const currenciesHost = view.querySelector('#crypto-list');
        if (focus) {
            const heading = view.querySelector('.crypto-page h1, .crypto-page h2');
            if (heading) { heading.tabIndex = -1; heading.focus(); }
        }
        let currencies;
        try {
            const res = await call('crypto_currencies');
            if (!current(currenciesHost)) return;
            if (!Array.isArray(res?.obj?.currencies)) throw new Error('فهرست ارزها در دسترس نیست.');
            currencies = res.obj.currencies;
        } catch (err) {
            if (!current(currenciesHost)) return;
            currenciesHost.innerHTML = `
                <div class="empty">
                    ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                    <div role="status"><h3>دریافت ارزها ناموفق بود</h3>
                    <p class="muted">${escapeHtml(err?.message || '')}</p></div>
                    <button class="btn btn-ghost" type="button">بازخوانی فهرست ارزها</button>
                </div>`;
            currenciesHost.querySelector('button').addEventListener('click', () => step1Currencies(true));
            return;
        } finally {
            if (current(currenciesHost)) currenciesHost.setAttribute('aria-busy', 'false');
        }

        const $list = view.querySelector('#crypto-list');
        if (!currencies.length) {
            $list.innerHTML = `
                <div class="empty">
                    ${icon('info', 'class="ico ico-xxl ico-muted"')}
                    <h3>ارزی فعال نیست</h3>
                    <p class="muted">در حال حاضر هیچ ارز آفلاینی روی این سرور فعال نیست.</p>
                </div>`;
            return;
        }

        $list.innerHTML = currencies.map((c) => {
            const iconKey = c.icon_key || iconForCurrency(c.code);
            const tint = c.color || colorForCurrency(c.code);
            const svgSrc = svgForCurrency(c.code);
            const visual = svgSrc
                ? svgSrc
                : icon(iconKey, 'class="ico ico-xl"');

            const codeUp = String(c.code || '').toUpperCase();
            const isUsdt = codeUp.startsWith('USDT');
            const net = String(c.network || '').trim();
            let netLabel = net;
            if (isUsdt && net !== '') {
                netLabel = 'USDT → ' + net;
            }

            return `
            <button type="button" class="pay-card" data-code="${escapeHtml(c.code)}">
                <span class="crypto-ico" style="color:${escapeHtml(tint)}">${visual}</span>
                <span class="crypto-currency-copy"><b>${escapeHtml(c.name || c.code)}</b><small dir="ltr">${escapeHtml(netLabel)}</small></span>
                ${icon('chevronLeft', 'class="ico pay-arrow"')}
            </button>`;
        }).join('');

        $list.querySelectorAll('.pay-card').forEach((btn) => {
            btn.addEventListener('click', () => {
                if (writing || !current(btn)) return;
                hapticImpact('light');
                const code = btn.dataset.code;
                state.currency = currencies.find((c) => c.code === code) || null;
                if (state.currency) step3Invoice();
            });
        });
    }


    async function step3Invoice() {
        if (writing || !current()) return;
        writing = true;
        opts.onInvoiceStart?.();
        view.innerHTML = `
            <a href="#" class="page-back" id="crypto-back">
                ${icon('chevronRight', 'class="ico"')}
                <span>بازگشت</span>
            </a>
            <article class="payment-flow crypto-page">
                ${cryptoHeading('در حال ساخت فاکتور…', '۲ از ۳')}
                <div class="crypto-body">
                    <p class="section-title">${icon('wallet')} ساخت فاکتور…</p>
                    <div class="skeleton skeleton-row"></div>
                    <div class="skeleton skeleton-row"></div>
                </div>
            </article>`;
        const anchor = view.querySelector('.crypto-page');
        view.querySelector('#crypto-back').addEventListener('click', event => event.preventDefault());

        try {
            const body = {
                amount: state.amount,
                currency_code: state.currency.code,
            };
            if (state.checkoutId) body.checkout_id = state.checkoutId;
            if (state.purchaseUsername) body.purchase_username = state.purchaseUsername;
            if (state.pendingKind && state.pendingOne) {
                body.pending_kind = state.pendingKind;
                body.pending_one = state.pendingOne;
            }
            const res = await call('crypto_invoice_init', { method: 'POST', body });
            if (!current(anchor)) return;
            state.invoice = res?.obj || null;
            if (!paymentOrderId(state.invoice?.order_id)
                || (state.invoice.kind !== 'active_invoice' && (!state.invoice.wallet_to || state.invoice.crypto_amount == null))) {
                unknown('نتیجهٔ ساخت فاکتور مشخص نیست', paymentOrderId(state.invoice?.order_id));
                return;
            }
            opts.onInvoiceKnown?.();
            if (state.invoice.verification_mode) {
                state.currency.is_manual = state.invoice.verification_mode === 'manual';
            }
            if (state.invoice.kind === 'active_invoice') {
                const active = state.invoice;
                view.innerHTML = `
                    <div class="empty">
                        ${icon('clock', 'class="ico ico-xxl ico-warn"')}
                        <h3>فاکتور فعال تترامیناتور</h3>
                        <p class="muted">${escapeHtml(active.message || '')}</p>
                        <a class="btn btn-primary mt-md" href="#/watch/${encodeURIComponent(String(active.order_id || ''))}">ادامه یا انصراف از پرداخت قبلی</a>
                    </div>`;
                return;
            }
            renderInvoiceView();
        } catch (err) {
            if (!current(anchor)) return;
            const orderId = paymentOrderId(err.data?.obj?.order_id);
            const definitive = typeof err.status === 'number' && [400, 422].includes(err.status)
                && !err.code && err.data?.status === false && !orderId;
            if (!definitive) {
                unknown('نتیجهٔ ساخت فاکتور مشخص نیست', orderId);
                return;
            }
            opts.onInvoiceRejected?.();
            view.innerHTML = `<div class="empty">
                <h3>ساخت فاکتور پذیرفته نشد</h3><p>${escapeHtml(err.message || '')}</p>
                <button type="button" class="btn btn-primary" id="retry-invoice">انتخاب ارز</button></div>`;
            const retry = view.querySelector('#retry-invoice');
            retry.addEventListener('click', () => { if (current(retry)) step1Currencies(); });
        } finally {
            writing = false;
        }
    }


    function renderInvoiceView() {
        const inv = state.invoice;
        const isManual = !!(state.currency && state.currency.is_manual);
        const apiUrl = (window.__APP_CONFIG__ || {}).apiUrl || '/api';
        const qrPayload = inv.wallet_to;

        const v = Math.floor(Date.now() / (60 * 60 * 1000));
        const _qrOn = (window.__APP_CONFIG__ || {}).qrEnabled !== false;
        view.innerHTML = `
            <a href="#" class="page-back" id="crypto-back">
                ${icon('chevronRight', 'class="ico"')}
                <span>بازگشت</span>
            </a>
            <article class="payment-flow crypto-page">
                ${cryptoHeading('جزئیات انتقال تو', '۲ از ۳')}
                <div class="crypto-body">
                    <p class="section-title">${isManual ? icon('wrench', 'class="ico ico-accent"') : exchangeIcon('ico-accent')} جزئیات پرداخت — ${escapeHtml(state.currency.name)}${isManual ? ' (بررسی دستی)' : ''}</p>
                    <p class="muted" style="font-size:13px">
                        مبلغ روبه‌رو را به آدرس زیر روی شبکه‌ی <b>${escapeHtml(inv.network)}</b> ارسال کنید.
                        مبلغ دقیق نمایش‌داده‌شده را در یک انتقال بفرستید. در برداشت صرافی، مبلغ دریافتی بعد از کسر کارمزد را بررسی کنید.
                    </p>

                    ${isManual ? `
                        <div class="callout mt-md" style="background:var(--gold-soft, rgba(212,184,120,.12));border-color:var(--gold)">
                            ${icon('alert', 'class="ico ico-leading"')}
                            <div>این شبکه به‌صورت خودکار بررسی نمی‌شود. بعد از ارسال هش، باید <b>عکس رسید تراکنش</b> را نیز آپلود کنید و تایید نهایی توسط ادمین انجام می‌شود.</div>
                        </div>` : ''}

                    <div class="crypto-network">${icon('globe')} شبکهٔ انتقال <strong dir="ltr">${escapeHtml(inv.network)}</strong></div>

                    <div class="sub-link-box wallet-big-box mt-md">
                        <div class="label">${icon('wallet')} <span>آدرس کیف‌پول دریافت‌کننده</span></div>
                        <button type="button" class="crypto-copy-value" id="copy-wallet" aria-label="کپی آدرس کیف پول"><span dir="ltr">${escapeHtml(inv.wallet_to)}</span>${icon('copy')}</button>
                    </div>

                    ${_qrOn ? `<details class="crypto-qr-details"><summary>${icon('qrCode')} نمایش QR آدرس ${icon('chevronDown')}</summary><div class="qr-panel"><div class="qr-frame"><img id="crypto-qr-img" alt="QR آدرس کیف پول" /></div></div></details>` : ''}

                    <div class="kv mt-md">
                        <span class="kv-label">${icon('coin')} مبلغ قابل پرداخت</span>
                        <span class="kv-value mono gold">${escapeHtml(Number(inv.amount_toman_final || inv.amount_toman || 0).toLocaleString('en-US'))} تومان</span>
                    </div>

                    <div class="sub-link-box mt-sm">
                        <div class="label">${icon('coin')} <span>مبلغ دقیق ${escapeHtml(state.currency.code)}</span></div>
                        <button type="button" class="crypto-copy-value crypto-exact-value" id="copy-amount" aria-label="کپی مبلغ دقیق رمزارز"><span dir="ltr">${escapeHtml(inv.crypto_amount)}</span>${icon('copy')}</button>
                        <div class="muted" style="font-size:12px;text-align:center;margin-top:4px">(معادل ${escapeHtml(Number(inv.amount_toman_final || inv.amount_toman || 0).toLocaleString('en-US'))} تومان)</div>
                    </div>

                    ${inv.wallet_memo ? `
                        <div class="callout mt-sm" style="background:var(--red-soft);border-color:var(--red)">
                            ${icon('alert', 'class="ico ico-leading"')}
                            <div>
                                <b>توجه (memo):</b> برای شبکه‌ی ${escapeHtml(inv.network)}، حتماً <code>memo</code> زیر را در تراکنش بگنجانید — وگرنه تراکنش از دست می‌رود.
                                <button type="button" class="crypto-copy-value" id="copy-memo" aria-label="کپی memo"><span dir="ltr">${escapeHtml(inv.wallet_memo)}</span>${icon('copy')}</button>
                            </div>
                        </div>` : ''}

                    <div class="kv mt-md">
                        <span class="kv-label">${icon('hourglass')} ${isManual ? 'روش تایید' : 'پس از ارسال هش'}</span>
                        <span class="kv-value mono">${isManual ? 'بررسی دستی ادمین' : '۳۰ دقیقه برای تایید'}</span>
                    </div>
                    <div class="kv">
                        <span class="kv-label">${icon('fileText')} کد فاکتور</span>
                        <span class="kv-value mono gold">${escapeHtml(inv.order_id)}</span>
                    </div>

                    <button type="button" class="btn btn-primary btn-block mt-md" id="goto-hash">
                        ${icon('check', 'class="ico ico-leading"')}
                        <span>پرداخت کردم — ارسال هش</span>
                    </button>
                </div>
            </article>`;
        setupBack(() => cancelInvoice(view.querySelector('#crypto-back'), () => {
            opts.onInvoiceRejected?.();
            step1Currencies();
        }));

        const $qrImg = view.querySelector('#crypto-qr-img');
        if ($qrImg) {
            fetch(`${apiUrl}/qr.php?d=${encodeURIComponent(qrPayload)}&s=560&v=${v}`, { credentials: 'same-origin' })
                .then((res) => {
                    if (!res.ok) throw new Error('QR load failed');
                    return res.blob();
                })
                .then(blobToDataUrl)
                .then(dataUrl => { if (current($qrImg)) $qrImg.src = dataUrl; })
                .catch(() => { const panel = $qrImg.closest('.crypto-qr-details'); if (panel && current($qrImg)) panel.remove(); });
        }


        const copyHandlers = [
            ['#copy-wallet', inv.wallet_to],
            ['#copy-amount', inv.crypto_amount],
        ];
        if (inv.wallet_memo) copyHandlers.push(['#copy-memo', inv.wallet_memo]);

        copyHandlers.forEach(([sel, val]) => {
            const $el = view.querySelector(sel);
            if (!$el) return;
            $el.addEventListener('click', async () => {
                if (!current($el)) return;
                const ok = await copyToClipboard(String(val));
                if (!current($el)) return;
                hapticImpact('light');
                toast(ok ? 'کپی شد' : 'خطا در کپی', ok ? 'success' : 'error');
            });
        });

        const hash = view.querySelector('#goto-hash');
        hash.addEventListener('click', () => { if (!writing && current(hash)) step4Hash(); });
    }


    function step4Hash() {
        const inv = state.invoice;
        const isManual = state.currency?.is_manual;
        view.innerHTML = `
            <a href="${resumed ? watchHref(inv.order_id) : '#'}" class="page-back" id="crypto-back">
                ${icon('chevronRight', 'class="ico"')}
                <span>${resumed ? 'بازگشت به وضعیت پرداخت' : 'بازگشت'}</span>
            </a>
            <article class="payment-flow crypto-page">
                ${cryptoHeading('آخرین قدم؛ ثبت تراکنش', '۳ از ۳')}
                <div class="crypto-body">
                    <p class="section-title">${icon('fileText')} ارسال هش تراکنش</p>
                    <p class="muted" style="font-size:13px">هش تراکنش (Transaction Hash) یا لینک آن را ارسال کنید — نه آدرس کیف‌پول.</p>

                    <div class="form-row mt-md">
                        <label class="muted" style="font-size:12px">هش یا لینک تراکنش</label>
                        <textarea id="hash-input" rows="3" dir="ltr" spellcheck="false" aria-label="هش یا لینک تراکنش" placeholder="مثلاً: هش تراکنش یا لینک آن از اکسپلورر شبکه"></textarea>
                    </div>

                    <button type="button" class="btn btn-primary btn-block mt-md" id="hash-submit">
                        ${icon('check', 'class="ico ico-leading"')}
                        <span>ثبت ${isManual ? 'و ادامه' : 'و بررسی تراکنش'}</span>
                    </button>

                    <p class="muted mt-sm" style="font-size:11px;text-align:center">
                        ${isManual
                            ? 'پس از ثبت هش، باید عکس رسید تراکنش را نیز آپلود کنید — تایید نهایی توسط ادمین انجام می‌شود.'
                            : 'پس از ثبت، ربات هر ۱-۲ دقیقه یک‌بار شبکه را بررسی می‌کند.'}
                    </p>
                    ${resumed ? `<p class="muted">کد پیگیری: <bdi>${escapeHtml(inv.order_id)}</bdi></p>` : ''}
                    ${resumed && offlineCryptoContinuation(resumed, inv.order_id, flow)?.canCancel ? '<button type="button" class="btn btn-ghost btn-block" id="crypto-resume-cancel">لغو فاکتور</button>' : ''}
                </div>
            </article>`;
        if (resumed) wireStatusLink(view.querySelector('#crypto-back'), () => !writing && current());
        else setupBack(() => renderInvoiceView());

        const $input = view.querySelector('#hash-input');
        const $btn   = view.querySelector('#hash-submit');
        const $label = $btn.querySelector('span:last-child');
        if (resumed) $input.focus({ preventScroll: true });
        const cancel = view.querySelector('#crypto-resume-cancel');
        cancel?.addEventListener('click', () => cancelInvoice(cancel, () => { window.location.hash = '#/account'; }, true));

        $btn.addEventListener('click', async () => {
            if (writing || !current($btn)) return;
            const val = ($input.value || '').trim();
            if (!val) {
                toast('لطفاً هش تراکنش را وارد کنید', 'warn');
                return;
            }
            writing = true;
            const old = $label.textContent;
            $btn.disabled = true;
            $label.textContent = 'در حال ثبت…';
            try {
                if (!await checkAction($btn, 'hash') || !current($btn)) return;
                const response = await call('crypto_submit_hash', {
                    method: 'POST', body: { order_id: inv.order_id, hash: val },
                });
                if (!current($btn)) return;
                const result = response?.obj;
                if (result?.order_id != null && result.order_id !== inv.order_id) {
                    unknown('نتیجهٔ ثبت هش مشخص نیست', inv.order_id);
                    return;
                }
                if (result?.kind === 'hash_submitted_receipt_required' && result.receipt_required === true) {
                    if (await checkAction($btn, 'receipt') && current($btn)) step5bReceiptUpload();
                } else if (result?.kind === 'hash_submitted' && result.receipt_required === false) {
                    step5Watch();
                } else {
                    unknown('نتیجهٔ ثبت هش مشخص نیست', inv.order_id);
                }
            } catch (err) {
                if (!current($btn)) return;
                if (err.status === 422 && err.data?.status === false) {
                    toast(err.message || 'هش پذیرفته نشد', 'error', 5000);
                    $btn.disabled = false;
                    $label.textContent = old;
                } else {
                    unknown('نتیجهٔ ثبت هش مشخص نیست', inv.order_id);
                }
            } finally {
                writing = false;
            }
        });
    }


    function step5bReceiptUpload() {
        const inv = state.invoice;
        view.innerHTML = `
            <a href="${watchHref(inv.order_id)}" class="page-back" data-crypto-status>
                ${icon('chevronRight', 'class="ico"')}<span>بازگشت به وضعیت پرداخت</span>
            </a>
            <article class="payment-flow crypto-page">
                ${cryptoHeading('تصویر رسید تراکنش', '۳ از ۳')}
                <div class="crypto-body">
                    <p class="section-title">${icon('wrench', 'class="ico ico-accent"')} بررسی دستی — ارسال رسید</p>
                    <p class="muted" style="font-size:13px">این شبکه به‌صورت خودکار بررسی نمی‌شود. برای ثبت درخواست بررسی توسط ادمین، عکس رسید تراکنش را آپلود کنید.</p>

                    <div class="card-section mt-md receipt-upload-zone">
                        <input type="file" id="crypto-receipt-file" accept="image/*" capture="environment" style="display:none" />
                        <button type="button" id="crypto-receipt-pick" class="btn btn-primary btn-block mt-sm">
                            ${icon('download', 'class="ico ico-leading"')}
                            <span>انتخاب عکس رسید</span>
                        </button>

                        <div id="crypto-receipt-preview" class="hidden mt-sm">
                            <img id="crypto-receipt-preview-img" alt="پیش‌نمایش" class="receipt-preview-img" />
                            <button type="button" id="crypto-receipt-submit" class="btn btn-primary btn-block mt-sm">
                                ${icon('send', 'class="ico ico-leading"')}
                                <span class="crypto-receipt-submit-label">ارسال رسید برای ادمین</span>
                            </button>
                        </div>

                        <p class="muted mono mt-md" style="font-size:11px">کد پیگیری: <bdi>${escapeHtml(inv.order_id)}</bdi></p>
                    </div>
                </div>
            </article>`;

        const $file = view.querySelector('#crypto-receipt-file');
        const $pick = view.querySelector('#crypto-receipt-pick');
        const $preview = view.querySelector('#crypto-receipt-preview');
        const $previewImg = view.querySelector('#crypto-receipt-preview-img');
        const $submit = view.querySelector('#crypto-receipt-submit');
        wireStatusLink(view.querySelector('[data-crypto-status]'), () => !writing && current());
        if (resumed) $pick.focus({ preventScroll: true });

        let selected = null;
        $submit.disabled = true;
        $pick.addEventListener('click', () => { if (!writing && current($pick)) $file.click(); });
        $file.addEventListener('change', async () => {
            if (writing || !current($file)) return;
            const file = $file.files[0];
            selected = null;
            $submit.disabled = true;
            $preview.classList.add('hidden');
            $previewImg.removeAttribute('src');
            if (!file) return;
            if (!validCardImage(file)) {
                toast('یک تصویر معتبر تا حجم ۸ مگابایت انتخاب کنید.', 'warn', 4000);
                $file.value = '';
                return;
            }
            try {
                const url = await blobToDataUrl(file);
                if (!current($file) || $file.files[0] !== file || writing) return;
                selected = file;
                $previewImg.src = url;
                $preview.classList.remove('hidden');
                $submit.disabled = false;
            } catch (_) {
                if (current($file) && $file.files[0] === file) toast('نمایش پیش‌نمایش تصویر ممکن نیست', 'error', 3000);
            }
        });

        $submit.addEventListener('click', async () => {
            if (writing || !current($submit) || !selected || $file.files[0] !== selected) return;
            writing = true;
            $submit.disabled = true;
            $pick.disabled = true;
            $submit.querySelector('.crypto-receipt-submit-label').textContent = 'در حال ارسال…';
            try {
                if (!await checkAction($submit, 'receipt') || !current($submit)) return;
                if ($file.files[0] !== selected) {
                    unknown('تصویر رسید تغییر کرده است', inv.order_id);
                    return;
                }
                await postCardForm('crypto_upload_receipt', receiptForm(inv.order_id, selected), context, inv.order_id);
                if (!current($submit)) return;
                const fresh = await call('payment_status', { params: { order_id: inv.order_id } });
                if (!current($submit)) return;
                const outcome = describePayment(fresh?.obj, inv.order_id, flow);
                if (offlineCryptoContinuation(fresh?.obj, inv.order_id, flow)?.receiptReceived) {
                    hapticNotify('success');
                    step6ManualPending('ثبت رسید تأیید شد. نتیجهٔ پرداخت جداگانه بررسی می‌شود.');
                } else if (['recharged', 'ready', 'applied', 'settling', 'rejected', 'expired', 'canceled', 'refunded', 'wallet-credit'].includes(outcome.kind)) {
                    showPaymentOutcome(view, inv.order_id, outcome, context, true);
                } else {
                    receiptUnconfirmed(inv.order_id);
                }
            } catch (_) {
                if (current($submit)) receiptUnconfirmed(inv.order_id);
            } finally {
                writing = false;
            }
        });
    }


    function step6ManualPending(message) {
        const inv = state.invoice;
        view.innerHTML = `
            <article class="payment-flow crypto-page payment-outcome" data-outcome="receipt">
                ${cryptoHeading('در انتظار بررسی رسید', '')}
                <div class="crypto-body" style="text-align:center;padding:22px">
                    <div style="font-size:42px;line-height:1;color:var(--gold-bright);margin:4px 0 10px">
                        ${icon('checkCircle', 'class="ico ico-xxl"')}
                    </div>
                    <h2 tabindex="-1" data-crypto-confirmed style="margin:6px 0;font-size:18px">در انتظار تایید ادمین</h2>
                    <p class="muted">${escapeHtml(message)}</p>
                    <div class="kv mt-md"><span class="kv-label">کد فاکتور</span><span class="kv-value mono gold">${escapeHtml(inv.order_id)}</span></div>
                    <div class="row-spread mt-md stack-on-mobile" style="gap:10px">
                        <a href="${watchHref(inv.order_id)}" class="btn btn-primary" data-crypto-status>بررسی همین پرداخت</a>
                        <a href="#/account" class="btn btn-primary btn-block" style="flex:1">حساب من</a>
                        <a href="#/" class="btn btn-ghost btn-block" style="flex:1">بازگشت به خانه</a>
                    </div>
                </div>
            </article>`;
        wireStatusLink(view.querySelector('[data-crypto-status]'), () => current());
        view.querySelector('[data-crypto-confirmed]').focus({ preventScroll: true });
    }


    function step5Watch() {
        const orderId = state.invoice.order_id;
        state.cleanup?.();
        state.cleanup = startGatewayWatch(view, {
            orderId,
            title: 'در حال بررسی هش تراکنش…',
            subtitle: 'ربات هر ۱-۲ دقیقه یک‌بار شبکه را چک می‌کند. تا تایید شدن منتظر بمانید.',
            isCrypto: true, method: OFFLINE_CRYPTO_METHOD, mode: flow, timeoutSec: 1800, pollEverySec: 5,
            resumed: {
                initialStatus: { flow },
                isCurrent: context.current,
                statusOnly: true,
                onSessionChanged: () => { if (context.mounted()) current(); },
                onOutcome: outcome => {
                    if (!current()) return;
                    if (outcome.kind === 'unknown') {
                        unknown('نتیجهٔ پرداخت مشخص نیست', orderId);
                    } else {
                        showPaymentOutcome(view, orderId, outcome, context, true);
                    }
                },
            },
            onCancel: () => { if (current()) window.location.hash = '#/account'; },
        });
    }


    if (resumed) {
        const proof = offlineCryptoContinuation(resumed, resumed.order_id, flow);
        if (!proof?.action) return;
        state.invoice = { order_id: resumed.order_id };
        state.currency = { is_manual: proof.mode === 'manual' };
        if (proof.action === 'hash') step4Hash();
        else step5bReceiptUpload();
        return () => state.cleanup?.();
    }
    if (state.amount <= 0) {
        view.innerHTML = `
            <div class="empty">
                ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                <h3>مبلغ نامعتبر</h3>
                <p class="muted">لطفاً ابتدا مبلغ شارژ را وارد کنید.</p>
                <a href="#/recharge" class="btn btn-primary mt-md">بازگشت به شارژ</a>
            </div>`;
        return;
    }
    step1Currencies();
}
