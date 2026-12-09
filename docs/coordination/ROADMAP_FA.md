# نقشه راه فشرده اجرایی YASB

این نسخه خلاصه عملیاتی سند مادر ۴۶ صفحه‌ای است، نه جایگزین کامل آن. تمام ۵۱ شناسه قابلیت در registry.json پوشش داده شده‌اند. هدف: پلتفرم فروش اشتراک حرفه‌ای با یک Rebecca، معماری ماژولار، دیتابیس رابطه‌ای، هسته تجاری مشترک و چهار نقش مستقل. حفظ رفتار و داده فعلی، بهینه‌سازی اندازه‌گیری‌شده، امنیت، سادگی و حذف تدریجی Legacy الزامی است. فناوری‌ها پس از ممیزی و ADR انتخاب می‌شوند؛ جدید بودن به تنهایی دلیل تغییر نیست.

## معماری و داده
Modular Monolith پیشنهادی؛ یک هسته مستقل از کانال. تفکیک identities، customers، tenants، products، orders، order_items، payments، payment_allocations، subscriptions، provider_accounts، entitlements، ownership_history، wallets و journal. هر مشتری چند سفارش و اشتراک؛ هر اشتراک تاریخچه خرید، تمدید و حجم اضافه دارد. سفارش و پرداخت مستقل؛ مبلغ و شرایط خرید snapshot. کلید پایدار، FK ترکیبی Tenant، unique idempotency، exact money، bytes، UTC، append-only ledger، reservation، outbox و reconciliation. هیچ تغییر مخرب یا جابجایی خودسرانه مالکیت/کانفیگ. مهاجرت Expand/Backfill/Validate/Switch/Contract، مانده افتتاحیه نه درآمد، تطبیق صفر اختلاف توضیح‌نداده‌شده.

## منطق و تکنولوژی
Pricing/Order/Payment/Subscription مشترک در Telegram، Mini App، Web و Admin. قفل و journal عملیات پیش از درخواست خارجی؛ نتیجه نامعلوم Rebecca با read/reconcile، نه retry کور. بازپرداخت با انتساب سهم خرید، تمدید و هدیه؛ داده ناقص بررسی دستی. PAYG فقط پس از اثبات شمارنده و کنترل مصرف Rebecca. Ledger دوطرفه، کارت بانکی با رزرو، درگاه سفارشی محدود و بدون اجرای کد/SSRF. هویت مستقل، tenant fail-closed، RBAC، secrets encrypted، account linking با اثبات دو حساب، Passkeys/TOTP. Bot Registry مشترک بدون کپی سورس؛ تعلیق فروش نماینده نباید سرویس معتبر مشتری را خودسرانه قطع کند. API نسخه‌دار OpenAPI، PHP مدرن و framework پس از spike، PHPUnit/PHPStan/Playwright، CI، backup signed/encrypted + restore، staged update/rollback. Benchmark قبل/بعد. CRM بر پایه رویداد و رضایت؛ AI محدود به مجوز و تأیید، رسید تصویر به تنهایی اثبات پرداخت نیست.

## فازها
P0 ممیزی، baseline، ADR، CI، secrets، مهاجرت و پشتیبان؛ P1 هسته و مالی؛ P2 هویت و tenancy؛ P3 نمایندگی؛ P4 فروشگاه و PWA؛ P5 حسابداری و مدل‌های پرداخت؛ P6 CRM و loyalty؛ P7 مانیتورینگ و leak؛ P8 AI؛ P9 ممیزی و انتشار. نمودار وابستگی دقیق در registry.json. هر بسته بعد از P0 باید خرد شود و issue با scope مشخص داشته باشد. هیچ فاز پیاده‌سازی فعلاً مصوب نیست.

## معیار پذیرش
تست مسیر عادی/استثنا/قطع پاسخ/هم‌زمانی و امنیت؛ یک سفارش و پرداخت مؤثر برای replay؛ تراز دفتر کل، عدم افشای Tenant، اعتبار صحیح نماینده، عدم حذف اشتراک مبهم، تطبیق داده قبل/بعد migration، تست واقعی ربکا در staging نه production، rollback بدون از دست دادن تراکنش، مستندات و PR مستقل.

## قابلیت‌ها
- A01 — Dedicated reseller bot (A3, PLAT-030)
- A02 — Reseller web admin (A3, PLAT-040)
- A03 — Reseller Mini App (A3, PLAT-040)
- A04 — Reseller web storefront (A3, EXP-021)
- A05 — Independent branding and domain (A3, PLAT-040)
- A06 — Tenant-isolated customer and financial data (A3, PLAT-010)
- A07 — Volume and product wholesale supply (A3, PLAT-030)
- A08 — Commission and linked agents (A3, PLAT-030)
- A09 — Agent credit and debt (A3, PLAT-030)
- A10 — Agent membership, renewal and suspension (A3, PLAT-030)
- B01 — Public storefront independent of Telegram (A4, EXP-020)
- B02 — Customer and admin PWA (A4, EXP-020)
- B03 — Push notifications (A4, EXP-020)
- B04 — Email, phone and Telegram sign-in (A3, PLAT-020)
- B05 — Web/Telegram account linking (A3, PLAT-020)
- B06 — Passkeys/biometrics and 2FA (A3, PLAT-020)
- B07 — Global settings search (A4, EXP-020)
- C01 — Shared pricing engine (A1, CORE-010)
- C02 — Unified order management (A1, CORE-010)
- C03 — Automatic failed order recovery (A1, CORE-020)
- C04 — Accurate subscription refunds (A1, CORE-030)
- C05 — Cost and profit accounting (A1, CORE-040)
- C06 — Cost-based pricing formulas (A1, CORE-040)
- C07 — Advanced bank card allocation (A1, CORE-040)
- C08 — PAYG usage billing (A1, CORE-040)
- C09 — Declarative custom payment gateways (A1, CORE-040)
- D01 — Smart customer segmentation (A4, EXP-030)
- D02 — Churn risk scoring (A4, EXP-030)
- D03 — Personalized offers (A4, EXP-030)
- D04 — Scheduled automatic campaigns (A4, EXP-030)
- D05 — Conversion funnel and cohorts (A4, EXP-030)
- D06 — Surveys and service ratings (A4, EXP-030)
- D07 — First purchase and early renewal discounts (A4, EXP-030)
- D08 — Advanced loyalty (A4, EXP-040)
- D09 — Daily missions and games (A4, EXP-040)
- E01 — AI customer support (A4, EXP-050)
- E02 — AI admin assistant (A4, EXP-050)
- E03 — Customer image and voice analysis (A4, EXP-050)
- E04 — Receipt review assistance (A4, EXP-050)
- E05 — Channel post generation (A4, EXP-050)
- F01 — Complete Rebecca audit (A2, REL-010)
- F02 — API and real node health (A2, REL-040)
- F03 — Rebecca reconciliation (A2, REL-040)
- F04 — Signed backup and restore (A2, REL-030)
- F05 — Safe updates and rollback (A2, REL-030)
- F06 — Transaction and concurrency tests (A2, REL-001)
- F07 — Progressive legacy removal (A2, REL-001)
- F08 — Structured migrations (A1, CORE-001)
- F09 — OpenAPI (A2, REL-020)
- F10 — PHPStan (A2, REL-001)
- F11 — Configuration leak detection (A2, REL-040)

