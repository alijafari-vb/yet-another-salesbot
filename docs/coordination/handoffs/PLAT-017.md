# PLAT-017 — دایرکتوری آفلاین فروشگاه و آزمون binding

**نقش** A3 · **مبنا** `391dde77335c546a73078e83ccb72cd227e87bbb` (SETUP-015) · **شاخه** `agent/a3/PLAT-017` · **Head آزموده‌شده** در PR. [کارت](../tasks/PLAT-017.md) · [دستور A5](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7588843962)

## قرارداد آزمایشی

- در مبنا، emitter فروشگاه‌ها را مستقیماً از snapshotهای PLAT-016 به مرورگر می‌داد. این بسته سه قطعهٔ خالص اضافه می‌کند. `StoreBindingFixture` نام نمونه، مرجع عمومی، دامنهٔ دقیق و نسخه‌های موردانتظار را اعتبارسنجی می‌کند. `StoreDirectoryPreview` projection قبلی را بازاستفاده می‌کند و scope، مرجع و نسخه‌های برند و کاتالوگ را با binding می‌سنجد. `StoreDirectoryFixture` انتخاب‌ها را با نام نمونه ایندکس می‌کند و فقط projection تأییدشدهٔ حالت فعال را نگه می‌دارد. نام نمونه، وضعیت binding و نسخه‌های داخلی وارد خروجی عمومی نمی‌شوند. [emitter مبنا](https://github.com/alijafari-vb/yet-another-salesbot/blob/391dde77335c546a73078e83ccb72cd227e87bbb/scripts/tests/plat-016-storefront-snapshot.php#L78-L95) · [binding](../../../src/Core/Storefront/StoreBindingFixture.php) · [ترکیب](../../../src/Core/Storefront/StoreDirectoryPreview.php) · [دایرکتوری](../../../src/Core/Storefront/StoreDirectoryFixture.php)
- نمونه‌ها دو tenant با همان شناسهٔ محلی فروشگاه و طرح دارند. نام و مرجع به‌صورت رشتهٔ دقیق تطبیق می‌خورند. مرجع تکراری میان دو tenant و ترکیب scope یا نسخهٔ ناسازگار در ساخت دایرکتوری رد می‌شود. در lookup، مرجع یا نسخهٔ خالی، نام ناشناخته، مرجع فروشگاه دیگر، draft، unavailable و نسخهٔ قدیمی خروجی خنثی دارند. انتخاب صریح برای تمام خروجی‌های موفق لازم است.
- دو دایرکتوری مستقل، دو نسل کهربا را با مرجع عمومی ثابت نشان می‌دهند. نسخهٔ تازه نام برند و یک طرح را عوض می‌کند و انتخاب binding قدیمی از دایرکتوری تازه نتیجه نمی‌دهد. آزمون جداگانه تغییر نسخهٔ برند و کاتالوگ را با binding ثابت هم می‌پذیرد. نسخه‌ها برچسب‌های مقایسهٔ دقیق fixture هستند. مدل تاریخچهٔ انتشار، ترتیب نسخه و گذار lifecycle به تصمیم‌های بعدی وابسته‌اند. [نمونه و آزمون](../../../scripts/tests/plat-017-store-directory.php)
- HTML مستقل فقط projection نهایی PHP را برای هر گزینهٔ نمایشی می‌خواند. هنگام تغییر گزینه، مشخصات، طرح و پنجرهٔ جزئیات قبلی پاک می‌شوند. حالت «Stale» همان نمای خنثی سایر موارد را نشان می‌دهد. خواندن نمونه به شبکه، session یا دادهٔ عملیاتی وابسته نیست. [قالب آفلاین](../../../scripts/tests/fixtures/plat-013-storefront-preview.html)

## مقایسهٔ منابع پین‌شده

| منبع و مجوز بررسی‌شده | نتیجهٔ کاربردی |
| --- | --- |
| AmoBot، MIT در `c24cfe9` | وب و ربات قواعد تسویه را از سرویس مشترک می‌گیرند و صلاحیت طرح و سرور را بررسی می‌کنند. YASB projection قبلی را برای نمایش بازاستفاده می‌کند و صلاحیت خرید و checkout را به قرارداد جدا واگذار می‌کند. [سرویس checkout](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Store/Services/CustomerCheckout.php#L63-L87) · [مجوز](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE) |
| ShopVPN، SHOPVPN SOURCE-AVAILABLE NETWORK COPYLEFT LICENSE v1.0 در `0963918` | مسیر وب برند و کاتالوگ را پس از تعیین tenant ترکیب می‌کند. نمونهٔ YASB با دو مجموعهٔ مستقل، محل کنترل دقیق store و نسخه‌ها را پیش از ترکیب مشخص می‌کند. [مسیر کاتالوگ](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L154-L167) · [مجوز](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE) |
| Mirza Bot، GNU AGPL v3 در `e4b7f8f` | فهرست طرح‌ها با ورودی پنل و نماینده فیلتر می‌شود. نمونهٔ YASB هویت نمونه و مرجع فروشگاه را صریح می‌خواهد و نتیجهٔ نامنطبق را خنثی نگه می‌دارد. [خواندن طرح‌ها](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/api/miniapp.php#L641-L692) · [مجوز](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE) |

مقایسه از سورس و مجوز نسخه‌های بالا انجام شد. تست شبکه‌ای روی سرویس‌های مرجع انجام نشد و هیچ کد یا دارایی از منابع منتقل نشد.

## شواهد آزمون و بازتولید

- آزمون PHP و lint هر چهار فایل روی PHP 8.2.36، 8.3.37 و 8.4.28 در کانتینر بی‌شبکه گذشت. آزمون جدید روی سورس مبنا با نبود کلاس و خروج ۲۵۵ شکست خورد. آزمون‌های PLAT-006، PLAT-016 و ۳۲ مقایسهٔ نمایش برند PLAT-014 روی هر سه نسخه گذشتند.
- Chromium 156.0.8078.79 تحت Playwright 1.62.1 و Node 24.22.3 در ۳۲۰، ۴۲۵ و ۱۰۲۴ پیکسل، دو جهت و دو حالت رنگ، ۱۸ مسیر فهرست تا جزئیات و ۳۶ گذار خنثی را گذراند. انتخاب نسخهٔ تازه، لغو بارگذاری پیشین، پاک‌شدن جزئیات قبلی، focus صفحه‌کلید، صفر درخواست شبکه و نبود خطای صفحه بررسی شدند. کمترین کنتراست متن در نقاط نمونه‌برداری **۷٫۲۴:۱** بود. آزمون نسخهٔ مبنا با ۱۲ مسیر و ۱۸ گذار خنثی نیز موفق بود.
- اجرای معمول و `--render-only` یک HTML مستقل یکسان به اندازهٔ ۲۲٬۹۶۳ بایت ساختند. روی نسخهٔ جدید ۵۱ PNG و روی مبنا ۳۶ PNG ثبت شدند. تصاویر بازبینی‌شده شامل `amber-dark-details-320.png` از مبنا و `amber-updated-dark-details-320.png`، `jade-light-1024.png` و `stale-1024.png` از نسخهٔ جدید بودند.
- کل آزمون `miniapp-subscriptions.cjs`، هر ۶۵ آزمون API، هر ۱۱ آزمون verifier و `node --check` موفق بودند. آزمون PHP جدید در حلقهٔ موجود PHP قرار می‌گیرد و شواهد مرورگر fixture از اجرای محلی به دست آمدند.
- `php scripts/tests/plat-017-store-directory.php --benchmark` در PHP 8.4.28 پس از ۴٬۰۰۰ انتخاب گرم‌سازی، هفت دستهٔ ۴۰٬۰۰۰ انتخاب را اندازه گرفت. ترکیب شامل نام‌های چرخشی، انتخاب فعال، draft و نام ناشناخته بود. میانهٔ زمان جست‌وجو در دایرکتوری چهار ورودی ۰٫۳۸۸ میکروثانیه (۰٫۳۵۸ تا ۰٫۴۱۲) و در ۱٬۰۲۴ ورودی ۰٫۴۰۷ میکروثانیه (۰٫۳۶۸ تا ۰٫۴۱۷) بود. ساخت دایرکتوری، JSON، دیسک و شبکه در این عدد وارد نشدند.

از ریشهٔ checkout و با PHP، Node و Playwright نصب‌شده اجرا کنید. در صورت نیاز `PHP_BIN` و `CHROMIUM_BIN` را به ابزار محیط تنظیم کنید.

```sh
review_dir=$(mktemp -d)
PLAT017_HTML="$review_dir/storefront.html" PLAT013_SCREENSHOTS="$review_dir/after" \
  node scripts/tests/plat-013-storefront-preview.cjs
mkdir -p "$review_dir/base" "$review_dir/before"
git archive 391dde77335c546a73078e83ccb72cd227e87bbb src \
  scripts/tests/plat-016-storefront-snapshot.php scripts/tests/plat-013-storefront-preview.cjs \
  scripts/tests/fixtures/plat-013-storefront-preview.html | tar -xf - -C "$review_dir/base"
PLAT013_SCREENSHOTS="$review_dir/before" NODE_PATH="$PWD/node_modules${NODE_PATH:+:$NODE_PATH}" \
  node "$review_dir/base/scripts/tests/plat-013-storefront-preview.cjs"
```

برای تولید HTML به‌تنهایی، `PLAT017_HTML` را تعیین کنید و آرگومان `--render-only` بدهید. این حالت فقط به PHP و Node نیاز دارد.

## تصمیم‌های پیش از استفادهٔ عملیاتی

مالک باید شکل و صدور مرجع عمومی opaque، یکتایی و عدم استفادهٔ دوباره، نحوهٔ اثبات binding، اختیار و گذار lifecycle و سیاست صریح پیش‌فرض را تصویب کند. روش انتشار اتمی و ابطال، وضعیت بیرونی برای خطا/ناشناخته و حدود cache نیز بازند. A1 مرجع قیمت و صلاحیت خرید را جدا ارزیابی می‌کند. A2 نشر و ابطال را بررسی می‌کند. A4 به‌روزرسانی نسل نمایش را با مسیر واقعی هم‌راستا می‌کند. این بسته پیشرفت جزئی A05/A06/B01 است. شواهد به مدل مصنوعی و Chromium محدودند و به جداسازی tenant در تولید تعمیم داده نمی‌شوند. بازگردانی این commit به migration یا تغییر داده نیاز ندارد. [مرجع عمومی و چرخه](../decisions/PLAT-011.md) · [معماری پیشنهادی](../decisions/PLAT-001.md)
