import { escapeHtml, fmtNumber } from './utils.js?v=0.0.52';

export function durationCardsHtml(tariffs, selected) {
    const options = Object.entries(tariffs || {}).filter(([days, price]) => Number.isInteger(Number(days)) && Number(days) > 0 && price !== null && Number.isFinite(Number(price)) && Number(price) >= 0);
    return `<div class="custom-duration-options" role="radiogroup" aria-label="مدت سرویس">
        ${options.map(([days, price]) => `<button type="button" class="custom-duration-option${Number(days) === Number(selected) ? ' is-selected' : ''}" role="radio" aria-checked="${Number(days) === Number(selected)}" tabindex="${Number(days) === Number(selected) ? '0' : '-1'}" data-duration="${Number(days)}">
            <span class="custom-duration-heading"><strong>${escapeHtml(fmtNumber(days))} روز</strong><span class="custom-duration-check" aria-hidden="true">✓</span></span>
            <span class="custom-duration-tariff"><b>${escapeHtml(fmtNumber(price))}</b> تومان برای هر گیگابایت</span>
        </button>`).join('')}
    </div>`;
}

export function bindDurationCards(root, onChange) {
    const cards = Array.from(root.querySelectorAll('[data-duration]'));
    const select = (card) => {
        if (card.getAttribute('aria-checked') === 'true') return;
        cards.forEach((option) => {
            const active = option === card;
            option.classList.toggle('is-selected', active);
            option.setAttribute('aria-checked', String(active));
            option.tabIndex = active ? 0 : -1;
        });
        onChange(Number(card.dataset.duration));
    };
    cards.forEach((card, index) => {
        card.addEventListener('click', () => select(card));
        card.addEventListener('keydown', (event) => {
            let next;
            if (event.key === 'ArrowLeft' || event.key === 'ArrowDown') next = (index + 1) % cards.length;
            if (event.key === 'ArrowRight' || event.key === 'ArrowUp') next = (index - 1 + cards.length) % cards.length;
            if (event.key === 'Home') next = 0;
            if (event.key === 'End') next = cards.length - 1;
            if (next === undefined) return;
            event.preventDefault();
            cards[next].focus();
            select(cards[next]);
        });
    });
}

export function priceBreakdownLines(breakdown) {
    if (!breakdown || typeof breakdown !== 'object') return [];
    const amount = value => Number.isFinite(Number(value)) ? `${fmtNumber(Number(value))} تومان` : '—';
    const lines = [];
    lines.push(['پایه', amount(breakdown.base || 0)]);
    const volume = breakdown.volume || {};
    lines.push(['حجم', `${fmtNumber(Number(volume.quantity || 0))} گیگابایت × ${amount(volume.unit || 0)} = ${amount(volume.amount || 0)}`]);
    const time = breakdown.time || {};
    lines.push(['زمان', `${fmtNumber(Number(time.quantity || 0))} روز × ${amount(time.unit || 0)} = ${amount(time.amount || 0)}`]);
    const ip = breakdown.ip || {};
    lines.push(['IP', `${fmtNumber(Number(ip.quantity || 0))} × ${amount(ip.unit || 0)} = ${amount(ip.amount || 0)}`]);
    const currency = breakdown.currency || {};
    if (currency.enabled) {
        const adjustment = Number(currency.adjustment || 0);
        lines.push(['ارز', `${currency.pair || ''} · ضریب ${Number(currency.multiplier || 1).toFixed(4)} · ${adjustment >= 0 ? '+' : '−'}${amount(Math.abs(adjustment))}${currency.version ? ` · نسخهٔ نرخ ${currency.version}` : ''}`]);
    } else {
        lines.push(['ارز', `تومان${currency.version ? ` · نسخهٔ نرخ ${currency.version}` : ''}`]);
    }
    for (const discount of breakdown.discounts || []) {
        lines.push([`تخفیف ${discount.label || discount.source || ''}`, `−${amount(discount.amount || 0)}${discount.capped ? ' (تا سقف مبلغ)' : ''}`]);
    }
    if (!(breakdown.discounts || []).length) lines.push(['تخفیف', '۰ تومان']);
    const rounding = Number(breakdown.rounding || 0);
    if (Math.abs(rounding) > 0.009) lines.push(['گرد کردن نرخ', `${rounding >= 0 ? '+' : '−'}${amount(Math.abs(rounding))}`]);
    lines.push(['مبلغ نهایی', amount(breakdown.final || 0)]);
    return lines;
}

export function priceBreakdownHtml(breakdown) {
    const lines = priceBreakdownLines(breakdown);
    if (!lines.length) return '';
    return `<div class="custom-price-breakdown" data-price-breakdown>${lines.map(([label, value]) =>
        `<div class="kv"><span class="kv-label">${escapeHtml(label)}</span><span class="kv-value">${escapeHtml(value)}</span></div>`).join('')}</div>`;
}

export function customPriceSummaryHtml() {
    return `<div class="custom-price-summary mt-md" data-price-summary aria-busy="true">
        <div class="kv"><span class="kv-label">حجم انتخاب‌شده</span><span class="kv-value" data-price-volume>—</span></div>
        <div class="kv"><span class="kv-label">مدت انتخاب‌شده</span><span class="kv-value" data-price-days>—</span></div>
        <div class="kv"><span class="kv-label">قیمت هر گیگابایت</span><span class="kv-value" data-price-tariff>—</span></div>
        <div class="kv custom-price-total"><span class="kv-label">مبلغ کل</span><strong class="kv-value" data-price-total aria-live="polite">—</strong></div>
        <div data-price-breakdown-host></div>
        <p class="custom-price-status" data-price-status role="status" aria-live="polite"></p>
    </div>`;
}

export function updateCustomPriceSummary(root, { volume, days, tariff = null, total = null, state = 'loading', message = '', breakdown = null, rateVersion = '' }) {
    root.setAttribute('aria-busy', String(state === 'loading'));
    root.dataset.state = state;
    root.querySelector('[data-price-volume]').textContent = Number.isFinite(volume) ? `${fmtNumber(volume)} گیگابایت` : '—';
    root.querySelector('[data-price-days]').textContent = Number.isFinite(days) ? `${fmtNumber(days)} روز` : '—';
    root.querySelector('[data-price-tariff]').textContent = tariff !== null ? `${fmtNumber(tariff)} تومان` : '—';
    root.querySelector('[data-price-total]').textContent = total !== null ? `${fmtNumber(total)} تومان` : '—';
    const host = root.querySelector('[data-price-breakdown-host]');
    if (host) {
        host.innerHTML = breakdown ? priceBreakdownHtml(breakdown) : '';
        if (!breakdown && rateVersion) {
            host.innerHTML = `<div class="kv"><span class="kv-label">نسخهٔ نرخ</span><span class="kv-value">${escapeHtml(rateVersion)}</span></div>`;
        }
    }
    root.querySelector('[data-price-status]').textContent = message || (state === 'loading' ? 'در حال دریافت قیمت…' : '');
}
