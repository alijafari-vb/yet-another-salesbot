import { escapeHtml } from './utils.js?v=0.0.53';
import { icon } from './icons.js?v=0.0.52';

const LIMIT = 3;
const number = new Intl.NumberFormat('fa-IR');

export function mountCatalogCompare(catalog, rows, describePlan) {
    // Checkout resolves a product code. Do not compare rows that the same code could buy.
    const codes = rows.map(({ button }) => button.dataset.id.trim().toLowerCase());
    const occurrences = new Map();
    for (const code of codes) occurrences.set(code, (occurrences.get(code) || 0) + 1);

    catalog.insertAdjacentHTML('beforebegin', `
        <section class="catalog-compare journey-panel" aria-labelledby="catalog-compare-title">
            <div class="catalog-compare-bar">
                <div>
                    <h3 id="catalog-compare-title" tabindex="-1">مقایسهٔ پلن‌ها</h3>
                    <p class="catalog-compare-status" role="status" aria-atomic="true"></p>
                </div>
                <button type="button" class="btn btn-ghost catalog-compare-open"
                        aria-expanded="false" aria-controls="catalog-compare-results">نمایش مقایسه</button>
            </div>
            <div id="catalog-compare-results" hidden>
                <h4 id="catalog-compare-details" tabindex="-1">جزئیات پلن‌های انتخاب‌شده</h4>
                <p class="catalog-compare-note">قیمت‌ها از کاتالوگ فعلی‌اند. مبلغ خرید هنگام تأیید مشخص می‌شود.</p>
                <div class="catalog-compare-grid"></div>
            </div>
        </section>`);

    const panel = catalog.previousElementSibling;
    const title = panel.querySelector('#catalog-compare-title');
    const open = panel.querySelector('.catalog-compare-open');
    const status = panel.querySelector('[role="status"]');
    const results = panel.querySelector('#catalog-compare-results');
    const grid = panel.querySelector('.catalog-compare-grid');
    const selected = new Set();
    const toggles = new Map();
    const labels = new Map();

    rows.forEach(({ button }, index) => {
        const code = codes[index];
        if (!code || occurrences.get(code) !== 1) {
            button.insertAdjacentHTML('afterend', '<span class="catalog-compare-unavailable">مقایسه در دسترس نیست</span>');
            return;
        }
        // Selection keys are positions in this result, never names or product codes.
        const name = button.querySelector('.plan-name')?.textContent
            || button.querySelector('.plan-title').textContent;
        const label = `پلن ${number.format(index + 1)}، ${name}`;
        labels.set(index, label);
        button.insertAdjacentHTML('afterend', `
            <button type="button" class="catalog-compare-toggle" aria-pressed="false"
                    aria-label="مقایسهٔ ${escapeHtml(label)}">
                <span aria-hidden="true">${icon('check')}</span>مقایسه
            </button>`);
        const toggle = button.nextElementSibling;
        toggles.set(index, toggle);
        toggle.addEventListener('click', () => {
            if (selected.has(index)) selected.delete(index);
            else if (selected.size < LIMIT) selected.add(index);
            else return;
            update();
        });
    });

    function setOpen(expanded) {
        results.hidden = !expanded;
        open.setAttribute('aria-expanded', String(expanded));
        open.textContent = expanded ? 'بستن مقایسه' : 'نمایش مقایسه';
    }

    function updateVisibility() {
        const count = selected.size;
        const full = count === LIMIT;
        let hidden = 0;
        for (const index of selected) {
            if (rows[index].element.hidden) hidden++;
        }
        const summary = count
            ? `${number.format(count)} از ${number.format(LIMIT)} پلن انتخاب شده${full ? '؛ برای افزودن پلن دیگر، یکی را حذف کنید.' : '.'}`
            : (toggles.size ? 'برای مقایسه، تا ۳ پلن را از فهرست انتخاب کنید.' : 'پلنی برای مقایسه در دسترس نیست.');
        const message = hidden ? `${summary} ${number.format(hidden)} پلن در نتایج جست‌وجو دیده نمی‌شود.` : summary;
        if (status.textContent !== message) status.textContent = message;
        for (const label of grid.querySelectorAll('[data-compare-hidden]')) {
            label.hidden = !rows[Number(label.dataset.compareHidden)].element.hidden;
        }
    }

    function update() {
        const count = selected.size;
        const full = count === LIMIT;
        open.disabled = !count;
        for (const [index, toggle] of toggles) {
            toggle.setAttribute('aria-pressed', String(selected.has(index)));
            toggle.setAttribute('aria-disabled', String(full && !selected.has(index)));
        }
        if (!count) setOpen(false);
        if (!results.hidden) renderResults();
        else grid.replaceChildren();
        updateVisibility();
    }

    function renderResults() {
        const plans = Array.from(selected, index => ({ index, ...describePlan(rows[index].plan) }));
        const showUsers = plans.some(plan => plan.users);
        const showDevices = plans.some(plan => plan.devices);
        const fact = (label, value, css = '') =>
            `<div class="${css}"><dt>${label}</dt><dd><bdi>${escapeHtml(value || '—')}</bdi></dd></div>`;
        grid.innerHTML = plans.map(({ index, name, price, traffic, duration, users, devices }) => `
            <article class="catalog-compare-card" aria-labelledby="catalog-compared-${index}">
                <h5 id="catalog-compared-${index}"><bdi>${escapeHtml(name)}</bdi>
                    <span class="catalog-compare-card-meta">
                        <span>پلن ${number.format(index + 1)}</span>
                        <span class="catalog-compare-hidden" data-compare-hidden="${index}" hidden>خارج از نتایج جست‌وجو</span>
                    </span>
                </h5>
                <dl>
                    ${fact('قیمت فعلی', price, 'catalog-compare-price')}
                    ${fact('حجم', traffic)}
                    ${fact('مدت', duration)}
                    ${showUsers ? fact('تعداد کاربر مجاز', users) : ''}
                    ${showDevices ? fact('محدودیت دستگاه', devices) : ''}
                </dl>
                <div class="catalog-compare-actions">
                    <button type="button" class="btn btn-primary" data-choose="${index}"
                            aria-label="انتخاب ${escapeHtml(labels.get(index))}">انتخاب پلن</button>
                    <button type="button" class="btn btn-ghost" data-remove="${index}"
                            aria-label="حذف ${escapeHtml(labels.get(index))} از مقایسه">حذف</button>
                </div>
            </article>
        `).join('');
    }

    open.addEventListener('click', () => {
        const expanded = results.hidden;
        setOpen(expanded);
        if (expanded) {
            renderResults();
            updateVisibility();
            panel.querySelector('#catalog-compare-details').focus();
        }
    });
    grid.addEventListener('click', (event) => {
        const button = event.target.closest('button');
        if (!button || !catalog.isConnected) return;
        if (button.dataset.choose !== undefined) {
            rows[Number(button.dataset.choose)].button.click();
            return;
        }
        const index = Number(button.dataset.remove);
        const position = Array.from(selected).indexOf(index);
        selected.delete(index);
        update();
        const remaining = grid.querySelectorAll('[data-remove]');
        (remaining[Math.min(position, remaining.length - 1)] || title).focus();
    });
    update();
    return updateVisibility;
}
