# PLAT-014 — نمایش مشترک برند و مسیر نمونهٔ فروشگاه

**نقش** A3 · **مبنا** `cf97ae52bb4d47614ae42da00fbeaaeedda5970a` (SETUP-012) · **شاخه** `agent/a3/PLAT-014` · **Head آزموده‌شده** در PR. [کارت](../tasks/PLAT-014.md) · [دستور A5](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7585170550)

## تغییر و سازگاری

- در مبنا پوستهٔ Mini App شش مقدار برند را مستقیم از `shopSetting` می‌خواند و منطق فایل لوگو را تکرار می‌کرد. `brand_info` همان شش مقدار را همراه با دو تنظیم حالت می‌خواند. اکنون خواندن شش کلید و ساخت هویت، اعتبارسنجی رنگ و انتخاب لوگو در یک کلاس مشترک است. هر مسیر adapter خواندن خودش را دارد. ترتیب کلیدهای خروجی، سازوکار دسترسی ویرایش و آپلود، قرارداد `is_admin` و سیاست cache هر مسیر با diff بررسی شدند. [پوستهٔ مبنا](https://github.com/alijafari-vb/yet-another-salesbot/blob/cf97ae52bb4d47614ae42da00fbeaaeedda5970a/app/index.php#L33-L115) · [API مبنا](https://github.com/alijafari-vb/yet-another-salesbot/blob/cf97ae52bb4d47614ae42da00fbeaaeedda5970a/src/Api/Handlers/BrandHandler.php#L32-L120) · [کلاس مشترک](../../../src/Core/Storefront/LegacyBrandPresentation.php)
- پوسته فاصله‌های تنظیمات متنی، رنگ خالی در نبود مقدار معتبر، dark در اولین نمایش و خواندن مستقل QR را حفظ می‌کند. API متن و رنگ را trim می‌کند، رنگ پیش‌فرض `#7c5cff` دارد، تنظیمات حالت را اعمال می‌کند و `has_custom_logo` را برمی‌گرداند. لوگوی سفارشی معتبر اولویت دارد. حذف یا غیبت لوگوی سفارشی در حالت `custom` به حروف آغازین می‌رسد. پوسته برای لوگوی بسته‌بندی‌شده MIME تاریخی JPEG را حفظ می‌کند و API تشخیص نوع فایل را انجام می‌دهد. مقدار غیر scalar در نمایش متنی پوسته غایب محسوب می‌شود تا تبدیل نامعتبر PHP هشدار تولید نکند. فایل سفارشی با فرمت نامعتبر پیش از خواندن کامل رد می‌شود.
- نمونهٔ آفلاین از کاتالوگ به پنجرهٔ جزئیات طرح می‌رسد. دو برند مصنوعی کهربا و Jade پالت، محتوای نمونه و جهت متفاوت دارند. نمونه برای نمایش بارگذاری از تأخیر محلی ۲۲۰ میلی‌ثانیه استفاده می‌کند. تغییر وضعیت، timer قبلی را لغو و محتوای قبلی را پاک می‌کند. بستن جزئیات با Escape یا دکمهٔ بازگشت focus را به همان طرح برمی‌گرداند. کاتالوگ مصنوعی جدا از نمونهٔ `StorePublic` نگهداری می‌شود. [نمونه](../../../scripts/tests/fixtures/plat-013-storefront-preview.html) · [آزمون مرورگر](../../../scripts/tests/plat-013-storefront-preview.cjs)

## مقایسهٔ خواندنی منابع

| منبع و مجوز بررسی‌شده | نتیجهٔ کاربردی |
| --- | --- |
| AmoBot، MIT در `c24cfe9` | نحوهٔ ارائهٔ وضعیت بارگذاری و خالی در کنار فهرست، مبنای مقایسهٔ خوانایی بود. نمونهٔ YASB از فهرست محلی و بازخورد مرحله‌ای استفاده می‌کند. [کاتالوگ](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/resources/panel/src/apps/app/screens/buy/catalog.tsx#L79-L112) · [مجوز](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE) |
| ShopVPN، SHOPVPN SOURCE-AVAILABLE NETWORK COPYLEFT LICENSE v1.0 در `95a9b11` | جدا بودن سربرگ برند و قسمت طرح‌ها برای ساختار نمونه بررسی شد. [پوسته](https://github.com/mehdirafatpanah/Shopvpn/blob/95a9b11a0f98050fbda03678d6c0068c3f331e52/web_store/static/index.html#L39-L54) · [مجوز](https://github.com/mehdirafatpanah/Shopvpn/blob/95a9b11a0f98050fbda03678d6c0068c3f331e52/LICENSE) |
| Mirza Bot، مخزن `mahdiMGF2/mirzabot` با GNU AGPL v3 در `e4b7f8f` | جدایی خواندن کاتالوگ فیلترشده از عملیات خرید بررسی شد. جزئیات طرح در نمونهٔ YASB فقط خواندنی است. [ورودی‌های Mini App](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/api/miniapp.php#L685-L790) · [مجوز](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE) |

مقایسه از سورس پین‌شده انجام شد. کد، متن و دارایی از منابع منتقل نشد.

## شواهد اجرا

- `php scripts/tests/plat-014-brand-presentation.php` با PHP 8.2.36، 8.3.37 و 8.4.28 در کانتینر بی‌شبکه موفق شد. ۱۶ fixture برای هر یک از دو نقطهٔ ورود، ۳۲ مقایسهٔ نوع، مقدار و ترتیب کلیدها انجام دادند. همین آزمون با `PLAT014_SOURCE_ROOT` روی checkout مبنا و PHP 8.4.28 نیز هر ۳۲ مقایسه را گذراند. چهار فایل PHP با `php -l` بررسی شدند. harness پوسته و handler واقعی را با DB مصنوعی اجرا کرد. احراز gateway و هدرهای HTTP از روی کد بررسی شدند.
- در PHP 8.4.28، microbenchmark ایزولهٔ `buildBrandPayload` با DB مصنوعی، ۱۰۰ بار گرم‌سازی و ۷ نوبت ۱۵۰۰‌تایی، میانهٔ ۱۴٫۴۰ میکروثانیه روی مبنا و ۱۴٫۳۴ میکروثانیه روی نسخهٔ جدید داد. هر دو ۸ خواندن شبیه‌سازی‌شده برای دادهٔ برند در هر فراخوانی داشتند. این اندازه‌گیری نوسان کوتاه‌مدت و سربار فراخوانی را نشان می‌دهد. تأخیر DB یا بار تولید اندازه‌گیری نشد.
- Chromium 156.0.8078.79 تحت Playwright دوازده مسیر باز کردن و بستن جزئیات، حالت بارگذاری و عدم دسترسی، تغییر برند هنگام بارگذاری، نبود درخواست شبکه و نبود خطای کنسول را در ۳۲۰، ۴۲۵ و ۱۰۲۴ پیکسل بررسی کرد. حداقل کنتراست متن در نقاط نمونه‌برداری **۷٫۲۴:۱** بود. آزمون جدید روی HTML مبنا در انتظار heading بارگذاری با کد خروج ۱ شکست خورد و روی نمونهٔ جدید گذشت. `node --check` هم گذشت.
- ۳۰ تصویر واقعی با فرمان زیر ثبت شدند. نمونه‌های بازبینی بصری شامل `amber-dark-details-320.png` برای جزئیات RTL، `jade-light-1024.png` برای کاتالوگ LTR و `unavailable-425.png` برای نمای خنثی بودند. تصاویر در پوشهٔ کاری اجرا نگهداری می‌شوند و با همین فرمان بازتولید می‌شوند.

```sh
CHROMIUM_BIN=/usr/bin/chromium \
NODE_PATH=/opt/codex/runtimes/codex-primary-runtime/dependencies/node/node_modules \
PLAT013_SCREENSHOTS=/workspace/work/plat014-screenshots \
node scripts/tests/plat-013-storefront-preview.cjs
```

- آزمون مرورگری موجود `miniapp-subscriptions.cjs`، همهٔ ۶۵ تست `node --test scripts/tests/exp-002-api-retry.cjs` و همهٔ ۱۱ تست `python3 tools/coordination/test_verify_scope.py` گذشتند. ارزیابی صفحه‌خوان، Telegram WebView و Firefox در این اجرا انجام نشد.

## مرز اتصال بعدی

این تحویل یک گام برای A05 و B01 است. امتیاز پذیرش کامل roadmap به اتصال فروشگاه مجاز و آزمون‌های یکپارچهٔ آن وابسته است. پس از تصمیم مالک دربارهٔ binding، lifecycle و cache، قرارداد پیشنهادی `StorePublic` باید فقط از خواندن دقیق و تأییدشدهٔ `ScopeRef::storeScoped` تغذیه شود. پذیرش pilot به fixture دو tenant با شناسهٔ محلی همسان، عدم نمایش محتوای قبلی طی تغییر scope و پاسخ خنثی برای binding نامعتبر وابسته است. قرارداد کاتالوگ و قیمت با A1، نشر و ابطال cache با A2 و رندر و نسل پاسخ با A4 هماهنگ می‌شود. مالکیت مشتری، پرداخت و provisioning وابستگی‌های مستقل باقی می‌مانند. بازگردانی این commit به migration یا تغییر داده نیاز ندارد. [قرارداد برند](../decisions/PLAT-009.md) · [نمای عمومی و ابطال](../decisions/PLAT-011.md)
