import { escapeHtml, fmtNumber, fmtBytes, serviceStatusBadge } from './utils.js?v=0.0.52';
import { icon } from './icons.js?v=0.0.52';

export function serviceCard(it, { searchAll = false, storefront = false } = {}) {
    const imported = storefront && !it.invoice_id;
    const source = { rebecca: 'ربکا', import: 'سابقهٔ وارداتی', panel: 'پنل سرویس', cache: 'آخرین اطلاعات ذخیره‌شده' }[it.source] || 'منبع نامشخص';
    const stamp = it.observed_at ? new Date(it.observed_at * 1000).toLocaleString('fa-IR', { timeZone: 'Asia/Tehran', dateStyle: 'short', timeStyle: 'short' }) : 'زمان نامشخص';
    const title = storefront ? (it.transferred ? 'اشتراک دریافتی' : imported ? 'اشتراک وارداتی' : 'اشتراک') : null;
    const st = serviceStatusBadge(it.status || it.Status || '');
    const badge = st.badge;
    const badgeText = st.text;
    const badgeIcon = st.icon;

    const username = it.username || '—';
    const displayUsername = it.display_username || username;
    const productName = it.plan_label || it.name_product || '';
    const location = it.Service_location || '';
    const href = `#/services/${encodeURIComponent(username)}/${encodeURIComponent(it.id_invoice)}`;
    const days = metric(it.days_remaining, value => value === 0 ? 'منقضی' : fmtNumber(value));
    const traffic = metric(it.remaining_bytes, value => value === 0 ? 'تمام' : fmtBytes(value));
    const expiry = it.expires_at == null ? '—' : Number(it.expires_at) === 0 ? '∞'
        : new Intl.DateTimeFormat('fa-IR', { dateStyle: 'short', timeZone: 'Asia/Tehran' }).format(it.expires_at * 1000);
    const tag = searchAll || imported ? 'article' : storefront ? 'button' : 'a';
    const action = tag === 'button' ? `type="button" data-invoice="${escapeHtml(it.invoice_id)}"`
        : tag === 'a' ? `href="${href}"` : '';
    return `
        <${tag} ${action} class="service-preview ${badge}">
            <div class="service-preview-head">
                <span class="service-preview-icon">${icon('globe')}</span>
                <h2><bdi>${escapeHtml(title || displayUsername)}</bdi>${storefront ? ` <bdi dir="ltr">#${escapeHtml(it.service_id.slice(-8))}</bdi>` : ''}</h2>
                <span class="service-state">${icon(badgeIcon)} ${escapeHtml(badgeText)}</span>
            </div>
            ${storefront ? '' : `<div class="service-preview-identity"><span>شناسهٔ اشتراک</span><bdi>${escapeHtml(it.panel_user_id || '—')}</bdi></div>`}
            ${searchAll ? (it.panel_only
                ? '<div class="service-preview-identity"><span>فقط در پنل ربکا</span></div>'
                : `<div class="service-preview-identity"><span>شمارهٔ سفارش</span><bdi>${escapeHtml(it.id_invoice)}</bdi></div>`) : `
                <dl class="subscription-metrics">
                    <div><dt>مصرف</dt><dd><bdi>${it.used_bytes == null ? 'نامشخص' : fmtBytes(it.used_bytes)}</bdi></dd></div>
                    <div><dt>روز مانده</dt><dd>${escapeHtml(days)}</dd></div>
                    <div><dt>حجم مانده</dt><dd><bdi dir="ltr">${escapeHtml(traffic)}</bdi></dd></div>
                    <div><dt>انقضا</dt><dd>${escapeHtml(expiry)}</dd></div>
                </dl>`}
            ${searchAll ? '' : `<div class="service-observation">${escapeHtml(source)} · آخرین بررسی ${escapeHtml(stamp)}</div>`}
            <div class="service-preview-footer">
                <div class="service-preview-tags">
                    ${location ? `<span>${icon('globe')} ${escapeHtml(location)}</span>` : ''}
                    ${productName ? `<span>${escapeHtml(productName)}</span>` : ''}
                    ${it.has_queued_renewal ? `<span class="service-queued">${icon('clock')} رزرو اشتراک</span>` : ''}
                </div>
                ${searchAll || imported ? '' : `<span class="service-details-link">جزئیات ${icon('arrowLeft')}</span>`}
            </div>
        </${tag}>`;
}

function metric(value, format) {
    return value == null ? '—' : Number(value) === -1 ? '∞' : format(Number(value));
}
