# PLAT-018 — خلاصهٔ بررسی درخواست‌های نمایندگی

**نقش** A3 · **مبنا** `8d98ba30fe556463ea08973085e10a2b50256faf` (SETUP-016) · **شاخه** `agent/a3/PLAT-018` · **Head آزموده‌شده** در PR. [کارت](../tasks/PLAT-018.md) · [دستور A5](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7595672482)

## نتیجه و سازگاری

- صفحهٔ موجودِ مدیر کل، تعداد کل نتایج فیلترشده را از paginator نشان می‌دهد و تعداد ردیف‌های همین صفحه را جدا می‌آورد. یک پیمایش روی همان ردیف‌ها وضعیت و رده را می‌شمارد. کد ناشناخته یا ردهٔ ثبت‌نشده در بخش «نامشخص» می‌آید. میان‌برهای وضعیت از همان گزینه‌های فرم استفاده می‌کنند، جست‌وجوی معتبر و غیرخالی را نگه می‌دارند و به صفحهٔ اول می‌روند. [صفحهٔ مبنا](https://github.com/alijafari-vb/yet-another-salesbot/blob/8d98ba30fe556463ea08973085e10a2b50256faf/panel/agent_requests.php#L44-L99) · [مدل خلاصه](../../../src/Admin/Agents/AgentRequestOverview.php)
- زمان معتبر با تاریخ جلالی موجود و مقدار ماشین‌خوان UTC نمایش داده می‌شود. در میان درخواست‌های در انتظار همین صفحه، قدیمی‌ترین زمان معتبرِ غیرآینده نمایش داده می‌شود. زمان خالی، بدشکل و آینده در شمار «سن نامشخص» می‌آیند. خلاصهٔ صفحه‌ای ظاهر می‌شود که خواندن موفق باشد. اگر تعداد paginator از ردیف‌های موجود کمتر باشد، کل فیلترشده «نامشخص» نمایش داده می‌شود. رفتار خطای COUNT بدون ردیف تابع paginator فعلی است. [صفحهٔ جدید](../../../panel/agent_requests.php)
- فرم‌های پذیرش و رد، CSRF، token، سند هزینه، استرداد، ثبت تصمیم و اعلان از همان مسیرهای قبلی عبور می‌کنند. خلاصه فقط دادهٔ تجمیعی و میان‌برهای وضعیت دارد. هزینهٔ ثبت‌شدهٔ صفر و نبود سند تاریخی در کارت درخواست همچنان دو حالت متمایزند. [مسیر تصمیم](../../../src/Admin/Agents/AgentRequests.php) · [کنترل دسترسی](../../../src/Admin/Web/Support/PanelAccess.php)

## شواهد آزمون

- آزمون خلاصه و lint هر سه فایل PHP با PHP 8.2.36، 8.3.37 و 8.4.28 موفق بودند. آزمون جدید با سورس مبنا به علت نبود کلاس و با خروج ۲۵۵ شکست خورد. `node --check`، هر ۶۵ آزمون API و ۱۱ آزمون verifier نیز گذشتند.
- Chromium 156.0.8078.79 تحت Playwright 1.62.1 و Node 24.22.3 صفحهٔ واقعی را با دادهٔ مصنوعی روی MariaDB 11.4.14 و MySQL 8.0.46 اجرا کرد. هر چهار چیدمان ۳۲۰، ۴۲۵، ۱۰۲۴ و ۱۲۸۰ پیکسل، دو جهت و دو حالت رنگ روی هر دو موتور موفق بودند. مدیر کل به صفحه دسترسی دارد، کاربر بی‌نشست redirect می‌شود، پشتیبانی و فروشنده ۴۰۳ می‌گیرند و POST مدیر بدون CSRF رد می‌شود. صفحه‌بندی ۱۳ ردیف در دو صفحه، فیلتر و جست‌وجوی فارسی، نتایج خالی، خطای ۵۰۳، نبود درخواست خارجی و focus و اندازهٔ کنترل‌های صفحه‌کلید نیز بررسی شدند.
- در درخواست GET مدیر، ردپای SQL مبنا و نسخهٔ جدید به‌طور دقیق برابر بود. ۸ دستور خواندن ثبت شد که ۳ مورد برای count، فهرست و سند مالی موجود و ۵ مورد برای احراز و هدر مشترک بودند. هر چهار فرم تصمیم پس از جایگزینی مقدار CSRF ویژهٔ نشست، markup و فیلدهای یکسان داشتند. آزمون تصمیم، بازپرداخت و ارسال اعلان واقعی اجرا نکرد.
- `php scripts/tests/plat-018-agent-request-overview.php --benchmark` در PHP 8.4.28 هزینهٔ ساخت خلاصهٔ ۱۲ ردیف را پس از ۱٬۰۰۰ گرم‌سازی و در هفت دستهٔ ۱۰٬۰۰۰تایی سنجید. میانه **۲٫۹۱۷ میکروثانیه** و بازه ۲٫۷۱۵ تا ۳٫۳۰۶ بود. این اندازه‌گیری فقط پیمایش و شمارش در حافظه است.

## مقایسهٔ منابع پین‌شده

| منبع و مجوز بررسی‌شده | نتیجهٔ کاربردی |
| --- | --- |
| AmoBot، MIT در `c24cfe9` | فهرست مدیر، نمایندگان فعال را با فیلتر رده و وضعیت نمایش می‌دهد. گزارش آن هم خواندن داده را پیش از ساخت نما انجام می‌دهد. YASB فیلتر عملیاتی خودش را کنار خلاصهٔ ردیف‌های از قبل خوانده‌شده می‌آورد. [فهرست](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/resources/panel/src/apps/admin/agency/agents-list.tsx#L33-L104) · [گزارش](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Telegram/Reports/DailyFigures.php#L10-L28) · [مجوز](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE) |
| ShopVPN، SHOPVPN SOURCE-AVAILABLE NETWORK COPYLEFT LICENSE v1.0 در `0963918` | خواندن درخواست با فیلتر وضعیت از گذار تصمیم جداست. YASB همان تفکیک عمل خواندن و تصمیم را با وضعیت‌ها، صفحه‌بندی و فرم‌های موجود خودش حفظ می‌کند. [درخواست‌های رده](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/db/resellers.py#L425-L451) · [مجوز](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE) |
| Mirza Bot، GNU AGPL v3 در `e4b7f8f` | جدول legacy درخواست زمان، وضعیت و نوع متنی و مبلغ nullable دارد. YASB زمان و ردهٔ ثبت‌شدهٔ خودش را تفسیر می‌کند و ابهام سابقهٔ مالی را جدا نگه می‌دارد. [جدول درخواست](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/db/tables/requestagent.php#L3-L17) · [مجوز](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE) |

مقایسه از سورس پین‌شده و فایل‌های مجوز انجام شد. هیچ کد، متن یا دارایی از منابع منتقل نشد.

## بازتولید تصاویر

از ریشهٔ checkout، با PHP شامل PDO MySQL و mbstring، Node و Playwright، دو DSN برای پایگاه‌های خالی و دورریختنی تعیین کنید. `FAOXIMA_TEST_DB_USER` و `FAOXIMA_TEST_DB_PASSWORD` مشخصات همان پایگاه آزمایشی‌اند. در صورت استفاده از Chromium محیط، `CHROMIUM_BIN` را تنظیم کنید.

```sh
review_dir=$(mktemp -d)
git worktree add --detach "$review_dir/base" 8d98ba30fe556463ea08973085e10a2b50256faf
test_file=scripts/tests/plat-018-agent-request-overview.php
FAOXIMA_TEST_DSN="$after_dsn" php "$test_file" --prepare-web "$review_dir/after"
FAOXIMA_TEST_DSN="$before_dsn" PLAT018_SOURCE_ROOT="$review_dir/base" \
  php "$test_file" --prepare-web "$review_dir/before"
mkdir "$review_dir/sessions"
FAOXIMA_TEST_DSN="$after_dsn" php -d session.save_path="$review_dir/sessions" \
  -S 127.0.0.1:38181 -t "$review_dir/after" "$test_file" &
after_pid=$!
FAOXIMA_TEST_DSN="$before_dsn" php -d session.save_path="$review_dir/sessions" \
  -S 127.0.0.1:38182 -t "$review_dir/before" "$test_file" &
before_pid=$!
trap 'kill "$after_pid" "$before_pid"' EXIT
PLAT018_URL=http://127.0.0.1:38181 PLAT018_BEFORE_URL=http://127.0.0.1:38182 \
  PLAT018_SCREENSHOTS="$review_dir/images" node scripts/tests/plat-018-agent-request-overview.cjs
```

شش تصویر واقعی تولید شدند. `after-320-rtl-dark.png` و `after-425-ltr-light.png` برای موبایل، `before-1280-rtl-light.png` و `after-1280-rtl-light.png` برای مقایسهٔ دسکتاپ و `empty-320-rtl-dark.png` برای نتیجهٔ خالی قابل بازتولیدند. fixture پیکربندی پایگاه، ایجاد نشست آزمایشی، و پاسخ shared sponsor را محلی جایگزین می‌کند. خود صفحه، هدر، سیاست نقش و SQL موجود اجرا می‌شوند. ارزیابی صفحه‌خوان و WebView خارج از این اجرا بود. این بسته یک بهبود گردش کار A10 در صفحهٔ فعلی است. بازگردانی commit به migration یا تغییر داده نیاز ندارد.
