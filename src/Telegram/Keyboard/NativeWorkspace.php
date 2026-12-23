<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Keyboard;

use InvalidArgumentException;
use LengthException;

/**
 * Stateless Telegram presentation for the shared YASB 3.2 journeys.
 * The caller resolves the actor, scopes the data and issues opaque tokens.
 * No update handling, authorization, settlement or network calls belong here.
 */
final class NativeWorkspace
{
    private const SCREENS = [
        'adminBot/caseSubs' => ['اشتراک‌های مشتری', 'caseSelect realUser', 'caseQ'],
        'adminBot/chatAdmin' => ['مدیریت اصلی', 'inbox persons users subs shopOrders paymentLog providers finance tickets configAdmin @mainBot @admin', ''],
        'adminBot/configAdmin' => ['تنظیمات مدیریت', 'rules inbox salesOptions brandDesk fileRules cash payments notificationDesk antiSpam segments discountDesk stockDesk ticketDesk registry access cleanup deploy migration salesReady mainReport logPrefs capabilities coverage ai audit', 'search'],
        'adminBot/finance' => ['گزارش مالی', 'refund queue paymentLog payments', ''],
        'adminBot/inbox' => ['صف واریزها', 'inb3 auditReq shopOrders', ''],
        'adminBot/mSubs' => ['اشتراک‌های دستی', 'sort openRow pg attachOld persons', 'dirFilter dirQuery'],
        'adminBot/mainReceipt' => ['بررسی رسید اصلی', 'approveMain rejectMain', 'bankSeen mainRef'],
        'adminBot/manual' => ['ثبت فروش دستی', 'newPerson manualOK persons', 'due mDays mGB mSum mTitle mWay mWho received'],
        'adminBot/manualOrders' => ['سفارش‌های دستی', 'sort openRow pg manual persons', 'dirFilter dirQuery'],
        'adminBot/paymentLog' => ['پرداخت‌ها', 'sort openRow pg waitingList mainReceipt', 'dirFilter dirQuery'],
        'adminBot/persons' => ['دفتر فروش دستی', 'manual sort openRow pg newPerson manualOrders mSubs', 'dirFilter dirQuery'],
        'adminBot/providers' => ['پنل‌ها و سرورها', 'health coverage deploy capacity', ''],
        'adminBot/realUser' => ['حساب کاربر', 'caseSubs caseMoney walletEdit userDM saveAdminMemo userSubs userOrders tickets cardUser realBlock returnUsers', 'adminMemo'],
        'adminBot/rules' => ['سیاست فروشگاه‌ها', 'scope3 preview3 tenantPreview policyLog manageWeb entry3', 'channel3 limit3 set3_bulk set3_card set3_changes set3_channel set3_crypto set3_deposit set3_extra set3_online set3_pause set3_phone set3_reserve set3_rotate set3_spend set3_transfer set3_trial set3_wallet set3_web'],
        'adminBot/shopOrders' => ['سفارش‌های فروشگاه', 'sort openRow pg waitingList paymentLog', 'dirFilter dirQuery'],
        'adminBot/subOps' => ['مدیریت اشتراک', 'inspectSub sendSub3 admName admDays admGB admLoc admPause admLink admTransfer admReserve providerReview cleanup caseSubs', ''],
        'adminBot/subs' => ['همهٔ اشتراک‌ها', 'sort openRow pg mass providerFilter', 'dirFilter dirQuery'],
        'adminBot/tickets' => ['تیکت‌های پشتیبانی', 'response', ''],
        'adminBot/users' => ['کاربران فروشگاه', 'sort openRow pg giftBatch campaign segments forward', 'dirFilter dirQuery'],
        'mainBot/account' => ['حساب من', 'connect wallet charge history prefs security ticket agency @admin redeem referral loyalty sendWallet guide install logout3 meterBill', ''],
        'mainBot/agency' => ['نمایندگی من', 'agency wcNew wholesale wcAlert payg rates3 power @ownerBot setup ticket wcEntry', ''],
        'mainBot/agencyFund' => ['شارژ حساب نمایندگی', 'wcAmount wcMethod wcCreate agency', 'wAmount'],
        'mainBot/card' => ['کارت‌به‌کارت (تأیید دستی)', 'amount3 bank3 send3 late3 voidCard', 'photo3'],
        'mainBot/charge' => ['شارژ کیف پول', 'sum3 toCharge3', 'sum'],
        'mainBot/chat' => ['خانه', 'buy services wallet account guide support trial history agency @mini', ''],
        'mainBot/chatBuy' => ['خرید اشتراک', 'planGroup choosePlan plus3 minus3 toQuote services', 'label qty3'],
        'mainBot/chatCard' => ['پیگیری کارت‌به‌کارت', 'history inspect3 refresh', ''],
        'mainBot/chatDone' => ['نتیجهٔ سفارش', 'service refresh', ''],
        'mainBot/chatPay' => ['پیش‌فاکتور', 'applyPromo methods3', 'code'],
        'mainBot/chatService' => ['اشتراک‌ها', 'subFilter density state3 select3 kind3 detailSelf copyItem primarySub more3', 'q3'],
        'mainBot/chatWait' => ['پیگیری سفارش', 'history inspect3 refresh', ''],
        'mainBot/crypto' => ['پرداخت رمزارزی', 'filter refresh', ''],
        'mainBot/delivery' => ['تحویل اشتراک', 'service refresh', ''],
        'mainBot/fundStatus' => ['پیگیری شارژ نمایندگی', 'wcNew refresh', ''],
        'mainBot/gate' => ['عضویت در کانال', 'channel checkGate gateStop', ''],
        'mainBot/gateway' => ['کارت‌به‌کارت (تأیید فوری)', 'refresh', ''],
        'mainBot/history' => ['سفارش‌ها و شارژها', 'filter openReq', ''],
        'mainBot/meterBill' => ['صورتحساب مصرف', 'support account', ''],
        'mainBot/methods' => ['روش پرداخت', 'pay3 card3 gateway crypto', ''],
        'mainBot/payg' => ['مصرف و هزینهٔ نمایندگی', 'agency mtCase mtCustom mtExplain', ''],
        'mainBot/phone' => ['تأیید شماره', 'gateStop', ''],
        'mainBot/review' => ['پیگیری واریز', 'history inspect3 refresh', ''],
        'mainBot/services' => ['اشتراک‌ها', 'subFilter density state3 select3 kind3 detailSelf copyItem primarySub more3', 'q3'],
        'mainBot/wallet' => ['کیف پول من', 'charge history support ledger3', ''],
        'ownerBot/agencyFund' => ['شارژ حساب نمایندگی', 'wcAmount wcMethod wcCreate creditHub', 'wAmount'],
        'ownerBot/caseSubs' => ['اشتراک‌های مشتری', 'caseSelect customer', 'caseQ'],
        'ownerBot/chat' => ['مدیریت فروشگاه', 'creditHub wcNew @owner inbox people chatPlan bulk view', ''],
        'ownerBot/chatBulk' => ['دریافت ادمین', 'creditHub bulkAccept', 'bulkPlan count3 root3'],
        'ownerBot/chatPlan' => ['پلن‌های فروشگاه', 'create edit', ''],
        'ownerBot/chatReceipt' => ['بررسی رسید مشتری', 'approve3 deny3 hold3', 'checked ref'],
        'ownerBot/creditHub' => ['اعتبار نمایندگی', 'creditHub wcNew bulk wcAlert payg rates3 stockList wcEntry', ''],
        'ownerBot/customer' => ['پروندهٔ مشتری', 'memoSave3 caseSubs caseMoney clientOrders3 direct3 block3', 'memo3'],
        'ownerBot/fundStatus' => ['پیگیری شارژ نمایندگی', 'wcNew refresh', ''],
        'ownerBot/inbox' => ['صف واریزها', 'inb3 auditReq partial stockList', ''],
        'ownerBot/payg' => ['مصرف و هزینهٔ نمایندگی', 'creditHub mtCase mtCustom mtExplain', ''],
        'ownerBot/people' => ['مشتریان فروشگاه', 'peopleFilter person3 @owner', 'gfinder'],
        'ownerBot/subOps' => ['مدیریت اشتراک', 'inspectSub sendSub3 admName admDays admGB admLoc admPause admLink admTransfer admReserve caseSubs', ''],
        'sellerBot/account' => ['حساب من', 'connect wallet charge history prefs security support guide install logout3 meterBill', ''],
        'sellerBot/card' => ['کارت‌به‌کارت (تأیید دستی)', 'amount3 bank3 send3 late3 voidCard', 'photo3'],
        'sellerBot/charge' => ['شارژ کیف پول', 'sum3 toCharge3', 'sum'],
        'sellerBot/chat' => ['خانه', 'buy services wallet account guide support trial history @shop', ''],
        'sellerBot/chatBuy' => ['خرید اشتراک', 'planGroup choosePlan plus3 minus3 toQuote services', 'label qty3'],
        'sellerBot/chatCard' => ['پیگیری کارت‌به‌کارت', 'history inspect3 refresh', ''],
        'sellerBot/chatDone' => ['نتیجهٔ سفارش', 'service refresh', ''],
        'sellerBot/chatPay' => ['پیش‌فاکتور', 'applyPromo methods3', 'code'],
        'sellerBot/chatService' => ['اشتراک‌ها', 'subFilter density state3 select3 detailSelf copyItem primarySub more3', 'q3'],
        'sellerBot/chatWait' => ['پیگیری سفارش', 'history inspect3 refresh', ''],
        'sellerBot/crypto' => ['روش در دسترس نیست', '', ''],
        'sellerBot/delivery' => ['تحویل اشتراک', 'service refresh', ''],
        'sellerBot/gateway' => ['روش در دسترس نیست', '', ''],
        'sellerBot/history' => ['سفارش‌ها و شارژها', 'filter openReq', ''],
        'sellerBot/meterBill' => ['صورتحساب مصرف', 'support account', ''],
        'sellerBot/methods' => ['روش پرداخت', 'gap3 card3', ''],
        'sellerBot/review' => ['پیگیری واریز', 'history inspect3 refresh', ''],
        'sellerBot/services' => ['اشتراک‌ها', 'subFilter density state3 select3 detailSelf copyItem primarySub more3', 'q3'],
        'sellerBot/wallet' => ['کیف پول من', 'charge history support ledger3', ''],
    ];

    private const LABELS = [
        '@admin' => 'مدیریت فروشگاه',
        '@mainBot' => 'بازگشت به بات',
        '@mini' => 'ورود به فروشگاه',
        '@owner' => 'آمار و گزارش',
        '@ownerBot' => 'مدیریت فروشگاه',
        '@shop' => 'ورود به فروشگاه',
        'access' => 'اپراتورها و مجوزها',
        'account' => 'حساب',
        'admDays' => 'تمدید و جبران',
        'admGB' => 'تغییر حجم',
        'admLink' => 'تعویض لینک',
        'admLoc' => 'تغییر موقعیت',
        'admName' => 'ویرایش نام',
        'admPause' => 'تغییر وضعیت',
        'admReserve' => 'رزرو تمدید',
        'admTransfer' => 'انتقال مالکیت',
        'agency' => 'نمایندگی من',
        'ai' => 'دستیار',
        'amount3' => 'کپی مبلغ',
        'antiSpam' => 'محدودیت و ضداسپم',
        'applyPromo' => 'اعمال کد',
        'approve3' => 'تأیید واریز',
        'approveMain' => 'تأیید وصول',
        'attachOld' => 'افزودن اشتراک قبلی',
        'audit' => 'رویدادها',
        'auditReq' => 'مشاهدهٔ واریز',
        'back' => 'بازگشت',
        'bank3' => 'شماره کارت',
        'block3' => 'مسدود کردن',
        'brandDesk' => 'چیدمان و برند',
        'bulk' => 'دریافت ادمین',
        'bulkAccept' => 'بازبینی دریافت',
        'buy' => 'خرید اشتراک',
        'campaign' => 'پیام گروهی',
        'cancel' => 'انصراف',
        'capabilities' => 'فهرست قابلیت‌ها',
        'capacity' => 'ظرفیت و رزرو',
        'card3' => 'کارت‌به‌کارت (تأیید دستی)',
        'cardUser' => 'مجوز کارت‌به‌کارت',
        'caseMoney' => 'گردش کیف پول',
        'caseSelect' => 'انتخاب اشتراک',
        'caseSubs' => 'اشتراک‌های مشتری',
        'cash' => 'کارت‌ها و سقف',
        'channel' => 'عضویت در کانال',
        'charge' => 'شارژ کیف پول',
        'chat' => 'خانهٔ بات',
        'chatAdmin' => 'خانهٔ بات',
        'chatPlan' => 'پلن‌ها',
        'checkGate' => 'بررسی عضویت',
        'choosePlan' => 'انتخاب پلن',
        'cleanup' => 'حذف خودکار',
        'clientOrders3' => 'سفارش‌ها و واریزها',
        'configAdmin' => 'تنظیمات ربات',
        'confirm' => 'تأیید نهایی',
        'connect' => 'اتصال به تلگرام',
        'copyItem' => 'لینک اشتراک',
        'coverage' => 'پوشش اتصال‌ها',
        'create' => 'ساخت پلن',
        'creditHub' => 'اعتبار نمایندگی',
        'crypto' => 'رمزارز',
        'customer' => 'پروندهٔ مشتری',
        'density' => 'نمای فشرده',
        'deny3' => 'درخواست اصلاح',
        'deploy' => 'ارتباط و استقرار',
        'detailSelf' => 'جزئیات اشتراک',
        'direct3' => 'پیام اختصاصی',
        'discountDesk' => 'رشد و اعتبار',
        'edit' => 'ویرایش پلن',
        'entry3' => 'بررسی ورود',
        'fileRules' => 'تحویل و فایل',
        'filter' => 'پالایش',
        'finance' => 'گزارش مالی',
        'forward' => 'جست‌وجو با پیام',
        'gap3' => 'پرداخت از کیف پول',
        'gateStop' => 'راهنمای ورود',
        'gateway' => 'کارت‌به‌کارت (تأیید فوری)',
        'giftBatch' => 'شارژ همگانی',
        'guide' => 'راهنمای اتصال',
        'health' => 'سلامت پنل‌ها',
        'history' => 'سفارش‌ها و شارژها',
        'hold3' => 'بررسی بیشتر',
        'inb3' => 'وضعیت واریز',
        'inbox' => 'صف واریزها',
        'inspect3' => 'پیگیری نتیجه',
        'inspectSub' => 'استعلام',
        'install' => 'نصب فروشگاه',
        'kind3' => 'نوع اشتراک',
        'late3' => 'پس از مهلت واریز کردم',
        'ledger3' => 'گردش کیف پول',
        'logPrefs' => 'تاریخچهٔ تنظیمات',
        'logout3' => 'خروج',
        'loyalty' => 'باشگاه مشتریان',
        'mSubs' => 'اشتراک‌ها',
        'mainReceipt' => 'تطبیق واریز',
        'mainReport' => 'گزارش فروشگاه',
        'manageWeb' => 'مدیریت انتشار',
        'manual' => 'فروش تازه',
        'manualOK' => 'بازبینی فروش',
        'manualOrders' => 'سفارش‌های دستی',
        'mass' => 'حجم و زمان گروهی',
        'memoSave3' => 'ذخیرهٔ یادداشت',
        'meterBill' => 'صورتحساب مصرف',
        'methods3' => 'ادامه تا پرداخت',
        'migration' => 'نسخه و بازیابی',
        'minus3' => 'کاهش تعداد',
        'more3' => 'نمایش بیشتر',
        'mtCase' => 'مبنای مصرف',
        'mtCustom' => 'مصرف دلخواه',
        'mtExplain' => 'مشاهدهٔ مبنای محاسبه',
        'newPerson' => 'شخص جدید',
        'notificationDesk' => 'اعلان و زمان‌بندی',
        'openReq' => 'مشاهدهٔ سفارش',
        'openRow' => 'مشاهده',
        'partial' => 'تحویل ناقص',
        'pay3' => 'پرداخت از کیف پول',
        'payg' => 'مصرف و هزینه',
        'paymentLog' => 'پرداخت‌ها',
        'payments' => 'روش‌های پرداخت',
        'people' => 'مشتریان',
        'peopleFilter' => 'وضعیت مشتری',
        'person3' => 'پروندهٔ مشتری',
        'persons' => 'دفتر فروش دستی',
        'pg' => 'تغییر صفحه',
        'planGroup' => 'مدت پلن',
        'plus3' => 'افزایش تعداد',
        'policyLog' => 'تاریخچه و بازگردانی',
        'power' => 'اشتراک‌های عمده',
        'prefs' => 'اعلان‌ها و ترجیحات',
        'preview3' => 'بازبینی تغییرات',
        'primarySub' => 'مدیریت اشتراک',
        'providerFilter' => 'پالایش پنل',
        'providerReview' => 'مغایرت پنل',
        'providers' => 'پنل‌ها و سرورها',
        'queue' => 'مغایرت‌ها',
        'rates3' => 'تعرفه‌های من',
        'realBlock' => 'مسدود کردن',
        'realUser' => 'پروندهٔ مشتری',
        'redeem' => 'کد هدیه',
        'referral' => 'دعوت دوستان',
        'refresh' => 'پیگیری نتیجه',
        'refund' => 'بررسی استرداد',
        'registry' => 'فروشگاه‌ها و ربات‌ها',
        'rejectMain' => 'رد با دلیل',
        'response' => 'پاسخ به تیکت',
        'retry' => 'تلاش دوباره',
        'returnUsers' => 'بازگشت به فهرست',
        'rules' => 'سیاست فروشگاه‌ها',
        'salesOptions' => 'قواعد فروش',
        'salesReady' => 'آمادگی فروش',
        'saveAdminMemo' => 'ذخیرهٔ یادداشت',
        'scope3' => 'محدوده',
        'security' => 'امنیت و نشست‌ها',
        'segments' => 'گروه‌های کاربری',
        'select3' => 'انتخاب',
        'send3' => 'ارسال برای بررسی',
        'sendSub3' => 'ارسال مجدد',
        'sendWallet' => 'انتقال اعتبار',
        'service' => 'مشاهدهٔ اشتراک',
        'services' => 'اشتراک‌ها',
        'setup' => 'اتصال فروشگاه',
        'shopOrders' => 'سفارش‌ها',
        'sort' => 'مرتب‌سازی',
        'state3' => 'وضعیت اشتراک',
        'stockDesk' => 'منابع و ظرفیت',
        'stockList' => 'دریافت‌های ادمین',
        'subFilter' => 'فیلتر و ترتیب',
        'subs' => 'اشتراک‌ها',
        'sum3' => 'انتخاب مبلغ',
        'support' => 'پشتیبانی',
        'tenantPreview' => 'شرایط و محدودیت‌ها',
        'ticket' => 'پشتیبانی اصلی',
        'ticketDesk' => 'تنظیمات پشتیبانی',
        'tickets' => 'تیکت‌ها',
        'toCharge3' => 'انتخاب روش پرداخت',
        'toQuote' => 'پیش‌فاکتور',
        'trial' => 'تست رایگان',
        'userDM' => 'پیام',
        'userOrders' => 'سفارش‌ها و پرداخت‌ها',
        'userSubs' => 'اشتراک‌های کاربر',
        'users' => 'کاربران',
        'view' => 'دید مشتری',
        'voidCard' => 'لغو پیش از واریز',
        'waitingList' => 'رسیدهای منتظر',
        'wallet' => 'کیف پول',
        'walletEdit' => 'اصلاح موجودی',
        'wcAlert' => 'هشدار موجودی',
        'wcAmount' => 'انتخاب مبلغ',
        'wcCreate' => 'بازبینی شارژ',
        'wcEntry' => 'گردش اعتبار',
        'wcMethod' => 'روش پرداخت',
        'wcNew' => 'شارژ حساب نمایندگی',
        'wholesale' => 'خرید عمده',
    ];

    private const INPUTS = [
        'adminMemo' => 'یادداشت مدیر',
        'bankSeen' => 'تطبیق با گردش بانکی',
        'bulkPlan' => 'پلن عمده',
        'caseQ' => 'جست‌وجوی اشتراک',
        'channel3' => 'کانال عضویت',
        'checked' => 'بررسی واریز بانکی',
        'code' => 'کد تخفیف',
        'count3' => 'تعداد اشتراک',
        'dirFilter' => 'فیلتر',
        'dirQuery' => 'جست‌وجو',
        'due' => 'سررسید',
        'gfinder' => 'جست‌وجوی مشتری، سفارش یا اشتراک',
        'label' => 'نام اشتراک (اختیاری)',
        'limit3' => 'سقف روزانه',
        'mDays' => 'مدت (روز)',
        'mGB' => 'حجم (گیگابایت)',
        'mSum' => 'مبلغ فروش (تومان)',
        'mTitle' => 'نام اشتراک',
        'mWay' => 'شیوهٔ تسویه',
        'mWho' => 'شخص دفتر دستی',
        'mainRef' => 'مرجع بانکی',
        'memo3' => 'یادداشت مشتری',
        'photo3' => 'تصویر رسید',
        'q3' => 'جست‌وجوی اشتراک',
        'qty3' => 'تعداد اشتراک',
        'received' => 'مبلغ وصول‌شده (تومان)',
        'ref' => 'شناسهٔ واریز',
        'root3' => 'پیشوند نام',
        'search' => 'جست‌وجوی تنظیمات',
        'set3_bulk' => 'خرید گروهی',
        'set3_card' => 'کارت‌به‌کارت',
        'set3_changes' => 'تغییر اشتراک',
        'set3_channel' => 'عضویت اجباری',
        'set3_crypto' => 'رمزارز',
        'set3_deposit' => 'شارژ کیف پول',
        'set3_extra' => 'افزایش حجم',
        'set3_online' => 'درگاه بانکی',
        'set3_pause' => 'توقف اشتراک',
        'set3_phone' => 'تأیید شماره',
        'set3_reserve' => 'رزرو تمدید',
        'set3_rotate' => 'تعویض لینک',
        'set3_spend' => 'پرداخت از کیف پول',
        'set3_transfer' => 'انتقال',
        'set3_trial' => 'اشتراک آزمایشی',
        'set3_wallet' => 'کیف پول',
        'set3_web' => 'فروشگاه وب',
        'sum' => 'مبلغ شارژ (تومان)',
        'wAmount' => 'مبلغ شارژ نمایندگی (تومان)',
    ];

    // Keys match reference controls. A menu is usable only under its owning route.
    // The first tuple member defines prompts, the second defines the next buttons.
    private const PANELS = [
        'salesOptions' => [['set0' => 'خرید گروهی', 'set2' => 'تست رایگان', 'set3' => 'سقف روزانهٔ تست', 'set4' => 'تمدید رزروی', 'set5' => 'شروع اعتبار', 'set6' => 'هنگام اتمام ظرفیت', 'set7' => 'امکان انتقال اشتراک'], ['preview' => 'بازبینی تغییرات']],
        'brandDesk' => [['set0' => 'نام فروشگاه', 'set1' => 'تیتر خوشامدگویی', 'set2' => 'نمای منوی بات', 'set3' => 'ترتیب میانبرهای خانه', 'set4' => 'نمایش بنر', 'set5' => 'شکلک اختصاصی', 'set6' => 'نمایش QR'], ['preview' => 'بازبینی تغییرات']],
        'fileRules' => [['set1' => 'الگوی نام خالی', 'set2' => 'نام فایل تحویل', 'set3' => 'راهنمای دستگاه', 'set4' => 'ارسال لینک', 'set5' => 'فایل متنی در خرید گروهی'], ['preview' => 'بازبینی تغییرات']],
        'notificationDesk' => [['set0' => 'هشدار حجم · درصد', 'set1' => 'هشدار زمان · روز', 'set3' => 'اعلان ثبت‌نام', 'set4' => 'اعلان رسید جدید', 'set5' => 'پایش پنل و نود', 'set6' => 'بازهٔ بررسی · دقیقه', 'set7' => 'گزارش زمان‌بندی‌شده'], ['preview' => 'بازبینی تغییرات']],
        'antiSpam' => [['set0' => 'کنترل ارسال مکرر', 'set1' => 'سقف پیام در دقیقه', 'set2' => 'زمان انتظار · ثانیه', 'set3' => 'گزارش تلاش مکرر'], ['preview' => 'بازبینی تغییرات']],
        'segments' => [['set0' => 'گروه', 'set1' => 'قیمت‌گذاری', 'set2' => 'دسترسی به تست'], ['preview' => 'بازبینی تغییرات']],
        'discountDesk' => [['set0' => 'دعوت دوستان', 'set1' => 'پاداش پس از تحویل · درصد', 'set2' => 'بازگشت اعتبار خرید', 'set3' => 'دورهٔ انتظار · روز', 'set4' => 'کد هدیه'], ['preview' => 'بازبینی تغییرات']],
        'stockDesk' => [['set0' => 'پنل', 'set1' => 'موقعیت', 'set2' => 'گروه ورودی', 'set3' => 'سهمیهٔ مشترک · گیگابایت', 'set4' => 'انبار آمادهٔ تحویل', 'set5' => 'حد هشدار ظرفیت · درصد'], ['preview' => 'بازبینی تغییرات']],
        'ticketDesk' => [['set0' => 'واحد پیش‌فرض', 'set1' => 'پاسخ اولیه · دقیقه', 'set2' => 'پیوست خصوصی', 'set3' => 'ارجاع خودکار در تأخیر', 'set4' => 'نظرسنجی پس از حل'], ['preview' => 'بازبینی تغییرات']],
        'wcAlert' => [['wcFloor' => 'آستانهٔ هشدار (تومان)'], ['wcSaveAlert' => 'بازبینی هشدار']],
        'wcEntry' => [[], []],
        'rates3' => [[], []],
        'wcMethod' => [[], ['wcMethod' => 'روش پرداخت']],
        'wcAmount' => [['wAmount' => 'مبلغ شارژ نمایندگی (تومان)'], ['wcAmount' => 'مبلغ پیشنهادی']],
        'wcCreate' => [[], ['preview' => 'بررسی مقصد و مبلغ']],
        'bulk' => [['bulkPlan' => 'پلن', 'count3' => 'تعداد', 'root3' => 'پیشوند نام'], ['bulkAccept' => 'بررسی هزینهٔ عمده']],
        'wholesale' => [['bulkPlan' => 'پلن', 'count3' => 'تعداد', 'root3' => 'پیشوند نام'], ['bulkAccept' => 'بررسی خرید']],
        'bulkAccept' => [[], ['bulkCommit' => 'بازبینی دریافت']],
        'stockList' => [[], ['stockOpen' => 'جزئیات دریافت', 'bulk' => 'دریافت ادمین']],
        'partial' => [[], ['details' => 'جزئیات', 'retryFailed' => 'پیگیری ناموفق‌ها']],
        'mtExplain' => [[], []],
        'mtCustom' => [['uByte' => 'تغییر خالص (بایت)', 'uSec' => 'زمان فعال (ثانیه)'], ['mtCompute' => 'محاسبه']],
        'mtCase' => [[], ['mtCase' => 'انتخاب سناریو', 'mtExplain' => 'مبنای محاسبه']],
        'ledger3' => [[], []],
        'caseMoney' => [[], ['adjust' => 'اصلاح موجودی', 'ledger3' => 'ریز گردش']],
        'walletEdit' => [['kindDoc' => 'نوع سند', 'amtDoc' => 'مبلغ (تومان)', 'whyDoc' => 'دلیل', 'refDoc' => 'مرجع بانکی'], ['docPreview' => 'بازبینی سند']],
        'pay3' => [[], ['spend3' => 'بازبینی پرداخت']],
        'gap3' => [[], ['spend3' => 'بازبینی پرداخت', 'charge' => 'شارژ کسری']],
        'sendWallet' => [['destUser' => 'گیرنده', 'transferMoney' => 'مبلغ انتقال (تومان)'], ['preview' => 'بررسی انتقال']],
        'redeem' => [['redeemCode' => 'کد هدیه'], ['preview' => 'بررسی کد']],
        'refund' => [['reason' => 'دلیل استرداد'], ['preview' => 'بررسی استرداد']],
        'queue' => [[], ['filter' => 'فیلتر', 'details' => 'مشاهدهٔ مغایرت', 'refund' => 'بررسی استرداد']],
        'deny3' => [['denial3' => 'علت اصلاح رسید'], ['reason3' => 'بازبینی درخواست اصلاح']],
        'rejectMain' => [['reason' => 'دلیل رد رسید'], ['preview' => 'بازبینی رد رسید']],
        'approve3' => [['ref' => 'مرجع واریز', 'checked' => 'تطبیق بانکی'], ['preview' => 'بازبینی وصول']],
        'approveMain' => [['mainRef' => 'مرجع واریز', 'bankSeen' => 'تطبیق بانکی'], ['preview' => 'بازبینی وصول']],
        'hold3' => [['reason' => 'دلیل بررسی بیشتر'], ['preview' => 'ارجاع برای تطبیق']],
        'clientOrders3' => [[], ['auditReq' => 'جزئیات واریز']],
        'direct3' => [['msg3' => 'متن پیام'], ['dm3' => 'پیش‌نمایش پیام']],
        'userDM' => [['userMsg' => 'متن پیام'], ['dm3' => 'پیش‌نمایش پیام']],
        'block3' => [['blockWhy' => 'دلیل تغییر دسترسی'], ['doBlock' => 'بازبینی دسترسی']],
        'realBlock' => [['blockWhy' => 'دلیل تغییر دسترسی'], ['blockOK' => 'بازبینی دسترسی']],
        'sendSub3' => [[], ['preview' => 'بررسی گیرنده و ارسال']],
        'admName' => [['opVal' => 'نام اشتراک', 'opWhy' => 'دلیل تغییر'], ['op3' => 'بازبینی نام']],
        'admDays' => [['opVal' => 'روز اضافه', 'opWhy' => 'دلیل تغییر'], ['op3' => 'بازبینی زمان']],
        'admGB' => [['opVal' => 'حجم اضافه (گیگابایت)', 'opWhy' => 'دلیل تغییر'], ['op3' => 'بازبینی حجم']],
        'admLoc' => [['opVal' => 'موقعیت', 'opWhy' => 'دلیل تغییر'], ['op3' => 'بازبینی موقعیت']],
        'admPause' => [['opWhy' => 'دلیل تغییر وضعیت'], ['op3' => 'بازبینی وضعیت']],
        'admLink' => [['opWhy' => 'دلیل تعویض لینک'], ['op3' => 'بازبینی تعویض']],
        'admTransfer' => [['opVal' => 'مشتری همین فروشگاه', 'opWhy' => 'دلیل انتقال'], ['requestConsent' => 'درخواست پذیرش گیرنده', 'op3' => 'بازبینی انتقال']],
        'admReserve' => [['opWhy' => 'دلیل تغییر رزرو'], ['op3' => 'بازبینی رزرو']],
        'subFilter' => [['status3' => 'وضعیت', 'sort3' => 'ترتیب', 'max3' => 'حداکثر روز باقی‌مانده', 'low3' => 'حداکثر گیگابایت باقی‌مانده', 'tag3' => 'برچسب خصوصی'], ['apply3' => 'نمایش نتیجه', 'clear3' => 'پاک‌کردن']],
        'select3' => [[], ['mark3' => 'انتخاب اشتراک', 'markAll' => 'انتخاب همهٔ نتایج', 'beginMulti' => 'تمدید گروهی', 'labelMulti' => 'برچسب گروهی', 'exportMulti' => 'خروجی خصوصی']],
        'beginMulti' => [[], ['multiQuote' => 'بررسی موارد مجاز']],
        'labelMulti' => [['multiTag' => 'برچسب خصوصی'], ['tagSave' => 'بازبینی برچسب']],
        'exportMulti' => [[], ['exportOK3' => 'دریافت خروجی خصوصی']],
        'detailSelf' => [[], ['copySub' => 'لینک اشتراک', 'qr' => 'کد QR', 'config' => 'تنظیمات اتصال', 'refresh3' => 'استعلام', 'renew' => 'تمدید', 'rename3' => 'نام و یادداشت', 'addon3' => 'افزونه', 'reserve3' => 'رزرو تمدید', 'other3' => 'سایر عملیات', 'meterBill' => 'صورتحساب مصرف']],
        'rename3' => [['subname3' => 'نام اشتراک', 'subtag3' => 'برچسب خصوصی', 'submemo3' => 'یادداشت'], ['renameSave' => 'بازبینی تغییرات']],
        'other3' => [[], ['toggle3' => 'تغییر وضعیت', 'rotate3' => 'تعویض لینک', 'userMove' => 'انتقال مالکیت', 'relocate' => 'تغییر موقعیت', 'askRefund' => 'درخواست استرداد', 'support' => 'پشتیبانی']],
        'toggle3' => [[], ['preview' => 'بازبینی وضعیت']],
        'rotate3' => [[], ['rotated3' => 'بازبینی تعویض']],
        'userMove' => [['recipient' => 'گیرندهٔ همین فروشگاه'], ['requestConsent' => 'درخواست پذیرش گیرنده', 'preview' => 'بررسی انتقال']],
        'relocate' => [['location' => 'موقعیت'], ['preview' => 'بررسی تغییر موقعیت']],
        'askRefund' => [['reason' => 'دلیل درخواست'], ['preview' => 'بررسی استرداد']],
        'addon3' => [[], ['add3' => 'انتخاب حجم یا زمان']],
        'reserve3' => [[], ['preview' => 'بازبینی رزرو']],
        'editor' => [['vol' => 'حجم (گیگابایت)', 'days' => 'مدت (روز)', 'sale' => 'قیمت فروش (تومان)'], ['savePlan' => 'بازبینی پلن', 'stopPlan' => 'توقف فروش', 'clone' => 'رونوشت']],
        'newPerson' => [['person' => 'نام شخص', 'contact' => 'راه تماس', 'memo' => 'یادداشت'], ['preview' => 'بازبینی شخص']],
        'attachOld' => [['mWho' => 'شخص دفتر دستی', 'mTitle' => 'نام اشتراک', 'mSum' => 'مبلغ فروش', 'received' => 'وصول', 'mWay' => 'شیوهٔ تسویه', 'due' => 'سررسید'], ['preview' => 'بازبینی اتصال']],
        'manualOK' => [[], ['preview' => 'بررسی فروش و وصول']],
        'collect' => [['amount' => 'مبلغ وصول', 'ref' => 'مرجع بانکی'], ['preview' => 'بازبینی وصول']],
        'cleanup' => [['en3' => 'حذف پس از انقضا', 'ret3' => 'مهلت انقضا (روز)', 'enG3' => 'حذف پس از اتمام حجم', 'retG3' => 'مهلت اتمام حجم (روز)'], ['cleanSave3' => 'بررسی اثر زمان‌بندی']],
        'mass' => [['operation' => 'نوع عملیات', 'amount' => 'مقدار', 'reason' => 'دلیل'], ['preview' => 'بررسی موارد مجاز']],
        'providerFilter' => [['panelPick' => 'پنل', 'typePick' => 'نوع اشتراک'], ['apply' => 'نمایش نتیجه', 'clear' => 'پاک‌کردن']],
        'campaign' => [['audience' => 'گروه مخاطب', 'msg' => 'متن پیام'], ['preview' => 'پیش‌نمایش ارسال']],
        'giftBatch' => [['audience' => 'گروه مخاطب', 'amount' => 'مبلغ یا اعتبار', 'reason' => 'دلیل'], ['preview' => 'بررسی دریافت‌کنندگان']],
        'response' => [['message' => 'پاسخ', 'attachment' => 'پیوست', 'department' => 'بخش'], ['preview' => 'بازبینی پاسخ', 'closeTicket' => 'بستن تیکت']],
        'support' => [['subject' => 'موضوع', 'message' => 'پیام', 'attachment' => 'پیوست'], ['preview' => 'پیش‌نمایش پیام', 'history' => 'پیگیری']],
        'preview3' => [[], ['setPolicy3' => 'بررسی اعمال سیاست']],
        'policyLog' => [[], ['details' => 'تغییرات', 'rollback3' => 'بازبینی بازگردانی']],
        'manageWeb' => [[], ['effective' => 'سیاست مؤثر', 'webCopy' => 'نشانی فروشگاه', 'registry' => 'فروشگاه‌ها']],
        'tenantPreview' => [[], ['tenant3' => 'انتخاب فروشگاه', 'effective' => 'سیاست مؤثر']],
        'payments' => [[], ['rules' => 'سیاست فروشگاه', 'paymentLog' => 'گزارش پرداخت', 'cash' => 'کارت‌ها و سقف', 'gatewayTest' => 'بررسی اتصال']],
        'mainReport' => [[], ['report' => 'عملکرد', 'paymentLog' => 'پرداخت‌ها', 'health' => 'سلامت', 'funnel' => 'قیف فروش', 'exportOrders' => 'خروجی سفارش‌ها']],
        'capabilities' => [['capQ' => 'جست‌وجو', 'capGroup' => 'گروه'], ['details' => 'جزئیات قابلیت']],
        'cash' => [['ceiling' => 'سقف (تومان)'], ['details' => 'جزئیات کارت', 'preview' => 'بازبینی تغییرات']],
    ];

    private const HELP = [
        'admTransfer' => 'پذیرش گیرنده باید در سرور تأیید شود. بدهی و سوابق مالی منتقل نمی‌شود.',
        'admLink' => 'لینک پیشین پس از تأیید باطل می‌شود.',
        'rotate3' => 'لینک پیشین پس از تأیید باطل می‌شود.',
        'admPause' => 'زمان باقی‌مانده طبق قرارداد محاسبه می‌شود.',
        'admReserve' => 'آغاز رزرو پس از پایان دوره است.',
        'mtCustom' => 'برآورد مصرف، اثری بر موجودی ندارد.',
        'mtExplain' => 'حجم از اختلاف بایت معتبر و زمان از ثانیه‌های فعال محاسبه می‌شود.',
        'wcAlert' => 'هشدار هنگام عبور از آستانه ارسال می‌شود.',
        'cleanup' => 'مرز انقضا و پایان حجم مستقل‌اند. پیش از اجرا، موارد مشمول را بررسی کنید.',
        'exportMulti' => 'خروجی برای استفادهٔ خصوصی است. لینک اتصال و یادداشت صادر نمی‌شود.',
    ];

    /** Resolve each subview from the authorized parent. Never accept arbitrary paths from callback_data. */
    public static function panels(string $route): array
    {
        $base = self::definition($route);
        $next = $base['actions'];
        if (in_array($route, ['mainBot/delivery', 'sellerBot/delivery', 'mainBot/chatDone', 'sellerBot/chatDone'], true)) {
            $next['service'] = 'جزئیات اشتراک';
        }
        $output = [];
        if (isset($next['openRow'])) {
            $entries = match ($route) {
                'adminBot/persons' => ['manual' => 'فروش دستی', 'collect' => 'دریافت وجه', 'accountBook' => 'گردش دفتر', 'attachOld' => 'اتصال اشتراک قبلی'],
                'adminBot/manualOrders' => ['collect' => 'دریافت وجه', 'accountBook' => 'گردش دفتر', 'person' => 'پروندهٔ شخص'],
                'adminBot/mSubs' => ['mRenew' => 'تمدید دستی', 'person' => 'پروندهٔ شخص', 'reassignBook' => 'تغییر شخص دفتر'],
                'adminBot/users' => ['caseSubs' => 'اشتراک‌ها', 'caseMoney' => 'گردش کیف', 'userDM' => 'پیام', 'realBlock' => 'تغییر دسترسی'],
                'adminBot/subs' => ['goAdminSub' => 'مدیریت اشتراک', 'scheduleRenew' => 'رزرو تمدید', 'lookup' => 'استعلام', 'audit' => 'رویدادها'],
                default => ['lookup' => 'استعلام', 'orderSub' => 'اشتراک سفارش', 'audit' => 'رویدادها'],
            };
            $output['openRow'] = ['title' => $base['title'] . ' · جزئیات', 'inputs' => [], 'actions' => $entries];
            $next += $entries;
        }
        while ($next) {
            $key = array_key_first($next);
            $title = $next[$key];
            unset($next[$key]);
            if (isset($output[$key])) {
                continue;
            }
            $source = match ($key) {
                'adjust' => 'walletEdit',
                'edit', 'create' => 'editor',
                'service' => 'detailSelf',
                'ticket' => 'support',
                default => $key,
            };
            if (!isset(self::PANELS[$source])) {
                continue;
            }
            [$inputs, $actions] = self::PANELS[$source];
            if ($key === 'create') {
                unset($actions['stopPlan'], $actions['clone']);
            }

            $output[$key] = compact('title', 'inputs', 'actions');
            $next += $actions;
        }
        return $output;
    }

    private const HINTS = [
        'agencyFund' => 'مقصد شارژ، اعتبار نمایندگی نزد فروشگاه اصلی است.',
        'charge' => 'مبلغ شارژ کیف پول را انتخاب کنید یا مبلغ دلخواه را بفرستید.',
        'chatBuy' => 'پلن را انتخاب کنید. نام اشتراک اختیاری است.',
        'chatPay' => 'پلن، مبلغ نهایی و زمان اعتبار را بررسی کنید.',
        'chatBulk' => 'تعداد، هزینهٔ عمده و اعتبار پس از دریافت را بررسی کنید.',
        'chatReceipt' => 'وصول را با گردش بانکی تطبیق دهید.',
        'mainReceipt' => 'وصول را با گردش بانکی تطبیق دهید.',
        'persons' => 'افراد این دفتر مستقل از حساب‌های فروشگاه‌اند.',
        'manual' => 'فروش و مبلغ دریافتی را جدا ثبت کنید.',
        'rules' => 'محدوده و مقدار مؤثر هر سیاست را پیش از ذخیره بررسی کنید.',
        'gate' => 'پس از عضویت، بررسی عضویت را بزنید.',
        'phone' => 'فقط شمارهٔ همین حساب را در گفت‌وگوی خصوصی بفرستید.',
    ];

    private const STATES = [
        'empty' => 'هنوز موردی ثبت نشده است.',
        'busy' => 'در حال بررسی…',
        'denied' => 'دسترسی ندارید.',
        'offline' => 'ارتباط برقرار نشد.',
        'unknown' => 'نتیجه مشخص نیست. دوباره پرداخت نکنید و همین درخواست را پیگیری کنید.',
        'pending' => 'در انتظار بررسی',
        'expired' => 'مهلت این درخواست به پایان رسیده است.',
        'partial' => 'بخشی از درخواست انجام شد. موارد باقی‌مانده را بررسی کنید.',
        'confirm' => 'بازبینی نهایی',
        'ready' => '',
    ];

    private const FACTS = [
        'account' => 'حساب', 'person' => 'شخص', 'user' => 'کاربر', 'order' => 'سفارش',
        'reference' => 'کد پیگیری', 'status' => 'وضعیت', 'plan' => 'پلن', 'name' => 'نام اشتراک',
        'service' => 'شناسهٔ اشتراک', 'volume' => 'حجم', 'remaining' => 'باقی‌مانده',
        'expiry' => 'پایان اعتبار', 'quantity' => 'تعداد', 'period' => 'دوره', 'unit' => 'مبنای محاسبه',
        'usage' => 'مصرف', 'rate' => 'نرخ واحد', 'cap' => 'سقف هزینه', 'observed' => 'آخرین بررسی',
        'wallet' => 'کیف پول مشتری', 'agency' => 'اعتبار نمایندگی', 'held' => 'مسدود',
        'sales' => 'فروش', 'cost' => 'بهای تمام‌شده', 'expense' => 'هزینه', 'received' => 'وصول',
        'refund' => 'استرداد', 'debt' => 'بدهی', 'profit' => 'سود', 'discount' => 'تخفیف',
        'total' => 'مبلغ نهایی', 'destination' => 'مقصد', 'method' => 'روش پرداخت',
        'holder' => 'صاحب کارت', 'card' => 'شماره کارت', 'network' => 'شبکه',
        'address' => 'نشانی پرداخت', 'deadline' => 'مهلت', 'after' => 'مانده پس از عملیات',
        'page' => 'صفحه', 'count' => 'تعداد نتیجه',
    ];

    private const METHODS = [
        'manual' => 'کارت‌به‌کارت (تأیید دستی)', 'instant' => 'کارت‌به‌کارت (تأیید فوری)',
        'gateway' => 'درگاه بانکی', 'crypto' => 'رمزارز', 'stars' => 'استارز', 'wallet' => 'کیف پول',
    ];

    public static function routes(): array
    {
        return array_keys(self::SCREENS);
    }

    /** Inventory, not access control. Only supply granted, session-bound actions to message(). */
    public static function definition(string $route): array
    {
        [$title, $keys, $fields] = self::SCREENS[$route] ?? throw new InvalidArgumentException('Unknown route');
        $actions = $inputs = [];
        foreach (array_filter(explode(' ', $keys)) as $key) {
            $actions[$key] = self::LABELS[$key];
        }
        foreach (array_filter(explode(' ', $fields)) as $field) {
            $inputs[$field] = self::INPUTS[$field];
        }
        return compact('title', 'actions', 'inputs');
    }

    /** Returns sendMessage fields without chat_id. Never bind a raw Telegram update to this method. */
    public static function message(string $route, array $model): array
    {
        $screen = self::definition($route);
        [$actor, $page] = explode('/', $route);
        $panel = $model['panel'] ?? null;
        if ($panel !== null) {
            $screen = self::panels($route)[$panel] ?? throw new InvalidArgumentException('Panel outside parent route');
        }
        $state = $model['state'] ?? 'ready';
        $notice = self::STATES[$state] ?? throw new InvalidArgumentException('Unknown state');
        $blocked = $actor === 'sellerBot' && in_array($page, ['gateway', 'crypto'], true);
        $navigation = ['back' => 'بازگشت', ($actor === 'adminBot' ? 'chatAdmin' : 'chat') => 'خانه'];
        $allowed = $screen['actions'];
        foreach ($screen['inputs'] as $name => $label) {
            $allowed['input:' . $name] = $label;
        }
        if ($state === 'ready') {
            if ($panel !== null || isset($model['prompt'])) {
                $allowed['cancel'] = 'انصراف';
            }
            if (isset($model['prompt'])) {
                $allowed['choice'] = 'انتخاب';
                $allowed['clear'] = 'پاک‌کردن';
                $allowed['skip'] = 'رد شدن';
            }
            if (isset($model['pagination'])) {
                $paging = $model['pagination'];
                $number = $paging['number'] ?? null;
                $total = $paging['pages'] ?? null;
                if (!is_int($number) || !is_int($total) || $number < 1 || $number > $total) {
                    throw new InvalidArgumentException('Invalid page');
                }
                $model['facts']['page'] = strtr($number . ' از ' . $total, [
                    '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
                    '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
                ]);
                if ($number > 1) {
                    $allowed['previous'] = 'صفحهٔ قبل';
                }
                if ($number < $total) {
                    $allowed['next'] = 'صفحهٔ بعد';
                }
            }
        }
        if ($blocked || in_array($state, ['denied', 'busy'], true)) {
            $allowed = [];
            $model = ['actions' => array_intersect_key($model['actions'] ?? [], $navigation)];
        } elseif ($state === 'partial' && $panel !== null) {
            $allowed = ['details' => 'جزئیات نتیجه', 'retryFailed' => 'تلاش برای ناموفق‌ها', 'refresh' => 'پیگیری', 'cancel' => 'بازگشت'];
        } elseif ($state === 'confirm') {
            if (empty($model['facts']) || empty($model['actions']['confirm']) || empty($model['actions']['cancel'])) {
                throw new InvalidArgumentException('Review needs a summary, confirmation and cancellation');
            }
            $allowed = ['confirm' => 'تأیید نهایی', 'cancel' => 'انصراف'];
            if ($panel !== null) {
                $allowed['editDraft'] = 'ویرایش';
            }
        } elseif (in_array($state, ['unknown', 'pending', 'expired', 'offline'], true)) {
            $allowed = ['refresh' => 'پیگیری نتیجه', 'history' => 'سوابق', 'support' => 'پشتیبانی'];
            if ($panel !== null && $state !== 'unknown') {
                $allowed['cancel'] = 'بازگشت';
            }
            if ($state === 'expired' && $page === 'card') {
                $allowed['late3'] = self::LABELS['late3'];
            }
            if ($state === 'offline') {
                $allowed['retry'] = 'تلاش دوباره';
            }
        }
        $allowed += $navigation;
        $lines = ['<b>' . self::escape($screen['title']) . '</b>'];
        if (isset($model['store'])) {
            $lines[] = self::escape($model['store']);
        }
        if ($notice !== '') {
            $lines[] = $notice;
        } elseif ($panel !== null) {
            if (isset(self::HELP[$panel])) {
                $lines[] = self::HELP[$panel];
            }
        } elseif (isset(self::HINTS[$page])) {
            $lines[] = self::HINTS[$page];
        }
        foreach ($model['facts'] ?? [] as $key => $value) {
            $label = self::FACTS[$key] ?? throw new InvalidArgumentException('Unknown fact');
            if ($value === null) {
                continue;
            }
            if ($key === 'method') {
                $value = self::method($value, $actor);
            }
            if (in_array($key, ['card', 'address', 'holder'], true)
                && ($state !== 'ready' || !in_array($page, ['card', 'gateway', 'crypto'], true)
                    || ($model['canPay'] ?? false) !== true)) {
                continue;
            }
            if ($key === 'agency' && $actor === 'sellerBot') {
                throw new InvalidArgumentException('Wrong account');
            }
            $value = self::escape($value);
            $lines[] = $label . ' · ' . (in_array($key, ['reference', 'service', 'address', 'card'], true)
                ? '<code>' . $value . '</code>' : $value);
        }
        foreach ($model['lines'] ?? [] as $line) {
            $lines[] = self::escape($line);
        }
        $prompt = $model['prompt'] ?? null;
        if ($prompt !== null) {
            $label = $allowed['input:' . $prompt] ?? throw new InvalidArgumentException('Unknown input');
            $lines[] = '<b>' . self::escape($label) . '</b>';
            $lines[] = isset($model['actions']['choice']) ? 'یکی از گزینه‌ها را انتخاب کنید.' : match ($prompt) {
                'photo3' => 'تصویر واضح رسید را همین‌جا ارسال کنید.',
                'q3', 'dirQuery', 'caseQ', 'gfinder', 'search' => 'عبارت جست‌وجو را بفرستید.',
                'label' => 'نام را بفرستید یا بدون نام ادامه دهید.',
                default => 'مقدار را بفرستید یا از گزینه‌ها انتخاب کنید.',
            };
        }
        $text = implode("\n", $lines);
        if (preg_match_all('/./us', $text) > 4000) {
            throw new LengthException('Paginate the message');
        }
        $payload = ['text' => $text, 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]];
        if ($route === 'mainBot/phone' && $state === 'ready' && ($model['privateContact'] ?? false) === true) {
            $payload['reply_markup'] = [
                'keyboard' => [[['text' => 'ارسال شمارهٔ همین حساب', 'request_contact' => true]], [['text' => 'بازگشت']]],
                'resize_keyboard' => true, 'one_time_keyboard' => true,
            ];
            return $payload;
        }

        $rows = $current = $seen = [];
        $inNavigation = false;
        $actions = $model['actions'] ?? [];
        if (array_diff_key($actions, $allowed)) {
            throw new InvalidArgumentException('Action does not belong to this screen or state');
        }
        foreach ($allowed as $key => $label) {
            if (!isset($actions[$key])) {
                continue;
            }
            $items = $actions[$key];
            $items = is_array($items) && array_is_list($items) ? $items : [$items];
            foreach ($items as $item) {
                $entry = is_string($item) ? ['token' => $item] : $item;
                if (!is_array($entry)) {
                    throw new InvalidArgumentException('Invalid button');
                }
                $token = $entry['token'] ?? '';
                if (!is_string($token) || !preg_match('/\A[A-Za-z0-9_-]{1,61}\z/', $token) || isset($seen[$token])) {
                    throw new InvalidArgumentException('Each button needs a unique opaque token');
                }
                $seen[$token] = true;
                $caption = $key === 'wcMethod' ? self::method($entry['method'] ?? '', $actor) : $label;
                if (isset($entry['label'])) {
                    if (in_array($key, ['confirm', 'cancel', 'previous', 'next', 'editDraft', 'retryFailed', 'wcMethod', 'card3', 'gateway', 'crypto', 'pay3', 'gap3'], true)) {
                        throw new InvalidArgumentException('Fixed action label');
                    }
                    $caption = self::plain($entry['label']);
                }
                $width = preg_match_all('/./us', $caption);
                if ($width > 64 || count($seen) > 90) {
                    throw new LengthException('Paginate the keyboard');
                }
                $wide = $width > 15 || count($items) > 1 || in_array($key, ['@mini', '@shop', 'wcNew', 'toQuote', 'methods3'], true);
                if ($current && ($wide || count($current) === 2 || isset($navigation[$key]) && !$inNavigation)) {
                    $rows[] = $current;
                    $current = [];
                }
                $inNavigation = isset($navigation[$key]);
                $current[] = ['text' => $caption, 'callback_data' => 'v3:' . $token];
                if ($wide) {
                    $rows[] = $current;
                    $current = [];
                }
            }
        }
        if ($current) {
            $rows[] = $current;
        }
        if ($rows) {
            $payload['reply_markup'] = ['inline_keyboard' => $rows];
        }
        return $payload;
    }

    private static function plain(mixed $value): string
    {
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException('Expected text');
        }
        $value = trim((string) $value);
        if ($value === '' || preg_match('/[\x00-\x1f\x7f\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $value) !== 0) {
            throw new InvalidArgumentException('Invalid display text');
        }
        return $value;
    }

    private static function escape(mixed $value): string
    {
        return htmlspecialchars(self::plain($value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function method(string $key, string $actor): string
    {
        if ($actor === 'sellerBot' && !in_array($key, ['manual', 'wallet'], true)) {
            throw new InvalidArgumentException('Unavailable seller payment method');
        }
        return self::METHODS[$key] ?? throw new InvalidArgumentException('Unknown payment method');
    }
}
