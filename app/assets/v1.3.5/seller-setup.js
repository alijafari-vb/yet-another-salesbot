import { escapeHtml } from './utils.js?v=0.0.52';

const money = value => new Intl.NumberFormat('fa-IR').format(value) + ' تومان';
const digits = value => value.trim().replace(/[۰-۹٠-٩]/g, digit => String(digit.charCodeAt(0) & 15));
const submit = (value, label, style = 'primary') =>
    `<button class="btn btn-${style}" type="submit" value="${value}">${label}</button>`;
const priceField = (field, label, value) => `<label class="setup-input">${label}
    <input class="seller-link" dir="ltr" name="${field}" inputmode="numeric" maxlength="10" value="${escapeHtml(value)}"></label>`;

const themes = { classic: 'ساده', sea: 'آبی دریا', forest: 'سبز جنگل', plum: 'بنفش آلو' };

export function shopIntro(style) {
    if (!style || (!style.headline && !style.guide)) return '';
    const theme = Object.hasOwn(themes, style.theme) ? style.theme : 'classic';
    return `<aside class="shop-intro" data-theme-name="${theme}">
        ${style.headline ? `<strong dir="auto">${escapeHtml(style.headline)}</strong>` : ''}
        ${style.guide ? `<p dir="auto">${escapeHtml(style.guide)}</p>` : ''}
        </aside>`;
}

function publication(state, confirming) {
    if (state.setup.publishedRevision === state.revision) return '<h3 data-published>فروشگاه منتشر شد</h3>';
    if (state.membership.status !== 'active') return '<p>انتشار به عضویت فعال نیاز دارد.</p>';
    if ([...state.brand].length > 40) return '<p>برای انتشار، نام فروشگاه را به ۴۰ نویسه یا کمتر کاهش دهید.</p>';
    return confirming
        ? `<p>با انتشار، مشتریان می‌توانند با همین قیمت سفارش بدهند. مبلغ به مقصد تأییدشدهٔ فروشگاه واریز می‌شود.</p>
            ${submit('publish', 'تأیید انتشار')}${submit('cancel', 'لغو', 'ghost')}`
        : submit('confirm', state.setup.publishedRevision ? 'انتشار تغییرات' : 'انتشار فروشگاه');
}

function historyPanel(state) {
    const history = state.setup.history;
    if (!history || state.membership.status !== 'active') return '';
    const { visible, previous } = history;
    return `<details class="setup-preview" data-brand-history>
        <summary>بازگردانی ظاهر فروشگاه</summary>
        <p>در حال نمایش · ${escapeHtml(visible.name)} · نسخهٔ ${escapeHtml(visible.revision)}</p>
        <h3>ظاهر قبلی · ${escapeHtml(previous.name)} · نسخهٔ ${escapeHtml(previous.revision)}</h3>
        ${shopIntro(previous.appearance)}
        <p>فقط نام، قالب و پیام‌ها عوض می‌شوند. قیمت، سفارش‌ها و پیش‌نویس شما تغییر نمی‌کنند.</p>
        ${submit('restore', 'تأیید بازگردانی ظاهر')}</details>`;
}

function preview(state, confirming) {
    const { offers, offer, price, renewal, receipt } = state.setup;
    if (state.setup.publishedRevision === state.revision) {
        return `<div class="setup-preview">${publication(state, false)}
            <strong>${escapeHtml(state.setup.history?.visible.name ?? state.brand)}</strong>
            <p>${escapeHtml(receipt.label)} · ${money(receipt.price)}</p></div>
            ${submit('product', 'ویرایش محصول و قیمت', 'ghost')}`;
    }
    const product = offers.find(item => item.id === offer);
    return `<div class="setup-preview">
        <h3>${escapeHtml(state.brand)}</h3>
        <strong>${escapeHtml(product.label)}</strong>
        <dl><dt>خرید</dt><dd>${money(price)}</dd><dt>تمدید</dt><dd>${money(renewal)}</dd></dl>
        </div>
        <p>آزمایش، پرداخت یا تحویل واقعی ندارد و اعتبار شما تغییر نمی‌کند.</p>
        ${receipt ? `<section class="setup-receipt" data-trial-receipt>
            <h3>خرید آزمایشی موفق بود</h3>
            <p>${escapeHtml(receipt.label)} · ${money(receipt.price)}</p>
            <p>سود نمونهٔ فروش · ${money(receipt.price - receipt.cost)}</p>
            <p>کد رسید <bdi dir="ltr">${escapeHtml(receipt.id)}</bdi></p>
            </section>
            ${publication(state, confirming)}`
        : state.membership.status !== 'active' ? '<p>خرید آزمایشی به عضویت فعال نیاز دارد.</p>'
        : confirming ? `<p>خرید ${escapeHtml(product.label)} به مبلغ ${money(price)} را شبیه‌سازی می‌کنید؟</p>
            ${submit('trial', 'تأیید خرید آزمایشی')}${submit('cancel', 'لغو', 'ghost')}`
        : submit('confirm', 'خرید آزمایشی')}
        ${submit('product', 'ویرایش محصول و قیمت', 'ghost')}`;
}

function productFields(setup) {
    return `<label class="setup-input">محصول
        <select name="offer" class="seller-link">
            <option value="">انتخاب کنید</option>
            ${setup.offers.map(item => `<option value="${escapeHtml(item.id)}" ${item.id === setup.offer ? 'selected' : ''}>${escapeHtml(item.label)}</option>`).join('')}
        </select></label>
        ${setup.offers.length ? '<p>مبلغ‌ها به تومان است. قیمت فروش و تمدید را کمتر از نرخ عمده وارد نکنید.</p>' : '<p>فعلاً محصول قابل فروش نیست.</p>'}
        ${priceField('price', 'قیمت فروش', setup.price)}
        ${priceField('renewal', 'قیمت تمدید', setup.renewal)}
        <div data-profit></div>
        ${submit('preview', 'پیش‌نمایش فروشگاه')}${submit('brand', 'ویرایش نام فروشگاه', 'ghost')}`;
}

export function sellerSetup({ content, request, lock, focusHeading, membership, back }, state, confirming = false) {
    const { setup } = state;
    const { step, slug } = setup;
    const style = setup.appearance || { theme: 'classic', headline: '', guide: '' };
    const displayed = setup.publishedRevision === state.revision && setup.history ? setup.history.visible.appearance : style;
    const titles = { brand: '۱ از ۳ · نام و ظاهر', product: '۲ از ۳ · محصول و قیمت', preview: '۳ از ۳ · پیش‌نمایش فروشگاه' };
    const address = new URL('../s/' + slug.slice(2), location.href);
    const live = setup.publishedRevision;
    content.innerHTML = `<article class="card auth-card seller-setup"><form class="card-body" data-setup-step="${escapeHtml(step)}">
        <h2>فروشگاه من</h2>
        <p>مالک فروشگاه · ${!live ? 'پیش‌نویس خصوصی' : live === state.revision ? 'نسخهٔ عمومی' : 'تغییرات منتشرنشده'}</p>
        <strong class="setup-step">${titles[step]}</strong>
        ${step === 'brand' ? `<label class="setup-input">نام فروشگاه
            <input class="seller-link" name="brand" maxlength="48" value="${escapeHtml(state.brand)}" dir="auto"></label>
            <label class="setup-input">قالب فروشگاه
                <select class="seller-link" name="theme">${Object.entries(themes).map(([id, title]) =>
                    `<option value="${id}" ${style.theme === id ? 'selected' : ''}>${title}</option>`).join('')}</select></label>
            <label class="setup-input">پیام خوشامد
                <input class="seller-link" name="headline" maxlength="64" dir="auto" value="${escapeHtml(style.headline)}"></label>
            <label class="setup-input">راهنمای خرید
                <input class="seller-link" name="guide" maxlength="160" dir="auto" value="${escapeHtml(style.guide)}"></label>
            <div data-intro-preview>${shopIntro(style)}</div>
            ${submit('product', 'انتخاب محصول')}`
            : step === 'product' ? productFields(setup) : shopIntro(displayed) + preview(state, confirming)}
        ${step === 'preview' && !confirming ? historyPanel(state) : ''}
        <p role="status" data-save-status></p>
        <button type="button" class="btn btn-ghost" data-seller-space hidden>دریافت نسخهٔ تازه</button>
        ${step !== 'preview' ? submit('save', 'ذخیره پیش‌نویس', 'ghost') : ''}
        <label class="setup-input">آدرس رایگان فروشگاه
            <textarea class="seller-link" rows="2" dir="ltr" data-setup-url readonly>${escapeHtml(address.href)}</textarea></label>
        <p>${live ? 'این لینک را برای مشتری بفرستید. تغییرات بعدی تا تأیید انتشار خصوصی می‌ماند.' : 'این آدرس فعلاً فقط برای شماست. با همین حساب در دستگاه دیگر ادامه دهید.'}</p>
        ${live ? `<a class="btn btn-primary" href="${escapeHtml(address.href)}" target="_blank" rel="noopener">دید مشتری</a>` : ''}
        <button type="button" class="btn btn-ghost" data-copy-setup>کپی آدرس</button>
        ${live ? '<button type="button" class="btn btn-ghost" data-section="transfer">تأیید واریز</button>' : ''}
        ${state.membership?.wholesaleBound || live ? '<button type="button" class="btn btn-ghost" data-section="wholesale">صورتحساب عمده</button>' : ''}
        ${membership(state.membership)}
        <p>کد پیگیری <bdi dir="ltr">${escapeHtml(state.reference)}</bdi></p>
        ${back}</form></article>`;
    const form = content.querySelector('form');
    const status = form.querySelector('[data-save-status]');
    const fields = form.elements;
    const appearance = () => ({ theme: fields.theme.value, headline: fields.headline.value.trim(), guide: fields.guide.value.trim() });
    focusHeading();
    form.querySelector('[data-copy-setup]').onclick = async event => {
        event.stopPropagation();
        const input = form.querySelector('[data-setup-url]');
        input.select();
        try {
            await navigator.clipboard.writeText(input.value);
            status.textContent = 'آدرس کپی شد';
        } catch (_) {
            status.textContent = 'آدرس را کپی کنید.';
        }
    };
    const selected = () => setup.offers.find(item => item.id === fields.offer?.value);
    const valid = (value, cost) => /^[1-9][0-9]{0,9}$/.test(value) && Number(value) >= cost && Number(value) <= 1e9;
    function totals() {
        const product = selected();
        const profit = (input, cost) => valid(digits(input.value), cost) ? money(Number(digits(input.value)) - cost) : '—';
        form.querySelector('[data-profit]').innerHTML = product ? `<dl>
            <dt>عمدهٔ خرید</dt><dd>${money(product.cost)}</dd>
            <dt>سود فروش</dt><dd>${profit(fields.price, product.cost)}</dd>
            <dt>عمدهٔ تمدید</dt><dd>${money(product.renewalCost)}</dd>
            <dt>سود تمدید</dt><dd>${profit(fields.renewal, product.renewalCost)}</dd></dl>` : '';
    }
    if (step === 'product') totals();
    let timer;
    let queue = Promise.resolve();
    let revision = String(state.revision);
    let stale = false;
    let edits = 0;
    let saved = 0;
    // Flush pending input before an in-app navigation replaces the form.
    form.flushSetup = async () => {
        if (saved === edits) return true;
        if (stale) return window.confirm('تغییرات این دستگاه ذخیره نشده است. از صفحه خارج می‌شوید؟');
        await save('save');
        return saved === edits || window.confirm('ذخیره انجام نشد. از صفحه خارج می‌شوید؟');
    };
    function save(action) {
        const version = edits;
        clearTimeout(timer);
        const data = {
            ...(step === 'brand' ? appearance() : {}),
            brand: fields.brand?.value.trim() ?? state.brand, step: action === 'save' ? step : action,
            offer: fields.offer?.value ?? setup.offer, price: digits(fields.price?.value ?? setup.price),
            renewal: digits(fields.renewal?.value ?? setup.renewal),
        };
        if (step === 'product') {
            const item = selected();
            if ((!item && (data.price || data.renewal || action === 'preview'))
                || ((data.price || action === 'preview') && !valid(data.price, item?.cost))
                || ((data.renewal || action === 'preview') && !valid(data.renewal, item?.renewalCost))) {
                status.textContent = 'محصول را انتخاب کنید و قیمت‌ها را بین نرخ عمده و یک میلیارد تومان بنویسید.';
                return;
            }
        }
        queue = queue.then(async () => {
            if (stale || !form.isConnected) return;
            status.textContent = 'در حال ذخیره…';
            try {
                const result = action === 'restore'
                    ? await request({ session: 'seller-restore' }, { revision, generation: setup.history.generation })
                    : action === 'publish'
                    ? await request({ session: 'seller-publish' }, { revision, slug, receipt: setup.receipt.id })
                    : action === 'trial'
                    ? await request({ session: 'seller-trial' }, { revision, slug })
                    : await request({ session: 'seller-setup' }, { revision, ...data });
                revision = String(result.revision);
                if (!form.isConnected) return;
                if (action === 'restore') {
                    sellerSetup({ content, request, lock, focusHeading, membership, back }, result);
                    content.querySelector('[data-save-status]').textContent = 'ظاهر فروشگاه بازگردانده شد';
                } else if (action !== 'save') sellerSetup({ content, request, lock, focusHeading, membership, back }, result);
                else {
                    saved = version;
                    if (version === edits) status.textContent = 'پیش‌نویس ذخیره شد';
                }
            } catch (error) {
                stale = error.status === 409;
                form.querySelector('[data-seller-space]').hidden = !stale;
                status.textContent = action === 'publish' && stale ? 'انتشار انجام نشد. نسخهٔ تازه را بگیرید و آمادگی مقصد فروش، اعتبار و وضعیت عضویت را بررسی کنید.'
                    : stale ? 'نسخه یا شرایط تغییر کرده است. پیش از دریافت نسخهٔ تازه، تغییرات خود را یادداشت کنید.'
                    : error.status === 400 ? 'نام را با حرف یا عدد شروع کنید و بین ۲ تا ۴۸ نویسه بنویسید.'
                    : 'ذخیره تأیید نشد. دوباره تلاش کنید.';
            }
        });
        return queue;
    }
    form.oninput = event => {
        if (stale) return;
        edits++;
        if (step === 'brand') form.querySelector('[data-intro-preview]').innerHTML = shopIntro(appearance());
        if (step === 'product') {
            if (event.target === fields.offer) fields.price.value = fields.renewal.value = '';
            totals();
        }
        clearTimeout(timer);
        status.textContent = 'تغییرات ذخیره نشده است';
        timer = setTimeout(() => save('save'), 450);
    };
    form.onsubmit = async event => {
        event.preventDefault();
        if (stale || content.getAttribute('aria-busy') === 'true') return;
        const action = event.submitter?.value || 'save';
        if (action === 'confirm' || action === 'cancel') {
            return sellerSetup({ content, request, lock, focusHeading, membership, back }, state, action === 'confirm');
        }
        lock(true);
        try {
            await save(action);
        } finally {
            lock(false);
        }
    };
}
