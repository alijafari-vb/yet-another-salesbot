# PLAT-024 — جست‌وجو و شواهد محتوای راهنماهای اتصال

**نقش** A3 · **مبنا** `79800a3bcc328b14c041e6d9ad6e6816a93a1bf6` (SETUP-020) · **شاخه** `agent/a3/PLAT-024`. [کارت](../tasks/PLAT-024.md) · [دستور A5](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7598771918)

## رفتار و سازگاری

- جست‌وجوی سرور همان شرط نام یا دسته و صفحه‌بندی ۱۸تایی را دارد. کل نتایج جست‌وجو جدا از تعداد راهنماهای صفحه نمایش داده می‌شود. در نتیجهٔ خالی، حذف جست‌وجو کاربر را به فهرست کامل می‌برد. در خطای خواندن، پیام و HTTP 503 موجود حفظ می‌شود و پیوند تلاش دوباره عبارت و شمارهٔ صفحه را همراه می‌برد. [نمای راهنماها](../../../panel/guides.php) · [پرس‌وجوهای قبلی](../../../src/Admin/Web/Pages/ConnectionGuides.php#L21-L42)
- دسته و نوع محتوای ثبت‌شده دو فیلتر مستقل‌اند و هم‌زمان روی کارت‌های همان صفحه اعمال می‌شوند. ترکیب بدون نتیجه پیام روشن دارد. پاک‌کردن این فیلترها ترتیب اصلی کارت‌ها و جست‌وجوی سرور را حفظ می‌کند. مرورگر بدون JavaScript فهرست و جست‌وجوی سرور را نمایش می‌دهد. نام‌های مشابه دسته گزینه‌های جدا دارند و شناسهٔ کنترل در HTML یک توکن محلی است. [مدل نما](../../../src/Admin/Web/Pages/GuideDirectoryView.php)
- نشان‌ها از حضور مقادیر موجود رسانه و لینک دانلود مشتق می‌شوند. نوع رسانهٔ ناشناخته با نشان عمومی «رسانه» دیده می‌شود. شناسهٔ فایل، نشانی دانلود، عنوان لینک و متن راهنما در HTML فهرست وارد نمی‌شوند. این صفحه دسترس‌پذیری منابع را بررسی نمی‌کند. خواندن داده‌های فهرست و ویرایش از همان `ConnectionGuides` می‌آید و شناسه، URL بازگشت، CSRF و توکن revision ویرایش همچنان از قراردادهای موجود استفاده می‌کنند. بازگردانی این commit به تغییر داده یا migration نیاز ندارد. [خواندن و قرارداد ذخیره](../../../src/Admin/Web/Pages/ConnectionGuides.php#L28-L66)

## مقایسهٔ منابع پین‌شده

| منبع و مجوز بررسی‌شده | مقایسه از روی سورس |
| --- | --- |
| AmoBot، MIT در `c24cfe9` | نمایش راهنماهای منتشرشده، پلتفرم و راهنما و رسانه‌ را با بارگیری مرتبط می‌خواند. عرضهٔ فایل جداگانه هم فعال‌بودن راهنما و پلتفرم و وجود مسیر فایل را بررسی می‌کند. YASB برای فهرست مدیریتی، نشان حضور را روی ۱۸ ردیف خوانده‌شده می‌سازد. [نمای انتشار و عرضهٔ فایل](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Tutorials/Services/PublishedTutorials.php#L43-L104) · [مجوز](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE) |
| ShopVPN، SHOPVPN SOURCE-AVAILABLE NETWORK COPYLEFT LICENSE v1.0 در `0963918` | ارسال یک آموزش دارای مرحله، ابتدا مراحل و دستگاه را جدا می‌خواند و در هر مرحله از حضور یکی از سه شناسهٔ رسانه برای انتخاب روش ارسال استفاده می‌کند. نمای YASB با همان ایدهٔ تشخیص حضور، فقط نشان‌های مدیریتی را از یک پیمایش روی ردیف‌های موجود می‌سازد. [خواندن مراحل](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/tutorial.py#L24-L34) · [انتخاب رسانه](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/tutorial.py#L59-L80) · [مجوز](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE) |
| MirzaBot، AGPL-3.0 در `e4b7f8f` | جدول legacy راهنما پنج فیلد نام، دسته، شناسهٔ فایل، نوع رسانه و متن را کنار شناسهٔ ردیف دارد. تشخیص محتوای ثبت‌شده در YASB از تفکیک همین فیلدها و فیلد لینک موجود در خود YASB استفاده می‌کند. [تعریف جدول](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/db/tables/help.php#L3-L13) · [مجوز](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE) |

مقایسه از روی فایل‌های پین‌شده انجام شد. اعداد زمان و درخواست‌ها در بخش آزمون از fixture خود YASB اندازه‌گیری شدند. کد و دارایی‌های این سه مخزن وارد پروژه نشده‌اند.

## شواهد آزمون

- رگرسیون مدل و بررسی syntax سه فایل PHP با PHP 8.2.36، 8.3.37 و 8.4.28 در کانتینر بی‌شبکه موفق بود. اجرای همان آزمون روی مبنا در نبود کلاس جدید با کد ۲۵۵ پایان یافت. `node --check`، ۶۵ آزمون API و ۱۱ آزمون verifier نیز موفق بودند. [آزمون PHP](../../../scripts/tests/plat-024-guide-directory.php)
- Chromium 156.0.8078.79 تحت Playwright 1.65.2 و Node 24.22.3 دوازده حالت قبل و بعد را روی MariaDB 11.4.14 و MySQL 8.0.46 مقایسه کرد. نام‌ها و ترتیب، لینک‌های ویرایش و صفحه‌بندی، فرم‌ها پس از عادی‌سازی CSRF و فاصله‌ها، و مقدار revision با کلید یکسان fixture برابر بودند. در خطای خواندن، فرم جست‌وجو برای بازیابی در نسخهٔ جدید هم نمایش داده می‌شود. در هر دو موتور، نمای فهرست هفت دستور خواندنی SQL و ۱۳ درخواست محلی داشت و ترتیب SQL هر ۱۲ حالت یکسان بود. درخواست تکراری همان لوگوی مشترک یک بار شمرده شد. افزایش HTML فشرده‌نشده در فهرست ۱۸تایی ۱۰٬۷۲۸ بایت بود. [آزمون مرورگر](../../../scripts/tests/plat-024-guide-directory.cjs)
- درخواست‌های فیلتر دسته، نوع محتوا و بازنشانی محلی **صفر** بود. آزمون، نام‌های مشابه با نویسه‌های `&`، `+`، `/`، `#`، `%`، `_` و `!`، جست‌وجوی لفظی، صفحهٔ دوم، نشانی خارج از بازه، نتیجهٔ خالی سرور و فیلتر محلی، خطای شمارش و خطای ردیف، بازیابی، ویرایش و بازگشت را با مسیر واقعی سنجید. هیچ مقدار آزمایشیِ پنهان مربوط به محتوا در HTML فهرست پیدا نشد و هیچ رسانه یا لینک دانلودی بارگیری نشد. fixture درخواست‌های مرورگر را به GET محلی محدود کرد و عملیات نوشتن راهنما اجرا نشد.
- وضعیت دسترسی فهرست، ویرایش و افزودن برای مهمان، نقش ناشناخته، پشتیبان، فروشنده، مالک قدیمی بدون نقش و مدیر در مبنا و نسخهٔ جدید مقایسه شد. چهار چیدمان ۳۲۰، ۴۲۵، ۱۰۲۴ و ۱۲۸۰ پیکسلی در RTL/LTR و روشن/تاریک، تمرکز قابل مشاهده و هدف لمسی فیلتر را بررسی کردند. فهرست و جست‌وجوی سرور در آزمون بدون JavaScript هم قابل استفاده بودند. نه تصویر به‌صورت محلی تولید شد.
- ریزسنجی PHP 8.4.28 پس از ۱٬۰۰۰ گرم‌سازی و در هفت دستهٔ ۱۰٬۰۰۰ تایی، میانهٔ ساخت مدل ۱۸ ردیفی را **۵٫۲۹۱ میکروثانیه** ثبت کرد. بازه ۵٫۱۰۵ تا ۵٫۷۴۶ بود. این زمان ساخت مدل در حافظه است.

## بازتولید شواهد تصویری

از ریشهٔ checkout، با PHP شامل PDO MySQL و mbstring و Node با Playwright اجرا کنید. دو پایگاه خالی و دورریختنی loopback به نام `plat024_before` و `plat024_after` فراهم کنید. DSN به شکل `mysql:host=127.0.0.1;port=3306;dbname=plat024_after;charset=utf8mb4` است. کاربر و رمز fixture از `FAOXIMA_TEST_DB_USER` و `FAOXIMA_TEST_DB_PASSWORD` می‌آیند. برای Chromium نصب‌شده می‌توان `PLAT024_CHROMIUM` را تعیین کرد.

```sh
review_dir=$(mktemp -d)
git worktree add --detach "$review_dir/base" 79800a3bcc328b14c041e6d9ad6e6816a93a1bf6
test_file="$PWD/scripts/tests/plat-024-guide-directory.php"
FAOXIMA_TEST_DSN="$after_dsn" php "$test_file" --prepare-web "$review_dir/after"
FAOXIMA_TEST_DSN="$before_dsn" PLAT024_SOURCE_ROOT="$review_dir/base" \
  php "$test_file" --prepare-web "$review_dir/before"
mkdir "$review_dir/after-sessions" "$review_dir/before-sessions"
FAOXIMA_TEST_DSN="$after_dsn" php -d display_errors=0 -d session.save_path="$review_dir/after-sessions" \
  -S 127.0.0.1:38241 -t "$review_dir/after" "$test_file" &
after_pid=$!
FAOXIMA_TEST_DSN="$before_dsn" php -d display_errors=0 -d session.save_path="$review_dir/before-sessions" \
  -S 127.0.0.1:38242 -t "$review_dir/before" "$test_file" &
before_pid=$!
trap 'kill "$after_pid" "$before_pid"' EXIT
PLAT024_URL=http://127.0.0.1:38241 PLAT024_BEFORE_URL=http://127.0.0.1:38242 \
  PLAT024_SCREENSHOTS="$review_dir/screens" node scripts/tests/plat-024-guide-directory.cjs
```

خروجی تصویری شامل `desktop-before.png` و `desktop-after.png`، حالت‌های `server-empty.png` و `local-empty.png`، وضعیت `read-error.png` و چهار تصویر تمرکز صفحه‌کلید `focus-*.png` است. fixture نشست آزمایشی، پاسخ آگهی و خطاهای خواندن انتخابی را محلی فراهم می‌کند. مجوز صفحه، رندر، جست‌وجو و صفحه‌بندی از کد واقعی و پایگاه‌های دورریختنی اجرا می‌شوند. شواهد تصویری به Chromium محدودند.
