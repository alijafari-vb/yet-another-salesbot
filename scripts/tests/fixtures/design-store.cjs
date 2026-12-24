const { chromium, expect } = require('playwright/test');
const { readFileSync } = require('node:fs');

async function run() {
    const [base, proof, invoice, mode] = JSON.parse(readFileSync(0,'utf8'));
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM_BIN,args:['--no-proxy-server']});
    try {
        const page = await browser.newPage({viewport:{width:360,height:800},isMobile:true});
        page.setDefaultTimeout(5000);
        const errors = [];
        page.on('pageerror', e=>errors.push(e.message));
        page.on('console', m=>{if(m.type()==='error' && !m.text().startsWith('Failed to load resource')) console.error(m.text().split('\n')[0].slice(0,100));});
        await page.route('**/*',r=>new URL(r.request().url()).origin === new URL(base).origin ? r.continue() : r.abort());
        const params = new URLSearchParams({tgWebAppData:proof,tgWebAppPlatform:'weba',tgWebAppVersion:'8.0'});
        const open = action=>page.locator('[data-go="'+action+'"]').first().click();
        const body = page.locator('body');
        try {
            await page.goto(base+'/app/seller.php?channel=seller&ui=design'+(mode==='purchase'?'':'&section=orders&invoice='+invoice)+'#'+params);
            if (mode === 'blocked') {
                await expect(body).toContainText('دوباره واریز نکن');
                await expect(body).not.toContainText(/4111111111111111|5555555555554444/);
                await expect(page.locator('#photo3')).toBeAttached();
            } else {
                if (mode==='purchase') {
                    await open('services');
                    await expect(page.locator('#q3')).toBeVisible();
                    await open('detailSelf:0');
                    await expect(body).toContainText('مصرف‌شده');
                    await open('config');
                    await expect(page.locator('[data-go="file3"]')).toBeVisible();
                    await open('qr');
                    await expect(page.locator('main svg[role=img] path')).toHaveAttribute('d',/^M/);
                    await open('buy');
                    await expect(page.locator('[data-go="choosePlan:0"]')).toBeVisible();
                    await open('choosePlan:0');
                    await expect(page.locator('[data-go="toQuote"]')).toBeVisible();
                    await open('toQuote');
                    await expect(body).toContainText('۱۰ گیگابایت');
                    await open('methods3');
                    await expect(page.locator('[data-go="card3"]')).toBeVisible();
                }
                await open('card3');
                await expect(body).toContainText(mode === 'purchase' ? '5555555555554444' : '4111111111111111');
                if (mode==='purchase') {
                    await page.locator('#photo3').setInputFiles({name:'receipt.png',mimeType:'image/png',buffer:await page.screenshot()});
                    await open('send3');
                    await expect(body).toContainText('در انتظار بررسی');
                    await expect(body).not.toContainText(/4111111111111111|5555555555554444/);
                }
            }
            expect(errors).toEqual([]);
            expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
        } catch(e) {
            console.error(errors,await page.evaluate(()=>[typeof page==='string'?page:'?',document.querySelector('#toast')?.textContent]));
            throw e;
        }
    } finally {await browser.close();}
}
run().catch(e=>{console.error(e.message.slice(0,200));process.exitCode=1;});
