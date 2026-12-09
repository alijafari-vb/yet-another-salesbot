# PLAT-002 — جداسازی مالکیت تیکت مشتری

**نقش** A3 · **مبنا** `1561c86f1e0b6b8124dfd2de65dc49d625fcf31f` · **شاخه** `agent/a3/PLAT-002` · **Head** در متادیتای PR ثبت می‌شود. [کارت کار](../tasks/PLAT-002.md)

## شاهد و رفتار پس از اصلاح

- `support_message.iduser` برای پیام مشتری و پیام ادمین، شناسهٔ **مشتری گیرنده** است. نوع فرستنده در `result` ثبت می‌شود. ثبت ادمین وب و Telegram این معنا را تأیید می‌کنند. در مبنا، lookup اولیهٔ thread کاربر را بررسی می‌کرد، اما خواندن پیام‌ها و seen از Tracking تنها استفاده می‌کرد. واکنش و پیوست مالکیت را از وجود پیام دیگری با Tracking مشترک نتیجه می‌گرفتند. reply/close و سرویس مشترک نیز در بخشی از نوشتن‌ها به Tracking اکتفا می‌کردند. این یافته از بررسی سورس است. [طرح‌واره](../../../table.php#L3203-L3231) · [ثبت ادمین وب](../../../src/Admin/Web/Pages/TicketsRequestHelpers.php#L71-L85) · [ثبت ادمین بات](../../../src/Admin/Telegram/Handlers/TicketRepliesAndDiagnostics.php#L105-L124) · [نسخهٔ مبنای handler](https://github.com/alijafari-vb/yet-another-salesbot/blob/1561c86f1e0b6b8124dfd2de65dc49d625fcf31f/src/Api/Handlers/TicketsHandler.php#L123-L149) · [نسخهٔ مبنای سرویس](https://github.com/alijafari-vb/yet-another-salesbot/blob/1561c86f1e0b6b8124dfd2de65dc49d625fcf31f/src/Telegram/Support/TicketReplies.php#L12-L44)
- فهرست، thread و media گروه‌های Tracking با مالک مختلط را رد می‌کنند. پیوست و واکنش از شناسهٔ واقعی پیام شروع می‌شوند. seen، وضعیت و نقل‌قول به ردیف‌های متعلق محدودند. نقل‌قول نامعتبر تاریخی پنهان می‌شود و هدف نامعتبر تازه پاسخ 404 یکسان می‌گیرد. واکنش ادمینِ پیام مجاز حفظ می‌شود و واکنش تاریخی مشتری دیگر نمایش داده نمی‌شود. پاسخ فایل خصوصی `no-store` است. پروتکل Tracking و پاسخ معتبر ادمین بدون تغییر schema حفظ شده است. [handler](../../../src/Api/Handlers/TicketsHandler.php) · [سرویس مشترک](../../../src/Telegram/Support/TicketReplies.php)
- Mini App پیش از upload، thread، مالک، وضعیت و مقصد نقل‌قول را بررسی می‌کند. سرویس مشترک reply و close در تراکنش، مالک و گروه را دوباره از ردیف‌های قفل‌شده بررسی می‌کند. reply علاوه بر ref، شناسهٔ ریشهٔ بررسی‌شده را می‌سنجد و اعلان پس از ثبت موفق ارسال می‌شود. upload شبکه‌ای خارج از تراکنش می‌ماند. اگر تیکت بعد از مجوز اولیه و در حین upload بسته شود، ممکن است فایلِ موقت قبلاً به مقصد مجاز staging ارسال شده باشد. پاسخ و اعلان ثبت پاسخ در این وضعیت رخ نمی‌دهند.

## دامنه و آزمون‌ها

| وضعیت | مسیر |
| --- | --- |
| M | `src/Api/Handlers/TicketsHandler.php` |
| M | `src/Telegram/Support/TicketReplies.php` |
| A | `scripts/tests/plat-002-ticket-ownership.php` |
| A | `docs/coordination/handoffs/PLAT-002.md` |

- `php scripts/tests/plat-002-ticket-ownership.php` با PHP 8.4.28 و MariaDB 11.4 روی DB مصنوعی خالی موفق بود. handler واقعی با Telegram بدل و دو مالک اجرا شد. منفی‌ها شامل شیء ناموجود/دیگری، Tracking مختلط، seen، واکنش، نقل‌قول، media، reply، close و caller مشترک بودند. snapshot جدول و شمار تماس‌ها برای درخواست ردشده ثابت ماند. مسیرهای مثبت شامل admin reply، media، واکنش، reply ضمیمه و close بودند. در رقابت کنترل‌شده، اتصال دوم close را بین بررسی اولیه و ثبت reply commit کرد و reply با 409 و بدون اعلان پایان یافت.
- `php scripts/tests/subscription-parity.php` با همان محیط و DB جدا موفق بود، از جمله caller قبلی TicketReplies. `php -l` برای سه فایل PHP و `node scripts/tests/miniapp-subscriptions.cjs` با Chromium و API fixture موفق بودند.
- نسخهٔ مورد اعتماد `tools/coordination/verify_scope.py` روی درخت کاندید و `git diff --cached --check` موفق بودند. نتیجهٔ بررسی head نهایی و CI در PR ثبت می‌شود.
- قبل از تغییر، predicateها با خواندن سورس بررسی شدند. آزمون اجرایی این تحویل روی نسخهٔ اصلاح‌شده انجام شد. تست‌ها از MySQL/MariaDB و Telegram بدل استفاده می‌کنند و WebView یا Telegram زنده و دادهٔ واقعی را پوشش نمی‌دهند.

## سازگاری و بازگشت

دادهٔ تاریخی تغییر نمی‌کند. Tracking مختلط به‌صورت خودکار تعمیر یا یکی نمی‌شود. برای رفع موارد تاریخی، نیاز به بررسی مالکیت و scope جداگانه است. مسیر مستقیم خواندن، آلبوم و بستن تیکت در `src/Telegram/Handlers/Tickets.php` بیرون از چهار مسیر مجاز این PR است. پیشنهاد پیگیری A5 شامل تغییر همان فایل برای استفاده از مرز مالکیت مشترک و آزمون مستقیم آن مسیرهاست. ورودی‌های admin و schema این PR تغییر نکرده‌اند. برای A4، پاسخ missing/foreign برابر 404، تیکت بسته 409 و شکل پاسخ موارد موفق حفظ شده است. revert بازبینی‌شده از نظر schema ممکن است، ولی کنترل جداسازی قبلی را بازمی‌گرداند و به تصمیم A5/مالک نیاز دارد.
