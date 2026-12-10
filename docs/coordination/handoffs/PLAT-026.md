# PLAT-026 — آداپتور خواندنی انتشار برند قدیمی

**نقش** A3 · **مبنا** `69fa10670feec0491ee6edd937116d0b7837d263` (SETUP-022) · **شاخه** `agent/a3/PLAT-026`. [کارت](../tasks/PLAT-026.md) · [قرارداد نسخهٔ ۱](../decisions/accepted/ARCHITECTURE-001.md) · [تصمیم یکپارچه‌سازی](../decisions/accepted/ARCHITECTURE-002.md) · [دستور A5](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7601544232)

## قرارداد خواندن و منشأ داده

- `StorePublicationBinding::fromTrustedPublication` دامنهٔ داخلی فروشگاه، مرجع عمومی، دو revision و وضعیت انتشار را از فراخوانندهٔ قابل اعتماد می‌گیرد. مرجع و دامنه و revision برند باید با `PublicStoreMetadata` تأییدشده برای انتشار یکسان باشند. نسخهٔ برند و نسخهٔ نگاشت دو مقدار مستقل‌اند. ورودی نامعتبر یا ناسازگار، binding قابل استفاده تولید نمی‌کند. وضعیت‌های پیش‌نویس، غیرفعال، بازنشسته و ناموجود فرادادهٔ قابل انتشار نگه نمی‌دارند. [binding](../../../src/Core/Storefront/StorePublicationBinding.php) · [مدل فراداده](../../../src/Core/Storefront/PublicStoreMetadata.php)
- `LegacyPublicBrandAdapter::project`، آرایهٔ API آماده، binding و شاهد همان خواندن شامل scope، مرجع مورد انتظار و دو revision را دریافت می‌کند. نام، عنوان کوتاه، نشان حروفی، حالت و رنگ تم باید دقیقاً با انتشار تأییدشده برابر باشند. عنوان خالی legacy با `short_label: null` متناظر است. locale و جهت از انتشار تأییدشده می‌آیند. آرایهٔ legacy تنها در وضعیت صریح `initials` با پرچم‌های تصویر خاموش و نشانی خالی پذیرفته می‌شود. در صورت تطابق، همان envelope نسخهٔ ۱ صادر می‌شود. نبود شاهد، اختلاف، تصویر موجود یا انتشار غیرفعال همگی `{"schema_version":1,"state":"unavailable","store":null}` می‌دهند. [آداپتور](../../../src/Core/Storefront/LegacyPublicBrandAdapter.php)
- `LegacyBrandPresentation::forApi` می‌تواند نام، نشان و رنگ پیش‌فرض ارائه کند و پس از نیافتن تصویر به نشان حروفی برسد. آرایهٔ نهایی، منشأ هر مقدار را ثبت نمی‌کند. به همین دلیل، فرادادهٔ تأییدشده باید مستقل از همان آرایهٔ خوانده‌شده تهیه شود و فراخوانندهٔ قابل اعتماد باید شاهد scope و نسخهٔ واقعی همان خواندن را همراه داده بفرستد. نام نصب، دادهٔ نشست و فیلدهای اضافی آرایه در نگاشت دخالت ندارند. [normalizer موجود](../../../src/Core/Storefront/LegacyBrandPresentation.php#L22-L94) · [مسیر فعلی API](../../../src/Api/Handlers/BrandHandler.php#L40-L55)

## شواهد آزمون

- آزمون PLAT-026 و رگرسیون‌های PLAT-025، PLAT-017 و PLAT-006 روی PHP 8.2.36، 8.3.37 و 8.4.28 در کانتینر بدون شبکه گذشتند. بررسی syntax سه فایل PHP و ۱۱ آزمون verifier موفق بودند. آزمون تازه روی مبنای دقیق SETUP-022 در نبود کلاس جدید با کد ۲۵۵ پایان یافت. آزمون با DSN مشابه CI اجرا شد و فقط از آرایه‌ها و دادهٔ مصنوعی استفاده کرد. [آزمون](../../../scripts/tests/plat-026-legacy-public-brand.php)
- هر ۳۲ مقایسهٔ رگرسیون قبلی برای `BrandHandler` و shell روی مبنا و نسخهٔ جدید موفق بود. fixture تازه از `LegacyBrandPresentation::forApi` واقعی، دو برند مستقل با شناسهٔ محلی یکسان، فارسی و انگلیسی، نشان حروفی، تصویر سفارشی و پیش‌فرض و رنگ و متن fallback را ساخت. مقایسهٔ نسخهٔ کهنه، جابه‌جایی scope و مرجع، دادهٔ خصوصی اضافه، ورودی ناقص، وضعیت انتشار و مرزهای بایتی نیز گذشت. آداپتور پس از حذف فایل‌های موقت تصویر از آرایهٔ آماده استفاده کرد. [رگرسیون ورودی‌های قدیمی](../../../scripts/tests/plat-014-brand-presentation.php)
- سه envelope صادرشده از آداپتور به ۷۳ نمونهٔ ادغام‌شدهٔ REL-025 اضافه شدند. هر ۷۶ نمونه در OpenAPI روی Ajv 8.18.0 با `x-max-utf8-bytes` و در خوانندهٔ JavaScript هم‌خوان بودند. Chromium تحت Playwright 1.65.2 روی همان مجموعه، ۷۶ نمونهٔ فراداده، ۲۳ نمونهٔ Money و ۱۶ چیدمان آزمون موجود EXP-025 را گذراند. [قرارداد OpenAPI](../../../contracts/v1/openapi.json) · [آزمون مرورگر موجود](../../../scripts/tests/exp-025-storefront.cjs)
- PHP 8.4.28 پس از ۲٬۰۰۰ گرم‌سازی و در هفت دستهٔ ۱۰۰٬۰۰۰تایی، میانهٔ خواندن تطبیق‌یافته را **۰٫۵۷۷ µs**، رد تصویر را **۰٫۲۹۸ µs** و رد revision کهنه را **۰٫۲۸۱ µs** ثبت کرد. این زمان بررسی binding و مقایسهٔ آرایه‌های آماده در حافظه است.

```sh
php scripts/tests/plat-026-legacy-public-brand.php
php scripts/tests/plat-026-legacy-public-brand.php --benchmark
```

برای بازتولید مجموعهٔ مشترک A2 و A4، از checkout همین شاخه با Playwright و Chromium اجرا کنید.

```sh
review_dir=$(mktemp -d)
php scripts/tests/rel-025-event-outbox.php --schema-cases > "$review_dir/contracts.json"
php scripts/tests/plat-026-legacy-public-brand.php --fixture > "$review_dir/brands.json"
jq -s '.[0] + {StorePublicEnvelope: (.[0].StorePublicEnvelope + .[1].StorePublicEnvelope)}' \
  "$review_dir/contracts.json" "$review_dir/brands.json" > "$review_dir/shared.json"
EXP025_SHARED_CASES="$review_dir/shared.json" node scripts/tests/exp-025-storefront.cjs
```

## منابع پین‌شده

| منبع و مجوز بررسی‌شده | نتیجهٔ مقایسه از روی سورس |
| --- | --- |
| AmoBot، MIT در `c24cfe9` | سرویس برند به فروشگاه مشخص حاصل از `Door` متکی است. نشانی لوگوی Mini App با زمان به‌روزرسانی نسخه‌گذاری می‌شود. در YASB بررسی صریح نسخه پیش از انتشار انجام می‌شود و شکل انتشار فعلی فقط نشان حروفی را می‌پذیرد. [scope فروشگاه](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Store/Services/Storefront.php#L73-L87) · [نسخهٔ دارایی](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Store/Services/Storefront.php#L136-L151) · [مجوز](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE) |
| ShopVPN، SHOPVPN SOURCE-AVAILABLE NETWORK COPYLEFT LICENSE v1.0 در `0963918` | نمای وب برند را از تنظیمات همان tenant می‌خواند و خروجی قالب‌دار برای تم، تصویر و پشتیبانی دارد. آداپتور YASB مقادیر آماده را با انتشار تأییدشده مقایسه می‌کند و خواندن تنظیمات یا انتشار دارایی را انجام نمی‌دهد. [نمای برند](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L51-L86) · [مسیر کاتالوگ](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L154-L167) · [مجوز](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE) |
| MirzaBot، AGPL-3.0 در `e4b7f8f` | خواندن اطلاعات کاربر Mini App از توکن و فیلدهای خصوصی و شمارش پرداخت و سفارش استفاده می‌کند. مرز v1 در YASB دادهٔ حساب و نماهای عمومی را در مسیرهای مستقل نگه می‌دارد. [ورودی کاربر](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/api/miniapp.php#L306-L361) · [مجوز](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE) |

مقایسه از سورس پین‌شده انجام شد. کارایی فقط روی fixture خود YASB اندازه‌گیری شد. کد و دارایی‌های منابع در تغییر وارد نشده‌اند.

## مرز پذیرش و بازگردانی

این آداپتور پیش‌نیاز خواندنی PLAT-010 است. منشأ binding در registry، تأیید انتشار، گردش نسخه، اعتبارسنجی میزبان، دارایی، نشست و مجوز هنگام اتصال بعدی به تصمیم و آزمون‌های جداگانه نیاز دارند. نتیجهٔ این بسته اثبات می‌کند که از دو دادهٔ مستقل و منطبق می‌توان envelope استاندارد ساخت. مسیر عملیاتی یا migration در این تغییر ثبت نشده و بازگردانی commit به تغییر داده نیاز ندارد.
