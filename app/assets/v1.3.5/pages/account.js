import { call } from '../api.js?v=0.0.53';
import { escapeHtml, fmtPrice, fmtNumber, skeletonList } from '../utils.js?v=0.0.53';
import { setUser } from '../state.js?v=0.0.52';
import { icon } from '../icons.js?v=0.0.52';
import { getInitDataUnsafe } from '../telegram.js?v=0.0.52';

function renderPendingBanner(pendingList) {
    const labels = {
        Unpaid: 'در انتظار پرداخت', waiting: 'در انتظار بررسی رسید', AwaitingHash: 'در انتظار ثبت هش',
        pending: 'در انتظار نتیجه', expire: 'منقضی شده', processing: 'در حال بررسی',
        manual_review: 'نیازمند بررسی پشتیبانی',
    };
    return (pendingList || []).map(p => `
        <a href="#/watch/${encodeURIComponent(p.order_id)}" class="account-pending">
            ${icon('clock')}
            <div>
                <b>${escapeHtml(labels[p.status] || 'پیگیری پرداخت')}</b>
                <p>کد پیگیری <bdi>${escapeHtml(p.order_id)}</bdi></p>
                <p>${escapeHtml(fmtPrice(p.amount))} · ${escapeHtml(p.method_label || '')}</p>
            </div>
            ${icon('arrowLeft')}
        </a>
    `).join('');
}

function attachAgentPanel(body) {
    const panel = document.createElement('details');
    panel.className = 'account-details account-agent';
    panel.innerHTML = `<summary>نمایندگی من</summary><div aria-live="polite"></div>`;
    const content = panel.querySelector('div');
    let busy = false;

    async function refresh(application) {
        if (busy) return;
        busy = true;
        content.setAttribute('aria-busy', 'true');
        content.textContent = application ? 'در حال ثبت درخواست…' : 'در حال دریافت وضعیت…';
        try {
            const { obj } = application
                ? await call('agent_apply', { method: 'POST', body: application, retry: false })
                : await call('agent_status');
            if (obj.state === 'agent-member') {
                content.textContent = (obj.level === 'n2' ? 'نمایندهٔ پیشرفته' : 'نمایندهٔ عادی')
                    + (obj.expired ? ' · منقضی' : ' · فعال');
                if (!obj.expired) {
                    const host = document.createElement('div');
                    content.append(host);
                    const { agentServices } = await import('../agent-services.js?v=1');
                    await agentServices(host, async body => (await call('agent_services', { method: 'POST', body, retry: false })).obj, true);
                }
            } else if (obj.state === 'agent-pending') {
                content.textContent = 'درخواست شما در انتظار بررسی است.';
                if (application && body.querySelector('.wallet-hero-amount')) {
                    // Another channel may have submitted first. Never subtract the fee locally.
                    const info = await call('user_info').catch(() => null);
                    const amount = body.querySelector('.wallet-hero-amount');
                    if (info?.obj && amount) {
                        setUser(info.obj);
                        amount.textContent = fmtPrice(info.obj.balance);
                    }
                }
            } else if (obj.state === 'agent-review') {
                content.textContent = 'درخواست پیشین را در حساب وب اصلی یا با پشتیبانی بررسی کنید. هزینهٔ تازه‌ای کسر نشده است.';
            } else if (obj.state === 'agent-closed') {
                content.textContent = 'پذیرش درخواست جدید فعلاً بسته است.';
            } else if (obj.state === 'agent-eligible') {
                const cost = obj.fee ? escapeHtml(fmtPrice(obj.fee)) : 'رایگان';
                content.innerHTML = `<form>
                    ${obj.rejected ? '<p>درخواست قبلی رد شد.</p>' : ''}
                    <p>برای نمایندگی نیازی به ساخت فروشگاه ندارید.</p>
                    <strong>هزینهٔ درخواست · ${cost}</strong>
                    ${obj.fee ? '<p>هزینه از کیف پول اصلی کسر می‌شود و در صورت رد درخواست برمی‌گردد.</p>' : ''}
                    ${obj.sufficient ? `<label>توضیحات درخواست
                        <textarea name="description" rows="3" maxlength="500" required></textarea></label>
                        <button class="btn btn-primary" type="submit">ثبت درخواست نمایندگی</button>`
                        : '<p>موجودی کیف پول کافی نیست.</p><a href="#/recharge">افزایش موجودی</a>'}
                </form>`;
                content.querySelector('form').onsubmit = event => {
                    event.preventDefault();
                    const field = event.currentTarget.elements.description;
                    if (!field) return;
                    if (!field.value.trim()) { field.value = ''; field.reportValidity(); return; }
                    refresh({ description: field.value.trim(), fee: String(obj.fee), terms: obj.terms });
                };
                return;
            } else throw new Error('Unknown application status');
        } catch {
            content.textContent = 'وضعیت درخواست مشخص نیست. پیش از ثبت دوباره، وضعیت را بررسی کنید.';
        } finally {
            busy = false;
            content.removeAttribute('aria-busy');
        }
        const check = document.createElement('button');
        check.className = 'btn btn-ghost';
        check.type = 'button';
        check.textContent = 'بررسی دوبارهٔ وضعیت';
        check.onclick = () => refresh();
        content.append(check);
    }
    panel.ontoggle = () => { if (panel.open && !content.hasChildNodes()) refresh(); };
    const shortcuts = body.querySelector('.account-shortcuts');
    body.insertBefore(panel, shortcuts);
    if (getInitDataUnsafe()?.start_param === 'agent_services') panel.open = true;
}

export async function account(view) {
    view.innerHTML = `
        <article class="account-page" aria-label="حساب کاربری">
            <div id="account-body" class="account-content">
                ${skeletonList(4)}
            </div>
        </article>
    `;

    const $body = view.querySelector('#account-body');

    let info = null;
    let pendingList = [];
    try {
        const [infoRes, pendingRes] = await Promise.all([
            call('user_info'),
            call('pending_payments').catch(() => null),
        ]);
        info = infoRes?.obj;
        if (info) setUser(info);
        pendingList = pendingRes?.obj?.pending || [];
    } catch (err) {
        $body.innerHTML = `
            <div class="empty">
                ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                <h3>خطا در دریافت اطلاعات</h3>
                <p class="muted">${escapeHtml(err.message || '')}</p>
            </div>
        `;
        attachAgentPanel($body);
        return;
    }

    if (!info) {
        $body.innerHTML = `
            <div class="empty">
                ${icon('info', 'class="ico ico-xxl ico-muted"')}
                <h3>اطلاعاتی یافت نشد</h3>
            </div>
        `;
        attachAgentPanel($body);
        return;
    }

    const user = getInitDataUnsafe()?.user || {};
    const name = [user.first_name, user.last_name].filter(Boolean).join(' ') || 'کاربر';
    const phone = String(info.phone || '').trim();
    const hasPhone = phone !== '' && !/ارسال نشده|not.?set|none|null|^—$|^0$/i.test(phone);

    $body.innerHTML = `
        <div class="account-page-heading">
            <div><h1>حساب کاربری</h1></div>
            <a href="#/tickets" class="account-help" aria-label="پشتیبانی" title="پشتیبانی">${icon('shield')}</a>
        </div>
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

        ${renderPendingBanner(pendingList)}

        <nav class="account-shortcuts" aria-label="خدمات حساب">
            <a href="#/buy" class="account-shortcut account-shortcut-buy">
                <span class="account-shortcut-icon">${icon('cart')}</span>
                <span class="account-shortcut-copy"><b>خرید اشتراک</b></span>
                ${icon('chevronLeft', 'class="ico account-shortcut-arrow"')}
            </a>
            <a href="#/services" class="account-shortcut account-shortcut-services">
                <span class="account-shortcut-icon">${icon('fileText')}</span>
                <span class="account-shortcut-copy"><b>اشتراک‌های من</b></span>
                ${icon('chevronLeft', 'class="ico account-shortcut-arrow"')}
            </a>
            <a href="#/tickets" class="account-shortcut account-shortcut-support">
                <span class="account-shortcut-icon">${icon('shield')}</span>
                <span class="account-shortcut-copy"><b>پشتیبانی</b></span>
                ${icon('chevronLeft', 'class="ico account-shortcut-arrow"')}
            </a>
        </nav>
    `;

    attachAgentPanel($body);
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
