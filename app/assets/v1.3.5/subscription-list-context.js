import { fmtNumber } from './utils.js?v=0.0.53';

export function mountSubscriptionListContext(view, reset) {
    const context = view.querySelector('#services-list-context');
    const chips = context.querySelector('ul');
    const button = context.querySelector('button');
    const label = view.querySelector('#services-results-label');
    const count = view.querySelector('#services-count');
    button.addEventListener('click', reset);

    return {
        filters({ active, searching, pending, searchAll, status, sort, ascending, page }) {
            const labels = [];
            if (searchAll) labels.push('همهٔ اشتراک‌ها، فقط مشاهده');
            if (pending) labels.push('در انتظار جستجو');
            else if (searching) labels.push('جستجو فعال');
            if (status) labels.push(`وضعیت ${status}`);
            if (sort) labels.push(`ترتیب ${sort}${ascending ? '، صعودی' : '، نزولی'}`);
            if (page > 1) labels.push(`صفحهٔ ${fmtNumber(page)}`);
            chips.replaceChildren(...labels.map(text => {
                const chip = document.createElement('li');
                chip.textContent = text;
                return chip;
            }));
            button.textContent = searchAll ? 'بازگشت به اشتراک‌های من' : 'بازنشانی فیلترها';
            context.hidden = !active;
        },
        feedback(message) {
            label.textContent = message;
            count.textContent = '';
            count.hidden = true;
        },
        results(shown, total, filtered) {
            label.textContent = `${fmtNumber(shown)} اشتراک در این صفحه`;
            count.textContent = filtered ? `${fmtNumber(total)} نتیجه در همهٔ صفحه‌ها`
                : `${fmtNumber(total)} اشتراک در فهرست من`;
            count.hidden = false;
        },
    };
}
