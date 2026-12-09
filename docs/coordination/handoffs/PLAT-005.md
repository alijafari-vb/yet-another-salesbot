# PLAT-005 — اعتبارسنجی احراز هویت Telegram

**مبنا** `255f2771623054b339376f91e42d0a518a606bf6` · **نقش** A3 · **شاخه** `agent/a3/PLAT-005` · **Head** در PR. [کارت](../tasks/PLAT-005.md) · [PLAT-004](PLAT-004.md)

در مبنا، هر دو اعتبارسنج بدون کنترل شکل توکن ربات به HMAC می‌رسیدند. اعتبارسنج initData فقط وجود `user.id` را می‌سنجید. VerifyHandler و PhoneVerifyHandler شناسهٔ برگشتی را به int تبدیل می‌کنند. PhoneVerifyHandler سپس برابری شناسهٔ تماس با کاربر احرازشده را کنترل می‌کند. نبود کلید همچنان در ورودی هر دو handler به‌عنوان خطای پیکربندی پاسخ داده می‌شود. [Auth مبنا](https://github.com/alijafari-vb/yet-another-salesbot/blob/255f2771623054b339376f91e42d0a518a606bf6/src/Api/Runtime/Auth.php#L16-L135) · [VerifyHandler](../../../src/Api/Handlers/VerifyHandler.php#L24-L63) · [PhoneVerifyHandler](../../../src/Api/Handlers/PhoneVerifyHandler.php#L12-L79)

اعتبارسنج‌ها شکل توکن نصب‌کننده را پیش از HMAC بررسی می‌کنند. ورودی معتبر شامل شناسهٔ ربات ۶ تا ۱۲ رقمی و بخش محرمانهٔ ۳۵ کاراکتری است و کل مقدار کنترل می‌شود. hash باید ۶۴ کاراکتر هگز کوچک باشد. شناسهٔ کاربر و شناسهٔ تماس در صورت حضور باید int مثبت یا رشتهٔ ده‌دهی استاندارد در محدودهٔ PHP باشند. زمان امضاشده نیز قبل از تبدیل کنترل می‌شود و مرزهای قبلی حفظ شده‌اند. حداکثر سن initData یک ساعت و پاسخ تماس ۲۴ ساعت است. هر دو ۳۰ ثانیه ارفاق ساعت دارند. دو شکل HMAC تماس، فیلدهای امضاشده، نوع شناسهٔ برگشتی، پذیرش تماس فقط با شماره در اعتبارسنج و قرارداد کلی استثناها حفظ شده‌اند. اعتبارسنج تماس و کنترل مالکیت در endpoint همچنان دو گام جدا هستند. [قرارداد نصب‌کننده](../../../installer/includes/helpers.php#L369-L372) · [Auth](../../../src/Api/Runtime/Auth.php)

| وضعیت | مسیر |
| --- | --- |
| M | `src/Api/Runtime/Auth.php` |
| A | `scripts/tests/plat-005-auth-validation.php` |
| A | `docs/coordination/handoffs/PLAT-005.md` |

- با PHP 8.4.28، آزمون روی مبنا با خروجی ۲۵۵ شکست خورد. ناظر آزمون فراخوان HMAC را در حضور کلید خالی پیش از اجرای رمزنگاری متوقف کرد. پس از اصلاح، `php -l` برای هر دو فایل و `php scripts/tests/plat-005-auth-validation.php` و `php scripts/tests/plat-004-download-signing.php` روی PHP 8.2.36، 8.3.37 و 8.4.28 گذشتند. fixture شامل دادهٔ امضاشدهٔ مصنوعی، Unicode و encoding، دو شکل امضای تماس، کلید اشتباه، hash بدشکل و مرزهای شناسه و زمان است.
- `php scripts/tests/release-hardening.php` با PHP 8.4.28 در MariaDB 11.4.14 و MySQL 8.0.46 گذشت. `node scripts/tests/exp-002-api-retry.cjs` با ۴۳ آزمون و `node scripts/tests/miniapp-subscriptions.cjs` با Chromium محلی و SDK آزمایشی موفق بودند. کنترل دامنهٔ مبنا و `git diff --check` برای head نهایی در PR ثبت می‌شوند.

تطابق توکن با قرارداد نصب‌کننده محلی است. برای نصب دستی با توکن خارج از این قالب، احراز با خطای اعتبارسنجی متوقف می‌شود. تابع دانلود PLAT-004 دامنهٔ طول شناسهٔ ربات خودش را دارد. بررسی زندهٔ اعتبار توکن با Telegram و بازطراحی parser، نشست یا linking برای محدودهٔ جدا باقی می‌ماند. revert به migration نیاز ندارد و کنترل‌های جدید احراز را برمی‌دارد.
