# PLAT-025 — هویت فروشگاه و فرادادهٔ عمومی نسخهٔ ۱

**نقش** A3 · **مبنا** `9dd87b06807476f9d6ddad1bc73b9fe7eb7f3c76` (SETUP-021) · **شاخه** `agent/a3/PLAT-025`. [کارت](../tasks/PLAT-025.md) · [تصمیم مصوب](../decisions/accepted/ARCHITECTURE-001.md) · [دستور A5](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7600043443)

## قرارداد و مرز اعتماد

- `StoreContext` یک `ScopeRef` از نوع فروشگاه می‌پذیرد. برابری به هر دو شناسهٔ tenant و فروشگاه وابسته است. فراخوانندهٔ مورد اعتماد سرور باید scope را از binding معتبر به دست آورد. اختیار دسترسی از قرارداد مستقلی می‌آید. `PublicStoreRef` جداگانه و به‌صورت رشتهٔ opaque و حساس به حروف مقایسه می‌شود. در v1، مرجع و revision از نحو منطقی `[A-Za-z0-9_-]{1,128}` استفاده می‌کنند و به عدد تبدیل نمی‌شوند. این نحو از قرارداد fixture قبلی پیروی می‌کند. نشانی دامنه، نام قدیمی و شناسهٔ داخلی به مرجع عمومی تبدیل نمی‌شوند. [ScopeRef پایه](../../../src/Core/Scope/ScopeRef.php) · [زمینهٔ فروشگاه](../../../src/Core/Scope/StoreContext.php) · [مرجع عمومی](../../../src/Core/Storefront/PublicStoreRef.php)
- `PublicStoreMetadata::fromPublication` مرجع و scope را صریح می‌گیرد و شکل دقیق `store` و زیرمجموعه‌های `theme` و `logo` را می‌سنجد. `fa/rtl` و `en/ltr`، تم روشن یا تاریک، رنگ شش‌رقمی، نشان حروفی و `support: null` از تصمیم مصوب پیروی می‌کنند. حد نام، برچسب کوتاه و نشان به‌ترتیب ۲۵۶، ۱۲۸ و ۳۲ بایت UTF-8 است. مقدارهای متنی از منشأ برند عمومی می‌آیند و اعتبارسنجی، نشانه‌گذاری HTML، نویسه‌های کنترلی و نشانی‌های URL را در این فیلدها رد می‌کند. کلیدهای افزودهٔ داخلی، نشست، مشتری و مجوز پذیرفته نمی‌شوند. `project` فقط برای رشتهٔ مرجع مورد انتظار همان برند، envelope موفق را برمی‌گرداند. [مدل فراداده](../../../src/Core/Storefront/PublicStoreMetadata.php) · [نمای تاریخی](../../../src/Core/Storefront/StorePublicSnapshot.php)
- `PublicStoreDirectory` از فهرست صریح انتشارهای قابل اعتماد یک نمای ثابت در حافظه می‌سازد. ورودی تکراری، حتی در وضعیت بازنشسته یا در دو revision مختلف، و تناقض مرجع یا scope هنگام ساخت رد می‌شوند. رکورد فعال به فرادادهٔ منطبق نیاز دارد. رکوردهای غیرفعال فقط جای مرجع را در همان نما رزرو می‌کنند. lookup نامعتبر، ناشناخته، پیش‌نویس، غیرفعال، بازنشسته و موقتاً ناموجود همگی دقیقاً `{"schema_version":1,"state":"unavailable","store":null}` می‌دهند. نسخهٔ جدید برند با نمای جدید منتشر می‌شود و نمای قبلی در حافظه ثابت می‌ماند. [دایرکتوری](../../../src/Core/Storefront/PublicStoreDirectory.php)
- A2 می‌تواند نمونهٔ مثبت `opaque-demo` در آزمون و envelope خنثی را با OpenAPI مقایسه کند. مصرف‌کنندهٔ A4 همان مرجع مورد انتظار را جدا از payload نگه می‌دارد. نام و revision صرفاً دادهٔ عمومی برای نمایش‌اند. ساخت یا تغییر مجوز، خرید، مسیر عمومی، پایگاه داده و UI در این بسته دخیل نیستند. [نمونه‌های مشترک در آزمون](../../../scripts/tests/plat-025-public-store-contract.php) · [کارت A2](../tasks/REL-025.md) · [کارت A4](../tasks/EXP-025.md)

## شواهد آزمون و هزینه

- آزمون جدید و رگرسیون‌های تاریخی `plat-006`، `plat-016` و `plat-017` روی PHP 8.2.36، 8.3.37 و 8.4.28 در کانتینر بدون شبکه موفق شدند. اجرای آزمون جدید روی سورس دقیق مبنا با نبود کلاس و کد خروج ۲۵۵ پایان یافت. lint روی ۱٬۱۹۸ فایل PHP و ۱۱ آزمون verifier موفق بودند. آزمون جدید با متغیر DSN مشابه CI اجرا شد و مسیری برای اتصال به پایگاه داده ندارد. حلقهٔ موجود CI فایل را در هر دو job خانوادهٔ پایگاه اجرا می‌کند. [آزمون قرارداد](../../../scripts/tests/plat-025-public-store-contract.php) · [گردش‌کار موجود](../../../.github/workflows/regression.yml)
- آزمون رشتهٔ JSON طرح موفق مصوب و برابری بایتی طرح خنثی را کنترل کرد. دو tenant با شناسهٔ فروشگاه محلی یکسان، دو فروشگاه در یک tenant، مرجع‌های رشته‌ای `007` و `7`، حساسیت حروف، مرز طول، ورودی ناقص یا اضافی، تطابق مرجع و scope، رکورد تکراری، گذار انتشار و جدایی revisionها، و ثابت‌ماندن خروجی پس از دست‌کاری آرایهٔ ورودی و خروجی پوشش داده شدند. تطابق نمای اسمی با fixture تاریخی هم سنجیده شد.
- ریزسنجی PHP 8.4.28 بعد از ۲٬۰۰۰ گرم‌سازی برای هر hit و miss، در هفت نوبت با ۱۰۰ ساخت و ۱۰۰٬۰۰۰ جست‌وجو در هر نوبت اجرا شد. زمان ساخت از انتشارهای از پیش اعتبارسنجی‌شده اندازه‌گیری شد. هیچ I/O خارجی در اندازه‌گیری وجود ندارد.

| تعداد انتشار | میانهٔ ساخت | میانهٔ hit | میانهٔ miss |
| --- | ---: | ---: | ---: |
| ۱۶ | ۹٫۲۳۳ µs | ۰٫۱۵۰ µs | ۰٫۱۵۵ µs |
| ۱٬۰۲۴ | ۵۹۹٫۴۱۰ µs | ۰٫۱۵۶ µs | ۰٫۱۶۰ µs |

```sh
php scripts/tests/plat-025-public-store-contract.php
php scripts/tests/plat-025-public-store-contract.php --benchmark
```

## بازبینی اختلاف PHP، OpenAPI و JavaScript

- رگرسیون جدید روی head اولیهٔ PR با پذیرش نادرست `ناحیهTEL:123` و کد خروج ۲۵۵ شکست خورد. اعتبارسنجی اصلاح‌شده آغاز طرح URL را با مرز و تبدیل حروف ASCII می‌سنجد. قواعد یونیکد متن و حد بایتی UTF-8 به‌صورت جداگانه بررسی می‌شوند. متن دارای `TEL:` پس از حرف فارسی رد می‌شود و متن مجاور حرف، رقم یا زیرخط ASCII و متن دارای `ſ` یونیکد مطابق قواعد قرارداد پذیرفته می‌شود. [درخواست اصلاح A5](https://github.com/alijafari-vb/yet-another-salesbot/pull/132#issuecomment-7600782450) · [شواهد A4](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7600717480)
- ۴۸ نمونهٔ جدید، همین قواعد را در نام، برچسب کوتاه و حروف نشان، همراه با ترکیب حروف بزرگ و کوچک، متن عادی فارسی و انگلیسی، نشانه‌گذاری، نویسهٔ کنترلی و یک بایت کمتر، برابر و بیشتر از هر حد آزمودند. با ۲۵ نمونهٔ REL-025، هر ۷۳ مورد در OpenAPI روی Ajv 8.18.0 با `x-max-utf8-bytes` و در خوانندهٔ EXP-025 روی Chromium گذشتند. تولیدکنندهٔ PHP روی هر سه نسخه، ۶۸ ورودی انتشار نسخهٔ ۱ و خروجی خنثی را با همان داده‌ها بررسی کرد. آزمون مرورگر A4 هر ۲۳ نمونهٔ Money و ۱۶ چیدمان خود را هم گذراند. [OpenAPI A2](https://github.com/alijafari-vb/yet-another-salesbot/blob/975489e4684886fb72e724e7ae4f099dbc9c947d/contracts/v1/openapi.json) · [آزمون مرورگر A4](https://github.com/alijafari-vb/yet-another-salesbot/blob/6d697b449ef5b7e1df0b09eeb7dbbf59921592fb/scripts/tests/exp-025-storefront.cjs)
- در اجرای مکمل، helper آزمایشی PHP در REL-025 که الگوی ECMAScript را با PCRE `/u` اجرا می‌کند، مورد مجاورت حرف فارسی را برای هر سه فیلد پذیرفت. برای آزمون یکپارچه، الگوی منتشرشده را در موتور ECMAScript اجرا کنید. در همین اجرا Ajv مطابق خوانندهٔ مرورگر هر سه مورد را رد کرد. [helper آزمون A2](https://github.com/alijafari-vb/yet-another-salesbot/blob/975489e4684886fb72e724e7ae4f099dbc9c947d/scripts/tests/rel-025-event-outbox.php#L73-L82)

برای اجرای مجموعهٔ مشترک، `REL025_ROOT` را به checkout کامیت A2 و `EXP025_ROOT` را به checkout کامیت A4 در پیوندهای بالا تنظیم کنید. Playwright و Chromium باید در دسترس باشند.

```sh
review_dir=$(mktemp -d)
php "$REL025_ROOT/scripts/tests/rel-025-event-outbox.php" --schema-cases > "$review_dir/rel.json"
php scripts/tests/plat-025-public-store-contract.php --text-cases > "$review_dir/plat.json"
jq -s '.[0] + {StorePublicEnvelope: (.[0].StorePublicEnvelope + .[1].StorePublicEnvelope)}' \
  "$review_dir/rel.json" "$review_dir/plat.json" > "$review_dir/shared.json"
EXP025_SHARED_CASES="$review_dir/shared.json" node "$EXP025_ROOT/scripts/tests/exp-025-storefront.cjs"
```

## مقایسهٔ منابع پین‌شده

| منبع و مجوز بررسی‌شده | مقایسهٔ ساختاری |
| --- | --- |
| AmoBot، MIT در `c24cfe9` | کنترلر، کلید ورودی مسیردهی‌شده را به سرویس نمایش فروشگاه می‌دهد. سرویس علاوه بر برند، تنظیمات ورود، پشتیبانی و قابلیت‌ها را آماده می‌کند. نمای v1 این بسته فقط فرادادهٔ برند را از انتشار صریح نگه می‌دارد. [کنترلر](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Store/Api/StoreController.php#L35-L39) · [سرویس](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Store/Services/Storefront.php#L73-L132) · [مجوز](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE) |
| ShopVPN، SHOPVPN SOURCE-AVAILABLE NETWORK COPYLEFT LICENSE v1.0 در `0963918` | middleware، context جاری را بر مبنای پایگاه بات تنظیم و در پایان بازنشانی می‌کند. مسیر نشست در context تهی، مسیر بات اصلی است. این بسته scope صریح را ورودی ساخت می‌گیرد و هر lookup فقط یک ورودی مرجع را می‌خواند. [context](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/tenant_ctx.py#L13-L43) · [middleware](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/tenant_ctx.py#L78-L86) · [مجوز](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE) |
| MirzaBot، AGPL-3.0 در `e4b7f8f` | فهرست دسته‌های Mini App از کاربرِ وابسته به توکن و پنل استفاده می‌کند و برای هر دسته یک بار محصولات را بر اساس گروه کاربر می‌خواند. envelope این بسته تنها نمایش عمومی برند را از یک نمای حافظه عرضه می‌کند. [خواندن دسته‌ها](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/api/miniapp.php#L433-L481) · [مجوز](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE) |

مقایسه از سورس پین‌شده است. اعداد کارایی فقط از اجرای YASB به دست آمده‌اند. کد و دارایی‌های این سه مرجع وارد پروژه نشده‌اند.

## پذیرش بعدی و بازگردانی

این بسته پیش‌نیاز PLAT-010 است. registry پایدار آینده باید صدور و رزرو یکتای مرجع، پیوند آن با شناسهٔ داخلی دقیق، و نگه‌داری tombstone پس از بازنشستگی، بازگردانی پشتیبان و ساخت نماهای تازه را تضمین کند. اعتبارسنجی بعدی باید تلاش برای تخصیص دوباره در دو نسل مستقل و رقابت دو ثبت را رد کند. انتخاب نوع فیزیکی شناسه، روش صدور و سیاست alias همچنان باز است. نمای حافظه فقط تکرار را در دادهٔ یک نسل حاضر تشخیص می‌دهد. اتصال خواندنی به adapter و آزمون عملی مشترک schema و renderer مرحلهٔ بعدی و نیازمند محدودهٔ مصوب جداست. بازگردانی commit به migration یا تغییر داده نیاز ندارد. [پیشنهاد چرخهٔ هویت](../decisions/PLAT-011.md)
