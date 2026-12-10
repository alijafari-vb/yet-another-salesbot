# PLAT-013 — پیش‌نمایش آفلاین فروشگاه

**مبنا** `e16c73a2833070be2c41ca3166cdbe6e953a56e0` · **شاخه** `agent/a3/PLAT-013` · **Head آزموده‌شده** در PR. [کارت](../tasks/PLAT-013.md) · [مجوز محدوده](../decisions/accepted/STABILIZATION-007.md)

یک fixture مستقل HTML دو snapshot مصنوعی از فرادادهٔ پیشنهادی را نمایش می‌دهد. کهربا فارسی و RTL است و Jade انگلیسی و LTR. کنترل‌های نمونه هر دو تم را برای هر دو برند نشان می‌دهند. حالت خنثی نشان، کارت‌ها و مرجع snapshot قبلی را از نما پاک می‌کند. کارت‌ها عنوان، متن و دو مقدار نمایشی ساختگی دارند. دادهٔ کارت‌ها در fixture جدا از شیء فراداده تعریف شده است. پالت، نشان حروفی، متن و چیدمان صرفاً نمونه‌اند. [پیشنهاد فراداده](../decisions/PLAT-009.md) · [پیشنهاد چرخهٔ عمومی](../decisions/PLAT-011.md) · [fixture](../../../scripts/tests/fixtures/plat-013-storefront-preview.html)

نمونه از کنترل‌های بومی، عنوان‌های سلسله‌مراتبی، وضعیت انتخاب، نشانهٔ فوکوس و اعلان تغییر نما استفاده می‌کند. HTML، CSS و JavaScript در خود فایل‌اند. بارگذاری وابستگی، احراز، resolver، دادهٔ واقعی، ذخیره‌سازی، cache یا عملیات خرید در fixture وجود ندارد. Mini App فعلی همچنان برند را از تنظیمات همان نصب می‌خواند و `brand_info` از مسیر جداگانهٔ احرازشده استفاده می‌کند. [پوستهٔ فعلی](../../../app/index.php#L33-L58) · [برند فعلی](../../../src/Api/Handlers/BrandHandler.php#L111-L116)

## شواهد اجرا

- آزمون پیش از افزودن HTML با `ENOENT` و خروجی ۱ متوقف شد. Chromium مدیریت‌شده ناوبری `file:` را هم مسدود کرد. runner نهایی HTML محلی را با Playwright در یک context آفلاین روی سند خالی بار می‌کند و رخدادهای شبکه و خطاهای مرورگر را ثبت می‌کند. این روش به سرور محلی نیاز ندارد.
- `node --check scripts/tests/plat-013-storefront-preview.cjs` و آزمون Chromium 156 با Node 24.22.3 گذشتند. ۱۲ ترکیب برند و تم، سه نمای خنثی و گذار از هر دو برند در عرض‌های ۳۲۰، ۴۲۵ و ۱۰۲۴ پیکسل بررسی شدند. آزمون جهت ستون، نبود overflow، عنوان‌ها، فوکوس صفحه‌کلید، پاک‌شدن محتوای قبلی و صفر درخواست شبکه را تأیید کرد. کمینهٔ کنتراست متن در جفت‌رنگ‌های نمونه‌برداری‌شده **۷٫۲۴:۱** بود.
- دستور زیر ۱۵ PNG در فضای محلی تولید کرد. تصاویر `amber-dark-320.png`، `jade-light-1024.png` و `unavailable-425.png` به‌صورت بصری بررسی شدند. PNGها خارج از diff نگه داشته می‌شوند.

```bash
CHROMIUM_BIN=/usr/bin/chromium \
NODE_PATH=/opt/codex/runtimes/codex-primary-runtime/dependencies/node/node_modules \
PLAT013_SCREENSHOTS=/workspace/work/plat013-screenshots \
node scripts/tests/plat-013-storefront-preview.cjs
```

بدون `CHROMIUM_BIN`، Playwright از Chromium نصب‌شدهٔ خودش استفاده می‌کند. `PLAT013_SCREENSHOTS` اختیاری است. فرمان fixture به‌صورت مستقل اجرا می‌شود. اجرای پنج چک موجود با workflow فعلی انجام می‌شود.

- آزمون قبلی مرورگر Mini App و هر ۶۵ آزمون انتقال API گذشتند. هر ۱۱ آزمون واحد کنترل محدوده موفق بودند. کنترل دامنهٔ مبنا و `git diff --check` برای head نهایی در PR ثبت می‌شوند.

محدوده سه افزودن است. [HTML](../../../scripts/tests/fixtures/plat-013-storefront-preview.html) · [آزمون](../../../scripts/tests/plat-013-storefront-preview.cjs) · همین گزارش. بازگردانی PR فقط نمونه و آزمونش را حذف می‌کند. شواهد مرورگر محدود به Chromium و دادهٔ مصنوعی است. آزمون خوانش واقعی screen reader، WebView و قرارداد resolver به task مصوب بعدی وابسته است. تصمیم‌های عمومی PLAT-009 و PLAT-011 همچنان برای مالک بازند.
