// Run from docs/recovery/UI-UX. Reads only the approved local reference, never a user session.
const {chromium}=require('playwright/test');
const {join}=require('node:path');
const {readFileSync,writeFileSync}=require('node:fs');
const assert=require('node:assert/strict');

async function inspect(){
    const mapping = new Map();
    for(const line of readFileSync(join(__dirname,'audit.tsv'),'utf8').trim().split('\n').slice(1)){
        const fields=line.split('\t');
        for(const target of fields[5].split(',')) if(target.includes('/')) mapping.set(target,fields[0]);
    }
    assert.equal(mapping.size,317);
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM_BIN});
    try{
        const doc=await browser.newPage({viewport:{width:390,height:844}});
        await doc.route('**/*',r=>r.request().url()==='http://localhost/design.html' ?
            r.fulfill({path:join(__dirname,'YASB-Design-v3.html')}) : r.abort());
        await doc.goto('http://localhost/design.html#web/home');
        const rows=await doc.evaluate(mapping=>{
            const unique=items=>[...new Set(items.filter(Boolean))].sort().join(',')||'-';
            return mapping.map(([route,group])=>{
                newRole(...route.split('/'));
                const main=document.querySelector('main');
                if(!main || role+'/'+page!==(route==='web/power'?'web/services':route)) throw Error(route);
                const actions=[...main.querySelectorAll('[data-go]')].map(e=>e.dataset.go.split(':')[0]);
                const fields=[...main.querySelectorAll('input,select,textarea')].map(e=>
                    (e.id||e.getAttribute('name')||'_')+':'+e.type);
                return [group,route,role+'/'+page,unique(actions),unique(fields)].join('\t');
            });
        },[...mapping]);
        const output=['audit_id\troute\tcanonical\taction_keys\tfield_types',...rows].join('\n')+'\n';
        const path=join(__dirname,'controls.tsv');
        if(process.argv.includes('--write')) writeFileSync(path,output);
        else assert.equal(readFileSync(path,'utf8'),output,'Reference controls changed. Inspect the diff before accepting.');
        console.log(rows.length+' routes inspected');
    } finally {await browser.close();}
}
inspect().catch(e=>{console.error(e);process.exitCode=1;});
