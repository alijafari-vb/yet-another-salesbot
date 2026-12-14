import { escapeHtml } from './utils.js?v=0.0.53';
import { icon } from './icons.js?v=0.0.52';

const proceed = 'بازبینی و تأیید خرید';
const phases = {
    ready: [proceed, 'اگر موجودی کیف پول کافی باشد، مبلغ از کیف پول کسر می‌شود.', false],
    quoting: [proceed, 'در حال بررسی مبلغ سفارش…', true],
    confirming: [proceed, 'در انتظار تأیید شما…', true],
    submitting: [proceed, 'در حال ثبت سفارش…', true],
    'quote-error': ['تلاش دوباره', 'مبلغ سفارش دریافت نشد. برای بررسی دوباره تلاش کنید.', false],
    'price-changed': [proceed, 'مبلغ برآوردی به‌روز شد. پیش از ادامه دوباره آن را بررسی کنید.', false],
    'purchase-error': [proceed, 'درخواست رد شد. پس از بررسی پیام سرور دوباره اقدام کنید.', false],
    'payment-needed': [proceed, 'موجودی برای این خرید کافی نیست.', true],
    'wallet-choice': [proceed, 'سهم کیف پول و مبلغ پرداخت خارجی را بررسی کنید.', true],
    payment: [proceed, 'برای ادامه، روش پرداخت را انتخاب کنید.', true],
    recovery: [proceed, 'نتیجهٔ سفارش را در حساب کاربری یا پشتیبانی پیگیری کنید.', true],
};

function term(label, value, glyph, dynamic) {
    return `<div class="kv"${dynamic ? ` data-review-term="${dynamic}"${value == null ? ' hidden' : ''}` : ''}>
        <dt class="kv-label">${glyph ? icon(glyph, 'aria-hidden="true"') : ''}${label}</dt>
        <dd class="kv-value">${escapeHtml(value)}</dd>
    </div>`;
}

export function purchaseReviewHtml({ name, location, traffic, duration, users, devices, estimate, connections, tariff }) {
    return `<section class="card buy-order-card purchase-review" aria-labelledby="purchase-review-title">
        <header class="purchase-review-heading">
            <h2 id="purchase-review-title" tabindex="-1">خلاصهٔ سفارش</h2>
            <p><bdi>${escapeHtml(name)}</bdi></p>
        </header>
        <div class="purchase-review-body">
            <dl class="purchase-review-terms">
                ${term('موقعیت', location, 'pin')}
                ${term('حجم', traffic, 'box')}
                ${term('مدت زمان', duration, 'calendar')}
                ${users ? term('تعداد کاربر مجاز', users, 'users') : ''}
                ${devices ? term('محدودیت دستگاه', devices, 'mobileDevice') : ''}
                ${term('سقف IP هم‌زمان', connections, null, 'connections')}
                ${term('تعرفه هر گیگابایت', tariff, null, 'tariff')}
            </dl>
            <div class="purchase-review-estimate">
                <span>مبلغ برآوردی</span>
                <strong id="buy-price">${escapeHtml(estimate)}</strong>
            </div>
        </div>
    </section>`;
}

export function purchaseReviewActionHtml() {
    return `<div class="purchase-review-action" data-phase="ready">
        <button type="button" class="btn btn-primary btn-block" id="do-purchase" aria-describedby="purchase-review-status">
            <span data-review-label>${proceed}</span><span class="arrow" aria-hidden="true">${icon('select', 'class="ico"')}</span>
        </button>
        <p id="purchase-review-status" role="status" aria-atomic="true">${phases.ready[1]}</p>
    </div>`;
}

export function mountPurchaseReview(host, initialPhase) {
    const action = host.querySelector('.purchase-review-action');
    const button = action.querySelector('#do-purchase');
    const label = button.querySelector('[data-review-label]');
    const status = action.querySelector('[role="status"]');
    const price = host.querySelector('#buy-price');
    const connections = host.querySelector('[data-review-term="connections"]');
    const tariff = host.querySelector('[data-review-term="tariff"]');

    function setPhase(phase) {
        const [buttonText, message, blocked] = phases[phase];
        action.dataset.phase = phase;
        label.textContent = buttonText;
        status.textContent = message;
        button.setAttribute('aria-disabled', String(blocked));
    }

    function updateQuote(quote) {
        price.textContent = quote.estimate;
        connections.hidden = quote.connections == null;
        connections.querySelector('dd').textContent = quote.connections ?? '';
        tariff.hidden = quote.tariff == null;
        tariff.querySelector('dd').textContent = quote.tariff ?? '';
    }

    setPhase(initialPhase);
    return { button, setPhase, updateQuote };
}
