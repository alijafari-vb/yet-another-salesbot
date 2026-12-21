// The layout is a versioned same-origin asset. Only scalar data and capabilities
// come from the authenticated endpoint. There is no HTML interpreter for responses.
const YASBScreens = (() => {
    const cache = new Map();
    const actors = new Set(['admin','owner','dealer','web']);
    const tags = new Set('div span b bdi small p i strong br hr h1 h2 article section table tr td th thead tbody details summary button input label select textarea'.split(' '));
    const own = (o,k) => Object.hasOwn(o || {},k) ? o[k] : undefined;
    const scalar = value => ['string','number'].includes(typeof value) ? String(value) : '';
    async function layout(route) {
        const actor = route.split('/')[0];
        if (!actors.has(actor)) throw Error('Unknown surface');
        if (!cache.has(actor)) {
            const link = document.querySelector('link[data-layout="'+actor+'"]');
            if (!link || new URL(link.href).origin !== location.origin) throw Error('Missing layout asset');
            cache.set(actor,fetch(link.href,{credentials:'same-origin'}).then(response=>{
                if (!response.ok) throw Error('Layout unavailable');
                return response.json();
            }).catch(error=>{cache.delete(actor);throw error;}));
        }
        const tree=own(await cache.get(actor),route);
        if (!tree) throw Error('Unknown layout');
        return tree;
    }

    function build(tree,model,allowed) {
        const form=document.createElement('form');
        form.className='screen-body';
        const actions=new WeakMap();
        const actor=model.route.split('/')[0];
        const fields=new Map();
        const prefix='screen-'+model.route.replace('/','-')+'-';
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
            for (const c of ['sel','on','active','marked']) if (state.active?.includes(c)) el.classList.add(c);
            if (a.field) {
                const key=a.field+instance;
                const f=own(scope.inputs,a.field);
                el.name=key;
                el.id=prefix+key;
                fields.set(key,el);
                el.disabled=!f || f.disabled===true;
                el.required=f?.required===true;
                if (a.readonly || f?.readonly) el.readOnly=true;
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
                const route=actor+'/'+a.action;
                const local=a.action==='back'?{kind:'back'}:!a.parameter&&allowed.includes(route)?{kind:'open',route}:null;
                const command=binding===undefined?local:binding;
                if (a.action==='samplePhoto'||!command || command.enabled===false || (command.kind==='open' && !allowed.includes(command.route))) {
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
            return el;
        }
        for(const spec of tree.slice(2))form.append(node(spec,model));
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

    async function render(root,model,{allowed,back,open,send}) {
        if(model.fixtureOnly) throw Error('Fixture model rejected');
        const tree=await layout(model.route);
        if (!root.isConnected) return;
        const {form,actions,fields}=build(tree,model,allowed);
        const actor=model.route.split('/')[0];
        const nav=document.createElement('nav');
        nav.className='workspace-nav';
        nav.setAttribute('aria-label','مسیرهای مجاز');
        const entries=actor==='admin'?admNav:actor==='owner'?ownerNav:[];
        for(const [key,label,icon] of entries) {
            const route=actor+'/'+key;
            if (!allowed.includes(route)) continue;
            const button=document.createElement('button');
            button.type='button';
            button.className='btn slim'+(model.route===route?'':' alt');
            if (model.route===route) button.setAttribute('aria-current','page');
            button.innerHTML=ic(icon);
            button.append(label);
            button.onclick=()=>{if(!root.hasAttribute('aria-busy')&&model.route!==route)open(route,{})};
            nav.append(button);
        }
        if(!form.querySelector('[data-intent="back"]:not([hidden])')) {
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
        root.replaceChildren(nav,notices,form);
        nav.hidden=!nav.childElementCount;
        const fail=msg=>{notices.hidden=false;notices.textContent=msg;};
        let method=null;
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
        form.onsubmit=event=>{
            event.preventDefault();
            const button=form.querySelector('button[data-intent="save"]');
            if(button&&!form.hidden)button.click();
        };
        form.onclick=async event=>{
            const button=event.target.closest('button');
            const cmd=button&&actions.get(button);
            if(!cmd||form.hidden)return;
            event.stopPropagation();
            event.preventDefault();
            if(root.hasAttribute('aria-busy'))return;
            if(cmd.kind==='back')return back();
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
            const values=read();
            if(cmd.kind==='review'){
                if(!form.reportValidity())return;
                if(cmd.action==='wcCreate'&&!method)return fail('روش پرداخت را انتخاب کنید.');
            }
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
            return send(payload);
        };
        form.querySelector('h1')?.focus({preventScroll:true});
    }
    return {render,build,layout};
})();
