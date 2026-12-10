import { escapeHtml } from './utils.js?v=0.0.53';

export function mountTicketListContext(view, statuses, showCount) {
    const region = view.querySelector('#tk-page-filter');
    const empty = view.querySelector('#tk-filter-empty');
    region.innerHTML = `
        <p id="tk-filter-scope">فیلتر وضعیت فقط روی تیکت‌های این صفحه اعمال می‌شود.</p>
        <div class="tk-page-filter-options" role="group" aria-label="فیلتر وضعیت تیکت"
             aria-describedby="tk-filter-scope">
            <button type="button" class="btn btn-ghost" data-status="" aria-pressed="true" aria-controls="tk-list">همهٔ وضعیت‌ها</button>
            ${statuses.map(({ key, text }) => `
                <button type="button" class="btn btn-ghost" data-status="${key}" aria-pressed="false"
                        aria-controls="tk-list">${escapeHtml(text)}</button>`).join('')}
        </div>`;
    empty.innerHTML = `
        <h3>تیکتی با این وضعیت در این صفحه نیست</h3>
        <button type="button" class="btn btn-ghost">پاک کردن فیلتر</button>`;

    const buttons = Array.from(region.querySelectorAll('button'));
    let rows = [];

    function select(key) {
        let count = 0;
        for (const { element, status } of rows) {
            const shown = !key || status === key;
            element.hidden = !shown;
            if (shown) count++;
        }
        for (const button of buttons) button.setAttribute('aria-pressed', String(button.dataset.status === key));
        empty.hidden = count > 0 || !rows.length;
        if (rows.length) showCount(count, rows.length);
    }

    for (const button of buttons) button.addEventListener('click', () => select(button.dataset.status));
    empty.querySelector('button').addEventListener('click', () => {
        select('');
        buttons[0].focus();
    });

    return {
        setRows(next) {
            rows = next;
            region.hidden = rows.length === 0;
            select('');
        },
    };
}
