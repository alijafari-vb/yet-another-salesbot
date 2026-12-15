import { durationCardsHtml, bindDurationCards, customPriceSummaryHtml, updateCustomPriceSummary } from '../custom-duration.js?v=1';
import { call } from '../api.js?v=0.0.53';
import {
    escapeHtml, fmtPrice, fmtIpLimit, fmtSymbolicLimit, skeletonList, emptyState, toast, fmtNumber,
} from '../utils.js?v=0.0.53';
import { hapticImpact, hapticNotify, showConfirm, getInitDataUnsafe } from '../telegram.js?v=0.0.52';
import { getBuyDraft, setBuyDraft, clearBuyDraft, getSession, isCurrentSession } from '../state.js';
import { icon } from '../icons.js?v=0.0.52';
import { isVerifyPayment, mountVerifiedCard, paymentOrderId, showVerifyPending, isSpecializedPayment, mountSpecializedPayment, paymentContext } from '../card-verify.js?v=0.0.9';
import { mountPurchaseReview, purchaseReviewActionHtml, purchaseReviewHtml } from '../purchase-review.js?v=2';
import {
    renderMethodCard, renderCardToCard, handleInitResult, inlinePaymentSummaryHtml, resolveWalletChoice,
} from '../payment-ui.js?v=0.0.77';

const planNumber = new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 2 });
const fmtPlanTerm = (value, unit) => {
    if (value === null || value === '' || !Number.isFinite(Number(value))) return '—';
    return Number(value) === 0 ? 'نامحدود' : `${planNumber.format(value)} ${unit}`;
};
const fmtGb = (value) => fmtPlanTerm(value, 'گیگ');
const fmtDays = (value) => fmtPlanTerm(value, 'روز');
const planTitle = (volume, days) => {
    const traffic = fmtGb(volume);
    const duration = fmtDays(days);
    if (traffic === 'نامحدود' && duration === 'نامحدود') return 'حجم و مدت نامحدود';
    return `${traffic === 'نامحدود' ? 'حجم نامحدود' : traffic}، ${duration === 'نامحدود' ? 'مدت نامحدود' : duration}`;
};

const catalogPlanName = (name) => String(name ?? '').trim().replace(/^پیش[\s\u200c-]*فرض(?:\s+|$)/u, '');
const catalogPrice = (value) => value == null || value === '' ? '—' : fmtPrice(value);
const allowedUsers = (plan) => fmtSymbolicLimit(plan)
    || (plan.ip_limit_guard_active ? fmtIpLimit(plan.ip_limit) : null);
const deviceLimit = (plan) => plan.hwid_limit_supported && Number(plan.hwid_limit) > 0
    ? `${plan.hwid_limit} دستگاه` : null;
const reviewQuote = (plan) => ({
    estimate: fmtPrice(plan.price),
    connections: plan.custom && plan.ip_limit > 0 ? planNumber.format(plan.ip_limit) : null,
    tariff: plan.duration_pricing ? `${planNumber.format(plan.price_per_gb)} تومان` : null,
});
const catalogRows = response => {
    if (!Array.isArray(response?.obj)) throw new Error('اطلاعات فهرست دریافت نشد.');
    return response.obj;
};


export function writeOutcomeUnknown(error) {
    const data = error?.data?.obj;
    return !error?.status || error.status >= 500 || error.status === 408
        || ['NETWORK', 'TIMEOUT', 'BAD_JSON', 'EMPTY_BODY', 'SESSION_CHANGED'].includes(error.code)
        || Boolean(data?.operation_id) || data?.code === 'checkout_registered';
}

export function writeReference(error) {
    return typeof error?.data?.obj?.operation_id === 'string' ? error.data.obj.operation_id : '';
}

export function validJourneyAmount(value) {
    return (typeof value === 'number' || (typeof value === 'string' && value.trim() !== ''))
        && Number.isFinite(Number(value)) && Number(value) >= 0;
}

export function isPaymentInstructions(methodId, result) {
    if (!paymentOrderId(result?.order_id)) return false;
    if (result?.kind === 'url') {
        return Boolean(result.url) || ['rialit', 'tetraminator'].includes(methodId);
    }
    return ['active_invoice', 'manual', 'tonpay_custom', 'atlaspay_custom', 'carttocart'].includes(result?.kind);
}

export function renderJourneyOutcome(host, { kind, reference = '', paymentId = '', focus = true }) {
    const copy = {
        unknown: ['نتیجه هنوز مشخص نیست', 'پیش از هر پرداخت تازه، وضعیت را در حساب کاربری یا از پشتیبانی بررسی کنید.'],
        pending: ['پرداخت در انتظار نتیجه است', 'وضعیت فعلی را در حساب کاربری بررسی کنید.'],
        failed: ['درخواست رد شد', 'پیام سرور را بررسی کنید. از حساب کاربری هم می‌توانید وضعیت پرداخت‌ها را ببینید.'],
        balance: ['موجودی کافی نیست', 'پس از افزایش موجودی، مبلغ سفارش را دوباره بررسی کنید.'],
    };
    const [title, description] = copy[kind];
    const order = paymentOrderId(paymentId);
    host.innerHTML = `<section class="journey-outcome" data-outcome="${kind}">
        <h3 tabindex="-1">${title}</h3>
        <p>${description}</p>
        ${reference ? `<p>شناسهٔ پیگیری <bdi>${escapeHtml(reference)}</bdi></p>` : ''}
        ${order ? `<p>کد پرداخت <bdi>${escapeHtml(order)}</bdi></p><p role="status"></p>` : ''}
        <div class="journey-links">
            ${kind === 'balance' ? '<a href="#/recharge" class="btn btn-primary">افزایش موجودی</a>' : ''}
            ${order ? `<button type="button" class="btn btn-primary">بررسی همین پرداخت</button>
                <a class="btn btn-primary" data-ready-service hidden>مشاهدهٔ اشتراک</a>
                <a href="#/watch/${encodeURIComponent(order)}" class="btn btn-ghost" data-resume-payment>بازکردن پیگیری این پرداخت</a>` : ''}
            <a href="#/account?payments=1" class="btn btn-ghost">وضعیت پرداخت‌ها</a>
            ${kind === 'unknown' && !order ? '<a href="#/history" class="btn btn-ghost">تاریخچهٔ تراکنش‌ها</a>' : ''}
            <a href="#/tickets" class="btn btn-ghost">پشتیبانی</a>
        </div>
    </section>`;
    if (order) {
        const button = host.querySelector('button');
        const status = host.querySelector('[role="status"]');
        const service = host.querySelector('[data-ready-service]');
        const route = window.location.hash;
        const session = getSession();
        const sessionChanged = () => {
            service.hidden = true;
            status.textContent = 'نشست تغییر کرده است. وضعیت را از حساب کاربری دنبال کنید.';
        };
        host.querySelectorAll('[data-ready-service], [data-resume-payment]').forEach(link => link.addEventListener('click', event => {
            if (isCurrentSession(session)) return;
            event.preventDefault();
            sessionChanged();
        }));
        button.addEventListener('click', async () => {
            if (button.getAttribute('aria-disabled') === 'true' || !button.isConnected) return;
            if (!isCurrentSession(session)) {
                sessionChanged();
                return;
            }
            button.setAttribute('aria-disabled', 'true');
            service.hidden = true;
            status.textContent = 'در حال بررسی وضعیت پرداخت…';
            try {
                const [response, { describePayment }] = await Promise.all([
                    call('payment_status', { params: { order_id: order } }),
                    import('../pending-payment-view.js?v=3'),
                ]);
                if (!button.isConnected || window.location.hash !== route) return;
                if (!isCurrentSession(session)) {
                    sessionChanged();
                    return;
                }
                const result = describePayment(response?.obj, order);
                status.textContent = result.text || result.title;
                if (result.href) {
                    service.href = result.href;
                    service.hidden = false;
                }
            } catch {
                if (button.isConnected && window.location.hash === route) {
                    status.textContent = isCurrentSession(session)
                        ? 'وضعیت این پرداخت در دسترس نیست. دوباره بررسی کنید یا با پشتیبانی در ارتباط باشید.'
                        : 'نشست تغییر کرده است. وضعیت را از حساب کاربری دنبال کنید.';
                }
            } finally {
                if (button.isConnected) button.removeAttribute('aria-disabled');
            }
        });
    }
    if (focus) host.querySelector('h3').focus();
}

/** Reuse the wallet UI and its wire contract. An ambiguous confirm/cancel ends the local choice. */
export async function resolveJourneyWalletChoice(host, payload, request, isCurrent, resolveWalletChoice) {
    let stop;
    const unknown = new Promise(resolve => { stop = resolve; });
    const choice = resolveWalletChoice(host, payload, async (action, options) => {
        try {
            if (!isCurrent()) throw new Error('Checkout view is no longer current');
            const result = await request(action, options);
            if (!isCurrent() || (action === 'checkout_confirm' && !result?.obj?.checkout?.checkout_id)) {
                throw new Error('Checkout outcome is unknown');
            }
            return result;
        } catch (error) {
            const code = error?.data?.obj?.code;
            if (action === 'checkout_cancel' || writeOutcomeUnknown(error)
                || (error.status === 409 && !['refresh_required', 'checkout_closed'].includes(code))) {
                stop({ kind: 'unknown', reference: writeReference(error) });
            }
            throw error;
        }
    });
    return Promise.race([unknown, choice.then(payment => payment ? { kind: 'payment', payment } : { kind: 'canceled' })]);
}

let _successModulePromise = null;
function loadSuccessModule() {
    if (_successModulePromise) return _successModulePromise;
    const cfg = (typeof window !== 'undefined' && window.__APP_CONFIG__) || {};
    const ver = (cfg.version || cfg.cacheBust || Date.now()).toString();
    try {
        const url = new URL('./service-success.js', import.meta.url);
        url.searchParams.set('v', `${ver}-0.0.3`);
        _successModulePromise = import(url.href).catch((err) => {
            console.warn('[buy] dynamic import of service-success.js with cache-bust failed, retrying plain', err);
            _successModulePromise = null;
            return import('./service-success.js');
        });
    } catch (e) {
        _successModulePromise = import('./service-success.js');
    }
    return _successModulePromise;
}


function renderFallbackSuccess(view, res) {
    const u = res.service.username;
    const id = res.order_id || res.service.id;
    view.innerHTML = `
        <article class="card card-window card-bare">
            <header class="card-window-bar">
                <span class="dots"><span></span><span></span><span></span></span>
                <span class="window-url">faoxima/buy/success</span>
            </header>
            <div class="card-body" style="text-align:center">
                <div style="font-size:48px;line-height:1;color:var(--green);margin:8px 0">
                    ${icon('checkCircle', 'class="ico ico-xxl ico-success"')}
                </div>
                <h2 style="margin:8px 0;font-size:20px">اشتراک شما با موفقیت ساخته شد</h2>
                <p class="muted">اطلاعات اتصال در جزئیات همین سفارش در دسترس است.</p>
                <div class="kv mt-md">
                    <span class="kv-label">کد پیگیری</span>
                    <span class="kv-value mono gold">${escapeHtml(id)}</span>
                </div>
                <div class="kv">
                    <span class="kv-label">نام اشتراک</span>
                    <span class="kv-value mono">${escapeHtml(u)}</span>
                </div>
                <div class="row-spread mt-md stack-on-mobile" style="gap:10px">
                    <a href="#/services/${encodeURIComponent(u)}/${encodeURIComponent(id)}" class="btn btn-primary btn-block" style="flex:1">مشاهده اشتراک</a>
                    <a href="#/services" class="btn btn-ghost btn-block" style="flex:1">اشتراک‌های من</a>
                </div>
            </div>
        </article>`;
}

const STEPS = [
    { key: 'panel',     label: 'موقعیت' },
    { key: 'category',  label: 'دسته‌بندی' },
    { key: 'time',      label: 'زمان' },
    { key: 'product',   label: 'پلن' },
    { key: 'confirm',   label: 'تایید' },
];

const FA_NUMS = ['۱', '۲', '۳', '۴', '۵'];
const STEP_DETAILS = [
    { title: 'انتخاب موقعیت', text: 'پلن‌های هر موقعیت در مرحلهٔ بعد نمایش داده می‌شوند.', ico: 'globe' },
    { title: 'انتخاب دسته‌بندی', text: 'یک دسته را انتخاب کنید یا همهٔ پلن‌ها را ببینید.', ico: 'fileText' },
    { title: 'انتخاب مدت اشتراک', text: 'با انتخاب مدت، پلن‌های همان بازه نمایش داده می‌شوند.', ico: 'calendar' },
    { title: 'انتخاب پلن', text: 'حجم، مدت و قیمت را پیش از انتخاب بررسی کنید.', ico: 'box' },
    { title: 'بررسی سفارش' },
];

export async function buy(view) {
    const draft = getBuyDraft();
    const route = window.location.hash;
    let writing = false;

    let step = computeStep(draft);

    function render(confirmPhase = null) {
        const restoreFocus = view.contains(document.activeElement);
        const detail = STEP_DETAILS[step];
        const title = `<h1 id="buy-step-title" class="journey-title" tabindex="-1">${detail.title}</h1>`;
        const firstStep = draft.panelAutoSelected && draft.panel ? 1 : 0;
        view.innerHTML = `
            <article class="buy-shell" aria-label="خرید اشتراک">
                <header class="buy-topline">
                    <span class="buy-eyebrow">${icon('plus')} خرید اشتراک</span>
                    <span class="buy-step-count">مرحله ${FA_NUMS[step - firstStep]} <span>از ${FA_NUMS[4 - firstStep]}</span></span>
                </header>
                <ol class="buy-steps" aria-label="مراحل خرید">
                    ${STEPS.slice(firstStep).map((item, index) => {
                        const i = index + firstStep;
                        const state = i < step ? 'is-done' : i === step ? 'is-active' : '';
                        const current = i === step ? 'aria-current="step"' : '';
                        const dot = i < step ? icon('check') : FA_NUMS[index];
                        return `<li class="${state}" ${current}><span class="buy-step-dot">${dot}</span><span>${escapeHtml(item.label)}</span></li>`;
                    }).join('')}
                </ol>
                ${step === 4 ? `<header class="purchase-review-intro">${title}</header>` : `<section class="buy-hero journey-panel">
                    <div class="buy-hero-copy">${title}<p>${detail.text}</p></div>
                </section>`}
                ${draft.panel && step < 4 ? `<div class="buy-selection" aria-label="انتخاب‌های شما"><span>${icon('pin')} ${escapeHtml(draft.panel.name)}</span>${draft.timeDay ? `<span>${icon('calendar')} ${escapeHtml(fmtDays(draft.timeDay))}</span>` : ''}</div>` : ''}
                <div id="buy-step-host" class="buy-content" data-step="${STEPS[step].key}"></div>
            </article>
        `;

        const host = view.querySelector('#buy-step-host');
        if (restoreFocus) view.querySelector('#buy-step-title').focus();

        if (step === 0) renderPanelStep(host);
        else if (step === 1) renderCategoryStep(host);
        else if (step === 2) renderTimeStep(host);
        else if (step === 3) renderProductStep(host);
        else if (step === 4) renderConfirmStep(host, confirmPhase ?? (draft.walletConfirmation?.pending ? 'recovery' : 'ready'));
    }

    function back() {
        if (step === 0 || writing || draft.walletConfirmation?.pending) return;


        let target = step - 1;


        while (target > 0) {
            if (target === 2 && draft.timeDay === '') {
                target--;
                continue;
            }
            if (target === 1 && draft.categoryId === '') {
                target--;
                continue;
            }
            break;
        }


        if (target <= 3) {
            delete draft.product;
            delete draft.customService;
        }
        if (target <= 2) delete draft.timeDay;
        if (target <= 1) delete draft.categoryId;
        if (target <= 0 && draft.panelAutoSelected) {
            clearBuyDraft();
            window.location.hash = '#/';
            return;
        }
        if (target <= 0) delete draft.panel;

        setBuyDraft(draft);
        step = computeStep(draft);
        render();
    }

    function persistAndNext() {
        setBuyDraft(draft);
        step = computeStep(draft);
        render();
    }


    function selectPanel(panel, automatic = false) {
        draft.panel = {
            id: String(panel.id), name: panel.name, is_custom: !!panel.is_custom,
            is_username: !!panel.is_username, is_username_required: !!panel.is_username_required,
            is_username_random: !!panel.is_username_random, is_note: !!panel.is_note,
        };
        draft.panelAutoSelected = automatic;
        persistAndNext();
    }

    async function renderPanelStep(host) {
        host.innerHTML = `
            <div class="buy-list-heading"><h2>موقعیت‌های موجود</h2></div>
            <div id="panel-list" class="list mt-md" aria-busy="true">${skeletonList(4)}</div>
        `;
        const $list = host.querySelector('#panel-list');
        try {
            const res = await call('countries');
            const list = catalogRows(res);
            if (!host.isConnected) return;
            if (!list.length) {
                $list.innerHTML = emptyState('پنلی موجود نیست', 'در حال حاضر هیچ موقعیتی برای خرید فعال نیست.');
                return;
            }
            if (list.length === 1) {
                selectPanel(list[0], true);
                return;
            }
            $list.innerHTML = list.map((p) => `
                <button class="plan" data-id="${escapeHtml(p.id)}" data-custom="${p.is_custom ? '1' : '0'}" data-username="${p.is_username ? '1' : '0'}" data-username-required="${p.is_username_required ? '1' : '0'}" data-username-random="${p.is_username_random ? '1' : '0'}" data-note="${p.is_note ? '1' : '0'}" data-name="${escapeHtml(p.name)}">
                    <span class="buy-location-icon" aria-hidden="true">${icon('globe')}</span>
                    <div class="plan-info">
                        <div class="plan-title">${escapeHtml(p.name)}</div>
                        <div class="plan-meta">
                            ${p.is_custom ? `<span>${icon('box')} حجم سفارشی</span>` : ''}
                            ${p.is_username ? `<span>${icon('user')} نام اشتراک دلخواه${p.is_username_required ? ' (ضروری)' : ''}</span>` : ''}
                            ${!p.is_custom && !p.is_username ? '<span class="buy-location-caption">مشاهدهٔ پلن‌ها و تعرفه‌ها</span>' : ''}
                        </div>
                    </div>
                    <div class="plan-price">
                        <span class="buy-card-arrow">${icon('arrowLeft')}</span>
                    </div>
                </button>
            `).join('');

            $list.querySelectorAll('.plan').forEach((btn) => {
                btn.addEventListener('click', () => {
                    hapticImpact('light');
                    const panel = list.find(item => String(item.id) === btn.dataset.id);
                    if (panel) selectPanel(panel);
                });
            });
        } catch (err) {
            showReadError($list, err, () => renderPanelStep(host));
        } finally {
            $list.setAttribute('aria-busy', 'false');
        }
    }

    async function renderCategoryStep(host) {
        host.innerHTML = `
            ${backRow('بازگشت')}
            <div class="buy-list-heading"><h2>دسته‌بندی پلن‌ها</h2></div>
            <div id="cat-list" class="list mt-md" aria-busy="true">${skeletonList(3)}</div>
        `;
        wireBackBtn(host);
        const $list = host.querySelector('#cat-list');

        try {
            const res = await call('categories', { params: { country_id: draft.panel.id } });
            const list = catalogRows(res);
            if (!host.isConnected) return;


            if (!list.length) {
                draft.categoryId = '';
                persistAndNext();
                return;
            }


            $list.innerHTML = `
                <button class="plan" data-id=""><div class="plan-info"><div class="plan-title">همه دسته‌ها</div><div class="plan-meta">بدون فیلتر</div></div><div class="plan-price"><span class="amt">${icon('select', 'class="ico ico-lg"')}</span></div></button>
                ${list.map((c) => `
                    <button class="plan" data-id="${escapeHtml(c.id)}">
                        <div class="plan-info"><div class="plan-title">${escapeHtml(c.name)}</div></div>
                        <div class="plan-price"><span class="amt">${icon('select', 'class="ico ico-lg"')}</span></div>
                    </button>
                `).join('')}
            `;
            $list.querySelectorAll('.plan').forEach((btn) => {
                btn.addEventListener('click', () => {
                    hapticImpact('light');
                    draft.categoryId = btn.dataset.id || '';
                    persistAndNext();
                });
            });
        } catch (err) {
            showReadError($list, err, () => renderCategoryStep(host));
        } finally {
            $list.setAttribute('aria-busy', 'false');
        }
    }

    async function renderTimeStep(host) {
        host.innerHTML = `
            ${backRow('بازگشت')}
            <div class="buy-list-heading"><h2>بازه‌های موجود</h2></div>
            <div id="time-list" class="list mt-md" aria-busy="true">${skeletonList(3)}</div>
        `;
        wireBackBtn(host);
        const $list = host.querySelector('#time-list');

        try {
            const res = await call('time_ranges', { params: { country_id: draft.panel.id } });
            const list = catalogRows(res);
            if (!host.isConnected) return;

            if (!list.length) {
                draft.timeDay = '';
                persistAndNext();
                return;
            }

            $list.innerHTML = `
                <button class="plan" data-day=""><div class="plan-info"><div class="plan-title">همه مدت‌ها</div><div class="plan-meta">بدون فیلتر</div></div><div class="plan-price"><span class="amt">${icon('select', 'class="ico ico-lg"')}</span></div></button>
                ${list.map((t) => `
                    <button class="plan" data-day="${escapeHtml(t.day)}">
                        <div class="plan-info"><div class="plan-title">${escapeHtml(t.name)}</div></div>
                        <div class="plan-price"><span class="amt">${icon('select', 'class="ico ico-lg"')}</span></div>
                    </button>
                `).join('')}
            `;
            $list.querySelectorAll('.plan').forEach((btn) => {
                btn.addEventListener('click', () => {
                    hapticImpact('light');
                    draft.timeDay = btn.dataset.day || '';
                    persistAndNext();
                });
            });
        } catch (err) {
            showReadError($list, err, () => renderTimeStep(host));
        } finally {
            $list.setAttribute('aria-busy', 'false');
        }
    }

    async function renderProductStep(host) {
        host.innerHTML = `
            ${backRow('بازگشت')}
            <div class="buy-list-heading"><h2>پلن‌های قابل انتخاب</h2></div>
            ${draft.panel.is_custom ? `
                <div class="buy-mode-switch journey-panel mt-md mb-md" role="group" aria-label="نوع پلن">
                    <button type="button" class="chip is-active" data-mode="catalog" aria-pressed="true" aria-controls="prod-host">${icon('fileText')} کاتالوگ</button>
                    <button type="button" class="chip" data-mode="custom" aria-pressed="false" aria-controls="prod-host">${icon('box')} حجم سفارشی</button>
                </div>
            ` : ''}
            <div id="prod-host"></div>
        `;
        wireBackBtn(host);

        const $prodHost = host.querySelector('#prod-host');

        let modeRequest = 0;
        const modeButtons = host.querySelectorAll('[data-mode]');
        if (draft.panel.is_custom) {
            modeButtons.forEach((btn) => {
                btn.addEventListener('click', () => {
                    if (btn.getAttribute('aria-pressed') === 'true') return;
                    modeButtons.forEach((button) => {
                        button.classList.toggle('is-active', button === btn);
                        button.setAttribute('aria-pressed', String(button === btn));
                    });
                    if (btn.dataset.mode === 'catalog') renderCatalog($prodHost);
                    else renderCustom($prodHost);
                });
            });
        }

        renderCatalog($prodHost);

        async function renderCatalog(target) {
            const request = ++modeRequest;
            target.setAttribute('aria-busy', 'true');
            target.innerHTML = `<p class="journey-status">در حال دریافت پلن‌ها…</p><div class="list mt-sm">${skeletonList(4)}</div>`;
            try {
                const params = { country_id: draft.panel.id };
                if (draft.categoryId) params.category_id = draft.categoryId;
                if (draft.timeDay)    params.time_range_day = draft.timeDay;
                const res = await call('services', { params });
                if (!target.isConnected || request !== modeRequest) return;
                const list = catalogRows(res);
                if (!list.length) {
                    target.innerHTML = emptyState('پلنی یافت نشد', 'با این تنظیمات هیچ پلنی موجود نیست.');
                    return;
                }
                target.innerHTML = `
                    <div class="catalog-discovery-slot"></div>
                    <div class="list mt-sm buy-catalog" id="buy-catalog-results">
                        ${list.map((p) => {
                            const name = catalogPlanName(p.name);
                            const users = allowedUsers(p);
                            return `
                          <div class="buy-catalog-entry">
                            <button class="plan" data-id="${escapeHtml(p.id)}" data-name="${escapeHtml(p.name)}" data-traffic="${escapeHtml(p.traffic_gb)}" data-time="${escapeHtml(p.time_days)}" data-price="${escapeHtml(p.price)}" data-iplimit="${escapeHtml(p.ip_limit || 0)}" data-ipguard="${p.ip_limit_guard_active ? '1' : '0'}" data-symlimit="${p.symbolic_limit_enabled ? '1' : '0'}" data-symlimitusers="${escapeHtml(p.symbolic_limit_users || 0)}" data-hwidlimit="${escapeHtml(p.hwid_limit || 0)}" data-hwidsupported="${p.hwid_limit_supported ? '1' : '0'}" data-fxquote="${escapeHtml(p.fx_quote || '')}">
                                <div class="plan-info">
                                    <div class="plan-title" dir="rtl">${escapeHtml(planTitle(p.traffic_gb, p.time_days))}</div>
                                    ${name ? `<div class="plan-name muted">${escapeHtml(name)}</div>` : ''}
                                    <div class="plan-meta">
                                        <span>${icon('box')} ${escapeHtml(fmtGb(p.traffic_gb))}</span>
                                        <span>${icon('calendar')} ${escapeHtml(fmtDays(p.time_days))}</span>
                                        ${users ? `<span>${icon('users')} ${escapeHtml(users)}</span>` : ''}
                                    </div>
                                </div>
                                <div class="plan-price">
                                    <span class="amt">${escapeHtml(catalogPrice(p.price))}</span>
                                </div>
                            </button>
                          </div>
                        `; }).join('')}
                    </div>
                `;
                const catalog = target.querySelector('.buy-catalog');
                const rows = Array.from(catalog.children, (element, index) => ({
                    element,
                    button: element.firstElementChild,
                    plan: list[index],
                }));
                rows.forEach(({ button: btn }) => {
                    btn.addEventListener('click', () => {
                        hapticImpact('medium');
                        draft.product = {
                            id: btn.dataset.id,
                            name: btn.dataset.name,
                            traffic_gb: Number(btn.dataset.traffic),
                            time_days: Number(btn.dataset.time),
                            price: Number(btn.dataset.price),
                            ip_limit: Number(btn.dataset.iplimit),
                            ip_limit_guard_active: btn.dataset.ipguard === '1',
                            symbolic_limit_enabled: btn.dataset.symlimit === '1',
                            symbolic_limit_users: Number(btn.dataset.symlimitusers),
                            hwid_limit: Number(btn.dataset.hwidlimit),
                            hwid_limit_supported: btn.dataset.hwidsupported === '1',
                            fx_quote: btn.dataset.fxquote || '',
                            custom: false,
                        };
                        delete draft.customService;
                        persistAndNext();
                    });
                });
                const comparison = import('../catalog-compare.js?v=2')
                    .catch(error => console.warn('[buy] catalog comparison unavailable', error));
                const discovery = import('../catalog-discovery.js?v=1')
                    .catch(error => console.warn('[buy] catalog discovery unavailable', error));
                Promise.all([comparison, discovery]).then(([compare, discover]) => {
                    if (!catalog.isConnected || request !== modeRequest) return;
                    const refreshComparison = compare?.mountCatalogCompare(catalog, rows, plan => ({
                        name: catalogPlanName(plan.name) || planTitle(plan.traffic_gb, plan.time_days),
                        price: catalogPrice(plan.price),
                        traffic: fmtGb(plan.traffic_gb),
                        duration: fmtDays(plan.time_days),
                        users: allowedUsers(plan),
                        devices: deviceLimit(plan),
                    }));
                    discover?.mountCatalogDiscovery(target.querySelector('.catalog-discovery-slot'), catalog, rows,
                        () => refreshComparison?.());
                }).catch(error => console.warn('[buy] catalog controls unavailable', error));
            } catch (err) {
                if (request === modeRequest) showReadError(target, err, () => renderCatalog(target));
            } finally {
                if (request === modeRequest) target.setAttribute('aria-busy', 'false');
            }
        }

        async function renderCustom(target) {
            const request = ++modeRequest;
            target.setAttribute('aria-busy', 'true');
            target.innerHTML = `<p class="journey-status">در حال دریافت گزینه‌های حجم سفارشی…</p><div class="card" style="padding:14px">${skeletonList(2)}</div>`;
            try {
                const res = await call('custom_price', {
                    params: { country_id: draft.panel.id, traffic_gb: '0', time_days: '0' },
                });
                if (!target.isConnected || request !== modeRequest) return;
                const obj = res?.obj || {};
                const tMin = Number(obj.traffic_min || 0);
                const tMax = Number(obj.traffic_max || tMin || 1);
                const dMin = Number(obj.time_min || 0);
                const dMax = Number(obj.time_max || dMin || 1);

                if (tMax <= 0 || dMax <= 0 || obj.price === false) {
                    target.innerHTML = emptyState('حجم سفارشی فعال نیست', 'این موقعیت امکان حجم سفارشی ندارد.');
                    return;
                }

                let trafficVal = tMin;
                const tariffs = Object.entries(obj.duration_tariffs || {});
                if (obj.duration_pricing && tariffs.length === 0) {
                    target.innerHTML = emptyState('تعرفه‌ای موجود نیست', 'برای مدت‌های مجاز تعرفه‌ای تعریف نشده است.');
                    return;
                }
                let timeVal = obj.duration_pricing ? Number(tariffs[0][0]) : dMin;

                target.innerHTML = `
                    <div class="card" style="padding:16px">
                        <div class="range-row">
                            <div class="range-label"><label for="t-range">حجم (گیگابایت)</label><span class="v" id="t-val">${fmtNumber(trafficVal)}</span></div>
                            <input id="t-range" class="range-input" type="range" min="${tMin}" max="${tMax}" step="1" value="${trafficVal}" />
                            <div class="muted" style="font-size:11px">حداقل ${fmtGb(tMin)}، حداکثر ${fmtGb(tMax)}</div>
                        </div>
                        <div class="range-row mt-md">
                            <div class="range-label">${obj.duration_pricing ? '<span>مدت زمان (روز)</span>' : '<label for="d-range">مدت زمان (روز)</label>'}<span class="v" id="d-val">${fmtNumber(timeVal)}</span></div>
                            ${obj.duration_pricing ? durationCardsHtml(obj.duration_tariffs, timeVal) : `<input id="d-range" class="range-input" type="range" min="${dMin}" max="${dMax}" step="1" value="${timeVal}" />`}
                            <div class="muted mono" style="font-size:11px">حداقل: ${fmtNumber(dMin)} روز · حداکثر: ${fmtNumber(dMax)} روز</div>
                        </div>
                        ${customPriceSummaryHtml()}
                        <button class="btn btn-primary btn-block mt-md" id="pick-custom" disabled><span>تایید و ادامه</span><span class="arrow">${icon('select', 'class="ico"')}</span></button>
                    </div>
                `;
                const $tRange = target.querySelector('#t-range');
                const $dRange = target.querySelector('#d-range');
                const $tVal = target.querySelector('#t-val');
                const $dVal = target.querySelector('#d-val');
                const $summary = target.querySelector('[data-price-summary]');
                const $pick = target.querySelector('#pick-custom');
                let currentQuote = null;
                let priceFetchSeq = 0;
                async function recalc() {
                    trafficVal = Number($tRange.value);
                    if ($dRange) timeVal = Number($dRange.value);
                    const volume = trafficVal;
                    const days = timeVal;
                    $tVal.textContent = fmtNumber(volume);
                    $dVal.textContent = fmtNumber(days);
                    const seq = ++priceFetchSeq;
                    currentQuote = null;
                    $pick.disabled = true;
                    const knownTariff = obj.duration_pricing ? Number(obj.duration_tariffs?.[days]) : NaN;
                    updateCustomPriceSummary($summary, { volume, days, tariff: Number.isFinite(knownTariff) ? knownTariff : null });
                    try {
                        const r = await call('custom_price', {
                            params: { country_id: draft.panel.id, traffic_gb: String(volume), time_days: String(days) },
                        });
                        if (seq !== priceFetchSeq || !$summary.isConnected) return;
                        const quote = r?.obj;
                        if (!quote || quote.price === false || quote.price === null || quote.price === undefined || !Number.isFinite(quote.price) || Number(quote.price) < 0
                            || quote.price_per_gb === null || quote.price_per_gb === undefined || !Number.isFinite(quote.price_per_gb) || quote.price_per_gb < 0) {
                            throw new Error('قیمت معتبر دریافت نشد؛ دوباره تلاش کنید.');
                        }
                        currentQuote = { ...quote, volume, days };
                        updateCustomPriceSummary($summary, { volume, days, tariff: Number(quote.price_per_gb), total: Number(quote.price), state: 'ready' });
                        $pick.disabled = false;
                    } catch (err) {
                        if (seq !== priceFetchSeq || !$summary.isConnected) return;
                        currentQuote = null;
                        updateCustomPriceSummary($summary, { volume, days, state: 'error', message: err.message || 'خطا در محاسبه قیمت' });
                    }
                }
                $tRange.addEventListener('input', recalc);
                if ($dRange) $dRange.addEventListener('input', recalc);
                bindDurationCards(target, (days) => { timeVal = days; recalc(); });
                recalc();

                $pick.addEventListener('click', () => {
                    if ($pick.disabled || !currentQuote || currentQuote.volume !== Number($tRange.value) || currentQuote.days !== timeVal) return;
                    hapticImpact('medium');
                    const quote = currentQuote;
                    draft.product = {
                        id: 'customvolume',
                        name: 'پلن دلخواه',
                        traffic_gb: quote.volume,
                        time_days: quote.days,
                        price: Number(quote.price),
                        fx_quote: quote.fx_quote || '',
                        price_per_gb: quote.price_per_gb,
                        duration_pricing: quote.duration_pricing,
                        ip_limit: Number(quote.ip_limit) || 0,
                        custom: true,
                    };
                    draft.customService = { traffic_gb: quote.volume, time_days: quote.days };
                    persistAndNext();
                });
            } catch (err) {
                if (request === modeRequest) showReadError(target, err, () => renderCustom(target));
            } finally {
                if (request === modeRequest) target.setAttribute('aria-busy', 'false');
            }
        }
    }

    function renderConfirmStep(host, initialPhase = 'ready', inputs = {}) {
        const p = draft.product || {};
        const restoreFocus = host.contains(document.activeElement);
        const showUsername = !!draft.panel?.is_username;
        const usernameRequired = !!draft.panel?.is_username_required;
        const usernameRandom = !!draft.panel?.is_username_random;
        const showNote = !!draft.panel?.is_note;

        host.innerHTML = `
            ${backRow('بازگشت')}
            ${purchaseReviewHtml({
                name: catalogPlanName(p.name) || planTitle(p.traffic_gb, p.time_days),
                location: draft.panel.name, traffic: fmtGb(p.traffic_gb), duration: fmtDays(p.time_days),
                users: allowedUsers(p), devices: deviceLimit(p), ...reviewQuote(p),
            })}

            ${showUsername ? `
                <div class="form-row mt-md">
                    <label for="custom-username">نام اشتراک دلخواه ${usernameRequired ? '<span style="color:#e74c3c">(ضروری)</span>' : '(اختیاری)'}</label>
                    <div style="display:flex;gap:8px;align-items:center">
                        <input id="custom-username" type="text" placeholder="مثلا alireza" maxlength="40" style="flex:1" ${usernameRequired ? 'required' : ''} />
                        ${usernameRandom ? '<button type="button" id="gen-random-username" class="btn btn-ghost" style="white-space:nowrap;padding:8px 14px;min-height:auto">🎲 رندوم</button>' : ''}
                    </div>
                    ${usernameRequired ? '<small class="muted" style="display:block;margin-top:4px;font-size:11px">⚠️ برای این پنل، انتخاب نام اشتراک اجباری است و اشتراک بدون نام ساخته نمی‌شود.</small>' : ''}
                </div>
            ` : ''}
            ${showNote ? `
                <div class="form-row">
                    <label for="custom-note">یادداشت (اختیاری)</label>
                    <input id="custom-note" type="text" placeholder="یادداشت کوتاه..." maxlength="120" />
                </div>
            ` : ''}

            <div class="form-row" id="buy-discount-row">
                <label for="buy-discount">کد تخفیف (اختیاری)</label>
                <input id="buy-discount" type="text" autocomplete="off" placeholder="در صورت داشتن کد تخفیف وارد کنید" maxlength="60" />
            </div>

            ${purchaseReviewActionHtml()}
            <div id="inline-pay-host" class="mt-md"></div>
        `;
        wireBackBtn(host);
        const review = mountPurchaseReview(host, initialPhase);
        if (restoreFocus) host.querySelector('#purchase-review-title').focus();
        const $payment = host.querySelector('#inline-pay-host');
        const $back = host.querySelector('#back-btn');
        const $btn = review.button;
        const isCurrent = () => $btn.isConnected && window.location.hash === route;
        const lock = flag => { writing = flag; $back.disabled = flag; };
        const pending = flag => {
            draft.walletConfirmation.pending = flag;
            setBuyDraft(draft);
        };
        const recovery = (kind = 'unknown', reference = '') => {
            if (!isCurrent()) return;
            review.setPhase(kind === 'balance' ? 'payment-needed' : 'recovery');
            lock(kind !== 'balance');
            renderJourneyOutcome($payment, { kind, reference });
        };
        if (initialPhase === 'recovery') {
            const paymentRegistered = draft.walletConfirmation.pending === 'payment';
            recovery(paymentRegistered || draft.walletConfirmation.pending === 'checkout' ? 'pending' : 'unknown');
            if (paymentRegistered) {
                const next = document.createElement('button');
                next.type = 'button';
                next.className = 'btn btn-ghost';
                next.textContent = 'انتخاب سفارش جدید';
                next.addEventListener('click', () => {
                    if (!isCurrent()) return;
                    clearBuyDraft();
                    buy(view);
                }, { once: true });
                $payment.querySelector('.journey-links').append(next);
            }
            return;
        }
        for (const [selector, value] of Object.entries(inputs)) {
            const field = host.querySelector(selector);
            if (field) field.value = value;
        }

        async function choosePayment(payload) {
            review.setPhase('wallet-choice');
            const session = getSession();
            const outcome = await resolveJourneyWalletChoice($payment, payload, call,
                () => isCurrent() && isCurrentSession(session), resolveWalletChoice);
            if (!isCurrent()) return;
            if (outcome.kind === 'unknown') {
                recovery('unknown', outcome.reference);
                return;
            }
            if (outcome.kind === 'canceled') {
                pending(false);
                $payment.replaceChildren();
                lock(false);
                review.setPhase('ready');
                $btn.focus();
                return;
            }
            pending('checkout');
            review.setPhase('payment');
            renderInlinePayment(host, outcome.payment, pending);
        }

        host.querySelector('#gen-random-username')?.addEventListener('click', () => {
            const $input = host.querySelector('#custom-username');
            if (!$input) return;
            const tgUser = getInitDataUnsafe()?.user || {};
            if (tgUser.username) {
                const suffix = String(Math.floor(Math.random() * 1000)).padStart(3, '0');
                $input.value = tgUser.username.toLowerCase().replace(/_/g, '-').slice(0, 28) + '-' + suffix;
            } else {
                const letters = Array.from({ length: 3 }, () => String.fromCharCode(97 + Math.floor(Math.random() * 26))).join('');
                $input.value = 'u' + (tgUser.id || '0') + '-' + letters;
            }
        });

        $btn.addEventListener('click', async () => {
            if (!isCurrent() || writing || $btn.getAttribute('aria-disabled') === 'true') return;
            const customUsername = host.querySelector('#custom-username')?.value?.trim() || '';
            const customNote = host.querySelector('#custom-note')?.value?.trim() || '';
            const discountCode = host.querySelector('#buy-discount')?.value?.trim() || '';

            if (usernameRequired && !customUsername) {
                toast('برای این پنل نام اشتراک دلخواه ضروری است؛ لطفاً نام اشتراک انتخاب کنید.', 'error');
                host.querySelector('#custom-username')?.focus();
                return;
            }
            if (usernameRequired && !/^[A-Za-z0-9_.-]{3,40}$/.test(customUsername)) {
                toast('نام اشتراک معتبر نیست. فقط حروف انگلیسی، عدد، _ . - مجاز است (۳ تا ۴۰ کاراکتر).', 'error');
                host.querySelector('#custom-username')?.focus();
                return;
            }

            if (p.custom) {
                review.setPhase('quoting');
                try {
                    const quoted = await call('custom_price', { params: {
                        country_id: draft.panel.id, traffic_gb: String(draft.customService.traffic_gb),
                        time_days: String(draft.customService.time_days), discount_code: discountCode,
                    } });
                    if (!isCurrent()) return;
                    if (!validJourneyAmount(quoted?.obj?.price)) throw new Error('مبلغ سفارش دریافت نشد.');
                    p.price = Number(quoted.obj.price);
                    p.fx_quote = quoted.obj.fx_quote || '';
                    p.price_per_gb = quoted.obj.price_per_gb;
                    p.duration_pricing = quoted.obj.duration_pricing;
                    p.ip_limit = Number(quoted.obj.ip_limit) || 0;
                    review.updateQuote(reviewQuote(p));
                } catch (err) {
                    if (!isCurrent()) return;
                    lock(false);
                    review.setPhase('quote-error');
                    toast(err.message || 'خطا در محاسبه قیمت', 'error');
                    return;
                }
            }

            if (!validJourneyAmount(p.price)) {
                review.setPhase('quote-error');
                return;
            }
            review.setPhase('confirming');
            const confirmationSession = getSession();
            const connectionLimit = p.custom && p.ip_limit > 0 ? `\nسقف IP هم‌زمان: ${planNumber.format(p.ip_limit)}` : '';
            const ok = await showConfirm(`آیا از خرید «${planTitle(p.traffic_gb, p.time_days)}» با مبلغ ${fmtPrice(p.price)} مطمئن هستید؟${p.duration_pricing ? `\nتعرفهٔ هر گیگ ${planNumber.format(p.price_per_gb)} تومان` : ''}${connectionLimit}`).catch(() => false);
            if (!isCurrent()) return;
            if (!isCurrentSession(confirmationSession)) { recovery(); return; }
            if (!ok) {
                lock(false);
                review.setPhase('ready');
                return;
            }
            lock(true);
            review.setPhase('submitting');

            try {
                const body = {
                    country_id: draft.panel.id,
                };
                if (p.custom) {
                    body.custom_service = draft.customService;
                } else {
                    body.service_id = p.id;
                }
                if (customUsername) body.custom_username = customUsername;
                if (customNote)     body.custom_note     = customNote;
                if (discountCode)   body.discount_code   = discountCode;
                if (p.fx_quote)     body.fx_quote        = p.fx_quote;

                const confirmationInputs = JSON.stringify([body.country_id, body.service_id, body.custom_service,
                    body.custom_username, body.custom_note, body.discount_code]);
                if (draft.walletConfirmation?.inputs !== confirmationInputs) {
                    const bytes = crypto.getRandomValues(new Uint8Array(16));
                    const id = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
                    draft.walletConfirmation = { inputs: confirmationInputs, id };
                    setBuyDraft(draft);
                }
                body.operation_id = draft.walletConfirmation.id;
                pending('unknown');

                const res = await call('purchase', { method: 'POST', body });
                if (!isCurrent()) return;
                if (res?.requires_payment === true) {
                    hapticImpact('medium');
                    await choosePayment(res);
                    return;
                }
                if (res?.status !== true || !paymentOrderId(res.service?.username) || !paymentOrderId(res.order_id || res.service.id)) {
                    recovery();
                    return;
                }


                hapticNotify('success');
                clearBuyDraft();

                try {
                    const mod = await loadSuccessModule();
                    if (!isCurrent()) return;
                    if (mod && typeof mod.renderServiceSuccess === 'function') {
                        mod.renderServiceSuccess(view, res, {
                            productName: p.name,
                            panelName: draft.panel?.name || '',
                        });
                    } else {
                        renderFallbackSuccess(view, res);
                    }
                } catch (loadErr) {
                    if (!isCurrent()) return;
                    console.warn('[buy] success module load failed, using fallback', loadErr);
                    renderFallbackSuccess(view, res);
                }
                const heading = view.querySelector('h1, h2');
                if (heading) { heading.tabIndex = -1; heading.focus(); }
            } catch (err) {
                if (!isCurrent()) return;
                hapticNotify('error');
                const msg = String(err.message || '');
                const data = err.data || {};

                if (data.obj?.code === 'checkout_closed') {
                    delete draft.walletConfirmation;
                    setBuyDraft(draft);
                }
                if (err.status === 409 && data.obj && data.obj.code === 'price_changed') {
                    pending(false);
                    lock(false);
                    if (!validJourneyAmount(data.obj.price)) {
                        review.setPhase('purchase-error');
                        toast('مبلغ جدید سفارش دریافت نشد.', 'error');
                        return;
                    }
                    p.price = Number(data.obj.price);
                    p.fx_quote = data.obj.fx_quote || '';
                    if (data.obj.price_per_gb != null) p.price_per_gb = data.obj.price_per_gb;
                    if (data.obj.duration_pricing != null) p.duration_pricing = data.obj.duration_pricing;
                    setBuyDraft(draft);
                    toast(`${msg} مبلغ جدید: ${fmtPrice(p.price)}`, 'warn', 7000);
                    renderConfirmStep(host, 'price-changed', {
                        '#custom-username': customUsername, '#custom-note': customNote, '#buy-discount': discountCode,
                    });
                    return;
                }


                if (data.requires_payment === true || data.obj?.requires_payment === true) {
                    hapticImpact('medium');
                    const payload = data.requires_payment ? data : data.obj;
                    await choosePayment(payload);
                    return;
                }

                if (writeOutcomeUnknown(err)) {
                    recovery('unknown', writeReference(err));
                    return;
                }

                if (draft.walletConfirmation) pending(false);
                lock(false);
                if (err.status === 402) {
                    recovery('balance');
                    return;
                }
                toast(err.message || 'خطا در ساخت اشتراک', 'error', 5000);
                review.setPhase('purchase-error');
            }
        });
    }


    async function renderInlinePayment(host, pay, markPending) {
        const $inline = host.querySelector('#inline-pay-host');
        if (!$inline) return;
        const focused = document.activeElement;
        const walletSubmitBlurred = focused === document.body && $inline.querySelector('[data-ck="confirm"]:disabled');
        const restoreFocus = focused === host.querySelector('#do-purchase') || $inline.contains(focused) || walletSubmitBlurred;

        const amountDue = Number(pay.amount_due || 0);
        const username = String(pay.username || '');

        $inline.innerHTML = `
            <div class="direct-checkout">
                ${inlinePaymentSummaryHtml(pay, { bannerHint: 'روش پرداخت را انتخاب کن؛ پس از تأیید پرداخت، اشتراک به‌صورت خودکار ساخته می‌شود.' })}
                <div class="payment-methods" id="inline-pay-list">
                    ${skeletonList(3)}
                </div>

                <div id="pay-form-host"></div>
                <div id="pay-result-host"></div>
                <div data-payment-recovery></div>
                <a class="btn btn-ghost" data-payment-followup href="#/account">وضعیت پرداخت‌ها</a>
            </div>
        `;
        if (restoreFocus) {
            const heading = $inline.querySelector('.direct-checkout-heading h3');
            heading.tabIndex = -1;
            heading.focus();
        }


        const $list = $inline.querySelector('#inline-pay-list');
        const $recovery = $inline.querySelector('[data-payment-recovery]');
        const paymentSession = getSession();
        const current = () => $list.isConnected && window.location.hash === route;
        let selecting = false;
        const setSelecting = (flag) => {
            selecting = flag;
            $list.querySelectorAll('button').forEach(button => { button.disabled = flag; });
        };
        let methods = [];
        $list.setAttribute('aria-busy', 'true');
        try {
            const r = await call('payment_methods');
            if (!Array.isArray(r?.obj?.methods)) throw new Error('روش‌های پرداخت دریافت نشد.');
            methods = r.obj.methods;
        } catch (err) {
            showReadError($list, err, () => renderInlinePayment(host, pay, markPending));
            return;
        } finally {
            if (current()) $list.setAttribute('aria-busy', 'false');
        }
        if (!current()) return;

        if (!methods.length) {
            $inline.querySelector('#inline-pay-list').innerHTML = `
                <div class="empty">
                    ${icon('info', 'class="ico ico-xxl ico-muted"')}
                    <div role="status"><h3>روش پرداختی فعال نیست</h3>
                    <p class="muted">اگر پرداختی را آغاز کرده‌اید، وضعیت همان پرداخت را از بخش پیگیری ببینید.</p></div>
                    <div class="journey-links">
                        <a href="#/account?payments=1" class="btn btn-ghost">پیگیری پرداخت‌ها</a>
                        <a href="#/tickets" class="btn btn-ghost">پشتیبانی</a>
                    </div>
                </div>`;
            return;
        }

        $list.innerHTML = methods.map(renderMethodCard).join('');
        $list.addEventListener('click', async (e) => {
            const card = e.target.closest('[data-method]');
            if (!card || selecting || !current()) return;
            if (!isCurrentSession(paymentSession)) {
                setSelecting(true);
                renderJourneyOutcome($recovery, { kind: 'unknown' });
                return;
            }
            $list.querySelectorAll('.pay-card').forEach((c) => c.classList.remove('is-selected'));
            card.classList.add('is-selected');
            hapticImpact('light');

            const method = methods.find((m) => m.id === card.dataset.method);
            if (!method) return;


            if (method.kind === 'url' && method.url) {
                const tg = window.Telegram && window.Telegram.WebApp;
                const u = String(method.url || '');
                const isTme = u.startsWith('https://t.me/') || u.startsWith('http://t.me/');
                if (tg && isTme && typeof tg.openTelegramLink === 'function') {
                    tg.openTelegramLink(u);
                } else if (tg && typeof tg.openLink === 'function') {
                    tg.openLink(u);
                } else {
                    window.open(u, '_blank', 'noopener');
                }
                return;
            }


            const cryptoOfflineIds = ['crypto_offline', 'digitaltron'];
            if (method.kind === 'crypto_offline' || cryptoOfflineIds.includes(method.id)) {
                setSelecting(true);
                try {
                    const mod = await import( './crypto-offline.js?v=7');
                    if (!current() || !isCurrentSession(paymentSession)) return;
                    if (mod && typeof mod.renderCryptoOffline === 'function') {
                        mod.renderCryptoOffline(view, {
                            amount: amountDue,
                            checkoutId: pay.checkout_id || '',
                            purchaseUsername: username,
                            onInvoiceStart: () => markPending('unknown'),
                            onInvoiceKnown: () => markPending('payment'),
                            onInvoiceRejected: () => markPending('checkout'),
                            onBack: () => {
                                render('payment');
                                const nextHost = view.querySelector('#buy-step-host');
                                if (nextHost) renderInlinePayment(nextHost, pay, markPending);
                            },
                        });
                        return;
                    }
                } catch (loadErr) {
                    console.warn('[buy] crypto-offline import failed', loadErr);
                }
                setSelecting(false);
                toast('فلوی ارز آفلاین در دسترس نیست', 'error', 4000);
                return;
            }


            setSelecting(true);
            markPending('unknown');
            try {
                const r = await call('payment_init', {
                    method: 'POST',
                    body: {
                        method: method.id,
                        amount: amountDue,
                        purchase_username: username,
                        checkout_id: pay.checkout_id || '',
                    },
                });
                if (!current() || !isCurrentSession(paymentSession)) return;
                const obj = r?.obj;
                if (!isPaymentInstructions(method.id, obj)) {
                    renderJourneyOutcome($recovery, { kind: 'unknown' });
                    return;
                }
                const paymentId = paymentOrderId(obj.order_id);
                if (paymentId) markPending('payment');
                if (isSpecializedPayment(obj)) {
                    await mountSpecializedPayment(view, obj, 'direct_buy', paymentContext($list));
                    return;
                }
                const receiptRequired = obj.kind === 'carttocart' && !isVerifyPayment(obj);
                $inline.querySelector('[data-payment-followup]').hidden = receiptRequired;
                const instructions = obj.kind === 'manual' && !obj.message
                    ? { ...obj, message: 'وضعیت درخواست خرید را با کد پیگیری بررسی کنید.' } : obj;
                if (mountVerifiedCard($inline, instructions, renderCardToCard, { flow: 'direct_buy', onSuccess: clearBuyDraft })) {
                    if (paymentId) renderJourneyOutcome($recovery, { kind: 'pending', paymentId, focus: false });
                    return;
                }
                handleInitResult($inline, method.id, instructions, {
                    rootView: view,
                    purchaseUsername: username,
                    successText: 'پس از تأیید پرداخت، اشتراک شما به‌صورت خودکار ساخته می‌شود.',
                    successCta:  { href: '#/services', label: 'مشاهدهٔ اشتراک‌ها' },
                    onSuccess:   () => {
                        if (!current() || !isCurrentSession(paymentSession)) return;
                        if (receiptRequired) {
                            renderJourneyOutcome($recovery, { kind: 'pending', paymentId, focus: false });
                        }
                    },
                });
                if ($list.isConnected) {
                    if (paymentId && !receiptRequired) renderJourneyOutcome($recovery, { kind: 'pending', paymentId, focus: false });
                    const target = $inline.querySelector('#pay-result-host :is(h2,h3)');
                    if (target) { target.tabIndex = -1; target.focus(); }
                }
            } catch (err) {
                if (!current() || !isCurrentSession(paymentSession)) return;
                if (showVerifyPending($inline, err, { onCancelled: () => {
                    if (!current() || !isCurrentSession(paymentSession)) return;
                    markPending('checkout');
                    setSelecting(false);
                } })) return;
                hapticNotify('error');
                const paymentId = paymentOrderId(err.data?.obj?.order_id);
                if (err.data?.obj?.code === 'gateway_payment_pending' && paymentId) {
                    markPending('payment');
                    renderJourneyOutcome($recovery, { kind: 'pending', paymentId });
                } else if (writeOutcomeUnknown(err)) {
                    renderJourneyOutcome($recovery, { kind: 'unknown', reference: writeReference(err) });
                } else {
                    markPending('checkout');
                    toast(err.message || 'خطا در آغاز پرداخت', 'error', 4000);
                    renderJourneyOutcome($recovery, { kind: 'failed' });
                    setSelecting(false);
                }
            }
        });
    }

    function backRow(label = 'بازگشت') {
        return `
            <button class="page-back" id="back-btn" type="button">
                ${icon('chevronRight')}
                ${escapeHtml(label)}
            </button>
        `;
    }
    function wireBackBtn(host) {
        const b = host.querySelector('#back-btn');
        if (b) b.addEventListener('click', back);
    }

    function showReadError(target, err, retry) {
        if (!target.isConnected) return;
        target.innerHTML = `
            <div class="empty journey-feedback">
                ${icon('alert')}
                <div role="alert"><h3>خطا در دریافت اطلاعات</h3>
                <p>${escapeHtml(err.message || '')}</p></div>
                <button type="button" class="btn btn-ghost">تلاش مجدد</button>
            </div>
        `;
        target.querySelector('button').addEventListener('click', () => {
            view.querySelector('#buy-step-title').focus();
            retry();
        });
    }

    render();

    return () => {

    };
}

function computeStep(d) {
    if (!d.panel) return 0;
    if (d.categoryId === undefined) return 1;
    if (d.timeDay === undefined) return 2;
    if (!d.product) return 3;
    return 4;
}
