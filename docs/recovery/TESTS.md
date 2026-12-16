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
