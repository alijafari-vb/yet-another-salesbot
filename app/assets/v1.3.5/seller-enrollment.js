import { escapeHtml } from './utils.js?v=0.0.52';

export function sellerEnrollment({ content, request, passwordField, signal, lock, focusHeading }) {
    function render(state, accepted = false) {
        const eligible = state.state === 'eligible';
        const price = new Intl.NumberFormat('fa-IR').format(state.sample);
        const date = eligible ? '' : new Date(state.acceptedAt.replace(' ', 'T') + 'Z').toLocaleDateString('fa-IR');
        const back = '<button type="button" class="btn btn-ghost" data-section="account">حساب شخصی</button>';
        content.innerHTML = `<article class="card auth-card seller-setup"><form class="card-body">
            ${eligible ? `<h2>شروع فروشندگی</h2>
                <p>با همین حساب یک فروشگاه وب بسازید. به خرید قبلی، بات یا دامنه نیاز ندارید.</p>
                <dl><dt>عضویت و راه‌اندازی</dt><dd>رایگان</dd>
                    <dt>قیمت نمونهٔ عمده</dt><dd>${price} تومان</dd>
                    <dt>تسویه</dt><dd>پیش‌پرداخت</dd></dl>
                <p>هر حساب یک پیش‌نویس دارد. فروش عمومی و جذب نماینده فعال نیست. هزینه‌ای دریافت نمی‌شود و مبلغی برای بازگشت وجود ندارد.</p>
                ${passwordField('password', 'رمز عبور', false)}
                <p>با ثبت درخواست، این شرایط را می‌پذیرید. تأیید خودکار است.</p>
                <button class="btn btn-primary" type="submit">ثبت درخواست</button>`
            : `<h2>${accepted ? 'درخواست تأیید شد' : 'فروشگاه من'}</h2>
                <p>مالک فروشگاه · پیش‌نویس خصوصی</p>
                <p>تأیید در ${date} · کد پیگیری <bdi dir="ltr">${escapeHtml(state.reference)}</bdi></p>
                ${accepted ? '<button type="button" class="btn btn-primary" data-seller-space>راه‌اندازی فروشگاه</button>'
                : `<div class="auth-field"><label for="draft-brand">نام فروشگاه</label>
                    <input class="seller-link" id="draft-brand" name="brand" required minlength="2" maxlength="48"
                        value="${escapeHtml(state.brand)}" dir="auto"></div>
                    <p>این نام فقط در پیش‌نویس ذخیره می‌شود. مشتریان هنوز فروشگاه را نمی‌بینند.</p>
                    <button class="btn btn-primary" type="submit">ذخیره پیش‌نویس</button>`}`}
            ${back}</form></article>`;
        focusHeading();
        const form = content.querySelector('form');
        form.onsubmit = async event => {
            event.preventDefault();
            if (accepted || content.getAttribute('aria-busy') === 'true') return;
            lock(true);
            signal();
            try {
                const data = eligible ? { terms: state.terms, sample: String(state.sample), password: form.elements.password.value }
                    : { brand: form.elements.brand.value, revision: state.revision };
                if (eligible) form.elements.password.value = '';
                const result = await request({ session: eligible ? 'seller-apply' : 'seller-save' }, data);
                render(result, eligible);
                if (!eligible) signal('پیش‌نویس ذخیره شد');
            } catch (error) {
                signal(error.status === 401 ? 'رمز یا نشست معتبر نیست. دوباره وارد شوید.'
                    : error.status === 400 ? 'نام را با حرف یا عدد شروع کنید و بین ۲ تا ۴۸ نویسه بنویسید.'
                    : error.status === 429 ? 'چند دقیقه دیگر دوباره تلاش کنید.'
                    : 'وضعیت درخواست را از حساب شخصی دوباره بررسی کنید.');
            } finally {
                lock(false);
            }
        };
    }
    return { open: async () => render(await request({ session: 'seller' }, {})) };
}
