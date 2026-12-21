import { escapeHtml, fmtPrice, fmtBytes } from './utils.js?v=0.0.52';

const amount = value => value === null ? 'نامحدود' : fmtPrice(value);
const action = (op, title, attrs = '', kind = 'ghost') =>
    `<button type="button" class="btn btn-${kind}" data-agent-op="${op}" ${attrs}>${title}</button>`;

export function agentServices(host, request, mini = false) {
    let pending = false;
    async function load(data) {
        if (pending) return;
        pending = true;
        host.setAttribute('aria-busy', 'true');
        try {
            const info = await request(data);
            const quote = info.preview;
            const cursor = ['list', 'refresh'].includes(data.operation) ? data.reference : null;
            const states = { active: 'فعال', expired: 'منقضی', limited: 'پایان حجم', disabled: 'غیرفعال', on_hold: 'منتظر شروع' };
            const recharge = mini ? '#/recharge' : info.recharge;
            const plan = key => info.offers.find(row => row.offer === key);
            host.innerHTML = `<section class="seller-list">
                <h3>اعتبار نمایندگی</h3>
                <p>کیف اصلی · ${amount(info.balance)}<br>قابل استفاده · <strong>${amount(info.available)}</strong>
                    <br>رزرو تا تحویل · ${amount(info.reserved)}</p>
                ${recharge ? `<a class="btn btn-ghost" href="${escapeHtml(recharge)}">شارژ کیف اصلی</a>` : '<p>شارژ از بخش کیف پول در بات اصلی انجام می‌شود.</p>'}
                ${quote ? `<h3>${quote.renewal ? 'پیش‌فاکتور تمدید' : 'پیش‌فاکتور خرید عمده'}</h3>
                    <strong>${escapeHtml(quote.label)} · ${quote.days} روز · ${fmtBytes(quote.bytes)}</strong>
                    ${quote.renewal ? `<p>اشتراک <bdi>#${escapeHtml(quote.source.slice(-8))}</bdi> · فقط زمان تمدید می‌شود.</p>` : ''}
                    <p>${quote.quantity} × ${amount(quote.unit)}<br>جمع · ${amount(quote.total)}</p>
                    <p>با تأیید، مبلغ از اعتبار اصلی کسر می‌شود و تا تحویل به‌صورت رزرو نمایش داده می‌شود.</p>
                    ${info.available !== null && info.available < quote.total ? '<p role="alert">اعتبار کافی نیست.</p>'
                        : action('confirm', 'تأیید و کسر اعتبار', `data-ref="${quote.reference}"`, 'primary')}
                    ${action('list', 'بازگشت')}` : `
                    ${info.confirmed ? '<p role="status">سفارش ثبت شد. برای پیگیری، وضعیت را به‌روز کنید.</p>' : ''}
                    <h3>تعرفهٔ عمده</h3>
                    ${info.offers.map(offer => `<div class="card-body">
                        <strong>${escapeHtml(offer.label)}</strong>
                        <span>${offer.days} روز · ${fmtBytes(offer.bytes)} · ${amount(offer.price)}</span>
                        ${offer.renewal ? `<span>تمدید · ${amount(offer.renewal)}</span>` : ''}
                        <label>تعداد اشتراک<input inputmode="numeric" type="number" value="1" min="1" max="20"></label>
                        ${action('preview', 'مشاهدهٔ پیش‌فاکتور', `data-plan="${escapeHtml(offer.offer)}"`, 'primary')}
                    </div>`).join('') || '<p>پلن عمده‌ای فعال نیست.</p>'}
                    <h3>سرویس‌ها و تمدیدهای من</h3>
                    ${action('list', 'به‌روزرسانی وضعیت')}
                    ${info.items.map(item => `<article class="card-body">
                        <strong>${item.renewal ? 'تمدید' : 'اشتراک'} <bdi>#${item.id.slice(-8)}</bdi> · ${escapeHtml(plan(item.offer)?.label || item.offer)}</strong>
                        <span>${amount(item.price)} · ${item.state === 'delivered' ? 'تحویل شد' : item.state === 'review_required' ? 'نیاز به بررسی' : 'در انتظار تحویل'}</span>
                        ${item.expiry ? `<span>${states[item.serviceStatus] || 'وضعیت نامشخص'} · انقضا ${new Date(item.expiry * 1000).toLocaleDateString('fa-IR')} · آخرین مصرف ثبت‌شده ${item.used === null ? 'نامشخص' : fmtBytes(item.used)}${item.limit ? ' از ' + fmtBytes(item.limit) : ''}</span>` : ''}
                        ${item.link ? `<input dir="ltr" aria-label="لینک اشتراک" readonly value="${escapeHtml(item.link)}">
                            ${action('copy', 'کپی لینک')}
                            ${!item.renewal ? action('refresh', 'دریافت مصرف از پنل', `data-source="${item.id}" data-ref="${cursor || ''}"`) : ''}
                            ${!item.renewal && plan(item.offer)?.renewal ? action('preview', 'تمدید اشتراک',
                                `data-plan="${escapeHtml(item.offer)}" data-source="${item.id}"`) : ''}` : ''}
                    </article>`).join('') || '<p>هنوز سفارش عمده ندارید.</p>'}
                    ${info.next ? action('list', 'سفارش‌های قدیمی‌تر', `data-ref="${info.next}"`) : ''}`}
            </section>`;
        } catch {
            host.innerHTML = `<p role="alert">نتیجه تأیید نشد. پیش از خرید مجدد، وضعیت سفارش و اعتبار را بررسی کنید.</p>${action('list', 'بررسی سفارش‌ها')}`;
        } finally {
            pending = false;
            host.removeAttribute('aria-busy');
        }
    }
    host.onclick = async event => {
        const button = event.target.closest('[data-agent-op]');
        if (!button) return;
        event.stopPropagation();
        const { agentOp: operation, ref: reference, plan: offer, source } = button.dataset;
        if (operation === 'copy') {
            const input = button.previousElementSibling;
            input.select();
            try {
                await navigator.clipboard.writeText(input.value);
                button.textContent = 'کپی شد';
            } catch { input.focus(); }
            return;
        }
        const body = { operation };
        if (reference) body.reference = reference;
        if (operation === 'refresh') body.source = source;
        if (operation === 'preview') {
            const field = button.parentElement.querySelector('input');
            if (!source && (!field.value || !field.reportValidity())) return;
            body.offer = offer;
            body.quantity = source ? '1' : field.value;
            if (source) body.source = source;
        }
        await load(body);
        host.scrollIntoView({ block: 'start' });
    };
    return load({ operation: 'list' });
}
