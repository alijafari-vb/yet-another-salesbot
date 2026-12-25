// The layout is a versioned same-origin asset. Only scalar data and capabilities
// come from the authenticated endpoint. There is no HTML interpreter for responses.
const YASBScreens = (() => {
    const cache = new Map();
    const actors = new Set(['admin','owner','dealer','web']);
    const tags = new Set('div span b bdi small p i strong br hr h1 h2 article section table tr td th thead tbody details summary button input label select textarea'.split(' '));
    const own = (o,k) => Object.hasOwn(o || {},k) ? o[k] : undefined;
    const scalar = value => ['string','number'].includes(typeof value) ? String(value) : '';
    async function layout(route,dialog=false) {
        const actor = route.split('/')[0];
        if (!actors.has(actor)) throw Error('Unknown surface');
        const extra=route.includes('#')||YASBWorkspace.secondary.has(route);
        const resource=dialog?'dialogs':extra?'states':actor;
        if (!cache.has(resource)) {
            const link = document.querySelector('link[data-layout="'+resource+'"]');
            if (!link || new URL(link.href).origin !== location.origin) throw Error('Missing layout asset');
            cache.set(resource,fetch(link.href,{credentials:'same-origin'}).then(response=>{
                if (!response.ok) throw Error('Layout unavailable');
                return response.json();
            }).catch(error=>{cache.delete(resource);throw error;}));
        }
        const source=await cache.get(resource);
        const tree=own(dialog||extra?own(source,actor):source,route);
        if (!tree) throw Error('Unknown layout');
        return tree;
    }

    const ownerSections = new Map([['owner/manage/n23','shop'],['owner/settings/n26','transfer']]);
    const previews=new Map([
        ['owner/launch|view','dealer/home'],['owner/manage|view','dealer/home'],
        ['owner/settings|view','dealer/home'],['admin/rules|entry3','web/home']
    ]);

    function build(tree,model,allowed,preview=false) {
        const form=document.createElement('form');
        form.className='screen-body';
        const actions=new WeakMap();
        const actor=model.route.split('/')[0];
        const fields=new Map();
        const prefix='screen-'+(model.dialog||model.route).replace('/','-')+'-';
        function visual(parent,scope) {
            const template=document.createElement('template');
            if (parent?.class?.split(' ').includes('qr')) {
                const matrix=scope.matrix;
                if (typeof matrix==='string' && matrix.length<33000) {
                    const rows=matrix.split('\n');
                    if (rows.length>=21 && rows.length<=177 && rows.every(r=>r.length===rows.length&&/^[01]+$/.test(r)))
                        template.innerHTML=qr3({matrix});
                }
            } else if (parent?.class?.includes('heroStats') || model.route==='admin/dash') {
                const values=scope.trend;
                if (Array.isArray(values)&&values.length>1&&values.length<=366&&values.every(Number.isFinite)) {
                    const min=Math.min(...values),range=Math.max(...values)-min||1;
                    const points=values.map((v,i)=>[i*320/(values.length-1),92-(v-min)*82].join(',')).join(' ');
                    template.innerHTML='<svg viewBox="0 0 320 100" aria-hidden="true" width="100%"><polyline fill="none" stroke="currentColor" stroke-width="3" points="'+points+'"/></svg>';
                }
            } else if(parent?.class?.includes('hero3')) template.innerHTML=scenery();
            else template.innerHTML=ic('Send');
            return template.content;
        }
        function node(spec,scope,instance='',parent) {
            if (typeof spec==='string') return document.createTextNode(spec);
            if (spec.text) return document.createTextNode(scalar(own(scope.values,spec.text))||'—');
            const [tag,a,...children]=spec;
            if (tag==='icon' && a==='unknown')return visual(parent,scope);
            if (tag==='icon') {
                const icon=document.createElement('template');
                icon.innerHTML=ic(a);
                return icon.content;
            }
            const state=own(scope.states,a.key)||{};
            const repeats=own(scope.repeat,a.key);
            if (Array.isArray(repeats)) {
                const list=document.createDocumentFragment();
                repeats.forEach((row,i)=>list.append(node(spec,{...row,repeat:undefined},'-'+a.key+'-'+i)));
                return list;
            }
            const el=document.createElement(tags.has(tag)?tag:'div');
            el.dataset.slot=a.key;
            if (a.class) el.className=a.class;
            for (const attr of ['dir','type','inputmode','autocomplete','role','aria-live','maxlength','accept','rows','tabindex','min','placeholder']) {
                if (a[attr]!==undefined) el.setAttribute(attr,a[attr]);
            }
            if (a.for) el.htmlFor=prefix+a.for+instance;
            if (a.label) el.setAttribute('aria-label',a.label);
            if (a.bar) el.style.width=Math.max(0,Math.min(100,Number(state.percent)||0))+'%';
            if (state.hidden ?? a.hidden) el.hidden=true;
            if (state.tone==='gold' && ((model.route==='owner/manage' && a.key==='n7') ||
                (model.route==='owner/localPolicy' && a.key==='n84') ||
                (model.route==='admin/rules' && a.key==='n141'))) {
                el.classList.replace('green','gold');
            }
            if (['owner/inbox','owner/receipt','owner/receiptDesk'].includes(model.route) &&
                el.classList.contains('pill') && ['green','red'].includes(state.tone)) {
                el.classList.replace('gold',state.tone);
            }
            for (const c of ['sel','on','active','marked']) if (state.active?.includes(c)) el.classList.add(c);
            if (a.field) {
                const key=a.field+instance;
                const f=own(scope.inputs,a.field);
                if (model.route==='owner/localPolicy' && a.field.startsWith('set3_') && f?.disabled) {
                    const locked=document.createElement('span');
                    locked.className='pill gold';
                    locked.textContent='محدود در مرکز';
                    return locked;
                }
                el.name=key;
                if(a.type==='password')el.dataset.private='1';
                el.id=prefix+key;
                fields.set(key,el);
                el.disabled=!f || f.disabled===true;
                el.required=f?.required===true;
                const bankNumber=model.route==='owner/bank' && a.field==='cardNo' && f?.editable===true && !preview;
                if (bankNumber) {
                    el.inputMode='numeric';
                    el.autocomplete='off';
                    el.dir='ltr';
                }
                if ((a.readonly && !bankNumber) || f?.readonly) el.readOnly=true;
                if (f?.maxLength && ['text','password','textarea','search'].includes(el.type)) el.maxLength=Math.min(4000,Math.max(1,Number(f.maxLength)||1));
                if (f?.label) el.setAttribute('aria-label',scalar(f.label));
                if (tag==='select') {
                    for (const opt of f?.options||[]) el.add(new Option(scalar(opt.label),scalar(opt.id)));
                }
                if (el.type==='checkbox') el.checked=f?.value===true;
                else if (el.type!=='file' && el.type!=='password') el.value=scalar(f?.value);
                if (f?.integer) {
                    el.inputMode='numeric';
                    el.dataset.integer='1';
                    el.dataset.minimum=String(f.min??0);
                    el.dataset.maximum=String(f.max??Number.MAX_SAFE_INTEGER);
                }
            }
            if (tag==='button') {
                const binding=own(scope.actions,a.key);
                const route=actor==='owner'&&a.action==='rules'?'owner/localPolicy':actor+'/'+a.action;
                const local=a.action==='back'?{kind:'back'}:!a.parameter&&allowed.includes(route)?{kind:'open',route}:null;
                const command=a.action==='eye'&&binding!==null?{kind:'eye'}:model.dialog&&a.action==='close'&&a.label==='بستن'?{kind:'back'}:
                    binding===undefined?local:binding;
                if(preview){
                    el.disabled=true;
                    el.type='button';
                } else if (command?.kind==='disabled') {
                    el.disabled=true;
                    el.type='button';
                    el.setAttribute('aria-disabled','true');
                } else if (command?.kind==='owner-legacy' && (model.dialog ||
                    role!=='shop' || !allowed.includes('owner/manage') ||
                    ownerSections.get(model.route+'/'+a.key)!==command.section)) {
                    el.hidden=el.disabled=true;
                } else if (command?.kind==='preview' && (model.dialog || !command.model || command.model.fixtureOnly ||
                    !command.route || previews.get(model.route+'|'+a.action)!==command.route)){
                    el.hidden=el.disabled=true;
                } else if (a.action==='samplePhoto'||!command || command.enabled===false || (command.kind==='open' && !allowed.includes(command.route))) {
                    el.hidden=true;
                    el.disabled=true;
                } else {
                    actions.set(el,{...command,key:a.key,action:a.action});
                    el.dataset.intent=a.action;
                    if (command.selected!==undefined) {
                        el.setAttribute('aria-pressed',String(command.selected===true));
                        el.classList.toggle('sel',command.selected===true);
                    }
                }
            }
            for (const child of children) el.append(node(child,scope,instance,a));
            if (model.route==='admin/rules' && a.key==='n26' && !model.policy) el.textContent='پیش‌فرض نمایندگان';
            return el;
        }
        for(const spec of tree.slice(2))form.append(node(spec,model));
        if (!model.dialog && Array.isArray(model.rows) && model.rows.length && !(model.route==='owner/orders' && model.repeat?.n12)) {
            const list=document.createElement('div');
            list.className='list';
            list.dataset.rows='1';
            for (const row of model.rows) {
                const item=document.createElement('div'), grow=document.createElement('span');
                item.className='row';
                grow.className='grow';
                const label=document.createElement('b'), detail=document.createElement('small');
                label.textContent=scalar(row?.label);
                detail.textContent=scalar(row?.detail);
                const value=document.createElement('bdi');
                value.textContent=scalar(row?.value);
                grow.append(label,detail);
                item.append(grow,value);
                list.append(item);
            }
            form.append(list);
        }
        if (model.save===true&&fields.size) {
            const save=document.createElement('button');
            save.type='button';
            save.className='btn';
            save.textContent='بازبینی و ذخیره';
            save.dataset.intent='save';
            actions.set(save,{kind:'review',key:'save',action:'save'});
            form.append(save);
        }
        for(const [name,input] of fields) {
            if (!input.labels?.length&&!input.hasAttribute('aria-label')) {
                const previous=input.previousElementSibling;
                if (previous?.tagName==='LABEL') previous.htmlFor=input.id;
                else input.setAttribute('aria-label',input.placeholder||name);
            }
        }
        return {form,actions,fields};
    }

    async function sheet(parent,button,cmd,model,handlers) {
        if (parent.getAttribute('aria-busy')==='true'||parent.querySelector(':scope > dialog[open]')) return;
        const actor=model.route.split('/')[0];
        const preview=cmd.kind==='preview';
        const key=preview?cmd.route:cmd.dialog||actor+'/'+cmd.action;
        if(preview && (model.dialog || previews.get(model.route+'|'+cmd.action)!==key))throw Error('Invalid preview');
        if((!preview&&!key.startsWith(actor+'/'))||!cmd.model||cmd.model.fixtureOnly)throw Error('Invalid dialog');
        const dialog=document.createElement('dialog');
        if(parent.closest('#workspace3')?.querySelectorAll('dialog[open]').length>=4)throw Error('Dialog stack full');
        dialog.className='screen-dialog';
        dialog.setAttribute('aria-label','جزئیات');
        dialog.dataset.screen=key;
        const back=()=>{if (!dialog.hasAttribute('aria-busy'))dialog.close();};
        dialog.addEventListener('cancel',e=>{
            e.preventDefault();
            if(dialog.querySelector('[data-confirm]')) {
                const edit=dialog.querySelector('[data-edit]');
                if(edit&&!edit.disabled)edit.click();
                else if(dialog.querySelector('[data-retry]'))back();
                return;
            }
            back();
        });
        dialog.addEventListener('close',()=>{
            dialog.remove();
            if(button.isConnected)button.focus({preventScroll:true});
        },{once:true});
        parent.append(dialog);
        parent.setAttribute('aria-busy','true');
        try {
            if(preview){
                // Detached presentation only. Never mount a customer workspace or carry its commands.
                const {form}=build(await layout(key),{...cmd.model,route:key,dialog:undefined,save:false},[],true);
                form.querySelectorAll('input,textarea,select,button').forEach(el=>el.disabled=true);
                form.addEventListener('submit',e=>e.preventDefault());
                const header=document.createElement('div'),heading=document.createElement('h2'),close=document.createElement('button');
                header.className='between';
                heading.textContent='پیش‌نمایش فروشگاه';
                close.type='button';
                close.className='btn alt slim';
                close.dataset.intent='close';
                close.textContent='بستن';
                close.onclick=back;
                header.append(heading,close);
                form.prepend(header);
                dialog.append(form);
            }else await render(dialog,{...cmd.model,route:model.route,dialog:key},
                {...handlers,back,source:{intent:cmd.action,slot:cmd.key,id:cmd.id}});
            if(!dialog.isConnected)return;
            const heading=dialog.querySelector('h2');
            if(heading)dialog.setAttribute('aria-label',heading.textContent);
            dialog.showModal();
            (dialog.querySelector('input:not(:disabled):not([hidden]),textarea:not(:disabled),select:not(:disabled)')||
                dialog.querySelector('button:not([hidden])'))?.focus({preventScroll:true});
        } catch(error) {
            dialog.remove();
            throw error;
        } finally {parent.removeAttribute('aria-busy');}
    }

    // The policy service owns the available scopes, delegation and final decision.
    // Preview only the changed draft. Never derive new authority from a tab label.
    function policyScreen(form,actions,fields,model) {
        const {scope,shops=[],brand,effective,inherited={},localOff=[],bank,source}=model.policy;
        const local=model.route==='owner/localPolicy';
        const slot=n=>form.querySelector('[data-slot=n'+n+']');
        if(!local) {
            const tabs=slot(19);
            tabs.hidden=false;
            tabs.replaceChildren();
            tabs.setAttribute('role','group');
            tabs.setAttribute('aria-label','محدودهٔ سیاست');
            for(const choice of [{id:'main',label:'اصلی'},{id:'default',label:'پیش‌فرض نمایندگان'},...shops]) {
                const button=document.createElement('button');
                button.type='button';
                button.dataset.intent='scope3';
                button.dataset.scope=choice.id;
                button.textContent=scalar(choice.label);
                button.classList.toggle('sel',scope===choice.id);
                button.setAttribute('aria-pressed',String(scope===choice.id));
                actions.set(button,{kind:'policyScope',id:choice.id});
                tabs.append(button);
            }
            slot(26).textContent=scope==='main'?'اصلی':scalar(brand);
        }
        // Caps and channel addresses are not part of this versioned request.
        for(const [key,field] of fields)if(!key.startsWith('set3_')) {
            field.closest('label')?.remove();
            fields.delete(key);
        }
        slot(local?63:120).textContent='وضعیت مؤثر '+scalar(brand);
        const output=slot(local?64:121);
        output.setAttribute('aria-live','polite');
        const warning=document.createElement('div');
        warning.className='notice gold';
        output.append(warning);
        const origin=local?slot(94):document.createElement('div');
        if(!local) {
            origin.className='between line';
            origin.innerHTML='<span class="muted">منشأ شارژ</span><b></b>';
            output.append(origin);
        }
        function update() {
            const value=key=>fields.get('set3_'+key)?.value;
            function on(key) {
                const mode=value(key);
                if(!mode)return effective[key]===true;
                if(!local && scope.startsWith('shop:') && localOff.includes(key))return false;
                if(mode==='inherit')return (inherited[key]??effective[key])===true;
                return mode==='on';
            }
            const card=on('card') && bank===true;
            const deposit=on('wallet') && on('deposit') && (card||on('online')||on('crypto'));
            [deposit,on('wallet')&&on('spend'),on('online'),on('crypto'),card].forEach((enabled,index)=>{
                const pill=slot((local?68:125)+4*index);
                pill.textContent=enabled?'فعال':index===0?'غیرفعال':'بسته';
                pill.classList.toggle('green',enabled);
                pill.classList.toggle('gold',!enabled);
            });
            slot(local?87:144).textContent=on('channel')?'الزامی':'اختیاری';
            slot(local?90:147).textContent=on('phone')?'الزامی':'اختیاری';
            warning.hidden=deposit;
            warning.textContent=deposit?'':!on('wallet')?'کیف غیرفعال است.':!on('deposit')?'شارژ تازه بسته است.':'روش وصول فعالی وجود ندارد.';
            origin.hidden=scope==='main'||scope==='default';
            const restricted=local?value('deposit')==='off':localOff.includes('deposit');
            origin.querySelector('b').textContent=restricted?'محدودیت محلی':local?scalar(source):
                value('deposit')==='inherit'?'پیش‌فرض مرکز':'استثنای '+scalar(brand);
        }
        form.addEventListener('change',update);
        update();
    }

    function fundingStatus(funding,refresh) {
        const status=document.createElement('section');
        status.className='card stack';
        status.setAttribute('aria-label','پیگیری شارژ');
        const display=value=>'<bdi>'+safe(value)+'</bdi>';
        const amount=Number.isSafeInteger(funding.amountToman) ? money(funding.amountToman) : '';
        const expiry=Number.isSafeInteger(funding.expiresAt) ? new Date(funding.expiresAt*1000).toLocaleString('fa-IR') : '';
        const cardNo=funding.status==='pending' && /^\d{16}$/.test(funding.card) ? funding.card : '';
        status.innerHTML='<h2>پیگیری شارژ</h2>'+line('شناسهٔ پیگیری',display(funding.id))+
            (amount ? line('مبلغ درخواست',amount) : '')+
            (funding.destination ? line('مقصد',display(funding.destination)) : '')+
            (expiry ? line('مهلت واریز',display(expiry)) : '')+
            (cardNo ? line('شماره کارت','<bdi dir="ltr">'+cardNo+'</bdi>')+
                (funding.holder ? line('به نام',display(funding.holder)) : '') : '');
        const control=(label,action)=>{
            const button=document.createElement('button');
            button.type='button';
            button.className='btn out';
            button.textContent=label;
            button.onclick=action;
            return button;
        };
        const buttons=document.createElement('div');
        buttons.className='group';
        if(cardNo) buttons.append(control('کپی شماره کارت',()=>copyDesign(cardNo)),
            control('کپی مبلغ',()=>copyDesign(String(funding.amountToman))));
        buttons.append(control('استعلام دوباره',refresh));
        status.append(buttons);
        return status;
    }

    function planEditor(form,actions,model,read) {
        const {item,rates}=model.plan;
        const slot=n=>form.querySelector('[data-slot="n'+n+'"]');
        const version=model.rateVersion||'';
        if(!item)slot(5).textContent='پلن جدید';
        else {
            if(!item.enabled)slot(27).textContent='ازسرگیری عرضه';
            if(model.actions.archive) {
                const archive=document.createElement('button');
                archive.type='button';
                archive.className='link';
                archive.dataset.intent='archive';
                archive.textContent='بایگانی پلن';
                actions.set(archive,{...model.actions.archive,key:'archive',action:'archive'});
                slot(24).append(archive);
            }
        }
        const update=()=>{
            const {vol,days,sale,name}=read();
            const rate=rates.find(r=>r.gb===vol&&r.days===days);
            const priced=Number.isSafeInteger(sale)&&sale>0;
            const valid=rate&&priced&&sale>=Math.max(rate.cost,rate.renew||0)&&sale<=99999999999;
            slot(23).disabled=!valid;
            const customName=typeof name==='string'?name.trim():'';
            const autoName=rate?fa(vol)+' گیگ '+fa(days)+' روزه':'';
            slot(18).textContent=rate?(customName||autoName):'هزینه پس از تعیین حجم و مدت';
            slot(19).hidden=!rate;
            slot(21).textContent=rate?money(rate.cost):'';
            const margin=cost=>(sale>=cost?'سود ':'زیان ')+money(Math.abs(sale-cost));
            const estimate=rate&&Number.isFinite(vol)&&Number.isFinite(days)&&vol>0&&days>0
                ? ' · برآورد مصرف: روزانه '+(Math.round(vol/days*100)/100)+' گیگ ('+fa(vol)+' گیگ در '+fa(days)+' روز)' : '';
            const versionText=version?' · نسخهٔ نرخ: '+version:'';
            slot(22).className='notice '+(valid?'green':rate&&priced?'red':'gold');
            slot(22).textContent=!rate ? (rates.length?'ترکیب‌های مجاز · '+rates.map(r=>fa(r.gb)+' گیگ / '+fa(r.days)+' روز').join('، '):'نرخ فعال موجود نیست.')
                : !priced?'قیمت فروش را وارد کنید.'+versionText:margin(rate.cost)+(rate.renew?' · تمدید با قیمت فروش جدید · '+margin(rate.renew):'')+estimate+versionText;
        };
        form.addEventListener('input',update);
        update();
    }

    function receiptScreen(form,model,open) {
        const slot = key => form.querySelector('[data-slot="'+key+'"]');
        if (model.route==='owner/inbox') {
            if (model.receiptEmpty) slot('n12').innerHTML=note('موردی در این بخش وجود ندارد.','sky');
            if (model.receiptNext) {
                const next=document.createElement('button');
                next.type='button';
                next.className='btn alt';
                next.textContent='صفحهٔ بعد';
                next.onclick=()=>open(model.route,model.receiptNext);
                slot('n6').append(next);
            }
            return;
        }
        const evidence=model.receiptEvidence;
        if (!evidence || model.dialog) return;
        if (/^[0-9a-f]{32}$/.test(evidence.invoice)) slot('n20').title=evidence.invoice;
        if (['image/jpeg','image/png','image/webp'].includes(evidence.type) &&
            typeof evidence.photo==='string' && evidence.photo.length<=1398104 && /^[A-Za-z0-9+/]+={0,2}$/.test(evidence.photo)) {
            const image=document.createElement('img');
            image.src='data:'+evidence.type+';base64,'+evidence.photo;
            image.alt='تصویر رسید واریز';
            image.style.cssText='display:block;width:100%;height:auto;max-height:180px;object-fit:contain;margin-top:12px;border-radius:8px';
            slot('n9').append(image);
        }
        if (evidence.reason) slot('n24').insertAdjacentHTML('beforeend',line('پیام',safe(evidence.reason)));
        slot('n42').placeholder='مرجع واریز ثبت‌شده در بانک';
        slot('n42').inputMode='numeric';
        slot('n42').autocomplete='off';
        if (evidence.pending) {
            if (evidence.expired) slot('n45').textContent='مهلت این سفارش پایان یافته است.';
            return;
        }
        const box=slot('n39');
        box.innerHTML=note(safe(evidence.message))+line('مرجع','<bdi>'+safe(evidence.reference||'—')+'</bdi>');
        const inbox=document.createElement('button');
        inbox.type='button';
        inbox.className='link';
        inbox.textContent='صف واریزها';
        inbox.onclick=()=>open('owner/inbox',{},false);
        box.append(inbox);
    }

    async function render(root,model,{allowed,back,open,send,source,ownerHeader}) {
        if(model.fixtureOnly) throw Error('Fixture model rejected');
        const variant=model.variant?model.route+'#'+model.variant:model.route;
        const tree=await layout(model.dialog||variant,!!model.dialog);
        if (!root.isConnected) return;
        const {form,actions,fields}=build(tree,model,allowed);
        if (!model.dialog && ['owner/inbox','owner/receipt','owner/receiptDesk'].includes(model.route)) receiptScreen(form,model,open);
        if(model.policy && ['admin/rules','owner/localPolicy'].includes(model.route))policyScreen(form,actions,fields,model);
        const actor=model.route.split('/')[0];
        const nav=document.createElement('nav');
        nav.className='workspace-nav';
        nav.setAttribute('aria-label','مسیرهای مجاز');
        const menu=ownerHeader?.querySelector('.nav') || nav;
        menu.replaceChildren();
        const entries=model.dialog?[]:actor==='admin'?admNav:actor==='owner'?ownerNav:[];
        for(const [key,label,icon] of entries) {
            const route=actor+'/'+key;
            if (!allowed.includes(route)) continue;
            const button=document.createElement('button');
            button.type='button';
            button.className=ownerHeader ? (model.route===route?'sel':'') : 'btn slim'+(model.route===route?'':' alt');
            if (model.route===route) button.setAttribute('aria-current','page');
            button.innerHTML=ic(icon);
            button.append(label);
            button.onclick=()=>{if(!root.hasAttribute('aria-busy')&&model.route!==route)open(route,{})};
            menu.append(button);
        }
        if(!model.dialog&&!form.querySelector('[data-intent="back"]:not([hidden])')) {
            const leave=document.createElement('button');
            leave.type='button';
            leave.className='link';
            leave.textContent='بازگشت';
            leave.onclick=()=>{if(!root.hasAttribute('aria-busy'))back()};
            nav.append(leave);
        }
        const notices=document.createElement('div');
        notices.setAttribute('role','status');
        notices.hidden=!model.message;
        notices.className='notice';
        notices.textContent=scalar(model.message);
        if (model.route==='owner/bank' && /^\/verifycard [a-f0-9]{32}$/.test(model.verificationCommand)) {
            const command=document.createElement('input');
            command.value=model.verificationCommand;
            command.dir='ltr';
            command.readOnly=true;
            command.setAttribute('aria-label','فرمان تأیید کارت');
            command.onclick=()=>command.select();
            const copy=document.createElement('button');
            copy.type='button';
            copy.className='btn out';
            copy.textContent='کپی فرمان';
            copy.onclick=()=>copyDesign(command.value);
            notices.append(command,copy);
            form.querySelector('section')?.remove();
        }
        const status=fundingRoute(model.route) && model.funding?.id
            ? fundingStatus(model.funding,()=>send({phase:'read'},root)) : null;
        root.replaceChildren(nav,notices,...(status ? [status] : []),form);
        nav.hidden=!nav.childElementCount;
        const fail=msg=>{notices.hidden=false;notices.textContent=msg;notices.scrollIntoView({block:'nearest'});};
        let method=model.route==='web/charge' ? 'manual' : null;
        const select=(intent,chosen)=>{
            for(const b of form.querySelectorAll('button[data-intent]')) {
                if (b.dataset.intent!==intent) continue;
                b.setAttribute('aria-pressed',String(b===chosen));
                b.classList.toggle('sel',b===chosen);
            }
        };
        function read() {
            const values=Object.create(null);
            for(const [key,field] of fields) {
                if(field.disabled)continue;
                field.setCustomValidity('');
                if(field.type==='file')continue;
                let value=field.type==='checkbox'?field.checked:field.value;
                if(field.dataset.integer && value!=='') {
                    const digits=value.replace(/[۰-۹٠-٩]/g,d=>d.charCodeAt(0)%16).replace(/[,٬ ]/g,'');
                    if(!/^\d+$/.test(digits)||!Number.isSafeInteger(+digits)||+digits<Number(field.dataset.minimum)||+digits>Number(field.dataset.maximum)){
                        field.setCustomValidity('عدد خارج از محدوده است.');
                    } else value=+digits;
                }
                values[key]=value;
            }
            const selection=Object.create(null);
            for(const button of form.querySelectorAll('button[aria-pressed=true]:not([hidden])')){
                const command=actions.get(button);
                if(command?.kind==='select'&&!command.all&&command.group&&command.id!=null)
                    (selection[command.group]??=[]).push(command.id);
            }
            if(Object.keys(selection).length)values.selection=selection;
            if(method) values.method=method;
            return values;
        }
        form.oninput=event=>{
            event.target.setCustomValidity?.('');
            if(event.target.type==='file'){
                const label=event.target.labels?.[0]?.querySelector('span');
                if(label)label.textContent=event.target.files[0]?.name||'انتخاب تصویر از دستگاه';
            }
            const rule=own(model.inputs,event.target.name);
            if(!rule?.filter)return;
            const norm=s=>s.toLowerCase().replace(/ي/g,'ی').replace(/ك/g,'ک').replace(/[۰-۹٠-٩]/g,d=>d.charCodeAt(0)%16).trim();
            const q=norm(event.target.value);
            for(const element of form.querySelectorAll('[data-slot]')) {
                if(Array.isArray(rule.filter)&&rule.filter.includes(element.dataset.slot)&&!element.disabled&&model.states?.[element.dataset.slot]?.hidden!==true)
                    element.hidden=!!q&&!norm(element.textContent).includes(q);
            }
        };
        if(model.route==='owner/editor' && model.plan)planEditor(form,actions,model,read);
        form.onsubmit=event=>{
            event.preventDefault();
            const button=form.querySelector('button[data-intent="save"],button[data-intent="savePlan"],button[data-intent="toCharge3"],button[data-intent="wcCreate"],button[data-intent="approve3"]');
            if(button&&!form.hidden)button.click();
        };
        form.onclick=async event=>{
            const button=event.target.closest('button');
            const cmd=button&&actions.get(button);
            if(!cmd||form.hidden||!form.isConnected)return;
            event.stopPropagation();
            event.preventDefault();
            if(root.hasAttribute('aria-busy'))return;
            if(cmd.kind==='back')return back();
            if(cmd.kind==='owner-setup')return openOwnerSetup();
            if(cmd.kind==='policyScope' && model.route==='admin/rules' && model.policy) {
                if(cmd.id!==model.policy.scope) return open(model.route,{scope:cmd.id},false);
                return;
            }
            if(cmd.kind==='eye'){
                const input=button.parentElement.querySelector('input');
                if(!input||!['text','password'].includes(input.type))return;
                const visible=input.type==='password';
                input.type=visible?'text':'password';
                button.setAttribute('aria-pressed',String(visible));
                button.setAttribute('aria-label',visible?'پنهان کردن رمز':'نمایش رمز');
                button.innerHTML=ic(visible?'EyeOff':'Eye');
                return;
            }
            if(cmd.kind==='step'){
                const field=fields.get(cmd.field);
                if(!field||field.disabled||field.readOnly||!field.dataset.integer)return;
                const value=Number(read()[cmd.field]);
                if(!Number.isSafeInteger(value)||![1,-1].includes(cmd.delta))return;
                field.value=String(Math.max(+field.dataset.minimum,Math.min(+field.dataset.maximum,value+cmd.delta)));
                field.dispatchEvent(new Event('input',{bubbles:true}));
                return;
            }
            if(cmd.kind==='clear'){
                for(const name of cmd.fields||[]){
                    const field=fields.get(name);
                    if(!field||field.disabled||field.readOnly)continue;
                    if(field.type==='checkbox')field.checked=false;
                    else if(field.tagName==='SELECT')field.selectedIndex=0;
                    else field.value='';
                    field.dispatchEvent(new Event('input',{bubbles:true}));
                }
                return;
            }
            if(cmd.kind==='dialog'||cmd.kind==='preview'){
                try {await sheet(root,button,cmd,model,{allowed,back,open,send});}
                catch {fail('پنجره بارگذاری نشد. دوباره تلاش کنید.');}
                return;
            }
            if(cmd.kind==='download'){
                if(!Array.isArray(cmd.rows))return fail('داده‌ای برای خروجی وجود ندارد.');
                const a=document.createElement('a');
                a.download='records.json';
                a.href=URL.createObjectURL(new Blob([JSON.stringify(cmd.rows,null,2)],{type:'application/json'}));
                a.click();
                setTimeout(()=>URL.revokeObjectURL(a.href),30000);
                return;
            }
            if(cmd.kind==='select'){
                const group=scalar(cmd.group);
                if(!group)return;
                const selected=button.getAttribute('aria-pressed')!=='true';
                for(const other of form.querySelectorAll('button[data-intent]')){
                    const entry=actions.get(other);
                    if(entry?.group!==group||entry.kind!=='select'||other.disabled||other.hidden)continue;
                    if(cmd.all||other===button||entry.all){
                        const on=entry.all&&!cmd.all?false:selected;
                        other.setAttribute('aria-pressed',String(on));
                        other.classList.toggle('marked',on);
                    }
                }
                return;
            }
            if(cmd.kind==='open')return open(cmd.route,{id:cmd.id});
            if(cmd.kind==='copy')return copyDesign(scalar(cmd.value));
            if(cmd.kind==='preset'){
                for(const [key,val] of Object.entries(cmd.values||{})){
                    const field=fields.get(key);
                    if(!field||field.disabled||field.readOnly||['file','password'].includes(field.type))continue;
                    if(field.type==='checkbox')field.checked=val===true;
                    else field.value=scalar(val);
                    field.dispatchEvent(new Event('input',{bubbles:true}));
                }
                return select(cmd.action,button);
            }
            if(cmd.kind==='method'){
                if(!['manual','instant','crypto','gateway','stars'].includes(cmd.id)||
                    (actor==='dealer'&&cmd.id!=='manual'))return fail('روش پرداخت در دسترس نیست.');
                method=cmd.id;
                return select(cmd.action,button);
            }
            if(!['query','review'].includes(cmd.kind))return fail('این عملیات در دسترس نیست.');
            const planAction=model.route==='owner/editor' && cmd.action!=='savePlan';
            const values=planAction||cmd.action==='hold3'?{}:read();
            if(cmd.requiresSelection&&!values.selection?.[cmd.requiresSelection]?.length)
                return fail('ابتدا دست‌کم یک مورد را انتخاب کنید.');
            if(cmd.kind==='review'){
                if(!planAction&&!form.reportValidity())return;
                if(model.policy && cmd.action==='preview3' && Object.entries(values).every(([k,v])=>v===model.inputs[k]?.value))
                    return fail('هنوز تغییری نداده‌اید.');
                if(cmd.action==='wcCreate'&&!method)return fail('روش پرداخت را انتخاب کنید.');
            }
            if(cmd.kind==='query')for(const [key,field] of fields)if(field.dataset.private)delete values[key];
            const payload={phase:cmd.kind==='query'?'read':'review',intent:cmd.action,slot:cmd.key,id:cmd.id,values};
            if(payload.phase==='review'){
                payload.reference=crypto.randomUUID();
                for(const [key,field] of fields) {
                    if(field.disabled||field.type!=='file'||!field.files[0])continue;
                    form.inert=true;
                    try { values[key]=await prepareReceipt(field.files[0]); }
                    catch { return fail('تصویر رسید معتبر نیست.'); }
                    finally { form.inert=false; }
                }
            }
            if(model.dialog)Object.assign(payload,{dialog:model.dialog,source});
            return send(payload,root);
        };
        form.querySelector('h1')?.focus({preventScroll:true});
    }
    return {render,build,layout};
})();
