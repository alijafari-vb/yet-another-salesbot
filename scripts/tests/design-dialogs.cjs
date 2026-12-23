// Compare the executable projection with synthetic data extracted only in this test.
const { chromium }=require('playwright/test');
const {join}=require('node:path');
const assert=require('node:assert/strict');
const {generateDialogs}=require('../design-dialogs.cjs');
const base=join(__dirname,'../../app/assets/v1.3.5');
async function run(){
    const {fixtures}=await generateDialogs();
    const parents={};
    for(const [role,key] of Object.entries({web:'service',dealer:'service',admin:'subOps',owner:'customer'})){
        const route=role+'/'+key, actions={};
        const collect=node=>{
            if(!Array.isArray(node))return;
            if(node[0]==='button')actions[node[1].key]={action:node[1].action};
            node.slice(2).forEach(collect);
        };
        collect(require(join(base,'design-'+role+'.json'))[route]);
        parents[route]={actions};
    }
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM_BIN});
    try{
        const page=await browser.newPage({viewport:{width:390,height:844}});
        const errors=[];
        page.on('pageerror',e=>errors.push(e.message));
        const actors=['admin','owner','dealer','web','dialogs'];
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
        const report=await page.evaluate(async({fixtures,parents})=>{
            const root=document.querySelector('#workspace3');
            const sleep=()=>new Promise(resolve=>setTimeout(resolve,0));
            const roles={web:'service',dealer:'service',admin:'subOps',owner:'customer'};
            const waitFor=async fn=>{
                for(let i=0;i<200;i++){
                    if(fn())return;
                    await sleep();
                }
                throw Error('Timed out: '+fn.toString());
            };
            const calls=[];
            async function start(key,config={}){
                const role=key.split('/')[0],route=role+'/'+roles[role];
                const parent=structuredClone(parents[route]);
                const slot=Object.keys(parent.actions).find(n=>parent.actions[n].action!=='back');
                const intent=parent.actions[slot].action;
                parent.actions[slot]={kind:'dialog',dialog:key,id:'row-id',model:structuredClone(fixtures[key]),...config};
                const request=async payload=>{
                    calls.push(payload);
                    if(payload.phase==='review')return {route,summary:[{label:'تغییر',value:'<b>safe</b>'}],token:'token'};
                    if(payload.phase==='commit'){
                        if(calls.filter(x=>x.phase==='commit').length===1)throw Error('offline');
                        return {route,message:'ثبت در صف'};
                    }
                    return {route,layout:'v32',...parent};
                };
                await YASBWorkspace.mount(root,{route,allowed:[route],request,exit:()=>{}});
                const trigger=root.querySelector('button[data-slot="'+slot+'"]');
                if(!trigger||trigger.hidden)throw Error(key+' trigger '+intent);
                trigger.focus();
                trigger.click();
                await waitFor(()=>root.querySelector('dialog[open]'));
                return [trigger,root.querySelector('dialog[open]')];
            }
            let buttons=0,inputs=0;
            for(const key of Object.keys(fixtures)){
                const [trigger,dialog]=await start(key);
                if(!dialog.querySelector('h2')||dialog.dataset.screen!==key)throw Error('Unlabelled '+key);
                if(dialog.scrollWidth>dialog.clientWidth+1)throw Error('Overflow '+key);
                const controls=dialog.querySelectorAll('button[data-intent]');
                buttons+=controls.length;
                inputs+=dialog.querySelectorAll('input,textarea,select').length;
                if(controls.length!==Object.keys(fixtures[key].actions).length)throw Error('Missing button '+key);
                const close=dialog.querySelector('button[aria-label="بستن"]');
                if(!close||close.hidden)throw Error('No close '+key);
                close.click();
                await waitFor(()=>!dialog.isConnected);
                if(document.activeElement!==trigger)throw Error('Lost focus '+key);
            }
            const selection=structuredClone(fixtures['admin/admName']);
            const confirm=Object.keys(selection.actions).find(n=>selection.actions[n].action==='op3');
            selection.actions[confirm]={kind:'review'};
            selection.inputs.opWhy.required=true;
            const [,editor]=await start('admin/admName',{model:selection});
            const review=editor.querySelector('[data-intent=op3]');
            const reason=editor.querySelector('[name=opWhy]');
            reason.value='';
            review.click();
            if(calls.at(-1).phase!=='read')throw Error('Required reason skipped');
            reason.value='اصلاح نام';
            review.click();
            await waitFor(()=>editor.querySelector('[data-edit]'));
            if(calls.at(-1).dialog!=='admin/admName'||calls.at(-1).source.id!=='row-id'||editor.querySelector('b b'))throw Error('Review identity');
            editor.querySelector('[data-edit]').click();
            if(reason.value!=='اصلاح نام'||reason.form.hidden)throw Error('Lost edit');
            review.click();
            await waitFor(()=>editor.querySelector('[data-confirm]'));
            editor.querySelector('[data-confirm]').click();
            await waitFor(()=>editor.querySelector('[data-retry]'));
            if(!editor.querySelector('[data-edit]').disabled)throw Error('Ambiguous commit editable');
            editor.querySelector('[data-retry]').click();
            await waitFor(()=>root.textContent.includes('ثبت در صف'));
            if(JSON.stringify(calls.at(-1))!==JSON.stringify(calls.at(-2)))throw Error('Changed retry');
            const outer=structuredClone(fixtures['web/other3']);
            const key=Object.keys(outer.actions).find(n=>outer.actions[n].action==='rotate3');
            outer.actions[key]={kind:'dialog',model:fixtures['web/rotate3']};
            const [,dialog]=await start('web/other3',{model:outer});
            dialog.querySelector('[data-intent=rotate3]').click();
            await waitFor(()=>dialog.querySelector('dialog[open]'));
            return {dialogs:Object.keys(fixtures).length,buttons,inputs};
        },{fixtures,parents});
        await page.keyboard.press('Escape');
        await page.waitForFunction(()=>document.querySelectorAll('dialog[open]').length===1);
        await page.keyboard.press('Escape');
        await page.waitForFunction(()=>!document.querySelector('dialog[open]'));
        assert.deepEqual(errors,[]);
        console.log('Dialog lifecycle, nested escape, focus, required fields and commit retry passed',report);
    }finally{await browser.close();}
}
run().catch(e=>{console.error(e);process.exitCode=1;});
