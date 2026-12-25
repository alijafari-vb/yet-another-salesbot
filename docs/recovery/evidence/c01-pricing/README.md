# C01.02–C01.04 — قیمت سفارشی، پلن سه فروشگاه و بازبینی نرخ سمت سرور

- پایه: `f2d6bb9` روی شاخهٔ `openbot/309`.
- commit کد و تست: `6db2a56a498483e318fb0b870c1fd7ff56d5e92c` (شاهد در commit بعدی کنار آن ثبت شد).
- محدوده: فقط قیمت‌گذاری، پلن فروشگاه، پیش‌فاکتور/سفارش و تست مرتبط؛ Production HOLD و staging، اسرار، تلگرام/پول واقعی دست‌نخورده ماندند. فایل‌های untracked نامرتبط (`docs/openbot/__pycache__`, `progress.py`, `v1-acceptance*`, `docs/recovery/evidence/v1-acceptance`, `node_modules`) دست‌نخورده و commit نشدند.

## فایل‌های تغییرکرده

- هستهٔ قیمت: `src/Orders/Pricing/PriceBreakdown.php` (جدید)، `CustomDuration.php`، `ExchangePricing.php`.
- API: `src/Api/Handlers/CustomPriceHandler.php`، `PurchaseHandler.php`، `ServiceRenewPreviewHandler.php`، `ServiceRenewConfirmHandler.php`، `ServiceRenewOptionsHandler.php`، `DiscountValidateHandler.php`.
- بات و پنل: `src/Telegram/Handlers/{ConfirmPurchase,ConfirmRenewal,PurchaseDiscount,PurchaseSelection,RenewalSelection,BulkPurchaseSelection,ConfirmBulkPurchase}.php`، `src/Admin/Telegram/Conversation/CustomDuration.php`، `src/Admin/Reporting/ManualSaleProvisioning.php`، `src/Admin/Web/Pages/PanelProviders.php`، `table.php`.
- پلن/پیش‌فاکتور/سفارش: `src/Orders/Checkout/SellerPlans.php`، `CheckoutOffers.php`، `CheckoutDrafts.php`، `CheckoutDraftCache.php`، `CheckoutInvoices.php`، `src/Api/Endpoints/CheckoutDraft.php`، `src/Api/Runtime/SellerPlanWorkspace.php`.
- وب/PWA/مینی‌اپ: `app/assets/v1.3.5/custom-duration.js`، `pages/buy.js`، `pages/service.js`، `design-screens.js`، `design-workspace.js`، `seller-store.js`.
- تست: `scripts/tests/c01-pricing.php` (جدید).

## C01.02 — نرخ زمان، حجم، IP و ارز با توضیح محاسبه

- `CustomDuration::fx_custom_resolve` ستون/نرخ مستقل `pricecustomip` را در کنار `pricecustomvolume` و `pricecustomtime` برای هر نقش `f/n/n2` می‌خواند، سقف IP را از `ConnectionPolicy::customIpLimit` سمت سرور می‌گیرد و هر دو بخش حجم/زمان/IP را با `ExchangePricing` (نوع جدید `custom_ip`) تبدیل می‌کند. `pricecustomip` به `marzban_panel` اضافه و در `table.php` با `rxSafeAddColumn` مهاجرت می‌کند و در فرم وب پنل (`PanelProviders::ROLE_FIELDS`) قابل تعریف است.
- ورودی نامعتبر (منفی، اعشاری، غیرعددی، خارج از بازه) در `CustomDuration` و handlerها رد می‌شود؛ محاسبه فقط سمت سرور است و `price`/`total` ارسالی کلاینت در مسیرهای خرید/تمدید/قیمت سفارشی استفاده نمی‌شود.
- ترکیب تخفیف با ترتیب قطعی «کد تخفیف سپس تخفیف سطح» روی مبلغ باقیمانده در `PriceBreakdown::applyDiscounts` اعمال می‌شود، هر مرحله به باقیمانده محدود است و مبلغ نهایی هرگز منفی نمی‌شود. کد + سطح در APIها با `blockIfUserDiscount=false` پشتیبانی می‌شود.
- نسخهٔ نرخ ارز (`rate_version`) از پیکربندی/نرخ مؤثر مشتق و در snapshot و خروجی‌ها ثبت می‌شود. `PriceBreakdown::build/explain` و `CustomDuration::fx_custom_price_text` خط‌به‌خط پایه، حجم، زمان، IP، ارز (+ ضریب/اختلاف و نسخه)، هر تخفیف، گرد کردن و مبلغ نهایی را برمی‌گردانند. پاسخ `custom_price` و `service_renew_preview` فیلدهای `breakdown`/`explanation`/`rate_version` دارند و خلاصهٔ قیمت مینی‌اپ/وب همین ردیف‌ها را نمایش می‌دهد.

نمونهٔ عددی تست‌شده (پنل با حداقل/حداکثر ۱۰۰ گیگ و ۳۶۵ روز، سقف IP=۲، نرخ حجم/زمان/IP برای `f`: ۵٬۰۰۰/۱٬۰۰۰/۲۰٬۰۰۰ تومان، ارز پایه ۵۰٬۰۰۰ و نرخ دستی ۶۰٬۰۰۰ با گِرد ۱٬۰۰۰ تومان، کاربر با تخفیف سطح ۲۰٪ و کد `OFF10` ۱۰٪):

- حجم: `10 × 5,000 = 50,000`؛ زمان: `30 × 1,000 = 30,000`؛ IP: `2 × 20,000 = 40,000`؛ جمع پایه: `120,000`.
- ارز: ضریب `1.2`، افزایش `+24,000`؛ جمع تبدیل‌شده: `144,000`.
- تخفیف کد ۱۰٪: `−14,400`؛ باقیمانده `129,600`؛ تخفیف سطح ۲۰٪: `−25,920`؛ جمع تخفیف `40,320`.
- گرد کردن نرخ: `+320`؛ مبلغ نهایی: `104,000 تومان`. تست همین اعداد و وجود همهٔ ردیف‌ها در `breakdown`، `explanation` و متن بات را بازخوانی می‌کند. نرخ‌های سه نقش `f/n/n2` نیز مستقل آزموده شدند (`120,000` / `94,000` / `68,000` تومان).

## C01.03 — فقط حجم، روز و قیمت تومان، نام خودکار/دلخواه، نرخ مستقل و سود زنده

- `SellerPlans` نام خودکار `۱۰ گیگابایت · ۳۰ روزه` را وقتی نام خالی است می‌سازد و نام دلخواه اختیاری را در `name` نگه می‌دارد؛ همین نام در فهرست/فرم مالک، مینی‌اپ و کاتالوگ عمومی دیده می‌شود.
- هر فروشگاه `seller_plan_catalog` مستقل دارد؛ در تست، پلن یکسان ۱۰ گیگ/۳۰ روز در سه فروشگاه اصلی/الف/ب با نرخ ۱۰۰/۱۱۰/۱۲۰ هزار تومان ساخته شد. تغییر فقط نمایندهٔ الف به فروش ۱۱۵ و تمدید ۹۵ هزار تومان، اصلی و ب را دست‌نخورده گذاشت (نسخهٔ ب هم تغییر نکرد). چهار کانال از هستهٔ مشترک `CheckoutOffers`/`CheckoutDraft` استفاده می‌کنند؛ در تست، HTTP مینی‌اپ/وب برای سه فروشگاه و مسیرهای بات/فروشگاه موجود در fixtureهای `agent-plans`/`primary-checkout` همین قیمت مشترک را می‌خوانند.
- فرم و فهرست مالک (`SellerPlanWorkspace`، `seller-store.js` و `design-screens.js`) هزینه و سود خرید و تمدید را زنده نشان می‌دهند؛ مدل مالک برای هر پلن شامل `profit`/`renewProfit` است. کاتالوگ عمومی مشتری فقط `offer/label/finalPrice` برمی‌گرداند و تست صریحاً نبود `cost`/`profit`/«هزینه»/«سود» را در پاسخ `view=offers` بررسی می‌کند.
- فرم وب/PWA (طراحی ۳٫۲) ورودی اختیاری نام، برآورد مصرف روزانه (`حجم ÷ روز`) و نمایش `نسخهٔ نرخ` را دارد؛ مدل `owner/products` و `owner/editor` هم `rateVersion` و سود/هزینه را برمی‌گردانند. تست، خواندن فرم، پیش‌نمایش و commit نام دلخواه «پلن ویژه ب» را روی فروشگاه ب انجام داد.

## C01.04 — نسخهٔ نرخ، حفظ پیش‌فاکتور معتبر و توقف زیان

- سناریوی هزینه ۱۲۰ → ۱۳۰ با فروش ۱۸۰: در نسخهٔ ۱۲۰ سود خرید `60,000` و در نسخهٔ ۱۳۰ سود `50,000` تومان شد و نسخهٔ نرخ عوض شد. `CheckoutOffers` نسخهٔ نرخ و هزینه را در `delivery_terms` پیش‌فاکتور می‌نویسد (`rateVersion`/`version`/`costToman` و `renewCostToman`) و پاسخ ساخت/خواندن پیش‌فاکتور و خلاصهٔ سفارش/فاکتور آن را برمی‌گرداند.
- پیش‌فاکتور معتبر قبل از تغییر (مبلغ ۱۸۰٬۰۰۰ و نسخهٔ قدیم) پس از تغییر هزینه و تغییر نسخه قابل خواندن ماند و سفارش ساخته‌شده از آن همان نسخه را داشت. ارسال نسخهٔ کهنه (`rateVersion` یا `version`) در درخواست پیش‌فاکتور جدید با HTTP 409 و کد `stale_rate_version` رد شد؛ پیش‌فاکتور جدید بدون نسخه یا با نسخهٔ جاری مبلغ/نسخهٔ تازه را گرفت.
- ذخیرهٔ نرخ با فروش کمتر از هزینه سمت سرور (`129,000 < 130,000`) و تمدید کمتر از هزینهٔ تمدید (`90,000 < 100,000`) رد شد و کاتالوگ/نسخه تغییر نکرد. با افزایش هزینه به ۲۰۰٬۰۰۰ بالای فروش ۱۸۰٬۰۰۰، پلن به‌صورت خودکار `active=false`، `loss=true` و `needsReview=true` شد، از کاتالوگ مشتری حذف شد و پیش‌فاکتور جدید ۴۰۴ گرفت، ولی پیش‌فاکتور معتبر قبلی حفظ شد. پس از بازبینی و قیمت‌گذاری مجدد ۲۰۵٬۰۰۰ پلن دوباره فعال و قابل صدور شد.

## دستورها و خروجی واقعی

محیط محلی: PHP 8.2.12 روی Windows و MariaDB 10.4.32 محلی (پورت 3307) با دیتابیس‌های موقت تازه؛ متغیرهای پروکسی برای loopback حذف شدند:

```bash
FAOXIMA_TEST_DSN="mysql:host=127.0.0.1;port=3307;dbname=c01_final_unicode;charset=utf8mb4" \
FAOXIMA_TEST_DB_USER=root FAOXIMA_TEST_DB_PASSWORD="" \
php scripts/tests/c01-pricing.php
# C01.02 custom duration, volume, IP, versioned currency, combined discounts and explanation passed.
# C01.03 independent seller rates, auto/custom names, live cost/profit, customer privacy and web/PWA plan model passed.
# C01.04 server rate version, valid pre-invoice preservation, stale 409, loss rejection and review stop passed.
# EXIT=0
```

همین تست با collation `utf8mb4_general_ci` هم `EXIT=0` شد.

رگرسیون‌های اجراشده روی دیتابیس‌های تازه:

```text
php scripts/tests/product-audiences.php            → Product creation and edits... passed. EXIT=0
php scripts/tests/checkout-drafts.php              → 2.1 checkout drafts... passed. EXIT=0
php scripts/tests/operation-recovery.php           → Invoice protection... passed. EXIT=0
php -d extension=gd scripts/tests/manual-sales.php → ...M01.2 manual dossier... Order, dossier, report and Telegram partial receipt projections agree. EXIT=0
php scripts/tests/manual-sale-receipts.php         → M01.5c receipts... passed. EXIT=0
php scripts/tests/manual-sales-assignments.php     → M01.4 dossier... passed. EXIT=0
php scripts/tests/subscription-parity.php          → Subscription identity, pricing, transfer... passed. EXIT=0
php scripts/tests/v1-07.php                        → V1.07 seller bot passed... EXIT=0
php scripts/tests/v1-10.php                        → V1.10 legacy wallet... passed. EXIT=0
php -S 127.0.0.1:43500 scripts/tests/market-rates.php &
for mode in primary partial swapwallet wallex unavailable; do
  php scripts/tests/market-rates.php "$mode" || exit 1
done
# Market rates: primary/partial/swapwallet/wallex/unavailable passed.
```

Lint و بررسی:

```bash
for f in $(git diff --name-only 6db2a56^ -- '*.php'); do php -l "$f"; done   # همه بدون خطا
for f in app/assets/v1.3.5/{custom-duration,design-screens,design-workspace,seller-store}.js \
         app/assets/v1.3.5/pages/{buy,service}.js; do node --check "$f"; done  # همه بدون خطا
git diff --check                                                          # تمیز
```

## محدودیت‌ها و ریسک‌های باقیمانده

- اجرای محلی PHP 8.2.12 بود؛ ماتریس CI همین تست را روی PHP 8.2 و 8.4 و MariaDB 11.4/MySQL 8.0 اجرا می‌کند. تست مرورگر (`seller-plans.cjs`/`primary-checkout.php`) در این محیط اجرا نشد و فقط `node --check` شد؛ در CI fixture چهارورودی مسیر واقعی بات/وب/PWA را پوشش می‌دهد.
- `scripts/tests/checkout-draft-api.php` در ویندوز به‌دلیل خطای دسترسی `symlink()` روی دیتابیس موقت متوقف شد (خطای محیط، نه assertion کد)؛ `checkout-drafts.php` و تست C01 مسیرهای مشابه را پوشش دادند.
- توقف پلن زیان‌ده خودکار است و برای فعال‌سازی مجدد مالک/مدیر باید قیمت را بازبینی و ذخیره کند؛ صف تأیید جداگانهٔ مدیر ساخته نشد (خارج از محدودهٔ این بسته، رفتار فعلی «توقف تا بازبینی نرخ» را حفظ می‌کند).
- مسیر قیمت سفارشی قدیمی برای پیش‌فاکتور FX همچنان با تغییر نرخ ۴۰۹ می‌دهد؛ «حفظ پیش‌فاکتور تا انقضا» روی پیش‌فاکتور پلن فروشگاه (C01.04) پیاده و تست شد. در تمدید سفارشی قدیمی، گِرد کردن پیش از تخفیف در برخی نرخ‌های غیررُند می‌تواند اختلاف یک پلهٔ گرد کردن ایجاد کند؛ برای قیمت‌های خرید/سفارش‌های تست‌شده یکسان است.
- ستون افزایشی `pricecustomip` در `table.php` اضافه شد؛ در استقرار واقعی باید `table.php` اجرا شود. داده/جدول موجود حذف نمی‌شود.

## یادداشت برگشت

برای برگشت، commitهای این بسته را معکوس کنید (`git revert 6db2a56` و commit شاهد). جدول `seller_plan_catalog` و ردیف‌های نسخه‌دار، ستون `pricecustomip` و پیش‌فاکتور/سفارش‌های ساخته‌شده را حذف نکنید؛ نسخهٔ قبلی می‌تواند ستون اضافه و رکوردهای قدیمی را نادیده بگیرد. پیش از بازگشایی فروش، پیش‌فاکتورهای باز و نرخ‌های فعلی را بازخوانی کنید. Production HOLD است و staging دست‌نخورده ماند.

## پیوست CI — اصلاح کاتالوگ اسکیما

اجرای CI `51826133216` روی `0603724` دو کار `release-preflight` و `release-preflight-mysql` را با `RuntimeError: Database catalog differed after upgrade` متوقف کرد. علت: `pricecustomip` هم در `CREATE TABLE` و هم در مهاجرت میانی `table.php` بود؛ در نصب تازه پیش از `reservation_settings` و در ارتقا انتهای جدول اضافه می‌شد و `ORDINAL_POSITION` کاتالوگ فرق می‌کرد. اصلاح: حذف ستون از `CREATE TABLE` و انتقال `rxSafeAddColumn` به بلوک پایانی پس از `stock_source_panel` تا در نصب تازه و ارتقا آخرین ستون باشد. بازآزمایی محلی روی MariaDB 10.4 (نصب تازه با `table.php` جدید و ارتقا از `f2d6bb9`): هر ۲۷۴۷ ردیف شش پرس‌وجوی `docs/recovery/schema/catalog.sql` یکسان شد و `php -l table.php` بدون خطا بود.
