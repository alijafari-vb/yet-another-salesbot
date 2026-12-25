import { sellerEnrollment } from './seller-enrollment.js?v=14';
import { shopIntro } from './seller-setup.js?v=5';
import { serviceCard } from './service-card.js?v=2';
import { supportView } from './storefront-support.js?v=1';
import { renderConnectionGuide } from './storefront-guide.js?v=1';
import { sellerWelcome, shopLogoCanvas } from './storefront-brand.js?v=1';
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
let sellerEnabled = false;
let ownerReceipts = null;
let gatewaySupport = null;
let gatewayCards = null;
let bankWorkspace = false;
let creditWorkspace = false;
let policyWorkspace = false;
let ownerPurchase = false;
let directSupport = null;
const contactButton = () => directSupport
    ? `<a class="btn btn-ghost" href="https://t.me/${escapeHtml(directSupport)}" target="_blank" rel="noopener noreferrer">گفت‌وگو با پشتیبانی</a>` : '';
let receiveTransfers = false;
let sessionUsername = null;
const changes = web && 'BroadcastChannel' in window ? new BroadcastChannel('yasb-session-' + channel) : null;
function resetSession(notify) {
    stopChecking();
    firstVisit = false;
    markLater(false);
    pendingReview = offers = sessionView = sessionUsername = null;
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

function showIntro(brand) {
    if (brandHeader.nextElementSibling?.matches('.shop-intro')) brandHeader.nextElementSibling.remove();
    const appearance = brand.appearance ?? (brand.logo ? { headline: sellerWelcome(brand.name) } : null);
    brandHeader.insertAdjacentHTML('afterend', shopIntro(appearance));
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
    if (!response.ok) {
        const failure = body?.draftId ? await response.json().catch(() => null) : null;
        const paymentUnavailable = failure?.obj?.reason === 'payment_unavailable'
            || (body?.draftId && response.status === 503 && !!failure?.obj?.reason);
        throw Object.assign(new Error('Checkout request unsuccessful'), { status: response.status, paymentUnavailable });
    }
    if (web && fields.view === 'brand') {
        sessionView = response.headers.get('X-Store-View');
        sessionUsername = response.headers.get('X-Store-Username');
        canMigrate = response.headers.get('X-Store-Account') === 'legacy';
        sellerEnabled = response.headers.get('X-Store-Seller') === 'enabled';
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
        <h2>${icon('send')} اتصال تلگرام</h2>${body}</div></article>`;
}

let checkTimer;
let telegramAvailable = false;
function stopChecking() {
    clearTimeout(checkTimer);
    linkRequest = null;
}

function returnToLogin(message = '') {
    stopChecking();
    credentials();
    signal(message);
    focusHeading();
}

function proof(current) {
    return { challenge: current.challenge, purpose: current.purpose };
}

function scheduleCheck(current, delay = 100) {
    clearTimeout(checkTimer);
    if (!current || current !== linkRequest || current.approved || document.hidden || !navigator.onLine) return;
    checkTimer = setTimeout(async () => {
        if (linkRequest !== current || current.checking || document.hidden || !navigator.onLine) return;
        if (!content.querySelector('[data-pending-link],[data-tg-pending]')) return;
        if (busy) return scheduleCheck(current, 1000);
        const auth = Boolean(current.purpose);
        if (Date.now() >= current.stopAt) {
            if (auth) return returnToLogin('مهلت تأیید تمام شد. دوباره تلاش کنید.');
            stopChecking();
            identityCard('<button type="button" class="btn btn-ghost" data-section="account">بررسی اتصال</button>');
            signal('مهلت تأیید تمام شد.');
            return;
        }
        current.checking = true;
        try {
            const result = auth ? await request({ session: 'tg-poll' }, proof(current))
                : await identityRequest('complete', { challenge: current.challenge });
            if (linkRequest !== current) return;
            if (auth) {
                if (result.state === 'unlinked') return returnToLogin('حساب متصلی پیدا نشد');
                if (result.state === 'authenticated' && current.purpose === 'login') {
                    resetSession(true);
                    return boot();
                }
                if (result.state === 'approved' && current.purpose === 'reset') {
                    current.approved = true;
                    signal();
                    credentials('tg-reset');
                    focusHeading();
                    return;
                }
            } else if (result.state === 'linked') {
                stopChecking();
                markLater(false);
                if (content.querySelector('[data-pending-link]') && !busy) {
                    await account().catch(() => identityCard('<button type="button" class="btn btn-ghost" data-section="account">بررسی اتصال</button>'));
                }
                return;
            }
            signal();
        } catch (error) {
            if (linkRequest !== current) return;
            if (auth && error.status >= 400 && error.status < 500) {
                return returnToLogin(error.status === 429 ? 'چند دقیقه دیگر تلاش کنید.' : 'درخواست معتبر نیست. دوباره تلاش کنید.');
            }
            if (error.status === 401 || error.status === 403) return boot();
            if (error.status === 409) {
                stopChecking();
                await account().catch(() => identityCard('<button type="button" class="btn btn-ghost" data-section="account">بازگشت</button>'));
                if (!content.querySelector('[data-linked]')) signal('لینک منقضی شده یا اطلاعات تغییر کرده. دوباره وصل شوید.');
                return;
            }
            signal('بررسی تأیید ممکن نشد. دوباره تلاش می‌کنیم.');
        } finally {
            current.checking = false;
        }
        current.interval = Math.min(12000, (current.interval || 1200) * 1.5);
        scheduleCheck(current, Math.min(current.interval, current.stopAt - Date.now()));
    }, delay);
}

if (web) {
    const resume = () => scheduleCheck(linkRequest);
    document.addEventListener('visibilitychange', resume);
    window.addEventListener('focus', resume);
}

function botLink(url, challenge) {
    const target = new URL(url);
    if (target.origin !== 'https://t.me' || target.username || target.password
        || target.searchParams.get('start') !== 'seller_' + challenge) throw new Error('Invalid bot link');
    return target.href;
}

function waitForAuth(pending) {
    const { purpose, challenge, url, device, expiresIn } = pending;
    const href = botLink(url, challenge);
    const login = purpose === 'login';
    if ((!login && purpose !== 'reset') || !device || !(expiresIn > 0)) throw new Error('Invalid request');
    linkRequest = { purpose, challenge, stopAt: Date.now() + expiresIn * 1000 };
    content.innerHTML = `<article class="card seller-order seller-identity"><div class="card-body" data-tg-pending>
        <h2>${icon('send')} ${login ? 'ورود با تلگرام' : 'بازیابی رمز'}</h2>
        <p>فقط اگر ${login ? 'ورود' : 'تغییر رمز'} را برای همین دستگاه درخواست کرده‌اید، مشخصات زیر را در ربات بررسی و تأیید کنید.</p>
        <bdi dir="auto" class="seller-match" data-tg-device>${escapeHtml(device)}</bdi>
        <a class="btn btn-primary" href="${escapeHtml(href)}" rel="noopener noreferrer" target="_blank">${icon('send')} باز کردن تلگرام</a>
        <p role="status">منتظر تأیید در تلگرام هستیم. سپس به همین صفحه برگردید.</p>
        <button type="button" class="account-text" data-tg-cancel>لغو و بازگشت</button>
    </div></article>`;
    scheduleCheck(linkRequest);
    focusHeading();
    return href;
}

async function cancelAuth() {
    const current = linkRequest;
    if (!current?.purpose) return;
    stopChecking();
    lock(true);
    try {
        await request({ session: 'tg-cancel' }, proof(current));
        returnToLogin();
    } catch (_) {
        // A poll may have finished in parallel. Re-read the server session.
        await boot();
        if (linkRequest) signal('لغو درخواست انجام نشد. دوباره تلاش کنید.');
    } finally {
        lock(false);
    }
}

function waitForTelegram(request) {
    const href = botLink(request.telegramUrl, request.challenge);
    const consent = request.authConsent === true;
    select('account');
    history.replaceState(history.state, '', '#/account');
    linkRequest = { challenge: request.challenge, stopAt: request.until ? request.until * 1000 : Date.now() + 300000 };
    identityCard(`<div data-pending-link>
        <p>فقط اگر کد یکسان است و تلگرام متعلق به شماست، در ربات تأیید کنید.</p>
        <bdi dir="ltr" class="seller-match">${escapeHtml(request.matchCode)}</bdi>
        <p>${consent ? 'با اتصال، سوابق مشترک می‌شوند و این تلگرام اجازهٔ ورود و تغییر رمز همین فروشگاه را می‌گیرد.' : 'فقط سوابق مشترک می‌شوند.'} موجودی جابه‌جا نمی‌شود.</p>
        <a class="btn btn-primary" href="${escapeHtml(href)}" rel="noopener noreferrer" target="_blank">${icon('send')} باز کردن تلگرام</a>
        <button type="button" class="account-text" data-link-action="cancel">لغو</button></div>`);
    scheduleCheck(linkRequest, request.state === 'pending' ? 100 : 2400);
    focusHeading();
    return href;
}

async function connectTelegram(password, purpose) {
    // Open during the actual user gesture. Blocked popups still have a normal link.
    let tab;
    try { tab = window.open('about:blank', '_blank'); } catch (_) { /* use the fallback link */ }
    if (tab) tab.opener = null;
    lock(true);
    signal();
    try {
        const href = purpose
            ? waitForAuth({ ...await request({ session: 'tg-start' }, { purpose }), purpose })
            : waitForTelegram({ ...await identityRequest('begin', { direct: true, authConsent: localAccount, password }), authConsent: localAccount });
        if (tab && !tab.closed) {
            try { tab.location.replace(href); } catch (_) { tab.close(); }
        }
    } catch (error) {
        tab?.close();
        if (purpose) {
            signal(error.status === 429 ? 'چند دقیقه دیگر تلاش کنید.'
                : error.status === 409 ? 'درخواست قبلی دیگر معتبر نیست.' : 'درخواست انجام نشد.');
            const retry = document.createElement('button');
            retry.className = 'account-text';
            retry.dataset.tgRetry = purpose;
            retry.textContent = 'تلاش دوباره';
            feedback.append(retry);
        } else if (error.status === 428) {
            identityCard(`<form data-identity-form novalidate>
                ${passwordField('password', 'رمز عبور', false)}
                <button type="submit" class="btn btn-primary">اتصال به تلگرام</button>
                <button type="button" class="account-text" data-section="account">بازگشت</button></form>`);
            content.querySelector('input').focus();
        } else if (error.status === 401 && password !== undefined) {
            fieldError(content.querySelector('[name=password]'), 'رمز نادرست است.');
        } else if (error.status === 401) {
            await boot();
        } else {
            signal(error.status === 403 ? 'دوباره وارد فروشگاه شوید.' : error.status === 429
                ? 'چند دقیقه دیگر امتحان کنید.' : 'اتصال ممکن نشد. دوباره امتحان کنید.');
        }
    } finally {
        lock(false);
    }
}

async function identity() {
    select('account');
    if (web) return account();
    const review = await identityRequest('review');
    if (review.state === 'approved') {
        identityCard('<p>تأیید شد. به فروشگاه برگردید.</p>');
        return;
    }
    identityCard(`<p>فقط اگر کد را در حساب وب خودتان می‌بینید، تأیید کنید. سفارش‌ها، اشتراک‌ها و تیکت‌ها مشترک می‌شوند. اگر در وب اجازه داده‌اید، ورود و تغییر رمز همین فروشگاه با این تلگرام فعال می‌شود.</p>
        <bdi dir="ltr" class="seller-match">${escapeHtml(review.matchCode)}</bdi>
        <button type="button" class="btn btn-primary" data-link-action="confirm">تأیید اتصال</button>`);
}

shell.addEventListener('submit', event => {
    if (!event.target.matches('[data-identity-form]')) return;
    event.preventDefault();
    if (!busy && validForm(event.target)) connectTelegram(event.target.elements.password.value);
});

const transferRequest = (action, data = {}) => request(web ? { session: 'seller-' + action + '-card' } : { card: action }, data);
const latinDigits = value => value.trim().replace(/[۰-۹٠-٩]/g, c => String(c.charCodeAt(0) & 15));

let managePlans = false;
let planState;
const planEntry = '<button type="button" class="btn btn-ghost" data-plan="list">مدیریت پلن‌ها</button>';

function margin(price, cost) {
    return 'هزینه ' + fmtPrice(cost) + ' · ' + (price < cost ? 'زیان ' : 'سود ') + fmtPrice(Math.abs(price - cost));
}

function showPlans() {
    const { items } = planState;
    const version = planState.rateVersion || planState.version || '';
    const button = (action, label, index) =>
        `<button type="button" class="btn btn-ghost" data-plan="${action}" data-index="${index}">${label}</button>`;
    content.innerHTML = `<article class="card auth-card"><div class="card-body">
        <h2>پلن‌های فروشگاه</h2>
        <p class="muted" dir="auto">نسخهٔ نرخ: ${escapeHtml(version)}</p>
        <button type="button" class="btn btn-primary" data-plan="new">افزودن پلن</button>
        ${items.map((item, index) => `<section class="card-body">
            <h3>${escapeHtml(item.name || (item.cost ? item.gb + ' گیگابایت · ' + item.days + ' روزه' : 'مسیر ناموجود'))} · ${item.active ? 'فعال' : (item.needsReview ? 'نیازمند بازبینی نرخ' : 'متوقف')}</h3>
            <strong>فروش ${fmtPrice(item.price)}</strong>
            ${item.cost ? `<p>${margin(item.price, item.cost)}</p>` : ''}
            ${item.renew ? `<p>تمدید ${fmtPrice(item.renewPrice)}<br>${margin(item.renewPrice, item.renew)}</p>` : ''}
            ${item.cost && Number.isInteger(item.renewPrice) && Number.isInteger(item.days) && item.days > 0 ? `<p class="muted">برآورد مصرف: روزانه ${escapeHtml(String(Math.round(item.gb / item.days * 100) / 100))} گیگ · ${item.gb} گیگ در ${item.days} روز</p>` : ''}
            ${item.enabled && !item.active ? '<p role="alert">فروش تا بررسی نرخ و مسیر متوقف است.</p>' : ''}
            <details><summary>ویرایش و مدیریت</summary>
            ${button('edit', 'ویرایش', index)}${button('clone', 'کپی غیرفعال', index)}
            ${button('toggle', item.enabled ? 'توقف فروش' : 'فعال‌سازی', index)}
            ${index ? button('up', 'بالاتر', index) : ''}${index + 1 < items.length ? button('down', 'پایین‌تر', index) : ''}
            <details><summary>بایگانی</summary><p>فروش و تمدید بسته می‌شود. سوابق قبلی حفظ می‌شوند.</p>
            ${button('archive', 'تأیید بایگانی', index)}</details></details></section>`).join('')}
        <button type="button" class="btn btn-ghost" data-section="account">حساب من</button></div></article>`;
    focusHeading();
}

function planEditor(item = {}) {
    const field = (name, label) => `<label class="form-row">${label}
        <input class="seller-link" dir="ltr" name="${name}" inputmode="numeric" maxlength="11" required value="${item[name] ?? ''}"></label>`;
    const version = planState.rateVersion || planState.version || '';
    content.innerHTML = `<article class="card auth-card"><form class="card-body" data-plan-editor>
        <h2>${item.id ? 'ویرایش پلن' : 'پلن جدید'}</h2>
        <p class="muted" dir="auto">نسخهٔ نرخ: ${escapeHtml(version)}</p>
        <p>حجم و مدت مجاز · ${planState.rates.map(r => r.gb + ' گیگ، ' + r.days + ' روز').join(' / ') || 'موردی پیدا نشد'}</p>
        <label class="form-row">نام نمایشی (اختیاری · خالی = نام خودکار)
            <input class="seller-link" name="name" maxlength="60" autocomplete="off" value="${escapeHtml(item.name || '')}" placeholder="۱۰ گیگ ۳۰ روزه"></label>
        ${field('gb', 'حجم به گیگابایت')}${field('days', 'مدت به روز')}${field('price', 'قیمت فروش و تمدید به تومان')}
        <p aria-live="polite"></p>
        <button class="btn btn-primary" type="submit">ذخیره پلن</button>
        <button class="btn btn-ghost" type="button" data-plan="list">بازگشت</button>
        </form></article>`;
    const form = content.querySelector('[data-plan-editor]');
    function preview() {
        const input = Object.fromEntries([...new FormData(form)].map(([key, value]) => {
            if (key === 'name') return [key, String(value || '').trim()];
            const digits = latinDigits(value);
            return [key, /^[0-9]+$/.test(digits) ? Number(digits) : 0];
        }));
        const rate = planState.rates.find(r => r.gb === input.gb && r.days === input.days);
        const valid = rate && input.price >= Math.max(rate.cost, rate.renew || 0);
        const autoName = rate ? `${input.gb} گیگ ${input.days} روزه` : '';
        const estimate = rate ? ` · برآورد مصرف: روزانه ${Math.round(input.gb / input.days * 100) / 100} گیگ (${input.gb} گیگ در ${input.days} روز)` : '';
        form.querySelector('p[aria-live]').textContent = (input.name ? `نام: ${input.name}` : (autoName ? `نام خودکار: ${autoName}` : ''))
            + (!rate ? ' · حجم و مدت مجاز را وارد کنید.'
            : !input.price ? ' · هزینه خرید ' + fmtPrice(rate.cost)
            : ' · ' + margin(input.price, rate.cost) + (rate.renew ? ' · تمدید با ' + margin(input.price, rate.renew) : '')
                + (valid ? '' : ' · قیمت کمتر از هزینه است.') + estimate);
        form.querySelector('[type=submit]').disabled = !valid;
        return valid && input;
    }
    form.oninput = preview;
    form.onsubmit = event => {
        event.preventDefault();
        const fields = preview();
        if (fields && !busy) planRequest('save', item.id || '', fields);
    };
    focusHeading();
    preview();
}

async function planRequest(planAction, id, fields = {}) {
    lock(true);
    signal();
    try {
        planState = await request({}, planAction === 'list' ? { planAction }
            : { planAction, id, version: planState.version, ...fields });
        offers = null;
        showPlans();
    } catch {
        content.innerHTML = '<p role="alert">نتیجه تأیید نشد. پیش از تلاش دوباره، فهرست و نرخ‌های تازه را بررسی کنید.</p>' + planEntry;
    } finally {
        lock(false);
    }
}

async function transferInbox() {
    const supportOnly = gatewaySupport === true && !gatewayCards;
    if (gatewaySupport === false && !gatewayCards) {
        content.innerHTML = managePlans ? planEntry : '<p role="status">تنظیمات این مسیر فعال نیست. از دستور /support در بات فروشگاه استفاده کنید.</p>';
        return;
    }
    const { items, last4, holder } = supportOnly ? {} : await transferRequest('inbox');
    const named = !web && holder !== undefined;
    const rotate = named && last4 && holder;
    const registration = `<form data-transfer="${rotate ? 'rotate' : 'register'}">
                ${rotate ? '<p>تغییر کارت فقط پس از تأیید شما در بات اصلی انجام می‌شود. سفارش‌های قبلی با همان کارت قبلی پیگیری می‌شوند.</p>' : `<p>کارت دریافت وجه را یک بار ثبت کنید. ${named ? 'شماره و نام روی فاکتور نمایش داده می‌شوند. پیش از ثبت، هر دو را بررسی کنید.' : 'شماره کارت روی فاکتور مشتری نمایش داده می‌شود.'}</p>`}
                <label>${rotate ? 'شماره کارت جدید' : last4 ? 'همان شماره کارت ثبت‌شده' : 'شماره کارت'}<input class="seller-link" dir="ltr" autocomplete="off" name="card" inputmode="numeric" maxlength="19" required></label>
                ${named ? '<label>نام صاحب کارت<input class="seller-link" name="holder" minlength="2" maxlength="80" autocomplete="off" required></label>' : ''}
                ${web ? '<label>رمز حساب فروشگاه<input class="seller-link" type="password" name="password" autocomplete="current-password" required></label>' : ''}
                ${rotate ? '<p role="alert" hidden></p>' : ''}
                <button class="btn btn-primary" type="submit">${rotate ? 'درخواست احراز مجدد' : last4 ? 'ثبت نام صاحب کارت' : 'ثبت کارت'}</button>
            </form>`;
    if (!web && !supportOnly) ownerReceipts = items.length;
    content.innerHTML = `<article class="card auth-card"><div class="card-body transfer-inbox">
        <h2>${supportOnly ? 'مدیریت فروشگاه' : 'رسیدهای کارت‌به‌کارت'}</h2>
        ${creditWorkspace ? '<button type="button" class="btn btn-ghost" data-credit-workspace>اعتبار نمایندگی</button>' : ''}
        ${policyWorkspace ? '<button type="button" class="btn btn-ghost" data-policy>اختیارهای فروشگاه</button>' : ''}
        ${managePlans ? planEntry : ''}
        ${directSupport !== null && gatewaySupport !== false && (ownerReceipts !== null || gatewaySupport) ? `<details ${supportOnly ? 'open' : ''}>
            <summary>پشتیبانی تلگرام · ${directSupport ? '<bdi>@' + escapeHtml(directSupport) + '</bdi>' : 'تنظیم نشده'}</summary>
            <form data-transfer="support">
                <label class="form-row">آیدی عمومی پشتیبانی<input dir="ltr" name="username" maxlength="33" placeholder="@username"
                    value="${escapeHtml(directSupport)}" autocapitalize="off" autocomplete="off"></label>
                <p>مشتری با این آیدی به شما پیام می‌دهد. برای حذف، فیلد را خالی و ذخیره کنید.</p>
                <button type="submit" class="btn btn-primary">ذخیره آیدی</button>
            </form></details>` : ''}
        ${supportOnly ? '<p class="muted">کارت و رسیدها از این مسیر در دسترس نیستند.</p>'
            : last4 ? `<p>کارت منتهی به <bdi>${escapeHtml(last4)}</bdi></p>
            ${holder ? `<p>به نام <bdi>${escapeHtml(holder)}</bdi></p>` : named ? `<details><summary>تکمیل نام صاحب کارت</summary>${registration}</details>` : ''}
            ${rotate && bankWorkspace ? `<button type="button" class="btn btn-primary" data-bank>تغییر کارت دریافت وجه</button>` : rotate ? `<details class="card-change"><summary>تغییر کارت دریافت وجه</summary>${registration}</details>` : ''}
            ${items.length ? items.map(item => `<button class="btn btn-ghost" type="button" data-receipt="${item.receipt}"
                data-price="${item.amount}" data-order="${item.invoice}">${Number(item.is_expired) ? 'منقضی · ' : ''}${fmtPrice(item.amount)} · <bdi>${item.invoice.slice(-8)}</bdi> ‹</button>`).join('')
                : '<p>رسیدی در انتظار بررسی نیست.</p>'}
            <button type="button" class="btn btn-ghost" data-section="transfer">به‌روزرسانی</button>`
            : registration}
        ${web ? '<button class="btn btn-ghost" type="button" data-seller-space>فروشگاه من</button>' : ''}
    </div></article>`;
}

async function reviewPhoto({ receipt, price, order }) {
    const file = await transferRequest('photo', { receipt });
    content.innerHTML = `<article class="card auth-card"><div class="card-body">
        <h2>بررسی واریز · ${fmtPrice(price)}</h2>
        <bdi class="seller-payment">${escapeHtml(order)}</bdi>
        ${file.destinationLast4 ? `<p>کارت همین سفارش با پایان <bdi>${escapeHtml(file.destinationLast4)}</bdi></p>` : ''}
        <img class="transfer-photo" alt="عکس رسید مشتری">
        ${file.expired ? `<p role="alert">مهلت سفارش گذشته است. اگر واریز انجام شده، پیش از هر اقدامی با مشتری تسویه کنید. امکان تأیید این سفارش وجود ندارد.</p>
            <details><summary>رد رسید منقضی</summary><button type="button" class="btn btn-ghost" data-reject="${receipt}" data-expired>بررسی کردم، واریزی ثبت نشده است</button></details>`
            : `<form data-transfer="approve" data-id="${receipt}">
            <p>وصول مبلغ را در حساب بانکی بررسی کنید. تأیید، سفارش را برای تحویل می‌فرستد.</p>
            <label>مبلغ واریز به تومان<input class="seller-link" dir="ltr" name="amount" inputmode="numeric" maxlength="24" required></label>
            <label>کد پیگیری بانکی<input class="seller-link" dir="ltr" name="tracking" inputmode="numeric" maxlength="32" required></label>
            <button class="btn btn-primary" type="submit">واریز را بررسی و تأیید کردم</button>
            <details><summary>رد رسید</summary><button type="button" class="btn btn-ghost" data-reject="${receipt}">رد و درخواست عکس جدید</button></details>
        </form>`}
        <button type="button" class="btn btn-ghost" data-section="transfer">بازگشت به رسیدها</button>
    </div></article>`;
    content.querySelector('.transfer-photo').src = 'data:' + file.type + ';base64,' + file.photo;
}

shell.addEventListener('change', event => {
    const input = event.target;
    if (input.matches('.receipt-picker input')) {
        input.previousElementSibling.textContent = input.files.length ? 'عکس انتخاب شد · تغییر عکس' : 'انتخاب عکس رسید';
    }
});

async function prepareReceipt(file) {
    if (!file?.size || file.size > 12582912 || !['image/png','image/jpeg','image/webp'].includes(file.type)) throw new TypeError();
    const bitmap = await createImageBitmap(file);
    const scale = Math.min(1, 1500 / Math.max(bitmap.width, bitmap.height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(bitmap.width * scale));
    canvas.height = Math.max(1, Math.round(bitmap.height * scale));
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    bitmap.close();
    for (const quality of [0.82, 0.72, 0.62]) {
        const photo = canvas.toDataURL('image/jpeg', quality).split(',')[1];
        if (photo && photo.length <= 1398104) return photo;
    }
    throw new TypeError();
}

shell.addEventListener('submit', async event => {
    const form = event.target;
    if (!form.matches('[data-transfer]')) return;
    event.preventDefault();
    if (busy) return;
    const action = form.dataset.transfer;
    const data = Object.fromEntries(new FormData(form));
    lock(true);
    signal();
    try {
        if (action === 'support') {
            const saved = await request({ support: 'direct' }, data);
            directSupport = saved.username;
            await transferInbox();
            signal(directSupport ? 'آیدی پشتیبانی ذخیره شد.' : 'آیدی پشتیبانی حذف شد.');
        } else if (action === 'upload') {
            const invoice = form.dataset.id;
            let photo;
            try {
                photo = await prepareReceipt(data.photo);
            } catch {
                const error = form.querySelector('[role=alert]');
                error.hidden = false;
                error.textContent = 'عکس باز نشد. یک تصویر واضح تا ۱۲ مگابایت انتخاب کنید.';
                form.elements.photo.focus();
                return;
            }
            // Once an upload starts, never leave the old payment controls visible.
            form.innerHTML = '<p role="status">در حال ارسال رسید…</p>';
            await request({ card: 'upload' }, { invoice, photo });
            invoiceDetails(await request({ invoiceId: invoice }));
            focusHeading();
        } else if (action === 'rotate') {
            const card = latinDigits(data.card).replace(/[ -]/g, '');
            const { command } = await transferRequest('rotate', { card, holder: data.holder.trim() });
            if (typeof command !== 'string' || !/^\/verifycard [0-9a-f]{32}$/.test(command)) throw new Error('Invalid command');
            form.reset();
            form.parentElement.innerHTML = `<summary>تأیید تغییر کارت</summary>
                <p>کارت هنوز تغییر نکرده است. تا ۵ دقیقه این دستور را فقط در گفت‌وگوی خصوصی بات اصلی بفرستید و پس از بررسی مشخصات، تغییر را تأیید کنید.</p>
                <label>دستور یک‌بارمصرف<input class="seller-link" id="verify-card" dir="ltr" readonly autocomplete="off" value="${escapeHtml(command)}"></label>
                <button class="btn btn-primary" type="button" data-copy-link="verify-card">کپی دستور</button>
                <p class="muted">پس از تأیید، وضعیت کارت را در همین صفحه به‌روز کنید.</p>`;
            content.querySelector('#verify-card').focus();
        } else {
            if (action === 'approve') {
                data.receipt = form.dataset.id;
                data.amount = latinDigits(data.amount).replace(/[,٬]/g, '');
                data.tracking = latinDigits(data.tracking);
            } else data.card = latinDigits(data.card).replace(/[ -]/g, '');
            await transferRequest(action, data);
            form.reset();
            await transferInbox();
            signal(action === 'register' ? 'کارت ثبت شد.' : 'واریز این سفارش تأیید شد.');
        }
    } catch (error) {
        if (action === 'support') {
            signal(error.status === 409 ? 'فقط نام کاربری تلگرام را وارد کنید.' : 'وضعیت ذخیره آیدی را با بارگذاری دوباره بررسی کنید.');
            return;
        }
        if (action === 'upload') {
            form.outerHTML = receiptNotice('وضعیت ارسال رسید مشخص نیست', 'دوباره واریز نکنید. ابتدا وضعیت همین سفارش را بررسی کنید.');
            const status = content.querySelector('[data-invoice-id] [role=status]');
            status?.focus();
            return;
        }
        if (action === 'rotate') {
            form.reset();
            const hint = form.querySelector('[role=alert]');
            hint.hidden = false;
            hint.textContent = error.status === 409 ? 'شماره کارت جدید و نام صاحب کارت را بررسی کنید.'
                : 'پاسخ درخواست دریافت نشد. وضعیت کارت را به‌روز کنید.';
            form.elements.card.focus();
            return;
        }
        if (action === 'register' && error.status === 409) {
            signal('شماره کارت و اطلاعات صاحب حساب را بررسی کنید. تغییر اطلاعات ثبت‌شده امکان‌پذیر نیست.');
            return;
        }
        signal(error.status === 409 ? 'ثبت نشد. اطلاعات، وضعیت رسید و مهلت سفارش را بررسی کنید.'
            : 'وضعیت را دوباره بررسی کنید. برای تکرار از همان اطلاعات استفاده کنید.');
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
// Paths and labels from YASB-Design-v3.html, web/home.
const tabs = [
    ['home', 'خانه', '<path d="M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8"></path><path d="M3 10a2 2 0 0 1 .709-1.528l7-6a2 2 0 0 1 2.582 0l7 6A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path>'],
    ['services', 'اشتراک‌ها', '<path d="M12.83 2.18a2 2 0 0 0-1.66 0L2.6 6.08a1 1 0 0 0 0 1.83l8.58 3.91a2 2 0 0 0 1.66 0l8.58-3.9a1 1 0 0 0 0-1.83z"></path><path d="M2 12a1 1 0 0 0 .58.91l8.6 3.91a2 2 0 0 0 1.65 0l8.58-3.9A1 1 0 0 0 22 12"></path><path d="M2 17a1 1 0 0 0 .58.91l8.6 3.91a2 2 0 0 0 1.65 0l8.58-3.9A1 1 0 0 0 22 17"></path>'],
    ['shop', 'خرید', '<path d="M16 10a4 4 0 0 1-8 0"></path><path d="M3.103 6.034h17.794"></path><path d="M3.4 5.467a2 2 0 0 0-.4 1.2V20a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6.667a2 2 0 0 0-.4-1.2l-2-2.667A2 2 0 0 0 17 2H7a2 2 0 0 0-1.6.8z"></path>'],
    ['account', 'حساب', '<circle cx="12" cy="8" r="5"></circle><path d="M20 21a8 8 0 0 0-16 0"></path>'],
];
nav.innerHTML = tabs.map(([route, label, paths]) =>
    `<button type="button" data-section="${route}" aria-label="${route === 'shop' ? 'خرید اشتراک' : label}">
        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85"
            stroke-linecap="round" stroke-linejoin="round">${paths}</svg>${label}</button>`).join('');
const compactNav = matchMedia('(max-width: 760px)');
function placeNavigation() {
    const focused = nav.contains(document.activeElement) && document.activeElement;
    (compactNav.matches ? shell : brandHeader.querySelector('.home-header-main')).append(nav);
    if (focused) focused.focus({ preventScroll: true });
}
placeNavigation();
compactNav.addEventListener('change', placeNavigation);
brandHeader.querySelector('[data-section]').innerHTML = icon('user');
brandHeader.querySelector('[data-retry]').innerHTML = icon('refresh');

function select(section) {
    selected = section;
    brandHeader.querySelector('.header-actions [data-section="account"]').hidden = section === 'account';
    for (const tab of nav.querySelectorAll('button')) {
        const active = tab.dataset.section === (selected === 'orders' ? 'account' : selected);
        tab.classList.toggle('is-active', active);
        if (active) tab.setAttribute('aria-current', selected === 'orders' ? 'location' : 'page');
        else tab.removeAttribute('aria-current');
    }
}

const laterKey = 'telegram.later.' + channel;
function markLater(later) {
    nav.classList.toggle('telegram-later', later);
    try {
        if (later) sessionStorage.setItem(laterKey, '1');
        else sessionStorage.removeItem(laterKey);
    } catch (_) { /* Session-only fallback lives in the navigation. */ }
}

let firstVisit = false;
function telegramOffer() {
    if (!web || !identityEnabled || !localAccount) return '';
    try {
        if (sessionStorage.getItem(laterKey)) nav.classList.add('telegram-later');
    } catch (_) { /* storage unavailable */ }
    if (nav.classList.contains('telegram-later')) return '';
    const highlight = firstVisit;
    firstVisit = false;
    return `<aside class="telegram-offer card${highlight ? ' welcome' : ''}">
        ${highlight ? '<strong>برای ورود آسان و بازیابی رمز، تلگرام را وصل کنید.</strong><p>بدون اتصال، بازیابی رمز ممکن نیست. خرید و سوابق شما محفوظ است.</p>'
            : '<p>برای بازیابی رمز، تلگرام را وصل کنید.</p>'}
        <div class="auth-actions">
            <button type="button" class="${highlight ? 'btn btn-primary' : 'account-text'}" data-connect>${icon('send')} اتصال به تلگرام</button>
            <button type="button" class="account-text" data-link-action="later">بعداً</button>
        </div></aside>`;
}

function subscriptionInbox(items) {
    const hasCode = items.some(item => item.state === 'requested');
    return `<section class="seller-list" aria-label="انتقال اشتراک">
        <h2 class="section-title">دریافت اشتراک از فروشگاه</h2>
        ${items.map((item, index) => {
            const code = escapeHtml(item.code);
            const deadline = new Date(Number(item.expiresAt) * 1000).toLocaleTimeString('fa-IR', { hour: '2-digit', minute: '2-digit' });
            const action = (op, label, style = 'ghost') => `<button type="button" class="btn btn-${style}" data-handoff="${op}" data-code="${code}">${label}</button>`;
            const expiry = item.serviceExpiry && new Date(item.serviceExpiry * 1000).toLocaleDateString('fa-IR');
            const name = `<bdi dir="ltr" class="seller-order-id">${escapeHtml(item.name)}</bdi>
                ${expiry && item.limitBytes ? `<span>آخرین اطلاعات ثبت‌شده · سقف ${Number((item.limitBytes / 1073741824).toFixed(2))} گیگابایت · انقضا ${expiry}</span>` : ''}`;
            let body;
            if (item.state === 'requested') {
                body = `<strong>کد دریافت تا ساعت ${deadline}</strong>
                    <span>این کد را فقط به مالک همین فروشگاه بدهید. سپس پیشنهاد را بررسی کنید.</span>
                    <input class="seller-link" dir="ltr" aria-label="کد دریافت" readonly value="${code}" id="invite-${index}">
                    <button class="btn btn-ghost" type="button" data-copy-link="invite-${index}">کپی کد</button>
                    ${action('decline', 'لغو کد')}`;
            } else if (item.state === 'offered') {
                body = `<strong>پیشنهاد انتقال تا ساعت ${deadline}</strong>${name}
                    <span>با پذیرش شما لینک قبلی باطل می‌شود و لینک تازه فقط به شما می‌رسد. مبلغی از شما کسر نمی‌شود.</span>
                    ${action('accept', 'انتقال این اشتراک را می‌پذیرم', 'primary')}${action('decline', 'رد پیشنهاد')}`;
            } else if (item.state === 'rotating') {
                body = `${name}<span>پذیرش ثبت شد. تا بررسی لغو لینک قبلی منتظر بمانید.</span>${action('accept', 'بررسی دوبارهٔ تحویل')}`;
            } else {
                body = `<strong>اشتراک دریافتی</strong>${name}
                    <input class="seller-link" dir="ltr" aria-label="لینک دریافتی" readonly value="${escapeHtml(item.link)}" id="received-${index}">
                    <button class="btn btn-primary" type="button" data-copy-link="received-${index}">کپی لینک</button>`;
            }
            return `<article class="card seller-order"><div class="card-body">${body}</div></article>`;
        }).join('')}
        ${hasCode ? '' : '<button type="button" class="btn btn-ghost" data-handoff="request">ساخت کد دریافت ۱۵ دقیقه‌ای</button>'}
        <button type="button" class="btn btn-ghost" data-handoff="inbox">به‌روزرسانی پیشنهادها</button>
    </section>`;
}

async function handoffAction(button) {
    const { handoff, code, source, reference } = button.dataset;
    if (handoff === 'offer' || handoff === 'cancel') {
        const value = code || button.parentElement.querySelector('input').value.trim().toLowerCase();
        if (!/^[a-f0-9]{32}$/.test(value)) return signal('کد دریافت مشتری را کامل وارد کنید.');
        await request({}, { handoff, code: value, source });
        return ownerSummary(await request({}, { ownerAction: 'status', reference }));
    }
    const result = await request({}, { handoff, code });
    content.querySelector('[data-inbox]').innerHTML = subscriptionInbox(result.items);
}

async function services(home = false, after = '') {
    select(home ? 'home' : 'services');
    const connection = home && web && localAccount && identityEnabled
        ? identityRequest('status').catch(() => null) : null;
    const page = await request({ view: 'subscriptions', ...(after ? { after } : {}) }).catch(error => {
        if (error.status === 401) throw error;
        return null;
    });
    const inbox = !home && !after && receiveTransfers
        ? await request({}, { handoff: 'inbox' }).catch(() => null) : null;
    const rows = page && (home ? page.items.slice(0, 3) : page.items.filter(item => !item.transferred || !inbox));
    const status = await connection;
    if (status?.state === 'linked') markLater(false);
    content.innerHTML = `${status?.state === 'unlinked' ? telegramOffer() : ''}${home ? homeShortcuts(supportEnabled) : ''}
        ${home && supportEnabled ? '<button type="button" class="btn btn-ghost" data-section="orders">سفارش‌های من</button>' : ''}
        <div class="section-header-row mt-md">
            <h2 class="section-title">${icon('box')} ${home ? 'اشتراک‌های اخیر' : 'اشتراک‌های من'}</h2>
            ${home ? '<button type="button" class="section-link" data-section="services">مشاهده همه</button>' : ''}
        </div>
        ${!home && !after && receiveTransfers ? `<div data-inbox>${inbox ? subscriptionInbox(inbox.items)
            : '<button class="btn btn-ghost" data-handoff="inbox">تلاش دوباره برای دریافت پیشنهادها</button>'}</div>` : ''}
        <div class="seller-list services-list mt-sm">${!page ? '<button type="button" class="btn btn-ghost" data-section="services">تلاش دوباره برای دریافت اشتراک‌ها</button>'
            : rows.length ? rows.map(item => serviceCard(item, { storefront: true })).join('') : inbox?.items.length ? '' : '<div class="empty">' + icon('globe', 'class="ico ico-xl ico-muted"') + '<p>هنوز اشتراکی تحویل نگرفته‌اید.</p></div>'}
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

function accountRow(attributes, glyph, label, style = '') {
    const symbol = glyph === 'lock'
        ? '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round">'
            + '<rect x="4" y="10" width="16" height="11" rx="3"/><path d="M7 10V7a5 5 0 0 1 10 0v3M12 14v3"/></svg>'
        : icon(glyph);
    return `<button type="button" class="profile-row ${style}" ${attributes}>
        <span class="profile-icon" aria-hidden="true">${symbol}</span>
        <span>${label}</span>${icon('chevronLeft', 'class="ico profile-arrow" aria-hidden="true"')}</button>`;
}

async function account() {
    const optional = async promise => promise.catch(error => {
        if (error.status === 401) throw error;
        return null;
    });
    const [points, connection, reminder, seller] = await Promise.all([
        shell.hasAttribute('data-points') ? optional(request({ view: 'loyalty' })) : null,
        identityEnabled ? optional(identityRequest(web ? 'resume' : 'telegram-status')) : null,
        web && identityEnabled ? optional(identityRequest('reminder')) : null,
        web && localAccount && sellerEnabled ? optional(request({ session: 'seller' }, {})) : null,
    ]);
    select('account');
    if (connection?.state === 'pending') return waitForTelegram(connection);
    // The return route is only needed while switching to the bot. A later
    // refresh or login should open the shop.
    if (web && connection && location.hash === '#/account') {
        history.replaceState(history.state, '', location.pathname + location.search);
    }
    linkRequest = null;
    const receiptCount = ownerReceipts ?? seller?.pendingReceipts ?? seller?.setup?.pendingReceipts;
    const linked = connection?.state === 'linked';
    if (linked) markLater(false);
    const name = web ? sessionUsername || connection?.username : telegram?.initDataUnsafe?.user?.first_name;
    const title = name ? `<bdi>${escapeHtml(name)}</bdi>` : 'حساب من';
    const connectionRow = !identityEnabled ? '' : !connection
        ? accountRow('data-section="account"', 'refresh', 'بررسی دوبارهٔ اتصال')
        : linked
            ? `<div class="profile-connected" data-linked>${icon('checkCircle')}<span>${web ? 'تلگرام متصل است' : 'وب متصل است'}</span>
                <button type="button" class="account-text" data-link-action="${web ? 'disconnect' : 'telegram-disconnect'}">قطع اتصال</button></div>
                ${web && localAccount ? `<p class="connection-note">${connection.authEnabled
                    ? 'ورود و بازیابی رمز با تلگرام در این فروشگاه فعال است.'
                    : 'فقط سوابق مشترک‌اند. برای فعال‌سازی ورود و بازیابی رمز، اتصال را قطع و دوباره برقرار کنید.'}</p>` : ''}`
            : web ? accountRow('data-connect', 'send', 'اتصال به تلگرام', 'profile-telegram') : '';
    content.innerHTML = `<section class="profile-panel">
        <div class="profile-heading"><span class="profile-avatar" aria-hidden="true">${name ? escapeHtml(Array.from(name)[0].toUpperCase()) : icon('user')}</span>
            <h2>${title}</h2></div>
        ${points ? `<button type="button" class="profile-points" data-points-before="" aria-label="تاریخچهٔ امتیازها">
            ${icon('star')}<strong>${escapeHtml(points.balancePoints)} امتیاز</strong><span>تاریخچه</span>${icon('chevronLeft')}</button>`
            : shell.hasAttribute('data-points') ? '<p>امتیازها در دسترس نیست.</p>' : ''}
        ${reminder?.state === 'due' ? '<p role="status">یادآوری اتصال به تلگرام</p>' : ''}
        <div class="card profile-group">
            ${accountRow('data-section="orders"', 'fileText', 'سفارش‌های من')}
            ${seller ? accountRow('data-seller-space', 'cart', seller.state === 'agent-member' ? 'نمایندگی من'
                : seller.state === 'agent-eligible' || seller.state === 'agent-link' ? 'درخواست نمایندگی'
                : seller.state === 'draft' ? 'فروشگاه من'
                : seller.state === 'eligible' ? 'شروع فروشندگی' : 'پیگیری درخواست') : ''}
            ${seller?.wholesaleBound || seller?.membership?.wholesaleBound ? accountRow('data-section="wholesale"', 'wallet', 'صورتحساب عمده') : ''}
            ${managePlans ? planEntry : ''}
            ${gatewaySupport && !gatewayCards ? accountRow('data-section="transfer"', 'phone', 'تنظیم پشتیبانی تلگرام') : ''}
            ${ownerReceipts !== null || receiptCount
                ? accountRow('data-section="transfer"', 'bell', 'رسیدهای کارت‌به‌کارت' + ((receiptCount)
                    ? ' (' + receiptCount + ')' : '')) : ''}
            ${connectionRow}
            ${web && localAccount && connection?.state === 'unlinked'
                ? '<p class="connection-note">با اتصال، سوابق مشترک می‌شوند و اجازهٔ ورود و بازیابی رمز همین فروشگاه را به تلگرام می‌دهید.</p>' : ''}
            ${reminder?.state === 'scheduled' ? accountRow('data-link-action="dismiss"', 'bell', 'لغو یادآوری') : ''}
            ${canMigrate ? accountRow('data-auth="migrate"', 'user', 'انتخاب نام و رمز') : ''}
            ${localAccount ? accountRow('data-auth="change"', 'lock', 'تغییر رمز') : ''}
            ${contactButton()}
            ${supportEnabled ? accountRow('data-section="tickets"', 'phone', 'پشتیبانی') : ''}
            ${!web ? accountRow('data-section="campaigns"', 'bell', 'پیام‌های فروشگاه') : ''}
        </div>
        ${web ? `<div class="card profile-group">
            ${localAccount ? accountRow('data-session="end-all"', 'mobileDevice', 'خروج از همهٔ دستگاه‌ها') : ''}
            ${accountRow('data-session="end"', 'power', 'خروج', 'profile-exit')}</div>` : ''}
    </section>`;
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

function receiptNotice(title, message) {
    return `<div class="seller-payment receipt-note" role="status" tabindex="-1">
        ${icon('clock')}<strong>${title}</strong><p>${message}</p></div>`;
}

function paymentDetails(invoice) {
    if (invoice.paymentMethod === 'manual_card') {
        const late = invoice.status === 'expired';
        const rejected = invoice.receiptState === 'rejected';
        if (invoice.receiptState && !rejected) {
            return receiptNotice('در حال بررسی واریز هستیم', 'رسید در انتظار تأیید نماینده است. دوباره واریز نکنید.');
        }
        if (late && invoice.allowLateReceipt !== true) {
            return receiptNotice('مهلت پرداخت تمام شد', 'دوباره واریز نکنید. اگر پرداخت کرده‌اید با شمارهٔ همین سفارش پیگیری کنید.');
        }
        if (!late && invoice.status !== 'awaiting_payment') return '';
        if (gatewayCards === false) return receiptNotice('ارسال رسید از این مسیر فعال نیست', 'واریز نکنید و با نماینده تماس بگیرید.');
        const blocked = late || rejected || invoice.paymentBlocked;
        if (!blocked && !invoice.transferCard) return receiptNotice('کارت ثبت نشده است', 'واریز نکنید و با نماینده تماس بگیرید.');
        const title = rejected ? 'اصلاح رسید' : late ? 'پیگیری واریز قبلی' : 'کارت‌به‌کارت (تأیید دستی)';
        const message = rejected ? 'رسید رد شد. دوباره واریز نکنید. عکس واضح‌تری از همان واریز بفرستید.'
            : late ? 'مهلت پرداخت تمام شد. دوباره واریز نکنید. اگر قبلاً پرداخت کرده‌اید، عکس رسید همان واریز را برای بررسی بفرستید.'
            : 'واریز نکنید. اگر قبلاً پرداخت کرده‌اید، رسید را در همین سفارش بفرستید.';
        return `<form class="seller-payment receipt-note" data-transfer="upload" data-id="${escapeHtml(invoice.invoiceId)}">
            ${blocked ? icon('alert') : ''}<strong>${title}</strong>
            ${blocked ? `<p>${message}</p>` : `<bdi dir="ltr" class="transfer-number">${invoice.transferCard.match(/.{4}/g).join(' ')}</bdi>
            ${invoice.transferHolder ? `<p>به نام <bdi>${escapeHtml(invoice.transferHolder)}</bdi></p>
            <p>نام را پیش از واریز در برنامه بانک تطبیق دهید.</p>` : ''}
            ${invoice.transferAmountToman ? `<button type="button" class="btn btn-ghost" data-transfer-copy="${escapeHtml(invoice.transferCard)}">کپی شماره کارت</button>
            <button type="button" class="btn btn-ghost" data-transfer-copy="${escapeHtml(invoice.transferAmountToman)}">کپی مبلغ به تومان</button>` : ''}`}
            <label class="receipt-picker"><span>انتخاب عکس رسید</span><input type="file" name="photo" accept="image/png,image/jpeg,image/webp" aria-label="عکس رسید" required></label>
            <p role="alert" hidden></p>
            <button class="btn btn-primary" type="submit">ارسال رسید</button></form>`;
    }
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
    const status = invoice.receiptState === 'pending' ? 'رسید دریافت شد'
        : invoice.receiptState === 'rejected' ? 'رسید نیاز به بررسی دارد'
        : invoice.renewalOf && invoice.status === 'delivered' ? 'تمدید انجام شد' : statusLabels[invoice.status];
    content.innerHTML = `<article class="card seller-order" data-invoice-id="${escapeHtml(invoice.invoiceId)}">
        <div class="card-body">
            <h2>${created ? 'سفارش ثبت شد' : 'جزئیات سفارش'}</h2>
            <p>${invoice.refund ? 'اشتراک تحویل شده است' : (status ?? 'نیازمند بررسی')}</p>
            ${invoice.refund ? `<dl class="seller-refund">
                <dt>مبلغ سفارش</dt><dd>${fmtPrice(invoice.finalPrice)}</dd>
                <dt>${refundLabel(invoice.refund)}</dt><dd>${fmtPrice(invoice.refund.amountToman)}</dd>
            </dl>` : `<p><strong>${fmtPrice(invoice.finalPrice)}</strong></p>`}
            ${paymentDetails(invoice)}
            ${directSupport !== null ? `<label class="form-row">شمارهٔ سفارش<input id="order-number" dir="ltr" readonly value="${escapeHtml(invoice.invoiceId)}"></label>
                <button type="button" class="btn btn-ghost" data-copy-link="order-number">کپی شماره سفارش</button>${contactButton()}`
                : `<p class="muted">شمارهٔ سفارش <bdi class="seller-order-id">${escapeHtml(invoice.invoiceId)}</bdi></p>`}
            ${link ? `<label>لینک اشتراک <input dir="ltr" class="seller-link" readonly value="${escapeHtml(link)}"></label>
                <button type="button" class="btn btn-primary" data-copy-link>کپی لینک اشتراک</button>` : ''}
            ${link ? '<details class="seller-guide"><summary>راهنمای اتصال</summary><div data-connection-guide></div></details>' : ''}
            ${supportEnabled ? `<button type="button" class="btn btn-ghost" data-new-ticket="${escapeHtml(invoice.invoiceId)}">پشتیبانی این سفارش</button>` : ''}
            ${renewal ? `<button type="button" class="btn btn-ghost"
                data-refresh-service="${escapeHtml(invoice.invoiceId)}">به‌روزرسانی مصرف و وضعیت</button>
                <button type="button" class="btn btn-ghost" data-renew="${escapeHtml(invoice.invoiceId)}" data-renew-days="${Number(renewal.durationDays)}" data-renew-offer="${escapeHtml(renewal.offer)}" data-renew-price="${renewal.finalPrice}">
                تمدید ${Number(renewal.durationDays).toLocaleString('fa-IR')} روزه · ${fmtPrice(renewal.finalPrice)}</button>` : ''}
            <button type="button" class="btn btn-ghost" data-invoice="${escapeHtml(invoice.invoiceId)}">بررسی وضعیت سفارش</button>
        </div></article>`;
    const guide = content.querySelector('.seller-guide');
    if (guide) guide.ontoggle = () => {
        if (guide.open) void renderConnectionGuide(guide.querySelector('[data-connection-guide]'), request);
    };
}

async function orders(after) {
    const recent = ownerPurchase && !after ? await request({}, { ownerAction: 'recent' }) : [];
    const result = await request({ export: 'invoices', ...(after ? { after } : {}) }).catch(error => {
        if (!recent.length || error.status !== 400) throw error;
        return { invoices: [] };
    });
    select('orders');
    content.innerHTML = `<h2>سفارش‌های من</h2>
        ${recent.map(id => `<button type="button" class="plan" data-owner-action="status" data-reference="${escapeHtml(id)}">
            دریافت ادمین <bdi class="seller-order-id">${escapeHtml(id.slice(0, 10))}</bdi></button>`).join('')}
        ${result.invoices.length ? `<div class="seller-list">${result.invoices.map(invoice => `
        <button type="button" class="plan" data-invoice="${escapeHtml(invoice.invoiceId)}">
            <span class="plan-info"><span class="plan-title">${invoice.refund ? refundLabel(invoice.refund) : (invoice.renewalOf && invoice.status === 'delivered'
                    ? 'تمدید انجام شد' : (statusLabels[invoice.status] ?? 'نیازمند بررسی'))}</span>
                <bdi class="seller-order-id muted">${escapeHtml(invoice.invoiceId)}</bdi></span>
            <span class="plan-price"><span class="amt">${fmtPrice(invoice.finalPrice)}</span></span>
        </button>`).join('')}</div>` : recent.length ? '' : '<p class="muted">هنوز سفارشی ثبت نکرده‌اید.</p>'}
        ${result.next ? `<button type="button" class="btn btn-ghost mt-md" data-after="${escapeHtml(result.next)}">سفارش‌های قدیمی‌تر</button>` : ''}`;
}

let localAccount = false;
let canMigrate = false;
let gatewayAvailable = false;
let legacyAvailable = false;
function passwordField(name, label, fresh, canReset = false) {
    return `<div class="auth-field"><div class="auth-actions"><label for="auth-${name}">${label}</label>
        ${canReset ? '<button type="button" class="account-text" data-tg-start="reset">بازیابی رمز</button>' : ''}</div>
        <div class="secret-field"><input class="seller-link" id="auth-${name}" name="${name}" dir="ltr"
            aria-describedby="error-${name}" type="password" autocomplete="${fresh ? 'new' : 'current'}-password" required>
        <button type="button" class="secret-eye" data-reveal="${name}" aria-label="نمایش رمز" aria-pressed="false" aria-controls="auth-${name}">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true">
                <path d="M2 12Q12 -3 22 12Q12 27 2 12Z"/><circle cx="12" cy="12" r="3.25"/><path class="eye-slash" d="M3 3l18 18"/>
            </svg></button></div>
        <small id="error-${name}" role="alert" hidden></small></div>`;
}

function fieldError(input, message) {
    const hint = input.form.querySelector('#error-' + input.name);
    if (!hint) return;
    hint.textContent = message;
    hint.hidden = !message;
    input.setAttribute('aria-invalid', String(Boolean(message)));
}

function validateField(input, submit) {
    const { name, value } = input;
    let message = '';
    if (!value) {
        if (submit) message = 'این فیلد ضروری است.';
    } else if (name === 'username') {
        if (/[^A-Za-z0-9_]/.test(value)) message = 'فقط حروف و اعداد انگلیسی و _';
        else if (value.length < 3 || value.length > 32) message = '۳ تا ۳۲ نویسه وارد کنید.';
    } else if (name === 'password' || name === 'replacement') {
        const length = Array.from(value).length;
        if (length < 6) message = 'حداقل ۶ نویسه وارد کنید.';
        else if (length > 128) message = 'حداکثر ۱۲۸ نویسه وارد کنید.';
    }
    fieldError(input, message);
    return !message;
}

function validForm(form) {
    const invalid = [...form.querySelectorAll('input')].filter(input => !validateField(input, true));
    invalid[0]?.focus();
    return !invalid.length;
}

shell.addEventListener('focusout', event => {
    if (event.target.matches('.auth-field input')) validateField(event.target, false);
});
shell.addEventListener('input', event => {
    const input = event.target;
    if (!input.matches('.auth-field input')) return;
    signal();
    if (input.getAttribute('aria-invalid') === 'true'
        || (input.name === 'username' && (/[^A-Za-z0-9_]/.test(input.value) || input.value.length > 32))
        || (['password', 'replacement'].includes(input.name) && Array.from(input.value).length > 128)) {
        validateField(input, false);
    }
});

function credentials(action = 'login') {
    const labels = { migrate: 'انتخاب نام و رمز', login: 'ورود', register: 'ساخت حساب', 'tg-reset': 'تعیین رمز جدید', change: 'تغییر رمز' };
    const reset = action === 'tg-reset';
    const fresh = ['register', 'migrate', 'tg-reset'].includes(action);
    const back = reset ? 'data-tg-cancel' : ['change', 'migrate'].includes(action) ? 'data-section="account"' : 'data-auth="login"';
    content.innerHTML = `<article class="card seller-order auth-card"><form class="card-body" data-login="${action}" novalidate>
        <h2>${labels[action]}</h2>
        ${reset || action === 'change' ? '<p>رمز فقط برای همین فروشگاه تغییر می‌کند. پس از تغییر، دوباره وارد شوید.</p>' : `<div class="auth-field"><label for="auth-username">نام کاربری</label>
            <input id="auth-username" class="seller-link" dir="ltr" name="username" autocomplete="username" autocapitalize="none"
                spellcheck="false" aria-describedby="error-username" required>
            <small id="error-username" role="alert" hidden></small></div>`}
        ${passwordField('password', reset ? 'رمز جدید' : action === 'change' ? 'رمز فعلی' : 'رمز عبور', fresh, action === 'login' && telegramAvailable)}
        ${action === 'change' ? passwordField('replacement', 'رمز جدید', true) : ''}
        <button type="submit" class="btn btn-primary">${labels[action]}</button>
        ${action === 'login' ? `${telegramAvailable ? `<button type="button" class="btn btn-ghost" data-tg-start="login">${icon('send')} ورود با تلگرام</button>` : ''}
            <button type="button" class="account-text" data-auth="register">ساخت حساب</button>
            ${gatewayAvailable ? '<button type="button" class="account-text" data-session="start">ورود از درگاه حساب قبلی</button>' : ''}
            ${legacyAvailable ? '<button type="button" class="account-text" data-auth="legacy">ورود حساب قبلی</button>' : ''}`
            : `<button type="button" class="account-text" ${back}>${action === 'register' ? 'ورود به حساب' : 'بازگشت'}</button>`}
    </form></article>`;
}

function loginForm(verify = false) {
    content.innerHTML = `<article class="card seller-order"><form class="card-body" data-login="${verify ? 'verify' : 'send'}">
        <h2>${verify ? 'بررسی ایمیل' : 'ورود یا ایجاد حساب'}</h2>
        ${verify ? `<p>کد ایمیل را وارد کنید.</p>
            <label>کد تأیید<input class="seller-link" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required></label>
            <button type="submit" class="btn btn-primary">تأیید و ورود</button>
            <button type="button" class="btn btn-ghost" data-retry>تغییر ایمیل یا دریافت دوباره</button>`
            : `
            <label>ایمیل<input class="seller-link" type="email" name="email" autocomplete="email" maxlength="254" required></label>
            <button type="submit" class="btn btn-primary">دریافت کد</button>`}
    </form></article>`;
    if (verify) content.querySelector('input').focus();
}

shell.addEventListener('submit', async event => {
    if (!event.target.matches('[data-login]')) return;
    event.preventDefault();
    if (busy) return;
    if (event.target.noValidate && !validForm(event.target)) return;
    const session = event.target.dataset.login;
    const values = Object.fromEntries(new FormData(event.target));
    if (session === 'verify' && values.code) values.code = values.code.replace(/[۰-۹٠-٩]/g, digit => String(digit.charCodeAt(0) & 15));
    lock(true);
    signal();
    try {
        if (session === 'tg-reset') {
            if (!linkRequest?.approved) return returnToLogin('درخواست معتبر نیست.');
            Object.assign(values, proof(linkRequest));
        }
        const result = await request({ session }, values);
        if (session === 'tg-reset') {
            if (result?.authenticated !== false) return boot();
            resetSession(true);
            return returnToLogin('رمز تغییر کرد. دوباره وارد شوید.');
        }
        if (session === 'register' || session === 'migrate') {
            resetSession(true);
            const home = new URL(location.href);
            if (!home.hash.startsWith('#shop/')) home.hash = '';
            home.searchParams.delete('section');
            history.replaceState(history.state, '', home);
            firstVisit = true;
            await boot();
            return;
        }
        if (session === 'send') loginForm(true);
        else {
            resetSession(true);
            await boot();
            if (session === 'change') signal('رمز تغییر کرد. دوباره وارد شوید.');
        }
    } catch (error) {
        if (session === 'tg-reset' && [401, 403, 409, 410].includes(error.status)) {
            return returnToLogin('درخواست معتبر نیست. بازیابی رمز را دوباره شروع کنید.');
        }
        if (error.status === 409 && ['register', 'migrate'].includes(session)) {
            const field = event.target.elements.username;
            fieldError(field, 'این نام کاربری در دسترس نیست.');
            field.focus();
            return;
        }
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
function ownerSummary(order) {
    const plan = offers?.find(item => item.offer === order.offer);
    const states = { delivered: 'تحویل شد', queued: 'در صف', pending: 'در حال پیگیری' };
    const links = order.items.filter(item => item.link);
    content.innerHTML = `<article class="card seller-order"><div class="card-body">
        <h2>${order.renewal ? (order.confirmed ? 'تمدید ادمین' : 'پیش‌فاکتور تمدید') : (order.confirmed ? 'دریافت ادمین' : 'پیش‌فاکتور')}</h2>
        ${order.renewal ? '<span>فقط زمان تمدید می‌شود. مصرف حجم صفر نمی‌شود.</span>' : ''}
        <strong>${escapeHtml(plan?.label || order.offer)} · ${order.quantity} اشتراک</strong>
        <span>${order.durationDays} روز · ${Number((order.dataLimitBytes / 1073741824).toFixed(2))} گیگابایت</span>
        <span>فروش هر اشتراک ${fmtPrice(order.unitPrice)} · هزینهٔ شما ${fmtPrice(order.unitCost)}</span>
        ${order.confirmed ? `<strong>تحویل‌شده ${order.delivered} از ${order.quantity}</strong>
            <span class="muted">جمع مبالغ فقط برای اشتراک‌های تحویل‌شده است.</span>` : ''}
        <strong>جمع فروش ${fmtPrice(order.sale)} · هزینه ${fmtPrice(order.cost)} · سود ${fmtPrice(order.profit)}</strong>
        <div class="seller-list">${order.items.map((item, index) => `<div class="card-body">
            <bdi dir="ltr" class="seller-order-id">${escapeHtml(item.name)}</bdi>
            ${order.confirmed ? `<span>${states[item.state]}</span>` : ''}
            ${item.state === 'delivered' ? `<span>فروش ${fmtPrice(item.sale)} · هزینه ${fmtPrice(item.cost)} · سود ${fmtPrice(item.profit)}</span>` : ''}
            ${item.transferable ? `<details><summary>انتقال به مشتری</summary>
                <p>کد موقت را از بخش اشتراک‌های مشتری بگیرید. پس از پذیرش او، لینک و دسترسی قبلی شما قطع می‌شود.</p>
                <input class="seller-link" dir="ltr" aria-label="کد دریافت مشتری" placeholder="کد دریافت مشتری" maxlength="32" autocomplete="off">
                <button type="button" class="btn btn-ghost" data-handoff="offer" data-source="${escapeHtml(item.source)}" data-reference="${escapeHtml(order.reference)}">پیشنهاد انتقال</button>
            </details>` : ''}
            ${item.cancelCode ? `<span>منتظر پاسخ مشتری</span><button type="button" class="btn btn-ghost" data-handoff="cancel" data-code="${escapeHtml(item.cancelCode)}" data-reference="${escapeHtml(order.reference)}">لغو پیشنهاد</button>` : ''}
            ${item.transfer === 'rotating' ? '<span>در حال بررسی لغو لینک قبلی</span>' : ''}
            ${item.transfer === 'received' ? '<span>به مشتری منتقل شد</span>' : ''}
            ${item.link ? `<input readonly class="seller-link" dir="ltr" id="link-${index}" aria-label="لینک ${escapeHtml(item.name)}" value="${escapeHtml(item.link)}">
                <button type="button" class="btn btn-ghost" data-copy-link="link-${index}">کپی لینک</button>
                <button type="button" class="btn btn-ghost" data-owner-action="qr" data-index="${index}" data-reference="${escapeHtml(order.reference)}">نمایش QR</button>
                <canvas hidden aria-label="QR ${escapeHtml(item.name)}"></canvas>
                ${item.renewable && order.quantity > 1 ? `<button type="button" class="btn btn-ghost" data-owner-action="renew" data-index="${index}" data-reference="${escapeHtml(order.reference)}">تمدید همین اشتراک</button>` : ''}` : ''}
        </div>`).join('')}</div>
        ${links.length ? `<textarea readonly class="seller-link" id="link-all" dir="ltr" aria-label="لینک‌های تحویل‌شده">${links.map(item => escapeHtml(item.link)).join('\n')}</textarea>
            <button type="button" class="btn btn-ghost" data-copy-link="link-all">کپی همهٔ لینک‌ها</button>
            <button type="button" class="btn btn-ghost" data-owner-action="txt">دریافت فایل TXT</button>` : ''}
        ${order.confirmed && order.items.every(item => item.renewable) ? `<button type="button" class="btn btn-primary" data-owner-action="renew" data-reference="${escapeHtml(order.reference)}">${order.quantity > 1 ? 'تمدید همه' : 'تمدید اشتراک'}</button>` : ''}
        ${order.confirmed ? '' : '<span>با تأیید، هزینه از اعتبار عمده رزرو می‌شود. نیازی به واریز یا رسید نیست.</span>'}
        <button type="button" class="btn btn-primary" data-owner-action="${order.confirmed ? 'status' : 'confirm'}"
            data-reference="${escapeHtml(order.reference)}">${order.confirmed ? 'به‌روزرسانی وضعیت' : (order.renewal ? 'تأیید تمدید' : 'دریافت ادمین')}</button>
        <button type="button" class="btn btn-ghost" data-section="orders">سفارش‌های من</button>
        <button type="button" class="btn btn-ghost" data-section="shop">بازگشت به پلن‌ها</button>
    </div></article>`;
}

async function ownerCheckout(button) {
    const { ownerAction, reference, index } = button.dataset;
    if (ownerAction === 'txt') {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([document.getElementById('link-all').value], { type: 'text/plain' }));
        a.download = 'subscriptions.txt';
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href), 30000);
        return;
    }
    if (ownerAction === 'qr') {
        const canvas = button.nextElementSibling;
        if (!canvas.hidden) {
            canvas.hidden = true;
            button.textContent = 'نمایش QR';
            return;
        }
        const { matrix } = await request({}, { ownerAction, reference, index: Number(index) });
        const rows = matrix.split('\n');
        canvas.width = canvas.height = (rows.length + 8) * 6;
        canvas.style.maxWidth = '100%';
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.fillStyle = '#000';
        rows.forEach((row, y) => [...row].forEach((cell, x) => {
            if (cell === '1') ctx.fillRect((x + 4) * 6, (y + 4) * 6, 6, 6);
        }));
        canvas.hidden = false;
        button.textContent = 'بستن QR';
        return;
    }
    if (ownerAction === 'renew' && index !== undefined) {
        return ownerSummary(await request({}, { ownerAction, reference, index: Number(index) }));
    }
    if (ownerAction !== 'quote') return ownerSummary(await request({}, { ownerAction, reference }));
    const base = content.querySelector('[name="base"]').value.trim().toLowerCase();
    const quantity = Number(content.querySelector('[name="quantity"]').value || '1');
    if (!/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(base) || !Number.isSafeInteger(quantity) || quantity < 1) {
        return signal('نام را با حروف انگلیسی، عدد و خط تیره و تعداد را با عدد صحیح مثبت وارد کنید.');
    }
    const offer = pendingReview.plan.offer;
    const [key, requestReference] = remember('owner:' + JSON.stringify([offer, base, quantity]));
    try {
        const order = await request({}, { ownerAction, requestReference, offer, base, quantity });
        forget(key);
        ownerSummary(order);
    } catch (error) {
        // An expired preview cannot be reused. Keep the key if the response was lost.
        if (error.status === 409) forget(key);
        throw error;
    }
}

function review(plan, renewalOf = null) {
    pendingReview = { plan, renewalOf };
    content.innerHTML = `<article class="card seller-order"><div class="card-body">
        <h2>${renewalOf ? 'مرور تمدید' : 'مرور سفارش'}</h2>
        <strong>${escapeHtml(plan.label)}</strong>
        ${renewalOf ? `<bdi class="seller-order-id">${escapeHtml(renewalOf)}</bdi>` : ''}
        <p>مبلغ قابل پرداخت ${fmtPrice(plan.finalPrice)}</p>
        ${ownerPurchase && plan.ownerPurchase && !renewalOf ? `<div class="seller-list">
            <label>نام اشتراک<input class="seller-link" name="base" dir="ltr" maxlength="64" placeholder="office" autocomplete="off"></label>
            <label>تعداد اشتراک<input class="seller-link" name="quantity" dir="ltr" type="number" inputmode="numeric" min="1" value="1"></label>
            <span class="muted">برای دریافت از اعتبار عمده، ابتدا نام‌های نهایی و هزینه را بررسی کنید.</span>
            <button type="button" class="btn btn-primary" data-owner-action="quote">پیش‌فاکتور دریافت ادمین</button>
        </div>` : ''}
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
            if (error.status === 409 && !renewalOf && !error.paymentUnavailable) {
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
    if (!button || busy || (button.form && button.type === 'submit')) return;
    const ownerRoute = bankWorkspace && button.hasAttribute('data-bank') ? 'owner/bank' :
        policyWorkspace && button.hasAttribute('data-policy') ? 'owner/localPolicy' :
        creditWorkspace && button.hasAttribute('data-credit-workspace') ? 'owner/creditHub' : null;
    if (ownerRoute) {
        const url = new URL(location.href);
        url.searchParams.delete('legacy');
        url.searchParams.set('ui','design');
        url.searchParams.set('workspace',ownerRoute);
        return location.assign(url.href);
    }
    if (managePlans && button.dataset.plan) {
        const item = planState?.items[button.dataset.index];
        const action = button.dataset.plan;
        if (action === 'new' || action === 'edit') return planEditor(item);
        return planRequest(action, item?.id);
    }
    const route = shortcut?.getAttribute('href').slice(2);
    const section = route === 'buy' ? 'shop' : route || button.dataset.section;
    const { offer, invoice, after, retry, copyLink, session, renew, renewOffer, renewPrice, linkAction,
        campaignChoice, campaignRevision } = button.dataset;
    const ticketAction = supportEnabled && (section === 'tickets' || file || button.matches('[data-thread],[data-new-ticket],[data-close-ticket],[data-ticket-page]'));
    const setup = content.querySelector('[data-setup-step]');
    if (setup && section) {
        lock(true);
        try {
            if (!await setup.flushSetup()) return;
        } finally {
            lock(false);
        }
    }
    if (section && web && shell.dataset.privateShop) {
        delete shell.dataset.privateShop;
        history.replaceState(history.state, '', new URL('../shop/' + channel, location.href));
    }
    if (button.dataset.auth) {
        signal();
        return button.dataset.auth === 'legacy' ? loginForm() : credentials(button.dataset.auth);
    }
    if (button.dataset.tgStart || button.dataset.tgRetry) return connectTelegram(undefined, button.dataset.tgStart || button.dataset.tgRetry);
    if (button.hasAttribute('data-tg-cancel')) return cancelAuth();
    if (button.hasAttribute('data-connect')) return connectTelegram();
    if (button.hasAttribute('data-reveal')) {
        const input = button.form.elements[button.dataset.reveal];
        const reveal = input.type === 'password';
        input.type = reveal ? 'text' : 'password';
        button.setAttribute('aria-pressed', String(reveal));
        button.setAttribute('aria-label', reveal ? 'پنهان کردن رمز' : 'نمایش رمز');
        return;
    }
    if (retry !== undefined) return boot();
    signal();
    lock(true);
    let focus = false;
    try {
        if (button.dataset.handoff) {
            await handoffAction(button);
        } else if (button.hasAttribute('data-seller-space')) {
            await sellerEnrollment({ content, request, passwordField, signal, lock, focusHeading }).open();
        } else if (button.dataset.receipt) {
            await reviewPhoto(button.dataset);
        } else if (button.dataset.reject) {
            await transferRequest('reject', { receipt: button.dataset.reject });
            await transferInbox();
            signal(button.hasAttribute('data-expired') ? 'رسید منقضی رد شد.' : 'رسید رد شد. مشتری می‌تواند عکس جدید بفرستد.');
        } else if (section === 'transfer') {
            await transferInbox();
        } else if (section === 'wholesale') {
            const credit = await request({ session: 'seller-credit' }, {});
            const toman = amount => new Intl.NumberFormat('fa-IR').format(amount) + ' تومان';
            content.innerHTML = `<article class="card"><div class="card-body">
                <h2>صورتحساب عمده</h2>
                ${credit.suspended ? '<p>اعتبار عمده تعلیق شده است.</p>' : ''}
                <dl><dt>ماندهٔ اعتبار عمده</dt><dd>${toman(credit.availableToman)}</dd>
                    <dt>رزروشده برای سفارش‌ها</dt><dd>${toman(credit.reservedToman)}</dd>
                    <dt>بدهی عمده</dt><dd>${toman(credit.outstandingToman)}</dd></dl>
                <button class="btn btn-ghost" type="button" data-seller-space>فروشگاه من</button>
                <button class="btn btn-ghost" type="button" data-section="account">حساب شخصی</button>
                </div></article>`;
        } else if (ticketAction) {
            await support.open(button.dataset);
        } else if (linkAction) {
            const result = await identityRequest(linkAction, {
                ...(linkAction === 'cancel' ? { challenge: linkRequest?.challenge } : {}),
                ...(['confirm', 'telegram-disconnect'].includes(linkAction) ? { approved: true } : {}),
            });
            if (linkAction === 'later') {
                markLater(true);
                button.closest('.telegram-offer')?.remove();
                return;
            }
            if (linkAction === 'confirm' && result.state === 'approved') {
                identityCard('<p>تأیید شد. به فروشگاه برگردید.</p>');
            } else {
                stopChecking();
                if (linkAction === 'disconnect') markLater(false);
                await account();
                if (linkAction === 'dismiss') signal('یادآوری لغو شد.');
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
        else if (ownerPurchase && button.dataset.ownerAction) await ownerCheckout(button);
        else if (offer !== undefined) review(offers[Number(offer)]);
        else if (button.dataset.confirmOffer !== undefined) await checkout(pendingReview.plan, pendingReview.renewalOf);
        else if (renew) review({ offer: renewOffer, finalPrice: Number(renewPrice), label: `تمدید ${Number(button.dataset.renewDays).toLocaleString('fa-IR')} روزه` }, renew);
        else if (invoice) invoiceDetails(await request({ invoiceId: invoice }));
        else if (button.dataset.transferCopy) {
            try {
                await navigator.clipboard.writeText(button.dataset.transferCopy);
                signal('کپی شد.');
            } catch {
                signal('دسترسی به کلیپ‌بورد ممکن نیست. مقدار را دستی کپی کنید.');
            }
        }
        else if (copyLink !== undefined) {
            const input = copyLink ? document.getElementById(copyLink) : content.querySelector('.seller-link');
            input.select();
            try {
                await navigator.clipboard.writeText(input.value);
                signal(copyLink === 'verify-card' ? 'دستور کپی شد.' : copyLink === 'order-number' ? 'شماره سفارش کپی شد.' : copyLink.startsWith('invite-') ? 'کد دریافت کپی شد.' : 'لینک اشتراک کپی شد.');
            } catch (_) {
                input.focus();
                signal(copyLink === 'verify-card' ? 'دستور را دستی کپی کنید.' : copyLink === 'order-number' ? 'شماره سفارش را کپی کنید.' : 'لینک انتخاب شد. آن را کپی کنید.');
            }
        }
        focus = copyLink === undefined && !button.dataset.transferCopy && !file;
    } catch (error) {
        if (error.paymentUnavailable) {
            signal('پرداخت این سفارش فعلاً ممکن نیست. واریز نکنید و با نماینده تماس بگیرید.');
        } else if (button.dataset.handoff && error.status !== 401) {
            signal(error.status === 409 ? 'کد یا پیشنهاد معتبر نیست. وضعیت اشتراک را به‌روز کنید.'
                : 'تحویل تأیید نشد. پیشنهادها را به‌روز کنید و وضعیت را دوباره بررسی کنید.');
        } else if (button.dataset.ownerAction && error.status !== 401) {
            signal(error.status === 409 ? 'اعتبار عمده و اعتبار زمانی پیش‌فاکتور را بررسی کنید.'
                : 'پاسخ سفارش دریافت نشد. دوباره همین درخواست را بفرستید یا سفارش‌های من را بررسی کنید.');
        } else if (campaignChoice !== undefined || section === 'campaigns') {
            signal('تنظیم پیام‌ها ذخیره نشد. دوباره بخش پیام‌های فروشگاه را باز کنید.');
        } else if (linkAction || section === 'identity') {
            signal('اتصال ممکن نشد. دوباره امتحان کنید.');
        } else if (web && error.status === 401 && !session) {
            await boot();
        } else if (section === 'wholesale') {
            signal('صورتحساب عمده در دسترس نیست. دوباره از فروشگاه من وارد شوید.');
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

let ownerBack;
function returnToManage() {
    if (busy || !ownerBack) return;
    const url = new URL(location.href);
    url.searchParams.delete('legacy');
    url.searchParams.delete('ownerReturn');
    url.searchParams.set('section','transfer');
    url.searchParams.set('workspace','owner/manage');
    url.searchParams.set('ui','design');
    location.replace(url);
}

function removeOwnerBack() {
    if (!ownerBack) return;
    ownerBack.remove();
    ownerBack = null;
    telegram.BackButton?.offClick(returnToManage);
    telegram.BackButton?.hide();
}

async function boot() {
    removeOwnerBack();
    pendingReview = null;
    brandHeader.hidden = true;
    nav.hidden = true;
    content.innerHTML = '<p role="status" class="muted">در حال بارگذاری…</p>';
    signal();
    lock(true);
    try {
        const oldLink = web && /^#shop\/s-([a-f0-9]{12}(?:[a-f0-9]{4})?)$/.exec(location.hash);
        if (oldLink) return location.replace(new URL('../s/' + oldLink[1], location.href));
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
        const invoice = !web && ordersLink ? new URLSearchParams(location.search).get('invoice') : null;
        const brand = await request({ view: 'brand' });
        directSupport = !web && typeof brand.directSupport === 'string' ? brand.directSupport : null;
        managePlans = !web && brand.managePlans === true;
        gatewaySupport = !web && directSupport !== null && typeof brand.gatewaySupport === 'boolean' ? brand.gatewaySupport : null;
        gatewayCards = !web && typeof brand.gatewayCards === 'boolean' ? brand.gatewayCards : null;
        ownerReceipts = brand.pendingReceipts ?? null;
        creditWorkspace = !web && brand.workspace?.includes('owner/creditHub') === true;
        bankWorkspace = !web && Array.isArray(brand.workspace) && brand.workspace.includes('owner/bank');
        policyWorkspace = !web && Array.isArray(brand.workspace) && brand.workspace.includes('owner/localPolicy');
        ownerPurchase = !web && brand.ownerPurchase === true;
        const fromManage = ownerPurchase && Array.isArray(brand.workspace) && brand.workspace.includes('owner/manage')
            && new URLSearchParams(location.search).get('ownerReturn') === 'manage';
        if (fromManage) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-ghost';
            button.textContent = 'بازگشت به مدیریت';
            button.onclick = returnToManage;
            ownerBack = button;
            brandHeader.after(button);
            telegram.BackButton?.onClick(returnToManage);
            telegram.BackButton?.show();
        }
        receiveTransfers = !web && !ownerPurchase && brand.handoff === true;
        offers = null;
        const mark = brandHeader.querySelector('.brand-mark');
        mark.replaceChildren(shopLogoCanvas(brand.logo) ?? brand.mark);
        brandHeader.querySelector('.brand-title').textContent = brand.name;
        applySellerAccent(brand.accent);
        showIntro(brand);
        document.title = brand.name;
        brandHeader.hidden = false;
        brandHeader.querySelector('.header-actions').hidden = false;
        nav.hidden = false;
        if (web && shell.dataset.privateShop) {
            select('account');
            const slug = shell.dataset.privateShop;
            const opened = sellerEnabled && localAccount && await sellerEnrollment({
                content, request, passwordField, signal, lock, focusHeading,
            }).open(slug);
            if (!opened) {
                content.innerHTML = '<h2>این پیش‌نویس در دسترس نیست</h2>'
                    + '<button type="button" class="btn btn-ghost" data-section="account">حساب شخصی</button>';
            }
        } else if (fromManage && section === 'plans' && managePlans) {
            await planRequest('list');
        } else if (fromManage && section === 'shop') {
            await shop();
        } else if (!web && section === 'transfer') {
            await transferInbox();
        } else if (section === 'guide') {
            content.innerHTML = '<article class="card card-body"><h2>راهنمای اتصال</h2><div data-connection-guide></div></article>';
            await renderConnectionGuide(content.querySelector('[data-connection-guide]'), request);
        } else if (campaignLink) {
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
                identityCard('<p>لینک معتبر نیست یا منقضی شده.</p>');
            }
        } else if (invoice !== null) {
            select('orders');
            try {
                if (!/^[a-f0-9]{32}$/.test(invoice)) throw new Error('Invalid invoice');
                invoiceDetails(await request({ invoiceId: invoice }));
            } catch (error) {
                if (error.status === 401 || error.status === 403) throw error;
                content.innerHTML = '<h2>سفارش در دسترس نیست</h2>'
                    + '<button type="button" class="btn btn-ghost" data-section="orders">سفارش‌های من</button>';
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
            const route = !web && ['services', 'account', 'tickets'].includes(section)
                ? section : location.hash.slice(2);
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
                showIntro(brand);
                brandHeader.querySelector('.header-actions').hidden = true;
                brandHeader.hidden = false;
            }
            gatewayAvailable = method.gateway;
            legacyAvailable = method.email;
            telegramAvailable = method.telegram === true;
            if (telegramAvailable && method.pendingTelegram) {
                try { return waitForAuth(method.pendingTelegram); }
                catch (_) { return returnToLogin('درخواست قبلی دیگر معتبر نیست.'); }
            }
            if (method.password) return credentials();
            if (method.email) return loginForm();
            content.innerHTML = `<article class="card seller-order"><div class="card-body">
                <h2>فروشگاه اشتراک</h2>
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
    removeOwnerBack();
    stopChecking();
    offers = null;
    brandHeader.hidden = true;
    nav.hidden = true;
    signal();
}
window.addEventListener('offline', () => {
    if (content.querySelector('[data-setup-step]')) {
        signal('ارتباط قطع است. پس از اتصال، تغییرات خود را ذخیره کنید.');
        return;
    }
    if (content.querySelector('[data-pending-link],[data-tg-pending],[data-login],[data-identity-form]')) {
        clearTimeout(checkTimer);
        signal('ارتباط قطع است. پس از اتصال دوباره تلاش کنید.');
        return;
    }
    hidePrivateView();
    content.innerHTML = '<h2>ارتباط با فروشگاه قطع است</h2><p class="muted">پس از وصل شدن اینترنت دوباره تلاش کنید.</p>';
});
window.addEventListener('pagehide', event => {
    if (event.persisted) {
        hidePrivateView();
        content.replaceChildren();
    }
});
window.addEventListener('online', () => {
    if (content.querySelector('[data-setup-step]')) return signal();
    if (content.querySelector('[data-pending-link],[data-tg-pending],[data-login],[data-identity-form]')) {
        signal();
        scheduleCheck(linkRequest);
    } else boot();
});
window.addEventListener('pageshow', event => { if (event.persisted) boot(); });
window.addEventListener('hashchange', () => {
    if (web && location.hash.startsWith('#shop/')) return boot();
    const launch = new URLSearchParams(location.hash.slice(1)).get('tgWebAppData');
    if (launch !== null && launch !== telegram?.initData) location.reload();
});
boot();
if ('serviceWorker' in navigator) {
    const worker = /\/(s|shop)\/[^/]+$/.test(location.pathname) ? './worker.js' : '../app/storefront-worker.php';
    navigator.serviceWorker.register(worker, { updateViaCache: 'none' }).catch(() => {});
}
