# PLAT-007 — فیلدهای امضاشدهٔ Telegram

**مبنا** `63e81f6ef871ff944cfc212b055922569f74eefd` · **نقش** A3 · **شاخه** `agent/a3/PLAT-007` · **Head** در PR. [کارت](../tasks/PLAT-007.md) · [PLAT-005](PLAT-005.md)

هر دو اعتبارسنج در مبنا از `parse_str` پیش از ساخت رشتهٔ امضا استفاده می‌کردند. این تابع روی نام‌ها تبدیل PHP اعمال می‌کند و رخدادهای تکراری را حفظ نمی‌کند. خود رشتهٔ امضا نیز فیلدها را با سطر جدید جدا می‌کند. مسیر جدید query را با جداکنندهٔ `&` و اولین `=` در هر فیلد می‌خواند، نام و مقدار را یک‌بار URL decode می‌کند و فیلد تکراری، نام مبهم، percent نامعتبر و جداکنندهٔ سطر را پیش از HMAC رد می‌کند. جمع‌آوری‌کنندهٔ candidate بایت‌های ورودی غیرخالی را حفظ می‌کند. ترتیب قبلی رشتهٔ امضا، UTF-8 معتبر، مقدار خالی، فیلد جدید با نام معتبر و هر دو کلید مورد پشتیبانی تماس حفظ شده‌اند. [Auth مبنا](https://github.com/alijafari-vb/yet-another-salesbot/blob/63e81f6ef871ff944cfc212b055922569f74eefd/src/Api/Runtime/Auth.php#L16-L110) · [Auth](../../../src/Api/Runtime/Auth.php)

کلاینت رشتهٔ اصلی `event.response` از SDK را ارسال می‌کند. آزمون پذیرفته‌شدهٔ PLAT-005 شکل قدیمی `contact[field]` را هم پوشش می‌دهد. این شکل فقط برای اعضای نام‌دار، یکتا و تک‌سطحی تماس، با ترتیب اصلی اعضا پذیرفته می‌شود. شکل scalar و فرم تماس را نمی‌توان در یک درخواست ترکیب کرد. مسیر array برای initData همچنان نام و مقدار نهایی هر فیلد را بررسی و آرایهٔ تو‌در‌تو را مانند قبل به JSON تبدیل می‌کند. تکراری که پیش‌تر در decode بیرونی PHP یا JSON از دست رفته باشد از روی آرایه قابل تشخیص نیست. [کلاینت تماس](../../../app/assets/v1.3.5/telegram.js#L303-L330) · [آزمون PLAT-005](../../../scripts/tests/plat-005-auth-validation.php#L96-L103)

| وضعیت | مسیر |
| --- | --- |
| M | `src/Api/Runtime/Auth.php` |
| A | `scripts/tests/plat-007-auth-query.php` |
| A | `docs/coordination/handoffs/PLAT-007.md` |

- روی مبنا، ناظر آزمون نخستین فیلد تکراری fixture را هنگام رسیدن به HMAC و پیش از رمزنگاری متوقف کرد. خروجی PHP 8.4.28 برابر ۲۵۵ بود. پس از اصلاح، `php -l` روی دو فایل و `php scripts/tests/plat-007-auth-query.php` و `php scripts/tests/plat-005-auth-validation.php` روی PHP 8.2.36، 8.3.37 و 8.4.28 گذشتند.
- `node --test scripts/tests/exp-002-api-retry.cjs` با ۵۴ آزمون و `node scripts/tests/miniapp-subscriptions.cjs` با Chromium محلی و SDK آزمایشی موفق بودند. کنترل دامنهٔ مبنا و `git diff --check` برای head نهایی در PR ثبت می‌شوند.

تأیید سازگاری از سورس SDK و دادهٔ مصنوعی به دست آمده است. آزمون با دستگاه یا Telegram زنده و بررسی تکرار فیلد داخل JSON امضاشده خارج از این تغییر است. revert نیاز به migration ندارد و کنترل جدید ابهام در فیلدها را برمی‌دارد.
