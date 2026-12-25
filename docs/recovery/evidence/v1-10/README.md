# V1.10 — بستهٔ ایمنی حیاتی (کیف پول ربات نماینده، دفتر API، تخصیص گزارش، رزرو، TLS و نصاب)

- پایه: `56f02fb` روی شاخهٔ `openbot/309`؛ تغییرات فقط در فایل‌های مرتبط همین بسته و بدون دست‌زدن به staging، Production، اسرار یا فایل‌های V1.07/V1.08/V1.09.
- فایل‌های تغییرکرده: `src/Wallet/Balance/AgentBotWallet.php` (جدید)، `vpnbot/Default/index.php`، `vpnbot/Default/admin.php`، `vpnbot/Default/func.php`، `src/Api/Management/AgentBotManagement.php`، `src/Api/Management/UserFunds.php`، `src/Api/Management/UserManagement.php`، `src/Wallet/Ledger/Ledger.php`، `src/Orders/Checkout/OwnerReport.php`، `src/Orders/Checkout/Schema.php`، `table.php`، `src/Core/Http/CurlRequest.php`، `src/Services/Panels/Drivers/Rebecca.php`، `install.sh`، `scripts/tests/v1-10.php` (جدید).

## تغییرات انجام‌شده

1. **ربات نمایندهٔ قدیمی (`vpnbot/Default`)**: `AgentBotWallet` کسر/اعتبار مشترک را با قفل فایل اختصاصی هر مشتری (`flock` روی فایل `.lock` و نوشتن اتمیک JSON) و قفل ردیف نماینده (`SELECT ... FOR UPDATE` در DB) انجام می‌دهد؛ اگر یکی از دو طرف کم باشد هیچ‌کدام تغییر نمی‌کند. خرید و تمدید قبل از ساخت/تمدید سرویس در پنل کسر می‌شوند و در صورت خطای ساخت/تمدید، اعتبار جبرانی هر دو طرف را برمی‌گرداند. نوشتن‌های JSON در `admin.php` و `func.php` هم از همان قفل/helper استفاده می‌کنند. موجودی قبلی/بعدی در گزارش‌ها حفظ شد.
   - ساخت ربات قدیمی از API مدیریت (`active_bot_agent`) به‌صورت پیش‌فرض بسته است و فقط با `FAOXIMA_LEGACY_AGENT_BOTS_ENABLED=1` (یا ثابت هم‌نام) باز می‌شود؛ خطای 403 قبل از تماس با تلگرام/دیتابیس برگردانده می‌شود. حذف/تنظیمات ربات‌های موجود دست‌نخورده ماند.
2. **API موجودی (`UserFunds`) و دفتر (`Ledger`)**: `addBalance` و `withdrawal` با تراکنش و `SELECT ... FOR UPDATE` انجام می‌شوند و نتیجهٔ `Ledger::record` بررسی می‌شود؛ در صورت شکست دفتر یا به‌روزرسانی، کل تراکنش برمی‌گردد. `zeroBalance` هم در همان تراکنش عمل می‌کند و برداشت/افزایش اختلاف تا صفر را با دستهٔ `admin_debit`/`admin_credit` در دفتر ثبت می‌کند. `Ledger::record` تبدیل `(int) round((float)$amount)` را کنار گذاشت: عدد صحیح/رشتهٔ صحیح اعتبارسنجی می‌شود، `PHP_INT_MAX` و `9007199254740993` دقیق می‌مانند، رشتهٔ اعشاری یا خارج از بازه رد می‌شود و float فقط برای مقادیر صحیح و امن (`<= 9007199254740991`) پذیرفته می‌شود.
3. **تخصیص گزارش (`OwnerReport::allocate`)**: مسیر عادی وقتی حاصل‌ضرب در بازهٔ int جا شود همان ریاضی صحیح است؛ برای مقادیر بزرگ از `bcmul/bcdiv/bcmod` در صورت وجود و در غیر این صورت از تجزیهٔ دهدهی دقیق (جمع/ضرب/تقسیم/مقایسهٔ رشته‌ای) استفاده می‌شود. توزیع بزرگ‌ترین باقیمانده و مجموع سهم‌ها دقیق و سرریزناپذیر است، حتی وقتی مجموع وزن‌ها از `PHP_INT_MAX` بیشتر شود.
4. **رزروهای پرداخت**: عبارت آزادسازی در `Schema.php` و `table.php` فقط رزروهای `reserved` با `reservation_expires_at IS NOT NULL` و کوچک‌تر از `UNIX_TIMESTAMP()` را آزاد می‌کند؛ رزرو معتبر (آینده) و رزرو بدون زمان انقضا دست‌نخورده می‌مانند.
5. **Rebecca TLS**: `rebeccaApiRequest` به‌صورت پیش‌فرض تأیید TLS دارد (`verify_tls = true` و حل‌کنندهٔ `rebeccaVerifyTls`)؛ خاموش‌کردن فقط با `verify_tls=false` در پیکربندی/پنل یا `FAOXIMA_REBECCA_VERIFY_TLS=0` / `BOT_CURL_VERIFY_TLS=0` ممکن است. `CurlRequest` حالا می‌تواند صریح TLS را خاموش/روشن کند و `rebeccaDownloadConfigFile` علاوه بر `CURLOPT_SSL_VERIFYPEER` مقدار `CURLOPT_SSL_VERIFYHOST => 2` را هم دارد.
6. **نصاب**: `FAOXIMA_PROJECT_REPOSITORY` پیش‌فرض `alijafari-vb/yet-another-salesbot` است. اگر `FAOXIMA_REPOSITORY` (بدون حساسیت به بزرگی/کوچکی) به `Mmd-Amir/Faoxima` ست شود، نصاب پیش از هر دانلود/به‌روزرسانی با خطا خارج می‌شود مگر `FAOXIMA_ALLOW_UPSTREAM_REPOSITORY=1` صریحاً ست شود.

## به‌روزرسانی پس از بازبینی مستقل (رفع BLOCKER واریز دوگانه)

- **تأیید کارت‌به‌کارت اتمیک**: `DirectPaymentbot` در `vpnbot/Default/func.php` پیش از هر واریزی با `faoximaDirectPaymentClaim` ردیف `Payment_report` را با `UPDATE ... SET payment_Status='approving' WHERE id_order=? AND payment_Status=? AND payment_Status NOT IN ('paid','reject','approving')` claim می‌کند و فقط با `rowCount() === 1` ادامه می‌دهد. اگر claim نشد (پرداخت هم‌زمان یا تکراری) هیچ واریزی انجام نمی‌شود و نتیجهٔ `already_reviewed`/`in_progress` برمی‌گردد؛ `admin.php` پیام «قبلاً بررسی شده یا در حال بررسی است» را به ادمین نشان می‌دهد.
- **شکست credit و retry**: اگر `creditUserFile` خطا برگرداند یا exception بدهد، `faoximaDirectPaymentRestoreClaim` فقط ردیف `approving` را به وضعیت قبلی برمی‌گرداند، خطا لاگ می‌شود و `admin.php` پیام خطای واقعی (نه «تأیید شد») می‌دهد؛ ردیف برای تلاش مجدد آماده می‌ماند. فقط پس از موفقیت credit، وضعیت با `faoximaDirectPaymentMarkPaid` به `paid` تغییر می‌کند و سپس فیلدهای `Processing_value` پاک می‌شوند.
- **مسیر رد پرداخت**: `faoximaDirectPaymentReject` هم با همان شرط اتمیک و `NOT IN ('paid','reject','approving')` عمل می‌کند؛ ردیف `approving` یا `paid` با reject دست‌نخورده می‌ماند و `admin.php` دیگر وضعیت را با خواندن ساده تغییر نمی‌دهد.
- **خطای پنل در خرید/تمدید**: فراخوانی‌های `createUser` و `extend` در `vpnbot/Default/index.php` داخل `try/catch (\Throwable)` هستند تا exception هم به refund جبرانی برسد. helper جدید `faoximaAgentBotRefundOrReport` نتیجهٔ `AgentBotWallet::credit` را بررسی می‌کند؛ در صورت شکست refund، خطای `CRITICAL` با جزئیات در لاگ ثبت می‌شود و پیام هشدار به ادمین‌ها و کانال گزارش ارسال می‌شود و متن گزارش خطای پنل هم هشدار بحرانی می‌گیرد.
- **`vpnbot/update/`**: کد قدیمی orphan است، هیچ‌جا فراخوانی/اجرا نمی‌شود و در این اصلاح دست نخورد؛ مسیر اجرا فقط `vpnbot/Default/` است.

## تست‌ها و خروجی واقعی

روی MariaDB 10.4 محلی (پورت 3307) و PHP 8.2.12 با دیتابیس موقت تازه:

```
env -u http_proxy -u https_proxy -u HTTP_PROXY -u HTTPS_PROXY -u all_proxy -u ALL_PROXY \
  NO_PROXY=127.0.0.1,localhost \
  FAOXIMA_TEST_DSN="mysql:host=127.0.0.1;port=3307;dbname=faoxima_v110_fix_unicode;charset=utf8mb4" \
  FAOXIMA_TEST_DB_USER=root FAOXIMA_TEST_DB_PASSWORD="" \
  php scripts/tests/v1-10.php
V1.10 legacy wallet atomicity, funds ledger rollback, exact allocation, reservation safety, Rebecca TLS and installer repository guards passed.
EXIT=0
```

همین تست با collation `utf8mb4_general_ci` هم اجرا شد (`EXIT=0`). موارد منفی داخل تست عمداً در stderr لاگ می‌دهند: `wallet_ledger_record failed ... v110_reject` (شکست دفتر برای تست rollback)، `agent_bot_wallet_charge_failed: agent_missing`، `[api/users active_bot_agent] legacy agent bot creation is disabled` و `CurlRequest ... cURL error 60` (رد گواهی self-signed).

پوشش `v1-10.php`: کسر هم‌زمان دو خرید روی یک نماینده/مشتری با دو پروسهٔ واقعی (فقط یکی موفق، موجودی نهایی ۴۰۰ از ۱۰۰۰)، کمبود موجودی مشتری/نماینده بدون تغییر هیچ طرف، اعتبار جبرانی، رفتار منفی `n2`، جلوگیری از گم‌شدن به‌روزرسانی JSON در دو نویسندهٔ هم‌زمان، شکست دفتر در add/withdrawal/zero با rollback کامل، ثبت دفتر zeroBalance، اعداد بزرگ `9007199254740993`/`PHP_INT_MAX`، تخصیص بزرگ‌ترین باقیمانده در چند حالت مرزی با bcmath و بدون bcmath (`disable_functions`)، رزرو معتبر/منقضی/بدون انقضا در `Schema::ensureSchema` و اجرای واقعی `table.php` در ریشهٔ موقت با `src`/`lib` کپی یا symlink، رد و پذیرش TLS با سرور محلی `openssl s_server` و گواهی self-signed، گارد ساخت ربات قدیمی، و رد مخزن upstream در `install.sh`.

افزوده‌های بازبینی در `v1-10.php` (هر دو با collationهای `utf8mb4_unicode_ci` و `utf8mb4_general_ci`، `EXIT=0`): دو تأیید هم‌زمان واقعی `DirectPaymentbot` با دو پروسه روی یک `Payment_report` (فقط یکی `paid` و واریز یک‌بار؛ موجودی `0 → 1000`)، شکست credit با JSON خراب و برگشت claim به `waiting` و سپس retry موفق (`50 → 550`)، reject بدون اثر روی `approving` و `paid`، reject اتمیک `waiting` و نادیده‌گرفتن reject دوم، بررسی static مسیرهای محافظت‌شده، و هشدار ادمین در شکست refund.

تست‌های رگرسیون موجود (روی دیتابیس‌های تازه، `EXIT=0`):

```
php scripts/tests/operation-recovery.php
php scripts/tests/owner-report.php
env -u http_proxy ... php scripts/tests/rebecca-contract.php
php scripts/tests/card-reservation.php
php scripts/tests/release-hardening.php
php scripts/tests/checkout-drafts.php
php scripts/tests/payment-delivery-recovery.php
php scripts/tests/subscription-paid-delivery.php
php scripts/tests/crypto-hash.php
```

- `operation-recovery`: `Invoice protection, atomic wallet, login, webhook receipt, relocation policy and usage forecast passed.`
- `owner-report`: `Owner report passed: period sales, cost final/estimated, expense allocation, ... HTTP workspace.`
- `rebecca-contract`: `Rebecca contract: version detection, typed errors, by-id reads/mutations, verified rename, lost replies and checkout gate passed.` (لاگ `HTTP code 503` مربوط به تست عمدی «پاسخ گم‌شده» fixture است.)
- `card-reservation`, `release-hardening`, `checkout-drafts`, `payment-delivery-recovery`, `subscription-paid-delivery`, `crypto-hash`: پیام‌های موفق مربوطه.

Lint و بررسی‌ها:

```
php -l src/Wallet/Balance/AgentBotWallet.php
php -l vpnbot/Default/index.php
php -l vpnbot/Default/admin.php
php -l vpnbot/Default/func.php
php -l src/Api/Management/AgentBotManagement.php
php -l src/Api/Management/UserFunds.php
php -l src/Api/Management/UserManagement.php
php -l src/Wallet/Ledger/Ledger.php
php -l src/Orders/Checkout/OwnerReport.php
php -l src/Orders/Checkout/Schema.php
php -l table.php
php -l src/Core/Http/CurlRequest.php
php -l src/Services/Panels/Drivers/Rebecca.php
php -l scripts/tests/v1-10.php
bash -n install.sh
git diff --check
```

همگی بدون خطا/هشدار و `git diff --check` تمیز است.

## محدودیت‌ها

- Production/staging/VPS، تلگرام واقعی و پنل واقعی Rebecca در این بسته اجرا/تغییر نشدند؛ Production همچنان HOLD است.
- تست TLS روی loopback با گواهی self-signed محلی انجام شد؛ `rebeccaDownloadConfigFile` علاوه بر تست و بررسی کد، دانلود واقعی فایل کانفیگ از پنل واقعی را پوشش نمی‌دهد.
- تست `table.php` با یک ریشهٔ موقت و `config.php`/`botapi.php` حداقلی و stub تلگرام اجرا شد تا فقط مسیر مهاجرت روی دیتابیس موقت سنجیده شود؛ مهاجرت روی نصب واقعی اجرا نشد.
- ربات‌های نمایندهٔ قدیمی که قبلاً کپی شده‌اند تا وقتی فایل‌های کپی‌شده‌شان به‌روزرسانی نشوند از template جدید استفاده نمی‌کنند؛ ساخت نمونهٔ جدید از API مدیریت به‌صورت پیش‌فرض بسته است. مسیر وب‌هوک کامل ربات قدیمی در تست end-to-end اجرا نشد و تست روی helper مشترک و نقاط اتصال متمرکز است.
- در محیط محلی، پروکسی `http_proxy` باعث مداخله در تست‌های loopback می‌شد؛ تست‌های شبکه‌ای محلی با حذف متغیرهای پروکسی اجرا شدند.
- پنجرهٔ کرش بین credit موفق و تغییر وضعیت به `paid`: چون قفل فایل JSON و تراکنش DB جدا هستند و ترتیب claim → credit → paid عمداً ساده نگه داشته شده، اگر پروسه دقیقاً پس از واریز موفق و پیش از `paid` متوقف شود ردیف در `approving` می‌ماند؛ بنابراین واریز دوباره ممکن نیست ولی این ردیف برای آشتی دستی/عملیاتی باید بررسی شود (در این بسته worker بازیابی خودکار اضافه نشد).
- `vpnbot/update/` نسخهٔ قدیمی و orphan است و در مسیر اجرا نیست؛ عمداً تغییر داده نشد.
