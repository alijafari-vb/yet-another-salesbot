# PLAT-016 — قرارداد اجرایی نمای عمومی فروشگاه و پیش‌نمایش آفلاین

**نقش** A3 · **مبنا** `acf0d134abad26c504bae8254801b6c386383824` (SETUP-014) · **شاخه** `agent/a3/PLAT-016` · **Head آزموده‌شده** در PR. [کارت](../tasks/PLAT-016.md) · [دستور A5](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7586986027)

## نتیجه و مرز قرارداد

- در مبنا، مدل برند و کاتالوگ مستقیماً در JavaScript نمونه تعریف می‌شدند. اکنون PHP دقیقاً همان داده‌ای را می‌سازد که مرورگر می‌خواند. `StorePublicSnapshot` فیلدهای عمومی برند را از روی فهرست مجاز می‌سازد. `StorefrontCatalogSnapshot` ترتیب و متن نمایشی طرح‌ها را نگه می‌دارد. `StorefrontPreviewModel` برای ترکیب دو snapshot به `ScopeRef` صریح نیاز دارد. [نمونهٔ مبنا](https://github.com/alijafari-vb/yet-another-salesbot/blob/acf0d134abad26c504bae8254801b6c386383824/scripts/tests/fixtures/plat-013-storefront-preview.html#L272-L313) · [مدل برند](../../../src/Core/Storefront/StorePublicSnapshot.php) · [مدل کاتالوگ](../../../src/Core/Storefront/StorefrontCatalogSnapshot.php) · [ترکیب](../../../src/Core/Storefront/StorefrontPreviewModel.php)
- هر snapshot و هر ردیف کاتالوگ برابری دقیق دامنه را می‌سنجند. fixture دو tenant با همان شناسهٔ محلی فروشگاه و همان سه شناسهٔ محلی طرح دارد. اختلاط دامنه‌ها یا شناسهٔ تکراری در یک کاتالوگ رد می‌شود. `store_id` خروجی را ورودی جداگانهٔ عمومی تعیین می‌کند. نگاشت آن، منشأ scope و مجوز خواندن جزو پیش‌شرط‌های فراخوانندهٔ آینده‌اند. شناسه‌های داخلی، شناسهٔ مشتری، نشست، اعتبارنامه، نقش و مبلغ معتبر از فیلتر خروجی عبور نمی‌کنند. [ScopeRef](../../../src/Core/Scope/ScopeRef.php) · [آزمون قرارداد](../../../scripts/tests/plat-016-storefront-snapshot.php)
- مرورگر هویت، جهت، تم اولیه، فهرست و جزئیات را از JSON تولیدشده رندر می‌کند. متن‌های رابط خودش ترجمهٔ محلی‌اند. Draft و unavailable در fixture مقدار تهی و unknown بدون ورودی است. در هر سه حالت، رابط نمای خنثی یکسان دارد، متن پنجرهٔ جزئیات و مشخصات فروشگاه قبلی پاک می‌شود و بارگذاری قبلی لغو می‌شود. قالب خام حالت «دادهٔ پیش‌نمایش موجود نیست» دارد. فرمان تولید، یک HTML مستقل و قابل‌مرور بدون سرور می‌سازد. [قالب آفلاین](../../../scripts/tests/fixtures/plat-013-storefront-preview.html)

## مقایسهٔ منابع پین‌شده

| منبع و مجوز بررسی‌شده | نتیجهٔ کاربردی |
| --- | --- |
| AmoBot، MIT در `c24cfe9` | کاتالوگ دادهٔ طرح را از مسیر خواندن می‌گیرد و برای بارگذاری و فهرست خالی حالت دارد. در نمونهٔ YASB، همان جدایی بین داده و رندر با فایل تولیدشدهٔ آفلاین حفظ می‌شود. [کاتالوگ](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/resources/panel/src/apps/app/screens/buy/catalog.tsx#L49-L112) · [مجوز](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE) |
| ShopVPN، SHOPVPN SOURCE-AVAILABLE NETWORK COPYLEFT LICENSE v1.0 در `0963918` | مسیر وب برند و کاتالوگ را پس از تعیین tenant ترکیب می‌کند. نمونهٔ YASB برابری دقیق tenant و فروشگاه را هنگام ترکیب می‌سنجد و فقط محتوای نمایشی را برمی‌گرداند. [مسیر کاتالوگ](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L155-L167) · [مجوز](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE) |
| Mirza Bot، GNU AGPL v3 در `e4b7f8f` | خواندن طرح‌ها فیلتر نماینده و وضعیت طرح و ترتیب صریح دارد. خرید تابع جدا دارد. نمونهٔ YASB ترتیب دادهٔ ورودی و جدایی نمایش از خرید را حفظ می‌کند. [خواندن و خرید](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/api/miniapp.php#L641-L790) · [مجوز](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE) |

مقایسه از سورس و فایل مجوز همین نسخه‌ها انجام شد. تست شبکه‌ای روی سرویس‌های مرجع انجام نشد و هیچ کد یا دارایی از منابع منتقل نشد.

## شواهد آزمون و بازتولید

- `php scripts/tests/plat-016-storefront-snapshot.php` و syntax check هر چهار فایل PHP با PHP 8.2.36، 8.3.37 و 8.4.28 در کانتینر بدون شبکه گذشتند. آزمون جدید روی سورس مبنا با نبود کلاس و خروج ۲۵۵ شکست خورد. `plat-006-scope-ref.php` و هر ۳۲ مقایسهٔ نمایش برند `plat-014-brand-presentation.php` هم روی هر سه نسخه گذشتند.
- Chromium 156.0.8078.79 تحت Playwright 1.62.1 و Node 24.22.3 دوازده مسیر واقعی PHP تا مرورگر و هجده گذار به حالت خنثی را در ۳۲۰، ۴۲۵ و ۱۰۲۴ پیکسل، RTL/LTR و روشن/تاریک گذراند. حرکت صفحه‌کلید، برگشت focus از جزئیات، ابطال بارگذاری فروشگاه دیگر، پاک شدن شناسه و متن قبلی، صفر درخواست شبکه و نبود خطای صفحه بررسی شدند. حداقل کنتراست متن در نقاط نمونه‌برداری **۷٫۲۴:۱** بود. آزمون قبلی روی مبنا دوازده مسیر با دادهٔ ثابت و همین حداقل کنتراست را گذراند.
- مجموعهٔ کامل `miniapp-subscriptions.cjs`، هر ۶۵ آزمون `exp-002-api-retry.cjs`، هر ۱۱ آزمون verifier و `node --check` موفق بودند. مسیر جدید PHP در حلقهٔ فعلی آزمون‌های PHP قرار می‌گیرد. شواهد مرورگر این fixture از اجرای محلی به دست آمدند.
- `php scripts/tests/plat-016-storefront-snapshot.php --benchmark` در PHP 8.4.28 ساخت و اعتبارسنجی هر snapshot، ترکیب و JSON را در هفت نوبت اندازه گرفت. سه طرح با ۲٬۰۰۰ تکرار در هر نوبت میانهٔ ۱۳٫۱۹ میکروثانیه (بازهٔ ۱۱٫۶۷ تا ۱۷٫۶۹) و ۱٬۰۴۴ بایت JSON داشت. هزار طرح با ۱۰۰ تکرار در هر نوبت میانهٔ ۲٫۲۵ میلی‌ثانیه (بازهٔ ۲٫۲۲ تا ۲٫۵۸) و ۱۹۵٬۴۵۰ بایت JSON داشت. این اعداد فقط هزینهٔ ساخت در حافظه و کدگذاری نمونه‌اند.
- `--render-only` و اجرای عادی HTML مستقل یکسانی به اندازهٔ ۲۱٬۵۳۷ بایت ساختند. روی نسخهٔ جدید ۳۶ PNG و روی مبنا ۳۰ PNG ثبت شدند. مقایسهٔ بصری `amber-dark-details-320.png` قبل و بعد، `jade-light-1024.png` و `unknown-1024.png` بررسی شد. فرمان زیر همان HTML و تصاویر بعد از تغییر را بازتولید می‌کند.

```sh
review_dir=$(mktemp -d)
PLAT016_HTML="$review_dir/storefront.html" PLAT013_SCREENSHOTS="$review_dir/after" \
  node scripts/tests/plat-013-storefront-preview.cjs
mkdir -p "$review_dir/base" "$review_dir/before"
git archive acf0d134abad26c504bae8254801b6c386383824 \
  scripts/tests/plat-013-storefront-preview.cjs scripts/tests/fixtures/plat-013-storefront-preview.html \
  | tar -xf - -C "$review_dir/base"
PLAT013_SCREENSHOTS="$review_dir/before" \
  node "$review_dir/base/scripts/tests/plat-013-storefront-preview.cjs"
```

آزمون مرورگر به PHP و Playwright در مسیرهای محیط نیاز دارد. در صورت استفاده از نسخه‌های نصب‌شدهٔ دیگر، `PHP_BIN` و `CHROMIUM_BIN` را تنظیم کنید و برای اجرای اسکریپت مبنا از مسیر موقت، Playwright را در `NODE_PATH` در دسترس بگذارید. برای تولید صرف HTML، `PLAT016_HTML` را تعیین کنید و آرگومان `--render-only` بدهید. این حالت از PHP و Node استفاده می‌کند.

## مرز rollout

این تحویل یک گام آزمایشی برای A05/A06/B01 است. تنها گونه‌های فعال fixture فارسی و انگلیسی با نشان حروفی و بدون مقصد پشتیبانی هستند. فعال‌سازی مسیر عمومی به تصمیم مالک دربارهٔ namespace مرجع opaque، binding و خروجی ناشناخته/پیش‌فرض نیاز دارد. A1 قرارداد کاتالوگ و مرجع تجاری را تعیین می‌کند. A2 نشر دارایی، cache و ابطال را بررسی می‌کند. A4 اتصال نمای اولیه و به‌روزرسانی هنگام تغییر فروشگاه را هم‌راستا می‌کند. آزمون اجرایی resolver، مجوز دسترسی، محیط واقعی و مرورگرهای دیگر خارج از شواهد این بسته‌اند. بازگردانی این commit به migration یا تغییر داده نیاز ندارد. [قرارداد پیشنهادی برند](../decisions/PLAT-009.md) · [مرجع عمومی و چرخه](../decisions/PLAT-011.md)
