// Real browser render check for the owner credit ledger, order filter and owner customer view.
const assert = require('node:assert/strict');
const { chromium } = require('playwright/test');
const { join } = require('node:path');
const { existsSync } = require('node:fs');
const assets = join(__dirname, '../../app/assets/v1.3.5');
const executablePath = process.env.CHROMIUM_BIN || [
    'C:/Users/ali/AppData/Local/ms-playwright/chromium-1255/chrome-win64/chrome.exe',
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
].find(existsSync);
if (!executablePath) throw new Error('Chromium executable not found; set CHROMIUM_BIN');

async function main() {
    const browser = await chromium.launch({ executablePath, args: ['--no-proxy-server'] });
    try {
        const context = await browser.newContext({ viewport: { width: 390, height: 820 } });
        const page = await context.newPage();
        page.setDefaultTimeout(6000);
        const host = 'http://localhost';
        const requests = [];
        const html = '<!doctype html><html dir="rtl" lang="fa"><head><meta charset="utf-8">' +
            '<link rel="stylesheet" href="design.css"><link rel="stylesheet" href="design-workspace.css">' +
            ['owner', 'states', 'dialogs'].map(r => '<link rel="alternate" data-layout="' + r + '" href="design-' + r + '.json">').join('') +
            ['views', 'store', 'auth', 'workspace', 'screens'].map(n => '<script defer src="design-' + n + '.js"></script>').join('') +
            '</head><body data-brand="آزمایش" data-primary="0" data-channel="test" data-client="telegram">' +
            '<div id="app"></div><dialog id="dialog"></dialog><div id="toast" hidden></div></body></html>';
        await page.addInitScript(() => {
            window.Telegram = { WebApp: { initData: 'test', ready() {}, expand() {},
                BackButton: { onClick() {}, offClick() {}, show() {}, hide() {} } } };
        });
        const brand = {
            name: 'آزمایش', workspace: ['owner/manage', 'owner/orders', 'owner/ownerView', 'owner/creditHub',
                'owner/settings', 'owner/agencyFund', 'owner/fundStatus'],
        };
        const baseModel = (route) => ({
            route, layout: 'v32', values: { t1: 'اعتبار قابل استفاده', t2: '۵٬۰۲۵٬۰۰۰', t3: 'تومان',
                t4: 'بدهی ۰ تومان', t5: 'اعتبار فعال', t8: '۲۵٬۰۰۰ تومان', t9: '۰ تومان', t10: '۵٬۰۲۵٬۰۰۰ تومان اعتبار بدهی',
                t11: '۵٬۰۰۰٬۰۰۰ تومان سقف بدهی', t12: 'تطبیق‌شده', t13: '۲۵٬۰۰۰ تومان پیش‌پرداخت',
                t14: '۰ تومان بدهی', t6: '۱۶۵', t7: 'INV-1', t15: 'هزینه', t16: 'نرخ‌ها' },
        });
        await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            if (url.origin !== host) return route.abort();
            const file = url.pathname.split('/').pop();
            if (file === 'seller.php') return route.fulfill({ contentType: 'text/html', body: html });
            if (/^design-(owner|states|dialogs)\.json$/.test(file) || /^[\w-]+\.(js|css)$/.test(file))
                return route.fulfill({ path: join(assets, file) });
            if (url.searchParams.get('view') === 'brand')
                return route.fulfill({ json: { obj: brand }, headers: { 'X-Store-Username': 'test', 'X-Store-View': 'test' } });
            if (url.searchParams.get('view') === 'offers') return route.fulfill({ json: { obj: [] } });
            if (url.searchParams.get('view') === 'subscriptions') return route.fulfill({ json: { obj: { items: [] } } });
            if (url.searchParams.get('channel')) {
                const body = route.request().postDataJSON();
                requests.push(body);
                if (body.route === 'owner/creditHub') {
                    return route.fulfill({ json: { obj: { ...baseModel('owner/creditHub'),
                        actions: { n19: { kind: 'open', route: 'owner/agencyFund' } },
                        rows: [{ label: 'شارژ پیش‌پرداخت', detail: 'owner-manual · ۱۴۰۳/۰۱/۰۱', value: '+۲۵٬۰۰۰ تومان' }] } } });
                }
                if (body.route === 'owner/orders') {
                    const problem = body.id === 'problem';
                    return route.fulfill({ json: { obj: { ...baseModel('owner/orders'),
                        values: { t1: 'سفارش‌ها و واریزها', t2: '۲ سند', t3: 'سفارش مشکل‌دار ۱', t4: 'همه', t5: 'نیازمند اقدام', t6: 'شارژها', t7: 'تکمیل‌شده' },
                        actions: { n7: { kind: 'query', id: 'all', selected: !problem },
                            n8: { kind: 'query', id: 'problem', selected: problem },
                            n9: { kind: 'open', route: 'owner/creditHub' },
                            n10: { kind: 'query', id: 'delivered', selected: false } },
                        rows: problem
                            ? [{ label: '۷۷۷۷۷۷۷۷ · آمادهٔ تحویل', detail: '۷۰٬۰۰۰ تومان · بدون پرداخت', value: 'نیازمند بررسی' }]
                            : [{ label: '۷۷۷۷۷۷۷۷ · آمادهٔ تحویل', detail: '۷۰٬۰۰۰ تومان · بدون پرداخت', value: 'نیازمند بررسی' },
                               { label: '۱۱۱۱۱۱۱۱ · تحویل‌شده', detail: '۵۰٬۰۰۰ تومان · پرداخت‌شده', value: 'تکمیل‌شده' }],
                    } } });
                }
                if (body.route === 'owner/ownerView') {
                    return route.fulfill({ json: { obj: { ...baseModel('owner/ownerView'),
                        message: 'خرید و تمدید در دید خریدار مالک غیرفعال است؛ آن‌ها را از حساب خریدار همین فروشگاه انجام دهید.',
                        values: { t1: 'دید خریدار مالک', t2: '۱ از ۱۰ گیگابایت' },
                        actions: { n13: { kind: 'disabled' }, n15: { kind: 'disabled' },
                            n16: { kind: 'open', route: 'owner/manage' } },
                        ownerView: { active: 1 } } } });
                }
            }
            return route.fulfill({ json: { obj: {} }, headers: { 'X-Store-Username': 'test', 'X-Store-View': 'test' } });
        });

        await page.goto(host + '/app/seller.php?workspace=owner/creditHub');
        await page.waitForSelector('#workspace3 [data-rows="1"]');
        const credit = await page.locator('#workspace3').innerText();
        assert.match(credit, /شارژ پیش‌پرداخت/);
        assert.match(credit, /\+۲۵٬۰۰۰ تومان/);

        await page.goto(host + '/app/seller.php?workspace=owner/ownerView');
        await page.waitForSelector('#workspace3 [data-intent="inb3"], #workspace3 form');
        await page.waitForFunction(() => document.querySelector('#workspace3')?.innerText.includes('غیرفعال'));
        assert.equal(await page.locator('#workspace3 [data-intent="inb3"]:visible').count(), 0);
        assert.ok(await page.locator('#workspace3 button[disabled]').count() >= 2);

        await page.goto(host + '/app/seller.php?workspace=owner/orders');
        await page.waitForSelector('#workspace3 [data-rows="1"]');
        const orderText = await page.locator('#workspace3').innerText();
        assert.match(orderText, /۱۱۱۱۱۱۱۱/);
        requests.length = 0;
        await page.locator('#workspace3 button[data-intent="inb3"]').nth(1).click();
        await page.waitForFunction(() => !document.querySelector('#workspace3')?.innerText.includes('۱۱۱۱۱۱۱۱'));
        const filterCall = requests.find(x => x.intent === 'inb3' && x.id === 'problem');
        assert.ok(filterCall, 'Problem filter click did not send query payload');
        assert.equal(filterCall.phase, 'read');
        assert.equal(filterCall.slot, 'n8');
        assert.deepEqual(filterCall.values, {});
        const filtered = await page.locator('#workspace3').innerText();
        assert.match(filtered, /نیازمند بررسی/);
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
        console.log('Owner credit render passed: ledger rows, disabled owner-view purchase/renew, and problem filter click.');
    } finally {
        await browser.close();
    }
}
main().catch(error => { console.error(error); process.exit(1); });
