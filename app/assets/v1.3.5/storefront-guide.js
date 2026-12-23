import { escapeHtml } from './utils.js?v=0.0.52';

const fallback = `<ol><li>لینک اشتراک را کپی کنید و آن را در اختیار دیگران نگذارید.</li>
    <li>در برنامهٔ اتصال، افزودن اشتراک از کلیپ‌بورد را انتخاب کنید.</li>
    <li>اشتراک را به‌روز کنید، یک سرور را انتخاب کنید و اتصال را بزنید.</li></ol>`;

export async function renderConnectionGuide(container, request, fallbackHtml = fallback) {
    container.classList.add('connection-guide');
    try {
        const { enabled, items } = await request({ view: 'guide' });
        if (!container.isConnected) return;
        if (!enabled) {
            container.innerHTML = '<p role="status">راهنمای اتصال فعلاً غیرفعال است.</p>';
        } else if (items.length) {
            container.innerHTML = items.map(topic => `<article class="card-body">
                ${topic.category ? `<small dir="auto">${escapeHtml(topic.category)}</small>` : ''}
                <h3 dir="auto">${escapeHtml(topic.title)}</h3>
                ${topic.body ? `<p dir="auto">${escapeHtml(topic.body).replaceAll('\n', '<br>')}</p>` : ''}
                ${topic.url ? `<a href="${escapeHtml(topic.url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(topic.linkLabel)}</a>` : ''}
            </article>`).join('');
        } else {
            container.innerHTML = fallbackHtml;
        }
    } catch {
        if (container.isConnected) {
            container.innerHTML = '<p role="status">راهنما دریافت نشد. دوباره این بخش را باز کنید.</p>';
        }
    }
}
