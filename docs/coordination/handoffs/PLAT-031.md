# PLAT-031 — فهرست ربکا و بازبینی ثبت بدون هزینه

**A3 · V1 / F01 / C02** · مبنا `63921dadae62620b8a5fd0efec9956996287b7cc` (SETUP-041) · شاخهٔ `agent/a3/PLAT-031` · **BLOCKED** برای ثبت جدید. [کارت](../tasks/PLAT-031.md) · [ARCHITECTURE-020](../decisions/accepted/ARCHITECTURE-020.md) · [مانع ثبت‌شده برای A5](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7681978536)

## فهرست و بازبینی قابل اجرا

- [x] خواندن یک صفحه از `GET /api/users` با `limit <= 25`، `offset <= 9975`، `sort=username` و `links=false`. کلید فعال و یکتای موقعیت از پایگاه محلی تعیین می‌شود. کلید و نام تکراری یا URL تکراریِ پیکربندی‌شده رد می‌شوند. حساب با شناسهٔ صحیح مثبت تا حد signed 64-bit، به صورت رشتهٔ ده‌دهی برمی‌گردد. اندازهٔ پاسخ در دریافت به ۱ MiB محدود است و درخواست سقف دو ثانیه، اعتبارسنجی TLS و عدم دنبال‌کردن redirect دارد. صفحهٔ خالی از پاسخ معیوب متمایز است. خروجی فقط نام، وضعیت، شناسه و شواهد منتخب محلی دارد. اعتبارنامه، URL تحویل و پاسخ خام منتقل نمی‌شوند. [درایور](../../../src/Services/Panels/Drivers/Rebecca.php)
- [x] هویت بادوام با موقعیت صریح و شناسهٔ canonical تعیین می‌شود. نام کاربری فقط برای پیدا کردن شاهد ناقص یا تعارض استفاده می‌شود. اتصال دستی، سفارش ربات، اتصال مشترک، تعارض، بازنشستگی و نبود اتصال شناخته‌شده تفکیک می‌شوند. اتصال مشترک به تطابق دقیق `source_invoice` و شناسهٔ ربکا نیاز دارد. کش نامعتبر، نام ذخیره‌شدهٔ ناسازگار، وضعیت تأییدنشده و موارد تکراری به بازبینی می‌روند. عدم یافتن رکورد، مالکیت بیرونی را ثابت نمی‌کند. سقف ۲۵۰ ردیف مرتبط برای هر دستهٔ شواهد وجود دارد. عبور از سقف، نتیجهٔ خواندن ناقص را نامعتبر می‌کند. هزینهٔ جست‌وجوی SQL برای استخراج شناسه از JSON در موقعیت‌های پرحجم اندازه‌گیری نشده است. [مدل خواندن](../../../src/Admin/Reporting/RebeccaInventory.php)
- [x] مسیر `panel/rebecca_inventory.php` با گیت و CSRF موجود، برای مدیر قابل استفاده است. فیلتر دسته‌بندی روی صفحهٔ جاری اعمال می‌شود. لینک پرونده یا سفارش فقط از مرجع محلی تأییدشده ساخته می‌شود. پیش‌نمایش با POST و بازخوانی شناسهٔ ثابت، redirect 303، نشست مدیر و انقضای سه‌دقیقه‌ای کار می‌کند. URL، فرم و نشست صرفاً مرجع انتخاب را حمل می‌کنند. POST تأیید در وضعیت فعلی با ۴۰۹ رد می‌شود. صفحهٔ مستقل به helper قدیمی header که ممکن است DDL اجرا کند متکی نیست. [صفحهٔ واقعی](../../../panel/rebecca_inventory.php)
- [x] سازگاری فهرست دستی با نشانگر اختیاری آماده است. فقط نشانگر با ساختار و یکتایی معتبر، انطباق دقیق شناسه و موقعیت، زمان و عامل معتبر و `source_invoice IS NULL` ردیف بدون سفارش را نمایان می‌کند. در نبود جدول یا metadata معتبر، همان گزارهٔ قدیمی فهرست/شمار اجرا می‌شود و یک خواندن metadata برای بررسی قابلیت افزوده شده است. در fixture، نمایش و جزئیات ردیف آماده‌شده و پیوندهای تمدید و بدهیِ موجود آزموده شدند. نشانگر نمونه فقط در fixture ساخته شد و هیچ سفارش، پرداخت یا بدهی از آن حاصل نشد. [مدل نشانگر](../../../src/Admin/Reporting/RebeccaInventoryAdoption.php) · [دفتر دستی](../../../src/Admin/Reporting/ManualSales.php)

هر دو پین AGPL-3.0، fork در `9a12b9fa143fb753ca1a2fb15c32606c396c2c9f` و upstream در `8e9113affbfe1768a917c2371812b455727c08b1`، `offset`، `limit`، `links` و مرتب‌سازی `username` را می‌پذیرند. DTO فهرست، `id` و `total` از نوع int64 و اطلاعات اختیاری تحویل دارد. قراردادها از سورس بررسی شدند و کد یا دارایی از مرجع منتقل نشد. [فیلترهای fork](https://github.com/alijafari-vb/Rebecca/blob/9a12b9fa143fb753ca1a2fb15c32606c396c2c9f/internal/app/api/users.go#L674-L739) · [فیلترهای upstream](https://github.com/rebeccapanel/Rebecca/blob/8e9113affbfe1768a917c2371812b455727c08b1/internal/app/api/users.go#L676-L741) · [DTO](https://github.com/alijafari-vb/Rebecca/blob/9a12b9fa143fb753ca1a2fb15c32606c396c2c9f/internal/app/user/dto.go#L97-L129) · [مجوز](https://github.com/rebeccapanel/Rebecca/blob/8e9113affbfe1768a917c2371812b455727c08b1/LICENSE)

## مانع فعال‌سازی ثبت

- [ ] خرید گروهی هنگام INSERT فاکتور و ارسال provisioning قفل موقعیتِ ثبت دستی را نمی‌گیرد. مسیر retry خرید پرداخت‌شده می‌تواند حساب موجود را با نام کاربری منسوب کند. بنابراین بررسی مثبت شناسه، نبود فاکتور در snapshot جاری و حتی قفل ویژهٔ این صفحه تضمین کافی برای یکتایی انتساب در موقعیت مشترک نیست. `ReservationStore::lockAcquire` در اولین فراخوانی از `ensureSchema` با DDL می‌گذرد و برای مسیر فاقد DDL مناسب نیست. [خرید گروهی](https://github.com/alijafari-vb/yet-another-salesbot/blob/63921dadae62620b8a5fd0efec9956996287b7cc/src/Telegram/Handlers/ConfirmBulkPurchase.php#L224-L272) · [retry خرید](https://github.com/alijafari-vb/yet-another-salesbot/blob/63921dadae62620b8a5fd0efec9956996287b7cc/src/Services/Fulfillment/Purchase.php#L681-L694) · [قفل سرویس](https://github.com/alijafari-vb/yet-another-salesbot/blob/63921dadae62620b8a5fd0efec9956996287b7cc/src/Services/Renewal/ReservationStore.php#L198-L215)
- معیار فعال‌سازی، ادعای بادوام و مشترک بر اساس موقعیت و شناسهٔ ثابت است که همهٔ نویسنده‌های ثبت و بازیابی آن را رعایت کنند، یا اثبات جدایی محیطی که این نویسنده‌ها به آن دسترسی نداشته باشند. لازم است ثبت، بازیابی، داده‌های تاریخی و درخواست در جریان زیر همان قرارداد بررسی شوند و دریافت قفلِ schema از قبل آماده، DDL انجام ندهد. سپس درج اشتراک و نشانگر می‌تواند در یک تراکنش، با بازخوانی شواهد زیر قفل، تکرار بی‌اثر و حفظ کامل داده‌های مالی آزموده شود. مسیرهای خرید و lease بیرون از محدودهٔ این بسته‌اند. شواهد فعلی، ثبت موفق یا پذیرش بخش نوشتن PLAT-031 را ادعا نمی‌کنند. بازگردانی این بسته با revert همان ۹ فایل انجام می‌شود.

## نتیجهٔ آزمون و هزینه

- هر چهار ترکیب PHP 8.2.36/8.4.28 و MariaDB 11.4.14/MySQL 8.0.46 دو آزمون بومی را گذراندند. خطاهای شکل صفحه و شمار، وضعیت و شناسهٔ نامعتبر، تکرار شناسه و نام، دو موقعیت با شناسهٔ یکسان، timeout، redirect، پاسخ بزرگ، حد شواهد محلی و بازخوانی پیش‌نمایش کهنه بررسی شدند. یک صفحهٔ پر یک GET و چهار SELECT دارد، شامل دو خواندن پیکربندی و دو خواندن شواهد محلی. آزمون وب از مدیر تازه‌وارد صفر DDL و از نقش ردشده صفر خواندن فهرست/تماس ارائه‌دهنده ثبت کرد. مقایسهٔ بایتی، ماندگاری فاکتور، رسید، قیمت، دفتر دستی و کیف پول را در مسیر فهرست و تأیید ردشده تأیید کرد. [آزمون بومی](../../../scripts/tests/plat-031-rebecca-inventory.php) · [مسیریاب وب](../../../scripts/tests/plat-031-rebecca-inventory-workspace.php)
- Chromium 156 و Playwright 1.62.1 روی هر دو موتور در عرض ۳۲۰ RTL تاریک، ۴۲۵ LTR روشن، ۱۰۲۴ LTR تاریک و ۱۲۸۰ RTL روشن گذشت. جابه‌جایی با صفحه‌کلید، فیلتر صفحه، لینک پرونده، نقش‌ها، CSRF، درخواست‌های هم‌زمان تأییدِ ردشده، وضعیت خالی و خطای خواندن بررسی شدند. مرورگر درخواست خارجی نداشت. [آزمون Chromium](../../../scripts/tests/plat-031-rebecca-inventory-workspace.cjs)
- رگرسیون‌های موجود CORE-041، CORE-042 و EXP-041 روی PHP 8.4.28 و هر دو موتور گذشتند. مسیرهای موجودِ خواندن و نوشتن آزمایشی ربکا، دسترسی فروش دستی، rollback پرداخت و حذف صرفاً از دفتر همچنان نتیجهٔ قبلی را داشتند. [CORE-041](../../../scripts/tests/core-041-rebecca-id-read.php) · [CORE-042](../../../scripts/tests/core-042-rebecca-id-mutation.php) · [EXP-041](../../../scripts/tests/exp-041-manual-sales-workspace.php)
- اندازه‌گیری ۲۰ نمونهٔ گرم‌شده از صفحهٔ ۲۵ ردیفی با ارائه‌دهندهٔ لوپ‌بک، برحسب میلی‌ثانیه. بار عملیاتی و تأخیر شبکهٔ واقعی در آن نیست.

| PHP | موتور | میانه | صدک ۹۵ |
| --- | --- | ---: | ---: |
| 8.2 | MariaDB | 2.537 | 3.075 |
| 8.4 | MariaDB | 2.532 | 2.745 |
| 8.2 | MySQL | 2.991 | 3.423 |
| 8.4 | MySQL | 2.853 | 3.165 |

برای بازتولید، یک schema خالیِ لوپ‌بک از مسیر `FAOXIMA_TEST_DSN` و هویت آزمایشی `FAOXIMA_TEST_DB_USER` و `FAOXIMA_TEST_DB_PASSWORD` تعیین کنید. تست بومی با `faoxima_plat_031_rebecca_inventory` و تست وب با `faoxima_plat_031_rebecca_inventory_workspace` اجرا می‌شوند. هر اجرا schema خالی جداگانه می‌خواهد.

```sh
php scripts/tests/plat-031-rebecca-inventory.php
php scripts/tests/plat-031-rebecca-inventory-workspace.php
# در پایگاه خالی جدا، سرور fixture آدرس PLAT031_URL را چاپ می‌کند
php scripts/tests/plat-031-rebecca-inventory-workspace.php --serve
# در ترمینال جدا، PLAT031_URL را روی آدرس چاپ‌شده تنظیم کنید
node scripts/tests/plat-031-rebecca-inventory-workspace.cjs
```
