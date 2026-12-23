// The standalone specimen has synthetic data. This does not certify the authenticated storefront.
const assert = require('node:assert/strict');
const { chromium } = require('playwright/test');
const { join } = require('node:path');
const { createHash } = require('node:crypto');

const root = join(__dirname, '../..');
const origin = 'http://localhost/';
const design = 'YASB-Design-v3.html';
const architecture = 'YASB-Architecture-v3.html';
const preview = 'design-preview.html';
const assets = new Map([
    [origin + design, join(root, 'docs/recovery/UI-UX', design)],
    [origin + architecture, join(root, 'docs/recovery/UI-UX', architecture)],
    [origin + preview, join(root, 'app', preview)],
]);
const digest = value => createHash('sha256').update(value).digest('hex');

async function run() {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });
    try {
        const context = await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 1 });
        const errors = [];
        context.on('weberror', err => errors.push(err.error().message));
        await context.route('**/*', route => {
            const path = assets.get(route.request().url().split('#')[0]);
            if (path) return route.fulfill({ path });
            errors.push('Unexpected request: ' + route.request().url());
            return route.abort();
        });
        const [reference, specimen] = await Promise.all([context.newPage(), context.newPage()]);
        await reference.goto(origin + architecture);
        const routes = await reference.evaluate(() => [...new Set([...document.links]
            .filter(link => link.href.includes('YASB-Design-v3.html#')).map(link => link.hash.slice(1)))]);
        assert.equal(routes.length, 317);
        await Promise.all([reference.goto(origin + design + '#web/login'), specimen.goto(origin + preview + '#web/login')]);
        for (const [width,dark] of [[320,false],[390,true],[768,false],[1440,true]]) {
          await Promise.all([reference,specimen].map(async doc=>{
            await doc.setViewportSize({width,height:844});
            await doc.evaluate(async dark=>{
              if(document.body.classList.contains('dark')!==dark) document.querySelector('.lab [data-go="theme"]').click();
              await document.fonts.ready;
              const css=document.createElement('style');css.innerText='*{transition:none!important;animation:none!important}';document.head.append(css)
            },dark)
          }));
          let count=0;
          for (const route of routes) {
            await Promise.all([reference,specimen].map(doc=>doc.evaluate(route=>{
              const [role,page]=route.split('/');newRole(role,page);window.scrollTo(0,0);
            },route)));
            const [a,b]=await Promise.all([reference,specimen].map(doc=>doc.evaluate(dark=>{
                if(document.body.classList.contains('dark')!==dark) throw Error('theme');
                const nodes=[...document.querySelectorAll('#app :is(main,h1,h2,input,textarea,button,select,form,.card,.row,nav)')];
                return [document.documentElement.scrollWidth,nodes.map(e=>{
                  const box=e.getBoundingClientRect(),s=getComputedStyle(e);
                  return [box.x,box.y,box.width,box.height,s.color,s.backgroundColor,s.fontSize,s.borderRadius,s.display].join(',')
                }).join(';')]
            },dark)));
            assert.ok(Math.max(a[0],b[0])<=width+1,route+' overflow at '+width);
            assert.equal(digest(a[1]),digest(b[1]),route+' layout mismatch at '+width);
            count++;
          }
          console.log('matched',width,dark,count);
        }
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
