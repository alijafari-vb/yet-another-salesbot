# PLAT-006 — ارجاع صریح به دامنهٔ tenant و فروشگاه

**مبنا** `255f2771623054b339376f91e42d0a518a606bf6` · **نقش** A3 · **شاخه** `agent/a3/PLAT-006` · **Head** در PR. [کارت](../tasks/PLAT-006.md) · [مجوز بنیاد](../decisions/accepted/FOUNDATION-001.md)

PLAT-001 برای دامنهٔ کل tenant و دامنهٔ یک store مرز جدا تعریف می‌کند. `Faoxima\Core\Scope\ScopeRef` یک شیء مقدار تغییرناپذیر با سازنده‌های `tenantWide($tenantId)` و `storeScoped($tenantId, $storeId)` است. سازنده‌ها ورودی را پیش از هر تبدیل بررسی می‌کنند. شناسه رشتهٔ UTF-8 غیرخالی و بدون فاصله یا نویسهٔ کنترلی است. نویسه‌های پذیرفته‌شده، صفرهای آغازین، بزرگی حروف و نمایش Unicode عیناً حفظ می‌شوند. انتخاب UUID، BIGINT و فرمت شناسهٔ عمومی باز است. [طرح PLAT-001](../decisions/PLAT-001.md#resolve-policy-و-قرارداد-مرز) · [ScopeRef](../../../src/Core/Scope/ScopeRef.php)

نمایش tenant شامل `kind: tenant` و `tenant_id` است. نمایش store شامل `kind: store`، `tenant_id` و `store_id` است. آرایه، JSON و serialization داخلی PHP از همین شکل استفاده می‌کنند و بازسازی فیلدهای اضافی، غایب یا متناقض را رد می‌کند. `equals` و `assertSame` برابری دقیق نوع و شناسه‌ها را می‌سنجند. دامنهٔ tenant و store حتی در tenant مشترک برابر نیستند. کاربرد بعدی این قرارداد به resolver معتبر و کنترل مستقل اجازهٔ دسترسی وابسته است. autoloader موجود با نگاشت namespace فایل را بارگیری می‌کند. [Autoloader](../../../src/Core/Bootstrap/Autoloader.php#L16-L31)

| وضعیت | مسیر |
| --- | --- |
| A | `src/Core/Scope/ScopeRef.php` |
| A | `scripts/tests/plat-006-scope-ref.php` |
| A | `docs/coordination/handoffs/PLAT-006.md` |

- روی مبنا، `php scripts/tests/plat-006-scope-ref.php` با PHP 8.4.28 و خروجی ۲۵۵ شکست خورد، چون کلاس هنوز وجود نداشت. بعد از پیاده‌سازی، آزمون و `php -l` روی هر دو فایل PHP و آزمون موجود `php scripts/tests/plat-004-download-signing.php` روی PHP 8.2.36، 8.3.37 و 8.4.28 گذشتند.
- آزمون دقیقاً اختلاف tenant، store و نوع، فراخوانی از PHP بدون `strict_types`، ورودی ناقص یا بدشکل، تغییرناپذیری و بازیابی آرایه، JSON و PHP را پوشش داد. `python3 tools/coordination/test_verify_scope.py` با ۱۱ آزمون موفق شد. کنترل محدوده با verifier مبنا و `git diff --check` برای head نهایی در PR ثبت می‌شوند.

این قرارداد هنوز مصرف‌کنندهٔ محصولی ندارد. پذیرش و آزمون یکپارچهٔ جداسازی چندمستاجری به تغییر جداگانه در مسیرهای محصول وابسته است. این commit به‌تنهایی نیاز به تهیه یا بازگردانی داده و migration ندارد.
