export function readHistoryCount(value) {
    if (typeof value !== 'number' && (typeof value !== 'string' || !/^\d+$/.test(value))) return null;
    const number = Number(value);
    return Number.isSafeInteger(number) && number >= 0 ? number : null;
}

export function mountHistoryReadContext(view) {
    const status = view.querySelector('#history-read-status');
    const rangeTotal = view.querySelector('#history-range-total');
    const count = view.querySelector('#history-count');
    const label = view.querySelector('#history-range-total-label');
    const number = new Intl.NumberFormat('fa-IR');

    return {
        feedback(message) {
            status.textContent = message;
            rangeTotal.hidden = true;
            count.textContent = '';
            label.textContent = '';
        },
        success(shown, total, page, requestedPage) {
            const moved = page < requestedPage
                ? `صفحهٔ ${number.format(requestedPage)} دیگر در دسترس نبود. صفحهٔ ${number.format(page)} نمایش داده شد. ` : '';
            status.textContent = `${moved}${number.format(shown)} تراکنش در این صفحه`;
            count.textContent = total === null ? '' : number.format(total);
            label.textContent = total === null ? 'تعداد کل بازه در دسترس نیست' : 'تراکنش در کل بازهٔ انتخابی';
            rangeTotal.hidden = false;
        },
    };
}
