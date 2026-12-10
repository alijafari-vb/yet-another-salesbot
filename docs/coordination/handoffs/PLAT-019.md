# PLAT-019 — پیمایش فیلترهای فهرست کاربران

**نقش** A3 · **مبنا** `dfe7bc2a7218d5f8a5f4281cb07946071b9f3e41` (SETUP-017) · **شاخه** `agent/a3/PLAT-019` · **Head آزموده‌شده** در PR. [کارت](../tasks/PLAT-019.md) · [دستور A5](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7596504618)

## نتیجه و سازگاری

- فهرست کاربران، آمار کل را مستقل از شمار نتایج فیلترشده نشان می‌دهد. مقصد و رفتار هر پنج کارت سراسری حفظ شد. نقش، نمای حساب و جست‌وجوی فعال در یک بخش خوانا نمایش داده می‌شوند. تغییر یا حذف هر بُعد، دو بُعد دیگر را نگه می‌دارد و از صفحهٔ اول شروع می‌کند. بازنشانی کامل به `users.php` می‌رود. دو مسیر نقش و نمای حساب، دسترسی مستقیم به نماهای فعال، مسدود، موجودی مثبت و بدهی نمایندگان را فراهم می‌کنند. [صفحهٔ مبنا](https://github.com/alijafari-vb/yet-another-salesbot/blob/dfe7bc2a7218d5f8a5f4281cb07946071b9f3e41/panel/users.php#L58-L123) · [مدل پیمایش](../../../src/Admin/Users/UserDirectoryView.php)
- `UsersRequest` همچنان ورودی‌های جاری و دادهٔ مجاز را می‌دهد. مدل جدید فقط برچسب و URL می‌سازد. نشانه‌هایی مانند `&`، `+`، درصد و زیرخط با معنای قبلی جست‌وجو حفظ می‌شوند. نقش، گزینش کاربران، ترتیب بدهی و موجودی، صفحه‌بندی و لینک پرونده از مسیر قدیمی می‌گذرند. [معنای فیلترها](../../../src/Admin/Users/UserDirectory.php) · [کارت‌ها و پارامترها](../../../src/Admin/Web/Pages/UsersRequest.php)
- نمای خالی پیام مستقل دارد. خطای PDO هنگام خواندن با کد ۵۰۰ و پیوند تلاش دوبارهٔ همان URL نمایش داده می‌شود. در این حالت خلاصه، جدول و متن خطای پایگاه نمایش داده نمی‌شوند. صفحهٔ خطا فایل دیگری بار نمی‌گیرد. [صفحهٔ جدید](../../../panel/users.php)

## شواهد آزمون

- آزمون مدل و syntax check هر سه فایل PHP روی PHP 8.2.36، 8.3.37 و 8.4.28 در کانتینر بی‌شبکه موفق بود. اجرای همان آزمون روی مبنا در نبود کلاس جدید با خروج ۲۵۵ شکست خورد. `node --check`، هر ۶۵ آزمون API، هر ۱۱ آزمون verifier و رگرسیون موجود `admin-ux-workflows.php` روی هر دو موتور پایگاه گذشتند.
- Chromium 156.0.8078.79 تحت Playwright 1.62.1 و Node 24.22.3 صفحه و هدر واقعی را روی MariaDB 11.4.14 و MySQL 8.0.46 اجرا کرد. هفت نمای قبل و بعد، ردپای SQL به ترتیب، HTML جدول و لینک کاربران و فهرست درخواست‌های مرورگر را یکسان نگه داشتند. در MariaDB، مسیر عادی و ترکیبِ نقش و بدهی صفحه‌بندی‌شده ۹ دستور خواندن داشتند. جست‌وجوی سادهٔ `buyer` همان lookup تشخیص نام کاربری موجود را هم داشت و مجموع ۱۰ بود.
- هر چهار چیدمان ۳۲۰، ۴۲۵، ۱۰۲۴ و ۱۲۸۰ پیکسل در RTL/LTR و روشن/تاریک، تغییر نما، حذف مستقل فیلتر، بازنشانی، focus و صفحه‌بندی را بررسی کردند. نمای خالی و خطای خواندن در عرض ۳۲۰ آزمایش شدند. کاربر بی‌نشست redirect می‌شود و پشتیبانی و فروشنده همان نتایج و دسترسی خواندن مبنا را داشتند. درخواست خارجی در fixture ثبت نشد.
- `php scripts/tests/plat-019-user-directory-view.php --benchmark` در PHP 8.4.28، پس از ۱٬۰۰۰ گرم‌سازی و هفت دستهٔ ۱۰٬۰۰۰تایی، میانهٔ ساخت مدل با سه فیلتر را **۱۰٫۵۴۰ میکروثانیه** اندازه گرفت. بازه ۹٫۶۱۸ تا ۱۳٫۹۸۰ بود. این اندازه‌گیری فقط ساخت برچسب و URL در حافظه است.

## مقایسهٔ منابع پین‌شده

| منبع و مجوز بررسی‌شده | نتیجهٔ کاربردی |
| --- | --- |
| AmoBot، MIT در `c24cfe9` | جست‌وجو و سطح نمایندگان در فهرست صفحه‌بندی‌شده دو کنترل مستقل دارند. YASB این تمایز را در مسیر GET فعلی نگه می‌دارد و حذف مستقل آن‌ها را نمایان می‌کند. [فهرست](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/resources/panel/src/apps/admin/agency/agents-list.tsx#L29-L105) · [مجوز](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE) |
| ShopVPN، SHOPVPN SOURCE-AVAILABLE NETWORK COPYLEFT LICENSE v1.0 در `0963918` | فهرست رده‌های همه و فقط فعال، نمای صریح و ترتیب مشخص دارد. YASB نماهای از قبل تعریف‌شدهٔ حساب را روشن می‌کند و معیار و ترتیب آن‌ها را از reader فعلی می‌گیرد. [خواندن رده‌ها](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/db/resellers.py#L69-L78) · [مجوز](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE) |
| Mirza Bot، GNU AGPL v3 در `e4b7f8f` | ساختار کاربر نقش، وضعیت و مبلغ را جدا نگه می‌دارد. همین تمایز در YASB به برچسب‌های مستقل نقش و نمای حساب تبدیل می‌شود. [جدول کاربر](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/db/tables/user.php#L8-L25) · [مجوز](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE) |

مقایسه از سورس پین‌شده و فایل‌های مجوز انجام شد. هیچ کد یا دارایی از منابع منتقل نشد.

## بازتولید تصاویر

از ریشهٔ checkout، با PHP شامل PDO MySQL و mbstring و Node با Playwright، دو DSN برای پایگاه‌های خالی و دورریختنی تعیین کنید. `FAOXIMA_TEST_DB_USER` و `FAOXIMA_TEST_DB_PASSWORD` مشخصات همان پایگاه آزمایشی‌اند. در صورت استفاده از Chromium محیط، `CHROMIUM_BIN` را تنظیم کنید.

```sh
review_dir=$(mktemp -d)
git worktree add --detach "$review_dir/base" dfe7bc2a7218d5f8a5f4281cb07946071b9f3e41
test_file=scripts/tests/plat-019-user-directory-view.php
FAOXIMA_TEST_DSN="$after_dsn" php "$test_file" --prepare-web "$review_dir/after"
FAOXIMA_TEST_DSN="$before_dsn" PLAT019_SOURCE_ROOT="$review_dir/base" \
  php "$test_file" --prepare-web "$review_dir/before"
mkdir "$review_dir/sessions"
FAOXIMA_TEST_DSN="$after_dsn" php -d display_errors=0 -d session.save_path="$review_dir/sessions" \
  -S 127.0.0.1:38191 -t "$review_dir/after" "$test_file" &
after_pid=$!
FAOXIMA_TEST_DSN="$before_dsn" php -d display_errors=0 -d session.save_path="$review_dir/sessions" \
  -S 127.0.0.1:38192 -t "$review_dir/before" "$test_file" &
before_pid=$!
trap 'kill "$after_pid" "$before_pid"' EXIT
PLAT019_URL=http://127.0.0.1:38191 PLAT019_BEFORE_URL=http://127.0.0.1:38192 \
  PLAT019_SCREENSHOTS="$review_dir/images" node scripts/tests/plat-019-user-directory-view.cjs
```

هفت PNG تولید شدند. برای بازبینی، `before-1280-rtl-light.png` و `after-1280-rtl-light.png` نمای کامل قبل و بعد و `filters-320-rtl-dark.png`، `filters-425-ltr-light.png` و `empty-320-rtl-dark.png` جزئیات موبایل‌اند. fixture پیکربندی پایگاه، ایجاد نشست آزمایشی و پاسخ sponsor را محلی جایگزین می‌کند. صفحه، هدر، سیاست نقش و SQL محصول اجرا می‌شوند. شواهد مرورگر به Chromium محدودند. این بسته فقط بهبود گردش کار A09/A10 است و بازگردانی آن به migration یا تغییر داده نیاز ندارد.
