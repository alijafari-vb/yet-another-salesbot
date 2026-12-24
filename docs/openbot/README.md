# YASB309 · راه‌اندازی محلی در OpenBot

این شاخهٔ مستقل شامل کد کامل و تنظیمات تیم است. مالک توسعهٔ واقعی را مجاز کرده است؛ از staging موجود با SentinelX و ابزارهای پروژه استفاده شود، تولید HOLD. برای تیم نصب‌شده نسخهٔ شاخه را بدون حذف کامیت‌های محلی همگام و مدل‌ها/پروفایل‌ها را طبق MODELS.md تطبیق بده؛ راه‌اندازی دوباره ممنوع.
 
> به YasbArman: قرارداد جاری DELIVERY.md و START.md را اعمال کن. صف را ادامه بده، هر معیار را تا نتیجهٔ واقعی ببند و در مانع واقعی به کار آمادهٔ بعدی برو. سؤال مکرر و انتظار CI لازم نیست. 
 
- [مرجع راه‌اندازی](START.md) و [خلاصهٔ پروژه](PROJECT.md)
- [قرارداد توسعهٔ بعدی](DELIVERY.md) و [سیاست مدل‌های OpenRouter و بودجه](MODELS.md)
- [نقش‌ها](team.json)، [کانال‌ها](channels.json) و [ورودی ابزار گردش کار](ops/)
- [استخراج کارت بدون مدل](desk.py) و [ثبت وضعیت محلی و بازیابی](runqueue.py)

## کپی سبک، قابل بازیابی

در مسیر تازه و با Git معتبر، نسخهٔ شاخه را ابتدا با SHA اعلام‌شدهٔ مالک تطبیق بده. در PowerShell هر خط را فقط بعد از موفقیت خط قبلی اجرا کن. مسیر نمونه نباید از قبل استفاده شده باشد.

```powershell
git clone --branch openbot/309 --single-branch --depth 1 --no-tags --filter=blob:none --no-checkout https://github.com/alijafari-vb/yet-another-salesbot.git YASB309
git -C YASB309 rev-parse HEAD
git -C YASB309 sparse-checkout set --no-cone '/*' '!/docs/recovery/screens/r0.*/**/*.png' '!/docs/recovery/screens/r0.*/**/*.webp'
git -C YASB309 checkout
git -C YASB309 status --short --branch
```

کپی کم‌حجم ۱۰۷ تصویر قدیمی r0 را از درخت کار کنار می‌گذارد و تاریخچه را به یک نسخه محدود می‌کند. در صورت نیاز به شواهد آرشیوی و دسترسی مجاز به مخزن، git sparse-checkout disable در کپی تمیز آن‌ها را برمی‌گرداند. تست‌های حساس به تاریخچه یا تصاویر را در کپی کامل و ایزوله اجرا کن. هیچ کد، طرح، مدرک یا تست اصلی حذف نشده است. AGENTS.md نسخهٔ مرجع از طریق والد شاخه قابل بازیابی است.

## راستی‌آزمایی ساخت

در مبنای ساخت، نگاشت نام‌ها به شناسه‌های آزمایشی، هشت مجموعه عملیات با منطق applyWorkflowOps نسخهٔ ۰٫۹۵٫۰، اعتبار گراف، فیلدهای پاسخ، نبود حلقه و مقصد داخلی بررسی شدند. تعداد گره‌ها به ترتیب شمارهٔ صفر تا هفت برابر ۲، ۵، ۵، ۵، ۶، ۵، ۱۳ و ۵ است. بررسی فایل‌ها اجرای واقعی برنامه، اتصال مدل، هزینه و دسترسی حساب را اثبات نمی‌کند. نصب و راه‌اندازی محلی باید با بازخوانی ابزارها تأیید شود.

[ساخت نقش](https://github.com/openbot-hub/openbot/blob/v0.95.0/src/backend/agent/profile-tools.ts) · [ساخت کانال](https://github.com/openbot-hub/openbot/blob/v0.95.0/src/backend/agent/channel-agent-tools.ts) · [عملیات Workflow](https://github.com/openbot-hub/openbot/blob/v0.95.0/src/backend/workflows/workflow-tools.ts)
