// Compare the executable projection with synthetic data extracted only in this test.
const { chromium }=require('playwright/test');
const {join}=require('node:path');
const assert=require('node:assert/strict');
const {generateDialogs}=require('../design-dialogs.cjs');
const base=join(__dirname,'../../app/assets/v1.3.5');
async function run(){
    const {fixtures}=await generateDialogs();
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
        const flow=require('./fixtures/design-edges.json');
        const result=await page.evaluate(async({flow,fixtures})=>{
            const root=document.querySelector('#workspace3');
            const sleep=()=>new Promise(resolve=>setTimeout(resolve,1));
            const stat={opened:0,skippedLab:0,cross:0,links:0,unmapped:[],unchanged:0};
            const pages=[...YASBWorkspace.registry.keys(),...YASBWorkspace.secondary];
            for(const [key,target] of Object.entries(flow)){
                const state={target};
                const [source,intent]=key.split('|'),actor=source.split('/')[0];
                const route=source==='web/power'?'web/services':source;
                const variant=({
                    'web/power':'selection','web/history':'fund','web/fundStatus':'fund','owner/fundStatus':'fund',
                    'admin/orderView':'reconcile','web/pending':'unpaid','admin/mainReceipt':'resolved','admin/wholesaleDesk':'fund'
                })[source];
                if(state.target===route && !variant){stat.unchanged++;continue;}
                if(['web/tokens|menu','web/map|wmOpen'].includes(key)){stat.skippedLab++;continue;}
                const cross=state.target!=='modal'&&!state.target.startsWith(actor+'/');
                if(state.target!=='modal'&&!pages.includes(state.target)){stat.unmapped.push(key);continue;}
                let tree=await YASBScreens.layout(route);
                let useVariant;
                if(variant){
                    const derived=await YASBScreens.layout(route+'#'+variant);
                    if(JSON.stringify(derived).includes('"action":"'+intent+'"')){tree=derived;useVariant=variant;}
                }
                let slot;
                function scan(x){
                    if(!Array.isArray(x))return;
                    if(x[0]==='button'&&x[1].action===intent)slot=x[1].key;
                    x.slice(2).forEach(scan);
                }
                scan(tree);
                if(!slot){stat.unmapped.push(key);continue;}
                const dialog=actor+'/'+(key==='dealer/home|primarySub'?'addon3':intent);
                const cmd=cross?{kind:'preview',route:state.target,model:{}}:state.target==='modal'?{kind:'dialog',dialog,model:fixtures[dialog]}:{kind:'open',route:state.target};
                let opened;
                await YASBScreens.render(root,{route,variant:useVariant,actions:{[slot]:cmd}},{allowed:pages.filter(x=>x.startsWith(actor+'/')),open:target=>opened=target,back:()=>{},send:()=>{}});
                root.querySelector('[data-slot="'+slot+'"]').click();
                if(state.target==='modal'||cross){
                    for(let i=0;i<50&&!root.querySelector('dialog[open]');i++)await sleep();
                    const d=root.querySelector('dialog[open]');
                    if(cross){
                        if(d?.dataset.screen!==state.target||opened||d.querySelectorAll('button:enabled').length!==1||
                           d.querySelector('input:enabled,textarea:enabled,select:enabled')||!d.querySelector('button:disabled'))stat.unmapped.push(key);
                        else{
                            d.querySelector('button:enabled').click();
                            if(d.open)stat.unmapped.push(key);
                            else stat.cross++;
                        }
                        await YASBScreens.render(root,{route,actions:{[slot]:{...cmd,route:'admin/dash'}}},{allowed:[route]});
                        if(!root.querySelector('[data-slot="'+slot+'"]').hidden)stat.unmapped.push(key);
                    }else if(d?.dataset.screen!==dialog)stat.unmapped.push(key);
                    else{stat.opened++;d.close();}
                }else if(opened===state.target)stat.links++;
                else stat.unmapped.push(key);
            }
            return stat;
        },{flow,fixtures});
        console.log(result);
        assert.deepEqual(result.unmapped,[]);
        assert.equal(result.opened,110);
        assert.equal(result.links,557);
        assert.equal(result.cross,4);
        const {fixtures:states}=await require('../design-states.cjs').generateStates();
        assert.equal(Object.keys(states).length,36);
        for(const width of [320,1280]){
            await page.setViewportSize({width,height:840});
            const bad=await page.evaluate(async states=>{
                const root=document.querySelector('#workspace3'),overflow=[];
                document.body.classList.toggle('dark',innerWidth===320);
                for(const [key,model] of Object.entries(states)){
                    const [route,variant]=key.split('#'),actor=route.split('/')[0];
                    document.body.classList.toggle('sep',['owner','dealer'].includes(actor));
                    const allowed=[...YASBWorkspace.registry.keys(),...YASBWorkspace.secondary].filter(r=>r.startsWith(actor+'/'));
                    if(!allowed.includes(route))throw Error(key);
                    await YASBScreens.render(root,{...model,route,variant},{allowed});
                    if(document.documentElement.scrollWidth>innerWidth+1)overflow.push(key);
                }
                return overflow;
            },states);
            console.log('Overflow',width,bad);
            assert.deepEqual(bad,[]);
        }
        assert.deepEqual(errors,[]);
    }finally{await browser.close();}
}
run().catch(e=>{console.error(e);process.exitCode=1;});
