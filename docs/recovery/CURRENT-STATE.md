# وضعیت جاری YASB و نقطهٔ ادامه

**۲۰ دسامبر ۲۰۲۶ · تثبیت · تولید HOLD · درصد رسمی کل در انتظار P0**

آخرین تصمیم بررسی‌شده در [۳۰۹](https://github.com/alijafari-vb/yet-another-salesbot/issues/309) تا [تحویل 7878148096](https://github.com/alijafari-vb/yet-another-salesbot/issues/309#issuecomment-7878148096) در `2026-12-20T01:19:36Z`.

## شروع هر نشست

1. نسخهٔ [جاری همین فایل](https://github.com/alijafari-vb/yet-another-salesbot/blob/recovery/next/docs/recovery/CURRENT-STATE.md) در `recovery/next` را بگیرید، حتی اگر روی شاخهٔ دیگری هستید. بالای ۳۰۹، دستور تازهٔ مالک و تحویل‌های جدید یا ویرایش‌شده را تطبیق دهید. در API از `GET /repos/alijafari-vb/yet-another-salesbot/issues/309/comments?since=2026-12-20T01:19:35Z&per_page=100` با صفحه‌بندی تا آخر استفاده کنید. هم‌پوشانی را با شناسه و زمان ویرایش حذف کنید.
2. HEADهای راه‌دور، تغییرات محلی و diff مرتبط، CI همان SHA و در کار اجرایی شناسهٔ نصب را مقایسه کنید. آخرین تصمیم صریح مالک معیار خواسته است. برای واقعیت اجرا، شاهد قابل تکرار روی همان نسخه ملاک است. اختلاف را ثبت کنید و کار موجود را بازنویسی نکنید.
3. فقط بخش‌های مرتبط [راهنما](PROJECT-GUIDE-FA.md)، [تثبیت](https://github.com/alijafari-vb/yet-another-salesbot/issues/309#issuecomment-7877648745)، [برنامه](https://github.com/alijafari-vb/yet-another-salesbot/issues/309#issuecomment-7877358659) و [ماتریس ۵۱+۸](https://github.com/alijafari-vb/yet-another-salesbot/issues/309#issuecomment-7877260366) را باز کنید. بازخوانی کامل تاریخچه در هر نشست لغو است. در صورت ابهام، شکاف یا قدیمی بودن این فایل، از آخرین تحویل معتبر عقب بروید و شواهد لازم را بازیابی کنید. معیارها پابرجا هستند.
4. برای دسترسی اجرایی به staging، [راهنمای دسترسی ایجنت مجاز](STAGING-AGENT-ACCESS-FA.md) را اجرا کنید. لینک‌های جاری و کنترل ورود از میزبان مدیریت‌شده به دست می‌آیند.

## کار بعدی به ترتیب اجرا

- **۰الف، ناقص** — [نامزد #329](https://github.com/alijafari-vb/yet-another-salesbot/pull/329) روی `stabilization/309-web` از #328، #323 و اسناد #310 است. broker در #321 مستقل است. [دفتر واحد](stabilization/README.md) نسخه‌ها، شواهد و برگشت را نگه می‌دارد. SentinelX در بررسی این تحویل میزبان staging را آفلاین نشان داد. شناسهٔ نصب، شِما، نسخهٔ مؤثر Worker، مقصدها، پشتیبان و بازگشت پس از تراکنش روی میزبان هنوز نیاز به تطبیق دارند.
- **۰ب، قبول محدود محلی** — در `01df50753afb0774744e940311750e7bebb020d1` ورود، تأیید خرید و تمدید و واریز شبیه‌سازی‌شده گذشت. بعد از تحویل، آزمون در نبود راهنمای اتصال و سپس تاریخچهٔ امتیاز متوقف شد. در ادامهٔ همان شاخه خانهٔ مینی‌اپ اصلی مبنا شد. وب اصلی، وب نماینده و مینی‌اپ نماینده از یک پوسته استفاده می‌کنند. [تصاویر](screens/309-shared/) و [آزمون‌ها و حدود پذیرش](stabilization/README.md) برای WEB-01/05/07/09 در همان تغییرند. شناسهٔ نهایی بسته در گزارش ۳۰۹ ثبت می‌شود.
- **گام بعد** — بازآزمایی YASB-BUG-0001 تا 0005 روی staging پس از اتصال، با مدیر و مقصد آزمایش مجاز. محلی، نمایش وضعیت و مصرف قابل‌اثبات و اشتراک وارداتی بدون فاکتور، سپس آزمون جابه‌جایی دو حساب در یک مرورگر. رسید هم‌ثانیه با صدور در بررسی می‌ماند و مسیر پیگیری آن باز است. تأیید تولید، ۱۶ یافتهٔ وب و ممیزی سایر نقش‌ها بازند.

## آخرین شواهد و حدود آن‌ها

- مبنای کد پیش از این سند [#310](https://github.com/alijafari-vb/yet-another-salesbot/pull/310) در `3b0e66bf` است. زنجیرهٔ #322، #324، #325، #326، #327 و [#328](https://github.com/alijafari-vb/yet-another-salesbot/pull/328) تا `89ce105df5a14de817abcfe0a1ca8d347748fc91` با [CI موفق](https://github.com/alijafari-vb/yet-another-salesbot/actions/runs/50556922878) پیش رفته است. #321 از main و #323 از recovery/next جدا هستند. همه پیش‌نویس‌اند. انطباق نصب نهایی با مجموعهٔ تغییرات هنوز اثبات نشده است.
- شواهد قبلی staging شامل [بازیابی ۱.۳.۵](https://github.com/alijafari-vb/yet-another-salesbot/issues/309#issuecomment-7870420706)، [تمرین ارتقا به ۲.۷ RC](https://github.com/alijafari-vb/yet-another-salesbot/issues/309#issuecomment-7870599807)، [خرید محدود مینی‌اپ](https://github.com/alijafari-vb/yet-another-salesbot/issues/309#issuecomment-7876178042)، [مسیر broker و Worker](https://github.com/alijafari-vb/yet-another-salesbot/issues/309#issuecomment-7876808391) و [گفت‌وگوی دو بات](https://github.com/alijafari-vb/yet-another-salesbot/issues/309#issuecomment-7877154629) است. [اختلاف نصب و داده](https://github.com/alijafari-vb/yet-another-salesbot/issues/309#issuecomment-7876470160) را دوباره بسنجید. شمار جاری نقص‌ها و پوشش مسیرها اندازه‌گیری نشده است.

## پایان هر تحویل یا پیش از اتمام سهمیه

یک ایجنت، یک سند جاری. همین فایل را کوتاه و درجا به‌روز کنید. تاریخ و مرز کامنت‌های واقعاً خوانده‌شده را با زمان UTC و پارامتر since یک ثانیه قبل از آن عوض کنید. **شاخه و SHA کد، شناسهٔ نصب، شناسهٔ مسیر و نقص، آخرین موفقیت، اولین شکست و بازتولید، تغییر و شاهد تست، مانع، برگشت و قدم بعد** را ثبت کنید. جزئیات در [سوابق](STATUS.md)، دفتر نقص‌ها و ۳۰۹ بماند. [درصد وزنی](https://github.com/alijafari-vb/yet-another-salesbot/issues/309#issuecomment-7868357264) فقط پس از مبنا و پذیرش.

با آخرین نسخه تطبیق دهید، تغییرات مرتبط را یکجا منتشر و SHA را از راه دور تأیید کنید. سپس در ۳۰۹ یک خلاصه با لینک ثابت سند و شواهد بگذارید. اگر انتشار فایل ممکن نبود، همان اطلاعات و علت را در ۳۰۹ بگذارید و در اولین فرصت همگام کنید. تغییر سند به‌تنهایی پیشرفت محصول نیست.

[آزمون مستقل](https://github.com/alijafari-vb/yet-another-salesbot/issues/309#issuecomment-7868280644) و [تصاویر تغییر UI در ۳۰۹](https://github.com/alijafari-vb/yet-another-salesbot/issues/309#issuecomment-7868495227) الزامی‌اند. فقط staging مجاز، دادهٔ ساختگی برای ارتباط بیرونی، نسخهٔ خصوصی مهاجرت ایزوله. هیچ راز، دادهٔ واقعی یا لاگ خام منتشر نشود. بدون حساب شخصی مالک و بدون تغییر تولید، هزینه یا تراکنش واقعی مگر با مجوز صریح همان اقدام. مانع یک آزمون، کار مستقل را متوقف نمی‌کند.
