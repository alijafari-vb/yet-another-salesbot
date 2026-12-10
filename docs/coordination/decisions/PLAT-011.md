# PLAT-011 — قرارداد پیشنهادی مرجع عمومی و چرخهٔ فروشگاه

**وضعیت** پیشنهادی · **نقش** A3 · **مبنا** `d4b01c7de0da112c39c4fadd9db9cf6024a304fc` · **Head آزموده‌شده** در PR. پذیرش و اجرای قرارداد به تصمیم مالک و کارت‌های جداگانه وابسته است. [کارت](../tasks/PLAT-011.md) · [STABILIZATION-005](accepted/STABILIZATION-005.md)

## شواهد مبنا و گزینه‌ها

| مسیر فعلی | اثر بر پیشنهاد |
| --- | --- |
| پوستهٔ Mini App از `SCRIPT_NAME` مسیر API و دارایی را می‌سازد و از `shopSetting` همان نصب برند می‌خواند. اگر تنظیمات در دسترس نباشند، پیش‌فرض‌های محلی پوسته برقرارند. نسخهٔ دارایی استاتیک از نسخهٔ برنامه، mtime و مقدار reload ساخته می‌شود. [پوسته](../../../app/index.php#L7-L57) · [AppShell](../../../src/Api/Runtime/AppShell.php#L5-L10) | مسیر نصب یک سرنخ استقرار برای سازگاری است. API فعلی از آن مرجع عمومی یا نسخهٔ binding فروشگاه به دست نمی‌آورد. |
| `brand_info` از dispatcher احرازشده عبور می‌کند، داده را از تنظیمات نصب می‌خواند و `is_admin` را اضافه می‌کند. پاسخ JSON در API کنونی `no-store` است. کلاینت فروشگاه در origin از کلید ثابت `faoxima.brand` برای نمایش محلی استفاده می‌کند. [dispatcher](../../../src/Api/Runtime/MiniApp.php#L10-L33) · [برند](../../../src/Api/Handlers/BrandHandler.php#L32-L58) · [نقش](../../../src/Api/Handlers/BrandHandler.php#L111-L126) · [پاسخ](../../../src/Api/Runtime/Response.php#L75-L89) · [کلاینت](../../../app/assets/v1.3.5/brand.js#L68-L105) | مسیر موجود برای rollout سازگاری باقی می‌ماند. projection عمومی باید از ابتدا بدون دادهٔ نشست ساخته شود و کلید محلی فعلی وارد namespace جدید نشود. |
| فعال‌سازی ربات نماینده کپی تنظیمات و ثبت webhook را با درج `botsaz` ترکیب می‌کند. حذف ربات از ردیف و پوشه و webhook عبور می‌کند. ربات فرزند تنظیمات را از رکورد همان ربات می‌گیرد. [ایجاد](../../../src/Api/Management/AgentBotManagement.php#L53-L107) · [حذف](../../../src/Api/Management/AgentBotManagement.php#L111-L140) · [خواندن تنظیمات](../../../vpnbot/Default/index.php#L133-L140) | هویت عمومی فروشگاه و وضعیت انتشار آن باید مستقل از نام فعلی ربات و عملیات حذف کانال باشند. هر نگاشت legacy به شاهد و تأیید جدا نیاز دارد. |

| گزینه | هزینه و مزیت |
| --- | --- |
| مسیر نصب یا نام ربات به‌عنوان مرجع | adapter اولیه ساده است. تغییر مسیر یا نام باعث تغییر مرجع می‌شود و تمایز غیرفعال و ناشناخته به registry جدا وابسته می‌ماند. |
| شناسهٔ داخلی store به‌عنوان مرجع عمومی | نگاشت کم‌هزینه‌تر است. لینک عمومی به انتخاب storage و migration شناسه گره می‌خورد. |
| مرجع عمومی opaque با binding صریح | پیشنهاد این ADR. یک lookup یا projection اضافه لازم دارد. مرجع در تغییر برند یا تعویض binding همان فروشگاه پایدار می‌ماند و چرخهٔ انتشار مستقل از کلید داخلی قابل بررسی است. [طرح مرز](PLAT-001.md) · [برند عمومی](PLAT-009.md) |

## مرجع و چرخهٔ عمومی

پیشنهاد می‌شود `StorePublic.store_id` همان مرجع عمومی پایدار باشد. مقایسهٔ رشته دقیق است. مرجع در namespace عمومی یکتا، قابل مشاهده و فاقد اختیار دسترسی است و پس از بازنشستگی به فروشگاه دیگر تخصیص نمی‌یابد. نوع فیزیکی، طول، روش تولید و احتیاج به alias یا slug برای مالک باز است. resolver آینده به ورودیِ معتبر در همان کانال و binding جاری نگاه می‌کند و تنها پس از موفقیت `ScopeRef::storeScoped` داخلی می‌دهد. یک پارامتر، نام ربات، مسیر legacy یا مقدار نشست به‌تنهایی شاهد کافی نیست. شکل دقیق بررسی origin یا کانال و provisioning دامنه در این ADR تعیین نمی‌شود. [ScopeRef](../../../src/Core/Scope/ScopeRef.php#L11-L33) · [قرارداد ورودی](PLAT-001.md)

پیشنهاد وضعیت انتشار داخلی `draft → active ↔ inactive → retired` است. پیش‌نویس هنوز عمومی نیست. `inactive` توقف قابل بازگشت و `retired` پایان دورهٔ استفاده از مرجع است. فعال‌کردن دوباره نیازمند binding معتبر، snapshot منتشرشده و revision تازه است. تغییر تجاری مانند تعلیق فروش نماینده، وضعیت خرید، دسترسی به سفارش قبلی و لغو نشست تصمیم‌های مستقل‌اند. پیشنهاد زیر تنها رفتار مسیر فرادادهٔ عمومی را تعیین می‌کند.

| نتیجهٔ resolver | قاعدهٔ پیشنهادی | پاسخ عمومی |
| --- | --- | --- |
| `active` | binding معتبر با scope فروشگاه و مرجع درخواست‌شده سازگار است. | ۲۰۰ با projection فعلی PLAT-009. |
| `default` | برای ورودی اختصاصی و تأییدشدهٔ legacy، یک نگاشت پیش‌فرض فعال و صریح ثبت شده و درخواست هیچ انتخاب صریحی ندارد. این نتیجه به همان دامنهٔ `active` می‌رسد. | همان projection و مرجع عمومی. نوع lookup در payload منتشر نمی‌شود. |
| `unknown` | نگاشت وجود ندارد، انتخاب صریح شناخته‌شده نیست یا با binding جاری ناسازگار است. | ۴۰۴ خنثی و `no-store`. |
| `inactive` | فروشگاه یا binding غیرفعال، draft یا بازنشسته است. | همان ۴۰۴ خنثی و `no-store`. |
| `unavailable` | منبع معتبر پاسخ نمی‌دهد یا سازگاری نگاشت و revision قابل اثبات نیست. | ۵۰۳ خنثی و `no-store`. |

انتخاب صریح نامعتبر، rebind در حال بررسی و lookup ناموفق به پیش‌فرض legacy نمی‌رسند. پیش‌فرض تطبیق ورودی فقط یک انتخاب صریح در registry است. پس از تأیید scope، فیلدهای خالی برند می‌توانند با پیش‌فرض‌های نمایشی همان فروشگاه تکمیل شوند. پاسخ موفق با `schema_version`، `store_id` و `brand_revision` موجود در PLAT-009 سازگار است. وضعیت resolver، شناسهٔ داخلی tenant، تنظیمات draft، نقش، نشست، قابلیت شخصی و اجازهٔ خرید یا تیکت در projection قرار نمی‌گیرند. درخواست ناشناس و احرازشده در همان ورودی و locale یک نمای عمومی می‌گیرند. عملیات حساب و قیمت‌گذاری شخصی همچنان شاهد و سیاست سرور خود را دارند. هر پیشنهاد نمایش کاتالوگ نیز به scope فروشگاه و سیاست دیدپذیری کانال نیاز دارد. [PLAT-009](PLAT-009.md) · [CORE-009](CORE-009.md)

## مالکیت revision و cache

| مالک پیشنهادی | مسئولیت و قرارداد |
| --- | --- |
| مرجع binding و چرخهٔ انتشار | مرجع عمومی را به scope دقیق و ورودی معتبر نگاشت می‌کند. نسخهٔ مؤثر `binding_revision` از نسخهٔ پایدار mapping و وضعیت انتشار می‌آید. تغییر مقصد، نگاشت پیش‌فرض، فعال‌سازی یا غیرفعال‌سازی به نسخهٔ تازه منجر می‌شود. حتی رندر محتوای یکسان بر نسخهٔ منقضی تکیه نمی‌کند. |
| نویسندهٔ تنظیمات فروشگاه | پس از مجوز جدا، projection عمومی و سررسید دارایی‌ها را به‌عنوان snapshot منتشر می‌کند. انتشار تغییر مؤثرِ نام، رنگ، لوگو، تماس، locale یا سیاست پیش‌فرض با `brand_revision` تازه و سازگار انجام می‌شود. draft و شکست ناقص انتشار به HTML عمومی نمی‌رسند. مالک چرخهٔ فروشگاه و مالک تنظیمات، دامنه و revision مورد انتظار را در مرز ثبت بررسی می‌کنند. |
| لایهٔ تحویل و cache | از وضعیت معتبر و snapshot همین scope استفاده می‌کند. در pilot پیشنهاد `no-store` است. پس از اثبات revalidation، کلید مؤثر بر origin و مسیر/کانال معتبر، scope از جمله tenant و store، `binding_revision`، locale مؤثر، نسخهٔ قرارداد و `brand_revision` متکی است. ETag از همین نمای نهایی ساخته می‌شود. ۳۰۴ فقط پس از اعتبارسنجی binding جاری و تطبیق validator همان representation صادر می‌شود. زمان قابل قبول ابطال cache تصمیم جداگانه است. |
| کلاینت | cache و پاسخ درپرواز را به context مشاهده‌شده مقید می‌کند. پس از تغییر فروشگاه یا binding، نمایش تا دریافت نمای معتبر خنثی می‌شود. دسترسی به دادهٔ cached بعد از offline یا failure مطابق policy مصوب و با اثبات تازگی همان scope تعیین می‌شود. |

ابطال بین HTML اولیه، JSON عمومی و دارایی‌های versioned باید هم‌جهت باشد. رخداد دیررس publish نسل قدیمی را بازیابی نکند. purge تسریع‌کننده است و در pilot مبنای تشخیص وضعیت عمومی نیست. نسخهٔ قابل نمایش از منبع معتبر انتخاب می‌شود. دادهٔ عمومی که واقعاً تحویل شده ممکن است نسخهٔ بیرونی داشته باشد و مهلت حذف از cache و سیاست نگهداری تصویر باید جداگانه تصویب شود.

## نمونه و آزمون مصنوعی

این مثال، نگاشت داخلی و پیامد عمومی را کنار هم نشان می‌دهد. دو tenant یک شناسهٔ محلی `store-local-01` دارند. snapshotهای پایه از دو نمونهٔ PLAT-009 می‌آیند. برچسب‌های context و revision داخلی صرفاً برای fixture هستند.

```json
{
  "bindings": [
    {"entry": "legacy-amber.fixture.test", "tenant": "tenant-fixture-a", "local_store": "store-local-01", "ref": "store-fixture-amber", "active": true, "default": true, "binding_revision": "a1"},
    {"entry": "jade.fixture.test", "tenant": "tenant-fixture-b", "local_store": "store-local-01", "ref": "store-fixture-jade", "active": true, "default": false, "binding_revision": "b1"},
    {"entry": "off.fixture.test", "tenant": "tenant-fixture-a", "local_store": "store-local-02", "ref": "store-fixture-off", "active": false, "default": true, "binding_revision": "a3"}
  ],
  "cases": [
    {"case": "legacy default", "entry": "legacy-amber.fixture.test", "expected": 200, "store_id": "store-fixture-amber"},
    {"case": "explicit jade", "entry": "jade.fixture.test", "ref": "store-fixture-jade", "expected": 200, "store_id": "store-fixture-jade"},
    {"case": "cross-scope ref", "entry": "legacy-amber.fixture.test", "ref": "store-fixture-jade", "expected": 404},
    {"case": "empty explicit ref", "entry": "legacy-amber.fixture.test", "ref": "", "expected": 404},
    {"case": "unregistered entry", "entry": "unknown.fixture.test", "expected": 404},
    {"case": "inactive default", "entry": "off.fixture.test", "expected": 404},
    {"case": "resolver failure", "entry": "legacy-amber.fixture.test", "registry_available": false, "expected": 503}
  ]
}
```

## ترتیب سازگاری و بازگشت

1. پس از تصمیم مالک، entryهای قدیمی، مسیر نصب و ربات را با provenance جمع‌آوری کنید. نگاشت‌های بدون شاهد کافی یا متناقض در گزارش بازبینی بمانند. هر پیش‌فرض legacy فقط پس از تأیید اختصاصی بودن entry با همان فروشگاه آزمایش شود.
2. قرارداد مصوب را ابتدا read-only روی نگاشت‌های مصنوعی و ردگیری‌های redacted در محیط ایزوله مقایسه کنید. مقایسه شامل parity HTML/API، انتخاب‌های صریح، نمای پیش‌فرض، نسخه و رد ورودی‌های ناسازگار باشد. مسیر ticket، checkout، auth و resolver عملیاتی در scope پیاده‌سازی خود باقی بمانند.
3. rollout پیشنهادی یک cohort کوچک با allowlist binding، reader مشترک و قابلیت خاموش‌کردن کنترل‌شده است. ابتدا حالت `no-store` اجرا و سپس با شواهد end-to-end دربارهٔ cache تصمیم گرفته شود. آمار mismatch، نمایش برند نادرست، تأخیر revalidation و تعداد hit پس از ابطال به تفکیک rollout ثبت شوند.
4. rollback پیشنهادی توقف reader جدید و پاک‌سازی نمای cache آن است. بازگشت به reader قبلی تنها برای ورودی legacy صریح و همچنان فعال قابل بررسی است. مرجع بازنشسته و نگاشت میان tenantها بازسازی نمی‌شوند. اگر محتوای برند قبلی دوباره لازم شود، snapshot تأییدشده در revision تازه منتشر شود.

## معیار پذیرش اجرای آینده

- fixture شامل دو tenant با همان ID محلی، دو فروشگاه در یک tenant، ورودی معتبر مستقیم و پیش‌فرض و حالت ناشناخته، غیرفعال و unavailable باشد. شمار پاسخ برند برای ورودی حل‌نشده یا خارج از scope صفر باشد. ۴۰۴ خنثی با پاسخ مشابه و بدون redirect به فروشگاه دیگر بررسی شود.
- در cold/warm، تغییر برند، rebind، توقف، فعال‌سازی دوباره و پاسخ دیررس، HTML و JSON فقط snapshot جاری همان scope را نشان دهند. پس از تغییر mapping با همان brand، ETag قدیمی حتی در حضور cache به ۳۰۴ منجر نشود. عوض شدن locale و origin نیز validator را تغییر دهد. دو انتشار هم‌زمان باید از مشاهدهٔ ترکیب ناقص جلوگیری کنند.
- با نشست‌های مشتری و ادمین و درخواست ناشناس تست شود. payload عمومی ثابت و فاقد session fields، permission و شناسهٔ داخلی بماند. رابط عمومی هیچ امتیاز تجاری، دسترسی به تیکت یا اطلاعات حساب را از lifecycle عمومی استنتاج نکند.
- cutover محدود و rollback تمرین شوند. نشانهٔ موفقیت، نبود نمایش cross-scope در fixture و توضیح همهٔ مغایرت‌های نما برای cohort است. بودجهٔ تأخیر revalidation، آستانهٔ عملکرد، عمر لینک و زمان ابطال باید پیش از pilot عدد مصوب و روش اندازه‌گیری داشته باشند.

## تصمیم‌های باز و شواهد اجرا

- مالک و A5 نوع و namespace مرجع، سیاست alias و عدم reuse، موارد مجاز default و معنای توقف یا بازنشستگی را تصویب کنند. انتخاب status بیرونی و policy discoverability هم باز است. A1 سیاست تجاری مستقل را بررسی کند. A4 قرارداد HTML، UI و محل اعمال locale و generation نمایش را بررسی کند. A2 ترتیب نشر asset، revalidation و بودجهٔ cache و purge را بررسی کند.
- `python3 /workspace/work/plat011-fixture/check-contract.py` هفت حالت جدول، برابری projection برای سه وضعیت نشست در مدل، جداسازی کلید دو scope، هفت مورد validator و locale و ۱۸ پیوند محلی را بررسی کرد و گذشت. اسکریپت fixture خارج از diff است. این آزمون، مدل قرارداد و نمونه‌ها را اجرا کرد. رفتار resolver، CDN، مرورگر Telegram و migration به آزمون اجرای آینده نیاز دارد.
- `php scripts/tests/plat-006-scope-ref.php` با PHP 8.4.28 و `python3 tools/coordination/test_verify_scope.py` با ۱۱ آزمون روی مبنا گذشتند. کنترل محدوده با verifier مبنا و `git diff --check` برای head نهایی در PR ثبت می‌شوند.
- `CHROMIUM_BIN=/usr/bin/chromium NODE_PATH=/opt/codex/runtimes/codex-primary-runtime/dependencies/node/node_modules node scripts/tests/miniapp-subscriptions.cjs` روی مبنا گذشت. موارد آزمایشی launch، برند روشن و تاریک و سفارشی، و چیدمان RTL/LTR مربوط به UI فعلی بودند.

دامنهٔ تغییر افزودن این ADR است. بازگردانی سند اثر runtime یا داده ندارد. قرارداد پیشنهادی برای پیاده‌سازی به تصمیم ثبت‌شده و scope مجاز جداگانه نیاز دارد.
