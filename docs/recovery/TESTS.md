# شواهد آزمون R0.1

اجرا در Cloud ایزوله با PHP 8.2.35 از Dockerfile پروژه، MariaDB 11.4.14 و Chromium 156.0.8078.79. هیچ محیط عملیاتی یا نصب مشتری به fixture متصل نشده است.

| مبنا | فرمان و دامنه | نتیجه |
| --- | --- | --- |
| `5ff56945` | `php scripts/tests/{manual-sales,subscription-parity,operation-recovery,subscription-refunds}.php`، هر اجرا با schema مستقل و یک فایل در هر فرمان | ۴/۴ PASS |
| `982cf236` | حلقه PHP مشابه `regression.yml` با سه سرور loopback وب، یک schema برای هر فایل و پنج سناریوی نرخ ارز | ۲۴/۲۴ PASS در PHP و MariaDB مذکور |
| `ff3021e9` | `php scripts/tests/<fixture>.php` با نام‌های `faoxima_*` دقیق CI و 127.0.0.1. manual-sales، PLAT-030/033، CORE-041/042/043/044، legacy claims، REL-042/043/044، CORE-034 journal، CORE-027، REL-025/026 و CORE-054 | ۱۶/۱۶ PASS. CORE-054 خرید/تحویل و بازیابی loopback، خرید recovery با یک GET به ID دقیق. زمان نمونه ۴۸٫۷۲ms است و benchmark تولید نیست. |
| `53c7f494` | `php scripts/tests/core-054-v1-acceptance.php` با schema اختصاصی exact | PASS. `rebecca-legacy-claims.php` در این ref وجود ندارد. `rel-054-v1-acceptance.php` در تصویر اولیه در توقف process isolation به دلیل نبود ابزار CLI/افزونه رسید؛ مرجع نتیجه نصب واقعی همچنان باز است. |
| `5ff56945` و `982cf236` | `CHROMIUM_BIN=/usr/bin/chromium node scripts/tests/miniapp-subscriptions.cjs` | PASS هر دو. اشتراک، پیگیری پرداخت، ادامه انتقال پس از reload و checkout در fixture مرورگر. |
| prototype recovery | `CHROMIUM_BIN=/usr/bin/chromium node docs/recovery/prototype/smoke.cjs` | PASS. ثبت فروش، partial، جلوگیری از over-settlement، ابطال، پیش‌نمایش تمدید، صف و ادامه همان پرداخت. ۳۲۰، ۳۹۰، ۷۶۸ و ۱۴۴۰ پیکسل؛ کنترل خطای JS و overflow. |
| schema خام | `php table.php` و `mariadb < docs/recovery/schema/catalog.sql` برای هر چهار درخت در DB ایزوله | metadata تولید شد. شمارش و جزئیات در [catalog](schema/). تلاش legacy برای تنظیم webhook به شبکه بیرونی نرسید. |
| مستندات | کنترل انطباق ۵۱ ID با registry، فایل‌های پیوند نسبی، `git diff --cached --check`، `node --check` JS | PASS |

برای اجرای آزمون‌های guarded V1 از host alias یا نام شاهد ابتکاری استفاده نکن. fixtureهای guarded به دلیل نام/loopback دقیق در اجرای اول از شروع خودداری کردند و پس از اجرای مجدد با namespace شبکه DB آزمایشی پاس شدند. Fixtureهای UI فعلی PHP CLI را برای بخشی از HTML لازم دارند. روی این ماشین اجرای مستقیم V1/next با `spawnSync php ENOENT` متوقف شد. اجرای جایگزین از PHP کانتینری با شبکه قطع استفاده می‌کند. Telegram WebView واقعی، staging واقعی Rebecca، MySQL 8.0، PHP 8.3/8.4، بار واقعی و تطبیق migration با copy نصب‌شده هنوز جزو شواهد این checkpoint نیستند.

## تکمیل شواهد R0.2

- **دریافت جزئی M01.1**. `php -l ReceiptLedger.php`، `php -l smoke.php` و `php docs/recovery/spike/smoke.php` روی schema اختصاصی MariaDB پاس شدند. دو فرایند با یک مانده شروع کردند و فقط یکی اثر داشت. مجموع دقیق، رد دریافت بیش از مانده، idempotency، ابطال تکراری، تفکیک سفارش/tenant و حفظ بدهکار آزموده شد.
- **REL-054 روی next**. در Docker با PHP CLI + pcntl و ابزار Git/setsid/kill، clone معمولی SHA دقیق، namespace شبکه loopback و MariaDB اختصاصی با تنها schema مورد انتظار پاس شد. تلاش دوم با DB مشترک به‌درستی به علت `unexpected_visible_database` رد شد. PASS نهایی acceptance fixture ترکیبی است. نصب فعلی مالک بیرون از این آزمون است.
- **V1 Playwright**. مجموعه مسیرهای اصلی تا EXP-051 و سه آزمون storefront/purchase پاس شدند. EXP-036 در wrapper کانتینر بدون شبکه به loopback مرورگر نمی‌رسید. اجرای مستقل با PHP محلی و HTML واقعی seed در چهار layout پاس شد. صفحه آزمایشی شش GET ایستا و یک read داشت و دارایی‌های gzip برابر ۷٬۳۳۱ بایت شدند. این preview شاهد checkout عمومی واقعی نیست.
- **کش گرم**. `CHROMIUM_BIN=/usr/bin/chromium node docs/recovery/cache-check.cjs`، در هر دو SHA URL وارد‌شده `state.js?v=0.0.52` است. Chromium با ماژول کش قدیمی خطای named export برای `getSession` داد و با blob V1 موفق شد. تست انتخاب blob قدیمی در fixture است. رفتار cache واقعی WebView در staging باز است.
- **ShopVPN pinned و HEAD**. `python3 -m unittest test_accounting_ledger test_web_store_custom test_payg_color test_account_naming` دو checkout مستقل. هر checkout ۲۸ آزمون با ۲ مورد skip. دسته account naming طی اجرا پیام fixture ناقص مربوط به `bulk_gift_items` نیز داشت. این شاهد محدود پول/نمایش/نام‌گذاری است و مهر پذیرش workflow یکپارچه نیست.
- **GitHub Actions روی R0.1**. چهار job روی push و چهار job روی Draft PR سبز شدند. CLI PHP 8.2/8.4، فعالیت MySQL و Mini App. [push](https://github.com/alijafari-vb/yet-another-salesbot/actions/runs/49762393134) · [PR](https://github.com/alijafari-vb/yet-another-salesbot/actions/runs/49762443513)

## شواهد R0.3 · M01.2

- `php scripts/tests/manual-sales.php` روی PHP 8.2.35/MariaDB 11.4 در schema خالی اختصاصی، suite موجود را همراه با M01.2 اجرا می‌کند. مسیرهای `ManualSales::install`، `listing`، `subscription` و `history` مرجع تطبیق مستقل مانده و دریافت هستند. مبلغ خارج از محدوده، علامت paid بدون رسید، انتساب اشتباه و تغییر نقشه بدهکار رد شدند. ترتیب رویدادهای اصلاح مبلغ، receipt actor، timestamp و reason حفظ شدند. انتقال و rollback مالکیت، یک دریافت جزئی با روش و علت، رد support، replay، ابطال و rollback کل batch در suite پوشش دارند.
- `php docs/recovery/spike/smoke.php` روی schema خالی loopback پاس شد. هم‌زمانی دو نویسنده، idempotency، مبلغ نامعتبر و جداسازی tenant دوباره بررسی شدند.
- `php scripts/tests/plat-033-person-order-workflow.php` روی V1 پین‌شده `ff3021e9` با schema اختصاصیِ همان fixture پاس شد. شاهد مستقل نقش و CSRF، تفکیک صاحب اشتراک و بدهکار و حفظ صورت‌حساب Legacy است.

## شواهد R0.4 · R0-09

`python3 docs/recovery/benchmark/run.py --repo /app --dependencies /bench --samples 20` در شبکهٔ جدا با PHP 8.2.35/MariaDB 11.4.14 PASS. CORE-054 در ۲۰ اجرای ثبت‌شده روی هر SHA و یک warmup، همه assertionهای دفتر کیف پول، خرید، تمدید و تحویل بازیابی را پاس کرد. پذیرش و replay webhook واقعی Rialit در PHP مستقیم روی هر دو SHA و Slim/Laravel روی integration بررسی و ردیف‌های صف با payload مصنوعی تطبیق داده شدند. [روش و اعداد](benchmark/README.md) · [داده JSON](benchmark/result.json)

Playwright نمونهٔ پرونده مشتری همان suite اصلی را با دو assertion جدید برای مانده قبل از دریافت و بعد از دریافت پاس کرد. پیش‌نمایش با مبلغ بیش از مانده، نتیجهٔ قابل ثبت نشان نمی‌دهد. [نمونه پنجره دریافت](prototype/screens/receipt-preview.png)

## شواهد R0.5 · M01.3

- `php scripts/tests/manual-sales-dossier.php` در PHP 8.2.35/MariaDB 11.4 روی schema اختصاصی PASS. جدول غایب یا کلید اصلی ناسازگار، فقط انتساب صریح سفارش تحویل‌شده، رد پیوند متعارض، تفکیک صاحب فعلی از بدهکار، جست‌وجوی لفظی و شناسه، مجموع دقیق و صفحه‌بندی پایدار پوشش دارند.
- Chromium با sessionهای آزمایشی ساخته‌شده با `PanelAccess::authenticate` روی مسیر واقعی `/panel/manual_sales_people.php` و CSS پنل PASS. درخواست بدون ورود به login می‌رود و شناسه پرونده را حفظ می‌کند. پشتیبان ۴۰۳ می‌گیرد. جست‌وجو، مجموع ۷۸۰٬۰۰۰ بدهی و ۴۲۰٬۰۰۰ دریافت، حذف سفارش بدون انتساب از پرونده، نمایش مالک جدید و ۴۰۴ برای شناسه نامعتبر آزموده شد. در عرض ۳۹۰، باز و بسته کردن منو و بازگشت به عرض کامل محتوا بررسی شد. [دسکتاپ](screens/dossier-desktop.png) · [موبایل](screens/dossier-mobile.png)
- برای نصب مصنوعی، `table.php` روی DB ایزوله اجرا و قرارداد صریح سه جدول شخص V1 با داده ساختگی seed شد. درخواست‌های مرورگر از حسابی با SELECT روی همان schema استفاده کردند. سه سطر سفارش و مجموع ۱٬۲۵۵٬۰۰۰ بعد از مرور ثابت ماندند. اتصال واقعی Rebecca و مهاجرت عملیاتی جزء این fixture نیستند.
