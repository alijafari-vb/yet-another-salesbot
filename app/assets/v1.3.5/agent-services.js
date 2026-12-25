import { escapeHtml, fmtPrice, fmtBytes } from './utils.js?v=0.0.52';
import { sellerWelcome, shopLogoCanvas } from './storefront-brand.js?v=1';

const amount = value => value === null ? 'نامحدود' : fmtPrice(value);
const action = (op, title, attrs = '', kind = 'ghost') =>
    `<button type="button" class="btn btn-${kind}" data-agent-op="${op}" ${attrs}>${title}</button>`;

function shopView(shop) {
    if (!shop) return '';
    const link = (url, label) => /^https:\/\/t\.me\/[A-Za-z0-9_]+(?:\?start=[a-z0-9_]+)?$/.test(url)
        ? `<a class="btn btn-primary" href="${escapeHtml(url)}" target="_blank" rel="noopener noreferrer">${label}</a>` : '';
    const controls = `<details class="seller-guide"><summary>مدیریت اتصال بات</summary>
        <label class="form-row">توکن تازهٔ بات<input data-bot-token type="password" placeholder="BotFather" dir="ltr" autocomplete="off"></label>
        <p>برای چرخش، توکن تازه را وارد کنید. تأیید مالک در همان بات لازم است و کلید وب‌هوک قبلی باطل می‌شود.</p>
        ${action('bot-rotate', 'چرخش توکن', '', 'primary')}
        ${shop.state === 'suspended' ? action('bot-restore', 'بازیابی اتصال', '', 'primary') : action('bot-suspend', 'تعلیق اتصال')}
        ${action('bot-disconnect', 'قطع اتصال', '', 'danger')}
        <p role="alert"></p></details>`;
    if (shop.state === 'active') return `<h3>فروشگاه من</h3>${link(shop.manage, 'ورود به مدیریت')}${link(shop.url, 'مشاهدهٔ بات')}${controls}`;
    if (shop.state === 'suspended') return `<h3>فروشگاه من</h3><p role="status">اتصال بات معلق است و پیام‌ها و ویترین تا بازیابی متوقف‌اند.</p>${controls}`;
    if (shop.state === 'pending') return `<p role="status">تا ۵ دقیقه با حساب مالک وارد بات شوید و شروع را بزنید.</p>
        ${link(shop.url, 'تأیید در بات')}${action('list', 'بررسی وضعیت')}`;
    if (shop.state !== 'ready') return '<p>برای بررسی اتصال بات با پشتیبانی تماس بگیرید.</p>';
    const managed = shop.mode === 'managed';
    const rawToken = shop.mode === 'token';
    return `<details class="card card-body"${managed ? ' data-shop-managed' : ''} data-shop-mode="${rawToken ? 'token' : 'env'}"><summary>راه‌اندازی فروشگاه من</summary>
        <p>${managed ? 'نام و لوگوی فروشگاه را انتخاب کنید. اتصال را در بات خودتان تأیید می‌کنید.'
            : rawToken ? 'نام، لوگو و توکن بات خودتان را وارد کنید. توکن فقط در سمت سرور نگهداری و رمزنگاری می‌شود و اتصال با تأیید مالک در همان بات کامل می‌شود.'
            : 'اختیاری است. فقط بات اختصاص‌یافته به حساب خودتان را متصل کنید.'}</p>
        <label class="form-row">نام فروشگاه<input data-shop-title maxlength="40" value="${escapeHtml(shop.suggestion)}"></label>
        <label class="form-row">لوگو تا ۲ مگابایت<input data-shop-logo type="file" accept="image/png,image/jpeg,image/webp" style="max-width:100%"></label>
        <aside class="shop-intro" data-theme-name="classic">
            <strong>پیش‌نمایش فروشگاه</strong>
            <div class="brand-mark" data-shop-logo-preview hidden></div>
            <p data-shop-welcome dir="auto">${escapeHtml(sellerWelcome(shop.suggestion))}</p>
        </aside>
        ${managed ? '' : '<label class="form-row">توکن بات<input data-shop-token type="password" placeholder="BotFather" dir="ltr" autocomplete="off"></label>'}
        <p>${managed ? '' : rawToken ? 'توکن فقط در درخواست امن به سرور ارسال و رمزنگاری ذخیره می‌شود. ' : 'فقط اثر انگشت توکن ارسال می‌شود. '}لوگو از مرکز به شکل مربع برش می‌خورد.</p>
        ${action('activate', 'ادامه و تأیید در بات', '', 'primary')}<p role="alert"></p></details>`;
}

async function shopLogo(file) {
    if (!file || file.size > 2097152 || !['image/png','image/jpeg','image/webp'].includes(file.type)) throw Error();
    const bitmap = await createImageBitmap(file);
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = 24;
    const ctx = canvas.getContext('2d');
    const side = Math.min(bitmap.width, bitmap.height);
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, 24, 24);
    ctx.drawImage(bitmap, (bitmap.width-side)/2, (bitmap.height-side)/2, side, side, 0, 0, 24, 24);
    bitmap.close();
    // Fixed-size RGB565 keeps even a noisy image inside the account endpoint body limit.
    const pixels = ctx.getImageData(0, 0, 24, 24).data;
    let raw = '';
    for (let i = 0; i < pixels.length; i += 4) {
        const color = (pixels[i] >> 3) << 11 | (pixels[i+1] >> 2) << 5 | pixels[i+2] >> 3;
        raw += String.fromCharCode(color >> 8, color & 255);
    }
    return btoa(raw);
}

async function shopData(panel) {
    const managed = panel.hasAttribute('data-shop-managed');
    const rawToken = panel.dataset.shopMode === 'token';
    const field = managed ? null : panel.querySelector('[data-shop-token]');
    const token = field?.value.trim();
    if (field) field.value = '';
    const title = panel.querySelector('[data-shop-title]').value.trim();
    if ((!managed && !token) || title.length < 2) throw Error();
    const logo = await shopLogo(panel.querySelector('[data-shop-logo]').files[0]);
    const data = { operation: rawToken ? 'connect' : 'activate', title, logo: logo.replaceAll('+','-').replaceAll('/','_') };
    if (managed) return data;
    if (rawToken) return { ...data, token };
    const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(token));
    const proof = Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join('');
    return { ...data, proof };
}

export function agentServices(host, request, mini = false) {
    let pending = false;
    async function load(data) {
        if (pending) return;
        pending = true;
        host.setAttribute('aria-busy', 'true');
        try {
            const info = await request(data);
            if (['activate', 'connect', 'bot-rotate', 'bot-suspend', 'bot-restore', 'bot-disconnect'].includes(data.operation)) {
                host.innerHTML = shopView(info.shop);
                return;
            }
            const quote = info.preview;
            const cursor = ['list', 'refresh'].includes(data.operation) ? data.reference : null;
            const states = { active: 'فعال', expired: 'منقضی', limited: 'پایان حجم', disabled: 'غیرفعال', on_hold: 'منتظر شروع' };
            const recharge = mini ? '#/recharge' : info.recharge;
            const plan = key => info.offers.find(row => row.offer === key);
            host.innerHTML = `<section class="seller-list">
                <h3>اعتبار نمایندگی</h3>
                <p>کیف اصلی · ${amount(info.balance)}<br>قابل استفاده · <strong>${amount(info.available)}</strong>
                    <br>رزرو تا تحویل · ${amount(info.reserved)}</p>
                ${recharge ? `<a class="btn btn-ghost" href="${escapeHtml(recharge)}">شارژ کیف اصلی</a>` : '<p>شارژ از بخش کیف پول در بات اصلی انجام می‌شود.</p>'}
                ${quote ? `<h3>${quote.renewal ? 'پیش‌فاکتور تمدید' : 'پیش‌فاکتور خرید عمده'}</h3>
                    <strong>${escapeHtml(quote.label)} · ${quote.days} روز · ${fmtBytes(quote.bytes)}</strong>
                    ${quote.renewal ? `<p>اشتراک <bdi>#${escapeHtml(quote.source.slice(-8))}</bdi> · فقط زمان تمدید می‌شود.</p>` : ''}
                    <p>${quote.quantity} × ${amount(quote.unit)}<br>جمع · ${amount(quote.total)}</p>
                    <p>با تأیید، مبلغ از اعتبار اصلی کسر می‌شود و تا تحویل به‌صورت رزرو نمایش داده می‌شود.</p>
                    ${info.available !== null && info.available < quote.total ? '<p role="alert">اعتبار کافی نیست.</p>'
                        : action('confirm', 'تأیید و کسر اعتبار', `data-ref="${quote.reference}"`, 'primary')}
                    ${action('list', 'بازگشت')}` : `
                    ${info.confirmed ? '<p role="status">سفارش ثبت شد. برای پیگیری، وضعیت را به‌روز کنید.</p>' : ''}
                    ${shopView(info.shop)}
                    <h3>تعرفهٔ عمده</h3>
                    ${info.offers.map(offer => `<div class="card-body">
                        <strong>${escapeHtml(offer.label)}</strong>
                        <span>${offer.days} روز · ${fmtBytes(offer.bytes)} · ${amount(offer.price)}</span>
                        ${offer.renewal ? `<span>تمدید · ${amount(offer.renewal)}</span>` : ''}
                        <label class="form-row">تعداد اشتراک<input inputmode="numeric" type="number" value="1" min="1" max="20"></label>
                        ${action('preview', 'مشاهدهٔ پیش‌فاکتور', `data-plan="${escapeHtml(offer.offer)}"`, 'primary')}
                    </div>`).join('') || '<p>پلن عمده‌ای فعال نیست.</p>'}
                    <h3>سرویس‌ها و تمدیدهای من</h3>
                    ${action('list', 'به‌روزرسانی وضعیت')}
                    ${info.items.map(item => `<article class="card-body">
                        <strong>${item.renewal ? 'تمدید' : 'اشتراک'} <bdi>#${item.id.slice(-8)}</bdi> · ${escapeHtml(plan(item.offer)?.label || item.offer)}</strong>
                        <span>${amount(item.price)} · ${item.state === 'delivered' ? 'تحویل شد' : item.state === 'review_required' ? 'نیاز به بررسی' : 'در انتظار تحویل'}</span>
                        ${item.expiry ? `<span>${states[item.serviceStatus] || 'وضعیت نامشخص'} · انقضا ${new Date(item.expiry * 1000).toLocaleDateString('fa-IR')} · آخرین مصرف ثبت‌شده ${item.used === null ? 'نامشخص' : fmtBytes(item.used)}${item.limit ? ' از ' + fmtBytes(item.limit) : ''}</span>` : ''}
                        ${item.link ? `<input dir="ltr" aria-label="لینک اشتراک" readonly value="${escapeHtml(item.link)}">
                            ${action('copy', 'کپی لینک')}
                            ${!item.renewal ? action('refresh', 'دریافت مصرف از پنل', `data-source="${item.id}" data-ref="${cursor || ''}"`) : ''}
                            ${!item.renewal && plan(item.offer)?.renewal ? action('preview', 'تمدید اشتراک',
                                `data-plan="${escapeHtml(item.offer)}" data-source="${item.id}"`) : ''}` : ''}
                    </article>`).join('') || '<p>هنوز سفارش عمده ندارید.</p>'}
                    ${info.next ? action('list', 'سفارش‌های قدیمی‌تر', `data-ref="${info.next}"`) : ''}`}
            </section>`;
        } catch {
            if (data.operation === 'activate') {
                host.innerHTML = `<p role="alert">اتصال تأیید نشد. وضعیت بات و اطلاعات واردشده را بررسی کنید.</p>${action('list', 'بررسی وضعیت')}`;
                return;
            }
            host.innerHTML = `<p role="alert">نتیجه تأیید نشد. پیش از خرید مجدد، وضعیت سفارش و اعتبار را بررسی کنید.</p>${action('list', 'بررسی سفارش‌ها')}`;
        } finally {
            pending = false;
            host.removeAttribute('aria-busy');
        }
    }
    host.oninput = ({ target }) => {
        if (!target.matches('[data-shop-title]')) return;
        const title = target.value.trim();
        target.closest('details').querySelector('[data-shop-welcome]').textContent = title ? sellerWelcome(title) : '';
    };
    host.onchange = async ({ target }) => {
        if (!target.matches('[data-shop-logo]')) return;
        const preview = target.closest('details').querySelector('[data-shop-logo-preview]');
        const file = target.files[0];
        preview.hidden = true;
        try {
            const logo = await shopLogo(file);
            if (preview.isConnected && target.files[0] === file) {
                preview.replaceChildren(shopLogoCanvas(logo));
                preview.hidden = false;
            }
        } catch {
            // The submit action presents the actionable validation error.
        }
    };
    host.onclick = async event => {
        const button = event.target.closest('[data-agent-op]');
        if (!button) return;
        event.stopPropagation();
        const { agentOp: operation, ref: reference, plan: offer, source } = button.dataset;
        if (operation === 'activate') {
            const panel = button.closest('details');
            button.disabled = true;
            try {
                const data = await shopData(panel);
                if (host.contains(panel)) await load(data);
            } catch {
                panel.querySelector('[role="alert"]').textContent = panel.hasAttribute('data-shop-managed')
                    ? 'نام فروشگاه و فایل لوگو را بررسی کنید.'
                    : 'نام، فایل لوگو و توکن بات را بررسی و دوباره وارد کنید.';
            } finally { button.disabled = false; }
            return;
        }
        if (operation === 'bot-rotate') {
            const panel = button.closest('details');
            const field = panel.querySelector('[data-bot-token]');
            const token = field?.value.trim();
            if (field) field.value = '';
            if (!token) { panel.querySelector('[role="alert"]').textContent = 'توکن تازهٔ بات را وارد کنید.'; return; }
            button.disabled = true;
            try { await load({ operation: 'bot-rotate', token }); }
            catch { panel.querySelector('[role="alert"]').textContent = 'چرخش توکن انجام نشد. توکن و وضعیت اتصال را بررسی کنید.'; }
            finally { button.disabled = false; }
            return;
        }
        if (['bot-suspend', 'bot-restore', 'bot-disconnect'].includes(operation)) {
            if (operation === 'bot-disconnect' && !confirm('اتصال بات قطع شود و ویترین تا اتصال دوباره غیرفعال بماند؟')) return;
            await load({ operation });
            return;
        }
        if (operation === 'copy') {
            const input = button.previousElementSibling;
            input.select();
            try {
                await navigator.clipboard.writeText(input.value);
                button.textContent = 'کپی شد';
            } catch { input.focus(); }
            return;
        }
        const body = { operation };
        if (reference) body.reference = reference;
        if (operation === 'refresh') body.source = source;
        if (operation === 'preview') {
            const field = button.parentElement.querySelector('input');
            if (!source && (!field.value || !field.reportValidity())) return;
            body.offer = offer;
            body.quantity = source ? '1' : field.value;
            if (source) body.source = source;
        }
        await load(body);
        host.scrollIntoView({ block: 'start' });
    };
    return load({ operation: 'list' });
}
