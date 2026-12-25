# شاهد بازطراحی فروش دستی YASB309 (دفتر کل append-only)

شاخه: `openbot/309-manual-sales` در worktree `C:/Users/ali/OpenBot/Shared/YASB309-manual-sales`
مبنا: `d691781` (شامل C01). Production همچنان HOLD؛ هیچ push/استقرار staging، پرداخت، اکانت یا دادهٔ واقعی لمس نشد. تمام تست‌ها با دادهٔ مصنوعی و پایگاه‌های موقت محلی انجام شد.

## commitها

- `78214d9` — `feat(manual-sales): add append-only person ledger and migration services`
- `94d97af` — `feat(manual-sales): rebuild web and Telegram flows on the shared ledger`
- `d064c12` — `test(manual-sales): cover ledger, migration, web and bot flows`
- `91d0948` — `fix(manual-sales): serialize ledger writes and harden migration`
- `b4eacd5` — `fix(manual-sales): enforce CSRF guards on manual sales panels`
- `ab545e5` — `fix(manual-sales): require creditor confirmation and show person credit`
- `2f4ff8b` — `test(manual-sales): cover ledger races, migration pause and creditor flows`
- `035bc8e` — `fix(manual-sales): lock deletion targets and transfer owners before reads`
- `4f4b07e` — `test(manual-sales): cover concurrent deletion and subscription lock races`
- `407d44d` — `fix(manual-sales): resolve subscription owner before locking deletion`
- `957d94d` — `test(manual-sales): cover placeholder, legacy link and transfer retry paths`
- این سند در commit مستندات روی همین شاخه ثبت شد (SHA نهایی در گزارش تحویل).

## رفع نکات نهایی کیان

- **مالک/placeholder اشتراک بدون شخص:** `prelockedPeopleForTarget` برای حذف اشتراک همان `ManualPeople::ownerForSubscription` را قبل از تراکنش صدا می‌زند؛ بنابراین placeholder ساخته یا مالک موجود خوانده می‌شود و همان شناسه قبل از اولین خواندن داخل تراکنش قفل می‌شود. دیگر حذف اشتراک بدون شخص با تعارض کاذب رد نمی‌شود.
- **پیوند قدیمی `admin_manual_subscription_person`:** چون حل مالک از همان `ownerForSubscription` می‌آید، مسیر پیوند قدیمی هم قبل از قفل دیده می‌شود؛ تست اختصاصی با جدول پیوند و reversal کامل اضافه شد.
- **تست retry انتقال مالک:** worker انتقال با مالک اولیه خوانده‌شده وارد صف قفل می‌شود، مالک در فاصلهٔ خواندن تا قفل به شخص دیگری تغییر می‌کند، تراکنش اول با `transfer_owner_changed` برمی‌گردد و تلاش دوم با مالک تازه موفق می‌شود و `previous_person_id` درست را در meta ثبت می‌کند.
- **تست‌ها:** هر سه تست جدید (`manual-ledger`, `manual-ledger-migration`, `manual-ledger-web-bot`) روی `utf8mb4_unicode_ci` و `utf8mb4_general_ci` و تست‌های قدیمی `manual-sales`, `manual-sales-dossier`, `manual-sales-assignments`, `manual-sale-receipts`, `manual-receipt-readiness`, `v1-08` سبز شدند. MySQL 8 و CLI end-to-end همچنان طبق توافق باز است.


## رفع بازبینی مجدد کیان

- **`ManualSales::retireOrders` و مسیر حذف:** اشخاص هدف (سفارش یا همهٔ سفارش‌های اشتراک، شامل قیمت اشتراک وقتی `person_id` سفارش خالی است) خارج از تراکنش و فقط برای خواندن شناسایی می‌شوند؛ داخل تراکنش ابتدا `lockPeople`، سپس کنترل نوشتن و بعد از آن خواندن سفارش‌ها انجام می‌شود. بعد از قفل، ست اشخاص حل‌شده دوباره مقایسه می‌شود و اگر با ست قفل‌شده برابر نباشد عملیات با خطا متوقف و تراکنش rollback می‌شود. `ManualSales::deleteOrder` هم در حالت ledger فعال اشخاص را قبل از کنترل قفل می‌کند و سپس مثل قبل به‌دلیل فعال بودن ledger رد می‌شود؛ ترتیب قفل شخص→کنترل→سفارش رعایت شد.
- **انتقال اشتراک (`ManualPeople::transferSubscription`):** خواندن اولیه فقط برای انتخاب قفل است؛ داخل تراکنش مالک فعلی با `FOR UPDATE` دوباره خوانده می‌شود و اگر با ست قفل‌شده یکی نبود تراکنش rollback و با مالک تازه دوباره تلاش می‌شود (حداکثر ۵ بار). شناسهٔ idempotent و ثبت meta حفظ شد.
- **تست‌های هم‌زمانی جدید:** پرداخت هم‌زمان در برابر حذف سفارش بدون تأیید (باید رد شود و تخصیص/مانده حفظ شود)، پرداخت هم‌زمان در برابر حذف اشتراک با سفارش دارای `person_id` خالی (باید با قفل مالک اشتراک رد شود و بستانکار نسازد)، توقف در تغییر ست اشخاص بعد از قفل، و رد شدن حذف مستقیم قدیمی پس از مهاجرت. worker اول با خط `READY` همگام می‌شود و تست روی هر دو collation پایدار است (۶ اجرای پی‌درپی `manual-ledger` روی `utf8mb4_general_ci` هم سبز شد).
- **وضعیت بازهای توافق‌شده:** MySQL 8 در دسترس نیست و اجرای end-to-end CLI با `config.php` این worktree انجام نشد؛ طبق پیام کیان این دو مورد فعلاً لازم نیستند.


## رفع بازبینی کیان (روی commitهای جدا)

- **مسدودکننده هم‌زمانی ledger:** در `ManualLedger::txLockPersons` ابتدا `lockPeople` (قفل صفتی شخص به ترتیب صعودی) و بعد `assertWritingAllowed` اجرا می‌شود؛ سایر خواندن‌های گارد در `append` هم بعد از قفل هستند. `assertWritingAllowed` در تراکنش، قفل مشترک ردیف کنترل را با `LOCK IN SHARE MODE` می‌گیرد تا pause از نوشتن در جریان جلوتر نزند. مسیر `ManualSaleProvisioning::complete` هم قفل شخص را پیش از کنترل و ردیف سفارش می‌گیرد و `ManualSales::removeSubscription` برای ledger فعال اشخاص را قبل از assert قفل می‌کند. تست دو اتصال واقعی (coordinator قفل شخص را نگه می‌دارد تا دو worker در انتظار قفل بمانند) برای پرداخت هم‌زمان (۱۰۰+۱۰۰ روی سفارش ۱۰۰: تخصیص ۱۰۰ و اعتبار ۱۰۰)، کاهش دستی هم‌زمان (یکی پذیرفته و یکی رد بستانکار) و برگشت پرداخت هم‌زمان (یکی اعمال و یکی رد `InvalidArgumentException`) اضافه شد.
- **CSRF:** `Csrf::fx_csrf_guard()` در `panel/manual_sales.php`، `panel/manual_sales_people.php` و گاردهای داخل `panel/manual_sales_ledger.php` و `panel/manual_sales_people_ledger.php` صدا زده می‌شود.
- **توقف نوشتن پیش از پشتیبان مهاجرت:** `ManualSalesMigration::run` خارج از تراکنش باز اجرا می‌شود، ابتدا `ManualReceiptControl::setAccepting(false)` را commit می‌کند و سپس پشتیبان می‌گیرد؛ در `finally` وضعیت قبلی کنترل برمی‌گردد (اگر از قبل pause بود، pause می‌ماند). در خطای غیرمنتظره هم rollback و بازگشت کنترل تست شد. تست probe تأیید می‌کند هنگام خواندن `admin_manual_subscription` برای پشتیبان، کنترل از اتصال دوم pause دیده می‌شود.
- **رمز لینک در پشتیبان:** در backup JSON ستون `admin_manual_subscription.link` با `null` جایگزین و در `redacted_columns` ثبت می‌شود؛ فایل با `umask(0077)` و `chmod 0600` روی POSIX محدود می‌شود. تست تأیید می‌کند متن لینک در فایل نباشد، ردیف پشتیبان `link => null` داشته باشد، لینک زندهٔ دیتابیس و لینک اشتراک پس از مهاجرت سالم بمانند و روی POSIX مجوز 0600 باشد (ویندوز چک مجوز POSIX ندارد چون redaction خودش لینک را حذف می‌کند).
- **تأیید صریح بستانکار:** `ManualLedger::reverseOrderForDeleteInTx` و `adjustOrderPrice` و متعاقباً `ManualSaleService::deleteOrder/changePrice/deleteSubscription` در نبود تأیید صریح، حذف سفارش دارای پرداخت/بستانکار، کاهش قیمت زیر پرداخت‌های تخصیص‌یافته و حذف اشتراک با سفارش پرداخت‌شده را رد می‌کنند. فرم‌های سفارش وب چک‌باکس `confirm_creditor` و هشدار بستانکار دارند. ربات ledger و CLI پس از مهاجرت مسیر حذف سفارش/اصلاح قیمت ندارند و سرویس به‌طور پیش‌فرض رد می‌کند؛ مسیرهای قدیمی قبل از مهاجرت دست‌نخورده‌اند.
- **نمایش اعتبار:** هشدار «اعتبار/بستانکار» و تفکیک «تخصیص‌یافته به سفارش / مانده» در جزئیات سفارش و انتخاب مشتری وب، پرونده و بازبینی فروش/تمدید ربات اضافه شد تا سفارش جدید در حضور اعتبار شخص بدون هشدار دریافت دوباره نمایش داده نشود.
- **تاریخچهٔ قیمت:** جدول `admin_manual_sale_price` حذف نشد، در پشتیبان می‌ماند و به دفتر کل کپی نمی‌شود؛ تست نگه‌داشته‌شدن ردیف آن و نبود سطر ledger برای آن اضافه شد.
- **بررسی‌های تکمیلی:** `ManualSaleProvisioning` از نظر قفل/توقف بررسی و تست شد (تحویل موفق یک charge، ناموفق/مشکوک بدون charge، تکراری idempotent، توقف قبل از فراخوانی provider)؛ گاردهای نوشتن قدیمی در `ManualSales`، `ManualSaleProvisioning`، `ManualSalesAssignments` و `ManualSaleReceipts` اضافه شد؛ دسترسی چت خصوصی با role غیرمجاز، گروه و mismatch شناسهٔ چت تست شد؛ نوشتن legacy `ManualSaleReceipts::enable/receive` بعد از مهاجرت رد می‌شود و `receipts-install`/`receipts-enable` در CLI هم fail closed شدند (فرمان‌های read-only و pause/resume کنترل دست‌نخورده‌اند؛ اجرای end-to-end خود CLI با `config.php` این worktree انجام نشد چون اعتبارنامهٔ دیتابیس در آن خالی است و منطق سرویس/اسکریپت تست شد).
- **MySQL 8:** در دسترس نبود؛ نسخهٔ محلی `10.4.32-MariaDB` روی پورت 3307 بود. تست‌های جدید روی هر دو collation `utf8mb4_unicode_ci` و `utf8mb4_general_ci` و تست‌های قدیمی روی `utf8mb4_unicode_ci` مجدداً سبز شدند (همان خروجی‌های بخش قبل، به‌علاوهٔ تست‌های هم‌زمانی/توقف/تأیید بستانکار).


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
- حذف سفارش پرداخت‌شده در دفتر کل append-only فقط charge (و تعدیل‌های همان سفارش) را برمی‌گرداند؛ پرداخت ثبت‌شده به‌عنوان اعتبار (بستانکار) شخص می‌ماند و سطر پرداخت حذف/تغییر نمی‌شود. اکنون این عمل و کاهش قیمت زیر پرداخت‌ها فقط با تأیید صریح بستانکار انجام می‌شود و UI/ربات هشدار اعتبار را نشان می‌دهد.
- مهاجرت خودش نوشتن را قبل از پشتیبان متوقف و بعد از تطبیق/خطا برمی‌گرداند؛ با این حال اجرای آن باید در پنجرهٔ عملیاتی و با پشتیبان کامل DB/app انجام شود. پشتیبان JSON به‌صورت پیش‌فرض در `storage/backups/manual-sales-before-ledger-<زمان>.json` نوشته می‌شود و لینک اشتراک در آن redact است.
- کد مسیر قدیمی برای نصب‌های unmigrated حفظ شده تا تست‌های موجود سبز بمانند؛ پس از `ledger-migrate` موفق، UI/ربات فقط ledger را می‌نویسند/می‌خوانند.
- جدول‌های قدیمی (`admin_manual_sale_payment`, `admin_manual_sale_price`, `admin_manual_order_debtor`, بخش مالی `admin_manual_person_event` و پیوندهای قدیمی) حذف نشدند و برای خواندن/برگشت مهاجرت باقی‌اند.
- برگشت: فایل backup JSON جدول‌های قدیمی را نگه می‌دارد؛ جدول‌های ledger با تریگر append-only محافظت می‌شوند و بازگشت کامل به حالت قبل نیازمند restore پشتیبان DB/app است (طبق رویهٔ عملیاتی).
- تست واقعی روی MySQL 8 اجرا نشد (محیط محلی MariaDB 10.4.32 بود)؛ نحو generated column و window function با MySQL 8 سازگار است ولی پیش از استقرار staging یک اجرای smoke مطلوب است.

## نقشه‌برداری UI/UX (رفع `plan` CI)

دو فایل پنل جدید `panel/manual_sales_ledger.php` و `panel/manual_sales_people_ledger.php` به فهرست `sources` ردیف `OP-03` در `docs/recovery/UI-UX/audit.tsv` اضافه شدند تا `check_audit.py` (job `plan`) آن‌ها را «Unmapped files in monitored directories» حساب نکند. `python3 docs/recovery/UI-UX/check_audit.py` بعد از تغییر با موفقیت اجرا شد.

## سازگاری MariaDB 11.4 / MySQL 8 برای `charge_order`

CI روی MariaDB 11.4 در ساخت جدول `admin_manual_ledger` خطای `1901` داد: `IF(kind='charge', order_id, NULL)` در `GENERATED ALWAYS AS` مجاز نیست. ستون `charge_order` به ستون سادهٔ nullable تغییر کرد و `ManualLedger::append` مقدار آن را فقط برای ردیف `kind='charge'` برابر `order_id` و برای بقیه `NULL` می‌گذارد؛ `UNIQUE KEY uniq_aml_charge (charge_order)` همان تضمین «حداکثر یک charge برای هر سفارش» را روی MariaDB 10.4/11.4 و MySQL 8 حفظ می‌کند و تریگرهای append-only هم دست‌نخورده‌اند.

## تشخیص آمادگی با کاربر محدود اپ

`ManualLedgerSchema::ready()` برای شمارش تریگرها به `information_schema.TRIGGERS` نگاه می‌کرد؛ کاربر محدود `lab` (بدون مجوز TRIGGER روی جداول جدید) صفر تریگر می‌بیند و `ledger-status`/`active()` نادرست false می‌شد. اکنون `install()` پس از ساخت تریگرها نشانگر `schema=1` را در `admin_manual_ledger_meta` می‌نویسد و `ready()` در صورت دیده‌نشدن تریگرها (به‌خاطر محدودیت مجوز) به همان نشانگر تکیه می‌کند. این تغییر بدون نیاز به گسترش دسترسی‌های DB، مسیرهای وب/ربات را برای کاربر محدود فعال می‌کند.

## محافظت از دسترسی مستقیم به فایل‌های include پنل

`panel/manual_sales_ledger.php` و `panel/manual_sales_people_ledger.php` فقط باید از صفحهٔ والد (`manual_sales.php` / `manual_sales_people.php`) بعد از احراز هویت administrator include شوند. درخواست مستقیم مرورگر به این دو فایل در staging به‌ترتیب ۵۰۰ و ۵۰۳ می‌داد؛ در ابتدای هر دو فایل گارد `isset($pdo, ...)` اضافه شد که درخواست مستقیم را با ۳۰۳ به صفحهٔ والد (و مسیر ورود) هدایت می‌کند.
