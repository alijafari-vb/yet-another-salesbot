import { call } from '../api.js?v=0.0.53';
import { escapeHtml, fmtPrice, fmtNumber, skeletonList } from '../utils.js?v=0.0.53';
import { getSession, isCurrentSession, setUser } from '../state.js?v=0.0.52';
import { icon } from '../icons.js?v=0.0.52';
import { getInitDataUnsafe } from '../telegram.js?v=0.0.52';

async function readAccount(action) {
    const started = getSession();
    const response = await call(action);
    const session = getSession();
    // These reads do not refresh a rejected token. A cold read can install its own token once.
    const belongsToRead = started.token ? session.generation === started.generation && session.token === started.token
        : session.token && session.generation === started.generation + 1;
    return belongsToRead ? { response, session } : null;
}

export async function account(view) {
    view.innerHTML = `
        <article class="account-page" aria-label="حساب کاربری">
            <header class="account-page-heading journey-heading">
                <h1 class="journey-title" id="account-title" tabindex="-1">حساب کاربری</h1>
                <a href="#/tickets" class="account-help" aria-label="پشتیبانی" title="پشتیبانی">${icon('shield')}</a>
            </header>
            <p id="account-status" class="journey-status" role="status">در حال دریافت اطلاعات حساب…</p>
            <div id="account-body" class="account-content" aria-busy="true">
                ${skeletonList(4)}
            </div>
        </article>
    `;

    const $body = view.querySelector('#account-body');
    const status = view.querySelector('#account-status');
    const focusPayments = new URLSearchParams(location.hash.split('?')[1] || '').get('payments') === '1';
    const sessionChanged = 'نشست تغییر کرده است. اطلاعات حساب را دوباره دریافت کنید.';
    let revision = 0;

    function showLoadError(message, detail = '') {
        status.textContent = message;
        $body.innerHTML = `<div class="empty journey-feedback">
            ${icon('alert', 'class="ico ico-xxl ico-warn"')}
            ${detail ? `<p>${escapeHtml(detail)}</p>` : ''}
            <button type="button" class="btn btn-ghost">تلاش مجدد</button>
        </div>`;
        $body.querySelector('button').addEventListener('click', () => {
            view.querySelector('#account-title').focus();
            load();
        });
    }

    async function load() {
        const id = ++revision;
        const current = () => $body.isConnected && revision === id;
        status.textContent = 'در حال دریافت اطلاعات حساب…';
        $body.setAttribute('aria-busy', 'true');
        $body.innerHTML = skeletonList(4);
        try {
            const [infoRead, pendingRead, pendingView] = await Promise.all([
                readAccount('user_info'),
                readAccount('pending_payments').catch(() => null),
                import('../pending-payment-view.js?v=3').catch(() => null),
            ]);
            if (!current()) return;
            if (!infoRead || !isCurrentSession(infoRead.session)) {
                showLoadError(sessionChanged);
                return;
            }
            const { response, session } = infoRead;
            const info = response?.obj;
            if (!info || typeof info !== 'object' || Array.isArray(info)) {
                showLoadError('اطلاعات حساب یافت نشد.');
                return;
            }
            setUser(info);
            status.textContent = '';
            renderAccount($body, info);
            const section = $body.querySelector('.account-pending-section');
            if (focusPayments && [document.body, view.querySelector('#account-title')].includes(document.activeElement)) {
                section.querySelector('h2').focus();
            }
            if (pendingView) {
                const pendingResponse = pendingRead && isCurrentSession(pendingRead.session) ? pendingRead.response : null;
                pendingView.mountPendingPayments(section, pendingResponse, async () => {
                    if (!isCurrentSession(session)) return null;
                    const response = await call('pending_payments');
                    return isCurrentSession(session) ? response : null;
                }, () => isCurrentSession(session), load);
            } else {
                section.querySelector('[role="status"]').textContent = 'وضعیت پرداخت‌ها در دسترس نیست.';
                const retry = section.querySelector('.account-pending-retry');
                retry.hidden = false;
                retry.addEventListener('click', () => {
                    view.querySelector('#account-title').focus();
                    load();
                });
            }
        } catch (err) {
            if (!current()) return;
            if (err?.code === 'SESSION_CHANGED') showLoadError(sessionChanged);
            else showLoadError('اطلاعات حساب دریافت نشد.', err?.message);
        } finally {
            if (current()) $body.setAttribute('aria-busy', 'false');
        }
    }
    await load();
}

function renderAccount($body, info) {
    const user = getInitDataUnsafe()?.user || {};
    const name = [user.first_name, user.last_name].filter(Boolean).join(' ') || 'کاربر';
    const phone = String(info.phone || '').trim();
    const hasPhone = phone !== '' && !/ارسال نشده|not.?set|none|null|^—$|^0$/i.test(phone);

    $body.innerHTML = `
        <section class="account-profile" aria-label="پروفایل">
            <div class="account-profile-copy">
                <h2 dir="auto">${escapeHtml(name)}</h2>
                <div class="account-profile-meta">
                    ${user.username ? `<bdi class="account-profile-username">@${escapeHtml(user.username)}</bdi>` : ''}
                </div>
            </div>
            <span class="account-avatar" aria-hidden="true">${escapeHtml(Array.from(name.trim())[0] || 'ک')}</span>
            <span class="account-role" dir="auto">${escapeHtml(info.group_type || '—')}</span>
        </section>

        <section class="wallet-hero account-wallet" aria-label="کیف پول">
            <div class="wallet-hero-top">
                <span class="account-wallet-icon">${icon('wallet', 'class="ico"')}</span>
                <span>موجودی کیف پول</span>
            </div>
            <div class="wallet-hero-amount">${escapeHtml(fmtPrice(info.balance))}</div>
            <div class="wallet-hero-actions account-wallet-actions">
                <a href="#/recharge" class="wallet-hero-btn-primary">
                    ${icon('plus', 'class="ico"')}
                    <span>شارژ کیف پول</span>
                </a>
                <a href="#/transfer" class="wallet-hero-btn-ghost">
                    ${icon('transfer', 'class="ico"')}
                    <span>انتقال موجودی</span>
                </a>
                <a href="#/history" class="wallet-hero-btn-ghost account-wallet-history">
                    ${icon('clock', 'class="ico"')}
                    <span>تاریخچه تراکنش‌ها</span>
                </a>
            </div>
        </section>

        <section class="account-pending-section journey-panel" aria-labelledby="account-pending-title">
            <h2 id="account-pending-title" tabindex="-1">پیگیری پرداخت‌ها</h2>
            <p class="account-pending-note">این فهرست تا سقف ۳۰ مورد از پاسخ فعلی را نشان می‌دهد. برای پیگیری، پرداخت را با شناسهٔ خودش باز کنید یا تاریخچهٔ تراکنش‌ها را ببینید.</p>
            <p class="account-pending-status" role="status">در حال آماده‌سازی پیگیری پرداخت‌ها…</p>
            <div class="account-pending-results" aria-busy="false"></div>
            <div class="journey-links account-pending-actions">
                <button type="button" class="btn btn-ghost account-pending-retry" hidden>${icon('refresh')} <span>تلاش مجدد دریافت پرداخت‌ها</span></button>
                <a href="#/history" class="account-history-link">مشاهدهٔ تاریخچهٔ تراکنش‌ها</a>
            </div>
        </section>

        <div class="account-metrics" aria-label="آمار حساب">
            <a href="#/services" class="account-metric account-metric-services">
                <span class="account-metric-icon">${icon('box')}</span>
                <span class="account-metric-value">${escapeHtml(fmtNumber(info.count_order))}</span>
                <span class="account-metric-label">سرویس‌های فعال</span>
            </a>
            <a href="#/history" class="account-metric account-metric-payments">
                <span class="account-metric-icon">${icon('creditCard')}</span>
                <span class="account-metric-value">${escapeHtml(fmtNumber(info.count_payment))}</span>
                <span class="account-metric-label">پرداخت‌ها</span>
            </a>
        </div>

        <section class="account-details" aria-labelledby="account-details-title">
            <h2 id="account-details-title">اطلاعات حساب</h2>
            <div class="account-detail-row">
                <span class="account-detail-icon">${icon('calendar')}</span>
                <span class="account-detail-label">تاریخ عضویت</span>
                <b class="account-detail-value"><bdi>${escapeHtml(info.time_join || '—')}</bdi></b>
            </div>
            <div class="account-detail-row">
                <span class="account-detail-icon">${icon('phone')}</span>
                <span class="account-detail-label">شماره تلفن</span>
                <b class="account-detail-value${hasPhone ? '' : ' is-missing'}">${hasPhone ? `<bdi>${escapeHtml(phone)}</bdi>` : 'ثبت نشده'}</b>
            </div>
        </section>

        <nav class="account-shortcuts" aria-label="خدمات حساب">
            <a href="#/buy" class="account-shortcut account-shortcut-buy">
                <span class="account-shortcut-icon">${icon('cart')}</span>
                <span class="account-shortcut-copy"><b>خرید اشتراک</b><small>انتخاب پلن و شروع یک اتصال تازه</small></span>
                ${icon('chevronLeft', 'class="ico account-shortcut-arrow"')}
            </a>
            <a href="#/services" class="account-shortcut account-shortcut-services">
                <span class="account-shortcut-icon">${icon('fileText')}</span>
                <span class="account-shortcut-copy"><b>اشتراک‌های من</b><small>مشاهده، مدیریت و تمدید</small></span>
                ${icon('chevronLeft', 'class="ico account-shortcut-arrow"')}
            </a>
            <a href="#/tickets" class="account-shortcut account-shortcut-support">
                <span class="account-shortcut-icon">${icon('shield')}</span>
                <span class="account-shortcut-copy"><b>پشتیبانی</b><small>ارسال تیکت و پیگیری درخواست‌ها</small></span>
                ${icon('chevronLeft', 'class="ico account-shortcut-arrow"')}
            </a>
        </nav>
    `;

    try {
        if (user.photo_url && new URL(user.photo_url).protocol === 'https:') {
            const avatar = $body.querySelector('.account-avatar');
            const photo = document.createElement('img');
            photo.alt = '';
            photo.referrerPolicy = 'no-referrer';
            photo.decoding = 'async';
            photo.addEventListener('load', () => avatar.replaceChildren(photo), { once: true });
            photo.src = user.photo_url;
        }
    } catch (_) { }
}

