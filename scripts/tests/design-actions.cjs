// Compare the executable projection with synthetic data extracted only in this test.
const { chromium }=require('playwright/test');
const {join}=require('node:path');
const assert=require('node:assert/strict');

const base=join(__dirname,'../../app/assets/v1.3.5');
async function run(){
    const registry=[];
    for(const role of ['admin','owner','web','dealer']){
        for(const route of Object.keys(require(join(base,'design-'+role+'.json'))))registry.push([route,null]);
        for(const route of Object.keys(require(join(base,'design-states.json'))[role]))registry.push([route,null]);
        for(const dialog of Object.keys(require(join(base,'design-dialogs.json'))[role]))registry.push([role+'/detail',dialog]);
    }
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM_BIN});
    try{
        const page=await browser.newPage({viewport:{width:390,height:844}});
        const errors=[];
        page.on('pageerror',e=>errors.push(e.message));
        const actors=['admin','owner','dealer','web','dialogs','states'];
        const html='<!doctype html><html dir="rtl" lang="fa"><meta charset="utf-8">'+
            actors.map(a=>'<link rel="alternate" data-layout="'+a+'" href="design-'+a+'.json">').join('')+
            ['design','design-workspace'].map(n=>'<link rel="stylesheet" href="'+n+'.css">').join('')+
            ['views','workspace','screens'].map(n=>'<script defer src="design-'+n+'.js"></script>').join('')+
            '<body><div class="shell"><main><div id="workspace3" class="workspace stack"></div></main></div></body></html>';
        await page.route('**/*',r=>{
            const url=new URL(r.request().url()),file=url.pathname.slice(1);
            if(url.origin!=='http://localhost')return r.abort();
            if(file==='')return r.fulfill({contentType:'text/html',body:html});
            if(!/^design[-\w]*\.(css|js|json)$/.test(file))return r.abort();
            return r.fulfill({path:join(base,file)});
        });
        await page.goto('http://localhost/');
        const count=await page.evaluate(async registry=>{
            const root=document.querySelector('#workspace3');
            let sent=0,local=0,hidden=0,inputs=0;
            const walk=(x,model)=>{
                if(!Array.isArray(x))return;
                const [,p,...children]=x;
                if(p.field)model.inputs[p.field]={value:'',options:[{id:'one',label:'گزینه'}]};
                if(p.action)model.actions[p.key]={kind:'query',id:p.key};
                children.forEach(c=>walk(c,model));
            };
            for(const [route,dialog] of registry){
                const tree=await YASBScreens.layout(dialog||route,!!dialog);
                const model={route:route.split('#')[0],variant:route.split('#')[1],dialog,actions:{},inputs:{}};
                walk(tree,model);
                let last,returned=false;
                await YASBScreens.render(root,model,{allowed:[route],back:()=>returned=true,send:p=>{last=p}});
                for(const field of root.querySelectorAll('input,select,textarea')){
                    if(field.type==='checkbox')field.checked=true;
                    else if(field.type==='select-one')field.value='one';
                    else if(field.type!=='file')field.value='12';
                    field.dispatchEvent(new Event('input',{bubbles:true}));
                    inputs++;
                }
                for(const button of root.querySelectorAll('button[data-slot]')){
                    const key=button.dataset.slot;
                    last=null;
                    returned=false;
                    if(button.hidden){
                        if(!button.disabled)throw Error('Hidden action is enabled');
                        hidden++;continue;
                    }
                    button.click();
                    if(returned||button.dataset.intent==='eye'){local++;continue;}
                    if(last?.slot!==key||last.id!==key||last.intent!==button.dataset.intent||last.phase!=='read')throw Error('Wrong binding '+(dialog||route)+' '+key);
                    for(const field of root.querySelectorAll('[data-private]'))if(Object.hasOwn(last.values,field.name))throw Error('query contains a password');
                    sent++;
                }
            }
            return {sent,local,hidden,inputs};
        },registry);
        console.log('Read-only dispatch probes, local and suppressed buttons',count);
        assert.equal(count.sent+count.local+count.hidden,2231);
        assert.equal(count.inputs,396);
        const interactions=await page.evaluate(async()=>{
            const root=document.querySelector('#workspace3');
            const fixture={route:'admin/admName',dialog:'admin/admName',inputs:{opVal:{integer:true,value:5,min:1,max:6},opWhy:{value:'یادداشت'}},actions:{}};
            let key;
            const scan=n=>{
                if(!Array.isArray(n))return;
                if(n[1].action==='op3')key=n[1].key;
                n.slice(2).forEach(scan);
            };
            scan(await YASBScreens.layout(fixture.dialog,true));
            async function make(command){
                fixture.actions[key]=command;
                await YASBScreens.render(root,fixture,{allowed:[fixture.route],open:()=>{throw Error('wrong role')},back:()=>{},send:()=>{}});
                return root.querySelector('[data-slot="'+key+'"]');
            }
            const inc=await make({kind:'step',field:'opVal',delta:1});
            inc.click();inc.click();
            if(root.querySelector('[name=opVal]').value!=='6')throw Error('step limit');
            (await make({kind:'clear',fields:['opWhy']})).click();
            if(root.querySelector('[name=opWhy]').value)throw Error('clear');
            const pick=await make({kind:'select',id:'r',group:'batch'});
            pick.click();
            if(pick.getAttribute('aria-pressed')!=='true')throw Error('selection');
            pick.click();
            if(pick.getAttribute('aria-pressed')!=='false')throw Error('deselect');
            const cross=await make({kind:'open',route:'owner/people'});
            if(!cross.hidden||!cross.disabled)throw Error('role isolation');
            return true;
        });
        assert.ok(interactions);
        assert.deepEqual(errors,[]);
    }finally{await browser.close();}
}
run().catch(e=>{console.error(e);process.exitCode=1;});
