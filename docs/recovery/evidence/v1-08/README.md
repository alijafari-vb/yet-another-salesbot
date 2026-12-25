# V1.08 — هم‌ترازی ربات فروش دستی با جریان جدید وب

- پایه: `fea8741` (شاخهٔ `openbot/309`)، دامنهٔ تغییر: `src/Admin/Telegram/Handlers/ManualSaleConversation.php`، `scripts/tests/v1-08.php` و همین شاهد؛ بدون تغییر در فایل‌های وب/ربات فروشگاه V1.06/V1.07/V1.09.
- منبع حقیقت همان سرویس‌های وب است و منطق مالی موازی ساخته نشد؛ ربات مستقیماً `ManualSaleReceipts`، `ManualReceiptControl`، `ManualSales`، `ManualSalesAssignments` و `ManualSalesDossier*` را صدا می‌زند.
- وصول جزئی و ابطال دریافت: دکمهٔ «ثبت دریافت» برای سفارش‌های دارای دفتر دریافت (`usesReceipts`) و دکمهٔ «ابطال دریافت #n» در تاریخچه فقط با generation فعال؛ مراحل/کالبک‌ها `revision`، `command_key` یکتا و `generation` را در draft نگه می‌دارند، از `ManualSaleReceipts::receive/reverse` استفاده می‌کنند و توقف دفتر (`ManualReceiptControl::generation() === null`) را صادقانه نشان می‌دهند و ثبت/ابطال را رد می‌کنند. `callback_data`های قدیمی یا تکراری و replay همان پیام با همان draft باعث اثر دوم نمی‌شوند.
- تاریخچهٔ رسیددار: `ManualSales::history(..., withReceipts: true)` در ربات روش دریافت/ابطال، شمارهٔ سند/دریافت (`revision`, `reverses_revision`)، مدیر، زمان و توضیح را نشان می‌دهد؛ تغییر مبلغ و پرداخت قدیمی برای سفارش‌های رسیددار در ربات پنهان و در سرویس مشترک رد می‌شود.
- پروندهٔ مشتری و انتساب: منوی «پرونده‌های مشتریان» با فهرست/جست‌وجو/فیلتر بدهکاران/صفحه‌بندی، مشاهدهٔ پرونده و جمع‌ها، ایجاد شخص، جست‌وجوی پرونده، ایجاد پروندهٔ جدید در میانهٔ انتساب، پیش‌نمایش و تأیید صریح انتساب بدهکار سفارش و مالک/انتقال مالک اشتراک؛ همگی از `ManualSalesDossier` و `ManualSalesAssignments::createPerson/preview/confirm` استفاده می‌کنند و تأیید تکراری یا دکمهٔ قدیمی اثر دوم ندارد. دکمه‌های انتساب از جزئیات سفارش و اشتراک نیز در دسترس‌اند.
- فیلتر بدهکاران در فهرست اشتراک‌های ربات: دکمهٔ «فقط بدهکارها/همهٔ اشتراک‌ها» با callback جداگانه (`subfilter`) و پارامتر `debtOnly` در `ManualSaleProvisioning::overview`؛ sort/جست‌وجو/صفحه‌بندی حفظ می‌شود.
- محدودیت دسترسی: همهٔ کالبک‌ها/مراحل جدید از همان گارد ابتدایی `ManualSaleConversation::handle` عبور می‌کنند: فقط نقش `administrator` و چت خصوصی همان `senderId`؛ تست منفی برای support/group دارد.

## تست‌ها و خروجی واقعی

روی MariaDB 10.4 محلی (پورت 3307، دیتابیس تازه برای هر تست) و PHP 8.2.12:

```
php scripts/tests/v1-08.php
# با collation utf8mb4_unicode_ci و utf8mb4_general_ci:
V1.08 manual sale bot receipts, history, assignments, dossiers, debtor filter and access boundaries passed.
EXIT=0
```

پوشش تست جدید: ایجاد شخص، انتساب بدهکار با پیش‌نمایش/تأیید و replay تأیید، وصول جزئی ۳۰٬۰۰۰ تومان با روش `transfer`، replay همان update با draft کهنه و replay کالبک تکمیل‌شده، رد کالبک‌های قدیمی مبلغ/پرداخت برای سفارش رسیددار، نمایش تاریخچه با روش/سند/دریافت و ابطال، ابطال دریافت و replay متن ابطال، رد generation کهنه پس از pause/resume، حالت توقف دفتر در نمایش/کالبک، ایجاد پرونده در جریان انتساب مالک و انتقال مالک به پروندهٔ موجود، فهرست/پروفایل/جست‌وجوی پرونده، فیلتر فقط بدهکارها و رد support/group.

```
FAOXIMA_TEST_DSN="mysql:host=127.0.0.1;port=3307;dbname=...;charset=utf8mb4" php scripts/tests/manual-sale-receipts.php
M01.5c receipts: pause drain, read-only totals, replay, stale generation, reversal, concurrency and managed reconciliation passed.
EXIT=0

FAOXIMA_TEST_DSN="..." php scripts/tests/manual-sales-assignments.php
M01.4 dossier: schema preflight, compatible upgrade, homonyms, reviewed assignments, stale and replay rejection, audit rollback and owner isolation passed.
EXIT=0

FAOXIMA_TEST_DSN="..." php scripts/tests/manual-sales-dossier.php
M01.3 dossier: schema guard, explicit attribution, receivables, exact totals and pagination passed.
EXIT=0

FAOXIMA_TEST_DSN="..." php -d extension=gd scripts/tests/manual-sales.php
Admin weekly dashboard and private subscription link and QR delivery passed.
Telegram user and order directories, sorting, filters, expiry and receipt navigation passed.
Manual management access, migration, issuance and QR, renewal, independent accounting, tables, navigation, recovery and both removal modes passed.
M01.2 manual dossier: legacy panel reconciliation, rollback, debt attribution and audited receipts passed.
Order, dossier, report and Telegram partial receipt projections agree.
EXIT=0
```

`php -l src/Admin/Telegram/Handlers/ManualSaleConversation.php` و `php -l scripts/tests/v1-08.php` بدون خطا و `git diff --check` تمیز است. تست موجود `manual-sales.php` محلی فقط با فعال‌کردن دستی افزونهٔ `gd` اجرا شد (QR تست تصویری).

## محدودیت‌ها

- تلگرام واقعی، staging، Production، VPS و Cloudflare در این بسته تغییر نکردند و Production همچنان HOLD است.
- تست‌ها با ادمین مصنوعی و دیتابیس موقت محلی اجرا شدند؛ اجرای CI روی PHP 8.2/8.4 و MariaDB/MySQL رسمی پس از push تعیین می‌شود.
- تست‌های مرورگری بیرون از دامنهٔ این بسته‌اند؛ این بسته فقط ربات فروش دستی ادمین و تست‌های PHP مرتبط را تغییر داد.
