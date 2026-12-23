import { agentServices } from './agent-services.js?v=4';
import { sellerSetup } from './seller-setup.js?v=5';
import { escapeHtml } from './utils.js?v=0.0.52';

const money = amount => new Intl.NumberFormat('fa-IR').format(amount) + ' تومان';
const date = value => new Date(value.replace(' ', 'T') + 'Z').toLocaleString('fa-IR', { dateStyle: 'short', timeStyle: 'short' });
const back = '<button type="button" class="btn btn-ghost" data-section="account">حساب شخصی</button>';

function membership(info) {
    if (!info) return '';
    const status = { active: 'فعال', suspended: 'تعلیق‌شده', expired: 'منقضی' };
    const support = info.support === 'seller' ? 'پشتیبانی فروشگاه' : 'پشتیبانی پلتفرم';
    const expires = info.expiresAt === null ? 'بدون انقضا'
        : new Date(info.expiresAt * 1000).toLocaleString('fa-IR', { dateStyle: 'short', timeStyle: 'short' });
    return `<section class="seller-membership" aria-label="عضویت فروشندگی">
        <dl><dt>سطح عضویت</dt><dd>${info.level === 'plus' ? 'پلاس' : 'استاندارد'}</dd>
            <dt>وضعیت</dt><dd>${status[info.status] ?? 'نامشخص'}</dd>
            <dt>پایان اعتبار</dt><dd>${expires}</dd>
            <dt>سفارش‌های قبلی</dt><dd>${support}</dd></dl>
        ${info.reason ? `<p>دلیل تغییر · ${escapeHtml(info.reason)}</p>` : ''}
        ${info.status === 'active' ? '' : '<p>فروش جدید متوقف است. سفارش‌های قبلی محفوظ‌اند و می‌توانید پیش‌نویس خصوصی را ویرایش کنید.</p>'}
    </section>`;
}

function review(state, confirming) {
    const title = { pending: 'در انتظار بررسی', rejected: 'درخواست رد شد', withdrawn: 'درخواست لغو شد' };
    const pending = state.state === 'pending';
    const fee = state.fee ? money(state.fee) : 'رایگان';
    return `<h2>${confirming ? 'از درخواست انصراف می‌دهید؟' : title[state.state]}</h2>
        <p>ثبت در ${date(state.submittedAt)} · کد پیگیری <bdi dir="ltr">${escapeHtml(state.reference)}</bdi></p>
        <dl><dt>هزینهٔ درخواست</dt><dd>${fee}</dd></dl>
        ${state.reason ? `<p>دلیل تصمیم · ${escapeHtml(state.reason)}</p>` : ''}
        ${!pending && state.fee ? '<p>تمام هزینه به اعتبار درخواست شما برگشت.</p>' : ''}
        ${pending && state.fee ? '<p>در صورت رد یا انصراف، تمام هزینه به اعتبار درخواست شما برمی‌گردد.</p>' : ''}
        ${!pending ? '' : confirming
            ? '<button class="btn btn-primary" type="submit">تأیید انصراف</button><button type="button" data-seller-space class="btn btn-ghost">بازگشت</button>'
            : '<p>نتیجهٔ بررسی را در همین صفحه می‌بینید.</p><button class="btn btn-ghost" type="submit">انصراف از درخواست</button>'}`;
}

export function sellerEnrollment({ content, request, passwordField, signal, lock, focusHeading }) {
    function render(state, accepted = false, confirming = false) {
        if (state.state === 'draft' && state.setup && !accepted) {
            return sellerSetup({ content, request, lock, focusHeading, membership, back }, state);
        }
        if (state.state.startsWith('agent-')) {
            const eligible = state.state === 'agent-eligible';
            const title = state.state === 'agent-member' ? 'نمایندگی من' : 'درخواست نمایندگی';
            const details = state.state === 'agent-link'
                ? '<p>در حساب شخصی، تلگرام را با اجازهٔ ورود متصل کنید تا وضعیت نمایندگی همان حساب بررسی شود.</p>'
                : state.state === 'agent-review'
                    ? '<p>تا تعیین تکلیف درخواست قبلی، هزینهٔ دیگری از کیف پول اصلی کسر نمی‌شود.</p>'
                : state.state === 'agent-closed' ? '<p>در حال حاضر ثبت درخواست جدید بسته است.</p>'
                : state.state === 'agent-member'
                    ? `<p>${state.level === 'n2' ? 'نمایندهٔ پیشرفته' : 'نمایندهٔ عادی'} · ${state.expired ? 'منقضی' : 'فعال'}</p>`
                    : state.state === 'agent-pending' ? '<p>درخواست شما در انتظار بررسی است. نتیجه در همین صفحه نمایش داده می‌شود.</p>'
                    : `${state.rejected ? '<p>درخواست قبلی رد شد.</p>' : ''}
                        <p>برای نمایندگی به ساخت فروشگاه اختصاصی نیاز ندارید.</p>
                        <p>${state.fee ? 'هزینهٔ درخواست از کیف پول اصلی کسر می‌شود و در صورت رد برمی‌گردد.' : 'درخواست رایگان است.'}</p>
                        <strong>${money(state.fee)}</strong>
                        ${state.sufficient ? '<label>توضیحات درخواست<textarea name="description" maxlength="500" required></textarea></label>' +
                            passwordField('password', 'رمز عبور', false) +
                            '<button type="submit" class="btn btn-primary">ثبت درخواست</button>'
                            : '<p role="alert">موجودی کیف پول اصلی کافی نیست.</p>'}`;
            content.innerHTML = `<article class="card auth-card seller-setup"><form class="card-body">
                <h2>${title}</h2>${details}
                ${state.legacyReview?.state === 'pending'
                    ? '<button class="btn btn-ghost" type="button" data-old-review>بررسی یا انصراف از درخواست قبلی وب</button>'
                    : state.legacyReview?.state === 'approved' && state.state === 'agent-review'
                        ? '<p>درخواست وب قبلاً تأیید شده است. برای تطبیق هزینه و نقش، با پشتیبانی اصلی تماس بگیرید.</p>' : ''}
                ${state.legacyDraft ? '<p>سوابق فروشگاه قبلی حفظ شده است. وضعیت نمایندگی از حساب اصلی خوانده می‌شود.</p>' : ''}
                ${back}</form></article>`;
            focusHeading();
            const form = content.querySelector('form');
            if (state.state === 'agent-member' && !state.expired) {
                const host = document.createElement('div');
                form.insertBefore(host, form.querySelector('button'));
                agentServices(host, data => request({ session: 'seller-agent' }, data));
            }
            const previous = form.querySelector('[data-old-review]');
            if (previous) previous.onclick = () => render(state.legacyReview);
            form.onsubmit = async event => {
                event.preventDefault();
                if (!eligible || !state.sufficient || content.getAttribute('aria-busy') === 'true') return;
                const password = form.elements.password.value;
                form.elements.password.value = '';
                lock(true);
                signal();
                try {
                    render(await request({ session: 'seller-apply' }, { terms: state.terms, fee: String(state.fee), description: form.elements.description.value.trim(), password }));
                } catch (error) {
                    signal(error.status === 401 ? 'رمز یا نشست معتبر نیست.' : 'وضعیت درخواست و هزینه را دوباره از حساب بررسی کنید.');
                } finally {
                    lock(false);
                }
            };
            return;
        }
        const eligible = state.state === 'eligible';
        const reviewing = ['pending', 'withdrawn', 'rejected'].includes(state.state);
        const paid = eligible && state.manual && state.fee > 0;
        const insufficient = paid && state.balance < state.fee;
        content.innerHTML = `<article class="card auth-card seller-setup"><form class="card-body">
            ${reviewing ? review(state, confirming) : eligible ? `<h2>شروع فروشندگی</h2>
                <p>با همین حساب یک فروشگاه وب بسازید. به خرید قبلی، بات یا دامنه نیاز ندارید.</p>
                <dl><dt>هزینهٔ درخواست</dt><dd>${paid ? money(state.fee) : 'رایگان'}</dd>
                    ${paid ? `<dt>اعتبار درخواست</dt><dd>${money(state.balance)}</dd>` : ''}
                    <dt>قیمت نمونهٔ عمده</dt><dd>${money(state.sample)}</dd>
                    <dt>تسویه</dt><dd>پیش‌پرداخت</dd></dl>
                <p>هر حساب یک پیش‌نویس دارد. فروش عمومی و جذب نماینده فعال نیست.</p>
                ${paid ? '<p>هنگام ثبت، هزینه از اعتبار مخصوص درخواست کسر می‌شود. در صورت رد یا انصراف، کل مبلغ یک بار به همین اعتبار برمی‌گردد.</p>'
                    : '<p>هزینه‌ای دریافت نمی‌شود و مبلغی برای بازگشت وجود ندارد.</p>'}
                ${insufficient ? '<p role="alert">اعتبار درخواست کافی نیست. برای افزایش آن با پشتیبانی تماس بگیرید.</p>' : `
                ${passwordField('password', 'رمز عبور', false)}
                <p>با ثبت درخواست، این شرایط را می‌پذیرید. ${state.manual ? 'مدیر درخواست را بررسی می‌کند.' : 'تأیید خودکار است.'}</p>
                <button class="btn btn-primary" type="submit">ثبت درخواست</button>`}`
            : `<h2>${accepted ? 'درخواست تأیید شد' : 'فروشگاه من'}</h2>
                <p>مالک فروشگاه · پیش‌نویس خصوصی</p>
                ${membership(state.membership)}
                <p>تأیید در ${date(state.acceptedAt)} · کد پیگیری <bdi dir="ltr">${escapeHtml(state.reference)}</bdi></p>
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
            if (accepted || insufficient || content.getAttribute('aria-busy') === 'true') return;
            if (reviewing && state.state !== 'pending') return;
            if (reviewing && !confirming) return render(state, false, true);
            lock(true);
            signal();
            try {
                const data = reviewing ? { reference: state.reference }
                    : eligible ? { terms: state.terms, sample: String(state.sample), password: form.elements.password.value,
                        ...(state.manual ? { fee: String(state.fee) } : {}) }
                    : { brand: form.elements.brand.value, revision: state.revision };
                if (eligible) form.elements.password.value = '';
                const session = reviewing ? 'seller-withdraw' : eligible ? 'seller-apply' : 'seller-save';
                const result = await request({ session }, data);
                render(result, eligible && result.state === 'draft');
                if (session === 'seller-save') signal('پیش‌نویس ذخیره شد');
            } catch (error) {
                signal(error.status === 401 ? 'رمز یا نشست معتبر نیست. دوباره وارد شوید.'
                    : error.status === 400 && state.state === 'draft' ? 'نام را با حرف یا عدد شروع کنید و بین ۲ تا ۴۸ نویسه بنویسید.'
                    : error.status === 429 ? 'چند دقیقه دیگر دوباره تلاش کنید.'
                    : 'وضعیت درخواست را از حساب شخصی دوباره بررسی کنید.');
            } finally {
                lock(false);
            }
        };
    }
    return { open: async (slug = null) => {
        const state = await request({ session: 'seller' }, {});
        if (slug !== null && (state.state !== 'draft' || !slug || state.setup?.slug !== slug)) return false;
        render(state);
        return true;
    } };
}
