import { icon } from './icons.js?v=0.0.52';
import { close } from './telegram.js?v=0.0.52';
import { applyMode } from './theme.js?v=0.0.52';

const LINK_START = /^identity_[0-9a-f]{48}$/;

export async function showIdentityLinkApproval(config) {
    if (!config.customerIdentityEnabled) return false;

    const webApp = window.Telegram?.WebApp;
    const fragment = location.hash.slice(1);
    const launch = new URLSearchParams(fragment.slice(fragment.indexOf('?') + 1));
    const launchData = launch.get('tgWebAppData');
    const initData = launchData === webApp?.initData ? launchData : '';
    const signedStart = new URLSearchParams(initData || '').get('start_param');
    const start = signedStart || launch.get('tgWebAppStartParam')
        || new URLSearchParams(location.search).get('tgWebAppStartParam');
    if (!LINK_START.test(start || '')) return false;

    const applyTelegramTheme = () => {
        if (!['light', 'dark'].includes(webApp?.colorScheme)) return;
        const mode = applyMode(webApp.colorScheme);
        const background = mode === 'light' ? '#eef2f8' : '#1b1b1d';
        try { webApp.setHeaderColor?.(background); } catch (_) {}
        try { webApp.setBackgroundColor?.(background); } catch (_) {}
    };
    applyTelegramTheme();
    webApp?.onEvent?.('themeChanged', applyTelegramTheme);

    const view = document.getElementById('view');
    document.getElementById('app').classList.add('app-shell--identity');
    view.innerHTML = `
        <section class="card identity-link" aria-labelledby="identity-link-title">
            <div class="card-body">
                <span class="identity-link__icon" aria-hidden="true">${icon('link', 'class="ico"')}</span>
                <h1 id="identity-link-title" tabindex="-1">اتصال حساب به وب</h1>
                <p class="identity-link__message"></p>
                <dl class="identity-link__details" hidden>
                    <div><dt>نشانی وب</dt><dd><bdi dir="ltr" class="identity-link__host"></bdi></dd></div>
                    <div><dt>کد تطبیق</dt><dd><bdi dir="ltr" class="identity-link__code"></bdi></dd></div>
                </dl>
                <div class="identity-link__actions">
                    <button class="btn btn-primary" type="button" data-action="approve" hidden>تأیید اتصال</button>
                    <button class="btn btn-ghost" type="button" data-action="cancel">انصراف</button>
                </div>
            </div>
        </section>`;

    const title = view.querySelector('h1');
    const block = view.querySelector('.identity-link');
    const message = view.querySelector('.identity-link__message');
    const details = view.querySelector('.identity-link__details');
    const code = view.querySelector('.identity-link__code');
    const badge = view.querySelector('.identity-link__icon');
    const approve = view.querySelector('[data-action="approve"]');
    const cancel = view.querySelector('[data-action="cancel"]');
    let phase = 'reviewing';
    view.querySelector('.identity-link__host').textContent = location.host;

    const setState = (next, heading, body) => {
        phase = next;
        title.textContent = heading;
        message.textContent = body;
        block.setAttribute('aria-busy', String(next === 'reviewing' || next === 'confirming'));
        details.hidden = next !== 'ready' && next !== 'confirming';
        approve.hidden = next !== 'ready' && next !== 'confirming' && next !== 'retry';
        approve.disabled = next === 'confirming';
        approve.textContent = next === 'retry' ? 'بررسی دوباره' : next === 'confirming' ? 'در حال تأیید…' : 'تأیید اتصال';
        cancel.disabled = next === 'confirming';
        cancel.textContent = ['done', 'cancelled', 'unavailable'].includes(next) ? 'بستن مینی‌اپ' : 'انصراف';
        cancel.classList.toggle('btn-primary', next === 'done');
        cancel.classList.toggle('btn-ghost', next !== 'done');
        if (next === 'done') badge.innerHTML = icon('check', 'class="ico"');
        if (next !== 'confirming') title.focus({ preventScroll: true });
    };

    const request = async action => {
        const endpoint = new URL(`${config.apiUrl}/customer-identity.php`, location.href);
        if (endpoint.origin !== location.origin) throw new Error('Identity endpoint must be same-origin.');
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 10000);
        try {
            const data = action === 'confirm' ? { action, initData, approved: true } : { action, initData };
            const response = await fetch(endpoint, { method: 'POST', credentials: 'omit', cache: 'no-store',
                redirect: 'error', referrerPolicy: 'no-referrer', signal: controller.signal,
                headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) });
            return { status: response.status, result: action === 'review' && response.status === 200 ? await response.json() : null };
        } finally {
            clearTimeout(timer);
        }
    };

    const success = () => setState('done', 'اتصال تأیید شد', 'به همان مرورگری برگردید که درخواست را آغاز کردید و ورود را ادامه دهید.');
    const unavailable = () => setState('unavailable', 'درخواست در دسترس نیست', 'به مرورگر برگردید و در صورت نیاز درخواست تازه‌ای بسازید.');
    const retry = () => setState('retry', 'وضعیت درخواست مشخص نیست', 'اتصال را بررسی کنید و وضعیت درخواست را دوباره بخوانید.');

    const review = async () => {
        setState('reviewing', 'اتصال حساب به وب', 'در حال بررسی درخواست…');
        try {
            const { status, result } = await request('review');
            if (phase !== 'reviewing') return;
            if ([400, 401, 403, 404].includes(status)) return unavailable();
            if (!result) return retry();
            if (result.confirmed === true) return success();
            if (result.confirmed !== false || !/^[0-9A-F]{6}$/.test(result.matchCode)) return retry();
            code.textContent = result.matchCode;
            setState('ready', 'اتصال حساب به وب', 'کد زیر را با کد مرورگر مقایسه کنید. اگر درخواست را خودتان آغاز کرده‌اید، اتصال را تأیید کنید.');
        } catch (_) {
            if (phase === 'reviewing') retry();
        }
    };

    approve.addEventListener('click', async () => {
        if (phase === 'retry') return review();
        if (phase !== 'ready') return;
        setState('confirming', 'اتصال حساب به وب', 'در حال ثبت تأیید…');
        try {
            const response = await request('confirm');
            if (response.status === 204) return success();
            if (response.status >= 400 && response.status < 500 && response.status !== 403) return unavailable();
        } catch (_) {
            // A response can be lost after the server records the approval. Review before another confirmation.
        }
        retry();
    });

    cancel.addEventListener('click', () => {
        if (phase === 'confirming') return;
        if (!['done', 'cancelled', 'unavailable'].includes(phase)) {
            setState('cancelled', 'از درخواست خارج شدید', 'برای شروع دوباره، به مرورگر برگردید.');
        }
        close();
    });

    if (LINK_START.test(signedStart || '')) await review();
    else setState('unavailable', 'در تلگرام باز کنید', 'برای تأیید اتصال، مینی‌اپ را از لینک داخل تلگرام باز کنید.');
    return true;
}
