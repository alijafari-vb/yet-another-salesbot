import { serviceCard } from './service-card.js?v=1';
import { supportView } from './storefront-support.js?v=1';
import { icon } from './icons.js?v=0.0.52';
import { homeShortcuts } from './home-shortcuts.js?v=1';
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
let sessionView = null;
const changes = web && 'BroadcastChannel' in window ? new BroadcastChannel('yasb-session-' + channel) : null;
function resetSession(notify) {
    linkRequest = pendingReview = offers = sessionView = null;
    pendingReferences.clear();
    try {
        for (const key of Object.keys(sessionStorage)) {
            if (key.startsWith('checkout.request.' + channel + '.web.')) sessionStorage.removeItem(key);
        }
    } catch (_) { /* storage may be blocked */ }
    if (notify) changes?.postMessage('changed');
}
if (changes) changes.onmessage = () => {
    resetSession(false);
    shell.hidden = true;
    location.reload();
};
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
    if (web && sessionView) headers['X-Store-View'] = sessionView;
    if (body) headers['Content-Type'] = 'application/json';
    if (!web) headers['X-Telegram-Init-Data'] = telegram.initData;
    const response = await fetch(url, {
        method: body ? 'POST' : 'GET', cache: 'no-store', credentials: 'same-origin', headers,
        body: body && JSON.stringify(body),
    });
    if (!response.ok) throw Object.assign(new Error('Checkout request unsuccessful'), { status: response.status });
    if (web && fields.view === 'brand') {
        sessionView = response.headers.get('X-Store-View');
        canMigrate = response.headers.get('X-Store-Account') === 'legacy';
        localAccount = response.headers.get('X-Store-Account') === 'local';
    }
    if (fields.attachmentId) {
        const name = response.headers.get('Content-Disposition')?.match(/ticket-attachment\.(png|jpg|webp|pdf)/)?.[0];
        if (!name) throw new Error('Invalid attachment response');
        return { name, blob: await response.blob() };
    }
    return (await response.json()).obj;
}

async function identityRequest(action, input = {}) {
    if (!navigator.onLine) throw new Error('Storefront is offline');
    const url = new URL('../api/storefront-identity.php', location.href);
    url.searchParams.set('channel', channel);
    const response = await fetch(url, {
        method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: { 'Content-Type': 'application/json', ...(sessionView ? { 'X-Store-View': sessionView } : {}) },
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
        <p>${status}</p><button type="button" class="btn btn-ghost" data-campaign-choice="${!preference.subscribed}"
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
    identityCard(`<p>در بات همین فروشگاه روی شروع بزنید و کدها را مقایسه کنید. پس از تأیید به همین صفحه برگردید. مهلت پیوند از زمان ساخت درخواست پنج دقیقه است.</p>
        <bdi dir="ltr" class="seller-match">${escapeHtml(linkRequest.matchCode)}</bdi>
        <a class="btn btn-primary" href="${escapeHtml(linkRequest.telegramUrl)}" rel="noopener noreferrer" target="_blank">باز کردن تلگرام</a>
        <div class="seller-link-actions">${identityButton('preview', 'بررسی سوابق')}${identityButton('cancel', 'لغو درخواست')}</div>`);
}

function showLinkPreview(result, refreshed = false) {
    linkRequest.digest = result.digest;
    const history = (title, row) => `<div class="seller-link-summary">
        <strong>${title}</strong>
        <p>${Number(row.invoices)} فاکتور، ${Number(row.services)} اشتراک، ${Number(row.tickets)} تیکت</p>
        <p class="seller-link-money"><span>پرداخت</span><span>${fmtPrice(row.paid)}</span></p>
        <p class="seller-link-money"><span>بازپرداخت</span><span>${fmtPrice(row.refunded)}</span></p>
    </div>`;
    identityCard(`<h3>بررسی سوابق همین فروشگاه</h3>
        ${refreshed ? '<p role="status">سوابق به‌روز شد. هنوز پیوندی ثبت نشده. مبلغ‌ها را دوباره بررسی کنید.</p>' : ''}
        ${history('حساب وب', result.web)}
        ${history('تلگرام <bdi dir="ltr">' + escapeHtml(result.telegramId) + '</bdi>', result.telegram)}
        <p>فقط تلگرام خودتان را تأیید کنید. هر دو حساب به سفارش‌ها، اشتراک‌ها، تیکت‌ها و امتیازها دسترسی می‌گیرند. پول، مالکیت و نقش‌ها منتقل نمی‌شوند.</p>
        <div class="seller-link-actions">${identityButton('redeem', 'تأیید و تکمیل پیوند', 'primary')}${identityButton('cancel', 'لغو درخواست')}</div>`);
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
                <label for="seller-telegram-id">شناسهٔ حساب تلگرام (اختیاری)</label>
                <input class="seller-link" id="seller-telegram-id" name="telegramId" dir="ltr" inputmode="numeric"
                    autocomplete="off" maxlength="16" aria-describedby="seller-telegram-help">
                <p class="muted" id="seller-telegram-help">با واردکردن شناسه، فقط همان حساب می‌تواند درخواست را تأیید کند. لینک را برای دیگری نفرستید.</p>
                ${localAccount ? '<label>رمز عبور<input class="seller-link" name="password" type="password" autocomplete="current-password" required></label>' : ''}
                <button class="btn btn-primary" type="submit">ساخت درخواست پیوند</button>
                <p class="muted">با انتخاب «بعداً»، از فردا یک بار در بخش حساب یادآوری می‌کنیم. می‌توانید آن را لغو کنید.</p>
                ${identityButton('later', 'بعداً', 'ghost')}
                <button class="btn btn-ghost" type="button" data-section="account">بازگشت</button>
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
        linkRequest = await identityRequest('begin', { telegramId: id,
            ...(localAccount ? { password: new FormData(event.target).get('password') } : {}) });
        showLinkRequest();
        focusHeading();
    } catch (error) {
        signal(error.status === 403 ? 'برای پیوند، دوباره وارد حساب شخصی خود شوید.' : error.status === 401 ? 'رمز را بررسی کنید یا دوباره وارد شوید.' : error.status === 400 ? 'شناسهٔ عددی حساب را از مینی‌اپ وارد کنید.' : 'ساخت درخواست ممکن نشد. دوباره تلاش کنید.');
    } finally {
        lock(false);
    }
});

const supportEnabled = shell.hasAttribute('data-support');
const support = supportView(content, request, select);
shell.addEventListener('submit', async event => {
    const form = event.target;
    if (!form.matches('[data-ticket-form]')) return;
    event.preventDefault();
    if (busy || !supportEnabled) return;
    signal();
    lock(true);
    try {
        await support.submit(form);
        focusHeading();
        window.scrollTo(0, 0);
    } catch (error) {
        if (error.status === 401) return await boot();
        const errors = {
            400: 'موضوع و متن پیام را بررسی کنید.',
            409: 'وضعیت تیکت تغییر کرده است. فهرست تیکت‌ها را بررسی کنید.',
            413: 'پیوست باید بین یک بایت و یک مگابایت باشد.',
            415: 'فقط تصویر PNG، JPEG، WebP یا فایل PDF قابل ارسال است.',
        };
        signal(errors[error.status] || 'پاسخ دریافت نشد. برای پیگیری، همین پیام را دوباره ارسال کنید.');
        feedback.scrollIntoView({ block: 'nearest' });
    } finally {
        lock(false);
    }
});
const tabs = [
    ['home', 'خانه', 'home'], ['services', 'سرویس‌ها', 'globe'], ['shop', 'خرید', 'plus', 'خرید اشتراک'],
    ['orders', 'سفارش‌ها', 'fileText', 'سفارش‌های من'], ['account', 'حساب', 'user'],
];
nav.innerHTML = tabs.map(([route, label, glyph, name]) =>
    `<button type="button" class="tab" data-section="${route}" aria-label="${name || label}">${icon(glyph)}<span>${label}</span></button>`).join('');
brandHeader.querySelector('[data-section]').innerHTML = icon('user');
brandHeader.querySelector('[data-retry]').innerHTML = icon('refresh');

function select(section) {
    selected = section;
    for (const tab of nav.querySelectorAll('button')) {
        const active = tab.dataset.section === selected;
        tab.classList.toggle('is-active', active);
        tab.setAttribute('aria-pressed', String(active));
    }
}

async function services(home = false, after = '') {
    select(home ? 'home' : 'services');
    const page = await request({ view: 'subscriptions', ...(after ? { after } : {}) }).catch(error => {
        if (error.status === 401) throw error;
        return null;
    });
    const rows = page && (home ? page.items.slice(0, 3) : page.items);
    content.innerHTML = `${home ? homeShortcuts(supportEnabled) : ''}
        <div class="section-header-row mt-md">
            <h2 class="section-title">${icon('box')} ${home ? 'اشتراک‌های اخیر' : 'اشتراک‌های من'}</h2>
            ${home ? '<button type="button" class="section-link" data-section="services">مشاهده همه</button>' : ''}
        </div>
        <div class="seller-list services-list mt-sm">${!page ? '<button type="button" class="btn btn-ghost" data-section="services">تلاش دوباره برای دریافت اشتراک‌ها</button>'
            : rows.length ? rows.map(item => serviceCard(item, { storefront: true })).join('') : '<div class="empty">' + icon('globe', 'class="ico ico-xl ico-muted"') + '<p>هنوز اشتراکی تحویل نگرفته‌اید.</p></div>'}
        ${!home && page?.next ? `<button type="button" class="btn btn-ghost" data-services-after="${page.next}">اشتراک‌های قدیمی‌تر</button>` : ''}</div>`;
}

async function pointHistory(before) {
    const page = await request({ view: 'loyalty-history', ...(before ? { before } : {}) });
    select('account');
    content.innerHTML = `<h2>تاریخچهٔ امتیازها</h2><div class="seller-list">
        ${page.items.map(row => `<button type="button" class="plan" data-invoice="${escapeHtml(row.invoiceId)}">
            <span class="plan-info"><span class="plan-title">سفارش <bdi dir="ltr">#${escapeHtml(row.invoiceId.slice(-8))}</bdi></span>
            <span class="muted">آخرین تغییر ${new Date(row.updated * 1000).toLocaleDateString('fa-IR')}</span></span>
            <span>دریافتی ${escapeHtml(row.earned)}<br>برگشتی ${escapeHtml(row.reversed)}</span></button>`).join('')
            || '<p>هنوز امتیازی ثبت نشده است.</p>'}
        ${page.next ? `<button type="button" class="btn btn-ghost" data-points-before="${page.next}">سفارش‌های قبلی</button>` : ''}
        <button type="button" class="btn btn-ghost" data-section="account">بازگشت به حساب</button></div>`;
}

async function account() {
    const points = shell.hasAttribute('data-points') ? await request({ view: 'loyalty' }).catch(error => {
        if (error.status === 401) throw error;
        return null;
    }) : null;
    const reminder = web && identityEnabled ? await identityRequest('reminder').catch(error => {
        if (error.status === 401) throw error;
        return null;
    }) : null;
    select('account');
    content.innerHTML = `<h2>حساب کاربری</h2><div class="seller-list">
        ${points ? `<article class="card seller-order"><div class="card-body">
            <strong>امتیاز من در این فروشگاه</strong><h3>${escapeHtml(points.balancePoints)} امتیاز</h3>
            <p class="muted">دریافتی ${escapeHtml(points.earnedPoints)} · کسر بابت بازپرداخت ${escapeHtml(points.reversedPoints)}</p>
            <button type="button" class="btn btn-ghost" data-points-before="">تاریخچهٔ امتیازها</button>
        </div></article>` : shell.hasAttribute('data-points') ? '<p>دریافت امتیازها ممکن نشد.</p>' : ''}
        ${supportEnabled ? '<button type="button" class="btn btn-ghost" data-section="tickets">پشتیبانی</button>' : ''}
        ${reminder?.state === 'due' ? '<p role="status">یادآوری پیوند با تلگرام</p>' : ''}
        ${reminder?.state === 'scheduled' ? identityButton('dismiss', 'لغو یادآوری پیوند', 'ghost') : ''}
        ${identityEnabled ? '<button type="button" class="btn btn-ghost" data-section="identity">پیوند حساب</button>' : ''}
        ${canMigrate ? '<button type="button" class="btn btn-primary" data-auth="migrate">تعیین نام و رمز برای همین حساب</button>' : ''}
        ${localAccount ? `<button type="button" class="btn btn-ghost" data-auth="codes">کدهای بازیابی</button>
            <button type="button" class="btn btn-ghost" data-auth="change">تغییر رمز</button>
            <button type="button" class="btn btn-ghost" data-session="end-all">خروج از همهٔ دستگاه‌ها</button>` : ''}
        ${web ? '<button type="button" class="btn btn-ghost" data-session="end">خروج</button>'
            : '<button type="button" class="btn btn-ghost" data-section="campaigns">پیام‌های فروشگاه</button>'}
    </div>`;
}

async function shop() {
    offers ??= await request({ view: 'offers' });
    select('shop');
    content.innerHTML = `<h2 class="section-title">${icon('cart')} انتخاب اشتراک</h2>${offers.length ? `<div class="seller-list">${offers.map((offer, index) => `
        <button type="button" class="plan" data-offer="${index}">
            <span class="plan-info"><span class="plan-title">${escapeHtml(offer.label)}</span>
                <span class="plan-meta">مرور سفارش ${icon('chevronLeft')}</span></span>
            <span class="plan-price"><span class="amt">${fmtPrice(offer.finalPrice)}</span></span>
        </button>`).join('')}</div>` : '<p class="muted">در حال حاضر اشتراکی برای خرید موجود نیست.</p>'}`;
}

function refundLabel(refund) {
    return refund.status === 'full' ? 'بازپرداخت کامل' : 'بازپرداخت جزئی';
}

function paymentDetails(invoice) {
    if (!invoice.paymentInstructions) return '';
    const instructions = `<p class="seller-payment">${escapeHtml(invoice.paymentInstructions)}</p>`;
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
            ${link ? `<details class="seller-guide"><summary>راهنمای اتصال</summary>
                <ol><li>لینک اشتراک را کپی کنید و آن را در اختیار دیگران نگذارید.</li>
                <li>در برنامهٔ اتصال، افزودن اشتراک از کلیپ‌بورد را انتخاب کنید.</li>
                <li>اشتراک را به‌روز کنید، یک سرور را انتخاب کنید و اتصال را بزنید.</li></ol></details>` : ''}
            ${supportEnabled ? `<button type="button" class="btn btn-ghost" data-new-ticket="${escapeHtml(invoice.invoiceId)}">پشتیبانی این سفارش</button>` : ''}
            ${renewal ? `<button type="button" class="btn btn-ghost"
                data-refresh-service="${escapeHtml(invoice.invoiceId)}">به‌روزرسانی مصرف و وضعیت</button>
                <button type="button" class="btn btn-ghost" data-renew="${escapeHtml(invoice.invoiceId)}" data-renew-days="${Number(renewal.durationDays)}" data-renew-offer="${escapeHtml(renewal.offer)}" data-renew-price="${renewal.finalPrice}">
                تمدید ${Number(renewal.durationDays).toLocaleString('fa-IR')} روزه · ${fmtPrice(renewal.finalPrice)}</button>` : ''}
            <button type="button" class="btn btn-ghost" data-invoice="${escapeHtml(invoice.invoiceId)}">بررسی وضعیت سفارش</button>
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
        ${result.next ? `<button type="button" class="btn btn-ghost mt-md" data-after="${escapeHtml(result.next)}">سفارش‌های قدیمی‌تر</button>` : ''}`;
}

let localAccount = false;
let canMigrate = false;
let gatewayAvailable = false;
let legacyAvailable = false;
function credentials(action = 'login') {
    const labels = { migrate: 'حفظ سوابق و تعیین رمز', login: 'ورود', register: 'ساخت حساب', recover: 'بازیابی رمز', codes: 'ساخت کدهای بازیابی', change: 'تغییر رمز' };
    const manage = ['codes', 'change'].includes(action);
    const fresh = ['register', 'migrate', 'recover'].includes(action);
    content.innerHTML = `<article class="card seller-order"><form class="card-body" data-login="${action}">
        <h2>${labels[action]}</h2>
        ${action === 'migrate' ? '<p>سوابق همین فروشگاه حفظ می‌شود. از این پس فقط با نام و رمز جدید وارد شوید. این کار تا پنج دقیقه بعد از احراز هویت ممکن است.</p>' : ''}
        ${manage ? '' : `<label>نام کاربری<input class="seller-link" dir="ltr" name="username" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="32" required></label>
        <p class="muted">۳ تا ۳۲ حرف انگلیسی، رقم انگلیسی یا زیرخط، بدون فاصله. بزرگی حروف تفاوتی ندارد.</p>`}
        ${action === 'recover' ? '<label>کد بازیابی<input class="seller-link" dir="ltr" name="code" autocomplete="off" required></label>' : ''}
        ${action === 'codes' ? '<p>کدهای قبلی باطل می‌شوند. بدون رمز یا کد، بازیابی خودکار ممکن نیست.</p>' : ''}
        <label>${action === 'recover' ? 'رمز جدید' : 'رمز عبور'}<input class="seller-link" name="password" type="password" autocomplete="${fresh ? 'new' : 'current'}-password" required></label>
        ${action === 'change' ? '<label>رمز جدید<input class="seller-link" name="replacement" type="password" autocomplete="new-password" required></label>' : ''}
        ${fresh || action === 'change' ? '<p class="muted">رمز جدید باید ۱۰ تا ۱۲۸ نویسه باشد.</p>' : ''}
        <button type="button" class="btn btn-ghost" data-reveal>نمایش رمز</button>
        <button type="submit" class="btn btn-primary">${labels[action]}</button>
        ${action === 'login' ? `<div class="seller-link-actions">
            <button type="button" class="btn btn-ghost" data-auth="register">ساخت حساب</button>
            <button type="button" class="btn btn-ghost" data-auth="recover">بازیابی رمز</button></div>
            ${gatewayAvailable ? '<button type="button" class="btn btn-ghost" data-session="start">ورود از درگاه حساب قبلی</button>' : ''}
            ${legacyAvailable ? '<button type="button" class="btn btn-ghost" data-auth="legacy">ورود حساب قبلی</button>' : ''}`
            : '<button type="button" class="btn btn-ghost" data-retry>بازگشت</button>'}
    </form></article>`;
}

function loginForm(verify = false) {
    content.innerHTML = `<article class="card seller-order"><form class="card-body" data-login="${verify ? 'verify' : 'send'}">
        <h2>${verify ? 'بررسی ایمیل' : 'ورود یا ایجاد حساب'}</h2>
        ${verify ? `<p>کد شش‌رقمی فرستاده‌شده به ایمیلتان را تا پنج دقیقه وارد کنید.</p>
            <label>کد تأیید<input class="seller-link" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required></label>
            <button type="submit" class="btn btn-primary">تأیید و ورود</button>
            <button type="button" class="btn btn-ghost" data-retry>تغییر ایمیل یا دریافت دوباره</button>`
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
    if (session === 'verify' && values.code) values.code = values.code.replace(/[۰-۹٠-٩]/g, digit => String(digit.charCodeAt(0) & 15));
    lock(true);
    signal();
    try {
        const result = await request({ session }, values);
        if (session === 'codes') {
            content.innerHTML = `<article class="card seller-order"><div class="card-body"><h2>کدهای یک‌بارمصرف</h2>
                <p>کدها فقط همین بار نمایش داده می‌شوند. آن‌ها را در جای امن نگه دارید.</p>
                ${result.codes.map(code => `<code dir="ltr" class="seller-order-id">${escapeHtml(code)}</code>`).join('')}
                <button type="button" class="btn btn-primary" data-retry>ذخیره کردم</button></div></article>`;
            return;
        }
        if (session === 'register' || session === 'migrate') {
            resetSession(true);
            content.innerHTML = `<article class="card seller-order"><div class="card-body"><h2>حساب شما ساخته شد</h2>
                <p>در صورت فراموشی رمز، برای ورود دوباره به کد بازیابی نیاز دارید. در بخش حساب هم می‌توانید کد بسازید.</p>
                <button type="button" class="btn btn-primary" data-auth="codes">ساخت کدهای بازیابی</button>
                <button type="button" class="btn btn-ghost" data-retry>بعداً</button></div></article>`;
            return;
        }
        if (session === 'send') loginForm(true);
        else {
            resetSession(true);
            await boot();
            if (session === 'recover' || session === 'change') signal('رمز تغییر کرد. دوباره وارد شوید.');
        }
    } catch (error) {
        signal(error.status === 401 ? 'اطلاعات ورود یا کد معتبر نیست.'
            : error.status === 409 ? 'این نام کاربری در دسترس نیست. نام دیگری انتخاب کنید.'
            : error.status === 400 ? 'قواعد نام کاربری و طول رمز را بررسی کنید.'
            : error.status === 429 ? 'کمی صبر کنید و دوباره تلاش کنید.'
                : 'درخواست انجام نشد. اتصال خود را بررسی کنید.');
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
        ${renewalOf ? `<button type="button" class="btn btn-ghost" data-invoice="${escapeHtml(renewalOf)}">بازگشت به سفارش</button>`
            : '<button type="button" class="btn btn-ghost" data-section="shop">بازگشت به پلن‌ها</button>'}
    </div></article>`;
}

const pendingReferences = new Map();
function remember(offer, renewalOf) {
    const user = web ? 'web.' + sessionView : telegram?.initDataUnsafe?.user?.id;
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
    const shortcut = event.target.closest('.home-action-grid a');
    const file = event.target.closest('a[data-file]');
    if (shortcut || file) event.preventDefault();
    const button = shortcut || file || event.target.closest('button');
    if (!button || busy || button.type === 'submit') return;
    const route = shortcut?.getAttribute('href').slice(2);
    const section = route === 'buy' ? 'shop' : route || button.dataset.section;
    const { offer, invoice, after, retry, copyLink, session, renew, renewOffer, renewPrice, linkAction,
        campaignChoice, campaignRevision } = button.dataset;
    const ticketAction = supportEnabled && (section === 'tickets' || file || button.matches('[data-thread],[data-new-ticket],[data-close-ticket],[data-ticket-page]'));
    if (button.dataset.auth) {
        signal();
        return button.dataset.auth === 'legacy' ? loginForm() : credentials(button.dataset.auth);
    }
    if (button.hasAttribute('data-reveal')) {
        const show = button.form.elements.password.type === 'password';
        for (const field of button.form.querySelectorAll('[name=password],[name=replacement]')) field.type = show ? 'text' : 'password';
        button.textContent = show ? 'پنهان کردن رمز' : 'نمایش رمز';
        return;
    }
    if (retry !== undefined) return boot();
    signal();
    lock(true);
    let focus = false;
    try {
        if (ticketAction) {
            await support.open(button.dataset);
        } else if (linkAction) {
            const result = await identityRequest(linkAction, {
                ...(['preview', 'redeem'].includes(linkAction) ? { challenge: linkRequest?.challenge } : {}),
                ...(linkAction === 'redeem' ? { digest: linkRequest?.digest, approved: true } : {}),
                ...(['confirm', 'telegram-disconnect'].includes(linkAction) ? { approved: true } : {}),
            });
            if (linkAction === 'later' || linkAction === 'dismiss') {
                await account();
                signal(result.state === 'scheduled' ? 'یادآوری ثبت شد.' : 'یادآوری لغو شد.');
            } else if (linkAction === 'preview') {
                showLinkPreview(result);
            } else if (linkAction === 'confirm' && result.state === 'approved') {
                identityCard('<p>تأیید شد. به مرورگر برگردید و پیوند را کامل کنید.</p>');
            } else {
                linkRequest = null;
                await identity();
            }
        } else if (session) {
            linkRequest = null;
            await request({ session }, {});
            resetSession(true);
            await boot();
        } else if (section === 'home') await services(true);
        else if (section === 'services' || button.dataset.servicesAfter) await services(false, button.dataset.servicesAfter);
        else if (button.dataset.refreshService) {
            await request({}, { refreshSubscription: button.dataset.refreshService });
            await services();
        }
        else if (button.dataset.pointsBefore !== undefined) await pointHistory(button.dataset.pointsBefore);
        else if (section === 'account') await account();
        else if (section === 'shop') await shop();
        else if (section === 'orders' || after) await orders(after);
        else if (section === 'identity') await identity();
        else if (section === 'campaigns') await campaignPreferences();
        else if (campaignChoice !== undefined) await campaignPreferences({ subscribed: campaignChoice === 'true', revision: Number(campaignRevision) });
        else if (offer !== undefined) review(offers[Number(offer)]);
        else if (button.dataset.confirmOffer !== undefined) await checkout(pendingReview.plan, pendingReview.renewalOf);
        else if (renew) review({ offer: renewOffer, finalPrice: Number(renewPrice), label: `تمدید ${Number(button.dataset.renewDays).toLocaleString('fa-IR')} روزه` }, renew);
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
        focus = copyLink === undefined && !file;
    } catch (error) {
        if (campaignChoice !== undefined || section === 'campaigns') {
            signal('تنظیم پیام‌ها ذخیره نشد. دوباره بخش پیام‌های فروشگاه را باز کنید.');
        } else if (web && linkAction === 'redeem' && linkRequest) {
            // A preview nonce is single-use. Never retry a write on the customer's behalf.
            const current = linkRequest;
            delete current.digest;
            const fresh = error.status === 409
                ? await identityRequest('preview', { challenge: current.challenge }).catch(() => null) : null;
            if (linkRequest !== current) return;
            if (fresh) {
                showLinkPreview(fresh, true);
            } else {
                linkRequest = null;
                identityCard(`<p role="status">نتیجهٔ پیوند مشخص نیست. وضعیت حساب را بررسی کنید و در صورت نیاز درخواست تازه بسازید.</p>
                    <button type="button" class="btn btn-primary" data-section="identity">بررسی وضعیت پیوند</button>`);
            }
            focus = true;
        } else if (linkAction || section === 'identity') {
            signal(linkAction === 'preview' && error.status === 409
                ? 'ابتدا درخواست را در بات همین فروشگاه تأیید کنید. اگر مهلت گذشته است، درخواست را لغو کنید و دوباره بسازید.'
                : 'پیوند حساب در دسترس نیست یا مهلت درخواست تمام شده است.');
        } else if (web && error.status === 401 && !session) {
            await boot();
        } else if (button.dataset.refreshService) {
            signal('استعلام تازه ممکن نشد. در سرویس‌ها آخرین اطلاعات ثبت‌شده را ببینید.');
        } else if (ticketAction) {
            signal('دریافت اطلاعات پشتیبانی ممکن نشد. دوباره تلاش کنید.');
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
        if (focus) {
            window.scrollTo(0, 0);
            focusHeading();
        }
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
        const brand = await request({ view: 'brand' });
        offers = null;
        brandHeader.querySelector('.brand-mark').textContent = brand.mark;
        brandHeader.querySelector('.brand-title').textContent = brand.name;
        applySellerAccent(brand.accent);
        document.title = brand.name;
        brandHeader.hidden = false;
        brandHeader.querySelector('.header-actions').hidden = false;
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
                    + '<button type="button" class="btn btn-ghost" data-section="orders">دریافت دوبارهٔ سفارش‌ها</button>';
            }
        } else {
            const route = location.hash.slice(2);
            if (route === 'buy') await shop();
            else if (route === 'account') await account();
            else if (route === 'orders') await orders();
            else if (route === 'tickets' && supportEnabled) await support.open({});
            else await services(route !== 'services');
        }
    } catch (error) {
        if (web && error.status === 401) {
            resetSession(false);
            nav.hidden = true;
            const method = await request({ session: 'method' }, {}).catch(() => null);
            if (!method) {
                content.innerHTML = '<h2>دریافت روش ورود ممکن نشد</h2>'
                    + '<button type="button" class="btn btn-ghost" data-retry>تلاش دوباره</button>';
                return;
            }
            const brand = JSON.parse(shell.dataset.brand);
            if (brand) {
                brandHeader.querySelector('.brand-mark').textContent = brand.mark;
                brandHeader.querySelector('.brand-title').textContent = brand.name;
                applySellerAccent(brand.accent);
                brandHeader.querySelector('.header-actions').hidden = true;
                brandHeader.hidden = false;
            }
            gatewayAvailable = method.gateway;
            legacyAvailable = method.email;
            if (method.password) return credentials();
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
            ${reopen ? '' : '<button type="button" class="btn btn-ghost mt-md" data-retry>تلاش دوباره</button>'}`;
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
