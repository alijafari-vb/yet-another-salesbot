# PLAT-028 — جست‌وجوی ثبت‌های بات نمایندگی برای مدیر نصب

**نقش** A3 · **مبنا** `de41c534db2adf3d4cd09e0fd320e8203bf89f13` (SETUP-032) · **شاخه** `agent/a3/PLAT-028`. [کارت](../tasks/PLAT-028.md) · [دستور A5](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7639713325)

## شواهد A02 و مرز قابلیت

- مبنای PLAT-027 فهرست ثبت‌ها را با ترتیب شناسهٔ نزولی و ۲۰ ردیف در هر صفحه نشان می‌داد. این نسخه روی همان مسیر و همان کنترل دسترسی، جست‌وجوی دقیق نام بات و شناسهٔ کاربرِ ثبت‌شده را اضافه می‌کند. نام ۵ تا ۳۲ نویسهٔ ASCII از حروف، ارقام و زیرخط دارد، یک `@` آغازین اختیاری است و بزرگی حروف اثری بر تطابق ندارد. شناسه رشتهٔ ده‌دهی مثبت با حداکثر ۲۰ رقم ASCII و بدون صفر آغازین است. هر دو مقدار واردشده با AND ترکیب می‌شوند. مقدار خالی صریح یعنی همان فیلتر اعمال نشود. ورودی نامعتبر بعد از کنترل نقش و پیش از هر SQL فهرست، HTTP 422 می‌گیرد. [نمای قبلی](PLAT-027.md) · [جست‌وجوی جدید](../../../src/Admin/Agents/AgentBotInventory.php)
- شمار و ردیف‌ها از فیلتر یکسان با پارامترهای بومی PDO می‌آیند. بازکردن صفحهٔ بعد، شرایط را حفظ می‌کند. ارسال فرم از صفحهٔ اول شروع می‌شود. در نتیجهٔ خالی، خطای ۵۰۳ یا بازنشانی، مدیر مسیر مناسب را می‌بیند. تکرار نام و شناسه از کل فهرست محاسبه می‌شود، از جمله رکوردی که فیلتر جاری کنار گذاشته است. قالب PHP و فرادادهٔ موجود برای حالت بدون فیلتر به‌جز فرم افزوده‌شده همان مقادیر را می‌دهند. [صفحهٔ مدیر](../../../panel/agent_registry.php)
- این شواهد مربوط به کاربری مدیر نصب است. پذیرش میزکار نماینده همچنان به binding معتبر، ورود نماینده و مجوز per-store نیاز دارد. نقش کاربر، وضعیت فعال بات، وب‌هوک و تصمیم‌های چرخهٔ عضویت از جست‌وجوی ثبت نتیجه‌گیری نمی‌شوند. بازگردانی این commit به تغییر داده یا migration نیاز ندارد.

## شواهد اجرا

- آزمون جدید روی PHP 8.2.36 و 8.4.28 و MariaDB 11.4.14 و MySQL 8.0.46 موفق بود. شناسهٔ ۲۰رقمی دقیق، نام در مرز ۳۲ نویسه، نام مشابه، Unicode، فاصله، فیلترهای ناقص و آرایه‌ای، AND، صفحه‌بندی و تکرار خارج از نتیجه بررسی شدند. ورودی نامعتبر صفر دستور فهرست و نتیجهٔ خالی معتبر یک دستور داشت. PLAT-027 روی هر دو موتور، syntax check چهار فایل PHP و دو فایل CJS، PLAT-006، PLAT-018 و ۱۱ آزمون verifier نیز گذشتند. [آزمون جدید و ریزسنجی](../../../scripts/tests/plat-028-agent-inventory-discovery.php)
- Chromium 156 با Playwright 1.65.2 روی هر دو موتور، چهار حالت بدون فیلتر را با مبنا مقایسه کرد. HTML کارت‌ها و صفحه‌بندی، کل نتایج و ترتیب SQL یکسان بودند. مسیر واقعی برای مهمان، پشتیبان و فروشنده پیش از خواندن فهرست بسته ماند. آزمون شامل ارسال با Enter، نگه‌داری فیلتر در صفحهٔ دوم، پاک‌کردن، نتیجهٔ خالی، ورودی نامعتبر، خطای شمارش، خطای ردیف و خطای بررسی تکرار بود. تلاش دوباره فیلتر و شمارهٔ صفحه را حفظ کرد. هیچ درخواست خارجی مشاهده نشد. چهار چیدمان ۳۲۰، ۴۲۵، ۱۰۲۴ و ۱۲۸۰ پیکسل در RTL/LTR و روشن/تاریک، تمرکز قابل مشاهده و هدف لمسی ۴۴ پیکسلی داشتند. آزمون مرورگر PLAT-027 نیز روی MariaDB دوباره گذشت. [آزمون مرورگر](../../../scripts/tests/plat-028-agent-inventory-discovery.cjs)
- ریزسنجی PHP 8.4.28 روی ۱۰٬۰۰۰ ردیف مصنوعی، میانهٔ هفت نوبت ۲۵خواندنی بعد از یک نوبت گرم‌سازی را ثبت کرد. صفحهٔ پر ۴ دستور خواندنی و جست‌وجوی بدون نتیجه ۱ دستور دارد. در EXPLAIN هر دو موتور، مرتب‌سازی فهرست از PRIMARY استفاده کرد و شمار فیلترشده و دو تجمیع تکرار از scan استفاده کردند. برآوردهای طرح بدون فیلتر برای شمار کل و تجمیع‌ها حدود ۱۰هزار ردیف بود. هزینهٔ scan و OFFSET عمیق تابع اندازهٔ جدول است.

| سناریو | MariaDB، میانه به ms | MySQL، میانه به ms |
| --- | ---: | ---: |
| صفحهٔ اول بدون فیلتر، مبنا → جدید | ۵٫۹۹۹ → ۶٫۰۹۰ | ۶٫۴۶۷ → ۶٫۵۷۱ |
| صفحهٔ آخر بدون فیلتر، مبنا → جدید | ۷٫۶۰۸ → ۷٫۵۷۲ | ۸٫۴۶۷ → ۸٫۳۲۹ |
| نام دقیق | ۸٫۹۶۷ | ۹٫۸۹۶ |
| شناسهٔ دقیق، صفحهٔ دوم | ۷٫۸۰۰ | ۹٫۰۸۳ |
| هر دو شرط | ۹٫۱۲۱ | ۹٫۸۵۷ |
| نام بدون نتیجه | ۲٫۱۷۷ | ۲٫۲۲۳ |

## بازتولید

آزمون بومی با `FAOXIMA_TEST_DSN` روی پایگاه خالی loopback به نام `faoxima_plat_028_agent_inventory_discovery` و `FAOXIMA_TEST_DB_USER` و `FAOXIMA_TEST_DB_PASSWORD` فعال می‌شود. برای سنجش مبنا، همان فایل آزمون و همان پایگاه آزمایشی را با `PLAT028_SOURCE_ROOT` روی checkout مبنا و آرگومان `--benchmark-before` اجرا کنید.

```sh
php scripts/tests/plat-028-agent-inventory-discovery.php
php scripts/tests/plat-028-agent-inventory-discovery.php --benchmark
```

برای مرورگر، `before_dsn` و `after_dsn` را روی پایگاه‌های خالی loopback به نام `plat028_before` و `plat028_after` بگذارید. Playwright و Chromium باید در دسترس باشند.

```sh
review_dir=$(mktemp -d)
git worktree add --detach "$review_dir/base" de41c534db2adf3d4cd09e0fd320e8203bf89f13
test_file="$PWD/scripts/tests/plat-027-agent-inventory.php"
FAOXIMA_TEST_DSN="$after_dsn" php "$test_file" --prepare-web "$review_dir/after" --discovery
FAOXIMA_TEST_DSN="$before_dsn" PLAT027_SOURCE_ROOT="$review_dir/base" \
  php "$test_file" --prepare-web "$review_dir/before" --discovery
mkdir "$review_dir/after-sessions" "$review_dir/before-sessions"
FAOXIMA_TEST_DSN="$after_dsn" php -d display_errors=0 -d session.save_path="$review_dir/after-sessions" \
  -S 127.0.0.1:38261 -t "$review_dir/after" "$test_file" &
after_pid=$!
FAOXIMA_TEST_DSN="$before_dsn" php -d display_errors=0 -d session.save_path="$review_dir/before-sessions" \
  -S 127.0.0.1:38262 -t "$review_dir/before" "$test_file" &
before_pid=$!
trap 'kill "$after_pid" "$before_pid"' EXIT
PLAT028_URL=http://127.0.0.1:38261 PLAT028_BEFORE_URL=http://127.0.0.1:38262 \
  PLAT028_SCREENSHOTS="$review_dir/screens" node scripts/tests/plat-028-agent-inventory-discovery.cjs
```

ده تصویر تولید می‌شوند. تصاویر نمای بدون فیلترِ مبنا و نسخهٔ جدید، چهار ترکیب عرض و جهت و تم، جست‌وجوی ترکیبی و وضعیت‌های خالی، نامعتبر و ناموجود را پوشش می‌دهند. fixture قبل و بعد به پایگاه‌های مجزا با دادهٔ یکسان وصل می‌شود. خطاهای خواندن در fixture تزریق می‌شوند و شبکهٔ مرورگر به loopback محدود است.

## مقایسهٔ منابع پین‌شده

- AmoBot جست‌وجوی نماینده را از رکوردهای مرتبط کاربر و وضعیت برنامه می‌سازد. در YASB جست‌وجو در حد نام و شناسهٔ ثبت‌شده باقی می‌ماند. [AmoBot `c24cfe9`](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Agency/Services/AgencyDirectory.php#L61-L105) · [MIT](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)
- در ShopVPN زمینهٔ tenant با پایگاه دادهٔ بات تعیین می‌شود. در این بسته، فیلتر فقط روی ثبت‌های legacy در دسترس مدیر نصب اعمال می‌شود. [ShopVPN `0963918`](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/tenant_ctx.py#L16-L43) · [مجوز](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE)
- شمای MirzaBot فیلدهای شناسه و نام ثبت را کنار داده‌های عملیاتی دارد. استفاده از فهرست ثابت ستون‌ها در YASB این مرز را در مسیر جست‌وجو نیز حفظ می‌کند. [MirzaBot `e4b7f8f`](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/db/tables/botsaz.php#L3-L14) · [AGPL-3.0](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE)

مقایسه بر پایهٔ سورس و مجوز همین نسخه‌ها انجام شد. اعداد اجرا از دادهٔ مصنوعی YASB هستند.
