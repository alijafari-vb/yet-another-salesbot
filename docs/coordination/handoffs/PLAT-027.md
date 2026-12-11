# PLAT-027 — رجیستری دامنه‌بندی‌شده و فهرست ثبت‌های بات نمایندگی

**نقش** A3 · **مبنا** `d9c5ad90fb4475b9fb52d32da333bb9b6fb260dd` (SETUP-031) · **شاخه** `agent/a3/PLAT-027`. [کارت](../tasks/PLAT-027.md) · [دستور A5](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7638809900)

## پذیرش و مرز قابلیت

| قابلیت | مبنا و شواهد تحویل | بخش باقی‌مانده |
| --- | --- | --- |
| A01 | `botsaz` شناسهٔ ردیف و کاربر ثبت‌شده دارد. مدل جدید رجیستری کلید صریح tenant، فروشگاه و مرجع opaque بات را در جدول fixture با تطابق بایتی و revision تغییرناپذیر می‌خواند. درج یکسان نتیجهٔ duplicate و revision ناسازگار خطای تعارض می‌دهد. [شمای قدیمی](../../../table.php#L3284-L3297) · [رجیستری](../../../src/Core/Agency/BotRegistryRepository.php) | اثبات binding در registry معتبر، نحوهٔ صدور و نگهداری مرجع، و provisioning در تحویل بعدی. دادهٔ قدیمی منبع نگاشت tenant نیست. |
| A02 | مدیر کل از صفحهٔ درخواست نمایندگی به فهرست خواندنی جدید می‌رسد. مسیر با کنترل موجود مدیریت، فقط GET و HEAD می‌پذیرد. فهرست ۲۰ ردیفی فقط شناسهٔ ثبت، شناسهٔ کاربرِ ثبت‌شده، نام بات و زمان را می‌خواند. [مدل فهرست](../../../src/Admin/Agents/AgentBotInventory.php) · [صفحهٔ مدیر](../../../panel/agent_registry.php) | ورود نماینده، عضویت مدیریتی و مجوز خواندن یا نوشتن per-store به منبع و سیاست قابل اثبات نیاز دارند. |
| A10 | فهرست ثبت را به‌عنوان شاهد ثبت نمایش می‌دهد. تکرار نام ASCII بات با مقایسهٔ بدون حساسیت به حروف و تکرار شناسهٔ کاربر با مقایسهٔ دقیق بایت‌ها در کل فهرست بررسی می‌شوند. دادهٔ بدشکل و وضعیت عملیات و عضویت نامشخص‌اند. [مسیر ثبت و قالب زمان](../../../src/Api/Management/AgentBotManagement.php#L99-L108) | وضعیت معتبر عضویت، تمدید و تعلیق و رابطهٔ آن با وضعیت عملیاتی بات همچنان به سیاست مصوب نیاز دارند. |

- ثبت legacy بدون join کاربر نمایش داده می‌شود. از یک شناسهٔ رشته‌ای ثبت‌شده نمی‌توان نقش یا مالکیت را نتیجه گرفت. زمان با قالب دقیق مسیر ثبت و بدون فرض منطقهٔ زمانی نمایش داده می‌شود. نمای جدید هدر مستقل و پیوند بازگشت دارد و هنگام مرور درخواست تبلیغ یا provider ایجاد نمی‌کند. روی مسیر قبلی، تغییر فقط پیوند ثابت است.
- قرارداد رجیستری با `StoreContext` صریح کار می‌کند. خواندن کلید دقیق است و درج به تراکنش فراخواننده نیاز دارد. خواندن قفل‌دار فقط بعد از خطای ۱۰۶۲ انجام می‌شود تا duplicate با snapshot قدیمی طبقه‌بندی نشود. خطای قفل یا خواندن از موتور به فراخواننده می‌رسد. شمای باینری و حدود بایت صرفاً fixture هستند. بازگردانی این commit به تغییر داده یا migration نیاز ندارد.

## شواهد اجرا

- **PHP و SQL**. هر دو رگرسیون جدید روی PHP 8.2.36 و 8.4.28 با MariaDB 11.4.14 و MySQL 8.0.46 گذشتند. رجیستری جدایی tenant/store، بزرگی حروف، نمایش معادل Unicode، حدود ۲۵۵/۱۲۸ بایت، درج یکسان، تعارض، خواندن snapshot، خطای ۱۲۰۵ بین دو اتصال و rollback، و خطای بومی خواندن جدول ناموجود را پوشش داد. syntax check هفت فایل، PLAT-006، PLAT-018 و ۱۱ آزمون verifier نیز گذشتند. [آزمون رجیستری](../../../scripts/tests/plat-027-bot-registry.php)
- **مرورگر**. Chromium 156 با Playwright 1.65.2 روی هر دو موتور، مسیر واقعی قبل و بعد را برای سه حالت صفحهٔ درخواست مقایسه کرد. فرم‌ها پس از عادی‌سازی CSRF و SQL درخواست‌ها برابر بودند. فهرست برای مهمان و نقش‌های پشتیبانی و فروشنده بسته بود و مدیر با صفحه‌بندی، حالت خالی، خواندن ناموفق ۵۰۳، بازیابی، دادهٔ بدشکل و تکرار میان صفحات آزموده شد. HEAD موفق و POST در مسیر جدید ۴۰۵ بود. هیچ ستون خصوصی در SQL فهرست یا مقدار ساختگی خصوصی در HTML ظاهر نشد. چهار چیدمان ۳۲۰، ۴۲۵، ۱۰۲۴ و ۱۲۸۰ با RTL/LTR، روشن/تاریک و تمرکز صفحه‌کلید گذشتند. [fixture پایگاه و HTTP](../../../scripts/tests/plat-027-agent-inventory.php) · [آزمون مرورگر](../../../scripts/tests/plat-027-agent-inventory.cjs)
- **هزینه و طرح اجرا**. هر صفحهٔ پر ۴ دستور خواندنی فهرست دارد، شامل شمار، صفحه و دو تجمیع تکرار. صفحهٔ واقعاً خالی یک خواندن دارد. روی ۱۰٬۰۰۰ ردیف، میانۀ صفحهٔ اول و آخر ۷٫۲۵۸ ms در MariaDB (۶٫۰۲۴ تا ۲۱٫۱۶۷) و ۷٫۱۲۳ ms در MySQL (۷٫۰۳۹ تا ۸٫۱۷۰) بود. ترتیب صفحه از PRIMARY استفاده کرد. تجمیع‌ها در هر دو موتور scan داشتند و در شمارش نیز MariaDB از scan و MySQL از PRIMARY استفاده کرد. خروجی به ۲۰ ردیف و فقط کلیدهای قابل نمایش صفحه محدود است. هزینهٔ scan و OFFSET عمیق تابع اندازهٔ جدول است. اضافه‌کردن شاخص یا تغییر شمای زنده در این تحویل نیست. میانهٔ خواندن کلید رجیستری در fixture به‌ترتیب ۳۴۲٫۳۵ و ۳۲۷٫۶۲ µs بود.

## بازتولید

آزمون PHP با DSN محلی و دو پایگاه خالی `faoxima_plat_027_bot_registry` و `faoxima_plat_027_agent_inventory` اجرا می‌شود. قبل از هر فرمان، `FAOXIMA_TEST_DSN` را به پایگاه متناظر و `FAOXIMA_TEST_DB_USER` و `FAOXIMA_TEST_DB_PASSWORD` را به حساب همان fixture تنظیم کنید. گزینهٔ `--benchmark` به هر دو فرمان افزوده می‌شود.

```sh
php scripts/tests/plat-027-bot-registry.php --benchmark
php scripts/tests/plat-027-agent-inventory.php --benchmark
```

برای مرورگر، `before_dsn` و `after_dsn` را روی پایگاه‌های خالی loopback با نام‌های `plat027_before` و `plat027_after` و قالب `mysql:host=127.0.0.1;port=3306;dbname=plat027_after;charset=utf8mb4` بگذارید.

```sh
review_dir=$(mktemp -d)
git worktree add --detach "$review_dir/base" d9c5ad90fb4475b9fb52d32da333bb9b6fb260dd
test_file="$PWD/scripts/tests/plat-027-agent-inventory.php"
FAOXIMA_TEST_DSN="$after_dsn" php "$test_file" --prepare-web "$review_dir/after"
FAOXIMA_TEST_DSN="$before_dsn" PLAT027_SOURCE_ROOT="$review_dir/base" \
  php "$test_file" --prepare-web "$review_dir/before"
mkdir "$review_dir/after-sessions" "$review_dir/before-sessions"
FAOXIMA_TEST_DSN="$after_dsn" php -d display_errors=0 -d session.save_path="$review_dir/after-sessions" \
  -S 127.0.0.1:38251 -t "$review_dir/after" "$test_file" &
after_pid=$!
FAOXIMA_TEST_DSN="$before_dsn" php -d display_errors=0 -d session.save_path="$review_dir/before-sessions" \
  -S 127.0.0.1:38252 -t "$review_dir/before" "$test_file" &
before_pid=$!
trap 'kill "$after_pid" "$before_pid"' EXIT
PLAT027_URL=http://127.0.0.1:38251 PLAT027_BEFORE_URL=http://127.0.0.1:38252 \
  PLAT027_SCREENSHOTS="$review_dir/screens" node scripts/tests/plat-027-agent-inventory.cjs
```

شش تصویر شامل چهار چیدمان و وضعیت خالی و خطا تولید می‌شوند. fixture مرورگر با ضبط SQL و تزریق خطای خواندن کار می‌کند. نتیجهٔ empty در مرورگر با COUNT روی مجموعهٔ تهی و در آزمون PHP با جدول واقعاً خالی بررسی شد.

## مقایسهٔ منابع پین‌شده

- AmoBot از رده و query فعال‌بودن بات برای آمار برنامه استفاده می‌کند و فهرست درخواست را صفحه‌بندی می‌کند. YASB در رجیستری legacy فقط وجود ثبت را می‌بیند و مقایسهٔ تکرار را به فیلدهای مجاز محدود می‌کند. [AmoBot `c24cfe9`](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Agency/Services/AgencyDirectory.php#L43-L77) · [MIT](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)
- ShopVPN context را در middleware از پایگاه بات انتخاب می‌کند و در پایان بازمی‌گرداند. قرارداد YASB برای هر فراخوانی یک scope صریح می‌خواهد. [ShopVPN `0963918`](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/tenant_ctx.py#L78-L86) · [Source-Available Network Copyleft v1](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE)
- MirzaBot در شمای `botsaz` فیلدهای عمومی ثبت را کنار داده‌های عملیاتی نگه می‌دارد. انتخاب صریح ستون‌ها در YASB مرز نمایش را مستقل می‌کند. [MirzaBot `e4b7f8f`](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/db/tables/botsaz.php#L3-L14) · [AGPL-3.0](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE)

تطبیق مراجع از روی سورس و مجوز بود. اعداد اجرا از fixture محلی YASB هستند.
