import { paymentResultHtml } from '../payment-view.js?v=2';
import { call } from '../api.js?v=0.0.53';
import { escapeHtml, fmtPrice, skeletonList, toast, wireAmountInput, amountValue } from '../utils.js?v=0.0.53';
import { hapticImpact, hapticNotify, isDesktopPlatform } from '../telegram.js?v=0.0.52';
import { icon } from '../icons.js?v=0.0.52';
import { paymentContext, paymentOrderId, showRecovery, showVerifyPending } from '../card-verify.js?v=0.0.9';
import { handleInitResult as showCardInstructions } from '../payment-ui.js?v=0.0.77';

function iconForMethod(m) {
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


function exchangeSvgIcon(extraClass = 'ico-accent') {
    return `<svg viewBox="0 0 16 16" xmlns="http://www.w3.org/2000/svg" class="ico ${extraClass}" fill="currentColor" aria-hidden="true"><path d="M0 5a5.002 5.002 0 0 0 4.027 4.905 6.46 6.46 0 0 1 .544-2.073C3.695 7.536 3.132 6.864 3 5.91h-.5v-.426h.466V5.05c0-.046 0-.093.004-.135H2.5v-.427h.511C3.236 3.24 4.213 2.5 5.681 2.5c.316 0 .59.031.819.085v.733a3.46 3.46 0 0 0-.815-.082c-.919 0-1.538.466-1.734 1.252h1.917v.427h-1.98c-.003.046-.003.097-.003.147v.422h1.983v.427H3.93c.118.602.468 1.03 1.005 1.229a6.5 6.5 0 0 1 4.97-3.113A5.002 5.002 0 0 0 0 5zm16 5.5a5.5 5.5 0 1 1-11 0 5.5 5.5 0 0 1 11 0zm-7.75 1.322c.069.835.746 1.485 1.964 1.562V14h.54v-.62c1.259-.086 1.996-.74 1.996-1.69 0-.865-.563-1.31-1.57-1.54l-.426-.1V8.374c.54.06.884.347.966.745h.948c-.07-.804-.779-1.433-1.914-1.502V7h-.54v.629c-1.076.103-1.808.732-1.808 1.622 0 .787.544 1.288 1.45 1.493l.358.085v1.78c-.554-.08-.92-.376-1.003-.787H8.25zm1.96-1.895c-.532-.12-.82-.364-.82-.732 0-.41.311-.719.824-.809v1.54h-.005zm.622 1.044c.645.145.943.38.943.796 0 .474-.37.8-1.02.86v-1.674l.077.018z"/></svg>`;
}


function methodVisualHtml(m, extraClass = 'ico-accent') {
    const key = iconForMethod(m);
    return (key === 'exchange') ? exchangeSvgIcon(extraClass) : icon(key, `class="ico ${extraClass}"`);
}

function stripEmoji(s) {
    return String(s || '')
        .replace(/^[\u{1F000}-\u{1FFFF}\u{2600}-\u{27BF}\u{2300}-\u{23FF}\u{1F300}-\u{1F9FF}\s]+/u, '')
        .replace(/[\u{1F000}-\u{1FFFF}\u{2600}-\u{27BF}\u{2300}-\u{23FF}\u{1F300}-\u{1F9FF}]+$/u, '')
        .trim();
}

function fmtNum(n) {
    return Number(n || 0).toLocaleString('fa-IR');
}

export async function recharge(view) {
    view.innerHTML = `
        <a href="#/account" class="page-back">
            ${icon('chevronLeft', 'class="ico"')}
            <span>بازگشت</span>
        </a>

        <article class="recharge-page">
            <header class="recharge-hero">
                <span class="recharge-hero-icon">${icon('wallet')}</span>
                <div><span class="pay-eyebrow">کیف پول تو</span><h1>آمادهٔ خرید بعدی.</h1><p>روش پرداخت را انتخاب کن و کیف پولت را شارژ کن.</p></div>
            </header>
                <div id="recharge-host">
                    ${skeletonList(3)}
                </div>
        </article>
    `;

    const $host = view.querySelector('#recharge-host');
    const pageContext = paymentContext($host);
    const charge = { locked: false };

    let data = null;
    try {
        const res = await call('payment_methods');
        if (!pageContext.current()) return;
        data = res?.obj;
    } catch (err) {
        if (!pageContext.current()) return;
        $host.innerHTML = `
            <div class="empty">
                ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                <h3>خطا در دریافت روش‌های پرداخت</h3>
                <p class="muted">${escapeHtml(err.message || '')}</p>
            </div>`;
        return;
    }

    const methods = Array.isArray(data?.methods) ? data.methods : [];
    if (methods.length === 0) {
        $host.innerHTML = `
            <div class="empty">
                ${icon('info', 'class="ico ico-xxl ico-muted"')}
                <h3>روش پرداختی فعال نیست</h3>
                <p class="muted">برای فعال‌سازی روش‌های پرداخت، از پنل مدیریت ربات اقدام کنید.</p>
            </div>`;
        return;
    }

    const limits = data.limits || { min: 0, max: 0 };
    const balance = Number(data.balance || 0);

    $host.innerHTML = `
        <div class="recharge-balance">
            <div class="recharge-balance-heading"><span>${icon('wallet')} موجودی کیف پول</span><span class="pay-eyebrow">تومان</span></div>
            <strong id="wallet-balance">${escapeHtml(fmtPrice(balance))}</strong>
            <div class="recharge-limits">${icon('chart')} <span>بازهٔ شارژ</span><b>${escapeHtml(fmtPrice(limits.min))} تا ${escapeHtml(fmtPrice(limits.max))}</b></div>
        </div>

        <details class="recharge-gift">
            <summary>${icon('coin')} کد هدیه داری؟ ${icon('chevronDown')}</summary>
            <p class="muted" style="font-size:12px">کد را وارد کن تا مبلغ هدیه به کیف پولت اضافه شود.</p>
            <div class="form-row mt-sm" style="display:flex;gap:8px">
                <input id="gift-code" type="text" inputmode="text" autocomplete="off"
                       aria-label="کد هدیه" placeholder="کد هدیه" style="flex:1" />
                <button id="gift-submit" type="button" class="btn btn-primary">ثبت</button>
            </div>
        </details>

        <div class="pay-list-heading"><h2>روش پرداخت</h2><span>یک روش را برای ادامه انتخاب کن</span></div>
        <div class="payment-methods mt-md" id="pay-list">
            ${methods.map(renderMethodCard).join('')}
        </div>

        <div id="pay-form-host"></div>
        <div id="pay-result-host"></div>
    `;

    const $giftInput = view.querySelector('#gift-code');
    const $giftSubmit = view.querySelector('#gift-submit');
    if ($giftSubmit && $giftInput) {
        $giftSubmit.addEventListener('click', async () => {
            const code = String($giftInput.value || '').trim();
            if (!code) { toast('کد هدیه را وارد کنید', 'warn'); return; }
            $giftSubmit.disabled = true;
            const old = $giftSubmit.textContent;
            $giftSubmit.textContent = '...';
            try {
                const r = await call('redeem_giftcode', { method: 'POST', body: { code } });
                const obj = r?.obj || {};
                hapticNotify('success');
                toast(obj.message || 'کد هدیه اعمال شد', 'success', 4000);
                const $bal = view.querySelector('#wallet-balance');
                if ($bal && obj.new_balance != null) $bal.textContent = fmtPrice(Number(obj.new_balance));
                $giftInput.value = '';
            } catch (err) {
                hapticNotify('error');
                toast(err.message || 'کد هدیه نامعتبر است', 'error', 4000);
            } finally {
                $giftSubmit.disabled = false;
                $giftSubmit.textContent = old;
            }
        });
    }

    const $list = view.querySelector('#pay-list');
    $list.addEventListener('click', async (e) => {
        const card = e.target.closest('[data-method]');
        if (!card || charge.locked || !pageContext.current()) return;
        $list.querySelectorAll('.pay-card').forEach((c) => c.classList.remove('is-selected'));
        card.classList.add('is-selected');
        hapticImpact('light');
        const method = methods.find((m) => m.id === card.dataset.method);
        if (!method) return;


        if (method.kind === 'url' && method.url) {
            openLink(method.url);
            return;
        }


        const methodLimits = resolveMethodLimits(method, limits);

        const cryptoOfflineIds = ['crypto_offline', 'digitaltron'];
        if (method.kind === 'crypto_offline' || cryptoOfflineIds.includes(method.id)) {
            renderCryptoOfflineForm(view, methodLimits, data.randomWallet);
            return;
        }

        renderForm(view, method.id, method, methodLimits, data.randomWallet, charge);
    });
}


function resolveMethodLimits(method, fallback) {
    const fb = fallback || { min: 0, max: 0 };
    const m = Number(method && method.min);
    const x = Number(method && method.max);
    if (m > 0 && x > 0) return { min: m, max: x };
    return { min: Number(fb.min || 0), max: Number(fb.max || 0) };
}


function presetAmountGridHtml(randomWallet) {
    const amounts = (randomWallet && randomWallet.enabled && Array.isArray(randomWallet.amounts))
        ? randomWallet.amounts : [];
    if (amounts.length === 0) return '';
    return `
        <div class="preset-amount-grid mt-sm" style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
            ${amounts.map((a) => `<button type="button" class="btn btn-secondary preset-amount-btn" data-amount="${Number(a)}">${fmtNum(a)} تومان</button>`).join('')}
            <button type="button" class="btn btn-secondary preset-amount-custom" style="grid-column:1 / -1">✍️ رقم دلخواه</button>
        </div>`;
}

function wirePresetAmountGrid($host, randomWallet, $amountInput, $customWrap) {
    const hasPresets = !!(randomWallet && randomWallet.enabled && Array.isArray(randomWallet.amounts) && randomWallet.amounts.length > 0);
    if (!hasPresets) {
        if ($customWrap) $customWrap.style.display = '';
        return;
    }
    if ($customWrap) $customWrap.style.display = 'none';
    $host.querySelectorAll('.preset-amount-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            $host.querySelectorAll('.preset-amount-btn').forEach((b) => b.classList.remove('is-selected'));
            btn.classList.add('is-selected');
            $amountInput.value = btn.dataset.amount;
            $amountInput.dispatchEvent(new Event('input'));
        });
    });
    const $customBtn = $host.querySelector('.preset-amount-custom');
    if ($customBtn) {
        $customBtn.addEventListener('click', () => {
            $host.querySelectorAll('.preset-amount-btn').forEach((b) => b.classList.remove('is-selected'));
            $customBtn.classList.add('is-selected');
            if ($customWrap) $customWrap.style.display = '';
            $amountInput.focus();
        });
    }
    if ($amountInput) {
        $amountInput.addEventListener('input', () => {
            const currentRaw = amountValue($amountInput);
            const matchesPreset = Array.from($host.querySelectorAll('.preset-amount-btn'))
                .some((b) => b.classList.contains('is-selected') && b.dataset.amount === currentRaw);
            if (!matchesPreset && $customBtn) {
                $host.querySelectorAll('.preset-amount-btn').forEach((b) => b.classList.remove('is-selected'));
                $customBtn.classList.add('is-selected');
            }
        });
    }
}

function renderCryptoOfflineForm(view, limits, randomWallet) {
    const $host = view.querySelector('#pay-form-host');
    const $result = view.querySelector('#pay-result-host');
    if (!$host) return;
    if ($result) $result.innerHTML = '';

    $host.innerHTML = `
        <div class="card-section">
            <p class="section-title">${exchangeSvgIcon('ico-accent')} ارز آفلاین (هش‌چکر)</p>
            <p class="muted" style="font-size:13px">ابتدا مبلغ شارژ (تومان) را وارد کنید — سپس ارز و حالت پرداخت را انتخاب می‌کنید.</p>

            ${presetAmountGridHtml(randomWallet)}

            <div class="form-row mt-sm" id="crypto-amount-wrap">
                <label for="crypto-amount" class="muted" style="font-size:12px">مبلغ شارژ (تومان)</label>
                <input id="crypto-amount" type="text" inputmode="numeric"
                       placeholder="مثال: ${fmtNum(Math.max(limits.min, 50000))}" />
            </div>

            <button id="crypto-start" type="button" class="btn btn-primary btn-block mt-md">
                ${icon('arrowLeft', 'class="ico ico-leading"')}
                <span>ادامه و انتخاب ارز</span>
            </button>
        </div>`;

    const $amt = $host.querySelector('#crypto-amount');
    const $btn = $host.querySelector('#crypto-start');
    const $amtWrap = $host.querySelector('#crypto-amount-wrap');
    wireAmountInput($amt);
    wirePresetAmountGrid($host, randomWallet, $amt, $amtWrap);
    $btn.addEventListener('click', async () => {
        const amount = parseInt(amountValue($amt) || '0', 10);
        if (!amount || amount < limits.min || amount > limits.max) {
            toast(`مبلغ باید بین ${fmtNum(limits.min)} و ${fmtNum(limits.max)} باشد`, 'warn', 4000);
            return;
        }
        try {
            const mod = await import( './crypto-offline.js?v=6');
            if (mod && typeof mod.renderCryptoOffline === 'function') {
                mod.renderCryptoOffline(view, {
                    amount,
                    onBack: () => recharge(view),
                });
                return;
            }
        } catch (loadErr) {
            console.warn('[recharge] crypto-offline import failed', loadErr);
        }
        toast('فلوی ارز آفلاین در دسترس نیست', 'error', 4000);
    });
}

function renderMethodCard(m) {
    return `
        <button type="button" class="pay-card" data-method="${escapeHtml(m.id)}">
            ${methodVisualHtml(m, 'ico-accent')}
            <span class="pay-method-copy"><span class="pay-label">${escapeHtml(stripEmoji(m.label))}</span><small>${m.id === 'tonpay' ? 'واریز به کارت با بررسی خودکار' : String(m.id).startsWith('carttocart') ? 'واریز به کارت و ارسال رسید' : m.kind === 'crypto_offline' || m.id === 'digitaltron' ? 'واریز ارز دیجیتال' : 'ادامه از طریق این روش پرداخت'}</small></span>
            ${icon('chevronLeft', 'class="ico pay-arrow"')}
        </button>`;
}

function renderForm(view, methodId, method, limits, randomWallet, charge) {
    const $host = view.querySelector('#pay-form-host');
    const $result = view.querySelector('#pay-result-host');
    if (!$host) return;
    $result.innerHTML = '';

    $host.innerHTML = `
        <div class="card-section">
            <p class="section-title">${methodVisualHtml(method, 'ico-accent')} ${escapeHtml(stripEmoji(method.label))}</p>
            <p class="muted" style="font-size:13px">مبلغ مورد نظر را به تومان وارد کنید (بین <span class="mono accent">${fmtNum(limits.min)}</span> و <span class="mono accent">${fmtNum(limits.max)}</span>)</p>

            ${presetAmountGridHtml(randomWallet)}

            <div class="form-row mt-sm" id="pay-amount-wrap">
                <label for="pay-amount" class="muted" style="font-size:12px">مبلغ (تومان)</label>
                <input id="pay-amount" type="text" inputmode="numeric"
                       placeholder="مثال: ${fmtNum(Math.max(limits.min, 50000))}" />
            </div>

            <div class="form-row mt-sm" id="pay-discount-row" style="display:flex;gap:8px">
                <input id="pay-discount" type="text" autocomplete="off" placeholder="کد تخفیف شارژ (اختیاری)" style="flex:1" />
                <button id="pay-discount-apply" type="button" class="btn btn-secondary">اعمال</button>
            </div>
            <p class="muted" id="pay-discount-msg" style="font-size:12px;display:none"></p>

            <button id="pay-submit" type="button" class="btn btn-primary btn-block mt-md">
                ${icon('check', 'class="ico ico-leading"')}
                <span class="pay-submit-label">تأیید و ادامه</span>
                ${icon('arrowLeft', 'class="ico ico-trailing"')}
            </button>
        </div>
    `;

    const $amt = $host.querySelector('#pay-amount');
    const $amtWrap = $host.querySelector('#pay-amount-wrap');
    wireAmountInput($amt);
    wirePresetAmountGrid($host, randomWallet, $amt, $amtWrap);
    const $btn = $host.querySelector('#pay-submit');
    const context = paymentContext($btn);
    const checkSession = () => {
        if (context.current()) return true;
        if (context.mounted()) {
            charge.locked = true;
            $btn.disabled = true;
            showRecovery($result, '', 'نشست تغییر کرده است', 'پرداخت را از حساب فعلی باز کنید.');
        }
        return false;
    };
    const $btnLabel = $btn.querySelector('.pay-submit-label');

    let appliedChargeCode = '';
    const $disc = $host.querySelector('#pay-discount');
    const $discApply = $host.querySelector('#pay-discount-apply');
    const $discMsg = $host.querySelector('#pay-discount-msg');
    if ($amt) {
        $amt.addEventListener('input', () => {
            appliedChargeCode = '';
            if ($discMsg) $discMsg.style.display = 'none';
        });
    }
    if ($discApply && $disc) {
        $discApply.addEventListener('click', async () => {
            if (charge.locked || !checkSession()) return;
            const code = String($disc.value || '').trim();
            const amount = parseInt(amountValue($amt) || '0', 10);
            if (!code) { toast('کد تخفیف را وارد کنید', 'warn'); return; }
            if (!amount || amount < limits.min || amount > limits.max) {
                toast(`ابتدا مبلغ معتبر وارد کنید`, 'warn'); return;
            }
            $discApply.disabled = true;
            try {
                const r = await call('discount_validate', {
                    method: 'POST',
                    body: { code, context: 'charge', base_price: amount },
                });
                if (!checkSession()) return;
                const obj = r?.obj || {};
                appliedChargeCode = code;
                $discMsg.style.display = 'block';
                $discMsg.textContent = obj.message || 'کد تخفیف اعمال شد';
                hapticNotify('success');
            } catch (err) {
                if (!checkSession()) return;
                appliedChargeCode = '';
                $discMsg.style.display = 'block';
                $discMsg.textContent = err.message || 'کد تخفیف نامعتبر است';
                hapticNotify('error');
            } finally {
                if (context.current()) $discApply.disabled = false;
            }
        });
    }

    $btn.addEventListener('click', async () => {
        if (charge.locked || !checkSession()) return;
        const amount = parseInt(amountValue($amt) || '0', 10);
        if (!amount || amount <= 0) {
            toast('مبلغ را وارد کنید', 'warn');
            $amt.focus();
            return;
        }
        if (amount < limits.min || amount > limits.max) {
            toast(`مبلغ باید بین ${fmtNum(limits.min)} و ${fmtNum(limits.max)} باشد`, 'warn', 4000);
            return;
        }

        charge.locked = true;
        $btn.disabled = true;
        const oldLabel = $btnLabel.textContent;
        $btnLabel.textContent = 'در حال آماده‌سازی…';

        const release = () => {
            charge.locked = false;
            if (context.current()) {
                $btn.disabled = false;
                $btnLabel.textContent = oldLabel;
            }
        };
        try {
            const res = await call('payment_init', {
                method: 'POST',
                body: appliedChargeCode
                    ? { method: methodId, amount, discount_code: appliedChargeCode }
                    : { method: methodId, amount },
            });
            if (!checkSession()) return;
            const obj = res?.obj;
            if (!obj?.kind || (obj.kind === 'carttocart' && !paymentOrderId(obj.order_id))) {
                showRecovery($result, '', 'نتیجهٔ آغاز پرداخت مشخص نیست', 'وضعیت پرداخت را از حساب بررسی کنید.');
                return;
            }
            release();
            handleInitResult(view, methodId, obj);
        } catch (err) {
            if (!checkSession()) return;
            if (showVerifyPending(view, err, { onCancelled: release })) return;
            const orderId = paymentOrderId(err.data?.obj?.order_id);
            const uncertain = !err.status || err.status >= 500 || err.status === 408
                || ['NETWORK', 'TIMEOUT', 'BAD_JSON', 'EMPTY_BODY'].includes(err.code);
            if (orderId || uncertain) {
                showRecovery($result, orderId, 'نتیجهٔ آغاز پرداخت مشخص نیست', 'وضعیت پرداخت را بررسی کنید.');
                return;
            }
            hapticNotify('error');
            toast(err.message || 'خطا در آغاز پرداخت', 'error', 4000);
            release();
        }
    });
}


function isAutoConfirmGatewayId(id) {
    const x = String(id || '').toLowerCase();
    return (
        x === 'plisio' || x === 'nowpayment' || x === 'digitaltron' ||
        x.startsWith('iranpay') || x === 'tonpay' || x === 'rialit' || x === 'tetraminator' || x === 'cubepay' ||
        x === 'zarinpal' || x === 'blupal' || x === 'variza' || x === 'abangateway' || x === 'atlaspay'
    );
}

function handleInitResult(view, methodId, obj) {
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

        if (isAutoConfirmGatewayId(methodId)) {
            startGatewayWatchForRecharge(view, methodId, obj);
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
        startTonpayCustomForRecharge(view, obj);
        return;
    }

    if (obj.kind === 'atlaspay_custom') {
        if ($form) $form.innerHTML = '';
        startAtlaspayCustomForRecharge(view, obj);
        return;
    }

    if (obj.kind === 'carttocart') {
        showCardInstructions(view, methodId, obj, { flow: 'recharge' });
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

function openLink(url, opts) {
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

async function startTonpayCustomForRecharge(view, obj) {
    try {
        const mod = await import('./tonpay-custom.js?v=0.0.11');
        mod.startTonpayCustom(view, String(obj.order_id || ''), {
            mode: 'recharge',
            initialView: obj.view || null,
        });
    } catch (err) {
        console.warn('[recharge] tonpay-custom load failed', err);
        toast('بارگذاری صفحه پرداخت ناموفق بود. صفحه را رفرش کنید.', 'error', 4000);
    }
}

async function startAtlaspayCustomForRecharge(view, obj) {
    try {
        const mod = await import('./atlaspay-custom.js?v=0.0.4');
        mod.startAtlaspayCustom(view, String(obj.order_id || ''), {
            mode: 'recharge',
            initialView: obj.view || null,
        });
    } catch (err) {
        console.warn('[recharge] atlaspay-custom load failed', err);
        toast('بارگذاری صفحه پرداخت ناموفق بود. صفحه را رفرش کنید.', 'error', 4000);
    }
}

async function startGatewayWatchForRecharge(view, methodId, obj) {
    if (obj.url) openLink(obj.url);
    try {
        const mod = await import( './gateway-watch.js?v=5');
        if (!mod || typeof mod.startGatewayWatch !== 'function') {
            const $r = view.querySelector('#pay-result-host');
            if ($r) {
                $r.innerHTML = `
                    <div class="card-section">
                        <div class="empty">
                            ${icon('clock', 'class="ico ico-xxl ico-warn"')}
                            <h3>به درگاه پرداخت منتقل شدید</h3>
                            <p class="muted">پس از پرداخت، صفحه را رفرش کنید تا وضعیت به‌روزرسانی شود.</p>
                        </div>
                    </div>`;
            }
            return;
        }

        const isCrypto = methodId === 'plisio' || methodId === 'nowpayment' || methodId === 'digitaltron';
        mod.startGatewayWatch(view, {
            orderId: obj.order_id,
            title: isCrypto ? 'در انتظار تایید پرداخت ارزی…' : 'در انتظار تایید پرداخت…',
            subtitle: 'به‌محض تایید درگاه، نتیجه نمایش داده می‌شود.',
            gatewayUrl: obj.url,
            isCrypto,
            mode: 'recharge',
            method: methodId,
            expiresAtSec: (methodId === 'rialit' || methodId === 'tetraminator') ? Number(obj.expires_at || 0) : 0,
            timeoutSec: (methodId === 'cubepay' || methodId === 'tetraminator') ? 3600 : (methodId === 'atlaspay' ? 1200 : (methodId === 'tonpay' ? 86400 : (methodId === 'rialit' ? 1800 : 1800))),
            pollEverySec: 5,
            onSuccess: (st) => {
                const amount = Number(st.amount || 0).toLocaleString('en-US');
                view.innerHTML = `
                    <article class="payment-flow gateway-result payment-outcome" data-outcome="success">
                        <header class="card-window-bar">
                            <span class="dots"><span></span><span></span><span></span></span>
                            <span class="window-url">faoxima/recharge/done</span>
                        </header>
                        <div class="card-body" style="text-align:center;padding:22px">
                            <div style="font-size:42px;line-height:1;color:var(--green);margin:4px 0 10px">
                                ${icon('checkCircle', 'class="ico ico-xxl ico-success"')}
                            </div>
                            <h2 style="margin:6px 0;font-size:18px">شارژ کیف پول موفق</h2>
                            <p class="muted">مبلغ ${escapeHtml(amount)} تومان به حساب شما اضافه شد.</p>
                            <div class="kv mt-md"><span class="kv-label">کد پیگیری</span><span class="kv-value mono gold">${escapeHtml(st.order_id || '—')}</span></div>
                            <div class="row-spread mt-md stack-on-mobile" style="gap:10px">
                                <a href="#/account" class="btn btn-primary btn-block" style="flex:1">حساب من</a>
                                <a href="#/buy" class="btn btn-ghost btn-block" style="flex:1">خرید اشتراک</a>
                            </div>
                        </div>
                    </article>`;
            },
            onFail: (st) => {
                view.innerHTML = `
                    <article class="payment-flow gateway-result payment-outcome" data-outcome="danger">
                        <header class="card-window-bar">
                            <span class="dots"><span></span><span></span><span></span></span>
                            <span class="window-url">faoxima/recharge/fail</span>
                        </header>
                        <div class="card-body" style="text-align:center;padding:22px">
                            <div style="font-size:42px;line-height:1;color:var(--red);margin:4px 0 10px">
                                ${icon('xCircle', 'class="ico ico-xxl ico-warn"')}
                            </div>
                            <h2 style="margin:6px 0;font-size:18px">پرداخت ناموفق بود</h2>
                            <p class="muted">${escapeHtml(st.reason || 'تراکنش تایید نشد')}</p>
                            <p class="muted mt-sm" style="font-size:12px">کد فاکتور: <span class="mono">${escapeHtml(st.order_id || '—')}</span></p>
                            <div class="row-spread mt-md stack-on-mobile" style="gap:10px">
                                <a href="#/recharge" class="btn btn-primary btn-block" style="flex:1">تلاش مجدد</a>
                                <a href="#/" class="btn btn-ghost btn-block" style="flex:1">بازگشت به خانه</a>
                            </div>
                        </div>
                    </article>`;
            },
            onTimeout: () => {
                view.innerHTML = `
                    <article class="payment-flow gateway-result payment-outcome" data-outcome="warning">
                        <header class="card-window-bar">
                            <span class="dots"><span></span><span></span><span></span></span>
                            <span class="window-url">faoxima/recharge/timeout</span>
                        </header>
                        <div class="card-body" style="text-align:center;padding:22px">
                            <div style="font-size:42px;line-height:1;color:var(--yellow);margin:4px 0 10px">
                                ${icon('clock', 'class="ico ico-xxl ico-warn"')}
                            </div>
                            <h2 style="margin:6px 0;font-size:18px">زمان انتظار به پایان رسید</h2>
                            <p class="muted">۳۰ دقیقه گذشت و پرداخت تایید نشد. اگر مبلغ کسر شده، با پشتیبانی تماس بگیرید.</p>
                            <div class="row-spread mt-md stack-on-mobile" style="gap:10px">
                                <a href="#/recharge" class="btn btn-primary btn-block" style="flex:1">تلاش مجدد</a>
                                <a href="#/" class="btn btn-ghost btn-block" style="flex:1">بازگشت به خانه</a>
                            </div>
                        </div>
                    </article>`;
            },
        });
    } catch (err) {
        console.warn('[recharge] gateway-watch import failed', err);
    }
}
