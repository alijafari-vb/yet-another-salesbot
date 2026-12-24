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
const flag = key => (key === 'web' && designBrand.webSales !== false) || (key === 'card' && memo3().bank)
    || (['wallet','spend'].includes(key) && Number.isSafeInteger(designInvoice?.walletToman))
    || (key === 'deposit' && workspaceEnabled('charge'))
    || (key === 'online' && designInvoice?.paymentMethod !== 'manual_card' && !!designInvoice?.paymentInstructions);
const designBalance = currency => me().balance == null ? '—' : (currency ? money : fa)(me().balance);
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
        const failure = body?.draftId ? await response.json().catch(() => null) : null;
        const paymentUnavailable = failure?.obj?.reason === 'payment_unavailable'
            || (body?.draftId && response.status === 503 && !!failure?.obj?.reason);
        throw Object.assign(new Error('Checkout request unsuccessful'), { status: response.status, paymentUnavailable });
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

function designLegacy(section, fromManage = false) {
    const url = new URL(location.href);
    url.searchParams.delete('workspace');
    url.searchParams.set('legacy','1');
    url.searchParams.set('section',section);
    if (fromManage) {
        url.searchParams.set('ownerReturn','manage');
        return location.assign(url);
    }
    if (designWeb) url.hash = '/'+section;
    location.replace(url);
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
    if (ready && !workspaceEnabled('meterBill')) $('main [data-go="meterBill"]')?.remove();
    if (page === 'account' && ready) {
        const scopes = Array.isArray(designBrand.workspace) ? designBrand.workspace : [];
        if (!scopes.includes('admin/dash')) $('main [data-go="@admin:dash"]')?.remove();
        const actions = (scopes.includes('admin/rules') ? row('SlidersHorizontal','سیاست فروشگاه‌ها','شارژ، کیف پول، عضویت و مجوزها','rules') : '')+
            (scopes.includes('owner/manage') ? row('Store','مدیریت فروشگاه من','','manage') : '')+
            (scopes.includes('owner/localPolicy') ? row('Settings','اختیارهای فروشگاه','','localPolicy') : '')+
            (scopes.includes('owner/creditHub') ? row('Wallet','اعتبار نمایندگی','','creditHub') : '');
        if (actions) $('main').insertAdjacentHTML('beforeend',list(actions));
        for (const key of ['meterBill','redeem','prefs','referral','sendWallet']) {
            if (!workspaceEnabled(key)) $('main [data-go="'+key+'"]')?.remove();
        }
    }
    if (page === 'ticket') mountTickets();
    if (page === 'workspace') {
        $('main > .titlebar')?.remove();
        mountWorkspace();
    }
    window.scrollTo(0,0);
}

function designContent() {
    switch (page) {
        case 'denied': return card('<p role="alert">دسترسی ندارید.</p>');
        case 'ticket': return '<div class="workspace stack" id="tickets3"></div>';
        case 'wallet': return walletPage();
        case 'workspace': return '<div class="workspace stack" id="workspace3"></div>';
        case 'home': return home3();
        case 'account': return stack(account3(), workspaceEnabled('meterBill') ? list(row('ChartSpline','صورتحساب مصرف','محاسبه و ریز دوره','meterBill')) : '');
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
    const customerView = role === 'shop' && query.get('view') === 'customer' && !query.has('workspace')
        && ['', 'guide'].includes(section);
    const oldManage = section === 'transfer' && role === 'shop' && !query.has('workspace') && !query.has('legacy')
        && Array.isArray(brand.workspace) && brand.workspace.includes('owner/manage');
    const requested = oldManage ? 'owner/manage' : query.get('workspace');
    const manage = requested === 'owner/manage' && role === 'shop' && Array.isArray(brand.workspace)
        && brand.workspace.includes(requested);
    if (requested === 'owner/manage' && !manage) return designShow('denied');
    const ownerEntryRoutes = ['owner/settings','owner/orders','owner/ownerView','owner/fundStatus','owner/inbox','owner/products'];
    if (ownerEntryRoutes.includes(requested) && (role !== 'shop' || !brand.workspace?.includes(requested))) {
        return designShow('denied');
    }
    if (manage || [...ownerEntryRoutes,'owner/bank','owner/localPolicy','owner/creditHub','owner/agencyFund','owner/report','owner/expense','web/agencyFund','web/fundStatus','admin/rules'].includes(requested)) {
        if (!Array.isArray(brand.workspace) || !brand.workspace.includes(requested)) {
            throw new Error('Unavailable workspace');
        }
        if (manage && brand.logo) brandRenderer = await import('./storefront-brand.js?v=1');
        workspace3 = {route:requested,context:{}};
        ready = true;
        return designShow('workspace',false);
    }
    // The bot's "My account" link opens the customer's account for sellers too.
    // The separate management entry still carries the owner operations.
    const telegramAccount = role === 'shop' && section === 'account' && !query.has('workspace');
    const needsLegacyManagement = !telegramAccount && !customerView && (brand.ownerPurchase || brand.pendingReceipts);
    if (needsLegacyManagement || section === 'campaigns' ||
        new URLSearchParams(designTelegram?.initData).get('start_param')?.startsWith('seller_')) return designLegacy(section || 'home');
    await Promise.all([refreshServices(), refreshHistory(), catalog(),
        brand.logo ? import('./storefront-brand.js?v=1').then(renderer => { brandRenderer = renderer; }) : null]);
    ready = true;
    if (initial) return designShow(initial);
    if (requested && Array.isArray(brand.workspace) && brand.workspace.includes(requested) &&
        ['admin','owner',surface(role)].includes(requested.split('/')[0]) && (YASBWorkspace.registry.has(requested)||YASBWorkspace.secondary.has(requested))) {
        workspace3={route:requested,context:{}};
        return designShow('workspace');
    }
    if (section === 'orders' && query.get('invoice')) return openInvoice(query.get('invoice'));
    if (section === 'tickets' && document.body.hasAttribute('data-support')) return openTickets({});
    if (section === 'wallet') return designShow('wallet');
    if (section === 'guide') return designShow('guide');
    if (section && !['home','services','buy','account','orders'].includes(section)) return designLegacy(section);
    designShow(section === 'orders' ? 'history' : section || 'home');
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
    if (!ready) return location.reload();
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
        case 'account': case 'install': case 'guide': return designShow(key);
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
        case 'agency': case 'loyalty': return designLegacy('account');
        case 'other3': return modal('مدیریت '+safe(picked().name),list(
            row('ArrowLeftRight','انتقال مالکیت','','userMove'),row('MapPin','تغییر موقعیت','','relocate'),
            row('Undo2','درخواست بازپرداخت','','askRefund'),row('Headphones','پشتیبانی','','support')));
        case 'userMove': return designLegacy('services');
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
document.addEventListener('DOMContentLoaded',()=>{
    document.body.classList.toggle('dark',matchMedia('(prefers-color-scheme: dark)').matches);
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
