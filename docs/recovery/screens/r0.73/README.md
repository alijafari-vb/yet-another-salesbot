# R0.73 · دو مینی‌اپ فروشنده در Cloud خصوصی

تمام تصاویر از رابط واقعی `app/seller.php` در Chromium با Vazirmatn و اجزای فعلی Mini App گرفته شده‌اند. نام، قیمت و شمارهٔ سفارش آزمایشی‌اند. میزبان لینک اشتراک loopback و یک‌بارمصرف است. پیش از R0.73 مسیر فروشگاه نماینده وجود نداشت و آزمون مسیر webhook پاسخ ۴۰۴ می‌گرفت. [خط مبنای R0.72](https://github.com/alijafari-vb/yet-another-salesbot/issues/309#issuecomment-7826441600)

| موقعیت | آلفا نت | بتا ارتباط |
| --- | --- | --- |
| موبایل تاریک | [۳۹۰ پیکسل](alpha-mobile-dark.png) | [۳۶۰ پیکسل](beta-mobile-dark.png) |
| موبایل روشن با فوکوس کیبورد | [۳۹۰ پیکسل](alpha-mobile-light.png) | [۳۶۰ پیکسل](beta-mobile-light.png) |
| سفارش | [قطع پاسخ و امکان تلاش دوباره](alpha-retry-mobile.png) | [ثبت سفارش در موبایل](beta-order-mobile.png) · [تحویل و دریافت لینک در ۱۰۲۴ پیکسل](beta-delivered-desktop.png) |

## بازآزمون

در محیط جدا، پایگاه دادهٔ خالی `yasb_seller_rehearsal` بسازید و `FAOXIMA_TEST_DSN` را روی `mysql:host=127.0.0.1;dbname=yasb_seller_rehearsal;charset=utf8mb4` بگذارید. `FAOXIMA_TEST_DB_USER` و `FAOXIMA_TEST_DB_PASSWORD` مخصوص fixture هستند. با PHP و Playwright/Chromium نصب‌شده اجرا کنید. در صورت نیاز `YASB_SELLER_SCREENSHOTS` را به مسیر خروجی خصوصی تصاویر بدهید.

```bash
node scripts/tests/seller-bots.cjs
```

دو بات یک `update_id` را مستقل اجرا می‌کنند و تکرار یا چرخش راز webhook پیام دوم نمی‌سازد. از رابط واقعی سفارش A و B با مشتری و مرجع یکسان ثبت می‌شوند. آزمون پاسخ گم‌شده، بازگشت مرورگر، رد امضای بات دیگر، لینک و گزارش متقاطع واقعی، برند نامعتبر و بدون برند، تم روشن و تاریک و نبود اسکرول افقی را پوشش می‌دهد. callback آزمایشی و worker واقعی دو اثر مالی آزمایشی و یک اشتراک برای هر حساب ربکا ایجاد می‌کنند. لینک هر اشتراک در صفحهٔ همان فروشنده دیده می‌شود. آزمون Redis گرم و قطع Redis در اجرای مکمل `checkout-draft-api.php` همان SHA روی MySQL و MariaDB انجام می‌شود.
