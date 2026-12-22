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
            const pendingFunding=new Map();
            doc.on('pageerror',e=>errors.push(e.message));
            const actor = primary?'web':'dealer';
            const host = 'http://localhost';
            const html = '<!doctype html><html dir="rtl" lang="fa"><head><meta charset="utf-8">'+
                ['design','design-workspace'].map(name=>'<link rel="stylesheet" href="'+name+'.css">').join('')+
                ['web','owner'].map(role=>'<link rel="alternate" data-layout="'+role+'" href="design-'+role+'.json">').join('')+
                ['views','store','auth','workspace','screens'].map(name=>'<script defer src="design-'+name+'.js"></script>').join('')+
                '</head><body data-brand="آزمایش" data-support data-primary="'+Number(primary)+'" data-channel="test" data-client="'+
                (web?'web':'telegram')+'"><div id="app"></div><dialog id="dialog"></dialog><div id="toast" hidden></div></body></html>';
            await doc.addInitScript(()=>{ window.Telegram={WebApp:{initData:'test',ready(){},expand(){}}}; });
            await doc.route('**/*',async r=>{
                const url=new URL(r.request().url()), q=url.searchParams;
                if(url.origin!==host) return r.abort();
                const file=url.pathname.split('/').pop();
                if (file==='seller.php') return r.fulfill({contentType:'text/html',body:html});
                if (/^design-(web|owner)\.json$/.test(file) || /^[\w-]+\.(js|css)$/.test(file)) return r.fulfill({path:join(base,file)});
                let obj={};
                if (q.get('view')==='brand') obj={name:'آزمایش',
                    walletToman:pendingFunding.get('web/charge')?.status==='paid'?154321:54321,workspace:[actor+'/charge']};
                if (q.has('export')) obj={invoices:[]};
                if (q.get('view')==='offers') obj=[];
                if (q.get('view')==='subscriptions') obj={items:[{service_id:'subscription-42',status:'unknown'}]};
                if (q.has('invoiceId')) obj={invoiceId:q.get('invoiceId'),status:'awaiting_payment',finalPrice:154321,
                    walletToman:54321,expiresAt:Math.floor(Date.now()/1000)+3600};
                if (q.has('tickets')) obj=q.has('ticketId')?{subject:'پاسخ',messages:[],closed:true}:
                    {items:[{id:'one',subject:'<img src=x>',closed:false}]};
                const funding=r.request().method()==='POST' && r.request().postDataJSON()?.funding===true;
                if (funding || q.has('workspace')) {
                    const body=r.request().postDataJSON();calls.push(body);
                    if (funding) {
                        assert.deepEqual([...q.keys()],['channel']);
                        assert.deepEqual(body.context,{});
                        const owner=body.route==='owner/agencyFund';
                        assert.ok(owner||body.route==='web/charge');
                        const key=owner?'wAmount':'sum';
                        obj={route:body.route,layout:'v32',inputs:{[key]:{integer:true,min:1,required:true}},
                            values:owner?{t5:'۱۰۰٬۰۰۰',t9:'کارت‌به‌کارت (تأیید دستی)',t18:'ادامه'}:{t4:'۱۰۰٬۰۰۰'},
                            actions:owner?{n20:{kind:'preset',values:{wAmount:100000}},n30:{kind:'method',id:'manual'},n57:{kind:'review'}}:
                                {n19:{kind:'preset',values:{sum:100000}},n22:{kind:'review'}}};
                        if(body.phase==='review') {
                            assert.equal(body.intent,owner?'wcCreate':'toCharge3');
                            assert.equal(body.slot,owner?'n57':'n22');
                            assert.deepEqual(body.values,{[key]:100000,method:'manual'});
                            obj={route:body.route,token:'once',summary:[{label:'مبلغ',value:'۱۰۰٬۰۰۰'}]};
                        }
                        if(body.phase==='commit' && !pendingFunding.has(body.route)) {
                            pendingFunding.set(body.route,{id:'fixture-'+key,status:'pending',amountToman:100000,
                                card:'1111111111111111',holder:'دارندهٔ آزمایشی',destination:'حساب آزمایشی'});
                            return r.fulfill({status:503,body:''});
                        }
                        if(pendingFunding.has(body.route)) {
                            const funding=pendingFunding.get(body.route);
                            Object.assign(obj,{funding,message:funding.status==='paid'?'شارژ ثبت شد':'در حال بررسی'});
                        }
                        return r.fulfill({json:{obj}});
                    }
                    if(body.route==='owner/creditHub')return r.fulfill({json:{obj:{route:body.route,layout:'v32',
                        actions:{n19:{kind:'open',route:'owner/agencyFund'}}}}});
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
            if(primary) {
                await invoke('openReq:'+'a'.repeat(32));
                await doc.locator('[data-go=gap3]').click();
                assert.equal(await doc.locator('#workspace3 [name=sum]').inputValue(),'100000');
                await doc.locator('#workspace3 [data-intent=back]').click();
                await doc.locator('[data-go=gap3]').waitFor();
                calls.length=0;
            }
            await invoke('wallet');
            assert.ok((await doc.locator('main').innerText()).includes('۵۴٬۳۲۱'));
            await fits();
            await doc.locator('[data-go=charge]').first().click();
            if(primary) {
                await doc.locator('[data-slot=n19]').click();
                await fits();
                await doc.locator('[data-intent=toCharge3]').click();
            } else {
                await doc.locator('[data-amount]').click();
                assert.equal(await doc.locator('[name=method]').count(),1);
                await doc.locator('[name=method]').first().check();
                await fits();
                await doc.locator('#workspace3 form button:not([type])').click();
            }
            await doc.locator('[data-confirm]').click();
            await doc.locator('[data-retry]').click();
            await doc.getByText('در حال بررسی',{exact:true}).waitFor();
            assert.equal(calls[1].values[primary?'sum':'amount'],100000);
            assert.deepEqual(calls[2],calls[3]);
            if(primary) {
                const status=doc.getByRole('region',{name:'پیگیری شارژ'});
                assert.ok((await status.innerText()).includes('fixture-sum'));
                await status.getByRole('button',{name:'استعلام دوباره'}).click();
                await status.getByText('1111111111111111').waitFor();
                assert.deepEqual(calls[4],{route:'web/charge',context:{},phase:'read',funding:true});
                pendingFunding.set('web/charge',{id:'fixture-sum',status:'paid',amountToman:100000});
                await status.getByRole('button',{name:'استعلام دوباره'}).click();
                await doc.getByText('شارژ ثبت شد',{exact:true}).waitFor();
                assert.equal(await status.getByRole('button',{name:'کپی شماره کارت'}).count(),0);
                await doc.locator('[data-intent=back]').click();
                await doc.getByText('۱۵۴٬۳۲۱ تومان',{exact:true}).waitFor();
            }
            if (primary && web) {
                await doc.evaluate(()=>{designBrand.workspace.push('owner/creditHub','owner/agencyFund');designShow('account');});
                await doc.locator('[data-go=creditHub]').click();
                await doc.locator('[data-intent=wcNew]').click();
                await doc.locator('[data-intent=wcAmount]').click();
                await doc.locator('[data-intent=wcMethod]').click();
                await doc.locator('[data-intent=wcCreate]').click();
                await doc.locator('[data-confirm]').click();
                await doc.locator('[data-retry]').click();
                await doc.getByText('fixture-wAmount').waitFor();
                await doc.locator('[data-intent=back]').click();
                await doc.locator('[data-intent=wcNew]').waitFor();
            }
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
            // Unknown, paused and exhausted cards must never initiate renewal.
            const intent = await doc.evaluate(async()=>{
                const requests=[];
                const saved=designRequest;
                const s=me().subs[0];
                const copy={...s};
                designRequest=async (q,body)=>{
                    requests.push(body?.refreshSubscription||q.invoiceId||q.view);
                    return {items:[{service_id:s.id,status:'unknown'}]};
                };
                try {
                    s.order='first';
                    await act({dataset:{go:'primarySub:0'}});
                    Object.assign(picked(),{order:'second',stale:false,pause:true});
                    await act({dataset:{go:'primarySub:0'}});
                    Object.assign(picked(),{pause:false,days:2,gb:0});
                    await act({dataset:{go:'primarySub:0'}});
                    return requests;
                } finally { designRequest=saved; me().subs[0]=copy; }
            });
            assert.deepEqual(intent,['first','subscriptions']);
            await invoke('select3');
            await invoke('markAll');
            const download = doc.waitForEvent('download');
            await invoke('exportMulti');
            assert.equal(JSON.parse(readFileSync(await (await download).path()))[0].remainingGB,null);
            await invoke('unmapped');
            assert.equal(await doc.locator('iframe').count(),0);
            assert.deepEqual(errors,[]);
            if(web) {
                await invoke('account');
                assert.equal(await doc.locator('[data-go=localPolicy]').count(),0);
                await doc.evaluate(()=>{designBrand.workspace=['owner/localPolicy'];designShow('account');});
                const policyCalls=[];
                await doc.route('**/*workspace=1*',async request=>{
                    const body=request.request().postDataJSON();
                    policyCalls.push(body);
                    const route=body.route;
                    assert.equal(route,'owner/localPolicy');
                    assert.deepEqual(body.context,{});
                    if(body.phase==='review')return request.fulfill({json:{obj:{route,token:'review-token',summary:[{label:'کارت',value:'خاموش'}]}}});
                    if(body.phase==='commit'){
                        const count=policyCalls.filter(c=>c.phase==='commit').length;
                        if(count===1)return request.abort();
                        if(count===2)return request.fulfill({status:409,body:''});
                    }
                    const off=body.phase==='commit';
                    return request.fulfill({json:{obj:{route,layout:'v32',message:off?'تغییر ثبت شد':'',
                        inputs:{set3_card:{value:off?'off':'inherit',options:[{id:'inherit',label:'ارث‌بری'},{id:'off',label:'خاموش'}]}},
                        states:{n57:{hidden:true},n84:{tone:off?'gold':'green'}},values:{t26:off?'بسته':'فعال'},
                        actions:{n59:{kind:'review',id:'7'}}}}});
                });
                await doc.locator('[data-go=localPolicy]').click();
                const policy=doc.locator('#workspace3');
                const field=policy.locator('[name=set3_card]');
                await field.selectOption('off');
                await fits();
                assert.equal(await policy.locator('[data-intent=bank]').count(),0);
                await policy.locator('[data-intent=preview3]').click();
                await policy.locator('[data-confirm]').click();
                await policy.locator('[data-retry]').click();
                await policy.locator('[data-reload]').click();
                await policy.locator("dialog[open]").waitFor({state:"detached"});
                await field.waitFor();
                assert.equal(await field.inputValue(),'inherit');
                assert.deepEqual(policyCalls[1].values,{set3_card:'off'});
                assert.equal(policyCalls[1].id,'7');
                assert.deepEqual(policyCalls[2],policyCalls[3]);
                await field.selectOption('off');
                await policy.locator('[data-intent=preview3]').click();
                await policy.locator('[data-confirm]').click();
                await policy.locator('[data-slot=n84].gold').waitFor();
                await policy.locator('[data-intent=back]').click();
                await doc.locator('[data-go=localPolicy]').waitFor();
                assert.deepEqual(errors,[]);
            }
            if(width===320) {
                const keys = await doc.evaluate(async()=>{
                    const allowed=[...YASBWorkspace.registry.keys()];
                    const root=document.createElement('main');
                    document.body.replaceChildren(root,document.getElementById('toast'));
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
            await doc.reload();
            await doc.waitForFunction(()=>ready && page==='home');
            const status=await doc.evaluate(async()=>{
                designBrand.subscriptionNames=true;
                designBrand.promoDraft=true;
                designBrand.workspace=['owner/manage','owner/creditHub','owner/agencyFund','admin/dash'];
                const trace=[];
                designRequest=async (q,body)=>{
                    trace.push([q,body]);
                    if(q.view==='offers')return [{offer:'x',label:'اشتراک',durationDays:30,dataLimitBytes:10737418240,finalPrice:70000}];
                    if(q.promo)return {draftId:'d2',discount:10000,finalPrice:60000,expiresAt:Date.now()/1000+100};
                    return {draftId:'d1',finalPrice:70000,expiresAt:Date.now()/1000+100};
                };
                await act({dataset:{go:'buy'}});
                $('#label').value='کار <img src=x>';
                $('#label').dispatchEvent(new Event('input',{bubbles:true}));
                await act({dataset:{go:'toQuote'}});
                $('#code').value='test123';
                await act({dataset:{go:'applyPromo'}});
                const out=[trace[1][1].subscriptionName,designDraft.draftId,memo3().cart.total,!!$('main img[src=x]')];
                designShow('account');
                if(!$('main [data-go="manage"]')) throw Error('missing manage');
                const root=document.createElement('main');root.className='workspace stack';
                document.body.replaceChildren(root,document.getElementById('toast'));
                const allowed=['admin/dash','owner/manage','owner/agencyFund','owner/creditHub','owner/expense'];
                await YASBWorkspace.mount(root,{route:'owner/manage',allowed,request:async body=>({
                    route:body.route,links:[{label:'ممنوع',route:'admin/dash'},{route:'owner/agencyFund'}],
                    metrics:[{label:'فروش',value:'۱۲۳ تومان'}],series:[{label:'هزینه',value:10}],
                    rows:[{label:'کالا'},{label:'پرداخت'}],summary:[{label:'تاریخ',value:'امروز'}]})});
                if(root.innerText.includes('ممنوع')||!root.querySelector('meter'))throw Error('cross role');
                const search=root.querySelector('input');search.value='كالا';search.dispatchEvent(new Event('input',{bubbles:true}));
                if(root.querySelectorAll('[data-index]:not([hidden])').length!==1)throw Error('normalization');
                if(document.documentElement.scrollWidth>innerWidth+1) throw Error('report overflow');
                await YASBWorkspace.mount(root,{route:'admin/dash',allowed,request:async()=>{throw {status:403}}});
                if(!root.querySelector('[role=alert]')||root.querySelector('[data-index]')) throw Error('access');
                return out;
            });
            assert.deepEqual(status,['کار <img src=x>','d2',60000,false]);
            assert.deepEqual(errors,[]);
            console.log(width,actor,web?'web':'telegram','OK');
            await context.close();
        }
    } finally {await browser.close();}
}
main().catch(e=>{console.error(e);process.exitCode=1;});
