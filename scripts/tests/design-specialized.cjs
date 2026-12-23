// Compare the executable projection with synthetic data extracted only in this test.
const { chromium }=require('playwright/test');
const {join}=require('node:path');
const assert=require('node:assert/strict');
const {generate}=require('../design-layouts.cjs');
const base=join(__dirname,'../../app/assets/v1.3.5');
async function run(){
    const {fixtures,data}=await generate();
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM_BIN});
    try{
        const page=await browser.newPage({viewport:{width:390,height:844}});
        const errors=[];
        page.on('pageerror',e=>errors.push(e.message));
        const actors=['admin','owner','dealer','web'];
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
        const result=await page.evaluate(async({data,fixtures})=>{
            const root=document.querySelector('#workspace3');
            const allowed=Object.keys(data);
            let controls=0,fields=0;
            const walk=(n,tag='')=>{
                if(typeof n==='string')return tag==='textarea'?'':n;
                if(n[0]==='icon')return '';
                return n.slice(2).map(child=>walk(child,n[0])).join('');
            };
            for(const route of allowed){
                const model={route,layout:'v32',...fixtures[route]};
                const actor=route.split('/')[0];
                const {form}=YASBScreens.build(await YASBScreens.layout(route),model,allowed.filter(x=>x.startsWith(actor+'/')));
                form.querySelectorAll('svg').forEach(el=>el.remove());
                if(form.textContent!==walk(data[route]))throw Error('Text mismatch '+route);
                const buttons=form.querySelectorAll('button');
                if(new Set([...form.querySelectorAll('input,textarea,select')].map(e=>e.name)).size!==form.querySelectorAll('input,textarea,select').length)throw Error('duplicate fields '+route);
                if(buttons.length!==Object.keys(model.actions).length)throw Error('Action mismatch '+route);
                controls+=buttons.length;
                for(const field of form.querySelectorAll('input,textarea,select')){
                    if(!field.name||field.disabled)throw Error('Field mismatch '+route);
                    fields++;
                }
            }
            return [allowed.length,controls,fields];
        },{data,fixtures});
        assert.equal(result[0],241);
        console.log('Projected routes, buttons, fields',result);
        for(const [width,dark] of [[320,true],[1280,false]]){
            await page.setViewportSize({width,height:840});
            const bad=await page.evaluate(async({fixtures,dark})=>{
                const root=document.querySelector('#workspace3'),overflow=[];
                document.body.classList.toggle('dark',dark);
                for(const route of Object.keys(fixtures)){
                    const actor=route.split('/')[0];
                    document.body.classList.toggle('sep',['owner','dealer'].includes(actor));
                    const allowed=Object.keys(fixtures).filter(r=>r.startsWith(actor+'/'));
                    await YASBScreens.render(root,{...fixtures[route],route},{allowed});
                    if(document.documentElement.scrollWidth>innerWidth+1)overflow.push([route,document.documentElement.scrollWidth]);
                }
                return overflow;
            },{fixtures,dark});
            console.log('Overflow',width,JSON.stringify(bad));
            assert.deepEqual(bad,[]);
        }
        const tested=await page.evaluate(async fixtures=>{
            const root=document.querySelector('#workspace3');
            const calls=[];
            const allowed=Object.keys(fixtures);
            const mount=async route=>{
                const model=structuredClone(fixtures[route]);
                if(route==='owner/agencyFund'){
                    for(const cmd of Object.values(model.actions)){
                        if(cmd.action==='wcAmount')Object.assign(cmd,{kind:'preset',values:{wAmount:'۵۰۰٬۰۰۰'}});
                        if(cmd.action==='wcMethod')Object.assign(cmd,{kind:'method',id:'manual'});
                        if(cmd.action==='wcCreate')cmd.kind='review';
                    }
                    model.inputs.wAmount.integer=true;
                }
                for(const cmd of Object.values(model.actions))if(['mtSave','cleanSave3','savePlan','biCheck'].includes(cmd.action))cmd.kind='review';
                await YASBWorkspace.mount(root,{route,allowed,exit:()=>{},request:async body=>{
                    calls.push(body);
                    if(body.phase==='review')return {route,summary:[{label:'مقصد',value:'<b>بررسی</b>'}],token:'test'};
                    if(body.phase==='commit')return {route,message:'در حال پردازش'};
                    return {route,layout:'v32',...model};
                }});
            };
            const click=key=>root.querySelector('[data-intent="'+key+'"]').click();
            const tick=()=>new Promise(resolve=>setTimeout(resolve,1));
            const cases=['owner/agencyFund','admin/meterRules','admin/cleanup','owner/editor','admin/expense'];
            for(const [i,route] of cases.entries()){
                await mount(route);
                if(route==='owner/agencyFund'){
                    click('wcAmount');click('wcCreate');
                    if(calls.at(-1).phase!=='read')throw Error('missing method allowed');
                    click('wcMethod');
                }
                click(['wcCreate','mtSave','cleanSave3','savePlan','biCheck'][i]);
                await tick();
                const review=calls.at(-1);
                if(review.phase!=='review'||root.querySelector('.card b b'))throw Error('review '+route);
                if(i===0&&(review.values.wAmount!==500000||review.values.method!=='manual'))throw Error('funding');
                if(i===1&&Object.keys(review.values).length<20)throw Error('missing PAYG fields');
                root.querySelector('[data-confirm]').click();
                await tick();
                if(calls.at(-1).reference!==review.reference||calls.at(-1).phase!=='commit')throw Error('commit');
            }
            return cases;
        },fixtures);
        console.log('Review and confirmation',tested);
        assert.deepEqual(errors,[]);
    }finally{await browser.close();}
}
run().catch(e=>{console.error(e);process.exitCode=1;});
