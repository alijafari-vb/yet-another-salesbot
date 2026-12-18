import { applyColor, applyMode } from './theme.js?v=0.0.52';
import { escapeHtml, fmtPrice } from './utils.js?v=0.0.52';

const shell = document.querySelector('.seller-store');
const channel = shell.dataset.channel;
const content = document.querySelector('#seller-content');
const feedback = document.querySelector('#seller-feedback');
const brandHeader = document.querySelector('#seller-brand');
const nav = document.querySelector('.seller-nav');
const telegram = window.Telegram?.WebApp;
const web = shell.dataset.client === 'web';
const statusLabels = {
    awaiting_payment: 'در انتظار پرداخت',
    ready_for_delivery: 'پرداخت ثبت شد، در انتظار تحویل',
    delivering: 'در حال تحویل',
    delivered: 'آمادهٔ استفاده',
    expired: 'منقضی شده',
    review_required: 'تمدید در حال بررسی است',
};
let offers = [];
let selected = 'shop';
let busy = false;

function renderTheme() {
    applyMode(web ? (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light') : telegram.colorScheme);
}

function applySellerAccent(accent) {
    applyColor(accent);
    const linear = accent.slice(1).match(/../g).map(pair => {
        const channelValue = Number.parseInt(pair, 16) / 255;
        return channelValue <= 0.04045 ? channelValue / 12.92 : ((channelValue + 0.055) / 1.055) ** 2.4;
    });
    const luminance = linear[0] * 0.2126 + linear[1] * 0.7152 + linear[2] * 0.0722;
    shell.style.setProperty('--on-accent', luminance > 0.179 ? '#000000' : '#ffffff');
}

function signal(message = '') {
    feedback.textContent = message;
    feedback.hidden = !message;
}

function lock(value) {
    busy = value;
    content.setAttribute('aria-busy', String(value));
    for (const button of shell.querySelectorAll('button')) button.disabled = value;
}

function focusHeading() {
    const title = content.querySelector('h2');
    if (title) {
        title.tabIndex = -1;
        title.focus({ preventScroll: true });
    }
}

async function request(fields = {}, body) {
    const url = new URL(web ? '../api/storefront.php' : '../api/checkout-draft.php', location.href);
    url.search = new URLSearchParams({ channel, ...fields });
    const headers = { 'X-YASB-Checkout-Version': '1' };
    if (body) headers['Content-Type'] = 'application/json';
    if (!web) headers['X-Telegram-Init-Data'] = telegram.initData;
    const response = await fetch(url, {
        method: body ? 'POST' : 'GET', cache: 'no-store', credentials: 'same-origin', headers,
        body: body && JSON.stringify(body),
    });
    if (!response.ok) throw Object.assign(new Error('Checkout request unsuccessful'), { status: response.status });
    return (await response.json()).obj;
}

function select(section) {
    selected = section;
    for (const tab of nav.querySelectorAll('button')) tab.setAttribute('aria-pressed', String(tab.dataset.section === selected));
}

function shop() {
    select('shop');
    content.innerHTML = `<h2>انتخاب اشتراک</h2>${offers.length ? `<div class="seller-list">${offers.map((offer, index) => `
        <button type="button" class="plan" data-offer="${index}">
            <span class="plan-info"><span class="plan-title">${escapeHtml(offer.label)}</span></span>
            <span class="plan-price"><span class="amt">${fmtPrice(offer.finalPrice)}</span></span>
        </button>`).join('')}</div>` : '<p class="muted">در حال حاضر اشتراکی برای خرید موجود نیست.</p>'}`;
}

function refundLabel(refund) {
    return refund.status === 'full' ? 'بازپرداخت کامل' : 'بازپرداخت جزئی';
}

function invoiceDetails(invoice, created = false) {
    const url = invoice.subscriptionUrl;
    const link = typeof url === 'string' && /^https?:\/\//i.test(url) ? url : null;
    const renewal = invoice.renewalOffer;
    const status = invoice.renewalOf && invoice.status === 'delivered' ? 'تمدید انجام شد' : statusLabels[invoice.status];
    content.innerHTML = `<article class="card seller-order" data-invoice-id="${escapeHtml(invoice.invoiceId)}">
        <div class="card-body">
            <h2>${created ? 'سفارش ثبت شد' : 'جزئیات سفارش'}</h2>
            <p>${invoice.refund ? 'اشتراک تحویل شده است' : (status ?? 'نیازمند بررسی')}</p>
            ${invoice.refund ? `<dl class="seller-refund">
                <dt>مبلغ سفارش</dt><dd>${fmtPrice(invoice.finalPrice)}</dd>
                <dt>${refundLabel(invoice.refund)}</dt><dd>${fmtPrice(invoice.refund.amountToman)}</dd>
            </dl>` : `<p><strong>${fmtPrice(invoice.finalPrice)}</strong></p>`}
            ${invoice.paymentInstructions ? `<p class="seller-payment">${escapeHtml(invoice.paymentInstructions)}</p>` : ''}
            <p class="muted">شمارهٔ سفارش <bdi class="seller-order-id">${escapeHtml(invoice.invoiceId)}</bdi></p>
            ${link ? `<label>لینک اشتراک <input dir="ltr" class="seller-link" readonly value="${escapeHtml(link)}"></label>
                <button type="button" class="btn btn-primary" data-copy-link>کپی لینک اشتراک</button>` : ''}
            ${renewal ? `<button type="button" class="btn btn-secondary"
                data-renew="${escapeHtml(invoice.invoiceId)}" data-renew-offer="${escapeHtml(renewal.offer)}" data-renew-price="${renewal.finalPrice}">
                تمدید ${Number(renewal.durationDays).toLocaleString('fa-IR')} روزه · ${fmtPrice(renewal.finalPrice)}</button>` : ''}
            <button type="button" class="btn btn-secondary" data-invoice="${escapeHtml(invoice.invoiceId)}">بررسی وضعیت سفارش</button>
        </div></article>`;
}

async function orders(after) {
    const result = await request({ export: 'invoices', ...(after ? { after } : {}) });
    select('orders');
    content.innerHTML = `<h2>سفارش‌های من</h2>${result.invoices.length ? `<div class="seller-list">${result.invoices.map(invoice => `
        <button type="button" class="plan" data-invoice="${escapeHtml(invoice.invoiceId)}">
            <span class="plan-info"><span class="plan-title">${invoice.refund ? refundLabel(invoice.refund) : (invoice.renewalOf && invoice.status === 'delivered'
                    ? 'تمدید انجام شد' : (statusLabels[invoice.status] ?? 'نیازمند بررسی'))}</span>
                <bdi class="seller-order-id muted">${escapeHtml(invoice.invoiceId)}</bdi></span>
            <span class="plan-price"><span class="amt">${fmtPrice(invoice.finalPrice)}</span></span>
        </button>`).join('')}</div>` : '<p class="muted">هنوز سفارشی ثبت نکرده‌اید.</p>'}
        ${result.next ? `<button type="button" class="btn btn-secondary mt-md" data-after="${escapeHtml(result.next)}">سفارش‌های قدیمی‌تر</button>` : ''}`;
}

const pendingReferences = new Map();
function remember(offer, renewalOf) {
    const user = telegram?.initDataUnsafe?.user?.id ?? 'web';
    const purchaseKey = `checkout.request.${channel}.${user}.${offer}`;
    const key = renewalOf ? `${purchaseKey}.${renewalOf}` : purchaseKey;
    let cached = pendingReferences.get(key);
    try { cached = sessionStorage.getItem(key) || cached; } catch (_) { }
    const reference = cached || crypto.randomUUID();
    pendingReferences.set(key, reference);
    try { sessionStorage.setItem(key, reference); } catch (_) { }
    return [key, reference];
}

function forget(key) {
    pendingReferences.delete(key);
    try { sessionStorage.removeItem(key); } catch (_) { }
}

async function checkout({ offer, finalPrice }, renewalOf) {
    const [key, requestReference] = remember(offer, renewalOf);
    try {
        const draft = await request({}, { requestReference, offer, ...(renewalOf ? { renewalOf } : {}) });
        if (draft.finalPrice !== finalPrice) throw Object.assign(new Error('Checkout price changed'), { status: 409 });
        const invoice = await request({}, { draftId: draft.draftId });
        forget(key);
        invoiceDetails(invoice, true);
    } catch (error) {
        if ([404, 409].includes(error.status)) {
            forget(key);
            if (error.status === 409 && !renewalOf) {
                try {
                    offers = await request({ view: 'offers' });
                    shop();
                    lock(true);
                } catch (_) { }
            }
        }
        throw error;
    }
}

shell.addEventListener('click', async event => {
    const button = event.target.closest('button');
    if (!button || busy) return;
    const { section, offer, invoice, after, retry, copyLink, session, renew, renewOffer, renewPrice } = button.dataset;
    if (retry !== undefined) return boot();
    signal();
    lock(true);
    let focus = false;
    try {
        if (session) {
            await request({ session }, {});
            await boot();
        } else if (section === 'shop') shop();
        else if (section === 'orders' || after) await orders(after);
        else if (offer !== undefined) await checkout(offers[Number(offer)]);
        else if (renew) await checkout({ offer: renewOffer, finalPrice: Number(renewPrice) }, renew);
        else if (invoice) invoiceDetails(await request({ invoiceId: invoice }));
        else if (copyLink !== undefined) {
            const input = content.querySelector('.seller-link');
            input.select();
            try {
                await navigator.clipboard.writeText(input.value);
                signal('لینک اشتراک کپی شد.');
            } catch (_) {
                input.focus();
                signal('لینک انتخاب شد. آن را کپی کنید.');
            }
        }
        focus = copyLink === undefined;
    } catch (error) {
        if (web && error.status === 401 && !session) {
            await boot();
        } else if (error.status === 409 && renew) {
            signal('یک تمدید باز دارید. وضعیت آن را در سفارش‌های من بررسی کنید.');
        } else {
            signal(error.status === 401 ? (web ? 'ورود تأیید نشد. دوباره وارد فروشگاه شوید.'
                : 'نشست به پایان رسیده است. فروشگاه را دوباره از ربات باز کنید.')
                : error.status === 409 ? 'شرایط اشتراک تغییر کرده است. قیمت را بررسی کنید و دوباره تلاش کنید.'
                    : 'ارتباط با فروشگاه برقرار نشد. دوباره تلاش کنید.');
        }
    } finally {
        lock(false);
        if (focus) focusHeading();
        else if (button.isConnected) button.focus();
    }
});

async function boot() {
    brandHeader.hidden = true;
    nav.hidden = true;
    content.innerHTML = '<p role="status" class="muted">در حال دریافت اطلاعات فروشگاه…</p>';
    signal();
    lock(true);
    try {
        if (!web) {
            if (!telegram?.initData) throw Object.assign(new Error('Telegram session required'), { status: 401 });
            telegram.ready();
            telegram.expand();
        }
        renderTheme();
        const [brand, catalog] = await Promise.all([request({ view: 'brand' }), request({ view: 'offers' })]);
        offers = catalog;
        brandHeader.querySelector('.brand-mark').textContent = brand.mark;
        brandHeader.querySelector('.brand-title').textContent = brand.name;
        applySellerAccent(brand.accent);
        document.title = brand.name;
        brandHeader.hidden = false;
        nav.hidden = false;
        shop();
    } catch (error) {
        if (web && error.status === 401) {
            content.innerHTML = `<article class="card seller-order"><div class="card-body">
                <h2>فروشگاه اشتراک</h2>
                <p class="muted">برای خرید یا دیدن سفارش‌ها وارد حساب خود شوید.</p>
                <button type="button" class="btn btn-primary" data-session="start">ورود به فروشگاه</button>
            </div></article>`;
            return;
        }
        const reopen = [401, 403, 404].includes(error.status);
        content.innerHTML = `<h2>فروشگاه در دسترس نیست</h2>
            <p class="muted">${reopen && !web ? 'فروشگاه را از ربات همان فروشنده باز کنید.' : 'دریافت اطلاعات ناموفق بود. دوباره تلاش کنید.'}</p>
            ${reopen ? '' : '<button type="button" class="btn btn-secondary mt-md" data-retry>تلاش دوباره</button>'}`;
    } finally {
        lock(false);
    }
}

telegram?.onEvent('themeChanged', renderTheme);
window.addEventListener('pageshow', event => { if (event.persisted) boot(); });
window.addEventListener('hashchange', () => {
    const launch = new URLSearchParams(location.hash.slice(1)).get('tgWebAppData');
    if (launch !== null && launch !== telegram?.initData) location.reload();
});
boot();
