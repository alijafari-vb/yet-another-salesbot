# V1.06 · اصلاح فروشگاه وب طراحی ۳٫۲ و حذف برگشت به UI قدیمی

پایه: `dd4e1b0fb40392c9cbc02de08aae038d9df02137` روی `openbot/309` · Production HOLD · بدون تلگرام/پول/پنل واقعی

## تغییرات

- **حذف برگشت اجباری به UI قدیمی:** شرط `needsLegacyManagement` که وب نماینده را با `ownerPurchase=true` یا `pendingReceipts` به `seller-store.js` قدیمی می‌فرستاد حذف شد؛ `customerView` دیگر به `section` خالی/guide محدود نیست. نگاشت `section`ها به صفحه‌های واقعی طراحی جدید اضافه شد (`home/account/services/buy/renew/quote/methods/card/gateway/review/history/orders/wallet/charge/ticket/tickets/support/guide/alerts/prefs/campaigns/security/install/loyalty/config/qr`). برای بخش‌های واقعاً پیاده‌نشده (مثل `campaigns` و انتقال مالکیت) به‌جای پرش بی‌صدا به UI قدیمی، صفحهٔ صادق «در طراحی جدید فعال نیست» یا پیام روشن نمایش داده می‌شود.
- **workspace واقعی:** `designWorkspaceAllowed` هر مسیر موجود در `brand.workspace` را که در `YASBWorkspace.registry` یا `secondary` باشد و نقش/سطحش مجاز باشد mount می‌کند؛ `owner/receipt`، `owner/receiptDesk`، `owner/people`، `owner/customer`، `owner/caseSubs`، `owner/caseMoney`، `owner/broadcast`، `owner/editor`، `owner/manage`، `web/agencyFund` و `admin/rules` دیگر به legacy یا denied نمی‌افتند. context از query (id/q/filter/tab/before/days/status/scope) به API منتقل می‌شود و هدر مدیریت برای workspace مالک در وب/ربات فعال شد.
- **حساب و امنیت واقعی:** نام و آواتار از نام کاربری/نام واقعی نشست گرفته می‌شود؛ نام ثابت «آروین راد»، نشست‌های ساختگی Chrome/موبایل و دکمهٔ بی‌اثر `revoke` حذف شدند. صفحهٔ امنیت فقط «این دستگاه / نشست فعلی» را نشان می‌دهد. `design-auth` برای ورود/اتصال/تغییر رمز در حالت‌های غیرقابل‌انجام به‌جای legacy پیام صادق نشان می‌دهد.
- **باشگاه مشتریان:** بخش جدید `loyalty` از APIهای واقعی `view=loyalty` و `view=loyalty-history` استفاده می‌کند (امتیاز قابل استفاده، کل کسب‌شده، برگشتی و تاریخچه) و دکمهٔ «باشگاه مشتریان» دیگر به legacy نمی‌رود. در شاخهٔ design وب، `data-points` نیز ست می‌شود.
- **قابلیت‌ها و پرداخت:** `flag()` از `flags` واقعی پاسخ `view=brand` با `X-YASB-Design: 3` استفاده می‌کند (trial/extra/reserve/crypto/...)، و برای کانال‌های `manualCardOnly` یا بدون کیف پول، wallet/deposit/spend/online/crypto در سرور false و در UI پنهان می‌شوند. کارت کیف پول وقتی قابلیت نیست حذف می‌شود؛ `online` فقط با paymentInstructions غیر manual_card و کیف پول فقط با `walletToman` واقعی نمایش داده می‌شود.
- **هم‌ترازی داده API با UI:** `invoiceSummary` (و export/invoices) فیلدهای `paymentMethod`، `receiptState`، `receiptReviewStarted`، `paymentBlocked` و `receiptReason` را از دادهٔ واقعی برمی‌گرداند؛ `CheckoutSubscriptions::page` نام اشتراک ذخیره‌شده و `tag/memo/wholesale` را از delivery_terms/snapshot برمی‌گرداند و `CheckoutOffers::quote` نام اشتراک اختیاری را با idempotency ذخیره می‌کند (بدون قیمت‌گذاری سمت کلاینت).
- **بارگذاری/تم:** اسکلت «در حال دریافت اطلاعات فروشگاه…» در `seller.php` اضافه شد؛ `theme-color`/`data-theme` اولیه و رویداد `themeChanged` تلگرام و تغییر تم سیستم هم‌راستا شد؛ کلیک پیش از آماده‌شدن reload بی‌دلیل نمی‌کند.
- **مرزبندی:** فایل‌های ربات (`SellerBot.php`، `SellerChatMenu.php`، `CheckoutConversation.php`، `ManualSaleConversation.php`) در این بسته تغییر نکردند؛ اصلاح لینک‌های legacy بات، ربات کامل نماینده و فروش دستی ادمین در بسته‌های بعدی V1.07/V1.08 انجام می‌شود. انتقال مالکیت اشتراک (handoff)، خرید عمده/ثبت و چرخش کارت دریافت وجه در وب جدید و تنظیم پیام‌های فروشگاهی در طراحی جدید همچنان پیاده‌نشده‌اند و UI به‌جای پرش به UI قدیمی، صادقانه «فعال نشده» نشان می‌دهد؛ این‌ها برای بستهٔ بعد ثبت شده‌اند.

## آزمون‌ها و خروجی واقعی

- `php -l` روی فایل‌های PHP تغییرکرده: بدون خطا.
- `python docs/recovery/UI-UX/check_audit.py` → `Index checks passed.` (53 groups، 317 routes، 217 criteria، 264 files) و `EXIT=0`.
- `PYTHONUTF8=1 python scripts/design-v3.py --check` → موفق (`DESIGN_OK_UTF8`)؛ روی ویندوز به‌خاطر read_text با کدگذاری پیش‌فرض به `PYTHONUTF8=1` نیاز داشت؛ CI لینوکس UTF-8 است.
- `php scripts/tests/v1-06.php` روی MariaDB 10.4 با دو collation `utf8mb4_unicode_ci` و `utf8mb4_general_ci` → هر دو `EXIT=0`:
  `V1.06 API fields passed: manual/primary capability flags, invoice receipt/payment summary fields, and subscription metadata.`
  (فلگ‌های سیاست manual/primary، رد شدن wallet/online/crypto روی نمایندهٔ دستی، حفظ trial/extra/reserve، نام اشتراک در quote/invoice/subscription، فیلدهای رسید pending/rejected و export، و متادیتای snapshot واردشده.)
- `node scripts/tests/v1-06.cjs` با Chromium محلی (Playwright) → `EXIT=0`:
  `V1.06 web design: ownerPurchase/customer sections, workspace registry, account/security/loyalty/flags passed.`
  `V1.06 Telegram design: customerView and themeChanged/meta passed.`
  (وب نماینده با ownerPurchase/pendingReceipts در طراحی می‌ماند و هیچ درخواستی به legacy ندارد؛ sectionهای wallet/orders/history/guide/prefs/security/loyalty/account/tickets در طراحی باز می‌شوند؛ ۱۲ مسیر workspace از جمله owner/receipt، receiptDesk، people، customer با context و مجوز mount می‌شوند؛ نام واقعی کاربر و نبود نشست/revoke ساختگی؛ فلگ‌ها؛ تم روشن/تیره و themeChanged.)
- رگرسیون محلی: `php scripts/tests/checkout-drafts.php` روی DB دورریختنی → `EXIT=0` (`checkout drafts: seller and customer scope, idempotency, cron isolation and legacy compatibility passed.`).
- `git diff --check` تمیز (هشدار CRLF ویندوز برای `design-store.js` فقط از تنظیم محلی Git است).

> نکتهٔ پیروی: برای حفظ جریان موجود، دو مسیر onboarding/راه‌اندازی دریافت وجه هنوز از UI قدیمی استفاده می‌کنند: (۱) دکمهٔ «نمایندگی من» در حساب برای ثبت‌نام/راه‌اندازی نمایندگی، (۲) ثبت/چرخش کارت دریافت وجه و آیدی پشتیبانی از دکمهٔ انتقال در `owner/settings` (n26). این‌ها فعلاً legacy هستند و در بسته‌های بعدی به طراحی جدید منتقل می‌شوند؛ بقیهٔ بخش‌های فروشگاه به طراحی جدید می‌مانند و جریان‌های تست موجود حفظ شده‌اند.

## محدودیت‌ها و شاهد باقی‌مانده

- این آزمون‌ها با fixture/مرورگر محلی و DB دورریختنی اجرا شدند؛ staging و تلگرام/پول واقعی در این بسته تغییر نکردند. آزمون‌های مرورگری کامل CI (`storefront-p0.cjs`، `seller-bots.cjs`، `miniapp`) در CI لینوکس اجرا می‌شوند و باید در همین commit سبز باشند.
- بررسی چشمی موبایل/RTL در عرض‌های ۳۲۰/۳۹۰ و دیالوگ‌های پرداخت/کارت‌به‌کارت هنوز به آزمون مرورگر/استیجینگ نیاز دارد (Nika به‌عنوان نیازمند آزمون مرورگر علامت زده است).
- `handoff` انتقال مالکیت، خرید عمده/کارت دریافت وجه در وب جدید، تنظیم پیام‌های فروشگاهی و حذف کامل legacy=1/ui از مسیرهای عملیاتی در بسته‌های بعدی پیگیری می‌شوند؛ در این بسته مسیر عادی دیگر به UI قدیمی نمی‌پرد.
