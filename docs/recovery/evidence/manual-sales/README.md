# شاهد بازطراحی فروش دستی YASB309 (دفتر کل append-only)

شاخه: `openbot/309-manual-sales` در worktree `C:/Users/ali/OpenBot/Shared/YASB309-manual-sales`
مبنا: `d691781` (شامل C01). Production همچنان HOLD؛ هیچ push/استقرار staging، پرداخت، اکانت یا دادهٔ واقعی لمس نشد. تمام تست‌ها با دادهٔ مصنوعی و پایگاه‌های موقت محلی انجام شد.

## commitها

- `78214d9` — `feat(manual-sales): add append-only person ledger and migration services`
- `94d97af` — `feat(manual-sales): rebuild web and Telegram flows on the shared ledger`
- `d064c12` — `test(manual-sales): cover ledger, migration, web and bot flows`
- این سند در commit مستندات روی همین شاخه ثبت شد (SHA نهایی در گزارش تحویل).

## فایل‌ها

جدید:
- `src/Admin/Reporting/ManualLedgerSchema.php` — ساخت `admin_manual_ledger`، `admin_manual_ledger_allocation`، `admin_manual_ledger_meta`، ستون‌های `normalized_name/note/needs_naming/create_key` در `admin_manual_person`، `person_id` در `admin_manual_subscription` (FK) و `admin_manual_sale`، تریگرهای `BEFORE UPDATE/DELETE` با `SIGNAL SQLSTATE '45000'`، ایندکس/UNIQUE `idem_key`، UNIQUE `(charge_order)` برای `order_id + kind='charge'`، UNIQUE `(reverses_id, kind)`.
- `src/Admin/Reporting/ManualLedger.php` — ثبت append-only با علامت مبلغ، idempotency از `idem_key`، قفل ردیف شخص، قفل چندشخصی صعودی، تخصیص صریح/FIFO با ثبت allocation، برگشت پرداخت با برگشت allocation، برگشت حذف سفارش (`charge_reversal` + برگشت تعدیل‌های همان سفارش)، وضعیت مشتق سفارش، گزارش سه‌عددی و گردش حساب با «بدهی پس از هر رخداد» (window function).
- `src/Admin/Reporting/ManualPeople.php` — نرمال‌سازی فارسی (ی/ي، ک/ك، نیم‌فاصله، اعراب، ارقام)، جست‌وجوی سرور، هشدار نام مشابه بدون ادغام خودکار، جدول اشخاص بدون N+1، انتقال مالکیت با قفل صعودی و ثبت idempotent.
- `src/Admin/Reporting/ManualSalesMigration.php` — `--dry-run`، پشتیبان JSON از جدول‌های قدیمی، تبدیل `order_kind='debt'` به `manual_increase`، فرمول `received_amount ?? (paid_at ? amount : 0)`، تبدیل پرداخت‌های قدیمی به `payment`/`payment_reversal` + تخصیص، مابه‌التفاوت «پرداخت تاریخی (مهاجرت)»، توقف در اختلاف غیرصفر و تطبیق صفر اختلاف برای هر شخص و کل، تکرارپذیر.
- `src/Admin/Reporting/ManualSaleService.php` — لایهٔ مشترک فروش/تمدید/پرداخت/برگشت/تعدیل/اصلاح قیمت/حذف روی ledger و `ManualSaleProvisioning`.
- `src/Admin/Reporting/ManualSalesWeb.php` — اعتبارسنجی سرور و قطعات HTML escapeشده/فرم‌های CSRF.
- `panel/manual_sales_ledger.php` — جریان‌های وب فروش/تمدید/گزارش، انتخاب یا ساخت شخص با هشدار نام مشابه، پیشنهاد تمدید برای نام تکراری، بازبینی و تأیید، جزئیات سفارش و اصلاح قیمت/حذف.
- `panel/manual_sales_people_ledger.php` — جدول اشخاص (نام/تعداد اشتراک فعلی/بدهی با برچسب بستانکار)، جست‌وجو/فیلتر/مرتب‌سازی/صفحه‌بندی، پرونده با اشتراک‌ها/سفارش‌ها/گردش حساب و فیلتر نوع رخداد، ثبت پرداخت (صریح/FIFO)، افزایش/کاهش دستی با دلیل و تأیید صریح بستانکار، برگشت پرداخت، انتقال اشتراک و تغییر نام پرونده‌های نیازمند نام‌گذاری.
- `scripts/tests/manual-ledger.php`, `scripts/tests/manual-ledger-migration.php`, `scripts/tests/manual-ledger-web-bot.php`.

تغییر‌یافته:
- `src/Admin/Reporting/ManualSaleProvisioning.php` — ثبت `person_id` و در حالت ledger فقط charge روی تحویل موفق در همان تراکنش؛ تحویل ناموفق/در انتظار بدون charge؛ حذف/تمدید با سرویس ledger.
- `src/Admin/Reporting/ManualSales.php` — برگشت مالی حذف سفارش/اشتراک در حالت ledger، سازگاری full group-by با ستون جدید.
- `src/Admin/Reporting/ManualSalesDossierSchema.php` — تحمل ستون‌های اضافهٔ ledger بدون شکستن inspect/install قدیمی.
- `src/Admin/Telegram/Handlers/ManualSaleConversation.php` — مسیر قدیمی دست‌نخورده برای نصب‌های unmigrated و گفت‌وگوی جدید ledger: منو فروش/تمدید/مشتریان/گزارش، جست‌وجوی شخص با بدهی و ساخت شخص جدید با هشدار مشابه، تأیید نهایی با خلاصه، پرداخت/تعدیل در پرونده، بازگشت/لغو در همه مراحل، callback تکراری بی‌اثر.
- `panel/manual_sales.php`, `panel/manual_sales_people.php` — هدایت به صفحه‌های ledger بعد از `ManualLedger::active`.
- `scripts/manual-sales.php` — دستورهای `ledger-install`, `ledger-check|ledger-status`, `ledger-migrate [--dry-run] [--backup=<path>]`.

## اجرای عملیاتی پیشنهادی (بدون اجرا روی staging/Production)

```bash
php scripts/manual-sales.php install
php scripts/manual-sales.php ledger-install
php scripts/manual-sales.php ledger-migrate --dry-run --backup=storage/backups/manual-sales-before.json
php scripts/manual-sales.php ledger-migrate --backup=storage/backups/manual-sales-before.json
```

در کد، نصب جدول‌های جدید از `ManualLedgerSchema::install($pdo)` و فعال شدن جریان جدید فقط وقتی `ManualLedger::active($pdo)` (یعنی مهاجرت با اختلاف صفر commit شده) باشد. قبل از مهاجرت، UI/ربات قدیمی و تست‌های قدیمی بدون تغییر رفتار کار می‌کنند. توقف نوشتن با `ManualReceiptControl` (generation تهی) در همهٔ نوشتن‌های ledger رعایت می‌شود و نصب دوبارهٔ schema وضعیت pause را عوض نمی‌کند.

## خروجی تست‌های نهایی (PHP 8.2.12، MariaDB 10.4.32 محلی 127.0.0.1:3307، دیتابیس موقت خالی برای هر اجرا)

```text
manual-ledger [utf8mb4_unicode_ci] EXIT=0
Manual ledger: schema, append-only triggers, charge/payment/adjust/price/delete, FIFO/explicit allocation, reversal, idempotency, locks, reports, web validation/escaping/access passed.

manual-ledger-migration [utf8mb4_unicode_ci] EXIT=0
Manual ledger migration: dry-run, backup, discrepancy stop, exact zero-diff reconciliation, debt orders, historical payments, reversals, flagged people and repeat idempotency passed.

manual-ledger-web-bot [utf8mb4_unicode_ci] EXIT=0
Manual ledger web/bot: Telegram menu, Persian search, dossier, FIFO payment idempotency, creditor confirmation, similar-name warning, renew/duplicate hint, cancel/stepback, access boundary, report, successful/failed delivery charge integration passed.

manual-ledger [utf8mb4_general_ci] EXIT=0
Manual ledger: schema, append-only triggers, charge/payment/adjust/price/delete, FIFO/explicit allocation, reversal, idempotency, locks, reports, web validation/escaping/access passed.

manual-ledger-migration [utf8mb4_general_ci] EXIT=0
Manual ledger migration: dry-run, backup, discrepancy stop, exact zero-diff reconciliation, debt orders, historical payments, reversals, flagged people and repeat idempotency passed.

manual-ledger-web-bot [utf8mb4_general_ci] EXIT=0
Manual ledger web/bot: Telegram menu, Persian search, dossier, FIFO payment idempotency, creditor confirmation, similar-name warning, renew/duplicate hint, cancel/stepback, access boundary, report, successful/failed delivery charge integration passed.

OLD manual-sales EXIT=0
Order, dossier, report and Telegram partial receipt projections agree.

OLD manual-sales-dossier EXIT=0
M01.3 dossier: schema guard, explicit attribution, receivables, exact totals and pagination passed.

OLD manual-sales-assignments EXIT=0
M01.4 dossier: schema preflight, compatible upgrade, homonyms, reviewed assignments, stale and replay rejection, audit rollback and owner isolation passed.

OLD manual-sale-receipts EXIT=0
M01.5c receipts: pause drain, read-only totals, replay, stale generation, reversal, concurrency and managed reconciliation passed.

OLD manual-receipt-readiness EXIT=0
M01.5 readiness: exact integer toman, cursor, journal replay, legacy parity, blocked rows and consistent audit passed.
```

همچنین `scripts/tests/v1-08.php` روی دیتابیس موقت تازه سبز شد:
`V1.08 manual sale bot receipts, history, assignments, dossiers, debtor filter and access boundaries passed.`
`git diff --check` بدون خروجی و `php -l` روی همهٔ فایل‌های PHP تغییر‌یافته/جدید بدون خطا بود.

## پوشش تست‌های جدید (خلاصه)

- هویت بدهی = SUM(amount) و سه عدد جدا (فروش تحویل‌شده/وصول/بدهی) با فرمول دقیق.
- تریگرهای append-only برای ledger و allocation؛ UNIQUE idem؛ UNIQUE charge per order.
- charge فقط برای سفارش تحویل‌شده و یک‌بار؛ idempotency دوبارکلیک/تکرار callback در سرویس و ربات؛ ادغام موفق/ناموفق با `ManualSaleProvisioning`.
- تخصیص FIFO و صریح، وضعیت مشتق سفارش، بستانکار و پرداخت اضافه، برگشت پرداخت + برگشت allocation، idempotency برگشت.
- حذف سفارش با `charge_reversal` (و برگشت تعدیل همان سفارش)، جلوگیری از برگشت دوم.
- اصلاح قیمت فقط با اختلاف `manual_increase/manual_decrease` و ارجاع سفارش.
- کاهش بیشتر از بدهی فقط با تأیید صریح بستانکار؛ دلیل اجباری.
- جست‌وجوی فارسی/ارقام فارسی، همنام بدون ادغام، هشدار مشابه، جدول بدون N+1.
- انتقال مالکیت اشتراک با دو worker هم‌زمان و جهت مخالف (بدون deadlock) و حفظ بدهی سفارش‌های قبلی نزد شخص قبلی.
- مهاجرت: dry-run بدون نوشتن، پشتیبان، توقف در اختلاف، تطبیق صفر اختلاف برای هر شخص و کل، تبدیل `debt` به `manual_increase`، پرداخت تاریخی/برگشتی، پرچم نیازمند نام‌گذاری، عدم ادغام مشتری هم‌نام، تکرار بدون تکرار سطر.
- وب/ربات: CSRF field و رد توکن نادرست، escape XSS نام/دلیل، دسترسی فقط administrator، گفت‌وگوی ربات با آپدیت ساختگی، منو/جست‌وجو/پرونده/پرداخت/تعدیل/تمدید/لغو/بازگشت.
- توقف نوشتن با `ManualReceiptControl` و حفظ pause در نصب دوبارهٔ schema.

## ریسک‌ها و یادداشت برگشت

- Production HOLD است؛ push و استقرار staging انجام نشد و باید با هماهنگی بستهٔ سورش انجام شود.
- حذف سفارش پرداخت‌شده در دفتر کل append-only فقط charge (و تعدیل‌های همان سفارش) را برمی‌گرداند؛ پرداخت ثبت‌شده به‌عنوان اعتبار (بستانکار) شخص می‌ماند و سطر پرداخت حذف/تغییر نمی‌شود. این با «بدهی نباید بماند» سازگار است ولی با گزارش قدیمی که دریافت سفارش حذف‌شده را کنار می‌گذاشت تفاوت نمایشی دارد.
- مهاجرت روی داده‌ای که هم‌زمان نوشتن جدید دارد باید در توقف نوشتن (`ManualReceiptControl` pause یا پنجرهٔ توقف) اجرا شود؛ backup پیش از اجرای غیر dry-run به‌صورت پیش‌فرض در `storage/backups/manual-sales-before-ledger-<زمان>.json` نوشته می‌شود.
- کد مسیر قدیمی برای نصب‌های unmigrated حفظ شده تا تست‌های موجود سبز بمانند؛ پس از `ledger-migrate` موفق، UI/ربات فقط ledger را می‌نویسند/می‌خوانند.
- جدول‌های قدیمی (`admin_manual_sale_payment`, `admin_manual_sale_price`, `admin_manual_order_debtor`, بخش مالی `admin_manual_person_event` و پیوندهای قدیمی) حذف نشدند و برای خواندن/برگشت مهاجرت باقی‌اند.
- برگشت: فایل backup JSON جدول‌های قدیمی را نگه می‌دارد؛ جدول‌های ledger با تریگر append-only محافظت می‌شوند و بازگشت کامل به حالت قبل نیازمند restore پشتیبان DB/app است (طبق رویهٔ عملیاتی).
- تست واقعی روی MySQL 8 اجرا نشد (محیط محلی MariaDB 10.4.32 بود)؛ نحو generated column و window function با MySQL 8 سازگار است ولی پیش از استقرار staging یک اجرای smoke مطلوب است.
