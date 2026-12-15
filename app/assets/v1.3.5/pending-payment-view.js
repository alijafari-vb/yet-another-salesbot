import { escapeHtml, fmtNumber, fmtPrice } from './utils.js?v=0.0.53';
import { icon } from './icons.js?v=0.0.52';
import { paymentOrderId } from './card-verify.js?v=0.0.9';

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

export function serviceRecoveryHref(username, orderId) {
    return paymentOrderId(username) && paymentOrderId(orderId)
        ? `#/services/${encodeURIComponent(username)}/${encodeURIComponent(orderId)}` : '';
}

const paymentFlows = new Set(['direct_buy', 'pending_action', 'recharge']);
export const OFFLINE_CRYPTO_METHOD = 'arze digital offline';

export function offlineCryptoContinuation(info, orderId, expectedFlow) {
    if (!paymentOrderId(orderId) || info?.order_id !== orderId || info.method !== OFFLINE_CRYPTO_METHOD
        || info.read_only !== false || !paymentFlows.has(info.flow) || (expectedFlow && info.flow !== expectedFlow)
        || ![null, 'pending'].includes(info.operation_status)) return null;
    const proof = info.crypto_resume_v1;
    const mode = proof?.verification_mode;
    const status = info.payment_status;
    if (!['manual', 'automated'].includes(mode)
        || !['can_submit_hash', 'can_upload_receipt', 'receipt_received'].every(key => typeof proof[key] === 'boolean')) return null;
    if (proof.receipt_received) {
        return mode === 'manual' && status === 'AwaitingHash' && !proof.can_upload_receipt && !proof.can_submit_hash
            && (proof.receipt_confirmation == null || proof.receipt_confirmation === 'recorded')
            ? { mode, action: null, receiptReceived: true } : null;
    }
    if (proof.can_upload_receipt) {
        return mode === 'manual' && status === 'AwaitingHash'
            && (proof.receipt_confirmation == null || proof.receipt_confirmation === 'unconfirmed')
            ? { mode, action: 'receipt' } : null;
    }
    if (proof.can_submit_hash && (status === 'Unpaid' || (mode === 'automated' && ['AwaitingHash', 'reject'].includes(status)))) {
        return { mode, action: 'hash', canCancel: status === 'Unpaid' && proof.can_cancel !== false };
    }
    return { mode, action: null };
}

const closed = {
    reject: ['rejected', 'پرداخت ناموفق بود'],
    cancelled: ['canceled', 'این فاکتور لغو شده است'],
    expire: ['expired', 'فاکتور منقضی شده است'],
};

export function describePayment(info, orderId, expectedFlow) {
    const unknown = { kind: 'unknown', title: 'وضعیت پرداخت مشخص نیست', text: 'وضعیت همین پرداخت را دوباره بررسی کنید.' };
    if (!info || (info.order_id != null && info.order_id !== orderId)) return unknown;
    const { flow, method, payment_status: status, operation_status: operation, fulfillment } = info;
    const knownFlow = paymentFlows.has(flow);
    if ((flow != null && !knownFlow) || (expectedFlow && flow !== expectedFlow)) return unknown;
    const receipt = status === 'paid' ? 'پرداخت تأیید شده است.' : '';
    const result = (kind, title, text, extra) => ({ kind, title, text, receipt, flow, ...extra });
    const reason = typeof info.reason === 'string' ? info.reason : '';
    if (knownFlow && info.order_id === orderId) {
        if (receipt && (operation === 'wallet_credit' || fulfillment?.outcome === 'wallet_credit')) {
            return result('wallet-credit', 'مبلغ به کیف پول منتقل شد', 'سفارش اشتراک تکمیل نشد.');
        }
        if (receipt && fulfillment?.outcome === 'refunded') {
            return result('refunded', 'بازگشت مبلغ ثبت شد', 'بازگشت وجه در نتیجهٔ پرداخت گزارش شده است.');
        }
    }
    if (Object.hasOwn(closed, status)) {
        const [kind, title] = closed[status];
        return result(kind, title, reason || 'این فاکتور دیگر قابل پرداخت نیست.');
    }
    if (operation === 'manual_review' || status === 'manual_review') {
        return result('review', 'نیازمند بررسی', 'در صورت نیاز، کد پیگیری را برای پشتیبانی بفرستید.');
    }
    if (operation === 'failed' || fulfillment?.outcome === 'failed') {
        return result('failed', 'اجرای سفارش ناموفق گزارش شد', 'نتیجهٔ سفارش را با کد پیگیری از پشتیبانی بخواهید.');
    }
    if (['processing', 'reconciling'].includes(status) || (operation === 'processing' && !receipt)) {
        return result('processing', 'در حال بررسی', 'نتیجهٔ پرداخت و اجرای سفارش در حال بررسی است.');
    }
    if (info.read_only === true && !receipt && statusLabels.has(status)) {
        return result('tracking', statusLabels.get(status)[0], 'برای ادامهٔ این پرداخت، به بات تلگرام برگردید.');
    }
    if (!knownFlow || info.order_id !== orderId) return unknown;
    if (method === OFFLINE_CRYPTO_METHOD && ['Unpaid', 'AwaitingHash'].includes(status)) {
        const resume = offlineCryptoContinuation(info, orderId, expectedFlow);
        if (resume?.receiptReceived) return result('receipt', 'رسید در انتظار بررسی است', 'نتیجهٔ پرداخت پس از بررسی مشخص می‌شود.');
        if (resume?.action === 'receipt') return result('waiting', 'هش ثبت شده است',
            'ثبت رسید هنوز تأیید نشده است. اگر قبلاً رسید را فرستاده‌اید، ابتدا وضعیت را دوباره بررسی کنید یا کد پیگیری را به پشتیبانی بدهید.');
        if (resume?.action === 'hash' && status === 'Unpaid') {
            return result('waiting', 'در انتظار پرداخت', 'اگر مبلغ را واریز کرده‌اید، هش همان تراکنش را ثبت کنید.');
        }
        if (resume?.mode === 'automated' && status === 'AwaitingHash') {
            return result('waiting', 'تراکنش در انتظار بررسی است', 'وضعیت همین تراکنش را بررسی کنید.');
        }
        if (!resume?.action) return result('review', 'ادامهٔ پرداخت در دسترس نیست', 'وضعیت همین پرداخت را بررسی کنید یا کد پیگیری را به پشتیبانی بدهید.');
    }
    if (!receipt && info.verify) {
        if (info.verify.verify_status === 'expired') return result('expired', closed.expire[1], 'مهلت این پرداخت پایان یافته است.');
        if (info.verify.verify_status === 'closed') return result('tracking', 'پرداخت در انتظار نتیجه است', 'وضعیت پرداخت را دوباره بررسی کنید.');
        if (fulfillment?.outcome === 'processing' || info.verify.verify_status === 'detected') {
            return result('processing', 'واریز شناسایی شد', 'نتیجهٔ نهایی در حال بررسی است.');
        }
        if (['waiting', 'pending'].includes(status)) {
            return result('receipt', 'رسید در انتظار بررسی است', 'نتیجهٔ پرداخت پس از بررسی مشخص می‌شود.');
        }
    }
    if (receipt) {
        const linkMeta = method === 'rialit' ? info.rialit : method === 'tetraminator' ? info.tetraminator : null;
        const settling = info.crypto_delivery_pending === true || (linkMeta && linkMeta.fulfillment_done !== true);
        if (flow === 'recharge' && !settling) {
            const amount = info.amount;
            const hasAmount = (typeof amount === 'number' || (typeof amount === 'string' && amount.trim() !== ''))
                && Number.isFinite(Number(amount)) && Number(amount) >= 0;
            return result('recharged', 'شارژ کیف پول تأیید شد',
                hasAmount ? `مبلغ ${fmtPrice(amount)} به کیف پول اضافه شد.` : 'نتیجهٔ شارژ را در کیف پول ببینید.');
        }
        const href = info.is_service_ready === true && operation === 'applied' && !settling
            ? serviceRecoveryHref(info.service?.username, info.service?.order_id) : '';
        if (flow === 'direct_buy' && href) {
            return result('ready', 'اشتراک آماده است', 'جزئیات همین اشتراک را ببینید.', { href });
        }
        if (flow === 'pending_action' && operation === 'applied' && !settling) {
            return result('applied', 'درخواست اشتراک اعمال شد',
                href ? 'جزئیات همین اشتراک را ببینید.' : 'جزئیات اشتراک‌ها را از فهرست بررسی کنید.', { href });
        }
        return result('settling', flow === 'recharge' ? 'شارژ در حال نهایی‌شدن است' : 'اجرای سفارش در انتظار نتیجه است',
            flow === 'direct_buy' ? 'پرداخت تأیید شد. آماده‌شدن اشتراک هنوز تأیید نشده است.'
                : flow === 'pending_action' ? 'پرداخت تأیید شد. اجرای درخواست اشتراک هنوز تأیید نشده است.'
                    : 'پرداخت تأیید شد. ثبت مبلغ در کیف پول هنوز تأیید نشده است.');
    }
    return statusLabels.has(status) ? result('waiting', statusLabels.get(status)[0], '') : unknown;
}

function readRows(response) {
    const pending = response?.obj?.pending;
    if (!Array.isArray(pending) || pending.length > MAX_RETURNED) return null;
    const rows = [];
    for (const payment of pending) {
        // The legacy handler returns opaque string IDs. Encode each as its original route segment.
        if (!paymentOrderId(payment?.order_id)) return null;
        const href = `#/watch/${encodeURIComponent(payment.order_id)}`;
        const [label, statusGroup] = statusLabels.get(payment.status) ?? ['وضعیت نامشخص', 'unknown'];
        const tracked = payment.tracking_only === true || payment.read_only === true
            || ['processing', 'reconciling', 'manual_review'].includes(payment.status);
        const group = tracked && ['waiting', 'review'].includes(statusGroup) ? 'tracking' : statusGroup;
        const method = typeof payment.method_label === 'string' ? payment.method_label : '';
        const amount = typeof payment.amount === 'number' || (typeof payment.amount === 'string' && payment.amount.trim() !== '')
            ? fmtPrice(payment.amount) : '—';
        rows.push({ id: payment.order_id, href, label, group, tracked, method, amount, verified: payment.verify === true,
            specialized: ['tonpay', 'atlaspay'].includes(payment.method) });
    }
    return rows;
}

function renderRows(rows) {
    const counts = {};
    const items = rows.map(row => {
        counts[row.group] = (counts[row.group] ?? 0) + 1;
        const guidance = row.tracked ? 'فقط مشاهدهٔ وضعیت'
            : row.specialized ? 'پیگیری همین پرداخت'
                : row.verified ? 'پیگیری کارت‌به‌کارت'
                : row.group === 'waiting' ? 'مشاهدهٔ گزینه‌های پیگیری' : 'مشاهدهٔ وضعیت';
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

export function mountPendingPayments(section, initialResponse, readPending, isCurrent = () => true, reloadAccount = () => {}) {
    const title = section.querySelector('#account-pending-title');
    const status = section.querySelector('[role="status"]');
    const results = section.querySelector('.account-pending-results');
    const retry = section.querySelector('.account-pending-retry');
    const retryLabel = retry.querySelector('span') || retry;
    let reading = false;

    section.addEventListener('click', event => {
        if (!event.target.closest('.account-pending') || isCurrent()) return;
        event.preventDefault();
        reloadAccount();
    });

    function update(response) {
        const wasUnavailable = results.dataset.state === 'unavailable';
        const rows = readRows(response);
        results.dataset.state = rows === null ? 'unavailable' : (rows.length === 0 ? 'empty' : 'ready');
        const unavailable = rows === null;
        if (unavailable) status.textContent = 'وضعیت پرداخت‌ها در دسترس نیست.';
        else if (rows.length === 0) status.textContent = 'در پاسخ فعلی ۰ مورد برای پیگیری آمده است. پرداخت‌های قبلی را در تاریخچه ببینید.';
        else status.textContent = `${fmtNumber(rows.length)} مورد در پاسخ فعلی`;
        results.innerHTML = rows?.length ? renderRows(rows) : '';
        if (wasUnavailable && !unavailable && retry === document.activeElement) title.focus();
        retryLabel.textContent = unavailable ? 'تلاش مجدد دریافت پرداخت‌ها' : 'به‌روزرسانی فهرست پرداخت‌ها';
        retry.hidden = false;
    }

    retry.addEventListener('click', async () => {
        if (reading || !section.isConnected) return;
        if (!isCurrent()) {
            update(null);
            status.textContent = 'نشست تغییر کرده است. حساب را در نشست فعلی دوباره باز کنید.';
            return;
        }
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
