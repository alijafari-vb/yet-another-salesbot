# ممیزی ۵۱ هدف و نیازهای صریح Issue #309

خط مبنای قدیم در این جدول رفتار **سورس** `5ff56945` و `982cf236` است. اختلاف مهم main در AUDIT ثبت شده است. ستون V1 وضعیت منبع `ff3021e9` را می‌گوید. شاهد رقبا نمونه مقایسه است و دامنه اثبات به [نسخه‌های پین‌شده](AUDIT.md#مقایسه-نسخه‌دار-رقبا) محدود است. «مجهول» یعنی شاهد کافی برای همان هدف پیدا نشده است. fixture و preview تا آزمون فراخوانی واقعی امتیاز پذیرش محصول ندارند. ردیف‌ها نسخه پیشنهادی و معیار پذیرش را دارند. F01/F06/F08/F10 در همه نسخه‌ها معیار خروج خود را حفظ می‌کنند.

| ID | قدیم / main | V1 و شاهد | الگوی مقایسه | تصمیم، نسخه، معیار خروج |
| --- | --- | --- | --- | --- |
| A01 | `botsaz` و `vpnbot/` مسیر قدیمی | `BotRegistryRepository` و `plat-027-bot-registry` بنیاد | Shop `main.py` بات و DB نماینده | بازطراحی 2.2 بعد A06. دو بات با update ID برابر هرکدام یک اثر، رد اعتبار متقاطع و چرخش توکن در R0.73 با Bot API محلی آزموده شدند. در R0.81 ثبت /start و ارسال مستقل اعلان هر بات از Worker و چهار حالت گره آزمایش شد. ثبت و مدیریت عملیاتی بات و ابطال در محیط مقصد معیار جداگانه دارند. [شاهد ۲.۲](screens/r0.73/README.md) · [شاهد P1](GATEWAY-P1-FA.md) |
| A02 | درخواست/اعتبار نماینده در پنل اصلی | overview و inventory محدود `plat-018`/`plat-027` | Shop پنل، Amo shop/staff scope | بهبود 2.2. داشبورد فروش، کاتالوگ، اشتراک و تیکت فقط tenant مجاز. |
| A03 | Mini App اصلی | Mini App و برند قدیمی گسترش یافته؛ نماینده مستقل مجهول | Shop `/api/reseller/overview` | بازطراحی 2.2. احراز همان بات، قیمت همان فروشنده و گردش تا دریافت لینک ربکا در R0.73 آزموده شد. [شاهد](screens/r0.73/README.md) |
| A04 | checkout تلگرام و Mini App | `standalone-preview.js` و fixture store | Shop استقلال عمومی نماینده مجهول، Amo Store API | R0.80. خرید و تمدید مستقل وب دو فروشگاه با فوراپ تا ربکای آزمایشی. آزمون دامنه‌های مستقل باقی است. [شاهد](STOREFRONT-P0-FA.md) |
| A05 | ظاهر و منو در `panel/appearance.php` و `keyboard.php` | `LegacyBrandPresentation` و `BrandHandler` | Shop `web_store/customize.py` | بهبود 2.2. نام، نشان، رنگ و اختلاف دو فروشنده در R0.73 آزموده شدند. اثبات دامنه، پیش‌نمایش و بازگشت برند جداگانه سنجیده می‌شوند. [شاهد](screens/r0.73/README.md) |
| A06 | scopeهای موردی مدیر/کاربر | `StoreContext` و `ScopeRef`؛ isolation همه داده اثبات نشده | Amo scopes، Shop DB جدا | بازطراحی 2.1 پس از کلید tenant در 2.0. آزمون A/B برای DB/cache/export/job در R0.67 و لینک مستقیم و گزارش فاکتور از دو بات در R0.73. این شواهد به گردش checkout محدودند. [شاهد](CHECKOUT-DRAFTS.md) |
| A07 | stock و ضریب گروه/نماینده | staged inventory `plat-038`/`plat-039` | Shop `db/resellers.py` | R0.76. رزرو اتمیک اعتبار عمده در خرید هم‌زمان. ظرفیت مشترک حجم یا محصول معیار جداگانه است. |
| A08 | `affiliates` و گزارش دعوت | شواهد تجاری محدود، قرارداد و تسویه نماینده مجهول | Amo agency routes؛ Shop commission | R0.76. ثبت بازپرداخت تأییدشدهٔ نماینده با مرجع یک‌بارمصرف. R0.77 استرداد تأییدشده را در همین دفتر منعکس می‌کند. قرارداد پورسانت و نقش تجاری بازند. |
| A09 | `Wallet/Balance/ResellerCredit.php` | مدل پایه و تست موجود؛ سیاست کامل نامعلوم | Shop credit reseller API | R0.76. سقف و رزرو اتمیک دفتر نمایندهٔ ۲.۲. aging، سررسید و اصلاح تجاری بازند. |
| A10 | `panel/agent_requests.php` | نمای overview؛ چرخه عضویت کامل مجهول | Shop reseller bot states | R0.76. تعلیق صدور فاکتور تازه همراه با ادامهٔ تحویل پرداخت‌های قبلی. چرخهٔ عضویت و مدیریت اشتراک جداگانه‌اند. |
| B01 | تلگرام/Mini App | `scripts/storefront-preview.php` و fixture | Shop `web_store/routes.py`؛ Amo Store checkout API | R0.80. خرید و تمدید با نشست مستقل وب از درگاه احراز محلی. هویت چندکاناله و پشتیبانی مستقل معیار جداگانه دارند. [شاهد](STOREFRONT-P0-FA.md) |
| B02 | Mini App تحت Telegram | `app/pwa.js`، `panel/pwa.js`، fixture `exp-035` | Shop storefront و admin sw | بهبود 2.3. نصب واقعی و تست کل asset graph، cache گرم و rollback. |
| B03 | اعلان‌های cron/تلگرام | `notifications.js` و outbox جدا، push نصب‌شده مجهول | Shop `admin_panel/webpush.py` | تعویق 2.5. opt-out/endpoint منقضی و fallback با dedupe. |
| B04 | Telegram و PIN/ورود اپراتور | تست auth legacy و `WebAccess`؛ OTP مشتری مستقل مجهول | Amo website route؛ Shop `web_auth.py` | بازطراحی 2.1. OTP/session و مرز auth، هزینه کانال پس از تأیید. |
| B05 | Telegram ID محور | اتصال با اثبات دوطرفه مجهول | Shop `account_link.py`؛ Amo reauthenticate | بازطراحی 2.1. بازپخش، تضاد و حفظ سوابق و مانده. پیوند درون هر فروشنده، نمایش دوسویهٔ سفارش‌ها و حفظ مانده در R0.84 آزموده شدند. [شاهد](STOREFRONT-IDENTITY-FA.md) |
| B06 | کنترل جلسه و محدودیت ورود | Passkeys/TOTP عمومی مجهول | Shop `test_admin_2fa.py` | تعویق 2.3 پس از B04. بازیابی، لغو نشست و step-up. |
| B07 | صفحات settings و دسته‌بندی | `exp-028-settings-discovery.cjs`، کشف‌پذیری پایه | Shop `settings_schema.py` | بهبود 2.1. Ctrl+K، موبایل، مترادف، مقصد و مجوز. |
| C01 | `PlanPrices`، مدت/نرخ سفارشی، تخفیف | pricing snapshot و canonical price، `core-025` و `core-032` | Amo `Pricing.php` | در R0.82 قیمت خرید و تمدید پیشنهادهای ثبت‌شده میان بات اصلی، وب مستقل و Mini App برابر بود. [شاهد](PRIMARY-CHECKOUT-FA.md) |
| C02 | `checkout_order`، `Payment_report`، `payment_fulfillment` | بهبود journey و writer؛ `CheckoutPreview` و مسیرهای legacy همزمان | Amo `OrderActions`؛ Shop orders/payments | بازطراحی مرحله‌ای 2.0. یک order/receipt allocation و یک اثر در duplicate request. |
| C03 | recovery عملیات و gateway | claim و reconciliation طبق `core-046` و `core-054` | Amo Provisioning و recovery؛ Shop `quota_reconciler.py` | R0.80. تاریخ مقصد ثبت‌شده، بازخوانی پس از پاسخ نامعلوم تمدید و توقف روی حساب جایگزین ربکا. R0.81 اعلان مستقل هسته را پس از تحویل، با مجوز یکتا و توقف در نتیجهٔ نامعلوم اضافه کرد. [شاهد P0](STOREFRONT-P0-FA.md) · [شاهد P1](GATEWAY-P1-FA.md) |
| C04 | refund و `cancel_service` | `core-033-refund-calculation` و evidence legacy؛ سیاست کامل entitlement باز | Amo `RefundQuotes.php` | R0.77 استرداد تأییدشدهٔ جزئی و کامل checkout نماینده تا سقف وصول فاکتور، بدون اثر تکراری. استرداد ترکیبی، کیف و هدایا در ۲.۴. |
| C05 | wallet/sale ledger، گزارش | `JournalRepository` و `WalletAccountingReport`؛ `next` read-side هزینه | Shop `accounting.py` | بازطراحی 2.4. ledger متوازن و هزینه تخمینی با برچسب، افتتاحیه بدون درآمد. دفتر دریافت پایه در 2.0. |
| C06 | ضریب، FX و قیمت سفارشی | `CostPricePreview` و `core-035` پیش‌نمایش | Shop هزینه/سود؛ Amo pricing modules | بهبود 2.4. اعمال immutable version، margin/markup و گردکردن مصوب. |
| C07 | `card_number`، whitelist و بررسی دستی | تأیید و بازیابی کارت `exp-045` و `exp-048`؛ سقف/رزرو tenant مجهول | Shop `card_to_card_payment.py` | بهبود 2.4. سقف اتمیک، رزرو/انقضا، واریز دیرهنگام و ماسک. |
| C08 | سهم ثبت مصرف در lifecycle | `UsageChargePreview` محاسبه خواندنی | Shop `payg.py` و تست stale pool | تعویق تا gate 2.4. epoch/reset، byte، سقف پول و آزمایش توقف در Rebecca. در ۲.۴ ابتدا محاسبهٔ فقط‌خواندنی و تطبیق شمارنده، سپس گیت کنترل ریسک. حجم و زمان فعال آزمون‌های مستقل دارند. [الحاقیهٔ مالک](https://github.com/alijafari-vb/yet-another-salesbot/issues/309#issuecomment-7848195150) |
| C09 | درگاه محلی ثابت و گزینه سفارشی محدود | قرارداد درگاه‌های موجود؛ builder عمومی مجهول | Shop `custom_gateway_payment.py` | تعویق تا gate 2.4. allowlist مقصد، مستقل verify، replay و نسخه‌بندی. |
| D01 | دسته مشتری و گروه قیمت | تحلیل گروهی و cohort؛ DSL/opt-out نامعلوم | Shop `engagement.py` | بهبود 2.5. preview، رضایت و فیلتر tenant. |
| D02 | اعلان expiry و cron | `PurchaseRetentionReport` گزارش؛ مدل churn اثبات نشده | Shop `churn_prediction.py` | تعویق 2.5. backtest، توضیح وزن و سنجه false positive. |
| D03 | تخفیف ثابت، referral و گروه | پیشنهاد رفتاری اثبات نشده | Shop `campaign_ai.py` | تعویق 2.5. cohort کنترل و حداقل سود. |
| D04 | broadcast و cron reminder | report/notification موجود؛ orchestration رضایت‌محور کامل مجهول | Shop `admin_campaign.py` | بهبود 2.5. preview و dedupe، بودجه، TTL و لغو. |
| D05 | گزارش فروش/آمار | `exp-016`، `exp-032/034/037` cohort/recency/repeat/retention | Shop گزارش، Amo order states | بهبود 2.5. رویداد verify تا delivery، مخرج ثابت و LTV خالص؛ ضبط event از 2.0. |
| D06 | تیکت و reactions | جریان rating مستقل مجهول | Amo store review و Shop ticket | بهبود 2.5. یک دعوت/پاسخ، retention و حریم داده. |
| D07 | تخفیف، کد و رزرو تمدید | `PurchasePriceStages` و مسیرهای discount؛ سیاست برابری کامل نامعلوم | Shop `renewal_rules.py`؛ Amo discounts | بهبود 2.4. رزرو اتمیک برای نخستین خرید و اثر درست تجمیع مدت. |
| D08 | loyalty Remnawave، referral و cashback | `Cron/Services/RemnawaveLoyalty.php`، لایه پایه | Amo tiers/cashback؛ Shop `engagement.py` | بهبود 2.5. journal امتیاز، dedupe و برگشت reward. |
| D09 | `wheel_list` و برنامه هدیه | `GiftCampaign`؛ مأموریت روزانه عمومی مجهول | Shop `daily_quiz.py`؛ Amo wheel | تعویق 2.5. reward محدود، اختیاری و بدون قابلیت نقدشوندگی. |
| E01 | تیکت، FAQ و راهنما | دستیار اجراشده با policy مجهول | Shop `ai_support.py` | تعویق 2.6. KB فارسی، محدودیت actor/tenant و ارجاع کارشناس. |
| E02 | داشبورد و گزارش | assistant مورد تأیید مجهول | Shop `ai_admin.py` | تعویق 2.6. read-only، سند پاسخ، کنترل هزینه و جلوگیری از دسترسی به اسرار. |
| E03 | رسانه تیکت | تحلیل AI عکس/صوت مجهول | Shop `ai_media.py` | تعویق 2.6. رضایت، پالایش، expiry و اصلاح‌پذیری. |
| E04 | بررسی دستی رسید | مراحل staged card review؛ AI تأیید پرداخت مجهول | Shop `receipt_ai_check.py` | تعویق 2.6. AI صرفاً استخراج و نشانه مغایرت، verify مالی مستقل. |
| E05 | انتشار کانالی | AI نویسنده با workflow مجهول | Shop `channel_ai.py` | تعویق 2.6. پیش‌نویس تا تأیید انسان، برند/زمان‌بندی/audit. |
| F01 | Rebecca driver و نام حساب در Legacy | `RebeccaAccountClaims`، ID read/mutation، `rebecca-legacy-claims` | Rebecca DTO/OpenAPI | حفظ شواهد و بهبود 2.0. آزمون همه حالت‌ها روی SHA نصب‌پذیر و staging. |
| F02 | سلامت provider و مانیتور cron | نماهای `rel-018/019`؛ probe واقعی node نامعلوم | Rebecca node diagnostics؛ Shop `panel_health.py` | بهبود 2.1. تفاوت stale، API down و مسیر اتصال down؛ بدون ترافیک مشتری. |
| F03 | `ServiceMonitor` و cleanup | migration claim و شواهد inventory؛ rollout reconciliation محدود | Shop `panel_resync.py`؛ Rebecca list | بهبود 2.0–2.1. صف اختلاف read-only، هیچ حذف/انتساب مبهم. |
| F04 | بکاپ و اسکریپت legacy | `rel-034` signed و `rel-040` restore fixture | Rebecca backup؛ Amo backups API | حفظ سناریو و بهبود 2.0. restore واقعی، trigger/event، ثبت RPO/RTO. |
| F05 | `scripts/upgrade-admin-workflows.sh` | `tools/v1-host-rollout.py` و `rel-047`/052، رفتار نصب تولید نامعلوم | Shop updater، Faoxima install | بهبود 2.0، 2.7. digest immutable، نصب تک‌فرمان و rollback با حفظ پرداخت جدید. |
| F06 | PHP fixtures DB و مرورگر در CI | coverage افزایش یافته، آزمون‌های retry/claim/receipt | Amo PHPUnit؛ Shop Python tests | حفظ و توسعه 2.0. اجرای دو writer، crash، replay و انطباق MariaDB/MySQL. |
| F07 | `src/` namespaced و ورودی legacy | سطح ماژول زیاد و writerهای فعال legacy | Amo Slim/DI؛ Mirza migrations | حذف بعد parity از 2.0. توقف هر writer جدید/قدیم همزمان، حذف اثر double write. |
| F08 | `table.php` و installer runner | migration دفتر شخص/rename/claim افزایشی | Rebecca و Mirza upgradeهای شماره‌دار | بازطراحی تدریجی 2.0. checksum، checkpoint، schema validation و اختلاف صفر. |
| F09 | routeهای PHP با قرارداد ضمنی | `contracts/legacy/` و `contracts/v1/` و `rel-026-contract-parity` | Rebecca OpenAPI؛ Amo Store API | بهبود 2.0. قرارداد نسخه‌دار با validation، برابری کانال و compat. |
| F10 | PHP lint و Playwright CI | گیت‌های CI بیشتر و tests؛ PHPStan فراگیر مجهول | Amo `phpstan.neon` و CI | بهبود 2.0. PHPStan در ماژول جدید و baseline کاهشی، CI هم‌نسخه runtime. |
| F11 | شواهد مجاز نشت مجهول | detection محصول عملیاتی مجهول | Shop `leak_index.py`، صرفاً الگوی data minimization | تعویق 2.6. فقط گزارش مجاز، digest کلیددار، اعتراض و صفر اقدام حدسی. |
| M01 | `panel/manual_sales.php` و سفارش/اشتراک legacy | دفتر اشخاص و جریان reviewed `plat-033`؛ partial allocation کامل اثبات نشده | Amo manual orders | بازطراحی 2.0. دو اشتراک/سه سفارش، دو دریافت جزئی و ابطال، بدهکار تاریخی پس از انتقال محفوظ. |
| M02 | اشتراک و رزرو؛ `panel/lib/subscriptions/` در main | `ManualSubscriptionRename` و claim؛ approval UX باز | Rebecca lifecycle و Amo Provisioning | حفظ عملیات سازگار، 2.0. جریمه مالی صفر برای rename و شکست قابل بازیابی. |
| UX01 | پنل و Mini App legacy | ظاهر V1 رد شده، testهای customer journey ارزش رفتاری دارند | هر چهار رقیب، با تجربه متفاوت کانال | بازطراحی. ۴ نمونه تعاملی در R0، پذیرش انسانی و before/after در نسخه هر جریان. |
| OPS01 | restore و داده نصب‌شده مجهول | rollout evidence قبلی و اختلاف فایل خصوصی | Rebecca backup | بازطراحی 2.0. فقط metadata و داده ساختگی، تمرین restore و نسخه‌بندی artifact. |
| SUP01 | Ticket و رسانه/اعلان در کانال‌ها | `exp-031-ticket-thread` و inbox | Shop tickets؛ Amo tutorials | بهبود 2.1. thread یکپارچه با status، رضایت، تنظیمات برند و retention. |

ایده‌های مستقل در AUDIT آمده‌اند. UI و شواهد آزمایش در STATUS پیگیری می‌شوند.
