// The design owns authForm, its field messages, and the navigation labels.
// Only a fresh brand response establishes a session; a hash never signs a user in.
const { designAuth, designPersonalize } = (() => {
    let methods = null, pending = null, timer, busy = false, signedIn = false;
    const channel = designWeb && 'BroadcastChannel' in window
        ? new BroadcastChannel('yasb-session-' + designChannel) : null;
    const session = (operation, data = {}) => designRequest({ session: operation }, data);
    const app = () => window.Telegram?.WebApp;
    const waiting = () => ['tglogin', 'reset', 'connect'].includes(page);
    const proof = item => ({ purpose: item.purpose, challenge: item.challenge });

    function stop() {
        clearTimeout(timer);
        pending = null;
    }

    function reset() {
        stop();
        if (signedIn) {
            ready = false;
            designInvoice = designDraft = renewal = null;
            pendingReferences.clear();
            stores[sc3()] = { members: [{ subs: [] }], receipts: [], selected: 0 };
            name3 = '';
        }
        signedIn = false;
        user = '';
        linked = false;
        designSession.view = designSession.username = designSession.account = designSession.seller = null;
        trail.length = 0;
    }

    function reload() {
        reset();
        document.getElementById('app').replaceChildren();
        document.getElementById('dialog').close();
        location.reload();
    }
    if (channel) channel.onmessage = reload;
    window.addEventListener('pageshow', event => { if (event.persisted && designWeb) reload(); });
    document.addEventListener('input', event => {
        if (event.target.matches('#auth input')) valid(event.target);
    });

    async function identity(action, data = {}) {
        const url = new URL('../api/storefront-identity.php', location.href);
        url.searchParams.set('channel', designChannel);
        const headers = { 'Content-Type': 'application/json' };
        if (designSession.view) headers['X-Store-View'] = designSession.view;
        const response = await fetch(url, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store', headers,
            body: JSON.stringify({ action, ...data, ...(!designWeb ? { initData: app().initData } : {}) }),
        });
        if (!response.ok) throw Object.assign(new Error('Identity request failed'), { status: response.status });
        return (await response.json()).obj;
    }

    async function boot(initial) {
        if (!designWeb) {
            if (!app()?.initData) return designShow('expired');
            app().ready();
            app().expand();
        }
        let brand;
        try {
            brand = await designRequest({ view: 'brand' });
        } catch (error) {
            if (error.status !== 401) throw error;
            reset();
            if (!designWeb) return designShow('expired');
            methods = await session('method');
            if (methods.telegram && methods.pendingTelegram) return wait(methods.pendingTelegram);
            if (!methods.password && (methods.gateway || methods.email)) return designShow('authUnavailable');
            return designShow(location.hash.endsWith('/signup') ? 'signup' : 'login');
        }
        signedIn = true;
        user = designWeb ? designSession.username || '' : app().initDataUnsafe?.user?.username || '';
        // Only the authenticated status can show a Telegram link, including after reload.
        const status = await identity(designWeb ? 'resume' : 'telegram-status').catch(() => null);
        // A Telegram Mini App session is already authenticated by Telegram.
        linked = designWeb ? status?.state === 'linked' : true;
        if (status?.state === 'pending') pending = status;
        await designReady(brand, pending ? 'connect' : initial);
        if (pending && page === 'connect') wait(pending);
    }

    function message(error) {
        if (error.status === 429) return 'کمی صبر کنید و دوباره تلاش کنید.';
        if (error.status === 401) return 'اطلاعات ورود یا کد معتبر نیست. دوباره وارد شوید.';
        if (error.status === 403) return 'اجازهٔ این عملیات برای این حساب فعال نیست. اگر حساب وب دارید ابتدا وارد شوید.';
        if (error.status === 409) return 'درخواست معتبر نیست یا پیش‌تر استفاده شده است. دوباره تلاش کنید.';
        if (error.status === 428) return 'برای امنیت، رمز فعلی را دوباره وارد کنید.';
        if (error.status === 404) return 'این امکان در این فروشگاه فعال نیست.';
        if (error.status === 503) return 'سرویس موقتاً در دسترس نیست. کمی بعد دوباره تلاش کنید.';
        return 'درخواست انجام نشد. اتصال خود را بررسی کنید.';
    }

    async function submit(form) {
        if (form !== $('#auth') || !['signup', 'login', 'change', 'newpass'].includes(page)) return;
        const invalid = [...form.querySelectorAll('input')].filter(el => !valid(el, true));
        if (invalid.length) return invalid[0].focus();
        const password = $('#pass').value;
        const action = { login: 'login', signup: 'register', change: 'change', newpass: 'tg-reset' }[page];
        if (action === 'tg-reset' && !pending?.approved) return designShow('login');
        const values = action === 'change' ? { password: $('#old').value, replacement: password }
            : action === 'tg-reset' ? { ...proof(pending), password } : { username: $('#user').value, password };
        try {
            await session(action, values);
        } catch (error) {
            if (action === 'tg-reset' && [401, 403, 409, 410].includes(error.status)) {
                stop();
                designShow('login');
                return flash(message(error));
            }
            const taken = error.status === 409 && action === 'register';
            const field = taken ? $('#user') : $('#old') || $('#pass');
            $('#' + field.id + 'Err').textContent = taken ? 'این نام کاربری در دسترس نیست.' : message(error);
            field.setAttribute('aria-invalid', 'true');
            field.focus();
            return;
        }
        form.reset();
        reset();
        channel?.postMessage('changed');
        if (action === 'change' || action === 'tg-reset') {
            designShow('login');
            return flash('رمز تغییر کرد. دوباره وارد شو.');
        }
        await boot(action === 'register' ? 'offer' : undefined);
    }

    async function poll(item) {
        if (item !== pending || !waiting()) return;
        if (Date.now() >= item.until * 1000) {
            stop();
            designShow(item.purpose ? 'login' : 'account');
            return flash('مهلت تأیید تمام شد. دوباره تلاش کنید.');
        }
        if (!document.hidden && navigator.onLine && !busy) {
            try {
                const state = item.purpose ? await session('tg-poll', proof(item))
                    : await identity('complete', { challenge: item.challenge });
                if (item !== pending) return;
                if (state.state === 'authenticated' && item.purpose === 'login') {
                    reset();
                    channel?.postMessage('changed');
                    return await boot();
                }
                if (state.state === 'approved' && item.purpose === 'reset') {
                    item.approved = true;
                    return designShow('newpass');
                }
                if (state.state === 'unlinked') {
                    stop();
                    return designShow('unlinked');
                }
                if (state.state === 'linked') {
                    stop();
                    linked = true;
                    // Refresh brand so owner management routes appear immediately after linking.
                    await boot();
                    designShow('account', false);
                    return flash('تلگرام متصل شد');
                }
            } catch (error) {
                if (item !== pending) return;
                if (error.status >= 400 && error.status < 500) {
                    stop();
                    designShow(item.purpose ? 'login' : 'account');
                    return flash(message(error));
                }
            }
        }
        timer = setTimeout(() => poll(item), 2400);
    }

    function wait(item) {
        stop();
        const url = new URL(item.telegramUrl || item.url);
        if (!item.challenge || url.origin !== 'https://t.me' || url.username || url.password
            || url.searchParams.get('start') !== 'seller_' + item.challenge) throw new Error('Invalid bot link');
        pending = { ...item, url: url.href, until: item.until || Date.now() / 1000 + (item.expiresIn ?? 300) };
        designShow(!item.purpose ? 'connect' : item.purpose === 'login' ? 'tglogin' : 'reset');
        const current = pending;
        timer = setTimeout(() => poll(current), 1500);
    }

    async function cancel() {
        const item = pending;
        stop();
        if (item.purpose) await session('tg-cancel', proof(item));
        else await identity('cancel', { challenge: item.challenge });
        designShow(item.purpose ? 'login' : 'account');
    }

    // Replace sample identity, session and challenge data using the existing 3.2 elements.
    function designPersonalize() {
        const brandName = designBrand.name;
        const name = designWeb ? designSession.username : app()?.initDataUnsafe?.user?.first_name;
        document.querySelectorAll('button.avatar, main span.avatar').forEach(el => {
            el.textContent = Array.from(name || user || 'ح')[0];
        });
        document.querySelectorAll('#auth button[data-go]').forEach(el => { el.type = 'button'; });
        if (page === 'account') {
            const profile = $('main span.avatar')?.nextElementSibling;
            if (profile) {
                const heading = profile.querySelector('h2');
                const tag = profile.querySelector('bdi');
                if (heading) heading.textContent = name || user || 'حساب من';
                if (tag) tag.textContent = user ? '@' + user : '';
            }
        } else if (page === 'offer' || page === 'welcome') {
            const details = $('main [data-go="buy"]')?.closest('section')?.querySelector('p');
            const first = plans()[0];
            if (details) details.textContent = first ? 'از ' + fa(first[0]) + ' گیگابایت برای ' + fa(first[1]) + ' روز' : '';
        } else if (waiting() && pending) {
            const confirm = $('main .center .btn');
            const info = $('main .center .muted');
            if (!confirm || !info) return;
            if (page === 'connect') $('main .center h2').textContent = 'اتصال حساب ' + brandName;
            const remaining = Math.ceil((pending.until - Date.now() / 1000) / 60);
            info.textContent = 'درخواست را در ربات تأیید کن. فقط برای همین دستگاه · ' + fa(remaining) + ' دقیقه';
            const code = document.createElement('bdi');
            code.textContent = pending.device || pending.matchCode;
            confirm.before(code);
            confirm.lastChild.textContent = 'تأیید در بات';
        }
    }

    function consentDialog(reauth) {
        modal('اتصال سوابق', note('سوابق در هر دو محیط دیده می‌شود. مانده‌ها جدا می‌مانند.')
            + (reauth ? pass('رمز فعلی', 'old') : '')
            + tick('ورود و بازیابی با این تلگرام را می‌پذیرم', false, 'consent')
            + b('اتصال حساب', 'mergeOK') + link('انصراف', 'close'));
    }

    async function handle(action, button) {
        if (action === 'boot') return boot();
        if (action === 'submit') return submit(button);
        if (action.startsWith('eye:')) {
            const field = document.getElementById(action.slice(4));
            if (!field?.closest('#auth, #dialog')) return;
            const reveal = field.type === 'password';
            field.type = reveal ? 'text' : 'password';
            button.innerHTML = ic(reveal ? 'EyeOff' : 'Eye');
            button.setAttribute('aria-label', reveal ? 'پنهان کردن رمز' : 'نمایش رمز');
            return;
        }
        if (action === 'logout3' || action === 'logout') {
            if (!designWeb) return app().close();
            await session('end');
            channel?.postMessage('changed');
            history.replaceState(null, '', location.pathname + location.search);
            return reload();
        }
        if (pending && ['back', 'login'].includes(action)) return cancel();
        if (['login', 'signup'].includes(action)) {
            if (!signedIn) return designShow(action);
            return designShow('home');
        }
        if (action === 'reset' || action === 'tglogin') {
            if (!methods?.telegram) return designShow('unlinked');
            const purpose = action === 'reset' ? 'reset' : 'login';
            return wait({ ...await session('tg-start', { purpose }), purpose });
        }
        if (['linked', 'tgcheck', 'newpass'].includes(action)) {
            if (pending && waiting()) window.open(pending.url, '_blank', 'noopener,noreferrer');
            return;
        }
        if (!signedIn) return designShow('login');
        if (action === 'later') {
            if (designWeb) await identity('later').catch(() => {});
            return designShow('welcome');
        }
        if (action === 'connect') {
            if (!designWeb) return flash('این حساب همان حساب تلگرام است و اتصال جداگانه لازم ندارد.');
            return consentDialog(false);
        }
        if (action === 'mergeOK') {
            if (!$('#dialog[open] #consent')?.checked) return flash('رضایت اتصال را بررسی کن.');
            const password = $('#dialog #old');
            if (password && !valid(password, true)) return password.focus();
            try {
                const item = await identity('begin', { direct: true, authConsent: true,
                    ...(password ? { password: password.value } : {}) });
                $('#dialog').close();
                if (password) password.value = '';
                return wait(item);
            } catch (error) {
                if (error.status === 428) return consentDialog(true);
                if (password) {
                    $('#oldErr').textContent = message(error);
                    return password.focus();
                }
                throw error;
            }
        }
        if (action === 'unlink') {
            return modal('قطع اتصال تلگرام', note('بازیابی خودکار رمز غیرفعال می‌شود. سوابق حفظ می‌شوند.', 'gold')
                + b('قطع اتصال', 'unlinkOK', '', 'red'));
        }
        if (action === 'unlinkOK') {
            await identity(designWeb ? 'disconnect' : 'telegram-disconnect', { approved: true });
            linked = false;
            $('#dialog').close();
            return designShow('security');
        }
        if (action === 'change' && !designWeb) return designShow('changeUnavailable');
        return designShow(action);
    }

    async function designAuth(action, button) {
        if (!action || typeof action !== 'string') return false;
        if (!['boot', 'submit', 'login', 'signup', 'logout', 'logout3', 'change', 'reset', 'tglogin',
            'linked', 'tgcheck', 'newpass', 'later', 'connect', 'mergeOK', 'unlink', 'unlinkOK', 'security'].includes(action)
            && !action.startsWith('eye:') && !(pending && action === 'back')) return false;
        if (busy) return true;
        busy = true;
        try {
            await handle(action, button);
        } catch (error) {
            if (action === 'boot') designShow(navigator.onLine ? 'error' : 'offline');
            else flash(message(error));
        } finally {
            busy = false;
        }
        return true;
    }

    return { designAuth, designPersonalize };
})();
