# PLAT-023 — پیمایش از دسته‌بندی به جست‌وجوی محصولات

**نقش** A3 · **مبنا** `d08dc2ddc8cbef0d99c88f4e277625ccacb47e5b` (SETUP-019) · **شاخه** `agent/a3/PLAT-023`. [کارت](../tasks/PLAT-023.md) · [دستور A5](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7598052722)

## تغییر و قراردادهای موجود

- هر نام قابل نمایش در فهرست، پس از بررسی مجوز مقصد، یک پیوند نسبی `product.php?q=` می‌گیرد. نام دسته با RFC 3986 کدگذاری و مقدار ویژگی‌های HTML جداگانه escape می‌شود. کلید هر پیوند به ردیف همان صفحه تعلق دارد، بنابراین نام‌های مشابه هر کدام عبارت خود را می‌فرستند. نام خالی لینک ندارد و «0» یک عبارت معتبر است. کنترل مقصد از کاربر احرازشدهٔ `PanelAccess::current()` و همان `PanelAccess::allows()` با روش GET و شناسهٔ مالک نصب استفاده می‌کند. کنترل صفحهٔ مقصد نیز هنگام باز کردن پیوند اجرا می‌شود. [مدل نما](../../../src/Admin/Web/Pages/CategoryDirectoryView.php) · [کنترل مسیر در bootstrap](../../../panel/lib/ad_boot.php) · [سیاست نقش](../../../src/Admin/Web/Support/PanelAccess.php#L23-L30)
- صفحه عبارت فعلی، کل نتایج دسته‌بندی و شمار ردیف‌های همین صفحه را جدا نشان می‌دهد. توضیح کنار جدول مشخص می‌کند که مقصد جست‌وجوی عمومی محصولات است. در مقصد، `q` یک شرط LIKE روی شناسه، نام، پنل و دسته است و کاراکترهای wildcard طبق رفتار فعلی تفسیر می‌شوند. پاک‌کردن فیلتر و بازگشت از حالت خالی هر دو به فهرست کامل می‌رسند. رفتن به صفحهٔ بعد عبارت فعلی را نگه می‌دارد. [نمای دسته‌بندی](../../../panel/category.php) · [شرط جست‌وجوی مقصد](../../../src/Admin/Web/Pages/ProductPage.php#L37-L55)
- دکمهٔ جابه‌جایی توضیح مرتبط دارد که به کل کاتالوگ اشاره می‌کند. فهرست و صفحه‌بندی همچنان از `CategoryRequest` و مرتب‌سازی از endpoint فعلی می‌آیند. فرم‌ها، CSRF و عملیات CRUD مسیر فعلی را دارند. بازگردانی این commit فقط به بازگردانی فایل‌ها نیاز دارد. [خواندن دسته‌ها](../../../src/Admin/Web/Pages/CategoryRequest.php#L94-L111) · [کنترلر مرتب‌سازی](../../../src/Admin/Web/OrderController.php)

## مقایسهٔ منابع پین‌شده

| منبع و مجوز بررسی‌شده | مقایسه از روی سورس |
| --- | --- |
| AmoBot، MIT در `c24cfe9` | نشانی کاتالوگ شناسهٔ دسته را می‌پذیرد، گروه‌های کاتالوگ بارگیری‌شده را در مرورگر فیلتر می‌کند و دو فیلتر وابستهٔ مدت و سرور را با تغییر گروه پاک می‌کند. YASB یک پارامتر جست‌وجوی موجود را با یک پیمایش روی ردیف‌های دسته‌بندی آماده می‌کند و خواندن محصولات هنگام پیمایش به مقصد انجام می‌شود. [فیلترهای کاتالوگ](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/resources/panel/src/apps/app/screens/buy/catalog.tsx#L55-L92) · [مجوز](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE) |
| ShopVPN، SHOPVPN SOURCE-AVAILABLE NETWORK COPYLEFT LICENSE v1.0 در `0963918` | endpoint عمومی کاتالوگ، محصولات را یک بار برای هر دستهٔ فعال با شناسهٔ آن می‌خواند و موجودی محصولات بدون تأمین خودکار را هم بررسی می‌کند. نمای مدیریتی YASB برای ساخت پیوند از نامِ ردیف موجود استفاده می‌کند و فراخوانی اضافه برای هر دسته ندارد. [ساخت فهرست](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L89-L108) · [endpoint](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L154-L167) · [مجوز](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE) |
| MirzaBot، AGPL-3.0 در `e4b7f8f` | پس از خواندن کاربر و پنل، وجود شناسهٔ اختیاری دسته را می‌سنجد و شرط برابری دسته را به خواندن محصول اضافه می‌کند. YASB همان قرارداد جست‌وجوی چندفیلدی را تبلیغ می‌کند تا نتیجه به‌عنوان عضویت قطعی برداشت نشود. [خواندن سرویس‌ها](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/api/miniapp.php#L641-L681) · [مجوز](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE) |

مقایسه بر اساس عملیات قابل مشاهده در نسخه‌های پین‌شده است. اعداد زمان اجرا و درخواست‌ها در بخش آزمون از fixture خود YASB اندازه‌گیری شده‌اند. کد و دارایی‌های این سه مخزن وارد پروژه نشده‌اند.

## شواهد آزمون

- رگرسیون مدل و مجوز و بررسی syntax سه فایل PHP با PHP 8.2.36، 8.3.37 و 8.4.28 در کانتینر بی‌شبکه موفق بود. اجرای آزمون مدل روی مبنا در نبود کلاس جدید با کد ۲۵۵ پایان یافت. `node --check`، ۶۵ آزمون API، ۱۱ آزمون verifier و رگرسیون `core-018-catalog-coverage.php` روی هفت صفحهٔ رندرشده نیز موفق بودند. [آزمون PHP](../../../scripts/tests/plat-023-category-directory.php)
- Chromium 156.0.8078.79 تحت Playwright 1.65.2 و Node 24.22.3 هشت حالت صفحهٔ واقعی را قبل و بعد روی MariaDB 11.4.14 و MySQL 8.0.46 مقایسه کرد. ردیف‌ها و ترتیب، HTML فرم‌ها و صفحه‌بندی پس از عادی‌سازی CSRF و فاصله‌ها و حذف پیوندهای تازه، و فهرست دستورهای SQL برابر بودند. هر صفحه ۹ دستور خواندنی و ۱۵ درخواست محلی داشت. در شمارش مرورگر، درخواست تکراری همان لوگوی مشترک یک بار شمرده شد. افزایش HTML فشرده‌نشده بین ۱٬۷۲۳ تا ۴٬۵۷۲ بایت بود. درخواست خارجی در اجرای مرورگر ثبت نشد. [آزمون مرورگر](../../../scripts/tests/plat-023-category-directory.cjs)
- از صفحهٔ دومِ جست‌وجوی محدود، پنجرهٔ جابه‌جایی روی هر دو موتور هر هشت دسته را با پاسخ یکسان و چهار دستور خواندنی برگرداند. هر دو صفحهٔ پنجره دیده شدند و پس از بستن، تمرکز به دکمه برگشت. هیچ عملیات نوشتن روی داده‌های fixture اجرا نشد.
- آزمون مسیر جست‌وجو، کدگذاری نام دارای `&`، `+`، `/`، `#` و زاویه، دو نام مشابه، بازنشانی شمارهٔ صفحه، فیلتر صفر و حالت خالی موفق بود. در صفحهٔ محصول، یکی از سه نتیجه صرفاً از راه تطابق نام محصول با عبارت ورودی آمد و دستهٔ دیگری داشت. برای مهمان، نقش ناشناخته، پشتیبان، فروشنده و مالک قدیمی بدون نقش، وضعیت پاسخ دو صفحه قبل و بعد یکسان بود. تمرکز قابل مشاهده و هدف لمسی حداقل ۴۴ پیکسلی در چهار ترکیب عرض ۳۲۰، ۴۲۵، ۱۰۲۴ و ۱۲۸۰ با RTL/LTR و روشن/تاریک بررسی شد.
- ریزسنجی PHP 8.4.28 پس از ۱٬۰۰۰ گرم‌سازی و در هفت دستهٔ ۱۰٬۰۰۰ تایی، میانهٔ ساخت مدل پنج‌ردیفی را **۱٫۴۳۹ میکروثانیه** ثبت کرد. بازه ۱٫۲۵۵ تا ۲٫۴۵۴ بود. این زمان ساخت مدل در حافظه است و مقایسهٔ قبل و بعد در سطح درخواست و SQL با fixture انجام شد.

## بازتولید شواهد تصویری

از ریشهٔ checkout، با PHP شامل PDO MySQL و mbstring و Node با Playwright اجرا کنید. دو پایگاه خالی و دورریختنی روی loopback با نام‌های `plat023_before` و `plat023_after` فراهم کنید. DSNها به شکل `mysql:host=127.0.0.1;port=3306;dbname=plat023_after;charset=utf8mb4` هستند. متغیرهای `FAOXIMA_TEST_DB_USER` و `FAOXIMA_TEST_DB_PASSWORD` مشخصات همان پایگاه آزمایشی‌اند. برای استفاده از Chromium نصب‌شده می‌توان `PLAT023_CHROMIUM` را تعیین کرد.

```sh
review_dir=$(mktemp -d)
git worktree add --detach "$review_dir/base" d08dc2ddc8cbef0d99c88f4e277625ccacb47e5b
test_file="$PWD/scripts/tests/plat-023-category-directory.php"
FAOXIMA_TEST_DSN="$after_dsn" php "$test_file" --prepare-web "$review_dir/after"
FAOXIMA_TEST_DSN="$before_dsn" PLAT023_SOURCE_ROOT="$review_dir/base" \
  php "$test_file" --prepare-web "$review_dir/before"
mkdir "$review_dir/after-sessions" "$review_dir/before-sessions"
FAOXIMA_TEST_DSN="$after_dsn" php -d display_errors=0 -d session.save_path="$review_dir/after-sessions" \
  -S 127.0.0.1:38231 -t "$review_dir/after" "$test_file" &
after_pid=$!
FAOXIMA_TEST_DSN="$before_dsn" php -d display_errors=0 -d session.save_path="$review_dir/before-sessions" \
  -S 127.0.0.1:38232 -t "$review_dir/before" "$test_file" &
before_pid=$!
trap 'kill "$after_pid" "$before_pid"' EXIT
PLAT023_URL=http://127.0.0.1:38231 PLAT023_BEFORE_URL=http://127.0.0.1:38232 \
  PLAT023_SCREENSHOTS="$review_dir/screens" node scripts/tests/plat-023-category-directory.cjs
```

خروجی تصویری شامل `desktop-before.png` و `desktop-after.png` برای نمای فهرست، `desktop-empty.png` برای نتیجهٔ خالی، `broad-product-results.png` برای مقصد و چهار تصویر `focus-*.png` از حالت تمرکز صفحه‌کلید است. fixture مسیرهای GET مجاز را محدود می‌کند، داده و ایجاد نشست آزمایشی را محلی نگه می‌دارد و پاسخ آگهی مشترک را شبیه‌سازی می‌کند. رندر صفحه، کنترل دسترسی و خواندن SQL در MySQL و MariaDB واقعی‌اند. شواهد تصویری به Chromium محدودند.
