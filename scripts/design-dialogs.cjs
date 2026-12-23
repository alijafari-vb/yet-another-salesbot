// Secondary views in the approved design. Only compile dialog shells, never fixture values.
const fs=require('node:fs');
const {join}=require('node:path');
const {extract,compile}=require('./design-layouts.cjs');
const cases={
    'admin/preview':'schedule',
    'dealer/tglogin':'tgcheck',
    'dealer/passkeys':'passkey',
    'web/tglogin':'tgcheck',
    'web/payg':'mtCustom mtExplain',
    'owner/transfer':'askTransfer',
    'admin/assign':'askTransfer',
    'owner/bank':'verify',
    'admin/access':'verify',
    'owner/caseMoney':'ledger3:0',
    'admin/caseMoney':'ledger3:0',
    'dealer/support':'demoChat supportWeb',
    'owner/batch':'oneQr',
    'admin/wholesaleDesk':'wcEntry:0',
    'owner/preview':'schedule',
    'dealer/services':'subFilter labelMulti exportMulti',
    'dealer/service':'rename3 other3 toggle3 rotate3 addon3 relocate userMove askRefund reserve3 quickNote',
    'dealer/methods':'pay3',
    'dealer/wallet':'ledger3:0',
    'web/sendWallet':'sendPreview',
    'web/security':'unlink passkey',
    'web/services':'subFilter labelMulti exportMulti',
    'web/service':'rename3 other3 toggle3 rotate3 addon3 relocate userMove askRefund reserve3 quickNote resetLink powerToggle',
    'web/methods':'pay3',
    'web/wallet':'ledger3:0',
    'web/agency':'rates3 wcAlert wcEntry:0',
    'web/guide':'supportWeb',
    'web/wholesale':'bulkAccept',
    'web/buy':'compare scheduleRenew',
    'web/loyalty':'reward',
    'owner/subOps':'admName admPause admLoc admGB admDays admLink admReserve admTransfer sendSub3',
    'owner/localPolicy':'preview3',
    'owner/customer':'direct3 clientOrders3 block3',
    'owner/adjust':'docPreview',
    'owner/receipt':'deny3',
    'owner/editor':'stopPlan',
    'owner/bulk':'bulkAccept',
    'owner/stockList':'stockOpen:0 assignStock:0',
    'owner/creditHub':'wcAlert wcEntry:0 rates3',
    'owner/payg':'mtCustom mtQueue mtExplain',
    'owner/expense':'biCheck biUndo:0',
    'owner/crm':'biPerson:0 biPreview',
    'owner/report':'biSale:0',
    'admin/adjust':'docPreview',
    'admin/receiptDesk':'deny3',
    'admin/subadmin':'sensitive renameAdmin scheduleRenew',
    'admin/audit':'cfgLog:0',
    'admin/subOps':'admName admPause admLoc admGB admDays admLink admReserve admTransfer sendSub3',
    'admin/mainReceipt':'rejectMain',
    'admin/realUser':'realBlock userDM direct3 clientOrders3 block3',
    'admin/person':'pickPay mPayInfo:0 voidDoc',
    'admin/mDetail':'reassignBook',
    'admin/cleanup':'cleanSave3',
    'admin/rules':'preview3 rollback3:0 policyTest',
    'admin/brandDesk':'previewCfg',
    'admin/fundPolicy':'wcSet wcRestore:0',
    'admin/payg':'mtCustom mtQueue mtExplain',
    'admin/meterRules':'mtSave',
    'admin/expense':'biCheck biUndo:0',
    'admin/crm':'biPerson:0 biPreview',
    'admin/mainReport':'biSale:0',
    'admin/agents':'reviewAgent',
    'admin/finance':'refundOK',
    'admin/queue':'lookup',
    'admin/mass':'massOK',
    'admin/payments':'gatewayTest',
    'admin/migration':'simulate',
    'admin/dash':'admMenu',
};
async function generateDialogs(){
    const data=await extract(cases);
    const {pages,fixtures}=compile(data);
    const file=join(__dirname,'../app/assets/v1.3.5/design-dialogs.json');
    const json=JSON.stringify(pages)+'\n';
    if(process.argv.includes('--write'))fs.writeFileSync(file,json);
    else if(fs.readFileSync(file,'utf8')!==json)throw Error('Stale secondary layouts');
    const example=process.argv.find(a=>a.startsWith('--example='));
    if(example){
        const key=example.split('=')[1];
        if(!fixtures[key])throw Error('Unknown secondary layout');
        console.log(JSON.stringify({fixtureOnly:true,dialog:key,...fixtures[key]},null,2));
    }else console.log(Object.keys(data).length,'secondary layouts');
    return {data,fixtures};
}
module.exports={generateDialogs};
if(require.main===module)generateDialogs().catch(e=>{console.error(e);process.exitCode=1;});
