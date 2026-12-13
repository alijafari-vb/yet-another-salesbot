import { escapeHtml, fmtNumber, fmtPrice } from './utils.js?v=0.0.53';
import { icon } from './icons.js?v=0.0.52';

const MAX_RETURNED = 30;
const statusLabels = new Map([
    ['Unpaid', ['در انتظار پرداخت', 'waiting']],
    ['AwaitingHash', ['در انتظار ثبت هش', 'waiting']],
    ['waiting', ['در انتظار بررسی رسید', 'review']],
    ['pending', ['در انتظار نتیجه', 'review']],
    ['processing', ['در حال بررسی', 'review']],
    ['reconciling', ['در حال بررسی', 'review']],
    ['manual_review', ['نیازمند بررسی پشتیبانی', 'review']],
    ['expire', ['منقضی شده', 'expired']],
    ['cancelled', ['لغو شده', 'canceled']],
]);
const groupLabels = {
    waiting: 'در انتظار اقدام', review: 'در حال بررسی یا انتظار نتیجه',
    tracking: 'فقط پیگیری', expired: 'منقضی‌شده', canceled: 'لغوشده', unknown: 'وضعیت نامشخص',
};

function readRows(response) {
    const pending = response?.obj?.pending;
    if (!Array.isArray(pending) || pending.length > MAX_RETURNED) return null;
    const rows = [];
    for (const payment of pending) {
        // The legacy handler returns opaque string IDs. Encode each as its original route segment.
        if (typeof payment?.order_id !== 'string' || payment.order_id.trim() === '') return null;
        let href;
        try { href = `#/watch/${encodeURIComponent(payment.order_id)}`; }
        catch (_) { return null; }
        const [label, statusGroup] = statusLabels.get(payment.status) ?? ['وضعیت نامشخص', 'unknown'];
        const tracked = payment.tracking_only === true || payment.read_only === true
            || ['processing', 'reconciling', 'manual_review'].includes(payment.status);
        const group = tracked && ['waiting', 'review'].includes(statusGroup) ? 'tracking' : statusGroup;
        const method = typeof payment.method_label === 'string' ? payment.method_label : '';
        const amount = typeof payment.amount === 'number' || (typeof payment.amount === 'string' && payment.amount.trim() !== '')
            ? fmtPrice(payment.amount) : '—';
        rows.push({ id: payment.order_id, href, label, group, tracked, method, amount });
    }
    return rows;
}

function renderRows(rows) {
    const counts = {};
    const items = rows.map(row => {
        counts[row.group] = (counts[row.group] ?? 0) + 1;
        const guidance = row.tracked ? 'فقط مشاهدهٔ وضعیت' : row.group === 'waiting' ? 'مشاهدهٔ گزینه‌های پیگیری' : 'مشاهدهٔ وضعیت';
        return `
            <li><a href="${escapeHtml(row.href)}" class="account-pending" data-payment-group="${row.group}">
                <span class="account-pending-copy">
                    <b>${row.label}</b>
                    <span class="account-pending-reference">کد پیگیری <bdi>${escapeHtml(row.id)}</bdi></span>
                    <span class="account-pending-meta">
                        <bdi>${escapeHtml(row.amount)}</bdi>${row.method ? `<bdi>${escapeHtml(row.method)}</bdi>` : ''}
                    </span>
                </span>
                <span class="account-pending-action">${guidance}${icon('chevronLeft', 'class="ico"')}</span>
            </a></li>`;
    });
    const groups = Object.entries(groupLabels).filter(([key]) => counts[key]).map(([key, label]) =>
        `<li data-payment-count="${key}">${label} <bdi>${fmtNumber(counts[key])}</bdi></li>`);
    return `<ul class="account-pending-groups" aria-label="گروه‌های وضعیت" role="list">${groups.join('')}</ul>
        <ol class="account-pending-list" role="list">${items.join('')}</ol>`;
}

export function mountPendingPayments(section, initialResponse, readPending) {
    const title = section.querySelector('#account-pending-title');
    const status = section.querySelector('[role="status"]');
    const results = section.querySelector('.account-pending-results');
    const retry = section.querySelector('button');
    let reading = false;

    function update(response) {
        const rows = readRows(response);
        results.dataset.state = rows === null ? 'unavailable' : (rows.length === 0 ? 'empty' : 'ready');
        const unavailable = rows === null;
        if (unavailable) status.textContent = 'وضعیت پرداخت‌ها در دسترس نیست.';
        else if (rows.length === 0) status.textContent = 'در پاسخ فعلی ۰ مورد برای پیگیری آمده است. پرداخت‌های قبلی را در تاریخچه ببینید.';
        else status.textContent = `${fmtNumber(rows.length)} مورد در پاسخ فعلی`;
        results.innerHTML = rows?.length ? renderRows(rows) : '';
        if (!unavailable && retry === document.activeElement) title.focus();
        retry.hidden = !unavailable;
    }

    retry.addEventListener('click', async () => {
        if (reading || !section.isConnected) return;
        reading = true;
        retry.setAttribute('aria-disabled', 'true');
        results.setAttribute('aria-busy', 'true');
        status.textContent = 'در حال دریافت وضعیت پرداخت‌ها…';
        let response = null;
        try { response = await readPending(); } catch (_) { /* Show the same neutral unavailable state. */ }
        if (!section.isConnected) return;
        reading = false;
        retry.removeAttribute('aria-disabled');
        results.setAttribute('aria-busy', 'false');
        update(response);
    });
    update(initialResponse);
}
