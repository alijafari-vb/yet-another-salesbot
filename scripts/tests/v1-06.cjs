// V1.06: authenticated design UI keeps sellers/customers in design 3.2 and exposes real account/workspace data.
const assert = require('node:assert/strict');
const { chromium } = require('playwright/test');
const { join } = require('node:path');
const { readFileSync } = require('node:fs');
const base = join(__dirname, '../../app/assets/v1.3.5');

function html({ client = 'web', primary = '0', support = true, points = true } = {}) {
    return '<!doctype html><html dir="rtl" lang="fa"><head><meta charset="utf-8">' +
        '<meta name="theme-color" content="#1b1b1d">' +
        ['design', 'design-workspace'].map(name => '<link rel="stylesheet" href="' + name + '.css">').join('') +
        ['web', 'owner', 'admin', 'dealer'].map(role => '<link rel="alternate" data-layout="' + role + '" href="design-' + role + '.json">').join('') +
        ['views', 'store', 'auth', 'workspace', 'screens'].map(name => '<script defer src="design-' + name + '.js"></script>').join('') +
        '</head><body data-brand="آزمایش" data-channel="test" data-client="' + client + '" data-primary="' + primary + '"' +
        (support ? ' data-support' : '') + (points ? ' data-points' : '') + '><div id="app"></div><dialog id="dialog"></dialog><div id="toast" hidden></div></body></html>';
}

async function openTest(browser, options = {}) {
    const context = await browser.newContext({ viewport: { width: 1100, height: 900 }, serviceWorkers: 'block', colorScheme: 'light' });
    const page = await context.newPage();
    page.setDefaultTimeout(5000);
    const errors = [], calls = [], legacy = [], workspaceCalls = [];
    page.on('pageerror', error => errors.push(error.message));
    const host = 'http://localhost';
    const workspaceList = ['owner/manage','owner/inbox','owner/receipt','owner/receiptDesk','owner/people','owner/customer',
        'owner/caseSubs','owner/caseMoney','owner/broadcast','owner/editor','web/agencyFund','admin/rules'];
    const flags = {wallet:true, deposit:true, spend:true, card:true, online:true, crypto:true, web:true,
        trial:true, extra:true, reserve:true, bulk:true, transfer:true, pause:true, rotate:true};
    const brand = {name:'فروشگاه آزمایش', walletToman:120000, ownerPurchase:true, pendingReceipts:1,
        subscriptionNames:true, handoff:true, flags, workspace:workspaceList};
    let brandState = {...brand};
    await page.addInitScript(({colorScheme}) => {
        window.__themeEvents = [];
        window.Telegram = {WebApp:{initData:'fixture-init-data', colorScheme, ready(){}, expand(){},
            onEvent(name, cb){ if (name === 'themeChanged') window.__themeEvents.push(cb); },
            BackButton:{show(){}, hide(){}, onClick(){}, offClick(){}}}};
    }, {colorScheme: options.colorScheme || 'dark'});
    await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== host) return route.abort();
        if (url.pathname === '/app/seller.php') {
            if (url.searchParams.has('legacy') || /seller-store\.js/.test(url.pathname)) legacy.push(url.href);
            return route.fulfill({contentType: 'text/html; charset=utf-8', body: html(options)});
        }
        if (url.pathname === '/seller-store.js' || /seller-store\.js/.test(url.pathname)) {
            legacy.push(url.href);
            return route.fulfill({contentType: 'text/javascript', body: ''});
        }
        const file = url.pathname.split('/').pop();
        if (/^design-[\w-]+\.(js|css|json)$/.test(file)) return route.fulfill({path: join(base, file)});
        if (url.pathname === '/api/storefront-identity.php') {
            return route.fulfill({json: {status:true, obj:{state:'unlinked'}}, headers:{'Cache-Control':'no-store'}});
        }
        const q = url.searchParams;
        calls.push(url.pathname + url.search);
        if (request.method() === 'POST') {
            const body = request.postDataJSON();
            if (q.has('workspace') || body?.funding === true || (body && typeof body.route === 'string')) {
                workspaceCalls.push(body);
                return route.fulfill({json:{obj:{route:body.route, summary:[{label:'وضعیت',value:'فعال'}],
                    rows:[{label:'ردیف آزمایشی',detail:'جزئیات'}]}}});
            }
        }
        if (q.get('view') === 'brand') {
            brandState = {...brand, ...(options.brand || {})};
            return route.fulfill({json:{obj:brandState}, headers:{'X-Store-Username':'ali_owner','X-Store-View':'test-view',
                'X-Store-Account':'local','Cache-Control':'no-store'}});
        }
        let obj = {};
        if (q.get('view') === 'subscriptions') obj = {items:[{service_id:'a'.repeat(32), invoice_id:'a'.repeat(32),
            subscriptionName:'اشتراک لپ‌تاپ', tag:'تیم', memo:'یادداشت', wholesale:true, status:'active',
            used_bytes:1, remaining_bytes:2, days_remaining:20, observed_at:Math.floor(Date.now()/1000)}]};
        else if (q.has('export')) obj = {invoices:[]};
        else if (q.get('view') === 'offers') obj = [];
        else if (q.get('view') === 'loyalty') obj = {unit:'points', balancePoints:'12', earnedPoints:'15', reversedPoints:'3', earnEvents:2, refundEvents:1};
        else if (q.get('view') === 'loyalty-history') obj = {items:[{invoiceId:'b'.repeat(32), earned:'15', reversed:'3', updated:Math.floor(Date.now()/1000)}], next:null};
        else if (q.has('tickets')) obj = {items:[]};
        return route.fulfill({json:{obj}, headers:{'Cache-Control':'no-store'}});
    });
    const go = async (query = '') => {
        await page.goto(host + '/app/seller.php' + (query ? '?' + query : ''));
        await page.waitForFunction(() => typeof ready !== 'undefined' && ready === true);
    };
    return {context, page, errors, calls, legacy, workspaceCalls, brand, go, flags};
}

async function run() {
    const executablePath = process.env.CHROMIUM_BIN;
    const browser = await chromium.launch({executablePath, args:['--no-proxy-server']});
    try {
        // Generated storefront views must not carry the sample identity or dead session revocation.
        const generated = readFileSync(join(base, 'design-views.js'), 'utf8');
        assert(!generated.includes('آروین راد'), 'design-views still contains the sample account name');
        assert(!/data-go="revoke"|'revoke'/.test(generated), 'design-views still contains the dead revoke action');
        assert(!generated.includes('Chrome · ویندوز'), 'design-views still contains fake session data');

        const web = await openTest(browser, {client:'web', primary:'0'});
        try {
            const {page, errors, legacy, calls, workspaceCalls, go} = web;
            await go('');
            assert.equal(await page.evaluate(() => page), 'home', 'ownerPurchase/pendingReceipts seller web fell out of design home');
            assert.equal(legacy.length, 0, 'seller web navigated to legacy UI');
            assert.equal(await page.evaluate(() => document.documentElement.dataset.theme), 'light');
            assert.equal(await page.locator('meta[name=theme-color]').getAttribute('content'), '#f3f6f7');

            for (const [section, expected] of [['wallet','wallet'],['orders','history'],['history','history'],
                ['guide','guide'],['prefs','prefs'],['security','security'],['loyalty','loyalty'],['account','account'],
                ['tickets','ticket']]) {
                await go('section=' + section);
                assert.equal(await page.evaluate(() => page), expected, section + ' did not open in design');
                assert.equal(legacy.length, 0, section + ' redirected to legacy');
            }
            await go('section=account');
            const accountText = await page.locator('main').innerText();
            assert(accountText.includes('ali_owner'), 'account did not show the authenticated username');
            assert(!accountText.includes('آروین راد'), 'account still shows the sample name');
            await go('section=security');
            assert.equal(await page.locator('main [data-go="revoke"]').count(), 0, 'security still shows a dead revoke button');
            const securityText = await page.locator('main').innerText();
            assert(!securityText.includes('Chrome') && !securityText.includes('موبایل'), 'security still shows fake sessions');
            assert(securityText.includes('این دستگاه'), 'security lost the current-device label');
            await go('section=loyalty');
            await page.waitForFunction(() => document.querySelector('#loyalty3')?.innerText.includes('باشگاه مشتریان'));
            assert((await page.locator('#loyalty3').innerText()).includes('۱۲'), 'loyalty balance was not shown');
            assert(calls.some(url => url.includes('view=loyalty')), 'loyalty summary API was not requested');
            assert(calls.some(url => url.includes('view=loyalty-history')), 'loyalty history API was not requested');
            await go('section=loyalty');
            assert.equal(await page.evaluate(() => flag('trial') && flag('extra') && flag('reserve') && flag('crypto')), true);
            assert.equal(await page.evaluate(() => { designBrand.flags = {...designBrand.flags, wallet:false, deposit:false, spend:false,
                card:false, online:false, crypto:false, trial:false, extra:false, reserve:false}; return flag('trial') || flag('extra') || flag('reserve') || flag('crypto') || flag('wallet'); }), false);
            assert.equal(await page.evaluate(() => { designBrand.flags = {...designBrand.flags, trial:true, extra:true, reserve:true, crypto:true, wallet:true}; return flag('trial') && flag('extra') && flag('reserve') && flag('crypto') && flag('wallet'); }), true);

            for (const [route, context] of [['owner/receipt',{}],['owner/receiptDesk',{}],['owner/inbox',{}],
                ['owner/people',{}],['owner/customer',{id:'cust-1'}],['owner/caseSubs',{}],['owner/caseMoney',{}],
                ['owner/broadcast',{}],['owner/editor',{id:'plan-1'}],['owner/manage',{}],['web/agencyFund',{}],['admin/rules',{}]]) {
                const query = 'workspace=' + route + (context.id ? '&id=' + context.id : '');
                workspaceCalls.length = 0;
                await go(query);
                assert.equal(await page.evaluate(() => page), 'workspace', route + ' did not mount workspace');
                assert.equal(await page.evaluate(() => workspace3.route), route);
                assert.equal(await page.locator('#workspace3 [role=alert]').count(), 0, route + ' showed access error');
                assert(workspaceCalls.length > 0 && workspaceCalls.at(-1).route === route, route + ' was not requested');
                if (context.id) assert.deepEqual(workspaceCalls.at(-1).context, context, route + ' lost context');
                assert.equal(legacy.length, 0, route + ' fell back to legacy');
            }
            assert.deepEqual(errors, []);
            console.log('V1.06 web design: ownerPurchase/customer sections, workspace registry, account/security/loyalty/flags passed.');
        } finally { await web.context.close(); }

        const mini = await openTest(browser, {client:'telegram', primary:'0', colorScheme:'dark'});
        try {
            const {page, errors, legacy, go} = mini;
            await go('section=home');
            assert.equal(await page.evaluate(() => page), 'home');
            assert.equal(await page.evaluate(() => document.body.classList.contains('dark')), true);
            assert.equal(await page.locator('meta[name=theme-color]').getAttribute('content'), '#1b1b1d');
            await page.evaluate(() => { window.Telegram.WebApp.colorScheme = 'light'; window.__themeEvents.forEach(cb => cb()); });
            assert.equal(await page.evaluate(() => document.body.classList.contains('dark')), false);
            assert.equal(await page.locator('meta[name=theme-color]').getAttribute('content'), '#f3f6f7');
            await go('view=customer&section=orders');
            assert.equal(await page.evaluate(() => page), 'history', 'customerView did not stay in design');
            assert.equal(legacy.length, 0, 'customerView redirected to legacy');
            assert.deepEqual(errors, []);
            console.log('V1.06 Telegram design: customerView and themeChanged/meta passed.');
        } finally { await mini.context.close(); }
    } finally { await browser.close(); }
}
run().catch(error => { console.error(error); process.exitCode = 1; });
