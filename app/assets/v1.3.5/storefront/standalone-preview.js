import { createStorefrontReadController } from './storefront-read-controller.js';

const root = document.getElementById('storefront');
const input = document.getElementById('store-reference');
const form = input.form;
const copy = {
    en: ['Local storefront preview', 'Store reference', 'Open store'],
    fa: ['پیش‌نمایش محلی فروشگاه', 'مرجع فروشگاه', 'باز کردن فروشگاه'],
};

const endpoint = new URL('./publication', import.meta.url);
const controller = createStorefrontReadController(root, async (reference, { signal }) => {
    const url = new URL(endpoint);
    url.searchParams.set('store', reference);
    const response = await fetch(url, {
        signal, mode: 'same-origin', credentials: 'omit', cache: 'no-store', redirect: 'error',
        headers: { Accept: 'application/json' },
    });
    if (!response.ok) throw new Error('Storefront read failed');
    return response.json();
});

function showCurrent() {
    const params = new URLSearchParams(location.search);
    const references = params.getAll('store');
    const reference = references.length === 1 ? references[0] : '';
    input.value = reference;
    void controller.open(reference, { locale: params.get('lang') });
}

const appearance = new MutationObserver(() => {
    const frame = root.querySelector('.sf-root');
    if (!frame) return;
    const labels = copy[frame.lang];
    document.documentElement.lang = frame.lang;
    document.documentElement.dir = frame.dir;
    document.documentElement.dataset.previewTheme = frame.dataset.theme;
    document.title = labels[0];
    document.getElementById('preview-label').textContent = labels[0];
    form.querySelector('label').textContent = labels[1];
    form.querySelector('button').textContent = labels[2];
});

appearance.observe(root, { childList: true, subtree: true });
form.addEventListener('submit', event => {
    event.preventDefault();
    const url = new URL(form.action);
    url.searchParams.set('store', input.value);
    if (document.documentElement.lang === 'fa') url.searchParams.set('lang', 'fa');
    if (url.href !== location.href) history.pushState(null, '', url);
    showCurrent();
});
window.addEventListener('popstate', showCurrent);
window.addEventListener('pagehide', event => {
    if (event.persisted) return;
    appearance.disconnect();
    controller.dispose();
});
showCurrent();
