# PLAT-001 — مرز هویت، فروشگاه و نمایندگی

| مشخصات | مقدار |
| --- | --- |
| وضعیت | پیشنهاد A3 برای تصمیم مالک و یکپارچه‌سازی A5 |
| مبنای سورس | `da20982f5d3b1ef9296441eed9fa3351a07eb73c` در `integration/next` |
| تحویل | فقط همین ADR در `agent/a3/PLAT-001`. پذیرش معماری و مجوز اجرا نیازمند تصمیم جداگانه است. |
| دامنه | resolve مرز، هویت و نشست، مالکیت مشتری، نمایندگی، رجیستری بات، دامنه و تحویل خصوصی |
| ورودی | [کارت PLAT-001](../tasks/PLAT-001.md)، [PLAT-000](../handoffs/PLAT-000.md)، [CORE-000](../handoffs/CORE-000.md)، [REL-000](../handoffs/REL-000.md)، [EXP-000](../handoffs/EXP-000.md) |

## شواهد مبنا و مسئله

شاهدهای جدول از سورس همین مبنا هستند. مقایسهٔ Git با مبنای ممیزی `21ffd5ed5fd8f0050992a02fed97a11559ed8911` در `src/`، `app/`، `panel/`، `vpnbot/`، `lib/`، `table.php` و `payment/` تغییر نشان نداد. پیامدها استنباط طراحی‌اند. گزینه‌ها، قراردادها و آستانه‌های بعدی پیشنهادند.

| مشاهده در مبنا | پیامد برای تصمیم |
| --- | --- |
| در قالب بات فرزند، ماندهٔ مشتری از فایل محلی خوانده می‌شود و `user.bottype` کاربر مشترک هنگام مراجعه تغییر می‌کند. فهرست اشتراک با `bottype` محدود است و جزئیات همان قید را ندارد. مسیر اصلی هم برای lookup مالک از شناسهٔ کاربر و در برخی موارد username/پنل استفاده می‌کند. [بات فرزند](../../../vpnbot/Default/index.php#L193-L242) · [فهرست](../../../vpnbot/Default/index.php#L308-L329) · [جزئیات](../../../vpnbot/Default/index.php#L1544-L1565) · [lookup اشتراک](../../../src/Services/Subscriptions/SubscriptionInvoice.php#L28-L66) | افزودن یک façade به مدل فعلی، مالکیت تاریخی پایدار یا مرز مالی را تضمین نمی‌کند. مشتری محلی، scope اجباری در همهٔ لایه‌ها و provenance مهاجرت لازم‌اند. |
| Mini App امضا و زمان دادهٔ Telegram را بررسی می‌کند. bearer تصادفی با hash و انقضا به کاربر مقید است. کلاینت دادهٔ Telegram را در localStorage نگه می‌دارد و 401 و 403 هر دو می‌توانند احراز مجدد و ارسال دوباره را فعال کنند. پنل برای نقش/صفحه و اعتبار نشست کنترل جدا دارد. [امضا](../../../src/Api/Runtime/Auth.php#L47-L77) · [نشست](../../../src/Api/Runtime/Auth.php#L240-L274) · [نگهداری داده](../../../app/assets/v1.3.5/telegram.js#L70-L124) · [retry](../../../app/assets/v1.3.5/api.js#L250-L264) · [پنل](../../../src/Admin/Web/Support/PanelAccess.php#L23-L79) | حضور یک کاربر در چند کانال اعتبار نشست یا اختیار مشترک ایجاد نمی‌کند. مرز store و audience، پاسخ مرحلهٔ احراز و قرارداد retry باید صریح باشند. |
| lookup اولیهٔ thread کاربر را کنترل می‌کند و مرحلهٔ بعد از Tracking تنها استفاده می‌کند. grant کنونی config روی کاربر و زمان است و اشتراک بعداً انتخاب می‌شود. کلید Redis به میزبان و نام DB وابسته است. [تیکت](../../../src/Api/Handlers/TicketsHandler.php#L123-L149) · [پیوست](../../../src/Api/Handlers/TicketsHandler.php#L401-L446) · [دانلود](../../../src/Api/Handlers/ConfigFileHandler.php#L11-L67) · [کش](../../../src/Core/Cache/RedisCache.php#L28-L59) | در محیط مشترک، تمام joinها و آثار ثانویه به scope همان شیء نیاز دارند. کلید cache و URL فایل نمی‌توانند به‌تنهایی مجوز بدهند. |
| فعال‌سازی بات کپی، تنظیم توکن و ثبت webhook را پیش از درج رجیستری انجام می‌دهد. dedup اصلی صرفاً `update_id` را در یک DB به‌کار می‌برد. [provision و حذف](../../../src/Api/Management/AgentBotManagement.php#L35-L140) · [dedup](../../../src/Telegram/Runtime/WebhookDelivery.php#L12-L43) | جداسازی نسخه از پیکربندی بات و پذیرش پایدار قبل از ACK، drift و عملیات نیمه‌کاره را کاهش می‌دهند. |
| انقضای نماینده نقش کاربر را عوض می‌کند. سقف‌های اعتبار و مانده در مدل فعلی به نقش و snapshot جدا تکیه دارند. انتقال اشتراک مالک جاری invoice را تغییر می‌دهد. [انقضا](../../../src/Cron/Jobs/ExpireagentJob.php#L25-L53) · [اعتبار](../../../src/Wallet/Balance/ResellerCredit.php#L17-L64) · [انتقال](../../../src/Services/Subscriptions/SubscriptionTransfer.php#L175-L213) | چرخهٔ فروش، اعتبار تجاری، دسترسی به سرویس و انتقال مالکیت به قراردادهای جدا و تاریخچهٔ صریح نیاز دارند. |
| callback و browser return در Plisio از host نصب مشتق می‌شوند. صفحهٔ return پیام و deep link نصب را می‌سازد. دریافت وضعیت، سفارش و کاربر را بررسی می‌کند. [URLها](../../../src/Payments/Gateways/Plisio/Client.php#L18-L46) · [بازگشت](../../../payment/plisio_return.php#L7-L54) · [وضعیت](../../../src/Api/Handlers/PaymentStatusHandler.php#L291-L309) | پس از تغییر DNS/TLS، تعلیق فروش یا فقدان Telegram، پیگیری سفارش به origin پایدار و کنترل مالکیت نیاز دارد. |

[CORE-000](../handoffs/CORE-000.md) لزوم writer واحد، مبلغ دقیق، انتساب مالی تاریخی و عدم قطعیت provider را ثبت کرده است. [REL-000](../handoffs/REL-000.md) نتیجهٔ مبهم، محدودیت اعتبار snapshot مصرف، بازیابی و شواهد حساب خارجی را تفکیک می‌کند. [EXP-000](../handoffs/EXP-000.md) پذیرش کانال‌ها، بازیابی همان operation، cache خصوصی و رویدادهای scoped را پوشش می‌دهد.

## گزینه‌ها و توصیه

| گزینه | سود | هزینه و شرط تغییر تصمیم |
| --- | --- | --- |
| runtimeهای جدا با فایل/DB جدا برای هر بات | جداسازی عملیاتی برای برخی نصب‌ها و مهاجرت اولیهٔ محدود | drift، استقرار چندباره و گزارش/مالی بین کانال‌ها پرهزینه است. DB جدا نیز رابطهٔ تجاری، linking و انتقال را حل نمی‌کند. برای cohort خاص به‌عنوان مقصد استقرار همان runtime مشترک قابل بررسی است. |
| **monolith ماژولار با سلول دادهٔ رابطه‌ای و scope صریح** | یک writer تجاری، یک مسیر validation، rollout مستقل برای store و رابطهٔ قابل enforce با FK ترکیبی | آسیب تابع unscoped در DB مشترک جدی است. کنترل مرکزی، queryهای typed، آزمون فهرست و job/export و محدودیت blast radius لازم است. پیشنهاد آغاز با یک سلول، با routing داخلی آمادهٔ چندسلولی بر اساس tenant است. |
| سلول یا DB اختصاصی برای هر tenant از ابتدا | کاهش شعاع خرابی، restore و ظرفیت اختصاصی | هزینهٔ migration، rotation، pool و عملیات برای تعداد نامعلوم tenantها بیشتر است. فعال‌سازی برای الزام قرارداد، اقامت داده، restore جدا یا وقتی آزمون noisy-neighbor بودجهٔ مصوب را نقض کند. تعهد مالی در دو سلول نیاز به reconcile هر دو ledger دارد. |
| PostgreSQL با RLS، یا جداسازی سرویس هویت و هسته از ابتدا | RLS می‌تواند پوشش دفاعی DB را بیشتر کند. سرویس جدا امکان ظرفیت یا مرز deployment مستقل می‌دهد. | تغییر engine، dialect و مدل restore موجود یا اضافه‌شدن شکست شبکه به عملیات هسته. هر دو نیاز به آزمایش هم‌دامنهٔ پیچیدگی و عملکرد دارند. RLS نیز برای role دارای bypass و زمینهٔ worker نیازمند طراحی است. |

توصیه، شروع افزایشی روی MySQL/MariaDB با PHP فعلی، policy و repositoryهای کوچک و interface نسخه‌دار برای use case، queue و key management است. PHP-FPM یا worker بلندعمر باید همان قرارداد را به کار ببرد. تغییر framework از این ADR نتیجه نمی‌شود. برای وب، نشست opaque سمت سرور و adapterهای استاندارد Telegram و WebAuthn پیشنهاد می‌شوند. IdP به‌صورت OIDC می‌تواند احراز هویت سازمانی یا چندعاملی را بسپارد، به شرط issuer/audience ثابت، محدودیت redirect و پشتیبانی از ابطال. membership، مالکیت و scope همچنان در YASB تعیین می‌شوند. JWT مستقل و بلندعمر هزینهٔ ابطال سریع و تغییر grant را بالا می‌برد. گزینهٔ IdP، کتابخانهٔ WebAuthn نگه‌داری‌شده و سازگاری WebView در spike مصوب با REL-001/EXP-001 مقایسه شوند.

## مدل و ناورداها

| موجودیت | دامنه و رابطه |
| --- | --- |
| `Identity` و `Credential` | identity داخلی برای انسان با صفر تا چند credential. نگاشت یکتای provider و subject تأییدشده با issuer معتبر. شماره/ایمیلِ تأییدنشده و username صرفاً profile هستند. دامنهٔ یکتایی و چرخهٔ بازیافت شماره/ایمیل پیش از فعال‌سازی ورود تلفنی/ایمیلی تصویب شود. principal غیرانسانی جداگانه ثبت می‌شود. |
| `Tenant` و `Store` | tenant مرز قرارداد، عمده‌فروشی و خروجی اداری است. یک tenant چند store دارد و store دقیقاً یک tenant دارد. store مرز مشتری، سفارش خرده، برند، offer، کانال و پرداخت خرده‌فروشی است. انتقال store به tenant دیگر موضوع مهاجرت اقتصادی و تصمیم مالک است. |
| `Customer` و `Membership` | مشتری شناسهٔ پایدار محلی در store دارد، حتی اگر در حال مهاجرت هنوز به identity متصل نشده باشد. identity می‌تواند مشتری چند store باشد. برای هر identity در هر store یک ارتباط فعال عادی مجاز است. عضویت اپراتور و grantها رابطه‌ای جدا با actor، tenant، store یا محدودهٔ explicit tenant، status، revision و زمان موثر هستند. نقش خرید یا referral مجوز اپراتوری تولید نمی‌کند. |
| `BotBinding` و `DomainBinding` | هر store می‌تواند چند door و بات داشته باشد. Telegram bot ID یکتا و یک binding فعال versioned دارد. hostname تأییدشده نیز یکتا است و در هر لحظه تنها به یک store مربوط است. تغییر نام کاربری بات، توکن یا دامنه این شناسه‌ها و مالکیت مشتری را تغییر نمی‌دهد. |
| `CustomerRef` و `OwnershipHistory` | تجاری `{tenant_id, store_id, customer_id}` است. سفارش/پرداخت مالک و scope خرید را snapshot می‌کنند. اشتراک یک مالک جاری و تاریخچهٔ بازه، دلیل، actor و revision دارد. attribution خرید، معرف و commission جدا از مالک جاری هستند. تغییر مالک اشتراک به فرمان مجاز با ثبت تاریخچه نیاز دارد. |
| `ProviderAccountRef` | در YASB یک رابطه با اشتراک و instance مشخص و شناسهٔ خارجی تأییدشده دارد. اگر instance مشترک است، یکتایی طرف provider طبق قرارداد A2 بررسی شود تا همان حساب در دو tenant مستقل bind نشود. نام، مقدار ترافیک یا پاسخ مبهم برای اثبات هویت حساب کافی نیست. |

پیشنهاد شناسهٔ داخلی UUIDv7 با codec واحد و نمایش canonical رشته‌ای در API، ذخیرهٔ باینری ۱۶‌بایتی پس از سنجش MySQL/MariaDB، و ref عمومی تصادفی برای مسیرهایی که ترتیب ایجاد موضوع حریم خصوصی است. شناسه نقش مجوز ندارد. گزینهٔ BIGINT داخلی و شناسهٔ عمومی مستقل در صورت هزینهٔ ایندکس یا محدودیت migration قابل انتخاب است. اعتبار لازم شامل FK ترکیبی `(tenant_id,store_id,customer_id)`، FK والد به `(tenant_id,store_id)`، index برای lookup و support relation، قیود یکتایی روی قلمرو واقعی، و منع cascade بین مرزهاست. برای رکوردهای tenant-wide، ID فروشگاه قابل جعل یا تزریق نباشد. scope tenant-wide باید type و capability صریح داشته باشد. A1 نوع نهایی، DDL و invariants کیف/دفتر را تعیین می‌کند.

مثال پیشنهادی برای پذیرش. یک identity با provider subject یکسان در فروشگاه‌های A1 و A2 زیر tenant A و در فروشگاه B1 زیر tenant B، سه `CustomerRef` تجاری دارد. رسید A1 در A2 یا B1 قابل مشاهده نیست، حتی اگر شناسهٔ قدیمی سفارش هم‌عدد باشد. ادمین A1 امکان مشاهدهٔ A2 تنها با grant مربوط به A2 دارد. عمده‌فروشی به حساب tenant عرضه‌کننده/گیرنده ثبت می‌شود و ارتباط عرضه دسترسی به مشتریان فروشگاه طرف مقابل ایجاد نمی‌کند.

### resolve، policy و قرارداد مرز

- `TenantContext v1 {tenant_id, store_id?, channel, resolution_id, binding_revision?, request_id}` به‌صورت immutable در هر درخواست یا job ساخته شود. برای route فروشگاهی store لازم است. context tenant-wide فقط روی route و principal مجاز قابل ساخت است.
- `Principal v1 {kind, actor_id, identity_id?, session_id?, auth_strength, membership_revision?, grants}` برای anonymous، customer، staff، service و worker متمایز باشد. actor، subject، resource و scope هر عمل جدا ثبت شوند. `CustomerRef` فقط از membership/مالکیت معتبر server side ساخته شود.
- Web و PWA از host canonical در edge قابل اعتماد و binding فعال TLS resolve شوند. Mini App و Telegram از binding نسخه‌دار بات، با proof همان channel. پنل بر origin ثابت پلتفرم است. انتخاب store را از membership سرور بررسی کند و context تازه بسازد. headerهای forwarding تنها از proxyهای ثبت‌شده پذیرفته شوند. scope غایب، متناقض یا ناشناخته با حالت عمومی fail closed خاتمه یابد. یک فروشگاه شناخته‌شده در مهاجرت به‌صورت binding صریح ثبت شود.
- policy بر lookup و mutation و در worker بررسی شود. `customer.read_own`، `support.ticket.reply`، `finance.receipt.read`، `finance.receipt.review`، `store.brand.publish`، `agency.lifecycle.manage` و `ai.source.read` نمونه‌اند. grant به عمل، شیء یا کلاس، scope و نسخهٔ عضویت محدود است. دسترسی استثنایی پشتیبانی با دلیل، تایید/expiry و audit و بدون اعطای اختیار مالی باشد. هنگام mutation حساس، نسخهٔ عضویت و مالکیت در مرز commit بازبینی شود.
- Repository tenant-scoped ورودی context معتبر دارد و predicate scope را به ریشه، تمام joinها، شمارش و pagination و side effectها می‌رساند. query مشترک ادمین، نمایش رسید، seen، واکنش، export و اعلان هم همین قاعده را دارند. قابلیت گزارش پلتفرم projections جدا، حداقل‌سازی و audit دارد. DB role جدا برای migration، read/export و application دفاع تکمیلی است. حساب application اجازهٔ DDL نگیرد. ترکیب FK از ثبت رابطهٔ غلط جلوگیری می‌کند. policy application مالکیت و اجازهٔ خودِ خواندن/نوشتن را کنترل می‌کند.
- کلید cache و dedup به ترتیب namespace، tenant، store، نسخه و resource/permission لازم را بگیرند. no-context وارد namespace پیش‌فرض نشود. تصمیم حساس از رجیستری/عضویت جاری خوانده شود. cache کم‌خطر با TTL کوتاه و outbox invalidation مشروط به بودجهٔ ابطال. Cache Storage و CDN فقط دادهٔ عمومی allowlist‌شدهٔ `origin/store/brand_revision` را ذخیره کنند. پاسخ حساب، پرداخت، config، رسید، تیکت و preview خصوصی `no-store` باشند. job از ثبت معتبر scope و revision بگیرد، context قبلی worker در پایان آزاد شود، مجوز هنگام اجرا و پیش از تحویل دوباره سنجیده شود. خروجی export رمزنگاری‌شده و زمان‌دار با کنترل artifact در زمان تحویل.
- رویداد پایه `{version,event_id,type,tenant_id,store_id?,subject_ref,resource_ref,occurred_at,correlation_id}` با store اجباری برای مورد فروشگاهی. bot/binding در envelope عملیاتی بماند. CRM مشتری محلی و purpose/consent را می‌بیند. worker پیش از push نیز origin، store، مالک نصب مرورگر و مجوز/رضایت جاری را بازبینی کند. راز، credential و PII در telemetry تحلیلی جایی ندارند.

## احراز هویت، linking و بازیابی

1. **وب و PWA.** web store با HTTPS و host تأییدشده شروع می‌شود. نشست opaque با hash سمت سرور و cookie host-only، Secure، HttpOnly و SameSite سازگار با مسیر پرداخت. writeها CSRF و Origin مصوب دارند. پورتال staff روی origin جداست و نشست و audience مشتری را قبول نمی‌کند. origin ثابت برای WebAuthn با بررسی rpId/origin و user verification. برای custom domain، جریان top-level با code کوتاه‌عمر، یک‌بارمصرف و مقید به client، مقصد تأییدشده، state و verifier؛ نشست روی همان host مقصد صادر شود. email/phone با challenge، پاسخ عمومی ضد enumeration، cooldown/attempt limit سمت سرور برای subject، مقصد و مبدأ، و delivery جدا. اثبات مالکیت تماس Telegram فقط در محدودهٔ همان proof استفاده شود.
2. **Telegram و Mini App.** envelope ingress برای بات از binding و credential اختصاصی و ثبت پایدار می‌آید. برای Mini App، اول binding معتبر bot/store، سپس اعتبارسنجی امضا با credential همان بات، شکل داده و تازگی. مصرف اتمیک challenge و proof در scope بات بررسی شود تا همان launch معتبر با challenge تازه قابل تبادل مجدد نباشد. digest نگه‌داری‌شده فقط برای پنجرهٔ replay باشد. تعیین audience قبل از صدور. دادهٔ امضاشده پس از exchange در ذخیرهٔ پایدار مرورگر باقی نماند و `initDataUnsafe` صرفاً دادهٔ نمایشی است. cookie host-only اگر در WebView قابل اتکا باشد؛ در غیر این صورت bearer کوتاه‌عمر در حافظه و refresh قابل ابطال و محدود به bot/store/audience، با آزمون WebView و بازکردن مجدد. هیچ راز ورود از URL یا analytics عبور نکند.
3. **چرخهٔ نشست.** سرور جلسه را به identity، membership revision، channel، audience و store مقید کند. token initialization، rotation و revoke در تراکنش و پاسخ بدون کش انجام شود. برای refresh هم‌زمان، یک نتیجهٔ معتبر یا re-open کنترل‌شده؛ refresh قدیمی نباید نشست تازهٔ context دیگر ایجاد کند. گم‌شدن پاسخ با رفتار نسخه‌دار و fixture هماهنگ شود تا retry مشروع به ابطال بی‌دلیل همهٔ نشست‌ها منجر نشود. تغییر credential، رخداد امنیتی، لغو role و unlink، مسیر ابطال فردی/سراسری و audit داشته باشند. پیشنهاد شروع برای staff، idle سی دقیقه و absolute هشت ساعت، و برای reauth عملیات حساس، freshness جدا و قابل تنظیم در محدودهٔ مصوب. عمر Mini App، replay window و حفاظت client با A2/A4 تعیین شود.
4. **پیوند و انتقال.** linking با intent سمت سرور، binding دو credential و مقصد، challenge کوتاه‌عمر، proof تازهٔ هر دو، پیش‌نمایش هویت ماسک‌شده، تأیید صریح و مصرف اتمیک انجام شود. password/OTP/Passkey یا Telegram proof از proofهای مصوب باشد. پس از پیوند، نشست‌های متاثر ابطال و اخطار امنیتی ثبت شود. برخورد دو هویت موجود با دارایی به بررسی دستی می‌رود. CustomerRef و مانده، سفارش، referral و entitlement در linking ثابت می‌مانند. انتقال به workflow مستقل A1/A3 با مجوز هر دو طرف یا تصمیم مستند مالک، state transition، جبران و تاریخچه نیاز دارد. نام کاربری یا شمارهٔ یکسان دلیل انتقال نیست.
5. **پاسخ و تجربهٔ کاربر.** `StorePublic {store_id,brand_revision,locale,direction,capabilities}` از binding معتبر و `SessionView {store_id,customer_id?,actor_kind,permissions,auth_strength,session_state,context_version}` با `no-store` عرضه شوند. 401 با machine code برای missing/expired/revoked، فقط expired قابل بازیابی به refresh محدود می‌رود. 403 با `PERMISSION_DENIED`، `SALES_SUSPENDED` یا `STEP_UP_REQUIRED`؛ step-up تعامل صریح با intent نسخه‌دار است. 404 بیرونی یکسان برای شیء غایب یا بیرون scope، 409 برای conflict نسخه/linking، و 429 با `Retry-After`. پیام UI از message key و next action معتبر ساخته شود. context switch در سرور authorize شود و state، درخواست درپرواز، پاسخ دیررس، session قدیمی و Push قبلی طبق policy همان context باطل یا حذف شوند.
6. **تحویل و reauth.** grant دانلود فقط پس از احراز و مجوز resource صادر شود و به actor، tenant/store، subscription، operation و variant، expiry و revision مقید باشد. grant opaque با hash، محدود به مقصد تحویل مجاز و در صورت نیاز مقصد بومی؛ recheck policy در دریافت، no-store و redaction، بدون fallback به session bearer در URL. رسید/کانفیگ و دادهٔ حساس offline cache نشوند. کار STAFF در بررسی رسید به permission جدا و در صورت نیاز step-up وابسته باشد. 401/403 خودکار mutation را تکرار نمی‌کنند. پیگیری سفارش/انتقال فقط با ref به وضعیت سمت سرور همان scope باز می‌گردد. retry مجاز A1 روی همان operation و کلید، همراه reconcile پیش از retry در نتیجهٔ نامعلوم.

```mermaid
sequenceDiagram
    participant UI as Web or Mini App
    participant R as Binding resolver
    participant I as Identity and session
    participant P as Policy and use case
    UI->>R: resolve verified host or bot channel
    R-->>UI: public store context or generic refusal
    UI->>I: fresh proof with bound intent
    I->>R: recheck active binding revision
    I-->>UI: scoped session and SessionView
    UI->>P: action, session and resource selector
    P->>I: verify context and membership revision
    alt Fresh step-up required
        P-->>UI: 403 with scoped step-up intent
        UI->>I: explicit reauthentication
    else Valid scoped authorization
        P-->>UI: authorized response or current operation status
    end
```

## رجیستری، دامنه و نمایندگی

**Bot Registry و delivery.** یک artifact انتشار و runtime مشترک جریان webhook و routing را می‌گرداند. رجیستری از `bot_id` پایدار، Telegram bot ID یکتا، store، binding revision و health/operation status تشکیل شود. مالک مجاز store token را پس از step-up معرفی می‌کند. کنترل getMe، اثبات اختیار credential برای تنظیم webhook، و تطبیق owner approval پیش از outbox؛ label انسانی به‌تنهایی دلیل مالکیت نیست. token و webhook secret مستقل در vault/KMS یا envelope encryption با key ID، RBAC زیرساختی، rotation و audit. backend capability resolve محدود به credential لازم داشته باشد. تست با placeholder مصنوعی انجام شود. provisioning idempotent است: ثبت intent و ظرفیت در DB، ثبت webhook به‌صورت کار نسخه‌دار، بررسی نتیجهٔ remote، سپس فعال‌سازی. در نتیجهٔ نامعلوم، reconcile از A2 و مسیر بازگشت. delivery با route key غیرمحرمانه و header مستقل، سپس inbox پایدار یکتای `(bot_id,update_id)` و ACK بعد از commit. worker binding version را بازاعتبارسنجی می‌کند؛ پیام پذیرفته‌شدهٔ نسخهٔ قدیمی در همان scope drain یا قرنطینه شود. job قدیمی را به store جدید منتقل نکنید. lease حق ثبت نتیجهٔ محلی را می‌بندد. ایمنی اثر خارجی به idempotency یا شاهد provider طبق قرارداد A2/A1 وابسته است.

**دامنه و بازگشت پرداخت.** hostname canonical از DNS/IDNA و قیود routing استخراج و claim یکتا می‌شود. proof DNS زمان‌دار با recheck، TLS فعال و edge mapping اتمیک شرط فعال‌سازی‌اند. lifecycle نگه‌دارندهٔ review، renewal، suspend و release با tombstone برای جلوگیری از claim تصادفی است. CORS و redirect، cookie scope، cache/PWA/Push، SSR و metadata عمومی همه از binding عملیاتی نسخه‌دار مشتق شوند. هنگام rebind، کوکی یا grant قدیمی برای context جدید معتبر نباشد. preview draft روی origin مدیریت، زمان‌دار و scoped. callback امضاشدهٔ provider روی ingress پایدار A1/A2 بماند. browser return روی origin پایدار با ref opaque و پس از login و policy، همان order و store را بازیابی کند. وضعیت پرداخت از API A1؛ return client اثر مالی ندارد. origin بازیابی پیشاپیش در جریان سفارش معلوم باشد زیرا خرابی TLS می‌تواند پیش از رسیدن به برنامه رخ دهد. مشتری واجدشرایط در تعلیق فروش یا نبود Telegram، مشاهدهٔ اشتراک، تحویل پیکربندی و پشتیبانی را روی origin تأییدشده ادامه دهد.

**مدل نمایندگی.** قرارداد `AgencyAgreement` بین tenantهای عرضه و خرید با نسخه، وضعیت و زمان effective تعریف شود. scope خرده‌فروشی هر store، حساب تأمین یا وصول tenant و درآمد/پورسانت سه حوزه‌اند. عرضه می‌تواند bytes، stock/count محصول، یا commission-only با نرخ snapshot باشد. reservation و مصرف دقیق bytes یا count، و اعتبار پولی و exposure بدهی واحدهای مجزا دارند. proposal فعلی برای A1، `AuthorizeWholesale(agreement, supply_revision, order_ref, qty_or_amount, idempotency_key)` و سپس capture/release از journal است. پول از API دقیق A1، تراکنش دوطرفهٔ حساب clearing در مرز هر دفتر و correlation برای reconcile. referral و attribution با customer ownership یا دسترسی به سفارش یکی نشوند. سلسله‌مراتب قرارداد در صورت تایید مالک بدون چرخه و بدون وراثت ضمنی مجوز باشد. چرخهٔ فروش بر اساس `requested/active/grace/suspended/terminated` مستقل از bot و domain و state اشتراک است. درخواست فروش جدید/ساخت بات با policy فروش محدود شود. دسترسی به سرویس از entitlement جاری و role کاربر می‌آید. سیاست تمدید در grace، پایان نمایندگی، سفارش درحال اجرا، وصول و write-off باز است.

```mermaid
stateDiagram-v2
    state "Bot binding" as Bot {
        [*] --> Pending
        Pending --> Provisioning
        Provisioning --> Active
        Provisioning --> Reconcile
        Reconcile --> Active
        Reconcile --> Disabled
        Active --> Draining
        Draining --> Disabled
    }
    state "Verified domain" as Domain {
        [*] --> Claimed
        Claimed --> ProofVerified
        ProofVerified --> TLSActive
        TLSActive --> Suspended
        Suspended --> TLSActive: fresh proof and certificate
        Suspended --> Released
    }
    state "Agency sale standing" as Agency {
        [*] --> Requested
        Requested --> Selling
        Selling --> Grace
        Grace --> Selling
        Grace --> SaleSuspended
        SaleSuspended --> Selling
        SaleSuspended --> Terminated
    }
```

## تهدیدها و کنترل‌ها

| تهدید و دارایی | کنترل پیشنهادی و معیار آزمون |
| --- | --- |
| اختلاط tenant/store در lookup، query و role | context اجباری و predicate مشترک برای ریشه و وابسته‌ها، composite FK، scope cache/worker، revision عضویت، رد 404 یکسان برای شیء غایب یا بیرون scope، صفر رکورد یا اثر غیرمجاز. UI پنهان‌سازی قابلیت را از سرور می‌خواند. |
| replay و state قدیمی در WebView یا تب هم‌زمان | challenge یک‌بارمصرف و bound، rotation و freshness، پاک‌سازی context در تب و recheck سمت سرور. پوشش SDK ناموجود، برگشت پرداخت، احراز تازه، logout، نقش لغوشده و تحویل دیررس. هیچ ارسال مالی جدید به خاطر 403 یا refresh ناشی از آن. |
| جابه‌جایی credential، حساب مشترک، تعارض هویت و impersonation | proof دو طرف، step-up، audit و revoke، review انسانی تعارض، سیاست بازیابی و محافظت در برابر recycling شماره. هیچ تغییر wallet، سفارش یا اشتراک در linking. |
| از دست رفتن secret بات/وبهوک یا تغییر binding | KMS/secret reference، redaction، ابزار rotation دوره‌ای و رخداد فوری، حذف همهٔ مسیرهای token از شناسه و فایل، fail closed برای revision نامعتبر، recheck دسترسی در job و restore. توکن یا URL خصوصی در لاگ، گزارش و fixture قرار نگیرد. |
| claim دامنه، forwarding نامعتبر و محتوای ذخیره‌شده | DNS/TLS و host registry trusted، purge نسخه، cookie host-only، cache/public scope، deny مقصد غیرمجاز، دامنهٔ جدا برای پنل و origin بازیابی پایدار. دامنهٔ آزادشده، اشتراک هم‌نام و URL فایل قدیمی دسترسی ندهند. |
| اثر مالی یا جهش provider دوباره، worker دیررس یا نتیجهٔ مبهم | intent/operation پایدار با tenant/store/account و binding revision، journal، idempotency کلید و digest، recheck owner و نسخه، writer واحد A1، شاهد مستقل A2. outcome نامعلوم در صف reconcile/manual review باقی بماند. |
| PII در export، اعلان و CRM یا بازیابی دادهٔ پاک‌شده | حداقل‌سازی، consent purpose/channel، تاریخچهٔ ابطال، لینک مجاز با reauth، export رمز شده و مدت‌دار، policy نگه‌داری و tombstone پس از restore؛ ledger تاریخی تابع policy A1 و مالک. |

### هزینه و معیار کارایی

اول در DB از indexهای `(tenant,store,owner,status?,sort,id)` متناسب با شکل query و cursor پایدار استفاده شود. ترتیب pagination و tie-break قطعی باشند. مرز store و customer در primary/foreign keyهای ترکیبی ظرفیت و اندازهٔ index را افزایش می‌دهد. سنجش byte، write amplification و latency برای UUIDv7 و BIGINT لازم است. metadata اثبات‌شدهٔ binding قابلیت cache کوتاه دارد، با purge بر revision. مجوز mutation از cache دیرهنگام مستقل است. worker و tenantهای پرمصرف quota، pool limit و queue fairness داشته باشند. مسیر cached سلامت/PWA معامله را با تصمیم stale ادامه ندهد.

برای pilot پیشنهاد می‌شود p95 و p99 resolver/authorization، cache miss، rows examined، نسبت query، QPS ثابت، تأخیر queue و writer contention با baseline همان محیط ثبت شوند. آستانهٔ پیشنهادی p95 هزینهٔ افزودهٔ resolver و policy برای مسیر آنلاین فهرست حداکثر ۱۰ms در محیط آزمایشی ثابت یا بودجهٔ مصوب A2، صفر full scan وابسته به tenantهای دیگر در مسیر فهرست عادی، و صفر افزایش write اقتصادی در replay است. این اعداد هدف‌اند. آستانهٔ noisy-neighbor، وابستگی به KMS/DB، هزینهٔ restore و revoke latency با نمونهٔ بار cold/warm، batch و اندازهٔ بردار DB سنجیده شود؛ جداسازی فیزیکی در صورت نقض بودجه یا الزام قراردادی دوباره انتخاب شود.

## مهاجرت و بازگشت

| گام | نگاشت و شرط عبور |
| --- | --- |
| Expand | runner نسخه‌دار با checksum و postcondition از CORE-001/REL-001 پس از تصویب. ساخت افزایشی کلیدها و نگاشت `installation + legacy_table + legacy_pk → target_ref` با revision و provenance. inventory read-only شامل فایل‌های بات، URL/webhook، DB rows و snapshot محدود برای reconcile. runner، bot setup و عملیات schema بیرونی جدا باشند. |
| Backfill | نصب اصلی به tenant/store مصوب. `botsaz.id` و شناسهٔ Telegram bot تأییدشده برای store binding. `user.id` کاندید credential همان issuer و هویت در نصب است؛ `user.bottype` متغیر شاهد مالکیت تاریخی قطعی نیست. invoice/payment از provenance سفارش و payment allocation، شناسهٔ بات معتبر و شواهد قابل تطبیق به CustomerRef. markup نام، شناسهٔ provider و username فقط hint. `service_other` با پیوند قطعی به اشتراک و تاریخچه نگاشت شود. دفتر خردهٔ JSON و ماندهٔ DB از هم تفکیک و به حساب‌های مصوب A1 نسبت داده شوند. `admin_ids` بات و نقش نصب فقط seed بررسی membership با مالک تاییدشده‌اند. branding و provider binding در store متناظر منتقل شوند. tokenهای قدیمی در محیط محدود و حداقل برای match و rotation استفاده شوند. |
| Quarantine | رکورد فاقد bot، تعارض فایل/DB، سفارش بی‌مالک، داشتن دو نام/پنل، scope پول نامشخص یا reuse شناسه به صف بررسی دارای reason و evidence pointer بروند. رکورد غیرقطعی وارد دفتر، CRM، صادرات یا فروشگاه پیش‌فرض نشود. مشتری معتبر می‌تواند از مسیر پشتیبانی محدود و بررسی مستند دنبال شود. خریدهای گذشته به store مشاهده‌شده در تاریخ خرید نسبت داده شوند. انتقال جاری entitlement با تاریخچهٔ جدا، مالک پرداخت اصلی را بازنویسی نکند. |
| Validate | FK و یکتایی و ownership در counters و shadow reads بدون side effect. به تفکیک tenant/store/ارز ماندهٔ افتتاحیه، allocation، بدهی، تعداد سفارش و گزارش‌ها reconcile شوند. معناهای قدیمی اعتبار `inherit / off / finite / unlimited` از حالت عدد/خالی/پیش‌فرض شناخته‌شده طبق A1 نگاشت شوند و ماندهٔ نقدی از exposure جدا بماند. ماندهٔ افتتاحیه درآمد محسوب نشود. اختلاف توضیح‌نداده‌شده، مالکیت مبهم قابل نمایش یا FK یتیم، cutover cohort را متوقف کند. |
| Switch | pilot با allowlist tenant/store. معرفی reader سازگار و تغییر مرحله‌ای bootstrap، session cutoff، webhook rotation و رفتار بازگشت درگاه. پیش از بازکردن writer جدید، ورودی cohort drain و سفارش‌های باز و inbox/outbox reconcile شوند. writer واحد مالی و یک binding فعال در هر لحظه. دامنهٔ پایدار برای orderهای قبلی تا پایان پنجرهٔ مصوب حفظ شود. |
| Contract | پس از پایش، صفر مغایرت، restore آزمایشی و تایید مالک، حذف copied runtime و token-valued markers با task جدا. نگهداری تاریخچه، محدودیت export، rotation و retention backup. کسب تایید برای حذف فایل یا دادهٔ نهایی. |

```mermaid
flowchart LR
    E[Expand with compatibility] --> B[Backfill with provenance]
    B --> V[Validate scope and reconcile]
    V -->|Ambiguous cohort| Q[Quarantine and resolve]
    Q --> V
    V -->|Approved cohort| S[Drain and switch the single writer]
    S --> O[Observe and rehearse restore]
    O --> C[Contract after approval]
    S -->|Regression| R[Pause writes and reconcile]
    R --> V
```

**بازگشت عملیاتی.** قبل از Switch، flag خواندن یا binding سازگار برگردد. پس از Switch، write cohort متوقف و receipt، journal، outbox و remote outcome reconcile شوند. اعادهٔ مسیر legacy پس از نخستین write جدید به projection معتبر، بازیابی آزمایش‌شده و حفظ شناسه و کلید idempotency نیاز دارد. اگر سازگاری writer قدیمی اثبات نشده، مسیر محافظه‌کارانه توقف فروش cohort و ادامهٔ دسترسی به اشتراک معتبر و سپس اصلاح رو‌به‌جلو است. restore snapshot قدیمی روی تراکنش‌های تازه نباید باعث از دست‌رفتن تاریخچه یا بازگشت اعتبارهای ابطال‌شده شود. A2 بازیابی، امضای backup و آزمون rehydrate/secret revocation را تعریف می‌کند. بازگردانی این ADR پس از ادغام، revert همان commit مستند است.

## آزمون‌های آینده برای پذیرش قرارداد

fixture استاندارد شامل دو tenant، دو store در tenant اول و یک store در tenant دوم، دو bot، دو host به همراه origin بازیابی، چند actor در هر role، شناسهٔ خارجی و شناسهٔ قدیمی هم‌عدد و resourceهای مرتبط است. هر تست در چهار کانال تا حد قابلیت همان کانال و در worker/CLI نیز اجرا شود.

| پوشش | assertion |
| --- | --- |
| جداسازی داده و نقش | list/detail/search/export و mutation تیکت، اشتراک، رسید و پرداخت فقط در scope مجاز. provenance صحیح برای owner و staff. access token، انتخاب store و ایجاد job در context متناقض یا غایب رد شوند. 404 بیرونی یکسان. صفر اثر side effect به‌روزرسانی seen، push و export. کوئری و کنترل authorization پس از حذف membership و rotation کلید. |
| login/linking/download | Telegram proof معتبر با bot خودش، دادهٔ منقضی یا context ناسازگار، exchange هم‌زمان یک‌بار مصرف، اثبات دو credential و تعارض، لغو/expire و step-up. تغییر هویت مالکیت اقتصادی را عوض نکند. grant فایل فقط برای subscription و variant و actor همان scope، پس از revoke یا expiry نامعتبر. Back/Offline در origin مشترک هیچ دادهٔ خصوصی قبلی نشان ندهد. |
| registry و دامنه | lifecycle bot و DNS/TLS، رقابت ظرفیت و ثبت مجدد، update ID هم‌عدد در بات‌های مختلف و تکرار در همان بات، توقف پس از crash پیش/پس از ACK، نتیجهٔ نامعلوم ثبت webhook. تغییر دامنه و حذف یا rebind توکن و cache قدیمی را بی‌اعتبار کند. درخواست host ناشناخته عمومی بماند. |
| مالی و وضعیت فروش | دو رزرو هم‌زمان و capture/release یکتا، اختلاف limit و role، برگشت unknown پس از timeout و worker قدیمی. منع فروش جدید و تداوم مشاهدهٔ entitlement معتبر. لینک بازگشت همان سفارش از origin پایدار در نبود Telegram یا خرابی TLS و بدون تغییر وضعیت اقتصادی مرورگر. callback تکرارشده یک اثر مالی یا نیاز بررسی مستند. |
| migration و restore | fresh و upgrade در MySQL/MariaDB مصوب با SQL mode واقعی و fixture قدیمی چندباته، restart در هر checkpoint، صفر اختلاف توضیح‌نداده‌شدهٔ مالی/مالکیت، quarantine پایدار، حفظ order قدیمی، backup/restore بدون scope crossover و بازگردانی invalidation و idempotency. |
| runtime و بار | session cache، cold/warm، A noisy-neighbor در برابر B، job queue saturation و webhook replay، TTL و fencing، latency و p95/p99/rows examined و مصرف CPU/IO. DB و API contract tests، E2E کانالی و آزمون قبل/بعد یکسان با شاخص‌ها و نمونهٔ نسخه‌دار. |

## آزمایش این پیشنهاد

fixture در MariaDB 11.4.14 با InnoDB در کانتینر محلی بدون شبکه اجرا شد. جدول کوچکِ مدل پیشنهادی با شناسه‌های عددی آزمایشی و دادهٔ مصنوعی ساخته شد: ۸ tenant، ۱۶ store، ۱۶٬۰۱۶ customer و ۱۶۰٬۱۶۰ subscription. هر store ۱۰۰۰ مشتری با شناسهٔ متمایز و یک مشتری با شناسهٔ محلی `20001` دارد. هر مشتری ۱۰ subscription دارد. جدول customer دارای PK `(tenant_id,store_id,customer_id)` و رابطه با store است. جدول subscription دارای FK به همان کلید، index فهرست `(tenant_id,store_id,customer_id,created_seq,subscription_id)` و index آزمایشی `customer_id` برای اندازه‌گیری fan-out است.

| روش اجرا | نتیجهٔ واقعی |
| --- | --- |
| `docker run -d --name yasb-plat001-fixture --network none -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 mariadb:11.4`، بارگذاری fixture با `docker exec -i … mariadb -uroot` و اجرای `ANALYZE FORMAT=JSON` برای فهرست با `WHERE tenant_id=1 AND store_id=1 AND customer_id=20001 ORDER BY created_seq DESC, subscription_id DESC LIMIT 20`. | پاسخ ۱۰ ردیف، استفاده از `scoped_list`، مقدار `r_rows=10` برای table node. |
| همان فهرست آزمایشی تنها با `WHERE customer_id=20001`. | پاسخ ۲۰ ردیف با LIMIT، `r_rows=160` روی `fixture_customer_lookup`. نتیجه اندازهٔ fan-out در همین fixture است و مقایسهٔ latency نسخه‌های محصول نیست. |
| درج subscription با CustomerRef ناموجود در store دیگر یا tenant دیگر و اجرای lookup هم‌فروشگاهی برای owner اشتباه. | هر دو درج با FK و خطای 1452 رد شدند. همان شناسهٔ subscription در دو store مستقل معتبر بود. رابطهٔ مجاز برای مشتری دیگر در همان store با FK معتبر بود و قید customer در lookup، آن را از پاسخ صاحب اطلاعات حذف کرد. |

`python3 tools/coordination/test_verify_scope.py` روی مبنای تاییدشده ۱۱ آزمون را با موفقیت گذراند.

`CHROMIUM_BIN=/usr/bin/chromium NODE_PATH=/opt/codex/runtimes/codex-primary-runtime/dependencies/node/node_modules node scripts/tests/miniapp-subscriptions.cjs` روی همین مبنا موفق شد. harness با API آزمایشی، اشتراک موبایل، عمل روی سفارش دقیق، بازیابی پرداخت، انتقال پس از reload و checkout را پوشش داد.

این آزمایش صرفاً رفتار FK و fan-out را سنجیده است. DDL محصول، انتخاب نهایی UUID، p95 محیط واقعی، RLS، احراز WebAuthn، دو بات واقعی، DNS/TLS، بازیابی backup و عملیات ارائه‌دهنده در این پیشنهاد آزمون نشده‌اند. برای benchmark قابل مقایسهٔ گزینه‌های شناسه و engine به fixture هم‌دامنهٔ مورد تایید A1/A2 نیاز است.

## تصمیم‌های باز و بسته‌های پیشنهادی

| تصمیم مشترک | پیشنهاد فعلی و شرط نهایی‌سازی |
| --- | --- |
| **A1 / CORE-001 و CORE-020/030** | tenant/store/customer و ownership snapshot قرارداد ورودی هر امر اقتصادی باشد. A1 writer پولی، clearing، scope dedup، ترتیب lock و revocation/version guard را تعیین کند. deploy عمده‌فروشی بدون سیاست صریح بدهی، refund و ادامهٔ تمدید در تعلیق انجام نشود. گزینهٔ پیش‌فرض برای دادهٔ مالی مبهم quarantine و read-only reconcile است. مسئول وصول tenant قرارداد/گیرندهٔ بدهی است، طبق ledger و تصمیم مالک. fixture تراز دو مرز و عدم تغییر دارایی در linking شرط پذیرش. |
| **A2 / REL-001/010/020/030** | انتخاب vault/KMS، نرخ ابطال و retention، الگوی ACK و delivery، fencing، جست‌وجوی account و witness نتیجهٔ provider. پیشنهاد read-only reconcile پس از outcome مبهم و صف دستی در نبود شاهد معتبر. A2 باید شناسهٔ حساب را در rename، restore/clone، scope تغییرکرده و reuse نام آزمایش کند. سیاست CORS/edge HTTPS و origin بازیابی، دادهٔ خام و رازها، restore و آزمایش failover جدا پذیرفته شوند. |
| **A4 / EXP-001/010/020 و EXP-021** | سازگاری `StorePublic/SessionView` و error/step-up، طراحی logout/switch/reauth و PWA/Push، قابلیت انتخاب store، نمایش مستقل sale/entitlement و return بدون Telegram با mock سروری نسخه‌دار. برای user هم‌عدد در دو store، سناریوی back، offline و پشتیبانی از سفارش قدیمی باید پاس باشند. |
| **مالک / A5** | تصمیم provider login و passkey recovery، مقدار TTL و budget، origin بازیابی و تناوب DNS proof، تعریف استثناهای دسترسی پشتیبانی، عرضهٔ نماینده و سیاست grace/پایان قرارداد، دادهٔ نگه‌داری‌شده و تصمیم ID/سلول. تحویل ADR می‌تواند با این پرسش‌های باز ارزیابی شود. پیش‌نیاز اجرای هر بند تصمیم ثبت‌شده و scope مصوب جداست. |

پس از پذیرش ADR، پیشنهاد خردکردن PLAT-010 به schema mapping/read-only shadow و resolver/policy با dependencyهای CORE-020 و REL-020 است. PLAT-020 به session/exchange و سپس linking/recovery و تست ابطال خرد شود. PLAT-030 پس از PLAT-020 و CORE-030 به registry/delivery و سپس قرارداد و state نماینده تقسیم شود. PLAT-040 دامنه و پنل/API را بعد از PLAT-030 پوشش دهد. EXP-021 پذیرش دامنه و return را پس از EXP-020 و PLAT-040 می‌سنجد. هر بسته به issue/card، writer و مسیر بازگشتِ مصوب نیاز دارد. [نقشهٔ وابستگی](../registry.json)
