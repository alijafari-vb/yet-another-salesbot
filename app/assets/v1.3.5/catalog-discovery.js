import { normalizeDigits } from './utils.js?v=0.0.53';

const number = new Intl.NumberFormat('fa-IR');

function searchText(value) {
    return normalizeDigits(value.normalize('NFKC').toLowerCase())
        .replace(/[يى]/g, 'ی').replace(/ك/g, 'ک').replace(/[آأإٱ]/g, 'ا')
        .replace(/[\p{M}\p{Cf}ـ]/gu, '')
        .replace(/(\d)[,٬](?=\d)/g, '$1').replace(/٫/g, '.')
        .replace(/[^\p{L}\p{N}.]+/gu, ' ').trim();
}

function sortValue(value, unlimited) {
    if (typeof value !== 'number' && (typeof value !== 'string' || value.trim() === '')) return null;
    const n = Number(value);
    if (!Number.isFinite(n) || n < 0) return null;
    return unlimited && n === 0 ? Infinity : n;
}

const facts = '.plan-title, .plan-name, .plan-meta > span, .plan-price .amt';

export function mountCatalogDiscovery(host, catalog, rows, onVisibilityChange) {
    const index = rows.map(({ element, button, plan }, position) => ({
        element,
        position,
        terms: Array.from(button.querySelectorAll(facts), fact => searchText(fact.textContent).replace(/ /g, '')),
        price: sortValue(plan.price, false),
        traffic: sortValue(plan.traffic_gb, true),
        duration: sortValue(plan.time_days, true),
    }));

    host.innerHTML = `
        <section class="catalog-discovery journey-panel" aria-label="پیدا کردن پلن">
            <div class="catalog-discovery-fields">
                <label for="catalog-find">جست‌وجوی پلن
                    <input type="search" id="catalog-find" dir="auto" autocomplete="off"
                           placeholder="نام، حجم، مدت یا قیمت" aria-controls="buy-catalog-results">
                </label>
                <label for="catalog-sort">مرتب‌سازی
                    <select id="catalog-sort" aria-controls="buy-catalog-results" aria-describedby="catalog-sort-note">
                        <option value="default">ترتیب کاتالوگ</option>
                        <option value="price:1">قیمت، کم به زیاد</option>
                        <option value="price:-1">قیمت، زیاد به کم</option>
                        <option value="traffic:1">حجم، کم به زیاد</option>
                        <option value="traffic:-1">حجم، زیاد به کم</option>
                        <option value="duration:1">مدت، کوتاه به بلند</option>
                        <option value="duration:-1">مدت، بلند به کوتاه</option>
                    </select>
                </label>
            </div>
            <div class="catalog-discovery-footer">
                <p role="status" aria-atomic="true" dir="rtl"></p>
                <button type="button" class="btn btn-ghost" disabled>بازنشانی</button>
            </div>
            <p id="catalog-sort-note" hidden></p>
        </section>`;
    const search = host.querySelector('input');
    const sort = host.querySelector('select');
    const reset = host.querySelector('button');
    const status = host.querySelector('[role="status"]');
    const note = host.querySelector('#catalog-sort-note');
    const empty = document.createElement('p');
    empty.className = 'catalog-discovery-empty journey-panel';
    empty.textContent = 'پلنی با این جست‌وجو پیدا نشد. عبارت دیگری وارد کنید یا جست‌وجو را پاک کنید.';
    empty.hidden = true;
    catalog.after(empty);

    function filter() {
        const words = searchText(search.value).split(' ').filter(Boolean);
        let visible = 0;
        for (const row of index) {
            const matches = words.every(word => row.terms.some(term => term.includes(word)));
            if (row.element.hidden === matches) row.element.hidden = !matches;
            if (matches) visible++;
        }
        const message = words.length
            ? `${number.format(visible)} از ${number.format(index.length)} پلن` : `${number.format(index.length)} پلن`;
        if (status.textContent !== message) status.textContent = message;
        empty.hidden = visible !== 0;
        reset.disabled = !search.value && sort.value === 'default';
        onVisibilityChange();
    }

    function reorder() {
        const [field, rawDirection] = sort.value.split(':');
        const direction = Number(rawDirection);
        const order = direction ? index.slice().sort((a, b) => {
            if (a[field] === b[field]) return a.position - b.position;
            if (a[field] === null) return 1;
            if (b[field] === null) return -1;
            return (a[field] < b[field] ? -1 : 1) * direction;
        }) : index;
        const ordered = document.createDocumentFragment();
        for (const { element } of order) ordered.append(element);
        catalog.append(ordered);
        note.hidden = !direction;
        note.textContent = field === 'price' ? 'قیمت نامشخص در انتهای فهرست قرار می‌گیرد.'
            : 'نامحدود بیشترین مقدار است. موارد نامشخص در انتهای فهرست می‌آیند.';
        filter();
    }

    search.addEventListener('input', (event) => {
        if (!event.isComposing) filter();
    });
    search.addEventListener('compositionend', filter);
    search.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || event.isComposing || !search.value) return;
        event.preventDefault();
        search.value = '';
        filter();
    });
    sort.addEventListener('change', reorder);
    reset.addEventListener('click', () => {
        search.value = '';
        sort.value = 'default';
        search.focus();
        reorder();
    });
    filter();
}
