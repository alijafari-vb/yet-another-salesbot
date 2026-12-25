# V1.11 — بازیابی پرداخت گیرکردهٔ `approving`، محافظت نوشتن‌های وضعیت و اصلاح cache پس از commit

- پایه: `8159a3cd322ef5dd6d03bfdfc7783ef698f93671` و commit اولیهٔ V1.11 (`b2ec42c4211c8d252e7a89fcd7684e3ecde2a46b`) روی شاخهٔ `openbot/309`؛ این نسخه شامل commit جداگانهٔ رفع شکاف بازبینی مالی (افزودن مرحلهٔ `crediting`) روی همان `b2ec42c` است. فقط همین محدوده، بدون staging/Production/اسرار. Production همچنان HOLD است.
- فایل‌های تغییرکرده: `src/Payments/Receipts/CardPaymentRecovery.php` (جدید)، `vpnbot/Default/func.php`، `src/Admin/Telegram/Handlers/AdminOrderDirectory.php`، `src/Admin/Telegram/Handlers/ReceiptRejectionAndInventory.php`، `src/Admin/Telegram/Handlers/ReceiptMaintenance.php`، `src/Wallet/Balance/AgentBotWallet.php`، `table.php`، `scripts/tests/v1-11.php` (جدید).

## تغییرات انجام‌شده

1. **مرحلهٔ پایدار claim/recovery (`CardPaymentRecovery`)**: جدول idempotent کوچک `payment_receipt_claim` با کلید `id_order`، ستون `stage` با مقادیر `claimed`/`crediting`/`credited`، `previous_status` و زمان‌ها در مسیر استفاده به‌صورت خودکار با `CREATE TABLE IF NOT EXISTS` ساخته می‌شود و در `table.php` هم برای نصب/ارتقا اضافه شد. `claim()` در یک تراکنش ردیف `Payment_report` را با `SELECT ... FOR UPDATE` می‌گیرد، وضعیت را با شرط اتمیک `payment_Status NOT IN ('paid','reject','approving')` به `approving` تغییر می‌دهد و هم‌زمان مرحلهٔ `claimed` و وضعیت قبلی را ثبت می‌کند. `markCrediting()` فقط وقتی وضعیت هنوز `approving` و stage دقیقاً `claimed` است، آن را اتمیک به `crediting` می‌برد (قبل از شروع نوشتن کیف پول). `markCredited()` فقط `crediting` را وقتی وضعیت هنوز `approving` است به `credited` می‌برد؛ `markPaid()` فقط `approving` را به `paid` تغییر می‌دهد. `restoreClaim()` پس از شکست واقعی credit هر دو مرحلهٔ `claimed` و `crediting` را می‌پذیرد، وضعیت قبلی را برمی‌گرداند و ردیف stage را پاک می‌کند. یک قفل ترتیبی per-order هم دور کل تأیید و recovery گرفته می‌شود تا تأیید و بازیابی هم‌زمان روی یک سفارش سریال شوند؛ تمام تغییرهای DB همچنان اتمیک/شرطی هستند.
2. **`DirectPaymentbot`**: بلافاصله پس از claim و پیش از هر نوشتن کیف پول، `claimed -> crediting` را شرطی ثبت می‌کند؛ اگر این ثبت شکست بخورد، بدون هیچ واریزی claim را restore می‌کند (و در صورت شکست restore، `CRITICAL`). سپس `creditUserFile` را اجرا می‌کند، بلافاصله پس از موفقیت credit آن را `credited` و سپس `paid` می‌کند؛ مسیرهای خطا/restore قبلی حفظ شدند. اگر پس از credit، ثبت `credited` یا `paid` شکست بخورد، خطای `CRITICAL` لاگ می‌شود و ردیف برای بازیابی امن/بررسی دستی باقی می‌ماند.
3. **نمای ادمین (`AdminOrderDirectory`)**: فهرست رسیدها و «سفارش‌های باز» حالا ردیف‌های `approving` را هم نشان می‌دهند؛ برچسب وضعیت آن‌ها «⚠️ نیازمند بررسی/بازیابی» است (هم در فهرست و هم در جزئیات). جزئیات رسید مرحلهٔ `claimed`/`crediting`/`credited`/نامشخص را نمایش می‌دهد. برای `crediting` هشدار «وضعیت نامشخص/نیازمند بررسی دستی» نمایش داده می‌شود و دکمهٔ بازیابی خودکار عمداً نمایش داده نمی‌شود؛ با این حال اگر callback بازیابی مستقیم هم اجرا شود، پاسخ هشدار بدون تغییر است. برای `claimed`/`credited` دکمهٔ «♻️ بازیابی پرداخت» با callback `oadm_r:x:<id>:<selection>` وجود دارد. اجرای بازیابی:
   - `claimed` → بازگشت وضعیت به `previous_status` و حذف stage برای تأیید مجدد؛
   - `crediting` → هیچ تغییر خودکاری (نه restore نه paid)؛ فقط هشدار «نیازمند بررسی دستی/وضعیت نامشخص» و دست‌نخورده ماندن ردیف؛
   - `credited` → تغییر به `paid` بدون هیچ واریز دوباره؛
   - `approving` بدون stage یا با stage ناشناس → هیچ تغییر خودکار، فقط هشدار انتخاب/بررسی دستی.
   - دکمه‌های تأیید/رد/حذف قبلی همچنان فقط روی `waiting` کار می‌کنند و روی `approving` اثری ندارند.
4. **`AgentBotWallet`**: پاک‌کردن `SelectCache` در `charge()` و `credit()` از داخل `try` به بعد از commit موفق منتقل شد و خطای احتمالی cache فقط با `error_log` ثبت می‌شود؛ دیگر commit موفق به `db_error`/refund اشتباه تبدیل نمی‌شود.
5. **محافظت نوشتن‌های مستقیم وضعیت**: `ReceiptRejectionAndInventory::rejectManualCrypto()` جایگزین `Db::update` بی‌شرط شد و با `UPDATE ... WHERE id_order=? AND payment_Status NOT IN ('paid','approving','reject')` فقط ردیف‌های مجاز را رد می‌کند؛ بررسی‌های تأیید کریپتو هم `approving` را مانند `paid` مسدود می‌کنند. `ReceiptMaintenance::softDeletePending()` مسیر fallback را با شرط `payment_Status = 'waiting'` نگه می‌دارد (و `ManualReview::receiptSoftDeleteAll` هم فقط `waiting` را تغییر می‌دهد)؛ `paid`/`approving` دست‌نخورده می‌مانند.

## اثرانگشت فایل‌های تغییریافته (SHA-256)

```
3b3aa556e4330b87a54e5fbed37bdaa04737f21ef8c57e72681aef2d589415dd *vpnbot/Default/func.php
2a3648fe378bd48494eee092fccae12e795a6313133a8c8e84f84499526a911d *table.php
2e76437a172e5d68f67507426e65f9bd1ca02bb4d7e4c1f44c62ff31375c8c18 *src/Payments/Receipts/CardPaymentRecovery.php
f547ac164ea18a5f6fd0c1c7dec734e82a024d588748bddf7b798179710e229c *src/Wallet/Balance/AgentBotWallet.php
2121d9a130e9ad452bb6630778c4c531895f5afe9cdbca0d0d5f48fe822ca77f *src/Admin/Telegram/Handlers/AdminOrderDirectory.php
da7149923f8d299f3474e82083924c774d382b9d90a66c8ad947e5029d1ee103 *src/Admin/Telegram/Handlers/ReceiptRejectionAndInventory.php
270f677a71d571cebd8ca7246023676a649d9158076832eb34dfcb18ecb8706e *src/Admin/Telegram/Handlers/ReceiptMaintenance.php
```

## تست‌ها و خروجی واقعی

روی MariaDB 10.4 محلی (پورت 3307) و PHP 8.2.12 با دیتابیس موقت تازه و حذف متغیرهای پروکسی localhost:

```
env -u http_proxy -u https_proxy -u HTTP_PROXY -u HTTPS_PROXY -u all_proxy -u ALL_PROXY \
  NO_PROXY=127.0.0.1,localhost \
  FAOXIMA_TEST_DSN="mysql:host=127.0.0.1;port=3307;dbname=faoxima_v111_unicode;charset=utf8mb4" \
  FAOXIMA_TEST_DB_USER=root FAOXIMA_TEST_DB_PASSWORD="" \
  php scripts/tests/v1-11.php
agent_bot_wallet_cache_clear_failed: cache_down
V1.11 card-payment claim recovery, admin recovery action, status write guards and post-commit cache handling passed.
EXIT=0
```

همین تست با `utf8mb4_general_ci` هم اجرا شد (`EXIT=0`). خط `agent_bot_wallet_cache_clear_failed: cache_down` عمداً از worker تست cache تولید می‌شود که `SelectCache::clearSelectCacheRow` را در یک پروسهٔ جداگانه به خطا می‌اندازد؛ خروجی موفق charge/credit و حفظ موجودی‌های commit‌شده تأیید شد.

پوشش `v1-11.php`: ساخت خودکار جدول claim؛ ثبت `claimed` قبل از credit و رد کردن `markCredited` روی `claimed`؛ موفقیت `claimed → crediting → credited → paid` با یک واریز؛ کرش بین claim و credit و بازیابی `claimed → waiting` و سپس retry موفق؛ کرش بعد از شروع واریز و قبل از `markCredited` (`stage=crediting`) و اطمینان از اینکه recovery نه restore می‌کند و نه paid و نه واریز دوباره (تکرار هم بی‌اثر است)؛ شکست واقعی `creditUserFile` در مرحلهٔ `crediting` و restore به `waiting` با حذف stage؛ کرش بین credit و paid و بازیابی `credited → paid` بدون واریز دوباره؛ دو recovery هم‌زمان روی `claimed` (فقط یکی restore) و روی `credited` (فقط یکی paid)؛ ردیف `approving` بدون stage و stage ناشناس بدون تغییر خودکار؛ هم‌زمانی DirectPaymentbot و recovery روی ردیف claimed؛ فهرست/جزئیات/اکشن واقعی `AdminOrderDirectory` با برچسب «نیازمند بررسی/بازیابی»، هشدار `crediting` و پنهان بودن اکشن خودکار آن و `oadm_r:x:...` برای claimed/credited؛ محافظت status در `ReceiptRejectionAndInventory` و `ReceiptMaintenance`؛ و تست خطای cache پس از commit در `AgentBotWallet::charge/credit`.

تست‌های رگرسیون مرتبط (هر یک روی دیتابیس موقت تازه، `EXIT=0`):

```
php scripts/tests/v1-10.php
php scripts/tests/operation-recovery.php
php scripts/tests/payment-delivery-recovery.php
php scripts/tests/card-reservation.php
php scripts/tests/release-hardening.php
php -d extension=gd scripts/tests/manual-sales.php
```

- `v1-10`: `V1.10 legacy wallet atomicity, funds ledger rollback, exact allocation, reservation safety, Rebecca TLS and installer repository guards passed.`
- `operation-recovery`: `Invoice protection, atomic wallet, login, webhook receipt, relocation policy and usage forecast passed.`
- `payment-delivery-recovery`: `Mixed checkout: one 400-toman wallet reversal and one 600-toman external-share credit, atomic rollback, lease fencing, and one discount release. Free gift: no cash credit.`
- `card-reservation`: `Card identification amount: one active hold, failed-order rollback, expiry cooldown, safe reuse, and no release after stale or matched replay.`
- `release-hardening`: `Release checks passed for Mini App sessions, legacy admin migration, panel event identity and card payment ambiguity.`
- `manual-sales`: `M01.2 manual dossier: legacy panel reconciliation, rollback, debt attribution and audited receipts passed.` و `Order, dossier, report and Telegram partial receipt projections agree.`

Lint و بررسی‌ها:

```
php -l src/Payments/Receipts/CardPaymentRecovery.php
php -l vpnbot/Default/func.php
php -l src/Wallet/Balance/AgentBotWallet.php
php -l src/Admin/Telegram/Handlers/AdminOrderDirectory.php
php -l src/Admin/Telegram/Handlers/ReceiptRejectionAndInventory.php
php -l src/Admin/Telegram/Handlers/ReceiptMaintenance.php
php -l table.php
php -l scripts/tests/v1-11.php
bash -n install.sh
git diff --check
```

همگی بدون خطای syntax و `git diff --check` تمیز است.

## محدودیت‌ها

- Production/staging/VPS، تلگرام واقعی و مهاجرت روی نصب واقعی اجرا نشد؛ Production همچنان HOLD است.
- با افزودن مرحلهٔ `crediting` قبل از نوشتن کیف پول، کرش بین شروع واریز و ثبت `credited` دیگر هرگز به restore خودکار/واریز دوگانه منجر نمی‌شود؛ در عوض ردیف در `crediting` و وضعیت `approving` می‌ماند و طبق طراحی نیازمند بررسی دستی گردش کیف پول است (fail-closed). پیش از `markCrediting` هیچ نوشتنی در کیف پول آغاز نشده و `claimed` همچنان restore امن دارد؛ پس از `credited` نیز بازیابی خودکار `paid` بدون واریز دوباره امن است. کرش دقیقاً بین نوشتن فایل JSON و بازگشت موفق `creditUserFile` (پیش از `markCredited`) نیز در همین حالت `crediting` محافظت می‌شود و واریز دوگانه خودکار ندارد.
- قفل ترتیبی per-order با فایل موقت سیستم (`sys_get_temp_dir`) پیاده شده و برای استقرار تک‌هاست/دیسک موقت مشترک است؛ شرط‌های اتمیک DB در هر حال از واریز دوگانه/تغییر هم‌زمان وضعیت جلوگیری می‌کنند. در استقرار چندهاستی باید دیسک موقت مشترک یا قفل DB جایگزین شود.
- `vpnbot/update/` همان کد قدیمی orphan است و در محدودهٔ این بسته تغییر نکرد. تغییر نام اشتراک و Worker طبق محدودهٔ اعلام‌شده در بسته‌های بعدی است.
