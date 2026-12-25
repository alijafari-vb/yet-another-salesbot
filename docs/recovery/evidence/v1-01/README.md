# V1.01 · منوی ربات نماینده از کیبورد اصلی و سیاست پرداخت دستی

پایهٔ شاخه: `0b33423` روی `openbot/309` · Production HOLD · بدون داده، تلگرام، پول یا پنل واقعی

SHA256 دیف کد آزمون‌شده (همهٔ فایل‌های این تغییر به‌جز خود همین شاهد): `0ae0c8760db0ab1cbce7caf42fbece5b4bec38c3147cfc8e25a7d89a957d8364`

## پیاده‌سازی

### ۱) منوی ربات نماینده از همان `keyboardmain`، `textbot` و style map

- `SellerChatMenu` دیگر منوی مشتری را فقط با دکمه‌های ثابت نمی‌سازد:
  - `setting.keyboardmain` خوانده می‌شود و فقط توکن‌های امنِ فروشگاه/نماینده نگاشت می‌شوند: `text_sell` و `text_Tariff_list` به خرید (`ys:c:0`)، `text_extend` و `text_Purchased_services` به سرویس‌ها/تمدید (`ys:v:0`)، `accountwallet` به صفحهٔ حساب همین فروشگاه (متن «کیف پول/شارژ» به «حساب» محدود می‌شود)، `text_help` به راهنمای اتصال، `text_support` فقط وقتی پشتیبانی مستقیم همین فروشگاه ثبت شده، و `text_miniapp_button` به ورود مینی‌اپ. `text_usertest`، `text_wheel_luck` و `text_affiliates` هرگز وارد منوی نماینده نمی‌شوند و مسیرهای `admin`، `agentpanel`، `requestagent` و `ys:w:0` ساخته نمی‌شوند.
  - متن‌ها از `textbot` خوانده می‌شوند و در نبود متن، برچسب fallback همان توکن به کار می‌رود. گروه‌بندی ردیف‌ها و ترتیب دکمه‌های مجاز از `keyboardmain` می‌آید؛ توکن‌های هم‌عمل در یک منو تکرار نمی‌شوند.
  - `keyboard_styles_all` با همان قرارداد `_use_defaults` و کلیدهای `home_menu` (مثل `home_buy`، `home_myservices`، `home_account`، `helpbtns`، `supportbtns`) اعمال می‌شود؛ `style` ذخیره‌شده روی خود دکمهٔ `keyboardmain` اولویت دارد و مقدار `none` رنگ را حذف می‌کند. پیش‌فرض‌های رنگ همان پیش‌فرض‌های `home_menu` بات اصلی‌اند.
  - هر پیوند `web_app` و هر توکن `v3:` با همان `channel`، `sellerId` و `actor` فروشگاه جاری ساخته می‌شود. فروشگاه دوم لینک، پشتیبانی و توکن جداگانه دارد و توکن یک فروشگاه در فروشگاه دیگر مصرف نمی‌شود.
  - اگر `keyboardmain` خالی/نامعتبر باشد یا هیچ توکن مجاز و امنی نداشته باشد، دقیقاً منوی fallback قبلی (`خرید اشتراک`، `اشتراک‌ها`، `حساب`، `راهنمای اتصال`، `سوابق`، `خانهٔ فروشگاه`، `ورود به مینی‌اپ` و در صورت وجود پشتیبانی مستقیم دکمهٔ آن) بازگردانده می‌شود. اگر چیدمان اصلی فقط بخشی از دکمه‌های امن را داشته باشد، دکمه‌های امن جاافتاده با همان برچسب‌های fallback اضافه می‌شوند تا مسیر خرید/تمدید/حساب/پشتیبانی/سوابق نشکند.
- `SellerBot::reply` برای فروشگاه‌هایی که منوی مستقیم `SellerChatMenu` را استفاده نمی‌کنند، همان ردیف‌های مجاز `keyboardmain` را با همان رنگ‌ها پس از ردیف اول «باز کردن فروشگاه/سفارش‌های من» اضافه می‌کند و دکمه‌های موجود (پیگیری سفارش، جزئیات مصرف، تنظیم پیام‌ها، تیکت‌ها، کیف پول فقط اگر سیاست کانال اجازه داده باشد، رسیدهای مالک) را حفظ می‌کند. `SellerBot::reply` روی پاسخ‌های سفارش/تیکت هم `styleRows` را اعمال می‌کند.
- مدیریت مالک (`seller:owner` / `start` مالک) دست‌نخورده می‌ماند و فقط ظاهر آن از همان تابع سبک عبور می‌کند؛ مسیرهای مدیریتی و توکن‌های `ownerBot` برای مشتری ساخته نمی‌شوند.

### ۲) سیاست پرداخت: نماینده فقط کارت‌به‌کارت دستی با رسید، اصلی/مستقل بدون تغییر

- `CheckoutChannels::policy` مسیر موجود است؛ سخت‌گیری آن روی کانال‌های دارای مالک/انتشار (`registrationOwner`، `managedOwner`، `publicationSource`، `cardOwner`) هر کلید `forapp*` (از جمله `forappKey`، `forappAccount` و کلیدهای ناشناختهٔ با پیشوند `forapp`) و نیز `paymentSigningKey`، `paymentInstructions` و `customerWallet` را حذف می‌کند و `manualCardOnly=true` می‌گذارد. کانال اصلی و فروشگاه مستقل (`independentStore` در نصب تک‌فروشگاهی) دست‌نخورده می‌مانند تا ForUp، کارت‌به‌کارت دستی/پیکربندی‌شده و روش‌های خودش حفظ شوند.
- `CheckoutChannels::brand` فقط برای کانال دستی `paymentMethod: manual_card` برمی‌گرداند؛ هیچ کلید یا نشانی ForUp/درگاه در brand یا invoice نماینده دیده نمی‌شود.
- `CheckoutDraft::sendInvoice` برای کانال دستی در حالت `awaiting_payment` همیشه `paymentMethod: manual_card`، وضعیت رسید (`receiptState`) و دستور کارت‌به‌کارت دستی را می‌دهد و در صورت نبود کارت/مسدودی، پرداخت را مسدود اعلام می‌کند؛ در حالت `expired` نیز برای کانال دستی `paymentMethod: manual_card` و پیام پیگیری واریز قبلی برمی‌گرداند. کانال غیردستی (اصلی/مستقل) همان `paymentInstructions` پیکربندی‌شده را حفظ می‌کند.
- مسیر HTTP/DB واقعی رسید دستی نماینده در `scripts/tests/fixtures/primary-checkout.php` (حالت عادی) و `YASB_FOUR_ENTRY=1` پوشش داده شد: brand دستی، invoice دستی، رد رسید خراب/تکراری/فاکتور ناشناس/مشتری غیرمالک (409/403)، صندوق بررسی مالک، رد و ارسال مجدد، تأیید مبلغ دقیق، منع کد پیگیری تکراری، تحویل، تمدید، چرخش اتصال، جداسازی دو فروشگاه و مالک. مسیر ForUp اصلی و کیف پول اصلی نیز در همان آزمون سبز ماند.

## آزمون‌ها و خروجی‌ها

محیط محلی: PHP 8.2.12، MariaDB 10.4.32 روی `127.0.0.1:3307`، هر آزمون با پایگاه دورریختنی تازه و `ONLY_FULL_GROUP_BY` (جز آزمون‌هایی که خودشان حالت را تنظیم می‌کنند). متغیرهای پروکسی محلی برای loopback غیرفعال شد.

- `php scripts/tests/v1-01.php` با `utf8mb4_unicode_ci` و `utf8mb4_general_ci` → `EXIT=0`:
  `V1.01 shop menu and payment policy passed: main keyboard/style scoped per shop, safe fallbacks, manual-only seller, preserved primary/standalone methods.`
  این آزمون `CheckoutChannels::parse` (اصلی/مستقل/نماینده/جایگاه انتشار)، `brand`، فیلتر/برچسب/استایل/لینک منوی `SellerChatMenu`، جداسازی دو فروشگاه و توکن `v3:`، fallback خالی/نامعتبر/فقط ممنوع، چیدمان ناقص و `_use_defaults=false` را می‌سنجد.
- `php scripts/tests/fixtures/primary-checkout.php <archive>` (حالت عادی، روی کپی موقت با پورت 3307) → `PRIMARY_EXIT=0`:
  خطوط کلیدی: `Managed bot keyboard, cancellation, stale approval and confirmed owner passed.` · `Primary and seller service lookup and explicit renewal quote passed.` · `Seller manual card approval, renewal, reference reuse rejection and primary wallet separation passed.` · `Seller reconnect passed: scoped menu, delivered invoice, paused dispatch, in-flight ack and single notice claim.` · `Primary checkout parity passed: native Telegram webhook, Mini App, independent web, two buys, two renewals, four Forapp receipts, 164000 toman reconciled.`
- `YASB_FOUR_ENTRY=1 php scripts/tests/fixtures/primary-checkout.php <archive>` (همان کپی موقت با پورت 3307، junction برای `node_modules`) → `FOUR_EXIT=0`:
  شامل `Private owner and buyer menus, limited peer, view switch, and forged role selection passed.` · `Mobile seller setup and guide passed...` · `Staging Worker receipt upload, rejection, replacement and manual approval passed.` · `Chat photo receipt, Mini App continuation, renewal and delivery passed on one subscription.` و تمام سناریوهای چهار ورودی، دو فروشگاه، سیاست مرکزی و محلی و مالک/نماینده.
- رگرسیون‌های PHP روی همان MariaDB دورریختنی: `checkout-seller-credit.php` (`Seller credit passed...` و انتقال/تمدید/وصول)، `seller-bot-registry.php` (ثبت/چرخش/تعلیق/بازیابی)، `owner-credit-routes.php` (۸ مسیر بات، منوی مشتری/مالک، جداسازی)، `checkout-drafts.php`، `manual-receipt-readiness.php`، `owner-report.php`، `manual-sales-assignments.php`، `manual-sales-dossier.php`، `native-workspace.php` (۷۶ مسیر و ۲۳۸ پنل)، `admin-contract-access.php` و `store-policy.php` (در کپی موقت با تبدیل CRLF فایل مرجع طراحی به LF) همگی `EXIT=0`.
- `docs/recovery/UI-UX/check_audit.py` → `Index checks passed.` (exit 0).

## محدودیت‌ها و شفافیت

- برای اجرای محلی `primary-checkout.php` روی ویندوز و MariaDB پورت 3307، فقط در کپی موقت آزمون: `$host` به `127.0.0.1;port=3307` تغییر کرد و اتصال mysqli در `config.php`/`table.php` همان کپی پورت را جدا کرد. برای اجرای `YASB_FOUR_ENTRY=1` علاوه بر آن، دو بررسی مجوز فایل/پوشهٔ مخصوص لینوکس در کپی موقت `agent-shop-binding.php` و `scripts/checkout-managed-bot.php` موقتاً برای ویندوز تعدیل شد و `node_modules` با junction به کپی موقت وصل شد. هیچ‌کدام از این تعدیل‌ها در فایل‌های مخزن اعمال نشد؛ CI لینوکس همان فایل‌های بدون تعدیل را اجرا می‌کند.
- `scripts/tests/store-policy.php` در درخت اصلی ویندوز به دلیل CRLF بودن `docs/recovery/UI-UX/YASB-Design-v3.html` در عبارت باقاعدهٔ موجود `Missing design pDefs` داد؛ روی کپی موقت با LF همان آزمون کامل پاس شد (خارج از دامنهٔ این تغییر).
- آزمون‌های مرورگری Node `scripts/tests/seller-bots.cjs` و `scripts/tests/storefront-p0.cjs` در این محیط محلی اجرا نشدند (نیاز به کپی/لینک و پایگاه با میزبان بدون پورت دارند)؛ CI کار `miniapp` آن‌ها را اجرا می‌کند. مسیر اصلی/مستقل ForUp در `v1-01.php` و مسیر کامل HTTP/ربات/وب/مینی‌اپ/رسید در `primary-checkout.php` و حالت چهار ورودی با Chromium محلی سنجیده شد.
- `manual-sales.php` (نیازمند GD) و آزمون‌های تصویری/دسکتاپ دیگر در این بسته اجرا نشدند. هیچ سنجش زمان/حافظه‌ای انجام نشد؛ منوی نماینده به‌ازای هر رندر یک تا سه `SELECT` سبک روی `setting`/`textbot` دارد و مسیر پرداخت/رسید هیچ کوئری یا تماس بیرونی تازه‌ای اضافه نکرده است. Production HOLD و staging دست‌نخورده‌اند.
