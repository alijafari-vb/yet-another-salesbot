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
        $state = $model['state'] ?? 'ready';
        $notice = self::STATES[$state] ?? throw new InvalidArgumentException('Unknown state');
        $blocked = $actor === 'sellerBot' && in_array($page, ['gateway', 'crypto'], true);
        $navigation = ['back' => 'بازگشت', ($actor === 'adminBot' ? 'chatAdmin' : 'chat') => 'خانه'];
        $allowed = $screen['actions'];
        foreach ($screen['inputs'] as $name => $label) {
            $allowed['input:' . $name] = $label;
        }
        if ($blocked || in_array($state, ['denied', 'busy'], true)) {
            $allowed = [];
            $model = ['actions' => array_intersect_key($model['actions'] ?? [], $navigation)];
        } elseif ($state === 'confirm') {
            if (empty($model['facts']) || empty($model['actions']['confirm']) || empty($model['actions']['cancel'])) {
                throw new InvalidArgumentException('Review needs a summary, confirmation and cancellation');
            }
            $allowed = ['confirm' => 'تأیید نهایی', 'cancel' => 'انصراف'];
        } elseif (in_array($state, ['unknown', 'pending', 'expired', 'offline'], true)) {
            $allowed = ['refresh' => 'پیگیری نتیجه', 'history' => 'سوابق', 'support' => 'پشتیبانی'];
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
            $lines[] = match ($prompt) {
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
                $token = $entry['token'] ?? '';
                if (!is_string($token) || !preg_match('/\A[A-Za-z0-9_-]{1,61}\z/', $token) || isset($seen[$token])) {
                    throw new InvalidArgumentException('Each button needs a unique opaque token');
                }
                $seen[$token] = true;
                $caption = $key === 'wcMethod' ? self::method($entry['method'] ?? '', $actor) : $label;
                if (isset($entry['label'])) {
                    if (in_array($key, ['confirm', 'cancel', 'wcMethod', 'card3', 'gateway', 'crypto', 'pay3', 'gap3'], true)) {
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
