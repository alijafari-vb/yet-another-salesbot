// The reference functions render the UI. Only authenticated responses can populate it.
const designWeb = document.body.dataset.client === 'web';
const designChannel = document.body.dataset.channel;
const role = document.body.dataset.primary === '1' ? (designWeb ? 'web' : 'mini') : (designWeb ? 'dealer' : 'shop');
const designSession = {}, trail = [], accounts = [{card:true}], businessOwner = false;
const stores = [0,1].map(() => ({members:[{subs:[]}], receipts:[], selected:0}));
let designBrand = {name:document.body.dataset.brand}, designInvoice, designDraft, offers = [], renewal;
let brandRenderer;
let page = '', user = '', linked = false, to, f = 0, orderType = 'buy', chosen = '';
let plan = 1, qty3 = 1, name3 = '', delay3 = false, ready = false, processing = false;
const planName = () => offers[plan]?.label || '';
const plans = () => offers.map(o => [o.dataLimitBytes / 1073741824, o.durationDays, o.finalPrice]);
const showPlans = () => offers.map((_,i) => i);
const price = () => offers[plan]?.finalPrice;
const serverFlags = () => designBrand.flags && typeof designBrand.flags === 'object' && !Array.isArray(designBrand.flags) ? designBrand.flags : null;
const flag = key => {
    const flags = serverFlags();
    const allowed = flags && Object.hasOwn(flags, key) ? flags[key] === true : null;
    if (key === 'web') return designBrand.webSales !== false && (allowed === null || allowed);
    if (allowed !== null) return allowed;
    if (key === 'online') return designInvoice?.paymentMethod !== 'manual_card' && !!designInvoice?.paymentInstructions;
    if (key === 'card') return !!memo3().bank;
    if (['wallet', 'spend'].includes(key)) return Number.isSafeInteger(designInvoice?.walletToman);
    if (key === 'deposit') return workspaceEnabled('charge');
    return false;
};
const designBalance = currency => (currency ? money : fa)(Number.isFinite(me().balance) ? me().balance : 0);
const designTime = () => fa(Math.max(0, Math.ceil(((designInvoice || designDraft).expiresAt - Date.now()/1000)/60))) + ' دقیقه';
const url3 = s => s.url || '';
const query = new URLSearchParams(location.search);
const pendingReferences = new Map();
const designTelegram = window.Telegram?.WebApp;
async function designRequest(fields = {}, body, display = '3') {
    if (!navigator.onLine) throw new Error('Storefront is offline');
    const url = new URL(designWeb ? '../api/storefront.php' : '../api/checkout-draft.php', location.href);
    url.search = new URLSearchParams({ channel: designChannel, ...fields });
    const headers = { 'X-YASB-Checkout-Version': '1', 'X-YASB-Design': display };
    if (designWeb && designSession.view) headers['X-Store-View'] = designSession.view;
    if (body) headers['Content-Type'] = 'application/json';
    if (!designWeb) headers['X-Telegram-Init-Data'] = designTelegram.initData;
    const response = await fetch(url, {
        method: body ? 'POST' : 'GET', cache: 'no-store', credentials: 'same-origin', headers,
        body: body && JSON.stringify(body),
    });
    if (!response.ok) {
        const failure = await response.json().catch(() => null);
        const paymentUnavailable = failure?.obj?.reason === 'payment_unavailable'
            || (body?.draftId && response.status === 503 && !!failure?.obj?.reason);
        throw Object.assign(new Error(failure?.msg || 'Checkout request unsuccessful'),
            { status: response.status, paymentUnavailable, data: failure, reason: failure?.obj?.reason });
    }
    if (designWeb && fields.view === 'brand') {
        for (const key of ['View','Username','Account','Seller']) {
            designSession[key.toLowerCase()] = response.headers.get('X-Store-' + key);
        }
    }
    if (fields.attachmentId) {
        const name = response.headers.get('Content-Disposition')?.match(/ticket-attachment\.(png|jpg|webp|pdf)/)?.[0];
        if (!name) throw new Error('Invalid ticket attachment');
        return { name, blob: await response.blob() };
    }
    return (await response.json()).obj;
}
async function prepareReceipt(file) {
    if (!file?.size || file.size > 12582912 || !['image/png','image/jpeg','image/webp'].includes(file.type)) throw new TypeError();
    const bitmap = await createImageBitmap(file);
    const scale = Math.min(1, 1500 / Math.max(bitmap.width, bitmap.height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(bitmap.width * scale));
    canvas.height = Math.max(1, Math.round(bitmap.height * scale));
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    bitmap.close();
    for (const quality of [0.82, 0.72, 0.62]) {
        const photo = canvas.toDataURL('image/jpeg', quality).split(',')[1];
        if (photo && photo.length <= 1398104) return photo;
    }
    throw new TypeError();
}
function remember(offer, renewalOf) {
    const user = designWeb ? "web." + designSession.view : designTelegram?.initDataUnsafe?.user?.id;
    const purchaseKey = `checkout.request.${designChannel}.${user}.${offer}`;
    const key = renewalOf ? `${purchaseKey}.${renewalOf}` : purchaseKey;
    let cached = pendingReferences.get(key);
    try { cached = sessionStorage.getItem(key) || cached; } catch (_) { }
    const reference = cached || crypto.randomUUID();
    pendingReferences.set(key, reference);
    try { sessionStorage.setItem(key, reference); } catch (_) { }
    return [key, reference];
}

function forget(key) {
    pendingReferences.delete(key);
    try { sessionStorage.removeItem(key); } catch (_) { }
}

function designUserName() {
    return designWeb ? (designSession.username || designSession.account || user || 'حساب من')
        : (designTelegram?.initDataUnsafe?.user?.first_name || user || 'حساب من');
}
let designUnavailableText = '', designLoyaltyData = null;

function designApplyTheme(scheme) {
    const dark = scheme === 'dark' || (scheme !== 'light' && matchMedia('(prefers-color-scheme: dark)').matches);
    document.body.classList.toggle('dark', dark);
    document.documentElement.dataset.theme = dark ? 'dark' : 'light';
    document.querySelector('meta[name="theme-color"]')?.setAttribute('content', dark ? '#1b1b1d' : '#f3f6f7');
}
function designTheme() {
    if (!designWeb && designTelegram?.colorScheme) return designTelegram.colorScheme;
    return matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
}
function designSectionPage(section) {
    const map = {
        '': 'home', home: 'home', account: 'account', services: 'services', service: 'service', buy: 'buy',
        renew: 'renew', quote: 'quote', methods: 'methods', card: 'card', gateway: 'gateway', review: 'review',
        pending: 'pending', history: 'history', orders: 'history', wallet: 'wallet', charge: 'wallet',
        ticket: 'ticket', tickets: 'ticket', support: 'support', guide: 'guide', alerts: 'alerts',
        prefs: 'prefs', campaigns: 'prefs', security: 'security', install: 'install',
        loyalty: 'loyalty', 'loyalty-history': 'loyalty', config: 'config', qr: 'qr', groupRenew: 'services',
        agency: 'agency',
    };
    return map[section] ?? null;
}
function designWorkspaceAllowed(route, brand) {
    if (!route || !Array.isArray(brand.workspace) || !brand.workspace.includes(route)) return false;
    if (!['admin', 'owner', 'web', surface(role), role].includes(route.split('/')[0])) return false;
    return YASBWorkspace.registry.has(route) || YASBWorkspace.secondary.has(route);
}
function designWorkspaceContext() {
    const context = {};
    const raw = query.get('context');
    if (raw) {
        try {
            const parsed = JSON.parse(raw);
            if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) Object.assign(context, parsed);
        } catch (_) { }
    }
    for (const key of ['id', 'q', 'filter', 'tab', 'before', 'days', 'status', 'scope']) {
        if (query.has(key) && query.get(key).length <= 160) context[key] = query.get(key);
    }
    return context;
}
function designAccount() {
    const scopes = Array.isArray(designBrand.workspace) ? designBrand.workspace : [];
    const name = designUserName(), initial = Array.from(name)[0] || 'ح';
    const userTag = user ? shortId('@' + user) : '';
    const mainRows = [
        row('ReceiptText','سفارش‌ها و شارژها','','history'),
        row('Bell','اعلان‌ها و ترجیحات','','prefs'),
        row('ShieldCheck','امنیت و نشست‌ها','','security'),
        row('Star','باشگاه مشتریان','امتیاز و تاریخچه','loyalty'),
        row('Headphones','پشتیبانی','',seller()?'support':'ticket'),
    ];
    const workspaceRows = [];
    if (scopes.includes('admin/dash')) workspaceRows.push(row('LayoutDashboard','مدیریت فروشگاه','','@admin:dash'));
    if (scopes.includes('admin/rules')) workspaceRows.push(row('SlidersHorizontal','سیاست فروشگاه‌ها','شارژ، کیف پول، عضویت و مجوزها','rules'));
    if (scopes.includes('owner/manage')) workspaceRows.push(row('Store','مدیریت فروشگاه من','','manage'));
    if (scopes.includes('owner/localPolicy')) workspaceRows.push(row('Settings','اختیارهای فروشگاه','','localPolicy'));
    if (scopes.includes('owner/creditHub')) workspaceRows.push(row('Wallet','اعتبار نمایندگی','','creditHub'));
    if (!seller()) workspaceRows.push(row('Store','نمایندگی من','اعتبار، خرید و مدیریت عمده','agency'));
    for (const [key, icon, title, sub] of [
        ['meterBill','ChartSpline','صورتحساب مصرف','محاسبه و ریز دوره'],
        ['redeem','Gift','کد هدیه',''],['referral','Users','دعوت دوستان',''],
        ['sendWallet','ArrowLeftRight','انتقال اعتبار','']]) {
        if (workspaceEnabled(key)) workspaceRows.push(row(icon,title,sub,key));
    }
    return split(stack(card(pair('<div class=flex><span class=avatar>'+safe(initial)+'</span><div><h2>'+safe(name)+'</h2>'+userTag+'</div></div>',pill(store()))+
        (!linked?link('اتصال به تلگرام','connect','Send'):pill('تلگرام متصل'))),walletSmall(),list(...mainRows)),
        stack(workspaceRows.length?list(...workspaceRows):'',list(
            row('BookOpen','راهنمای اتصال','','guide'),row('MonitorSmartphone','نصب فروشگاه','','install'),
            row('LogOut','خروج','','logout3','','red'))));
}
function designSecurity() {
    const account = designWeb ? (designSession.account === 'local' ? 'حساب وب همین فروشگاه' : 'نشست وب') : 'حساب تلگرام';
    return split(list(row('KeyRound','تغییر رمز',designWeb?'رمز حساب وب':'مدیریت رمز از حساب تلگرام','change'),
        row('Send','تلگرام',linked?'متصل':'متصل نیست',linked?'unlink':'connect',pill(linked?'قطع اتصال':'اتصال',linked?'red':'sky')),
        row('Fingerprint','کلید عبور','ورود با دستگاه','passkeys')),
        card('<h2>نشست‌های فعال</h2>'+line('این دستگاه',account)+
            line('وضعیت تلگرام',linked?'متصل':'متصل نیست')+
            (designWeb?b('خروج از همه دستگاه‌ها','logoutAll','LogOut','out'):note('برای خروج، پنجرهٔ مینی‌اپ را ببندید.','sky'))+
            link('بازگشت به حساب','account')));
}
function prefsState() {
    try { return JSON.parse(localStorage.getItem('yasb-prefs') || '{}'); } catch (_) { return {}; }
}
function designPrefs() {
    const pref = prefsState();
    const toggle = (key, title, detail) => row('Bell',title,detail,'pref:'+key,pill(pref[key]===false?'خاموش':'روشن',pref[key]===false?'gold':'green'));
    return stack(card('<h2>اعلان‌ها و ترجیحات</h2>'+
        toggle('orders','اعلان سفارش‌ها','پیگیری وضعیت سفارش و رسید در همین صفحه و تلگرام')+
        toggle('wallet','اعلان کیف پول','شارژ و برداشت از کیف پول')+
        toggle('marketing','پیام‌های فروشگاهی','پیشنهادها و اطلاع‌رسانی فروشگاه')+
        note('ترجیحات روی همین مرورگر ذخیره می‌شود؛ برای اعلان تلگرام، اتصال تلگرام باید فعال باشد.','sky')+
        link('بازگشت به حساب','account')));
}
function designSupport() {
    return card('<h2>پشتیبانی</h2><p class=muted>برای پیگیری سفارش، رسید یا اشتراک با فروشگاه تماس بگیرید.</p>'+
        b('گفت‌وگو با پشتیبانی','support','Headphones')+link('بازگشت به حساب','account'));
}
function designLoyaltyShell() { return '<div class="stack" id="loyalty3"><p role="status">در حال دریافت باشگاه مشتریان…</p></div>'; }
async function mountLoyalty() {
    const root = $('#loyalty3');
    if (!root) return;
    try {
        const [summary, history] = await Promise.all([
            designRequest({view:'loyalty'}), designRequest({view:'loyalty-history'}),
        ]);
        designLoyaltyData = {summary, history};
        const items = Array.isArray(history.items) ? history.items : [];
        root.innerHTML = card('<h2>باشگاه مشتریان</h2>'+line('امتیاز قابل استفاده',fa(Number(summary.balancePoints)||0)+' امتیاز')+
            line('کل امتیاز کسب‌شده',fa(Number(summary.earnedPoints)||0))+line('امتیاز برگشتی',fa(Number(summary.reversedPoints)||0))+
            (items.length
                ? list(...items.map(item => row('History','سفارش '+shortId(String(item.invoiceId||'').slice(-8)),
                    '+' + fa(Number(item.earned)||0) + (Number(item.reversed) ? ' · برگشتی ' + fa(Number(item.reversed)) : '') +
                    (item.updated ? ' · ' + new Date(item.updated*1000).toLocaleDateString('fa-IR') : ''), '')))
                : note('هنوز امتیازی ثبت نشده است.','sky'))) +
            '<div class="group">' + b('بازگشت به حساب','account') + '</div>';
    } catch (error) {
        if (error.status === 401) return designShow('login');
        root.innerHTML = card(note('باشگاه مشتریان دریافت نشد.','gold')+b('تلاش دوباره','loyalty','RefreshCw')+link('بازگشت به حساب','account'));
    }
}
function designAgencyShell() {
    return '<div class="stack" id="agency3"><section class="card stack"><p role="status">در حال دریافت وضعیت نمایندگی…</p></section></div>';
}
async function mountAgency() {
    const root = $('#agency3');
    if (!root) return;
    if (!designWeb) {
        root.innerHTML = card('<h2>نمایندگی من</h2><p class=muted>ثبت و مدیریت نمایندگی از فروشگاه وب انجام می‌شود. وارد فروشگاه وب شوید و از حساب خود «نمایندگی من» را باز کنید.</p>'+b('بازگشت به حساب','account'));
        return;
    }
    try {
        const module = await import('./seller-enrollment.js?v=14');
        root.innerHTML = '<section class="stack agency-embed" id="agencyMount"></section>';
        const mount = $('#agencyMount');
        if (!mount) return;
        const passwordField = (name, label, required = false) => '<label>' + safe(label) + '<input type="password" name="' + safe(name) + '" dir="ltr" autocomplete="current-password"' + (required ? ' required' : '') + '></label>';
        const signal = text => { if (text) flash(text); };
        const lock = busy => {
            root.setAttribute('aria-busy', busy ? 'true' : 'false');
            root.querySelectorAll('input,button,textarea,select').forEach(el => { el.disabled = !!busy; });
        };
        const focusHeading = () => { const h = mount.querySelector('h2'); if (h) { h.tabIndex = -1; h.focus({preventScroll:true}); } };
        await module.sellerEnrollment({
            content: mount,
            request: (fields = {}, body) => designRequest(fields, body),
            passwordField, signal, lock, focusHeading,
        }).open(query.get('slug'));
    } catch (error) {
        if (error && error.status === 401) return designShow('login');
        if (!root.isConnected) return;
        root.innerHTML = card('<h2>نمایندگی من</h2>'+note('وضعیت نمایندگی دریافت نشد. دوباره تلاش کنید.','gold')+b('تلاش دوباره','agency','RefreshCw')+link('بازگشت به حساب','account'));
    }
}

function designShow(view, push = true) {
    if (page && page !== view && push && ready && !['loading','login','signup','offer','welcome','connect'].includes(page)) trail.push(page);
    if (page !== view) f = 0;
    page = view;
    $('#dialog').close();
    render();
    designPersonalize();
    if (brandRenderer && designBrand.logo) {
        const logo = brandRenderer.shopLogoCanvas(designBrand.logo);
        if (logo) $('.top .brand svg')?.replaceWith(logo);
        if (page === 'home') $('main h1').textContent = brandRenderer.sellerWelcome(designBrand.name);
    }
    if (page === 'guide') {
        const guide = $('main > .card');
        if (guide) {
            const fallback = guide.innerHTML;
            guide.innerHTML = '<p role="status">در حال دریافت راهنمای اتصال…</p>';
            void import('./storefront-guide.js?v=1').then(({ renderConnectionGuide }) => {
                if (guide.isConnected) return renderConnectionGuide(guide, designRequest, fallback);
            }).catch(() => {
                if (guide.isConnected) guide.textContent = 'راهنما دریافت نشد. دوباره این بخش را باز کنید.';
            });
        }
    }
    if (page === 'quote' && $('#code')) {
        if (designBrand.promoDraft !== true) $('#code').closest('details').remove();
        else {
            $('#code').value = designDraft.code || '';
            $('#code').placeholder = 'کد تخفیف';
        }
    }
    if (page === 'security' && !workspaceEnabled('passkeys')) $('main [data-go="passkeys"]')?.remove();
    if (page === 'ticket') mountTickets();
    if (page === 'loyalty') mountLoyalty();
    if (page === 'agency') mountAgency();
    if (page === 'workspace') {
        $('main > .titlebar')?.remove();
        mountWorkspace();
    }
    // Keep workspace routes (including owner/settings) canonical across reloads and
    // both entry paths: management button and account icon -> account.
    try {
        const canonical = new URL(location.href);
        if (page === 'workspace' && workspace3?.route) {
            canonical.searchParams.set('workspace', workspace3.route);
            canonical.searchParams.set('section', 'transfer');
        } else if (canonical.searchParams.has('workspace')) {
            canonical.searchParams.delete('workspace');
            if (page === 'account') canonical.searchParams.set('section', 'account');
        }
        if (canonical.href !== location.href) history.replaceState(null, '', canonical);
    } catch (_) { }
    window.scrollTo(0,0);
}

function designContent() {
    switch (page) {
        case 'denied': return card('<p role="alert">دسترسی ندارید.</p>');
        case 'ticket': return '<div class="workspace stack" id="tickets3"></div>';
        case 'wallet': return walletPage();
        case 'workspace': return '<div class="workspace stack" id="workspace3"></div>';
        case 'home': return home3();
        case 'account': return designAccount();
        case 'security': return designSecurity();
        case 'prefs': return designPrefs();
        case 'support': return designSupport();
        case 'loyalty': return designLoyaltyShell();
        case 'agency': return designAgencyShell();
        case 'unavailable': return card('<h2>این بخش در طراحی جدید فعال نیست</h2><p class=muted>'+safe(designUnavailableText||'این بخش هنوز در طراحی جدید پیاده نشده است.')+'</p>'+b('بازگشت به حساب','account'));
        case 'authUnavailable': return card('<h2>ورود رمز در این فروشگاه فعال نیست</h2><p class=muted>برای ادامه از اتصال تلگرام استفاده کنید یا از مدیر بخواهید رابط قدیمی را انتخاب کند.</p>');
        case 'connectUnavailable': return card('<h2>اتصال تلگرام از این حساب ممکن نیست</h2><p class=muted>برای اتصال تلگرام باید حساب محلی همین فروشگاه فعال باشد.</p>'+b('بازگشت به حساب','account'));
        case 'changeUnavailable': return card('<h2>تغییر رمز فقط در حساب وب</h2><p class=muted>در مینی‌اپ تلگرام، حساب با تلگرام شما تأیید می‌شود و رمز جداگانه‌ای ندارد؛ برای تغییر رمز وارد فروشگاه وب شوید.</p>'+b('بازگشت به امنیت','security'));
        case 'services': return subsPage();
        case 'alerts': return details3(picked());
        case 'service': case 'qr': case 'config': return picked() ? details3(picked()) : subsPage();
        case 'review':
            if (designInvoice.paymentMethod === 'manual_card' && designBrand.gatewayCards !== false &&
                (designInvoice.paymentBlocked || designInvoice.receiptState === 'rejected') &&
                (!designInvoice.receiptState || designInvoice.receiptState === 'rejected') &&
                (designInvoice.status === 'awaiting_payment' || designInvoice.allowLateReceipt)) {
                return split(orderBox(memo3().cart),correction3());
            }
            return flow3();
        case 'methods':
            if (designInvoice.paymentMethod !== 'manual_card' && designInvoice.paymentInstructions && !flag('spend')) {
                return split(orderBox(memo3().cart),stack(section('روش پرداخت'),list(row('Globe','واریز بانکی','','gateway'))));
            }
            return flow3();
        case 'gateway': return split(orderBox(memo3().cart),card(note(safe(designInvoice.paymentInstructions))
            + b('استعلام دوباره','openReq:'+designInvoice.invoiceId,'RefreshCw')));
        default: return customers() || flow3();
    }
}

async function collect(fields, key) {
    const rows = [];
    let after;
    do {
        const result = await designRequest({...fields,...(after ? {after} : {})});
        rows.push(...result[key]);
        after = result.next;
    } while (after);
    return rows;
}

function receipt(item, q) {
    const state = item.status === 'delivered' ? 'done'
        : ['ready_for_delivery','delivering'].includes(item.status) ? 'hold'
        : item.receiptState === 'pending' ? (item.receiptReviewStarted ? 'check' : 'wait')
        : item.receiptState === 'rejected' ? 'deny'
        : item.status === 'expired' ? 'void'
        : item.status !== 'awaiting_payment' ? 'check'
        : item.paymentBlocked ? 'check' : 'fresh';
    return {id:item.invoiceId, uid:0, state, channel:item.paymentMethod === 'manual_card' ? 'کارت‌به‌کارت' : '',
        q:q || makeQuote(item.renewalOf ? 'renew' : 'purchase',item.finalPrice,{name:'',g:null,days:null}),
        delivered:me().subs.filter(s => s.order === (item.renewalOf || item.invoiceId)),
        reason:[item.receiptReason,'دوباره واریز نکنید. رسید همان واریز را بفرستید.'].filter(Boolean).join(' · ')};
}

async function refreshServices() {
    const items = await collect({view:'subscriptions'},'items');
    const selected = picked()?.id;
    me().subs = items.map(s => ({
        id:s.service_id, order:s.invoice_id || '', name:s.subscriptionName || 'اشتراک ' + s.service_id.slice(-8),
        kind:s.wholesale === true ? 'عمده' : 'شخصی', tag:s.tag || '', memo:s.memo || '', days:s.days_remaining,
        observed:s.observed_at ? new Date(s.observed_at*1000).toLocaleString('fa-IR') : 'نامشخص',
        stale:s.used_bytes == null || s.remaining_bytes == null || s.days_remaining == null || s.status === 'unknown',
        pause:s.status === 'disabled', gb:s.remaining_bytes/1073741824,
        cap:(s.remaining_bytes+s.used_bytes)/1073741824
    }));
    memo3().selected = Math.max(0,me().subs.findIndex(s=>s.id===selected));
}

async function refreshHistory() {
    memo3().receipts = (await collect({export:'invoices'},'invoices')).map(item=>receipt(item));
    memo3().last = memo3().receipts[0];
}

async function refreshWalletBalance() {
    const previous = designSession.view;
    const latest = await designRequest({view:'brand'});
    if (designWeb && previous !== designSession.view) {
        location.reload();
        return false;
    }
    designBrand = latest;
    me().balance = latest.walletToman;
    return true;
}

async function catalog() {
    offers = (await designRequest({view:'offers'})).filter(o => o.durationDays && o.dataLimitBytes);
    renewal = null;
}

async function designReady(brand, initial) {
    designBrand = brand;
    me().balance = brand.walletToman;
    const section = query.get('section') || (designWeb && location.hash.startsWith('#/') ? location.hash.slice(2) : '');
    const oldManage = section === 'transfer' && !query.has('workspace') && !query.has('legacy')
        && Array.isArray(brand.workspace) && brand.workspace.includes('owner/manage');
    const requested = oldManage ? 'owner/manage' : query.get('workspace');
    if (requested) {
        if (!designWorkspaceAllowed(requested, brand)) return designShow('denied');
        if (requested === 'owner/manage' && brand.logo) brandRenderer = await import('./storefront-brand.js?v=1');
        workspace3 = {route:requested, context:designWorkspaceContext()};
        ready = true;
        return designShow('workspace', false);
    }
    await Promise.all([refreshServices(), refreshHistory(), catalog(),
        brand.logo ? import('./storefront-brand.js?v=1').then(renderer => { brandRenderer = renderer; }) : null]);
    ready = true;
    if (initial) return designShow(initial);
    if (section === 'orders' && query.get('invoice')) return openInvoice(query.get('invoice'));
    const target = designSectionPage(section);
    if (target === 'ticket') {
        if (document.body.hasAttribute('data-support')) return openTickets({});
        return designShow('support');
    }
    if (target === 'service' || target === 'qr' || target === 'config') return picked() ? designShow(target) : designShow('services');
    if (target) return designShow(target);
    if (section === 'campaigns') {
        designUnavailableText = 'تنظیم پیام‌های فروشگاهی هنوز در طراحی جدید فعال نشده است.';
        return designShow('unavailable');
    }
    if (section) {
        designUnavailableText = 'این بخش هنوز در طراحی جدید پیاده نشده است.';
        return designShow('unavailable');
    }
    designShow('home');
}
async function quote() {
    const item = offers[plan];
    const [key, requestReference] = remember(item.offer,renewal);
    const label = name3.trim();
    const draft = await designRequest({}, {requestReference, offer:item.offer,
        ...(renewal ? {renewalOf:renewal} : designBrand.subscriptionNames === true && label ? {subscriptionName:label} : {})});
    if (draft.finalPrice !== item.finalPrice) {
        forget(key);
        await catalog();
        designShow('buy');
        return flash('قیمت تغییر کرد. پلن را دوباره انتخاب کنید.');
    }
    designInvoice = null;
    designDraft = {...draft,key};
    memo3().cart = makeQuote(renewal ? 'renew' : 'purchase',draft.finalPrice,
        {name:renewal ? picked().name : draft.subscriptionName || label, g:plans()[plan][0],days:item.durationDays});
    designShow('quote');
}

async function openInvoice(id, cart) {
    const item = await designRequest({invoiceId:id});
    if (item.status === 'delivered') await refreshServices();
    const d = memo3();
    designInvoice = item;
    if (Number.isSafeInteger(item.walletToman)) me().balance = item.walletToman;
    d.active = receipt(item,cart);
    d.last = d.active;
    d.cart = d.active.q;
    d.bank = item.paymentMethod === 'manual_card' && !!item.transferCard && !item.paymentBlocked && designBrand.gatewayCards !== false;
    d.receipts = [d.active,...d.receipts.filter(r=>r.id!==id)];
    trail.length = 0;
    designShow(d.active.state === 'hold' ? 'paidWait' : d.active.state === 'fresh' ? 'methods' : 'review',false);
}

async function issue() {
    const draft = designDraft;
    const invoice = await designRequest({}, {draftId:draft.draftId});
    forget(draft.key);
    await openInvoice(invoice.invoiceId,memo3().cart);
}

async function serviceInfo() {
    const s = picked();
    if (!s?.order) return null;
    const item = await designRequest({invoiceId:s.order});
    s.url = item.subscriptionUrl;
    return item;
}

// The server encodes the authenticated delivery link. Never submit it to a third party.
function qr3(s) {
    const rows = s.matrix.split('\n');
    const size = rows.length+8;
    const dots = rows.map((row,y)=>[...row].map((cell,x)=>cell==='1' ?
        'M'+(x+4)+' '+(y+4)+'h1v1h-1z' : '').join('')).join('');
    return '<svg role="img" aria-label="کد QR اشتراک" width="240" style="max-width:100%" viewBox="0 0 '+size+' '+size
        +'" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="white"/><path fill="black" d="'+dots+'"/></svg>';
}

async function copyDesign(text) {
    if (!text) return flash('اطلاعات دریافت نشد');
    try {
        await navigator.clipboard.writeText(text);
        flash('کپی شد');
    } catch {
        modal('کپی',mono(text));
    }
}

async function act(button) {
    const action = button.dataset.go;
    if (action === 'close') return $('#dialog').close();
    if (await designAuth(action,button)) return;
    if (page === 'denied') return ownerEntry(false);
    if (!ready) return flash('در حال دریافت اطلاعات فروشگاه…');
    const [key,arg] = action.split(':');
    if (page === 'home' && ['refresh3','toggle3'].includes(key)) d.selected = 0;
    if (page === 'workspace' && workspace3.route === 'owner/manage' && key === 'account') return ownerEntry(false);
    if (workspaceAction(key)) return;
    const n = Number(arg), d = memo3(), l = fl();
    if (['renewFirst','copyFirst','qrFirst'].includes(key)) d.selected = 0;
    if (['detailSelf','primarySub','copyItem','mark3'].includes(key)) {
        if (!me().subs[n]) return;
        d.selected = n;
    }
    // Match the exact action label of the selected subscription card.
    if (key === 'primarySub') {
        const s = picked();
        if (s.stale) return act({dataset:{go:'refresh3'}});
        if (s.pause) return act({dataset:{go:'toggle3'}});
        if (!s.gb && s.days) return act({dataset:{go:'extra'}});
    }
    switch (key) {
        case 'back': {
            const previous = trail.pop() || 'home';
            designShow(previous,false);
            if (previous === 'ticket') return ticketTask(api => api.open({}));
            return;
        }
        case 'account': case 'install': case 'guide': case 'prefs': case 'security': return designShow(key);
        case 'pref': {
            const pref = prefsState();
            pref[arg] = pref[arg] === false;
            try { localStorage.setItem('yasb-prefs', JSON.stringify(pref)); } catch (_) { }
            return designShow('prefs');
        }
        case 'logoutAll': {
            try { await designRequest({session:'end-all'}, {}); } catch (_) { }
            return location.reload();
        }
        case 'home': await Promise.all([refreshServices(),refreshHistory()]); return designShow(key);
        case 'services': await refreshServices(); return designShow(key);
        case 'history': await refreshHistory(); return designShow(key);
        case 'detailSelf': return designShow('service');
        case 'refresh3':
            if (picked()?.order) await designRequest({}, {refreshSubscription:picked().order});
            await refreshServices();
            return designShow(page);
        case 'copy': case 'copySub': case 'copyItem': case 'copyFirst':
            return copyDesign((await serviceInfo())?.subscriptionUrl);
        case 'subFilter': return filterDialog();
        case 'apply3':
            Object.assign(l,{state:val3('status3'),by:val3('sort3'),max:val3('max3'),low:val3('low3'),tag:val3('tag3')});
            break;
        case 'clear3': Object.assign(l,{state:'همه',by:sorts3[0],max:'',low:'',tag:'',type:0,q:''}); break;
        case 'density': l.compact = !l.compact; break;
        case 'state3': l.state = states3[n]; break;
        case 'kind3': l.type = n; break;
        case 'more3': l.size += 8; return drawSubs();
        case 'select3': l.select = !l.select; l.selected.clear(); break;
        case 'mark3':
            if (l.selected.has(picked().id)) l.selected.delete(picked().id);
            else l.selected.add(picked().id);
            return drawSubs();
        case 'markAll': l.selected = new Set(matching().map(([s])=>s.id)); return drawSubs();
        case 'wallet': {
            if (await refreshWalletBalance()) return designShow('wallet');
            return;
        }
        case 'exportMulti': return exportSelection();
        case 'applyPromo': {
            if (page !== 'quote' || designBrand.promoDraft !== true) return;
            const code = val3('code');
            if (!code && !designDraft.code) return flash('کد تخفیف را وارد کنید.');
            const previous = designDraft;
            const next = await designRequest({promo:'1'},{draftId:previous.draftId,code});
            if (previous !== designDraft || !next.draftId || !Number.isSafeInteger(next.finalPrice) ||
                next.finalPrice<0 || !Number.isSafeInteger(next.discount) || next.discount<0 ||
                next.finalPrice+next.discount!==offers[plan].finalPrice || !(next.expiresAt>Date.now()/1000)) {
                return flash('پیش‌فاکتور معتبر دریافت نشد.');
            }
            designDraft = {...next,key:previous.key,code};
            Object.assign(d.cart,{cut:next.discount,total:next.finalPrice});
            return designShow('quote');
        }
        case 'buy': await catalog(); name3 = ''; plan = 1; return designShow('buy');
        case 'renew': case 'renewFirst': case 'primarySub': {
            const item = await serviceInfo();
            const offer = item?.renewalOffer;
            if (!offer) return flash('تمدید در دسترس نیست.');
            await catalog();
            const base = offers.find(o=>o.offer===offer.offer);
            offers = [{...base,...offer,dataLimitBytes:offer.dataLimitBytes || base?.dataLimitBytes}];
            renewal = item.invoiceId;
            plan = 0;
            return designShow('renew');
        }
        case 'choosePlan': plan = n; return designShow(page);
        case 'planGroup': case 'filter': f = n; return designShow(page);
        case 'toQuote': return quote();
        case 'methods3': return issue();
        case 'gap3': {
            if (!workspaceEnabled('charge') || !designInvoice) return;
            const amount = designInvoice.finalPrice-designInvoice.walletToman;
            if (!Number.isSafeInteger(amount) || amount<=0) return;
            workspace3 = {route:surface(role)+'/charge',context:{},amount,returnInvoice:designInvoice.invoiceId};
            return designShow('workspace');
        }
        case 'pay3': {
            const { invoiceId, finalPrice, walletToman } = designInvoice;
            if (!Number.isSafeInteger(walletToman) || walletToman < finalPrice) return openInvoice(invoiceId,d.cart);
            return modal('پرداخت از کیف پول',line('فروشگاه',store())+line('مبلغ',money(finalPrice))+
                line('مانده پس از پرداخت',money(walletToman-finalPrice))+
                note('اگر قبلاً واریز کرده‌اید، دوباره پرداخت نکنید.','gold')+b('تأیید پرداخت','spend3:'+invoiceId,'Check'));
        }
        case 'spend3': {
            if (arg !== designInvoice?.invoiceId || !$('#dialog').open) return;
            try {
                const payment = await designRequest({}, {payFromWallet:arg});
                me().balance = payment.walletToman;
                return await openInvoice(arg,d.cart);
            } catch (error) {
                if (error.status === 401) throw error;
                if (error.status === 409) {
                    await openInvoice(arg,d.cart);
                    return flash('وضعیت سفارش به‌روز شد. روش پرداخت را دوباره بررسی کنید.');
                }
                return modal('پیگیری پرداخت',note('وضعیت سفارش را پیش از پرداخت دوباره بررسی کنید.','gold')+
                    b('استعلام دوباره','openReq:'+arg,'RefreshCw'));
            }
        }
        case 'gateway': return designShow('gateway');
        case 'card3': case 'card':
            if (d.bank && d.active.state === 'fresh' && designInvoice.expiresAt > Date.now()/1000) return designShow('card');
            return openInvoice(designInvoice.invoiceId);
        case 'bank3': return copyDesign(designInvoice.transferCard);
        case 'amount3': return copyDesign(String(designInvoice.finalPrice));
        case 'send3': {
            if (!$('#photo3').files.length) return flash('انتخاب تصویر از دستگاه');
            const photo = await prepareReceipt($('#photo3').files[0]);
            const invoice = designInvoice.invoiceId;
            await designRequest({card:'upload'}, {invoice,photo});
            return openInvoice(invoice,d.cart);
        }
        case 'openReq': return openInvoice(arg);
        case 'alerts': await refreshHistory(); return designShow('alerts');
        case 'ticket': case 'support': case 'late3':
            if (/^[A-Za-z0-9_]{5,32}$/.test(designBrand.directSupport || '')) {
                const destination = 'https://t.me/'+designBrand.directSupport;
                if (designTelegram?.openTelegramLink) return designTelegram.openTelegramLink(destination);
                return location.assign(destination);
            }
            if (!document.body.hasAttribute('data-support')) return flash('پشتیبانی فعال نیست.');
            return openTickets(key === 'late3' && designInvoice ? {newTicket:designInvoice.invoiceId} : {});
        case 'config':
            if (!(await serviceInfo())?.subscriptionUrl) return flash('اطلاعات دریافت نشد');
            return designShow('config');
        case 'file3': {
            if (!picked()?.url) return;
            const a = document.createElement('a');
            a.download = 'subscription.txt';
            a.href = URL.createObjectURL(new Blob([picked().url],{type:'text/plain'}));
            a.click();
            setTimeout(()=>URL.revokeObjectURL(a.href),1000);
            return;
        }
        case 'qrFirst': case 'qr': {
            if (!picked()?.order) return flash('اطلاعات دریافت نشد');
            const {matrix} = await designRequest({invoiceId:picked().order},undefined,'qr');
            picked().matrix = matrix;
            return designShow('qr');
        }
        case 'loyalty': designShow('loyalty'); return;
        case 'agency': return designShow('agency');
        case 'other3': return modal('مدیریت '+safe(picked().name),list(
            row('MapPin','تغییر موقعیت','','relocate'),
            row('Undo2','درخواست بازپرداخت','','askRefund'),row('Headphones','پشتیبانی','','support')));
        case 'userMove': return flash('انتقال مالکیت در طراحی جدید هنوز فعال نشده است.');
        case 'meterBill': if (workspaceEnabled('meterBill')) return workspaceAction('meterBill'); designUnavailableText='صورتحساب مصرف در طراحی جدید هنوز فعال نشده است.'; return designShow('unavailable');
        default: return flash('این امکان برای حساب شما فعال نیست.');
    }
    l.size = 8;
    designShow('services');
}

document.addEventListener('input',event=>{
    if (event.target.id === 'q3') { fl().q = event.target.value; drawSubs(); }
    if (event.target.id === 'label') name3 = event.target.value;
    if (event.target.id === 'photo3') $('#photoLabel').textContent = event.target.files[0]?.name || 'انتخاب تصویر از دستگاه';
});
document.addEventListener('click',async event=>{
    const ticketButton = event.target.closest('#tickets3 [data-section],#tickets3 [data-thread],#tickets3 [data-file],#tickets3 [data-close-ticket],#tickets3 [data-new-ticket],#tickets3 [data-ticket-page]');
    if (ticketButton) {
        event.preventDefault();
        return ticketTask(api => api.open(ticketButton.dataset));
    }
    const button = event.target.closest('[data-go]');
    if (!button) return;
    event.preventDefault();
    if (processing) return;
    processing = true;
    try {
        await act(button);
    } catch (error) {
        if (error.status === 401) return location.reload();
        console.error(error);
        flash(error.status === 409 ? 'درخواست معتبر نیست. دوباره تلاش کنید.' : 'اطلاعات دریافت نشد');
    } finally { processing = false; }
});
document.addEventListener('submit',event=>{
    event.preventDefault();
    if (event.target.matches('[data-ticket-form]')) return ticketTask(api => api.submit(event.target));
    if (event.target.id === 'auth') designAuth('submit',event.target);
});
designApplyTheme(designTheme());
if (!designWeb) designTelegram?.onEvent?.('themeChanged',()=>designApplyTheme(designTelegram.colorScheme));
matchMedia('(prefers-color-scheme: dark)').addEventListener?.('change',()=>{ if (!designTelegram?.colorScheme) designApplyTheme(designTheme()); });
document.addEventListener('DOMContentLoaded',()=>{
    designApplyTheme(designTheme());
    const oldShop = designWeb && /^#shop\/s-([a-f0-9]{12}(?:[a-f0-9]{4})?)$/.exec(location.hash);
    if (oldShop) return location.replace(new URL('../s/'+oldShop[1],location.href));
    designAuth('boot');
});
window.addEventListener('pageshow',event=>{
    if (event.persisted && !designWeb && page === 'workspace' && workspace3?.route === 'owner/manage') location.reload();
});
window.addEventListener('hashchange',()=>{
    if (designWeb && location.hash.startsWith('#shop/')) return location.reload();
    const launch = new URLSearchParams(location.hash.slice(1)).get('tgWebAppData');
    if (!designWeb && launch !== null && launch !== designTelegram?.initData) location.reload();
});
if ('serviceWorker' in navigator) {
    const worker = /\/(s|shop)\/[^/]+$/.test(location.pathname) ? './worker.js' : '../app/storefront-worker.php';
    navigator.serviceWorker.register(worker, { updateViaCache: 'none' }).catch(() => {});
}
