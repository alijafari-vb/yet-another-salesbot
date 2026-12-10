# PLAT-022 — پیمایش و بار صندوق پشتیبانی

**نقش** A3 · **مبنا** `cbbf33630fe4eed0fe2617a8371dd2d89fb02ca6` (SETUP-018) · **شاخه** `agent/a3/PLAT-022` · **Head آزموده‌شده** در PR. [کارت](../tasks/PLAT-022.md) · [دستور A5](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7597333138)

## نتیجه و سازگاری

- صندوق، شمار وضعیت‌های ردیف‌های همین صفحه را کنار کل نتایج نما نشان می‌دهد. دسته‌بندی از همان `tk_status_badge` جدول می‌آید. `Unseen` و `Customerresponse` در پاسخ‌نداده و وضعیت قدیمی ناشناخته با همان برچسب موجود «باز» شمرده می‌شوند. آخرین پیام و ترتیب تیکت همچنان از reader فعلی می‌آیند. خلاصه شناسه، متن پیام یا دادهٔ مشتری اضافه نمی‌کند. [صفحهٔ مبنا](https://github.com/alijafari-vb/yet-another-salesbot/blob/cbbf33630fe4eed0fe2617a8371dd2d89fb02ca6/panel/tickets.php#L242-L279) · [مدل نما](../../../src/Admin/Web/Pages/TicketInboxView.php) · [برچسب‌های موجود](../../../src/Admin/Web/Pages/TicketsRequestHelpers.php#L42-L49)
- میان‌برهای وضعیت بالای جدول، عبارت جست‌وجو و پارامترهای بازهٔ فعال را از مسیر فعلی می‌گیرند و با حذف شمارهٔ صفحه، از صفحهٔ اول شروع می‌کنند. «همهٔ تیکت‌ها» همیشه `status=all` می‌فرستد، چون نبود پارامتر یعنی نمای پیش‌فرض پاسخ‌نداده. فیلترهای جست‌وجو و تاریخ در کشوی قبلی باقی می‌مانند. پیوند جدا برای پاک‌کردن همهٔ فیلترها همچنان به نمای همه می‌رود. [انتخاب وضعیت در reader](../../../src/Admin/Web/Pages/TicketCreationAndListing.php#L155-L177)
- پیوند مشاهده و بازگشت به فهرست، فرم‌های ایجاد، پاسخ، رسانه و حذف، CSRF، شرط نقش و ثبت مشاهده مسیر فعلی خود را دارند. ساخت خلاصه یک پیمایش روی ردیف‌های صفحه است. [صفحهٔ جدید](../../../panel/tickets.php)

## شواهد آزمون

- آزمون مدل و syntax check هر سه فایل PHP با PHP 8.2.36، 8.3.37 و 8.4.28 در کانتینر بی‌شبکه موفق بود. اجرای آزمون جدید روی مبنا در نبود کلاس، با خروج ۲۵۵ شکست خورد. `node --check`، ۶۵ آزمون API، ۱۱ آزمون verifier و رگرسیون موجود `admin-workspace.php` نیز موفق بودند. رگرسیون workspace با هر دو موتور پایگاه اجرا شد.
- Chromium 156.0.8078.79 تحت Playwright 1.62.1 و Node 24.22.3 هشت نمای واقعی قبل و بعد را روی MariaDB 11.4.14 و MySQL 8.0.46 مقایسه کرد. ترتیب SQL، HTML جدول و پیوندهای آن، و فرم‌های POST پس از جایگزینی مقدار CSRF ویژهٔ نشست یکسان بودند. موجودی درخواست‌های مرورگر هم برابر بود. آزمون منتظر پاسخ sponsor مشترک می‌ماند و فراخوانی تکراری همان لوگوی مشترک را یک‌بار می‌شمارد. هیچ درخواست خارجی ثبت نشد.
- در trace MariaDB، صندوق عادی و نمای همه هرکدام ۱۲ دستور، نمای خالی ۱۱ دستور و جزئیات ۱۰ دستور داشتند. به‌روزرسانی‌های موجودِ نشان مشاهده در fixture حفظ و در مقایسهٔ SQL بررسی شدند. آزمون، ارسال پیام، بارگذاری رسانه یا حذف واقعی اجرا نکرد.
- در چهار چیدمان ۳۲۰، ۴۲۵، ۱۰۲۴ و ۱۲۸۰ پیکسل در RTL/LTR و روشن/تاریک، مشاهدهٔ تمرکز صفحه‌کلید، جابه‌جایی وضعیت، حفظ عبارت فارسی دارای `&` و `+`، حفظ تاریخ، بازنشانی صفحه و پاک‌کردن فیلترها موفق بودند. وضعیت ناشناخته و نمای خالی را هم آزمودم. کاربر بی‌نشست redirect می‌شود، پشتیبانی و فروشنده خواندن موجود را دارند و انتخاب دسته‌جمعی حذف در مشاهدهٔ آزمایشی فقط برای مدیر کل ظاهر شد. جزئیات و بازگشت برای مدیر و پشتیبانی مقایسه شدند.
- `php scripts/tests/plat-022-ticket-inbox-view.php --benchmark` در PHP 8.4.28 بعد از ۱٬۰۰۰ گرم‌سازی و در هفت دستهٔ ۱۰٬۰۰۰تایی، میانهٔ ساخت مدل پنج ردیفی با جست‌وجو و تاریخ را **۳٫۴۰۳ میکروثانیه** اندازه گرفت. بازه ۳٫۲۸۸ تا ۳٫۵۲۸ بود. این اندازه‌گیری فقط پردازش ردیف‌ها و ساخت لینک در حافظه است.

## مقایسهٔ منابع پین‌شده

| منبع و مجوز بررسی‌شده | نتیجهٔ کاربردی |
| --- | --- |
| AmoBot، MIT در `c24cfe9` | عملیات فهرست صفحه‌بندی‌شده با فیلتر وضعیت از مشاهده و ثبت خواندن جزئیات جداست. YASB شمارش و پیمایش را در فهرست فعلی نگه می‌دارد. [کنترلر](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Admin/Api/TicketsController.php#L36-L54) · [مجوز](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE) |
| ShopVPN، SHOPVPN SOURCE-AVAILABLE NETWORK COPYLEFT LICENSE v1.0 در `0963918` | خواندن صندوق، فیلتر وضعیت و ترتیب به‌روزرسانی مشخص دارد. در YASB میان‌برهای وضعیت، query و ترتیب reader موجود را حفظ می‌کنند. [فهرست تیکت‌ها](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/db/tickets.py#L748-L762) · [مجوز](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE) |
| Mirza Bot، GNU AGPL v3 در `e4b7f8f` | جدول legacy پیام، `Unseen` و `Customerresponse` را جدا ذخیره می‌کند. YASB هر دو را طبق دسته‌بندی reader فعلی در فشار کاری پاسخ‌نداده می‌شمارد. [جدول پیام](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/db/tables/support_message.php#L3-L14) · [مجوز](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE) |

مقایسه از سورس پین‌شده و فایل‌های مجوز انجام شد. هیچ کد یا دارایی از منابع منتقل نشد.

## بازتولید تصاویر

از ریشهٔ checkout، با PHP شامل PDO MySQL و mbstring و Node با Playwright، دو DSN برای پایگاه‌های خالی و دورریختنی تعیین کنید. `FAOXIMA_TEST_DB_USER` و `FAOXIMA_TEST_DB_PASSWORD` مشخصات همان پایگاه آزمایشی‌اند. در صورت استفاده از Chromium محیط، `CHROMIUM_BIN` را تنظیم کنید.

```sh
review_dir=$(mktemp -d)
git worktree add --detach "$review_dir/base" cbbf33630fe4eed0fe2617a8371dd2d89fb02ca6
test_file=scripts/tests/plat-022-ticket-inbox-view.php
FAOXIMA_TEST_DSN="$after_dsn" php "$test_file" --prepare-web "$review_dir/after"
FAOXIMA_TEST_DSN="$before_dsn" PLAT022_SOURCE_ROOT="$review_dir/base" \
  php "$test_file" --prepare-web "$review_dir/before"
mkdir "$review_dir/sessions"
FAOXIMA_TEST_DSN="$after_dsn" php -d display_errors=0 -d session.save_path="$review_dir/sessions" \
  -S 127.0.0.1:38221 -t "$review_dir/after" "$test_file" &
after_pid=$!
FAOXIMA_TEST_DSN="$before_dsn" php -d display_errors=0 -d session.save_path="$review_dir/sessions" \
  -S 127.0.0.1:38222 -t "$review_dir/before" "$test_file" &
before_pid=$!
trap 'kill "$after_pid" "$before_pid"' EXIT
PLAT022_URL=http://127.0.0.1:38221 PLAT022_BEFORE_URL=http://127.0.0.1:38222 \
  PLAT022_SCREENSHOTS="$review_dir/images" node scripts/tests/plat-022-ticket-inbox-view.cjs
```

هفت PNG تولید شدند. `before-1280-rtl-light.png` و `after-1280-rtl-light.png` نمای کامل قبل و بعد، `inbox-320-rtl-dark.png` و `inbox-425-ltr-light.png` چیدمان باریک، و `empty-320-rtl-dark.png` حالت خالی را نشان می‌دهند. fixture پایگاه، ایجاد نشست آزمایشی و پاسخ sponsor را محلی جایگزین می‌کند. صفحه، هدر، سیاست نقش و SQL واقعی اجرا می‌شوند. شواهد مرورگر به Chromium محدودند. این بسته مربوط به پیمایش پشتیبانی است. بازگردانی commit به migration یا تغییر داده نیاز ندارد.
