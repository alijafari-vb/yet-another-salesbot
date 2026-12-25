"""Generate the shared storefront assets and the isolated, fully interactive reference."""
from pathlib import Path
import sys
root = Path(__file__).resolve().parents[1]
src = (root / 'docs/recovery/UI-UX/YASB-Design-v3.html').read_text()
asset = root / 'app/assets/v1.3.5'
def emit(path, content):
    content = '\n'.join(line.rstrip() for line in content.split('\n'))
    if '--check' in sys.argv:
        assert path.read_text() == content, f'Stale design asset: {path.name}'
    else:
        path.write_text(content)
start = src[src.index("const start=location.hash"):src.index("</script>")]
preview = src.replace(start, "function openDesignRoute(){\n"+start+"}\nwindow.addEventListener('hashchange',openDesignRoute);\nopenDesignRoute();\n")
# Modal actions have no route of their own. Replay them in the isolated
# preview only, against its own fixture, never against a customer's records.
preview = preview.replace('openDesignRoute();\n</script>', '''openDesignRoute();
if (window !== window.top) {
    const action = new URLSearchParams(location.search).get('show');
    if (['rename3','toggle3','labelMulti','exportMulti','relocate','askRefund'].includes(action)) {
        if (action.endsWith('Multi')) {
            interact('select3');
            interact('markAll');
        }
        interact(action);
    }
}
</script>''')
emit(root / 'app/design-preview.html', preview)

# Vendor only the style sheet, icons, presentation functions and allowed customer
# views. Never run the prototype's simulated ledger, events or role switcher here.
import hashlib
assert hashlib.sha256(src.encode()).hexdigest() == 'b0b7a748b1a2c9c49af7941caad12830db1acf66a69849567d3a456a9a1eaf72', 'Review template boundaries before refreshing Design v3'
lines = src.splitlines()
def part(start, end=None):
    return '\n'.join(lines[start-1:end or start]) + '\n'
header = '/* Generated from YASB-Design-v3.html by scripts/design-v3.py */\n'
emit(asset / 'design.css', header + part(3,62) + '/*' + src.split('</script><!--',1)[1].split('-->')[0] + '*/\n')
js = header + part(67,71) + part(74,97).replace("store=()=>seller()?'سپهر':'فراز'", "store=()=>safe(designBrand.name || (seller()?'سپهر':'فراز'))")
js += part(99,103) + "let header='';\n" + part(105,106) + """
document.body.classList.toggle('sep',seller())
const content=designContent()
""" + part(108) + """
if(page==='buy'||page==='renew')summary3()
if($('#subs3'))drawSubs()
document.title=designBrand.name+' · '+getTitle()
}
"""
js += part(112) + part(116,126) + part(130) + part(149) + part(164,165) + part(184,188).replace('آخرین بررسی · ۱۴:۳۲ · ','') + '}}\n'
js += part(303,304) + part(318) + part(404) + part(407) + part(416,418) + part(678,722)
js += part(758) + part(760,762) + part(830,894) + part(901,908) + part(936,941)
js += 'function details3(s){switch(page){\n' + part(918,920).replace("'نمونهٔ اتصال · '+", "").replace("'نمونهٔ محاسبه و ریز دوره'","'محاسبه و ریز دوره'") + part(922).replace("row('CalendarDays','همراه · ۳ روز دیگر','تمدید پیش از پایان','detailSelf:1'),",'') + '}}\n'
js += part(1004,1007) + part(1011,1024) + part(1032,1040)
js += """function flow3(){
const d=memo3(), q=d.cart, r=d.active, x=r?.q, bank=safe(designInvoice?.transferCard)
switch(page){
""" + part(1050,1052) + part(1054,1057) + part(1063,1066) + part(1067,1076)
js = js.replace("سلام، آروین", "سلام، '+safe(user)+'").replace('fa(me().balance)', 'designBalance()')
js = js.replace('money(me().balance)', 'designBalance(true)')
js = js.replace("seller()?'سپهر · سارا امینی':'فراز · علی مرادی'", "safe(designInvoice.transferHolder||designBrand.name)")
js = js.replace('کارت آزمایشی · واریز نکنید','نام را در برنامه بانک تطبیق دهید.').replace("rpc('کپی نمونه','bank3'", "rpc('کپی شماره کارت','bank3'")
js = js.replace("+link('استفاده از رسید نمونه','samplePhoto','ReceiptText')", '').replace("+(r.state==='fresh'?link('لغو پیش از واریز','voidCard'):'')",'')
js = js.replace("+(['wait','check'].includes(r.state)?'<div class=prototype>'+b(r.channel==='کارت‌به‌کارت'?'نمونه · بررسی در نقش مدیر':'نمونه · دریافت نتیجه','inspect3','ArrowLeftRight','out slim')+'</div>':'')", "+link('استعلام دوباره','openReq:'+r.id,'RefreshCw')")
js = js.replace("'۱۵ دقیقه'",'designTime()').replace('دورهٔ تازه بلافاصله آغاز و حجم قبلی جایگزین می‌شود.', 'زمان به همان اشتراک اضافه می‌شود.')
js = js.replace("line('آخرین بررسی',s.stale?'دیروز':'همین حالا')","line('آخرین بررسی',safe(s.observed))")
js = js.replace("case 'guide':", "case 'install':return center('MonitorSmartphone','نصب '+store(),'از منوی مرورگر «افزودن به صفحهٔ اصلی» را بزن.',b('بازگشت به حساب','account'));case 'guide':")
js = js.replace("['purchase','renew','reserve'].includes(q.k)?", "q.g!=null&&['purchase','renew','reserve'].includes(q.k)?")
js = js.replace("s.gb/s.cap", "s.gb/(s.cap||1)")
js = js.replace("fa(s.gb)+' <span>", "fa(Math.round(s.gb*10)/10)+' <span>")
# Keep receipt submission available during an outage without exposing a destination.
upload = js.split("card('<h2>ارسال رسید")[1].splitlines()[0]
js += "function correction3(){return stack(note('دوباره واریز نکن. فقط رسید واریز قبلی را بفرست.','gold'),card('<h2>ارسال رسید" + upload.strip() + "}\n"
js = js.replace("+link('استفاده از رسید نمونه','samplePhoto','ReceiptText')",'')
js = js.replace("flag('deposit')&&flag('wallet')?b('شارژ'", "flag('deposit')?b('شارژ'")
# V1.06: remove sample identity/session data and dead session revocation from generated storefront UI.
security_old = "case 'security':return split(list(row('KeyRound','تغییر رمز','','change'),row('Send','تلگرام',linked?'متصل':'متصل نیست',linked?'unlink':'connect',pill(linked?'قطع اتصال':'اتصال',linked?'red':'sky')),row('Fingerprint','کلید عبور','ورود با دستگاه','passkeys')),card('<h2>نشست‌های فعال</h2>'+line('Chrome · ویندوز','این دستگاه')+row('Smartphone','موبایل','دیروز · ۲۱:۱۴','revoke',pill('خروج','red'))));"
security_new = "case 'security':return split(list(row('KeyRound','تغییر رمز','','change'),row('Send','تلگرام',linked?'متصل':'متصل نیست',linked?'unlink':'connect',pill(linked?'قطع اتصال':'اتصال',linked?'red':'sky')),row('Fingerprint','کلید عبور','ورود با دستگاه','passkeys')),card('<h2>نشست‌های فعال</h2>'+line('این دستگاه','نشست فعلی')));"
assert security_old in js, 'security snippet missing'
js = js.replace(security_old, security_new, 1)
account_old = "<span class=avatar>آ</span><div><h2>آروین راد</h2>"
account_new = "<span class=avatar>'+safe(Array.from(designUserName())[0]||'ح')+'</span><div><h2>'+safe(designUserName())+'</h2>"
assert account_old in js, 'account snippet missing'
js = js.replace(account_old, account_new, 1)
# V1.06: keep wallet card hidden when no wallet capability is advertised.
wallet_old = "function walletSmall(){\n let d=memo3()\n return card("
wallet_new = "function walletSmall(){\n if (serverFlags() && !flag('wallet') && !flag('deposit')) return ''\n let d=memo3()\n return card("
assert wallet_old in js, 'wallet snippet missing'
js = js.replace(wallet_old, wallet_new, 1)
# V1.06: server capability flags gate payment choices; invoice-specific checks stay separate.
pay_old = "if(!dep&&flag('wallet')&&flag('spend'))rows.push("
pay_new = "if(!dep&&flag('wallet')&&flag('spend')&&Number.isSafeInteger(designInvoice?.walletToman))rows.push("
assert pay_old in js, 'wallet pay snippet missing'
js = js.replace(pay_old, pay_new, 1)
online_old = "if(flag('online'))rows.push(row('Globe','کارت‌به‌کارت (تأیید فوری)','تطبیق خودکار واریز','gateway'))"
online_new = "if(flag('online')&&designInvoice?.paymentMethod!=='manual_card'&&designInvoice?.paymentInstructions)rows.push(row('Globe','کارت‌به‌کارت (تأیید فوری)','تطبیق خودکار واریز','gateway'))"
assert online_old in js, 'online pay snippet missing'
js = js.replace(online_old, online_new, 1)
# Customer empty states: zero-subscription home and no-plan catalog states stay explicit.
for _old_snippet, _new_snippet, _label in [
    ('''function home3(){
 let d=memo3(),s=me().subs.find(x=>!x.moved),others=me().subs.map((x,i)=>[x,i]).filter(([x])=>!x.moved&&x!==s).slice(0,2)
 let pending=d.receipts.find(x=>x.uid===0&&['wait','deny','check','fresh'].includes(x.state)),latest=d.last||pending
 return stack(pair('<div><h1>سلام، '+safe(user)+'</h1><small>'+store()+' · '+fa(me().subs.filter(x=>!x.moved&&!x.pause&&!x.stale&&x.days>0&&x.gb>0).length)+' اشتراک فعال</small></div>',b('خرید اشتراک','buy','Plus','slim')),split(stack(s?landscape(s,true):'',section('اشتراک‌های دیگر',link('همه','services','ChevronLeft')),'<div class="homegrid">'+others.map(([x,i])=>tinySub(x,i,true)).join('')+'</div>'),stack(walletSmall(),section('پیگیری',link('سوابق','history','ChevronLeft')),list(...[...new Set([pending,latest])].filter(Boolean).map(r=>reqRow(r))),section('دسترسی سریع'),list(row('BookOpen','راهنمای اتصال','','guide'),row('Headphones','پشتیبانی','',seller()?'support':'ticket'),flag('trial')&&!d.trial&&d.localTest?row('Gift','تست رایگان','۲۴ ساعت','trial'):'',!seller()?row('Store','نمایندگی من','خرید و مدیریت عمده','agency'):''))))
}''', '''function home3(){
 let d=memo3(),subs=me().subs.filter(x=>!x.moved),s=subs.find(x=>!x.moved),others=subs.map((x,i)=>[x,i]).filter(([x])=>!x.moved&&x!==s).slice(0,2)
 let pending=d.receipts.find(x=>x.uid===0&&['wait','deny','check','fresh'].includes(x.state)),latest=d.last||pending
 const empty=!subs.length?'<section class="card stack center"><h2>هنوز اشتراکی ندارید</h2><p class=muted>برای شروع، یک پلن از فروشگاه انتخاب کنید یا اگر قبلاً واریز کرده‌اید رسید را بفرستید.</p>'+b('خرید اشتراک','buy','Plus')+'</section>':''
 const track=[...new Set([pending,latest])].filter(Boolean)
 return stack(pair('<div><h1>سلام، '+safe(user)+'</h1><small>'+store()+' · '+fa(subs.filter(x=>!x.pause&&!x.stale&&x.days>0&&x.gb>0).length)+' اشتراک فعال</small></div>',b('خرید اشتراک','buy','Plus','slim')),split(stack(empty||(s?landscape(s,true):''),others.length?section('اشتراک‌های دیگر',link('همه','services','ChevronLeft')):'','<div class="homegrid">'+others.map(([x,i])=>tinySub(x,i,true)).join('')+'</div>'),stack(walletSmall(),section('پیگیری',link('سوابق','history','ChevronLeft')),track.length?list(...track.map(r=>reqRow(r))):note('سفارش یا واریزی در انتظار پیگیری نیست.','sky'),section('دسترسی سریع'),list(row('BookOpen','راهنمای اتصال','','guide'),row('Headphones','پشتیبانی','',seller()?'support':'ticket'),flag('trial')&&!d.trial&&d.localTest?row('Gift','تست رایگان','۲۴ ساعت','trial'):'',!seller()?row('Store','نمایندگی من','خرید و مدیریت عمده','agency'):''))))
}''', 'home3'),
    ('''function buy3(){
 const d=memo3(),renewing=page==='renew',p=showPlans()
 if(!p.length||d.saleMode===2||d.saleMode===1&&!renewing||seller()&&subWeb()&&!flag('web')||me().block)return center('Pause','فروش تازه متوقف است','سوابق قبلی در دسترس است.',b('سوابق','history'))
 if(!p.includes(plan))plan=p[0]
 if(!p.some(i=>f===0||(plans()[i][1]===30)===(f===1)))f=0
 const vis=p.filter(i=>!f||(plans()[i][1]===30)===(f===1))
 if(!vis.includes(plan))plan=vis[0]
 return split(stack(renewing?note((delay3?'رزرو برای ':'تمدید ')+safe(picked().name)+' · '+timeLeft(picked())):'',pair('<h2>انتخاب پلن</h2>',tabs(['همه','۳۰ روزه','سایر'],f,'planGroup')),'<div class="grid pgrid">'+vis.map(i=>{
 let [g,dd,v]=plans()[i];return '<button class="card plan p3 '+(plan===i?'sel':'')+'" aria-pressed="'+(plan===i)+'" data-go="choosePlan:'+i+'">'+pair('<span class="ic">'+ic(['Wind','Zap','Orbit','Rocket'][i%4])+'</span>','<span class=check>'+(plan===i?ic('Check'):'')+'</span>')+'<h2>'+dataSize(g)+'</h2><small>'+fa(dd)+' روزه</small><div class=cost3>'+money(v)+'</div></button>'}).join('')+'</div>'),card((renewing?line('اشتراک',safe(picked().name))+line('شروع',delay3?'پس از پایان دوره':'بلافاصله'):field('نام اشتراک · اختیاری','label',name3,'text','maxlength=38 placeholder="مثلاً لپ‌تاپ"')+(flag('bulk')?pair('<b>تعداد</b>','<div class=stepper>'+ib('Plus','plus3','افزایش تعداد')+'<input aria-label="تعداد" inputmode=numeric id=qty3 value="'+fa(qty3)+'">'+ib('Minus','minus3','کاهش تعداد')+'</div>'):''))+'<div id=summary3></div>'+b('ادامه','toQuote','ArrowLeft')+(renewing?'':link('مشاهدهٔ اشتراک‌ها','services'))))
}''', '''function buy3(){
 const d=memo3(),renewing=page==='renew',p=showPlans()
 if(!p.length)return center('Package','پلنی برای فروش فعال نیست','فروشگاه هنوز پلن قابل خریدی ثبت نکرده است. اگر قبلاً خرید کرده‌اید سوابق در دسترس است.',b('سوابق','history'))
 if(d.saleMode===2||d.saleMode===1&&!renewing||seller()&&subWeb()&&!flag('web')||me().block)return center('Pause','خرید متوقف است','سوابق قبلی در دسترس است؛ فروش تازه در حال حاضر فعال نیست.',b('سوابق','history'))
 if(!p.includes(plan))plan=p[0]
 if(!p.some(i=>f===0||(plans()[i][1]===30)===(f===1)))f=0
 const vis=p.filter(i=>!f||(plans()[i][1]===30)===(f===1))
 if(!vis.includes(plan))plan=vis[0]
 return split(stack(renewing?note((delay3?'رزرو برای ':'تمدید ')+safe(picked().name)+' · '+timeLeft(picked())):'',pair('<h2>انتخاب پلن</h2>',tabs(['همه','۳۰ روزه','سایر'],f,'planGroup')),'<div class="grid pgrid">'+vis.map(i=>{
 let [g,dd,v]=plans()[i];return '<button class="card plan p3 '+(plan===i?'sel':'')+'" aria-pressed="'+(plan===i)+'" data-go="choosePlan:'+i+'">'+pair('<span class="ic">'+ic(['Wind','Zap','Orbit','Rocket'][i%4])+'</span>','<span class=check>'+(plan===i?ic('Check'):'')+'</span>')+'<h2>'+dataSize(g)+'</h2><small>'+fa(dd)+' روزه</small><div class=cost3>'+money(v)+'</div></button>'}).join('')+'</div>'),card((renewing?line('اشتراک',safe(picked().name))+line('شروع',delay3?'پس از پایان دوره':'بلافاصله'):field('نام اشتراک · اختیاری','label',name3,'text','maxlength=38 placeholder="مثلاً لپ‌تاپ"')+(flag('bulk')?pair('<b>تعداد</b>','<div class=stepper>'+ib('Plus','plus3','افزایش تعداد')+'<input aria-label="تعداد" inputmode=numeric id=qty3 value="'+fa(qty3)+'">'+ib('Minus','minus3','کاهش تعداد')+'</div>'):''))+'<div id=summary3></div>'+b('ادامه','toQuote','ArrowLeft')+(renewing?'':link('مشاهدهٔ اشتراک‌ها','services'))))
}''', 'buy3'),
]:
    assert _old_snippet in js, f'{_label} snippet missing'
    js = js.replace(_old_snippet, _new_snippet, 1)
emit(asset / 'design-views.js', js)
