// Standalone product scripts, no real sessions, money or external network.
const assert = require('node:assert/strict');
const { chromium } = require('playwright/test');
const { join } = require('node:path');
const { readFileSync } = require('node:fs');
const base = join(__dirname, '../../app/assets/v1.3.5');
const routes = new Set(readFileSync(join(__dirname,'../../docs/recovery/UI-UX/audit.tsv'),'utf8')
    .trim().split('\n').slice(1).flatMap(line=>line.split('\t')[5].split(',')).filter(r=>r.includes('/')));
async function main() {
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM_BIN});
    try {
        for (const [width,primary,web] of [[320,true,true],[390,false,false],[760,true,false],[1440,false,true]]) {
            const context = await browser.newContext({viewport:{width,height:820},serviceWorkers:'block',
                colorScheme:web?'light':'dark'});
            const doc = await context.newPage();
            doc.setDefaultTimeout(4500);
            const errors=[], calls=[];
            doc.on('pageerror',e=>errors.push(e.message));
            const actor = primary?'web':'dealer';
            const host = 'http://localhost';
            const html = '<!doctype html><html dir="rtl" lang="fa"><head><meta charset="utf-8">'+
                ['design','design-workspace'].map(name=>'<link rel="stylesheet" href="'+name+'.css">').join('')+
                ['views','store','auth','workspace'].map(name=>'<script defer src="design-'+name+'.js"></script>').join('')+
                '</head><body data-brand="آزمایش" data-support data-primary="'+Number(primary)+'" data-channel="test" data-client="'+
                (web?'web':'telegram')+'"><div id="app"></div><dialog id="dialog"></dialog><div id="toast" hidden></div></body></html>';
            await doc.addInitScript(()=>{ window.Telegram={WebApp:{initData:'test',ready(){},expand(){}}}; });
            await doc.route('**/*',async r=>{
                const url=new URL(r.request().url()), q=url.searchParams;
                if(url.origin!==host) return r.abort();
                const file=url.pathname.split('/').pop();
                if (file==='seller.php') return r.fulfill({contentType:'text/html',body:html});
                if (/^[\w-]+\.(js|css)$/.test(file)) return r.fulfill({path:join(base,file)});
                let obj={};
                if (q.get('view')==='brand') obj={name:'آزمایش',walletToman:54321,workspace:[actor+'/charge']};
                if (q.has('export')) obj={invoices:[]};
                if (q.get('view')==='offers') obj=[];
                if (q.get('view')==='subscriptions') obj={items:[{service_id:'subscription-42',status:'unknown'}]};
                if (q.has('tickets')) obj=q.has('ticketId')?{subject:'پاسخ',messages:[],closed:true}:
                    {items:[{id:'one',subject:'<img src=x>',closed:false}]};
                if (q.has('workspace')) {
                    const body=r.request().postDataJSON();calls.push(body);
                    obj={route:body.route,methods:['manual','instant','crypto'],presets:[100000]};
                    if(body.phase==='read') obj.submit=true;
                    if(body.phase==='review') Object.assign(obj,{token:'once',summary:[{label:'مبلغ',value:'۱۰۰٬۰۰۰'}]});
                    if(body.phase==='commit') {
                        if(calls.filter(x=>x.phase==='commit').length===1) return r.fulfill({status:503,body:''});
                        obj.message='در حال بررسی';
                    }
                }
                return r.fulfill({json:{obj},headers:{'X-Store-Username':'test','X-Store-View':'test'}});
            });
            await doc.goto(host+'/app/seller.php');
            await doc.waitForFunction(()=>ready && page==='home');
            const invoke = key=>doc.evaluate(key=>act({dataset:{go:key}}),key);
            const fits = async()=>assert.ok(await doc.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),width+' overflow');
            await invoke('wallet');
            assert.ok((await doc.locator('main').innerText()).includes('۵۴٬۳۲۱'));
            await fits();
            await doc.locator('[data-go=charge]').first().click();
            await doc.locator('[data-amount]').click();
            assert.equal(await doc.locator('[name=method]').count(),primary?3:1);
            await doc.locator('[name=method]').first().check();
            await fits();
            await doc.locator('#workspace3 form button:not([type])').click();
            await doc.locator('[data-confirm]').click();
            await doc.locator('[data-retry]').click();
            await doc.getByText('در حال بررسی',{exact:true}).waitFor();
            assert.equal(calls[1].values.amount,100000);
            assert.deepEqual(calls[2],calls[3]);
            await invoke('support');
            await doc.locator('[data-thread]').click();
            await doc.locator('#tickets3 h2').getByText('پاسخ').waitFor();
            await fits();
            await doc.locator('#tickets3 [data-section]').click();
            await doc.locator('[data-new-ticket]').click();
            await doc.locator('[name=subject]').fill('درخواست');
            await doc.locator('[name=body]').fill('پیام');
            await fits();
            await doc.locator('button[type=submit]').click();
            await doc.locator('#tickets3 h2').getByText('پاسخ').waitFor();
            await invoke('services');
            await invoke('select3');
            await invoke('markAll');
            const download = doc.waitForEvent('download');
            await invoke('exportMulti');
            assert.equal(JSON.parse(readFileSync(await (await download).path()))[0].remainingGB,null);
            await invoke('unmapped');
            assert.equal(await doc.locator('iframe').count(),0);
            assert.deepEqual(errors,[]);
            if(width===320) {
                const keys = await doc.evaluate(async()=>{
                    const allowed=[...YASBWorkspace.registry.keys()];
                    const root=document.createElement('main');
                    document.body.replaceChildren(root);
                    for (const route of allowed) {
                        await YASBWorkspace.mount(root,{route,allowed,request:async()=>({route,
                            summary:[{label:'آزمایش',value:'<script>'}],rows:[{label:'آزمایش',detail:'شرح'}]})});
                        if(!root.querySelector('h2')||root.querySelector('script')) throw Error(route);
                    }
                    return allowed;
                });
                assert.deepEqual(new Set(keys),routes);
                console.log(keys.length,'registered layouts mounted (synthetic summary and list)');
            }
            console.log(width,actor,web?'web':'telegram','OK');
            await context.close();
        }
    } finally {await browser.close();}
}
main().catch(e=>{console.error(e);process.exitCode=1;});
