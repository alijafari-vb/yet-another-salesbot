const fs=require('node:fs');
const {join}=require('node:path');
const {extract,compile}=require('./design-layouts.cjs');
const extras=[
    'admin/adjust','admin/preview','owner/prefs','owner/receiptDesk','owner/tenantPreview',
    'dealer/config','dealer/gateStop','dealer/guide','dealer/prefs','dealer/qr',
    'dealer/reset','dealer/security','dealer/tglogin','dealer/trial',
    'dealer/newpass','dealer/change','dealer/passkeys','dealer/connect','dealer/groupRenew'
];
async function generateStates(){
    const data=await extract(null,extras);
    const {pages,fixtures}=compile(data);
    const file=join(__dirname,'../app/assets/v1.3.5/design-states.json');
    const json=JSON.stringify(pages)+'\n';
    if(process.argv.includes('--write'))fs.writeFileSync(file,json);
    else if(fs.readFileSync(file,'utf8')!==json)throw Error('Stale secondary states');
    const example=process.argv.find(a=>a.startsWith('--example='));
    if(example){
        const key=example.split('=')[1];
        if(!fixtures[key])throw Error('Unknown secondary state');
        const [route,variant]=key.split('#');
        console.log(JSON.stringify({fixtureOnly:true,layout:'v32',route,variant,...fixtures[key]},null,2));
    }else console.log(Object.keys(data).length,'secondary states');
    return {data,fixtures};
}
module.exports={generateStates,extras};
if(require.main===module)generateStates().catch(e=>{console.error(e);process.exitCode=1;});
