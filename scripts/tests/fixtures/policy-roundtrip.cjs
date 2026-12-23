const { chromium, expect } = require('playwright/test');
const { readFileSync } = require('node:fs');

async function run() {
    const [base, admin, owner] = JSON.parse(readFileSync(0,'utf8'));
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM_BIN,args:['--no-proxy-server']});
    try {
        const open = async (proof,channel,workspace) => {
            const page = await browser.newPage({viewport:{width:390,height:844},isMobile:true});
            page.setDefaultTimeout(7500);
            await page.route('**/*',route=>new URL(route.request().url()).origin === new URL(base).origin
                ? route.continue() : route.abort());
            const params = new URLSearchParams({tgWebAppData:proof,tgWebAppPlatform:'weba',tgWebAppVersion:'8.0'});
            await page.goto(base+'/app/seller.php?channel='+channel+'&workspace='+workspace+'&legacy=1#'+params);
            return page.locator('#workspace3');
        };
        const central = await open(admin,'primary','admin%2Frules');
        const local = await open(owner,'seller','owner%2FlocalPolicy');
        const select = (root,key)=>root.locator('[name=set3_'+key+']');
        const fields = root=>root.locator('select[name^=set3_]');
        const switchTo = async scope=>{
            const button=central.locator('[data-scope="'+scope+'"]');
            await button.click();
            await expect(button).toHaveAttribute('aria-pressed','true');
        };
        const commit = async root=>{
            await root.locator('[data-intent=preview3]').click();
            const modal=root.locator('dialog[open]');
            await modal.locator('[data-confirm]').click();
            await expect(modal).toHaveCount(0);
        };
        const cycle = async (root,size)=>{
            await expect(fields(root)).toHaveCount(size);
            const original=await fields(root).evaluateAll(nodes=>nodes.map(el=>el.value));
            const toggled=original.map(v=>v==='off'?'on':'off');
            for(const choices of [toggled,original]){
                await fields(root).evaluateAll((nodes,values)=>nodes.forEach((el,i)=>{
                    el.value=values[i];
                    el.dispatchEvent(new Event('change',{bubbles:true}));
                }),choices);
                await commit(root);
                await expect.poll(()=>fields(root).evaluateAll(nodes=>nodes.map(el=>el.value))).toEqual(choices);
            }
        };
        await cycle(local,9);
        await cycle(central,17);
        await switchTo('shop:22');
        await select(central,'bulk').selectOption('off');
        await commit(central);
        await switchTo('shop:23');
        await expect(select(central,'bulk')).toHaveValue('inherit');
        await local.page().reload();
        await expect(fields(local)).toHaveCount(8);
        await expect(local.getByText('محدود در مرکز',{exact:true})).toBeVisible();
        if(process.env.YASB_LOCKED_SCREEN) await local.screenshot({path:process.env.YASB_LOCKED_SCREEN});
        await switchTo('shop:22');
        await expect(select(central,'bulk')).toHaveValue('off');
        await select(central,'bulk').selectOption('inherit');
        await commit(central);
        await local.page().reload();
        await expect(fields(local)).toHaveCount(9);
        await expect(select(local,'bulk')).toHaveValue('inherit');
    } finally { await browser.close(); }
}
run().catch(error=>{console.error(error);process.exitCode=1;});
