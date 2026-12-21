const {chromium}=require('playwright/test');
const {join}=require('node:path');
const fs=require('node:fs');
const root=join(__dirname,'..');
async function extract(cases=null,extras=null){
 const browser=await chromium.launch({executablePath:process.env.CHROMIUM_BIN});
 try{
 const doc=await browser.newPage({viewport:{width:1280,height:840}});
 const design=join(root,'docs/recovery/UI-UX/YASB-Design-v3.html');
 const routes=[...new Set(fs.readFileSync(join(root,'docs/recovery/UI-UX/audit.tsv'),'utf8').trim().split('\n').slice(1).flatMap(l=>l.split('\t')[5].split(',')).filter(r=>r.includes('/')&&!r.split('/')[0].endsWith('Bot')))];
 await doc.route('**/*',r=>r.request().url()==='http://localhost/design.html'?r.fulfill({path:design}):r.abort());
 await doc.goto('http://localhost/design.html#web/home');
 doc.on('console',msg=>{if(msg.type()==='warning')console.error(msg.text())});
 const data=await doc.evaluate(({routes,cases,extras})=>{
    const iconsByMarkup=new Map(Object.keys(icons).map(k=>{const el=document.createElement('div');el.innerHTML=icons[k];return [el.innerHTML,k]}));
    function encode(n){
        if(n.nodeType===3)return n.textContent;
        if(n.nodeType!==1)return null;
        if(n.localName==='svg')return ['icon',iconsByMarkup.get(n.outerHTML)||'unknown'];
        return [n.localName,Object.fromEntries([...n.attributes].map(a=>[a.name,a.value])),...Array.from(n.childNodes,encode).filter(Boolean)];
    }
    if(extras){
        const result={};
        const save=(path,variant='')=>{
            const main=document.querySelector('main');
            if(!main?.textContent.trim())throw Error('Missing '+path);
            result[path+(variant?'#'+variant:'')]=encode(main);
        };
        for(const path of extras){
            newRole(...path.split('/'));
            save(path);
        }
        for(const roleName of ['web','dealer']){
            newRole(roleName,'services');
            action('select3');
            save(roleName+'/services','selection');
            action('select3');
        }
        for(const roleName of ['admin','owner']){
            for(const view of ['caseSubs','caseMoney','subOps']){
                newRole(roleName,view);
                save(roleName+'/'+view,'record');
            }
        }
        oi=orders.findIndex(o=>o.state==='ناقص');
        newRole('admin','orderView');
        save('admin/orderView','reconcile');
        newRole('admin','mainReceipt');
        save('admin/mainReceipt','resolved');
        newRole('web','home');
        const base=stores[0];
        base.active=receipt3(base,makeQuote('purchase'),'fresh');
        newRole('web','pending');
        save('web/pending','unpaid');
        const fund=receipt3(base,makeQuote('agency',250000,{store:0,contract:wc.id,name:''}),'wait');
        Object.assign(fund,{method:'card',origin:'web'});
        wc.active=fund;
        for(const path of ['web/history','admin/wholesaleDesk','owner/creditHub','web/agency','web/fundStatus','owner/fundStatus']){
            newRole(...path.split('/'));
            save(path,'fund');
        }
        return result;
    }
    if(cases){
        const result={};
        for(const [route,actions] of Object.entries(cases)){
            for(const cmd of actions.split(' ')){
                const [actor,view]=route.split('/');
                const key=cmd.split(':')[0];
                const dialog=document.querySelector('#dialog');
                dialog.close();
                newRole(actor,view);
                if(key==='biUndo')biLocal().expenses[0]={id:'test',n:100,note:'سند ۱'};
                if(key==='biSale')memo3().sales[0]={id:'test',q:makeQuote(),cost:100,channel:'کارت‌به‌کارت'};
                if(key==='wcRestore')wc.log[0]={canFund:true,paused:false,perPayment:100};
                if(key==='pickPay')mBills.push(...[1,2].map(n=>({...mBills[0],who:activePerson,id:'test-'+n,sum:100})));
                if(key==='sendPreview'){
                    $('#destUser').value=accounts[1].handle;
                    $('#transferMoney').value='100';
                }
                if(key==='cfgLog')prefHistory[0]={key:'brandDesk',data:{0:'مثال ۱'}};
                if(key==='stockOpen' && !memo3().internal.length)memo3().internal.push(me().subs[0]);
                if(key==='reserve3')picked().reserved=true;
                if(key==='labelMulti'||key==='exportMulti')fl().selected=new Set([me().subs[0].id]);
                if(key==='preview3'){
                    const input=document.querySelector('#limit3');
                    if(input)input.value='10561';else{const opt=document.querySelector('select[id^=set3_]');if(opt)opt.selectedIndex=(opt.selectedIndex+1)%opt.options.length;}
                }
                for(const id of ['biRef','biNote','biN','amtDoc','whyDoc','refDoc']){
                    const input=document.getElementById(id);
                    if(input)input.value='10561';
                }
                action(cmd,[...document.querySelectorAll('main [data-go]')].find(el=>el.dataset.go===cmd));
                if(!dialog.open)throw Error('Missing reference dialog '+route+' '+key);
                result[actor+'/'+key]=encode(dialog);
                dialog.close();
            }
        }
        return result;
    }
    return Object.fromEntries(routes.map(r=>{
        newRole(...r.split('/'));
        return [r,encode(document.querySelector('main'))];
    }));
 },{routes,cases,extras});
 return data;
 } finally {await browser.close()}
}

// Keep markup in source control and all record values, URLs, options and selected
// states outside the public bundles. Positional keys are versioned with the layout.
function compile(data) {
    const pages = {}, fixtures = {};
    for (const [route,tree] of Object.entries(data)) {
        const actor=route.split('/')[0];
        let serial=0, textIndex=0;
        const values={}, inputs={}, actions={}, states={};
        const variable=/[0-9۰-۹@]|سپهر|فراز|آزمایش|نمونه|آروین|مریم|سارا|علی مرادی|علی میرزایی|محمد کرمی|اصلانی|هروی|امینی|بهرام|نوری|نرگس|کاوه|خانی|قاسمی|یزدی|مهدوی|موسوی|تست رایگان فعال|خاله|خانه مریم|Chrome|\.com|\.ir|\.net|تأیید شد|پرداخت شد|موفق|ثبت شد|تمام شد|تکمیل شد|آماده است|تحویل شد|فعالسازی شد|اتصالی انجام نشد/;
        function visit(node,parent={}){
            if(typeof node==='string'){
                const fixed=['label','th','button','summary','h1','h2'].includes(parent.tag)||
                    parent.muted;
                if(!node.trim() || (fixed && !variable.test(node)))return node;
                const key='t'+(++textIndex);
                values[key]=node;
                return {text:key};
            }
            const [tag,a,...children]=node;
            if(tag==='icon')return node;
            const key='n'+(++serial);
            const props={key};
            const cls=(a.class||'').trim().split(/\s+/);
            const dynamic=cls.filter(v=>['sel','on','active','marked'].includes(v));
            if(dynamic.length)states[key]={active:dynamic};
            const keep=cls.filter(v=>v&&!dynamic.includes(v));
            if(keep.length)props.class=keep.join(' ');
            for(const attr of ['dir','type','inputmode','rows','maxlength','accept','autocomplete','role','aria-live','tabindex','min']){
                if(a[attr]!==undefined)props[attr]=a[attr];
            }
            if(a['aria-label']&&!variable.test(a['aria-label']))props.label=a['aria-label'];
            if(a.placeholder&&!variable.test(a.placeholder))props.placeholder=a.placeholder;
            if(a.hidden!==undefined)props.hidden=true;
            if(a.for)props.for=a.for;
            if(a.readonly!==undefined)props.readonly=true;
            if(a.style?.startsWith('width:')){
                props.bar=true;
                states[key]={...states[key],percent:parseFloat(a.style.slice(6))};
            }
            if(tag==='button'){
                if(a['data-go']?.includes(':'))props.parameter=true;
                props.action=(a['data-go']||'submit').split(':')[0];
                actions[key]={action:props.action};
                props.type='button';
            }
            if(['input','select','textarea'].includes(tag)){
                props.field=a.id||a['data-setting']||key;
                if(Object.hasOwn(inputs,props.field))props.field+='_'+key;
                inputs[props.field]={value:tag==='textarea'?children.join(''):a.type==='checkbox'?a.checked!==undefined:a.value||''};
                if(tag==='select'){
                    inputs[props.field].options=children.filter(x=>x[0]==='option').map(([,attr,...v],i)=>{
                        const id=attr.value??String(i);
                        if(attr.selected!==undefined)inputs[props.field].value=id;
                        return {id,label:v.join('')};
                    });
                }
                return [tag,props];
            }
            return [tag,props,...children.map(child=>visit(child,{tag,muted:cls.includes('muted')}))];
        }
        const body=visit(tree);
        (pages[actor]??={})[route]=body;
        fixtures[route]={values,inputs,actions,states};
    }
    return {pages,fixtures};
}
async function generate(){
    const data=await extract();
    const {pages,fixtures}=compile(data);
    for(const [role,views] of Object.entries(pages)){
        const path=join(root,'app/assets/v1.3.5/design-'+role+'.json');
        const json=JSON.stringify(views)+'\n';
        if(process.argv.includes('--write'))fs.writeFileSync(path,json);
        else if(fs.readFileSync(path,'utf8')!==json)throw Error('Stale layout '+role);
    }
    const example=process.argv.find(arg=>arg.startsWith('--example='));
    if(example){
        const route=example.slice('--example='.length);
        if(!Object.hasOwn(fixtures,route))throw Error('Unknown reference route');
        // Terminal inspection only. Never serve this object from an API.
        console.log(JSON.stringify({fixtureOnly:true,layout:'v32',route,...fixtures[route]},null,2));
    }else console.log(Object.keys(data).length,'reference layouts');
    return {data,fixtures};
}
module.exports={generate,compile,extract};
if(require.main===module)generate().catch(error=>{console.error(error);process.exitCode=1;});
