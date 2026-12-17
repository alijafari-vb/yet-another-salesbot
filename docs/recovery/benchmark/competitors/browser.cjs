const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');
const area = process.env.YASB_COMPETITOR_FIXTURES;
assert.ok(area && path.isAbsolute(area), 'Set the absolute YASB_COMPETITOR_FIXTURES directory.');
const ref = {
    amo: 'c24cfe97400b451e460636694529b1330a3dad81', shop: '8cf8a258cfa08893c1153a23f251cbba62655cb2',
    faoxima: '57d3a74eb61192f68f0279355149e96fc93c0a54', mirza: 'e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7',
    'mirza-head': 'f26865bfb31cbf1112aad48a096ade3ec04b7236',
};
const fixtureOrigin = 'http://fixture.local';
const mime = { '.js':'text/javascript', '.css':'text/css', '.html':'text/html', '.woff2':'font/woff2', '.svg':'image/svg+xml', '.png':'image/png', '.json':'application/json' };
const plan = { id: 101, name: 'پلن آزمایشی ۱۰ گیگ', price: 25000, original_price: 30000, volume_gb: 10, duration_days: 30, in_stock: true, description: 'داده مشترک آزمایش' };
const region = { id: 'm', name: 'منطقه آزمایشی', is_username: false, is_custom: false, flag: '🇩🇪' };
const customer = { id: 42, telegram: {id: 42}, first_name: 'آزمایشی', name: 'آزمایشی', balance: '0.00' };
function payload(product, url, method) {
    if (product === 'shop') {
        if (url.pathname === '/api/web/catalog') return {categories:[{id:1,name:'آزمایشی',products:[plan],total:1}]};
        if (url.pathname === '/api/web/session') return null;
        return {};
    }
    if (product === 'amo') {
        if (url.pathname.endsWith('/auth/mini-app')) return { token:'fixture-token' };
        if (url.pathname.endsWith('/me')) return { customer:{...customer, phone:null, phone_exempt:false, wallet_balance:'0.00'}, unread_notifications:0, perks:true, loyalty:{ tier:null,next:null }, staff:null, session:{method:'mini_app',biometric:false,recent_until:null} };
        if (url.pathname.endsWith('/plans')) return {groups:[{category:null,plans:[{...plan,price:'30000.00',offer_price:'25000.00',discount:null,badge:null,first_purchase_price:null,agent_price:null,traffic_gb:10,duration_hours:720,devices:1,locations:[{id:1,name:'منطقه آزمایشی'}]}]}]};
        if (/^[\/a-z0-9]{24}$/.test(url.pathname.split('/').pop())) return {shop:{name:'فروشگاه آزمایشی',taking_orders:true,phone_required:false,phone_moments:[],programs:{},bot:null}, support:null, app:{title:'فروشگاه آزمایشی',accent_color:null,logo_url:null,announcement:null}, sign_in:{mini_app:true} };
        return {};
    }
    if (url.pathname === '/api/verify') return {token:'fixture-token',status:true};
    const action = url.searchParams.get('actions');
    const data = action === 'countries' ? [region,{ ...region,id:'n',name:'منطقه دوم' }] : action === 'categories' ? [{ id:2, name:'دسته آزمایشی' }] : [];
    return { status:true, obj:data };
}
async function run(browser, product) {
    const isMirza = product.startsWith('mirza');
    const base = path.join(area, isMirza ? 'mirza' : product, ref[product]);
    const pages = [];
    for (const width of [320, 390]) {
        const context = await browser.newContext({ viewport:{width,height:800}, serviceWorkers:'block', reducedMotion:'reduce' });
        try {
            const calls = [];
            const errors = [];
            await context.route('**/*', async route => {
                const req = route.request();
                const url = new URL(req.url());
                if (url.origin !== fixtureOrigin) return route.abort();
                const name = url.pathname;
                if (name.startsWith('/api/')) {
                    calls.push([req.method(), name, url.searchParams.get('actions')]);
                    const data = payload(product, url, req.method());
                    return route.fulfill({ status: data === null ? 401 : 200, json: data ?? { detail:'Fixture unauthenticated' } });
                }
                let file = '';
                if (product === 'shop') {
                    const root = path.join(base, 'web_store/static');
                    file = path.join(root, name === '/' ? 'index.html' : name);
                    if (name === '/') return route.fulfill({contentType:'text/html',body:fs.readFileSync(file,'utf8').replace(/\{\{(?:LANG|DIR)\}\}/g, x=>x.includes('LANG')?'fa':'rtl').replace('{{FAVICON}}','/assets/pwa-icon-512.png').replace(/\{\{[^}]+\}\}/g,'fixture')});
                } else if (isMirza) {
                    file = path.join(base, path.extname(name) ? name : '/app/index.php');
                    if (file.endsWith('.php')) return route.fulfill({contentType:'text/html',body:fs.readFileSync(file,'utf8').replace('src="./', 'src="/app/').replace(/(?:src|href)="\.\//g, m=>m.replace('./','/app/'))});
                } else if (product === 'amo') {
                    file = path.join(base, 'public', name.startsWith('/app/assets/') ? name : '/app/index.html');
                } else {
                    if (name === '/') {
                        const upstream = fs.readFileSync(path.join(base,'app/index.php'),'utf8');
                        const nav = upstream.match(/<nav class="tabbar"[^>]*>[\s\S]+?<\/nav>/)[0];
                        return route.fulfill({contentType:'text/html',body:'<!doctype html><html lang="fa" dir="rtl"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/css/app.css"><div id="app" class="app-shell"><main id="view"></main>'+nav+'</div><div id="toast-host"></div><script type="module">import {start} from "/v1.3.5/router.js"; sessionStorage.setItem("faoxima.token","buyer"); start();</script>'});
                    }
                    file = path.join(base,name.startsWith('/fonts/') ? 'app' : 'app/assets',name);
                }
                if (!fs.existsSync(file) || !fs.statSync(file).isFile()) {
                    process.stderr.write(product + ' unserved: ' + name + '\n');
                    return route.fulfill({status:404,body:''});
                }
                return route.fulfill({contentType:mime[path.extname(file)] || 'application/octet-stream',body:fs.readFileSync(file)});
            });
            const page = await context.newPage();
            page.on('pageerror', e => errors.push(e.message.split('\n')[0]));
            page.on('console', m=> { if (m.type()==='error') process.stderr.write(product+': '+m.text()+'\n'); });
            const launch = 'tgWebAppData=' + encodeURIComponent('query_id=fixture&user=' + encodeURIComponent(JSON.stringify({id:42,first_name:'آزمایشی'})) + '&auth_date=1790000000&hash=fixture') + '&tgWebAppVersion=8.0&tgWebAppPlatform=tdesktop';
            const route = isMirza ? '/app/buy#' + launch : product === 'amo' ? '/app/'+'a'.repeat(24)+'/buy#'+launch : product === 'shop' ? '/#/plans' : '/#/buy';
            try {
                await page.goto(fixtureOrigin + route);
                if (product === 'shop') {
                    await page.locator('.plan').getByText(plan.name).first().waitFor({timeout:4000});
                    await page.locator('.plan a[href="#/buy/101"]').first().click({timeout:4000});
                    await page.waitForURL(/#\/login/, {timeout:4000});
                } else if (product === 'amo') {
                    await page.getByText(plan.name, {exact:true}).waitFor({timeout:4000});
                    assert.ok(calls.some(([method,name]) => method === 'POST' && name.endsWith('/auth/mini-app')));
                    assert.ok(calls.some(([,name]) => name.endsWith('/plans')));
                } else {
                    const first = page.getByText(region.name, {exact:true}).first();
                    await first.waitFor({timeout:4000});
                    await first.click({timeout:4000});
                    if (isMirza) await page.getByRole('button',{name:'ادامه',exact:true}).click({timeout:4000});
                    await page.getByText('دسته آزمایشی', {exact:true}).first().waitFor({timeout:4000});
                    assert.ok(calls.some(([,name,action]) => action === 'categories'));
                }
                assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'horizontal overflow');
                assert.deepEqual(errors, [], 'page errors');
                await page.screenshot({path:path.join(area,product+'-'+width+'.png')});
                pages.push({width,status:'pass',endpointCalls:calls});
            } catch (e) {
                pages.push({width,status:'fail',detail:e.message.split('\n')[0],errors,calls,text:(await page.locator('body').innerText()).slice(0,420)});
            }
        } finally {
            await context.close();
        }
    }
    return {product, pages};
}
(async () => {
    const browser = await chromium.launch({executablePath:'/usr/bin/chromium'});
    try {
        const results = await Promise.all((process.argv.slice(2).length ? process.argv.slice(2) : Object.keys(ref)).map(p=>run(browser,p)));
        console.log(JSON.stringify(results));
        if (results.some(x=>x.pages.some(p=>p.status==='fail'))) process.exitCode = 1;
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
