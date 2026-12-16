# مدل داده و طرح انتقال پیشنهادی

مدل از فصل‌های ۷–۱۰، ۱۲–۱۴ و ۲۹ سند مادر، فروش دستی Issue #309 و شواهد `table.php` و call siteها ساخته شده است. این طرح برای بررسی و spike ایزوله است.

## روابط مؤثر در Legacy

خطوط زیر روابط مورد استفاده کد را نشان می‌دهند. اعمال FK از روی این نمودار قابل استنباط نیست.

```mermaid
erDiagram
  user ||..o{ invoice : "id / id_user"
  user ||..o{ checkout_order : "id / id_user"
  user ||..o{ wallet_ledger : "id / id_user"
  user ||..o{ Payment_report : "id / id_user"
  marzban_panel ||..o{ invoice : "panel name / Service_location"
  product ||..o{ invoice : "plan name and location"
  invoice ||..o{ service_other : "legacy subscription reference"
  invoice ||..o{ cancel_service : "legacy plan and purchase context"
  Payment_report ||..o| payment_fulfillment : "id_order"
  checkout_order }o..o| Payment_report : "payment_order_id or settle_order_id"
  card_number ||--o{ card_whitelist : "foreign key"
```

| منبع و کلید مؤثر در کد | ریسک و نویسنده | انتقال پیشنهادی |
| --- | --- | --- |
| `user.id` و `admin`، `Balance` | Telegram ID با هویت تجاری ادغام است. wallet write از checkout، settlement درگاه، انتقال و مدیریت می‌آید. | `identity_methods` با external_id رشته canonical در مرز، `customer` و membership مجزا. مانده افتتاحیه از تطبیق wallet، بدهی و سیاست. |
| `invoice.id_invoice` رشته، `username`، `Volume`، `time_sell`، `Service_location` | نام پلن و provider و زمان چندمنظوره، writerهای `SubscriptionInvoice`، payment delivery، sale، renewal و cleanup. | `subscriptions` و `provider_accounts` و `entitlements` جدا. تبدیل حجم/زمان فقط با واحد و شواهد. Alias و شناسه نصب‌شده scoped به binding. |
| `marzban_panel` و `product` با تنظیمات و نام قابل تغییر | مسیر `CatalogLookups` و `NameCascades`. ادغام موارد هم‌نام با policy اثبات‌شده. | `provider_targets`، `catalog_products` و نسخه محصول. quote بازه اعتبار و fingerprint دارد. نرخ و واحد نسخه‌دار. |
| `Payment_report.id` و `id_order`، checkout دارای `checkout_id` یکتا | `id_order` در گزارش index است. دانه‌بندی payment با order و delivery یکی نیست. | تبدیل report معتبر به payment، نگاشت مستند به order و allocation. موارد چندگانه/مبلغ ناقص/نتیجه نامعلوم در `reconciliation_cases`. |
| `payment_fulfillment.id_order` یکتا، `wallet_ledger.fulfillment_key` یکتا و nullable | tokenهای idempotency موجود ارزش دارند. هرگیت روش verify خود را دارد. استفاده از keyهای legacy برای جلوگیری از تحویل دوباره. | operation و inbox/outbox idempotent. انتقال معانی state بر اساس شاهد. مورد pending مالی را به شکست قطعی تبدیل نکن. |
| `sale_ledger` و `wallet_ledger` | history فروش، شارژ و refund تعیین‌کننده‌اند. گزارش‌های مختلف ممکن است یک اثر را دوبار نمایش دهند. | `journal_entries` و `postings` اگر evidence کافی است. افتتاحیه بدهی کیف درآمد نیست. جمع در هر ارز/tenant متوازن. |
| `manualsell` و ستون/رابطه‌های invoice و دفتر اشخاص V1 | هویت شخص، مالک و بدهکار تاریخی متفاوتند. `ManualSalesPeopleMigration` شاهد مفید برای موردهای unresolved. | Person/customer مستقل از Telegram. اصل بدهکار روی order ثابت، مالک جدید در membership یا ownership_history. دریافت دستی به payment و allocation و ابطال جبرانی. |
| `service_other`، رزرو تمدید و `cancel_service` | حجم/زمان از چند مسیر می‌آید. refund از دانه‌بندی entitlement قدیمی همیشه قابل تعیین نیست. | entitlementهای قابل اثبات از history. case برای وضعیت نامعلوم. هیچ refund خودکار بدون policy نسخه‌دار. |
| `botsaz`، `Requestagent`، `affiliates` و تنظیمات bot | تکثیر کانال، alias و الگوهای متفاوت فروش و پورسانت. | tenant/domain/bot و قرارداد، مالک رسمی فروش و ریسک refund باید مصوب شود. پیش‌فرض tenant اصلی با context صریح. |
| `topicid`، support records، delivery logs و config | اطلاعات تماس و اسرار provider، retention و ownership متفاوت. | thread/ticket، رویداد و عملیات؛ ارجاع به secret manager، گزارش داده واقعی به صورت aggregate. |

## روابط هدف برای اولین گردش

```mermaid
erDiagram
  tenant ||--o{ customer : scopes
  tenant ||--o{ order : scopes
  tenant ||--o{ subscription : scopes
  tenant ||--o{ provider_account : scopes
  identity ||--o{ identity_method : authenticates
  identity o|--o{ customer : associates
  customer ||--o{ subscription : owns_now
  customer ||--o{ order : owes_historically
  subscription ||--o{ ownership_history : records
  provider_account ||--o| subscription : binds
  catalog_product ||--o{ product_version : versions
  product_version ||--o{ quote : priced_for
  order ||--|{ order_item : contains
  quote o|--o| order_item : freezes
  subscription o|--o{ order_item : targets
  order_item ||--o{ entitlement : grants
  order_item ||--o{ fulfillment_operation : records
  order ||--o{ payment_allocation : settles
  payment ||--o{ payment_allocation : allocates
  journal_entry ||--|{ posting : balances
  financial_account ||--o{ posting : receives
  order_item ||--o{ refund : reverses
  fulfillment_operation ||--o{ reconciliation_case : investigates
```

- FK شامل tenant واحد برای جدول‌های تجاری. provider_account دارای unique روی `(tenant_id, provider_binding_id, remote_id)` با guard مالکیت سراسری binding در adapter. با دو فروشگاه نباید یک حساب remote به دو اشتراک متعارض وصل شود. identity methods کلید یکتا با نوع/issuer و canonical identifier.
- Money ذخیره عدد صحیح در واحد مصوب؛ قیمت درگاه با واحد اعلام‌شده validate و تبدیل می‌شود. در نمونه فقط تومان نمایشی است. زمان UTC و نوع timestamp مشخص، بایت داخلی، شمارنده و نرخ Decimal. انتخاب ریال/تومان و GB/GiB هنوز تصمیم مالک است.
- مبلغ و scope در quote ثابت؛ کلید idempotency از actor/tenant/operation و شناسه درخواست. verify + payment/allocation + outbox در تراکنش، call Rebecca بیرون قفل SQL. Timeout پس از ارسال به reconciliation می‌رود. تثبیت با read با شناسه پایدار و evidence before/after. تغییر نام ID و تاریخچه پول را جابجا نمی‌کند.
- منبع مانده سفارش `billed - applied allocations + reversals` با محدودیت‌های policy. گزارش پولی بدون هزینه مستند باید unknown نشان دهد. مانده افتتاحیه با حساب counterpart صریح و ثبت تاریخ cutover.
- در R1 پیاده‌سازی فقط ستون و رابطه لازم برای داده دستی را می‌سازد. اتصال از مسیر use case مشترک باید با یک writer اقتصادی و مسیر بازگشت قابل آزمون باشد. سطرهای قدیمی با mapping یکتای `(legacy_source, legacy_id)` و evidence خواندنی باقی می‌مانند.

برای آغاز R2، نمونهٔ `identity_method` در شِمای آزمایشی یک روش وب را با کلید `(type, issuer, external_id)` به `user.id` موجود پیوند می‌دهد. شناسه‌های شخص در پروندهٔ فروش دستی و روابط بدهکار و مالک در مدل خودشان باقی می‌مانند. [قرارداد، مسیر فعلی و آزمون](CUSTOMER-IDENTITY.md)

## تمرین مهاجرت و بازگشت

۱. از copy ایزوله metadata schema، counts، مجموع exact per source، یتیم‌ها، مانده/قیمت/پرداخت، مالک و شناسه remote، رزرو و lifecycle استخراج کن. از چاپ داده خام و credential پرهیز کن. metadata fresh bootstrap در [catalog](schema/) به تطبیق snapshot کمک می‌کند.

۲. Expand با migrations شماره‌دار و checksum. Backfill کوچک، idempotent و resumable با کلید legacy و جدول وضعیت. ambiguous → review؛ نگه داشتن بدون مالک ممکن است. منبع پولی را قبل از انتخاب writer نشانه‌گذاری کن.

۳. اعتبارسنجی سطری و aggregate. صفر اختلاف حل‌نشده برای رکوردهای مالی/مالکیت دامنه rollout. آزمون restart در وسط backfill، همان snapshot دوباره، حساب‌های username بازیافتی و PHP runtime/DB ماتریس.

۴. writerهای مؤثر را drain و وضعیت را ثبت کن. لایه خواندن سایه می‌تواند بدون تغییر داده محاسبه را مقایسه کند. write switch با feature flag و idempotency مشترک. rollback کد با سازگاری schema ادامه دارد و پرداخت پس از cutover با تطبیق و journal به مسیر مرجع برمی‌گردد. restore جدا برای disaster recovery آزمایش می‌شود.

۵. Contract/حذف جدول یا writer تنها پس از parity، رفتار نصب‌شده، پذیرش مالک و policy retention. تمرین restore باید trigger/event، مسیر برگشت و RTO/RPO واقعی را اندازه بگیرد.
