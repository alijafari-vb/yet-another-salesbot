import { normalizeDigits } from './utils.js?v=0.0.52';

const number = new Intl.NumberFormat('fa-IR');

function searchKey(value) {
    return normalizeDigits(value.normalize('NFKC').toLowerCase())
        .replace(/[يى]/g, 'ی').replace(/ك/g, 'ک').replace(/[آأإٱ]/g, 'ا')
        .replace(/[\p{M}\p{Cf}ـ\s]/gu, '');
}

export function mountTrialLocationSearch(host) {
    const list = host.querySelector('#ut-location-list');
    const rows = Array.from(list.children, element => ({
        element,
        name: searchKey(element.querySelector('.ut-location-copy > b').textContent),
    }));
    const input = host.querySelector('#ut-location-search');
    const clear = host.querySelector('#ut-location-clear');
    const status = host.querySelector('#ut-location-count');
    const empty = host.querySelector('#ut-location-empty');
    const unfiltered = `${number.format(rows.length)} موقعیت قابل انتخاب`;

    function filter() {
        const key = searchKey(input.value);
        let visible = 0;
        for (const { element, name } of rows) {
            const matches = name.includes(key);
            element.hidden = !matches;
            if (matches) visible++;
        }
        status.textContent = key ? `${number.format(visible)} از ${number.format(rows.length)} موقعیت` : unfiltered;
        empty.hidden = visible !== 0;
        clear.disabled = input.value === '';
    }

    function reset() {
        input.value = '';
        filter();
        input.focus();
    }

    input.addEventListener('input', filter);
    input.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || event.isComposing || !input.value) return;
        event.preventDefault();
        reset();
    });
    clear.addEventListener('click', reset);
    filter();
}
