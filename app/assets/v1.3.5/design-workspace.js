// Shared by the storefront and independently mounted operator shells.
let tickets3, workspace3;
const fundingRoute = route => ['web/charge','owner/agencyFund','web/agencyFund','owner/fundStatus','web/fundStatus'].includes(route);
function walletPage() {
    return split(card(pair(box('Wallet'),pill(store()))+'<h2>موجودی کیف پول</h2><strong class="money">'+
        designBalance(true)+'</strong>'+(workspaceEnabled('charge') ? b('شارژ کیف پول','charge','Plus') : ''),'wallet3'),
        list(row('ReceiptText','سفارش‌ها و پرداخت‌ها','','history'),
            workspaceEnabled('ledger') ? row('History','گردش کیف پول','','ledger') : '',
            row('Headphones','پشتیبانی','','support')));
}
function exportSelection() {
    const rows = me().subs.filter(item => fl().selected.has(item.id) && !item.moved);
    if (!rows.length) return flash('ابتدا اشتراک‌ها را انتخاب کنید.');
    // Data only. No delivery URLs, personal notes or spreadsheet formulas.
    const data = rows.map(s => ({id:s.id,name:s.name,status:status3(s),
        days:s.stale ? null : s.days,remainingGB:s.stale ? null : s.gb}));
    const download = document.createElement('a');
    download.href = URL.createObjectURL(new Blob([JSON.stringify(data,null,2)],{type:'application/json'}));
    download.download = 'subscriptions.json';
    download.click();
    setTimeout(()=>URL.revokeObjectURL(download.href),30000);
}

function mountTickets() {
    const root = $('#tickets3');
    root.innerHTML = '<p role="status">دریافت گفتگوها…</p>';
    tickets3 = import('./storefront-support.js?v=1').then(module =>
        module.supportView(root,designRequest,()=>{}));
}
function openTickets(data) {
    designShow('ticket');
    return ticketTask(api => api.open(data));
}
async function ticketTask(task) {
    const root = $('#tickets3');
    if (!root || root.hasAttribute('aria-busy')) return;
    root.setAttribute('aria-busy','true');
    try {
        const api = await tickets3;
        if (!root.isConnected) return;
        await task(api);
        root.querySelectorAll('.btn-primary,.btn-ghost').forEach(button=>{
            button.classList.toggle('alt',button.classList.contains('btn-ghost'));
        });
        root.querySelector('h2')?.setAttribute('tabindex','-1');
        root.querySelector('h2')?.focus();
    } catch (error) {
        if (!root.isConnected) return;
        if (error.status === 401) return location.reload();
        if (!root.querySelector('article')) root.innerHTML = card(note('گفتگوها دریافت نشد.')+b('تلاش دوباره','ticket','RefreshCw'));
        else flash(error.status === 413 ? 'حداکثر حجم پیوست یک مگابایت است.' :
            error.status === 400 ? 'موضوع و پیام را بررسی کنید.' : 'درخواست تکمیل نشد. گفتگو را بررسی کنید.');
    } finally { root.removeAttribute('aria-busy'); }
}

// The server advertises route keys, never markup, handlers, selectors or API URLs.
const YASBWorkspace = (() => {
    const registry = new Map(groups.flatMap(([,actor,views])=>views.map(([key,title])=>[actor+'/'+key,title])));
    // Contextual destinations reached from a role's own controls.
    const secondary = new Set([
        'admin/adjust','admin/preview','owner/prefs','owner/receiptDesk','owner/tenantPreview',
        'dealer/config','dealer/gateStop','dealer/guide','dealer/prefs','dealer/qr',
        'dealer/reset','dealer/security','dealer/tglogin','dealer/trial',
        'dealer/newpass','dealer/change','dealer/passkeys','dealer/connect','dealer/groupRenew',
        'owner/setup'
    ]);
    const variants = {rename3:'نام اشتراک',toggle3:'وضعیت اشتراک',labelMulti:'برچسب گروهی',
        relocate:'تغییر موقعیت',askRefund:'درخواست بازپرداخت',beginMulti:'تمدید گروهی',ledger:'گردش کیف پول'};
    const title = route => route === 'owner/setup' ? 'کارت و پشتیبانی' : secondary.has(route) ? names[route.split('/')[1]]||'جزئیات' : route === 'owner/manage' ? 'مدیریت فروشگاه' : (registry.has(route) && (titles3[route.split('/')[1]] || registry.get(route))) || (/^(web|dealer)\//.test(route) &&
        Object.hasOwn(variants,route.split('/')[1]) ? variants[route.split('/')[1]] : '');
    const inputs = {
        charge:['amount'],agencyFund:['amount'],adjust:['amount','reason'],expense:['amount','reason'],
        rename3:['name','memo'],labelMulti:['tag'],askRefund:['reason'],reject:['reason'],refund:['reason'],
        newPerson:['person','contact'],editor:['volume','days','price'],broadcast:['message'],response:['message'],
        cleanup:['retention'],coupon:['code','percent'],meterRules:['unit','rate','ceiling'],wholesaleDesk:['unit','rate'],
        bank:['cardNumber','holder'],collect:['amount','reason'],manual:['person','price','days','volume'],
        extra:['volume'],extraTime:['days'],wholesale:['count'],bulk:['count'],redeem:['code']
    };
    const labels = {amount:'مبلغ (تومان)',reason:'توضیح',memo:'یادداشت خصوصی',name:'نام اشتراک',tag:'برچسب',person:'نام شخص',
        contact:'راه ارتباطی',volume:'حجم (گیگابایت)',days:'مدت (روز)',price:'قیمت فروش (تومان)',
        message:'متن پیام',retention:'مهلت حذف (روز)',code:'کد',percent:'درصد',unit:'مبنای محاسبه',
        rate:'نرخ واحد (تومان)',ceiling:'سقف هزینه (تومان)',cardNumber:'شماره کارت',holder:'نام صاحب کارت',count:'تعداد'};
    const numeric = new Set(['amount','volume','days','price','retention','percent','rate','ceiling','count']);
    function control(spec) {
        const {key,options,value,required=true} = spec;
        if (!/^[a-zA-Z][a-zA-Z0-9_]{0,40}$/.test(key)) throw Error('Invalid field');
        const attrs = ' name="'+key+'"'+(required?' required':'');
        const caption = safe(spec.label || labels[key] || key);
        const initial = safe(value);
        let widget;
        if (options) widget = '<select'+attrs+'><option value="">انتخاب کنید</option>'+options.map(o=>
            '<option value="'+safe(o.id)+'"'+(o.id===value?' selected':'')+'>'+safe(o.label)+'</option>').join('')+'</select>';
        else if (spec.type==='toggle') widget = '<input type="checkbox" name="'+key+'"'+(value===true?' checked':'')+'>';
        else if (key==='message'||key==='reason'||spec.type==='textArea')
            widget = '<textarea maxlength="4000" rows="4"'+attrs+'>'+initial+'</textarea>';
        else widget = '<input maxlength="'+(spec.maxLength||160)+'"'+attrs+' value="'+initial+'"'+(spec.placeholder?' placeholder="'+safe(spec.placeholder)+'"':'')+(numeric.has(key)||spec.type==='integer'?
            ' dir="ltr" inputmode="numeric" pattern="[0-9۰-۹٠-٩٬, ]+" data-integer':'')+'>';
        return '<label>'+caption+widget+'</label>';
    }
    function fields(route,model) {
        const key = route.split('/')[1];
        const specs = model.fields ?? (inputs[key]||[]).map(key=>({key,required:!['contact','memo'].includes(key)}));
        const funding = ['agencyFund','charge'].includes(key);
        if (!funding) return specs.map(spec=>control(spec.key==='unit'&&!spec.options ?
            {...spec,options:[{id:'gb',label:'به‌ازای گیگابایت'},{id:'hour',label:'به‌ازای ساعت'}]} : spec)).join('');
        const amounts = (model.presets||[]).filter(n=>Number.isSafeInteger(n)&&n>0);
        const methods = (model.methods||[]).filter(m=>['manual','instant','crypto','gateway','stars'].includes(m)
            && (route!=='dealer/charge'||m==='manual'));
        if (!methods.length) return '';
        const methodsFa = {manual:'کارت‌به‌کارت (تأیید دستی)',instant:'کارت‌به‌کارت (تأیید فوری)',
            crypto:'رمزارز',gateway:'درگاه بانکی',stars:'استارز'};
        return control({key:'amount'})+'<div class="group">'+amounts.map(n=>
            '<button type="button" class="btn alt slim" data-amount="'+n+'">'+fa(n)+'</button>').join('')+
            '</div><fieldset><legend>روش پرداخت</legend>'+methods.map(m=>
                '<label class="row"><input type="radio" name="method" required value="'+m+'">'+methodsFa[m]+'</label>').join('')+'</fieldset>';
    }
    function report(model) {
        const metrics=(model.metrics||[]).map(m=>card('<small>'+safe(m.label)+'</small><strong dir="auto">'+
            safe(m.value)+'</strong><small>'+safe(m.period)+'</small>')).join('');
        const series=model.series||[];
        const max=series.reduce((n,x)=>Math.max(n,Math.abs(Number(x.value)||0)),1);
        return (metrics?'<div class="workspace-kpi">'+metrics+'</div>':'')+(series.length?
            card(section(safe(model.seriesTitle||'روند دوره'))+series.map(x=>line(safe(x.label),safe(x.display??x.value))+
                '<meter aria-label="'+safe(x.label)+'" min="0" max="'+max+'" value="'+
                Math.abs(Number(x.value)||0)+'"></meter>').join('')):'');
    }
    function mount(root,{route,allowed,request,context={},exit,ownerHeader}) {
        if (!title(route) || !allowed.includes(route)) throw Error('Unavailable route');
        const actor = route.split('/')[0];
        allowed=allowed.filter(key=>key.startsWith(actor+'/') && title(key));
        const trail=[];
        function transition(next, record, remember=true) {
            if (pending||!allowed.includes(next)) return;
            if (remember) trail.push({route,context});
            route=next;
            current=null;
            context=record;
            root.innerHTML='<p role="status">در حال دریافت…</p>';
            root.scrollIntoView({block:'start'});
            return send({phase:'read'});
        }
        let serial = 0, pending = false, current, action, original, draft, ref, queryText = '';
        const normal = text => String(text).toLowerCase().replace(/ي/g,'ی').replace(/ك/g,'ک')
            .replace(/[۰-۹٠-٩]/g,d=>String(d.charCodeAt(0)%16)).trim();
        function draw(model) {
            const rows = model.rows||[], links = (model.links||[]).filter(x=>title(x.route)&&allowed.includes(x.route));
            const summary = (model.summary||[]).map(x=>line(safe(x.label),'<bdi>'+safe(x.value)+'</bdi>')).join('');
            const items = rows.map((x,i)=>'<button type="button" class="row" data-index="'+i+'"'+
                (x.route&&title(x.route)&&allowed.includes(x.route)?'':' disabled')+'><span class="grow"><b>'+
                safe(x.label)+'</b><small>'+safe(x.detail)+'</small></span><bdi>'+safe(x.value)+'</bdi></button>').join('');
            const navigation = actor==='admin'?admNav:actor==='owner'?ownerNav:[];
            const menu=navigation.filter(([key])=>allowed.includes(actor+'/'+key)).map(([key,label,icon])=>
                '<button type="button" class="btn slim '+(route===actor+'/'+key?'':'alt')+
                '" data-nav="'+key+'">'+ic(icon)+safe(label)+'</button>').join('');
            const editor = model.submit ? fields(route,model) : '';
            const canSubmit = model.submit && (editor || !['agencyFund','charge'].includes(route.split('/')[1]));
            root.innerHTML = pair('<h2 tabindex="-1">'+safe(title(route))+'</h2>','<button class="link" data-exit>بازگشت</button>')+
                (menu?'<nav class="workspace-nav" aria-label="مدیریت">'+menu+'</nav>':'')+
                (model.message ? note(safe(model.message)) : '')+report(model)+(summary ? card(summary) : '')+
                (links.length ? list(...links.map((x,i)=>'<button class="row" data-link="'+i+'">'+safe(x.label||title(x.route))+ic('ChevronLeft')+'</button>')) : '')+
                (canSubmit ? '<form class="card stack">'+editor+'<button class="btn">بررسی و ادامه</button></form>':'')+
                (rows.length?'<input type="search" aria-label="جست‌وجو در این صفحه" placeholder="جست‌وجو در این صفحه">'+list(items)+
                    '<p hidden role="status">نتیجه‌ای پیدا نشد.</p>':'')+
                (model.next?'<button class="btn alt" data-next>صفحهٔ بعد</button>':'')+
                (!rows.length&&!summary&&!model.metrics?.length&&!model.series?.length&&!links.length&&!model.message&&!canSubmit?'<p role="status">موردی برای نمایش وجود ندارد.</p>':'');
            root.querySelector('h2').focus({preventScroll:true});
            current = {model,rows,links};
            original = action = null;
        }
        function back() {
            if(pending)return;
            const previous=trail.pop();
            return previous?transition(previous.route,previous.context,false):exit();
        }
        root.onkeydown=event=>{
            if(event.key!=='Escape'||root.querySelector('dialog[open]')||pending)return;
            const edit=root.querySelector('[data-edit]:not(:disabled)');
            if(edit){ event.preventDefault();edit.click(); }
        };
        root.onworkspaceback=()=>{
            if(pending||!root.isConnected)return;
            const top=Array.from(root.querySelectorAll('dialog[open]')).pop();
            if(top)return top.dispatchEvent(new Event('cancel',{cancelable:true}));
            const edit=root.querySelector('[data-edit]:not(:disabled)');
            if(edit)return edit.click();
            back();
        };
        async function send(payload,target=root) {
            if (pending || !root.isConnected||!target.isConnected) return;
            pending = true;
            const id = ++serial;
            root.setAttribute('aria-busy','true');
            target.setAttribute('aria-busy','true');
            target.querySelector('[role=alert]')?.remove();
            try {
                const model = await request({route,context,...payload});
                if (id!==serial||!root.isConnected) return;
                if (model?.route!==route) throw Error('Route mismatch');
                if (payload.phase==='commit' && !model.message && !model.summary?.length) throw Error('Missing outcome');
                if (payload.phase==='review') {
                    if (!model.token || !model.summary?.length) throw Error('Missing review');
                    ref=payload.reference;
                    original = target.querySelector('form');
                    action = model.token;
                    const policy=['owner/localPolicy','admin/rules'].includes(route);
                    original.hidden=!policy;
                    const rows=model.summary.map(x=>line(safe(x.label),typeof x.value==='number'?fa(x.value):safe(x.value))).join('');
                    if(policy) {
                        const review=document.createElement('dialog');
                        review.className='policy-review';
                        review.setAttribute('aria-label','بازبینی تغییرات');
                        review.innerHTML=pair('<h2>بازبینی تغییرات</h2>',
                            '<button type="button" class="ic btnic" data-edit aria-label="بستن">' + (ic('X') || '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>') + '</button>')+
                            '<div class="stack" style="margin-top:16px">'+rows+
                            note('دسترسی به سوابق و حق ماندهٔ قبلی محفوظ است.','sky')+
                            '<button class="btn" data-confirm>'+ic('Check')+'ثبت نسخه</button></div>';
                        review.oncancel=event=>{
                            event.preventDefault();
                            if(!pending)review.querySelector('[data-edit]').click();
                        };
                        original.after(review);
                        review.showModal();
                    } else {
                        original.insertAdjacentHTML('afterend',card(section('تأیید نهایی')+rows+
                            grp('<button class="btn" data-confirm>تأیید</button>',
                            '<button class="btn out" data-edit>ویرایش</button>')));
                        original.nextElementSibling.querySelector('[data-edit]').focus();
                    }
                } else if (route==='owner/editor' && payload.phase==='commit') {
                    flash(model.message);
                    queueMicrotask(back);
                } else if (['owner/receipt','owner/receiptDesk'].includes(route) && payload.phase==='commit') {
                    flash(model.message);
                    queueMicrotask(()=>{
                        if (trail.length) return back();
                        transition('owner/inbox',{},false);
                    });
                } else if (model.layout==='v32') {
                    await YASBScreens.render(root,model,{allowed,back,open:transition,send,ownerHeader});
                    original=action=null;
                    current={model,rows:[],links:[]};
                } else draw(model);
            } catch (error) {
                if (id!==serial||!root.isConnected) return;
                if ([401,403].includes(error.status)) {
                    root.innerHTML = '<p role="alert">دسترسی ندارید.</p><button class="btn out" data-exit>بازگشت</button>';
                    return;
                }
                if (['owner/localPolicy','admin/rules'].includes(route) && error.status===409 && payload.phase!=='read') {
                    target.insertAdjacentHTML('afterbegin','<div role="alert">درخواست معتبر نیست. تنظیمات فعلی را دوباره بررسی کنید.'+
                        '<button class="link" data-reload>بازخوانی</button></div>');
                    const reload=target.querySelector('[data-reload]');
                    reload.onclick=()=>send({phase:'read'},target);
                    reload.focus();
                    const edit=target.querySelector('[data-edit]');
                    if(edit)edit.disabled=false;
                    return;
                }
                if (route==='owner/editor' && (payload.phase==='commit' || error.status===409)) {
                    const uncertain=payload.phase==='commit' && error.status!==409;
                    root.innerHTML='<div role="alert">'+(uncertain?'نتیجهٔ ثبت مشخص نیست. پیش از هر اقدامی فهرست را بررسی کنید.':
                        'پلن یا نرخ تغییر کرده یا قابل ثبت نیست. فهرست را دوباره بررسی کنید.')+
                        '<button class="btn out" data-exit>بازخوانی پلن‌ها</button></div>';
                    root.querySelector('[data-exit]').focus();
                    return;
                }
                if (route==='owner/bank' && error.status===409 && payload.phase!=='read') {
                    const review=payload.phase==='review';
                    const reason=error.reason||error.data?.obj?.reason;
                    const detail=reason==='invalid_card'?'شماره کارت باید ۱۶ رقم و معتبر باشد (رقم کنترلی کارت را بررسی کنید).'
                        :reason==='invalid_holder'?'نام صاحب کارت را فقط با حروف و بدون رقم وارد کنید.'
                        :reason==='unchanged'?'مشخصات جدید با کارت و صاحب کارت فعلی یکسان است؛ تغییری وارد کنید.'
                        :(error.data?.msg||'شماره کارت و نام صاحب کارت را بررسی کنید.');
                    target.insertAdjacentHTML('afterbegin','<div role="alert">'+(review?detail:
                        'این درخواست دیگر معتبر نیست. وضعیت کارت را دوباره بررسی کنید.<button class="link" data-reload>بازخوانی</button>')+'</div>');
                    if(!review)target.querySelector('[data-reload]').onclick=()=>send({phase:'read'},target);
                    return;
                }
                if (['owner/receipt','owner/receiptDesk'].includes(route) && [400,409].includes(error.status)) {
                    const refresh=error.status===409;
                    target.insertAdjacentHTML('afterbegin','<div role="alert">'+(refresh?
                        'رسید یا مرجع قابل ثبت نیست. وضعیت واریز را دوباره بررسی کنید.<button class="link" data-reload>بازخوانی</button>':
                        'مرجع مستقل و تأیید تطبیق الزامی است.')+'</div>');
                    if (refresh) target.querySelector('[data-reload]').onclick=()=>send({phase:'read'},target);
                    return;
                }
                if (!current) {
                    root.querySelector('p[role=status]')?.remove();
                    if (!root.querySelector('[data-exit]')) root.insertAdjacentHTML('beforeend','<button class="btn out" data-exit>بازگشت</button>');
                }
                if(payload.phase==='commit'){
                    const confirm=target.querySelector('[data-confirm]');
                    if(confirm)confirm.disabled=true;
                }
                target.insertAdjacentHTML('afterbegin','<div role="alert">'+(payload.phase==='commit'?
                    'نتیجه نامشخص است. با همان شناسه پیگیری کنید.':'اطلاعات دریافت نشد.')+
                    '<button class="link" data-retry>تلاش دوباره</button></div>');
                target.querySelector('[data-retry]').onclick = ()=>send(payload,target);
                target.querySelector('[data-retry]').focus();
            } finally { pending = false; root.removeAttribute('aria-busy'); target.removeAttribute('aria-busy'); }
        }
        root.oninput = event=>{
            if (event.target.closest('form')&&!pending) root.querySelector('[role=alert]')?.remove();
            if (event.target.closest('.screen-body') || event.target.type!=='search') return;
            queryText = normal(event.target.value);
            root.querySelectorAll('[data-index]').forEach(el=>{el.hidden=!normal(el.textContent).includes(queryText);});
            root.querySelector('[role=status]').hidden = !!root.querySelector('[data-index]:not([hidden])');
        };
        root.onsubmit = event=>{
            event.preventDefault();
            if (pending||event.target.hidden||event.target.classList.contains('screen-body')) return;
            draft = Object.fromEntries(new FormData(event.target));
            for (const el of event.target.elements) {
                if (el.type==='checkbox') draft[el.name]=el.checked;
                if (el.hasAttribute('data-integer')) {
                    const value=normal(el.value).replace(/[٬, ]/g,'');
                    if (!value&&!el.required) continue;
                    if (!/^[0-9]+$/.test(value)||!Number.isSafeInteger(+value)||+value<1||
                        (el.name==='percent'&&+value>100)) return flash('مقدار '+(labels[el.name]||'عددی')+' معتبر نیست.');
                    draft[el.name]=+value;
                }
            }
            ref = crypto.randomUUID();
            send({phase:'review',values:draft,reference:ref});
        };
        root.onclick = event=>{
            const button=event.target.closest('button');
            if (!button||pending) return;
            const data=button.dataset;
            if ('exit' in data) return back();
            if (data.nav) return transition(actor+'/'+data.nav,{});
            if ('amount' in data) root.querySelector('[name=amount]').value=fa(data.amount);
            if ('edit' in data && original) {
                root.querySelector('[role=alert]')?.remove();
                original.hidden=false;
                original.nextElementSibling.close?.();
                original.nextElementSibling.remove();
                action=null;
                (original.querySelector('[data-intent=preview3]')||
                    original.querySelector('input:not(:disabled),textarea:not(:disabled),select:not(:disabled),button:not([hidden])'))?.focus();
                return;
            }
            if ('confirm' in data && action) {
                root.querySelector('[data-edit]').disabled = true;
                button.disabled=true;
                return send({phase:'commit',token:action,reference:ref},button.closest('dialog')||root);
            }
            if ('next' in data) return send({phase:'read',after:current.model.next});
            const link = current?.rows[data.index] || current?.links[data.link];
            if (link?.route&&allowed.includes(link.route)&&title(link.route)) {
                return transition(link.route,{id:link.id});
            }
        };
        root.innerHTML='<p role="status">در حال دریافت…</p>';
        return send({phase:'read'});
    }
    return {mount,registry,secondary};
})();

function workspaceEnabled(key) {
    return Array.isArray(designBrand.workspace) && designBrand.workspace.includes(surface(role)+'/'+key);
}
// Give direct owner launches and legacy round trips a real history entry.
// Customer catalog and subscriptions load only when entering the customer account.
function ownerEntry(manage) {
    const url = new URL(location.href);
    url.searchParams.delete('ownerReturn');
    url.searchParams.delete('legacy');
    url.searchParams.set('ui','design');
    url.searchParams.set('section',manage ? 'transfer' : 'account');
    if (manage) url.searchParams.set('workspace','owner/manage');
    else url.searchParams.delete('workspace');
    location.assign(url);
}

function workspaceAction(key) {
    const management = {'@admin':'admin/dash',manage:'owner/manage',rules:'admin/rules',localPolicy:'owner/localPolicy',creditHub:'owner/creditHub'}[key];
    if (typeof management==='string' && Array.isArray(designBrand.workspace) && designBrand.workspace.includes(management)) {
        if (key === 'manage' && page === 'account' && ['shop','dealer','web'].includes(role)) {
            ownerEntry(true);
            return true;
        }
        workspace3={route:management,context:{}};
        designShow('workspace');
        return true;
    }
    if (!['rename3','toggle3','labelMulti','relocate','askRefund','beginMulti','ledger','charge',
        'meterBill','payg','extra','extraTime','reserve','redeem','agencyFund','fundStatus','prefs','referral','sendWallet','agency','loyalty','apply','wholesale','trial','passkeys'].includes(key)
        || !workspaceEnabled(key)) return false;
    const context = {};
    if (['labelMulti','beginMulti'].includes(key)) {
        context.ids = me().subs.filter(s=>!s.moved && fl().selected.has(s.id)).map(s=>s.id);
        if (!context.ids.length) { flash('ابتدا اشتراک‌ها را انتخاب کنید.'); return true; }
    } else if (['rename3','toggle3','relocate','askRefund','extra','extraTime','reserve'].includes(key)) {
        if (!picked()?.id) return false;
        context.id = picked().id;
    }
    workspace3 = {route:surface(role)+'/'+key,context};
    designShow('workspace');
    return true;
}
function openOwnerSetup() {
    workspace3 = {route:'owner/setup', context:{}};
    designShow('workspace');
}
function mountOwnerSetup(root) {
    const isWeb = designWeb;
    const hasBank = Array.isArray(designBrand.workspace) && designBrand.workspace.includes('owner/bank');
    const back = () => {
        workspace3 = {route:'owner/settings', context:{}};
        designShow('workspace');
    };
    const support = designBrand.directSupport || '';
    root.innerHTML = pair('<h2 tabindex="-1">کارت و پشتیبانی</h2>', '<button type="button" class="link" data-setup-back>بازگشت</button>') +
        card('<h2>کارت دریافت وجه</h2>' +
            '<p class="muted">' + (hasBank ? 'برای تغییر کارت، شمارهٔ جدید و نام صاحب کارت را وارد کنید.' : 'شمارهٔ کارت و نام صاحب کارت را برای دریافت وجه ثبت کنید.') + '</p>' +
            '<form class="owner-setup" data-card-form>' +
            '<label>شماره کارت<input name="card" dir="ltr" inputmode="numeric" autocomplete="off" maxlength="19" required></label>' +
            (isWeb ? '<label>رمز حساب فروشگاه<input name="password" type="password" dir="ltr" autocomplete="current-password" required></label>'
                   : '<label>نام صاحب کارت<input name="holder" dir="ltr" autocomplete="off" maxlength="80" required></label>') +
            '<button class="btn" type="submit">' + (isWeb ? 'ثبت کارت' : hasBank ? 'درخواست تغییر کارت' : 'ثبت کارت') + '</button>' +
            '<p role="status" data-card-status></p></form>') +
        (!isWeb ? card('<h2>پشتیبانی</h2>' +
            '<p class="muted">' + (support ? 'آیدی فعلی: @' + safe(support) : 'آیدی پشتیبانی هنوز ثبت نشده است.') + '</p>' +
            '<form class="owner-setup" data-support-form>' +
            '<label>آیدی پشتیبانی (بدون @)<input name="username" dir="ltr" autocomplete="off" maxlength="32" required></label>' +
            '<button class="btn alt" type="submit">ذخیره پشتیبانی</button>' +
            '<p role="status" data-support-status></p></form>')
            : card('<h2>پشتیبانی</h2><p class="muted">' + (support ? 'آیدی پشتیبانی: @' + safe(support) : 'پشتیبانی مستقیم برای این فروشگاه تنظیم نشده است.') + '</p>'));
    const heading = root.querySelector('h2');
    if (heading) heading.focus({preventScroll:true});
    root.onclick = event => {
        const button = event.target.closest('[data-setup-back]');
        if (button) back();
    };
    const cardForm = root.querySelector('[data-card-form]');
    if (cardForm) cardForm.onsubmit = async event => {
        event.preventDefault();
        const status = cardForm.querySelector('[data-card-status]');
        const card = (cardForm.elements.card.value || '')
            .replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d))
            .replace(/[٠-٩]/g, d => '٠١٢٣٤٥٦٧٨٩'.indexOf(d))
            .replace(/[ -]/g, '').trim();
        if (!/^[0-9]{12,19}$/.test(card)) { status.textContent = 'شماره کارت را درست وارد کنید.'; return; }
        const button = cardForm.querySelector('button');
        if (button) button.disabled = true;
        status.textContent = 'در حال ثبت…';
        try {
            let result;
            if (isWeb) {
                result = await designRequest({session:'seller-register-card'}, {card, password: cardForm.elements.password.value});
                cardForm.elements.password.value = '';
                status.textContent = result && result.registered ? 'کارت ثبت شد.' : 'کارت ثبت نشد.';
            } else if (hasBank) {
                result = await designRequest({card:'rotate'}, {card, holder: cardForm.elements.holder.value.trim()});
                status.textContent = 'فرمان تأیید را در ربات اصلی بفرستید:';
                if (result && typeof result.command === 'string') {
                    const out = document.createElement('div');
                    out.className = 'result';
                    out.dir = 'ltr';
                    out.textContent = result.command;
                    status.after(out);
                }
            } else {
                result = await designRequest({card:'register'}, {card, holder: cardForm.elements.holder.value.trim()});
                status.textContent = result && result.registered ? 'کارت ثبت شد.' : 'کارت ثبت نشد.';
            }
        } catch (error) {
            status.textContent = error.status === 409 ? 'کارت فعلی یا اطلاعات واردشده معتبر نیست.' : error.status === 401 ? 'رمز حساب یا نشست معتبر نیست.' : 'ثبت کارت انجام نشد. دوباره تلاش کنید.';
        } finally {
            if (button) button.disabled = false;
        }
    };
    const supportForm = root.querySelector('[data-support-form]');
    if (supportForm) supportForm.onsubmit = async event => {
        event.preventDefault();
        const status = supportForm.querySelector('[data-support-status]');
        const username = (supportForm.elements.username.value || '').trim().replace(/^@+/, '');
        if (!/^[A-Za-z0-9_]{4,32}$/.test(username)) { status.textContent = 'آیدی پشتیبانی معتبر نیست.'; return; }
        const button = supportForm.querySelector('button');
        if (button) button.disabled = true;
        status.textContent = 'در حال ذخیره…';
        try {
            const result = await designRequest({support:'direct'}, {username});
            status.textContent = result && result.username ? 'آیدی پشتیبانی ذخیره شد: @' + result.username : 'آیدی پشتیبانی ذخیره نشد.';
        } catch (error) {
            status.textContent = error.status === 409 ? 'آیدی پشتیبانی معتبر نیست.' : 'ذخیره پشتیبانی انجام نشد.';
        } finally {
            if (button) button.disabled = false;
        }
    };
}
function mountWorkspace() {
    const workspace = workspace3;
    const actor = workspace.route.split('/')[0];
    const root=$('#workspace3');
    const ownerHeader = actor === 'owner' && Array.isArray(designBrand.workspace)
        && designBrand.workspace.includes('owner/manage') ? $('.top') : null;
    if (workspace.route === 'owner/setup') {
        if (!designWorkspaceAllowed('owner/setup', designBrand)) return designShow('account');
        return mountOwnerSetup(root);
    }
    if (ownerHeader) {
        ownerHeader.querySelector('.brand').dataset.go='manage';
        ownerHeader.querySelector('.nav').replaceChildren();
        ownerHeader.querySelector('[data-go="alerts"]')?.remove();
    }
    const host=!designWeb && designTelegram?.BackButton;
    if(host?.onClick && host.offClick){
        const back=()=>root.onworkspaceback?.();
        host.onClick(back);
        host.show();
        const cleanup=new MutationObserver(()=>{
            if(root.isConnected)return;
            cleanup.disconnect();
            host.offClick(back);
            if(!$('#workspace3'))host.hide();
        });
        cleanup.observe(document.getElementById('app'),{childList:true});
    }
    YASBWorkspace.mount(root,{
        ...workspace,ownerHeader,allowed:designBrand.workspace.filter(r=>r.startsWith(actor+'/')),
        request:async payload=>{
            if (!fundingRoute(payload.route)) return designRequest({workspace:'1'},payload);
            const model=await designRequest({}, {...payload,funding:true});
            const amount=workspace.amount;
            const field=model.inputs?.sum;
            if (payload.phase==='read' && field && !field.disabled && !field.value &&
                Number.isSafeInteger(amount) && amount>=(field.min??1) && amount<=(field.max??Number.MAX_SAFE_INTEGER)) {
                model.inputs.sum={...field,value:amount};
            }
            return model;
        },
        exit:async ()=>{
            if (workspace.returnInvoice) {
                try { return await openInvoice(workspace.returnInvoice); }
                catch (error) {
                    if (error.status===401) return location.reload();
                    designShow('history',false);
                    return flash('وضعیت سفارش دریافت نشد.');
                }
            }
            if (role === 'shop' && workspace.route === 'owner/manage') return ownerEntry(false);
            if (!designWeb && ['owner/bank','owner/localPolicy','owner/creditHub','owner/agencyFund','owner/fundStatus',
                'owner/settings','owner/orders','owner/ownerView','owner/inbox','owner/products'].includes(workspace.route)
                && !trail.length) {
                if (designBrand.workspace.includes('owner/manage')) return ownerEntry(true);
                return designShow('account',false);
            }
            const previous=trail.pop()||'account';
            designShow(previous,false);
            if (workspace.route==='web/charge' && ['wallet','home'].includes(previous)) {
                try {
                    if (await refreshWalletBalance() && page===previous) designShow(previous,false);
                } catch (error) {
                    if (error.status===401) return location.reload();
                    if (page===previous) flash('ماندهٔ کیف پول دریافت نشد.');
                }
            }
        }
    });
}
