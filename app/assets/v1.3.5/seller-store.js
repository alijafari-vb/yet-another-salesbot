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
const identityEnabled = shell.hasAttribute('data-identity-enabled');
let linkRequest = null;
const statusLabels = {
    awaiting_payment: 'در انتظار پرداخت',
    ready_for_delivery: 'پرداخت ثبت شد، در انتظار تحویل',
    delivering: 'در حال تحویل',
    delivered: 'آمادهٔ استفاده',
    expired: 'منقضی شده',
    review_required: 'تمدید در حال بررسی است',
};
let offers = null;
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
    if (!navigator.onLine) throw new Error('Storefront is offline');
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

async function identityRequest(action, input = {}) {
    if (!navigator.onLine) throw new Error('Storefront is offline');
    const url = new URL('../api/storefront-identity.php', location.href);
    url.searchParams.set('channel', channel);
    const response = await fetch(url, {
        method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action, ...input, ...(!web ? { initData: telegram.initData } : {}) }),
    });
    if (!response.ok) throw Object.assign(new Error('Account link request unsuccessful'), { status: response.status });
    return (await response.json()).obj;
}

async function campaignPreferences(choice) {
    const preference = await request({ preference: 'campaign' }, choice);
    select('campaigns');
    const label = preference.subscribed ? 'لغو دریافت پیام‌ها' : 'عضویت در پیام‌ها';
    const status = preference.subscribed ? 'دریافت پیام‌های تبلیغاتی فعال است.' : 'دریافت پیام‌های تبلیغاتی غیرفعال است.';
    content.innerHTML = `<article class="card seller-order"><div class="card-body"><h2>پیام‌های فروشگاه</h2>
        <p>${status}</p><button type="button" class="btn btn-secondary" data-campaign-choice="${!preference.subscribed}"
        data-campaign-revision="${Number(preference.revision)}">${label}</button></div></article>`;
    if (choice) signal('تنظیم دریافت پیام‌ها ذخیره شد.');
}

function identityCard(body) {
    content.innerHTML = `<article class="card seller-order seller-identity"><div class="card-body">
        <h2>پیوند حساب وب و تلگرام</h2>${body}</div></article>`;
}

function identityButton(action, label, style = 'secondary') {
    return `<button type="button" class="btn btn-${style}" data-link-action="${action}">${label}</button>`;
}

function showLinkRequest() {
    identityCard(`<p>کد زیر را در تلگرام با همین کد مقایسه کنید. بعد از تأیید، به این صفحه برگردید.</p>
        <bdi dir="ltr" class="seller-match">${escapeHtml(linkRequest.matchCode)}</bdi>
        <a class="btn btn-primary" href="${escapeHtml(linkRequest.telegramUrl)}" rel="noopener noreferrer" target="_blank">باز کردن تلگرام</a>
        <div class="seller-link-actions">${identityButton('redeem', 'تکمیل پیوند')}${identityButton('cancel', 'لغو درخواست')}</div>`);
}

async function identity() {
    select('identity');
    if (web) {
        const status = await identityRequest('status');
        if (status.state === 'linked') {
            linkRequest = null;
            identityCard(`<p>حساب تلگرام <bdi>${escapeHtml(status.telegramId)}</bdi> به همین فروشگاه پیوند خورده است.</p>
                ${identityButton('disconnect', 'قطع پیوند')}`);
        } else if (linkRequest !== null) {
            showLinkRequest();
        } else {
            identityCard(`<form data-identity-form>
                <label for="seller-telegram-id">شناسهٔ حساب تلگرام</label>
                <input class="seller-link" id="seller-telegram-id" name="telegramId" dir="ltr" inputmode="numeric"
                    autocomplete="off" maxlength="16" required aria-describedby="seller-telegram-help">
                <p class="muted" id="seller-telegram-help">شناسه را از بخش «پیوند حساب» در مینی‌اپ همین فروشگاه بردارید.</p>
                <button class="btn btn-primary" type="submit">ساخت درخواست پیوند</button>
            </form>`);
        }
        return;
    }
    const start = new URLSearchParams(telegram.initData).get('start_param');
    if (start?.startsWith('seller_')) {
        const review = await identityRequest('review');
        if (review.state === 'approved') {
            identityCard('<p>تأیید شد. به مرورگر برگردید و پیوند را کامل کنید.</p>');
        } else {
            identityCard(`<p>اگر این کد با کد صفحهٔ وب یکسان است، اتصال را تأیید کنید.</p>
                <bdi dir="ltr" class="seller-match">${escapeHtml(review.matchCode)}</bdi>
                ${identityButton('confirm', 'تأیید پیوند', 'primary')}`);
        }
        return;
    }
    const account = await identityRequest('telegram-status');
    identityCard(`<p>شناسهٔ حساب تلگرام شما</p><bdi dir="ltr" class="seller-match">${escapeHtml(account.telegramId)}</bdi>
        ${account.state === 'linked' ? identityButton('telegram-disconnect', 'قطع پیوند') : '<p class="muted">این شناسه را در بخش «پیوند حساب» فروشگاه وب وارد کنید.</p>'}`);
}

shell.addEventListener('submit', async event => {
    if (!event.target.matches('[data-identity-form]')) return;
    event.preventDefault();
    if (busy) return;
    const id = new FormData(event.target).get('telegramId').trim().replace(/[۰-۹٠-٩]/g,
        digit => String(digit.charCodeAt(0) & 15));
    signal();
    lock(true);
    try {
        linkRequest = await identityRequest('begin', { telegramId: id });
        showLinkRequest();
        focusHeading();
    } catch (error) {
        signal(error.status === 400 ? 'شناسهٔ عددی حساب را از مینی‌اپ وارد کنید.' : 'ساخت درخواست ممکن نشد. دوباره تلاش کنید.');
    } finally {
        lock(false);
    }
});

function select(section) {
    selected = section;
    for (const tab of nav.querySelectorAll('button')) tab.setAttribute('aria-pressed', String(tab.dataset.section === selected));
}

async function shop() {
    offers ??= await request({ view: 'offers' });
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

function paymentDetails(invoice) {
    if (!invoice.paymentInstructions) return '';
    const instructions = `<p class="seller-payment">${escapeHtml(invoice.paymentInstructions)}</p>`;
    if (!web) return instructions;
    return `<details class="seller-transfer">
        <summary class="btn btn-primary">واریز بانکی</summary>
        ${instructions}
        <p>مبلغ به تومان <strong>${fmtPrice(invoice.finalPrice)}</strong></p>
        <p>معادل ریالی <bdi>${(BigInt(invoice.finalPrice) * 10n).toLocaleString('en-US')}</bdi> ریال</p>
        <p class="muted">پس از واریز، وضعیت همین سفارش را بررسی کنید. اگر پول از حسابتان کم شده، دوباره واریز نکنید.</p>
    </details>`;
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
            ${paymentDetails(invoice)}
            <p class="muted">شمارهٔ سفارش <bdi class="seller-order-id">${escapeHtml(invoice.invoiceId)}</bdi></p>
            ${link ? `<label>لینک اشتراک <input dir="ltr" class="seller-link" readonly value="${escapeHtml(link)}"></label>
                <button type="button" class="btn btn-primary" data-copy-link>کپی لینک اشتراک</button>` : ''}
            ${renewal ? `<button type="button" class="btn btn-secondary"
                data-renew="${escapeHtml(invoice.invoiceId)}" data-renew-days="${Number(renewal.durationDays)}" data-renew-offer="${escapeHtml(renewal.offer)}" data-renew-price="${renewal.finalPrice}">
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

function loginForm(verify = false) {
    content.innerHTML = `<article class="card seller-order"><form class="card-body" data-login="${verify ? 'verify' : 'send'}">
        <h2>${verify ? 'بررسی ایمیل' : 'ورود یا ایجاد حساب'}</h2>
        ${verify ? `<p>کد شش‌رقمی فرستاده‌شده به ایمیلتان را تا پنج دقیقه وارد کنید.</p>
            <label>کد تأیید<input class="seller-link" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required></label>
            <button type="submit" class="btn btn-primary">تأیید و ورود</button>
            <button type="button" class="btn btn-secondary" data-retry>تغییر ایمیل یا دریافت دوباره</button>`
            : `<p>برای خرید و پیگیری سفارش‌ها، کد ورود را با ایمیل دریافت کنید.</p>
            <label>ایمیل<input class="seller-link" type="email" name="email" autocomplete="email" maxlength="254" required></label>
            <button type="submit" class="btn btn-primary">دریافت کد</button>`}
    </form></article>`;
    if (verify) content.querySelector('input').focus();
}

shell.addEventListener('submit', async event => {
    if (!event.target.matches('[data-login]')) return;
    event.preventDefault();
    if (busy) return;
    const session = event.target.dataset.login;
    const values = Object.fromEntries(new FormData(event.target));
    if (values.code) values.code = values.code.replace(/[۰-۹٠-٩]/g, digit => String(digit.charCodeAt(0) & 15));
    lock(true);
    signal();
    try {
        await request({ session }, values);
        if (session === 'send') loginForm(true);
        else await boot();
    } catch (error) {
        signal(error.status === 401 ? 'کد معتبر نیست یا مهلت آن تمام شده است.'
            : error.status === 429 ? 'کمی صبر کنید و دوباره تلاش کنید.'
                : 'ورود ممکن نشد. ایمیل و اتصال خود را بررسی کنید.');
    } finally {
        lock(false);
    }
});

let pendingReview = null;
function review(plan, renewalOf = null) {
    pendingReview = { plan, renewalOf };
    content.innerHTML = `<article class="card seller-order"><div class="card-body">
        <h2>${renewalOf ? 'مرور تمدید' : 'مرور سفارش'}</h2>
        <strong>${escapeHtml(plan.label)}</strong>
        ${renewalOf ? `<bdi class="seller-order-id">${escapeHtml(renewalOf)}</bdi>` : ''}
        <p>مبلغ قابل پرداخت ${fmtPrice(plan.finalPrice)}</p>
        <p class="muted">با تأیید شما فاکتور صادر می‌شود.</p>
        <button type="button" class="btn btn-primary" data-confirm-offer>تأیید و صدور فاکتور</button>
        ${renewalOf ? `<button type="button" class="btn btn-secondary" data-invoice="${escapeHtml(renewalOf)}">بازگشت به سفارش</button>`
            : '<button type="button" class="btn btn-secondary" data-section="shop">بازگشت به پلن‌ها</button>'}
    </div></article>`;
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
                    await shop();
                    lock(true);
                } catch (_) { }
            }
        }
        throw error;
    }
}

shell.addEventListener('click', async event => {
    const button = event.target.closest('button');
    if (!button || busy || button.type === 'submit') return;
    const { section, offer, invoice, after, retry, copyLink, session, renew, renewOffer, renewPrice, linkAction,
        campaignChoice, campaignRevision } = button.dataset;
    if (retry !== undefined) return boot();
    signal();
    lock(true);
    let focus = false;
    try {
        if (linkAction) {
            const result = await identityRequest(linkAction, {
                ...(linkAction === 'redeem' ? { challenge: linkRequest?.challenge } : {}),
                ...(['confirm', 'telegram-disconnect'].includes(linkAction) ? { approved: true } : {}),
            });
            if (linkAction === 'confirm' && result.state === 'approved') {
                identityCard('<p>تأیید شد. به مرورگر برگردید و پیوند را کامل کنید.</p>');
            } else {
                linkRequest = null;
                await identity();
            }
        } else if (session) {
            linkRequest = null;
            await request({ session }, {});
            await boot();
        } else if (section === 'shop') await shop();
        else if (section === 'orders' || after) await orders(after);
        else if (section === 'identity') await identity();
        else if (section === 'campaigns') await campaignPreferences();
        else if (campaignChoice !== undefined) await campaignPreferences({ subscribed: campaignChoice === 'true', revision: Number(campaignRevision) });
        else if (offer !== undefined && web) review(offers[Number(offer)]);
        else if (button.dataset.confirmOffer !== undefined) await checkout(pendingReview.plan, pendingReview.renewalOf);
        else if (offer !== undefined) await checkout(offers[Number(offer)]);
        else if (renew && web) review({ offer: renewOffer, finalPrice: Number(renewPrice), label: `تمدید ${Number(button.dataset.renewDays).toLocaleString('fa-IR')} روزه` }, renew);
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
        if (campaignChoice !== undefined || section === 'campaigns') {
            signal('تنظیم پیام‌ها ذخیره نشد. دوباره بخش پیام‌های فروشگاه را باز کنید.');
        } else if (linkAction || section === 'identity') {
            signal(linkAction === 'redeem'
                ? 'پیوند کامل نشد. تأیید تلگرام را بررسی کنید یا یک درخواست تازه بسازید.'
                : 'پیوند حساب در دسترس نیست یا مهلت درخواست تمام شده است.');
        } else if (web && error.status === 401 && !session) {
            await boot();
        } else if (error.status === 409 && (renew || (button.hasAttribute('data-confirm-offer') && pendingReview?.renewalOf))) {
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
    pendingReview = null;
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
        const section = new URLSearchParams(location.search).get('section');
        const campaignLink = !web && section === 'campaigns';
        const identityLink = identityEnabled && !web && new URLSearchParams(telegram.initData).get('start_param')?.startsWith('seller_');
        const ordersLink = section === 'orders' && !identityLink;
        const [brand, catalog] = await Promise.all([
            request({ view: 'brand' }),
            campaignLink || identityLink || ordersLink ? null : request({ view: 'offers' }),
        ]);
        offers = catalog;
        brandHeader.querySelector('.brand-mark').textContent = brand.mark;
        brandHeader.querySelector('.brand-title').textContent = brand.name;
        applySellerAccent(brand.accent);
        document.title = brand.name;
        brandHeader.hidden = false;
        nav.hidden = false;
        if (campaignLink) {
            try {
                await campaignPreferences();
            } catch (_) {
                select('campaigns');
                content.innerHTML = '<h2>پیام‌های فروشگاه</h2><p>تنظیم پیام‌ها در دسترس نیست.</p>';
            }
        } else if (identityLink) {
            try {
                await identity();
            } catch (_) {
                identityCard('<p>درخواست پیوند معتبر نیست یا مهلت آن پایان یافته است.</p>');
            }
        } else if (ordersLink) {
            try {
                await orders();
            } catch (error) {
                if ([401, 403, 404].includes(error.status)) throw error;
                select('orders');
                content.innerHTML = '<h2>سفارش‌های من</h2><p>دریافت سفارش‌ها ناموفق بود.</p>'
                    + '<button type="button" class="btn btn-secondary" data-section="orders">دریافت دوبارهٔ سفارش‌ها</button>';
            }
        } else {
            await shop();
        }
    } catch (error) {
        if (web && error.status === 401) {
            const method = await request({ session: 'method' }, {}).catch(() => null);
            if (!method) {
                content.innerHTML = '<h2>دریافت روش ورود ممکن نشد</h2>'
                    + '<button type="button" class="btn btn-secondary" data-retry>تلاش دوباره</button>';
                return;
            }
            if (method.email) return loginForm();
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
        performance.mark('yasb-storefront-ready');
    }
}

telegram?.onEvent('themeChanged', renderTheme);
function hidePrivateView() {
    linkRequest = null;
    offers = null;
    brandHeader.hidden = true;
    nav.hidden = true;
    signal();
}
window.addEventListener('offline', () => {
    hidePrivateView();
    content.innerHTML = '<h2>ارتباط با فروشگاه قطع است</h2><p class="muted">پس از وصل شدن اینترنت دوباره تلاش کنید.</p>';
});
window.addEventListener('pagehide', event => {
    if (event.persisted) {
        hidePrivateView();
        content.replaceChildren();
    }
});
window.addEventListener('online', boot);
window.addEventListener('pageshow', event => { if (event.persisted) boot(); });
window.addEventListener('hashchange', () => {
    const launch = new URLSearchParams(location.hash.slice(1)).get('tgWebAppData');
    if (launch !== null && launch !== telegram?.initData) location.reload();
});
boot();
if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('./storefront-worker.php', { updateViaCache: 'none' }).catch(() => {});
}
