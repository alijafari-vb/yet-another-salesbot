# شاهد بستهٔ ربات نماینده، مینی‌اپ مدیریت و ورود وب‌حساب (YASB309)

- تاریخ: ۲۰۲۶-۱۲-۲۵ (استیجینگ `yasb-staging`)
- پایه: `fde4be1b4cc1ff300a53fca2e48afaafeb1eeba8` (C01 دست‌نخورده)
- شاخه: `openbot/309`
- کدهای این بسته:
  - `f577ebd` — پاسخ ربات نماینده به مشتری غیرمالک در حالت غیرفعال و منوی ترکیبی مالک
  - `d691781` — رفع قفل دسترسی مالک وب متصل‌شده، اعتبار/شارژ، پلن‌ها، سفارش‌ها، گزارش، کارت/پشتیبانی، تنظیمات/امنیت/ترجیحات و پیام‌های خطا
  - `e7635e3` — تست خودکار `scripts/tests/agent-miniapp.php` + روتر تست و حالت‌های خالی مشتری
  - `78e4fb6` — هم‌راستاسازی فیکسچر منوی مالک با منوی ترکیبی
- فایل‌های محصول تغییرکرده: `src/Api/Endpoints/CheckoutDraft.php`، `src/Api/Runtime/{OwnerCustomerWorkspace,OwnerReportWorkspace,SellerCreditWorkspace,SellerManagementWorkspace,SellerPlanWorkspace}.php`، `src/Orders/Checkout/{SellerPlans,SellerTransfer,TransferDestination}.php`، `src/Telegram/Runtime/{SellerBot,SellerChatMenu}.php`، `app/assets/v1.3.5/{design-auth,design-screens,design-store,design-views,design-workspace}.js`

## خلاصهٔ رفع

- **ربات نماینده:** در حالت غیرفعال، `/start` و فرمان‌های مشتری دیگر بی‌صدا حذف نمی‌شوند؛ پاسخ «در حال آماده‌سازی» + منوی مشتری برمی‌گردد. منوی مالک هم دکمهٔ «ورود به مدیریت» و هم اکشن‌های واقعی مشتری («خرید اشتراک»، «اشتراک‌ها»، «سوابق»، «بازگشت به مدیریت») را دارد. دکمهٔ خانهٔ فروشگاه برای مالک توکن `ownerBot/chat` می‌گیرد. خطای سیاست فروشگاه fail-closed شد.
- **قفل وب ↔ تلگرام ↔ مدیریت:** در `CheckoutDraft` اگر وب‌حساب از طریق `checkout_identity_link` به تلگرامِ مالک فروشگاه وصل باشد، همان workspace مدیریت (شامل `owner/manage`، `owner/settings`، `owner/creditHub`، `owner/products`، `owner/agencyFund` و...) برای وب باز می‌شود. حساب وبِ بدون لینک هیچ مسیر مالک نمی‌بیند (۴۰۳). بعد از اتصال موفق، `design-auth.js` برند را دوباره می‌گیرد تا مسیرهای مدیریت بلافاصله ظاهر شوند. `/app/storefront.php` وب می‌ماند و دکمه‌های WebApp ربات‌ها روی `/app/seller.php` هستند.
- **اعتبار/شارژ/پلن‌ها:** `owner/creditHub` بدون رکورد اعتبار هم مدل واقعی صفر + علت می‌دهد. با رکورد اعتبار، دکمهٔ افزایش اعتبار به `owner/agencyFund`/`owner/fundStatus` وصل است. نبود نرخ/مسیر/Rebecca یا سطح نامعتبر agent در `owner/products` با علت و راه‌حل نمایش داده می‌شود و دکمهٔ ساخت غیرفعال با توضیح است.
- **نماهای مدیریت:** «دید مشتری» دیگر پیش‌نمایش ثابت `dealer/home` نیست؛ به مدل واقعی `owner/ownerView` با برند، کاتالوگ واقعی و اشتراک شخصی مالک می‌رود. `owner/orders` با `repeat` روی ردیف طرح، شناسهٔ کوتاه، پیام خالی و عدم تکرار ردیف‌های بی‌استایل اصلاح شد. گزارش مالی بازهٔ پیش‌فرض ۷ روزه در HTTP گرفت و خط تیره‌ها با «نامعلوم»/مقدار واقعی جایگزین شد. مسیرهای `owner/crm`، `owner/analytics` و `owner/payg` دیگر ۴۰۳ نیستند و دادهٔ واقعی ۳۰ روزه می‌دهند. `owner/setup` طبق قبل سمت کلاینت مدیریت می‌شود.
- **کارت/پشتیبانی/خطای ۴۰۹:** متن ۴۰۹ کارت فقط برای «کارت و صاحب کارت یکسان» صادر می‌شود؛ کارت نامعتبر (Luhn/۱۶ رقم)، نام صاحب نامعتبر و تضاد واقعی هرکدام پیام و `reason` جدا دارند. تنظیمات شمارهٔ کامل کارت + نام صاحب + آیدی پشتیبانی را نشان می‌دهد. آیدی پشتیبانی استیجینگ به `YasbStagingSupport` به‌روزرسانی شد.
- **تجربهٔ مشتری/حساب:** کیف پول `null` به «۰ تومان» تبدیل شد؛ صفحهٔ خانه برای نبود اشتراک کارت خالی با CTA خرید و پیام روشن دارد؛ «خرید متوقف است» فقط برای توقف واقعی فروش است و نبود پلن پیام صادقانه دارد. «اعلان‌ها و ترجیحات» واقعی و ذخیره‌شونده در مرورگر شد. «امنیت و نشست‌ها» تغییر رمز/اتصال تلگرام/خروج از همه دستگاه‌ها را بر اساس نوع نشست واقعی نشان می‌دهد و مینی‌اپ تلگرام پیام درست «حساب تلگرامی» می‌دهد. URL مسیر workspace هم canonical شد تا تنظیمات از هر دو مسیر یکسان و قابل‌رفرش باشد. کش سرویس‌ورکر با هش محتوای `StorefrontAssets` و revision گراف به‌روز می‌شود.
- **محدودیت عمدی whitelist:** `FAOXIMA_STAGING_TELEGRAM_TESTERS` دست‌نخورده ماند؛ `948443451` مالک و `200711346` مشتری تست در ENV پایه هستند. worker خارجی استیجینگ برای `200711346` همچنان ۴۰۳ داد (لیست تستر worker جدا از ENV پایه است؛ عمدی و دور زده نشد)؛ مسیر مستقیم اپ در کانتینر برای همان کاربر ۲۰۰ برگرداند و تست فیکسچر دو کاربر (مالک/مشتری، فعال/غیرفعال) پاس شد.

## استقرار و دادهٔ آزمایشی استیجینگ

- پشتیبان قبل از تغییر: `/var/lib/yasb-staging/live27/backups/agent-miniapp-20261225-200801/` شامل `app-changed-files.tar.gz`، `db-yasb.sql.gz` (mysqldump کامل دیتابیس `yasb`) و `.yasb-staging-runtime.php`.
- فقط ۱۶ فایل محصول تغییرکرده در `/var/lib/yasb-staging/live27/app` جایگزین شد؛ `php -l` هر ۱۱ فایل PHP داخل کانتینر `yasb-staging27-app` پاس شد.
- تنظیمات تستی استیجینگ در انتهای `.yasb-staging-runtime.php` (با علامت `// agent-miniapp staging fixtures`): افزودن `wholesalePrice`/`renewalWholesalePrice` به offers فروشنده و `FAOXIMA_BANK_FUNDING` مقصد مرکزی آزمایشی `staging-centre` (کارت تستی `4111111111111111`، سقف ۹۰۰٬۰۰۰٬۰۰۰).
- دادهٔ آزمایشی (بدون حذف دادهٔ قبلی/بدون کاربر یا پرداخت واقعی):
  - `checkout_seller_credit` تنانت `900000000000002`: سقف ۵٬۰۰۰٬۰۰۰ + پیش‌پرداخت ۵۰۰٬۰۰۰ و واریز `agency:staging-miniapp-credit`.
  - ۳ پلن از مسیر واقعی `owner/editor` (review/commit با initData مالک و نسخه‌بندی): «پلن آزمایشی ۲۰ گیگ» ۱۶۵٬۰۰۰، «۴۰ گیگ» ۲۵۹٬۰۰۰، «۶۰ گیگ» ۳۴۹٬۰۰۰.
  - ۳ سفارش مشتری تست (`900000000000101..103`) در وضعیت‌های تحویل‌شده/آماده تحویل/در انتظار پرداخت؛ ۱ سند هزینه `staging-expense-001` (۱۵۰٬۰۰۰ پشتیبانی).
  - کارت فعلی `6037701534797938` با نام `دارنده کارت آزمایشی`؛ پشتیبانی `YasbStagingSupport`.
  - حساب وب آزمایشی `staging_owner_probe` از مسیر ثبت‌نام واقعی `/api/storefront.php?channel=seller&session=register` و لینک آن به تلگرام مالک در `checkout_identity_link`.
- شمارش نهایی: `plan_catalog=3`، `identity_link=1`، `owner_expense=1`، `seller_credit=1`.

## تست‌ها و نتایج

- `php scripts/tests/agent-miniapp.php` روی `utf8mb4_unicode_ci` و `utf8mb4_general_ci`: **پاس** (اعتبار بدون رکورد، منوی مشتری/مالک، پاسخ ربات فعال و غیرفعال با دو کاربر، تشخیص علت پلن خالی، نمای واقعی مشتری، گزارش ۷ روزه، خطاهای کارت، لینک وب‌مالک، مسیر شارژ، حذف ۴۰۳های مرده، سفارش/تنظیمات).
- `php scripts/tests/owner-credit-routes.php`: **پاس**
- `php scripts/tests/owner-report.php`: **پاس**
- `php scripts/tests/c01-pricing.php`: **پاس** (C01 بدون تغییر)
- `php -l` همهٔ PHPهای تغییرکرده و `node --check` همهٔ JSهای تغییرکرده: **پاس**؛ `git diff --check`: **پاس**
- تست‌های مرورگری موجود این بسته در این محیط اجرا نشدند (Playwright lab نیاز به دیتابیس/سرور مجزا دارد)؛ مدل‌های RTL/۳۲۰px با `repeat` و شناسهٔ کوتاه در تست PHP و probe بررسی شدند و این بخش به‌عنوان «آزمون مرورگری کامل نشده» ثبت می‌شود.

## Probe قبل/بعد (روی استیجینگ، با initData امضاشدهٔ تستی)

قبل (قبل از استقرار):
- `brand` فروشنده برای مالک ۲۰۰ ولی `workspace` بدون `owner/products`/`owner/editor` و بدون مسیرهای تأمین اعتبار؛ `owner/creditHub` ۴۰۳؛ `owner/products` پیام «نرخ قابل عرضه‌ای وجود ندارد» و `actions.n5=null`؛ `owner/ownerView` پیام غیرفعال؛ `owner/report` بازهٔ صفرعرض؛ `owner/agencyFund`/`owner/fundStatus` ۴۰۳؛ منوی ربات برای مشتری غیرفعال بی‌پاسخ.
- `web` با حساب محلی بدون لینک: `workspace=[]`؛ بعد از لینک هم با کد قبلی مالک شناخته نمی‌شد.

بعد از استقرار:
- `BRAND owner 200 workspace_count 22` شامل `owner/manage`, `owner/settings`, `owner/orders`, `owner/ownerView`, `owner/creditHub`, `owner/products`, `owner/editor`, `owner/agencyFund`, `owner/fundStatus`, `owner/report`, `owner/expense`.
- `CREDIT_HUB 200 ۵٬۵۰۰٬۰۰۰ ... increase_route owner/agencyFund` و `AGENCY_FUND` در probe اولیه ۲۰۰ (با رکورد اعتبار) و `WEB_CREDIT 200 ۵٬۵۰۰٬۰۰۰ owner/agencyFund`.
- `PRODUCTS 200 plans 10 create open` (۳ پلن جدید + ۷ پلن legacy)، بدون پیام خالی.
- `ORDERS 200 rows 16 repeat 16 short_ids True`
- `ROUTE owner/crm 200`، `owner/analytics 200`، `owner/payg 200`
- `REPORT 200 بازهٔ ۲۰۲۶-۱۲-۱۸ ۲۰:۰۹:۵۹ تا ۲۰۲۶-۱۲-۲۵ ۲۰:۰۹:۵۹ from_days 7.0 t6 ۷۸۶٬۰۰۰ t8 بدون تخفیف / ۰`
- `SETTINGS 200 n52 owner/ownerView card کارت 6037701534797938 · دارنده کارت آزمایشی support @YasbStagingSupport`
- `OWNER_VIEW 200 catalog 10 actions n13/n15/n16 open`
- `BANK_EXT 409 {"status":false,"msg":"شماره کارت باید ۱۶ رقم و معتبر باشد (رقم کنترلی کارت را بررسی کنید).","obj":{"reason":"invalid_card"}}` (پیام درست به‌جای «باید متفاوت باشد»)
- `WEB_OWNER 200 has_admin True ws 22`، `WEB_SETTINGS 200 owner/localPolicy کارت 6037701534797938 · دارنده کارت آزمایشی`
- `CUSTOMER_DIRECT 200` برای کاربر `200711346` با برند و منوی مشتری، بدون هیچ مسیر مالک؛ `BRAND customer 403` از worker خارجی به‌دلیل whitelist عمدی.
- `DATA 3,1,1,1` (پلن‌ها، لینک، هزینه، اعتبار).

## ریسک و بازگشت

- ریسک: تغییرات `design-*.js` بلافاصله بعد از deploy با هش جدید در URL می‌آیند؛ کاربر با نشست باز باید صفحه را reload کند. مدل `owner/orders` اکنون `repeat.n12` هم دارد و `design-screens` ردیف عمومی را برای آن route تکرار نمی‌کند.
- ریسک: `FAOXIMA_BANK_FUNDING` و نرخ عمدهٔ تزریق‌شده در runtime فقط برای استیجینگ تستی است و در production وجود ندارد؛ در production پیام‌های علت‌دار نمایش داده می‌شود.
- ریسک: لینک وب آزمایشی `staging_owner_probe` به مالک تلگرام در `checkout_identity_link` باقی می‌ماند؛ دادهٔ تستی است و در production اعمال نمی‌شود.
- بازگشت: توقف/بازگردانی با کپی فایل‌های `app-changed-files.tar.gz` به ریشهٔ `/var/lib/yasb-staging/live27/app`، بازگردانی `.yasb-staging-runtime.php` از پوشهٔ پشتیبان و در صورت نیاز `mysql yasb < db-yasb.sql.gz` (پشتیبان کامل قبل از دادهٔ تستی). داده‌های تستی با شناسه‌های `agent-mini-demo-*`، `staging-expense-001`، `agency:staging-miniapp-credit` و `staging_owner_probe` قابل شناسایی‌اند.

## موانع/باقی‌مانده

- آزمون مرورگری واقعی RTL/۳۲۰px با Playwright در این محیط اجرا نشد (سرور/دیتابیس lab آماده نبود)؛ شاهد سرور/مدل ثبت شد.
- worker خارجی استیجینگ برای کاربر دوم `200711346` همچنان ۴۰۳ می‌دهد چون لیست تستر worker از ENV پایه جداست؛ عمداً تغییر داده نشد. مسیر مستقیم اپ و تست فیکسچر دوکاربره پاس است.
- بستهٔ بعدی (مسیرهای تمیز `/app/...`، خانه/حالت‌های خالی، ورود تلگرام‌محور) در این commit/شاهد نیست و طبق پیام باید جدا انجام شود.

## رفع CI قرمز `a881a1c` (commit جدا)

علت شکست‌ها و اصلاحات:
- `CheckoutDraft`: شرط مالک برای `ownerPurchase`/`managePlans` در بستهٔ قبلی به `telegramOwner` (فقط فروشگاه دستی مستقیم) محدود شده بود و مالک اصلی/مدیر مرکزی در `primary-checkout.php` دیگر `ownerPurchase` و `managePlans` نمی‌گرفت؛ همچنین مالک وب متصل‌شده `managePlans` را از دست می‌داد. شرط مالک تلگرامی (`registrationOwner`/`cardOwner`) و `managePlans` برای `ownerIdentity || telegramOwner` بازگردانده شد؛ `ownerPurchase` و افزودن `owner/bank` فقط برای مالک تلگرامی/`bankOwner` باقی ماند.
- `SellerChatMenu::customerPolicy`: در صورت خطای خواندن سیاست فروشگاه، منو fail-closed شده بود و دکمهٔ خرید/فروش وب را حذف می‌کرد؛ طبق رفتار سازگار قبلی، وضعیت نامعلوم سیاست منوی مشتری را نمی‌بندد (خطاهای واقعی سیاست همچنان در `StorePolicy` اعمال می‌شوند). این باعث شکست `v1-01` می‌شد.
- `gateway/edge.mjs`: فهرست مسیرهای مجاز `workspace=1` برای `sellerCards` فقط هشت مسیر قدیمی را داشت؛ مسیرهای مدیریتی جدید (`owner/ownerView`, `owner/orders`, `owner/setup`, `owner/agencyFund`, `owner/fundStatus`, `owner/report`, `owner/expense`, `owner/people`, `owner/customer`, `owner/caseSubs`, `owner/caseMoney`, `owner/broadcast`) اضافه شدند تا Worker استیجینگ/تست‌ها به‌جای ۴۰۰ پاسخ بدهند.
- تست‌ها با رفتار تأییدشدهٔ بسته هم‌راستا شدند (بدون تضعیف بررسی‌ها): منوی ترکیبی مالک در `v1-07` و `agent-shop-binding`؛ «دید مشتری» به‌جای پیش‌نمایش `dealer/home` مدل واقعی `owner/ownerView` را می‌خواند (`managed-seller-worker`, `four-entry`)؛ پس از `reload` آدرس canonical مسیر workspace بازیابی می‌شود (`central-policy`, `seller-setup`).

بازتولید محلی:
- `php scripts/tests/fixtures/primary-checkout.php <lab/app>` (نسخهٔ clean archive؛ برای MariaDB محلی پورت ۳۳۰۷ فقط در کپی موقت آزمایشی تنظیم شد و در مخزن commit نشد): **پاس** («Primary checkout parity passed…»).
- همان با `YASB_FOUR_ENTRY=1`: **پاس** (شامل `Prepared Worker passed…`, `Managed reservation prepared…`, `Central reseller policy…`, `Agent brand reconnect passed…` و پایان «Legacy message, link, callback and API sub-agency paths were rejected…»). برای ویندوز فقط بررسی‌های `fileperms/fileowner` در کپی موقت fixture غیرفعال شد؛ کد محصول/تست تغییر نیافت.
- `agent-miniapp.php` روی هر دو collation، `v1-01.php`، `v1-07.php`، `owner-credit-routes.php`، `owner-report.php`، `c01-pricing.php`: **پاس**.
- `node --test gateway/staging-recipient-policy.test.mjs`: ۱۱/۱۱ **پاس**؛ `php -l` و `node --check` فایل‌های تغییرکرده: **پاس**.
- شکست‌های محلی وابسته به محیط ویندوز (DEFINER خالی MariaDB محلی در `admin-activity`/`admin-ux-workflows`، نبود GD در `manual-sales`، `symlink()` ویندوز در `checkout-draft-api`/`read-only-assistant`، timeout شبکهٔ `miniapp-invoices`) در CI لینوکس با سرویس‌های اعلام‌شده پوشش داده می‌شوند و به کد این بسته مربوط نیستند.

## رفع CI قرمز `a0576a9` (همگام‌سازی تولیدکنندهٔ design-views)

علت شکست `miniapp` در step «Exercise standalone web checkout and renewal with the Bot API offline»: `python3 scripts/design-v3.py --check` با خطای `AssertionError: Stale design asset: design-views.js` متوقف شد، چون تغییرات empty-state خانه (`home3`) و تفکیک «پلنی برای فروش فعال نیست»/«خرید متوقف است» (`buy3`) مستقیم در `app/assets/v1.3.5/design-views.js` اعمال شده بود ولی در تولیدکنندهٔ `scripts/design-v3.py` نبود.

اصلاح: همان دو تبدیل به‌صورت replacement همراه assert در `scripts/design-v3.py` اضافه شد و `design-v3.py` بازتولید/بررسی شد:
- `PYTHONUTF8=1 python scripts/design-v3.py` → خروجی بدون تغییر نسبت به `design-views.js` فعلی (یعنی فایل تولیدشده حالا دقیقاً با تولیدکننده هم‌خوان است).
- `PYTHONUTF8=1 python scripts/design-v3.py --check` → **EXIT=0**.
- `node scripts/tests/design-v3.cjs` → «317 rendered screens match…» و «24 full-page PNG pairs are byte-identical…» **پاس**.

## رفع flaky بودن تست `owner-report.php`

تست در بررسی «Report leaked another shop» از `str_contains(json_encode(...), '777')` استفاده می‌کرد؛ چون شناسه‌های تصادفی ۳۲ رقمی hex در JSON می‌توانند به‌طور شانسی زیررشتهٔ `777` بسازند، تست روی MySQL 8 گاهی شکست می‌خورد. بررسی به مقدار واقعیِ مبلغ فروش فروشگاه دیگر (`777000`) تغییر کرد؛ این مقدار تصادفی در شناسه‌های hex رخ نمی‌دهد و تست همان نشت واقعی را رد می‌کند.
