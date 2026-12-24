# A02.06 · مدیریت اصلی قرارداد، سلامت و اتصال با نشست حساس مستقل

کد و آزمون روی `openbot/309` · STG-04 · شاهد AG-05

## تغییرات

- `PanelAccess` و صفحات مدیریت اصلی `providers.php`، `finance.php`، `payment.php`، `service_health.php`، `readiness.php` و `maintenance.php` فقط برای نقش `administrator` و با **نشست حساس مستقل و کوتاه‌مدت** باز می‌شوند. نشست حساس با احراز دوبارهٔ رمز ساخته می‌شود، به هویت مدیر (شناسه، نام کاربری، هش رمز و نقش) گره خورده است، با تغییر نقش یا رمز باطل می‌شود و با فعالیت معمولی تمدید نمی‌شود. درخواست بدون آن با ۴۰۳ و فرم احراز دوباره پاسخ می‌گیرد و دادهٔ صفحه افشا نمی‌شود.
- `PanelSensitive` جدول `admin_sensitive_proof` را می‌سازد: proof شش‌بودی (۴۸ نویسهٔ هگز) با TTL سه دقیقه، محدود به مدیر، نشست، عملیات و کانال؛ مصرف یک‌بارمصرف اتمیک، رد proof منقضی/تکراری/لغوشده/نشست دیگر/کانال دیگر.
- `panel/sensitive.php` مسیر احراز دوباره و تأیید/لغو عملیات حساس را ارائه می‌دهد.
- `SellerBotRegistry` تعلیق و بازیابی اتصال را جدا از قطع دائمی توکن پیاده کرد (`suspended_at`/`suspended_by`، وضعیت `suspended`، `suspend`/`restore` با قفل ردیف و تطبیق اثرانگشت توکن و وب‌هوک). در حالت تعلیق `SellerBot::run` هیچ رویداد وب‌هوک را پردازش یا به Telegram ارسال نمی‌کند، `active` نامعتبر است و عملیات وابسته به اتصال فعال متوقف می‌شوند؛ بازیابی با proof تازه همان اتصال را برمی‌گرداند.
- `ShopsettingsRequest` نقش مدیر را سمت سرور بررسی می‌کند و «تعلیق/بازیابی اتصال» را فقط با proof معتبر همان نشست و همان کانال انجام می‌دهد. `PanelConfirmation` نیز نقش `administrator` را در سطح کنترل‌کننده‌های حساس اعمال می‌کند.
- `table.php` جدول `admin_sensitive_proof` و ستون‌های تعلیق `seller_bot_registry` را به‌صورت افزایشی نصب می‌کند.

## آزمون واقعی HTTP و پایگاه

`scripts/tests/admin-contract-access.php` روی سرور واقعی PHP، ورود واقعی پنل (`panel/login.php`)، صفحات واقعی پنل و مسیر واقعی وب‌هوک `SellerBot::run` اجرا می‌شود؛ همهٔ تست‌ها با `ONLY_FULL_GROUP_BY` و روی هر دو collation اجرا شدند:

- نقش پشتیبانی، فروشنده و مشتری به صفحات قرارداد/درگاه/سلامت و `shopsettings.php` دسترسی ندارند (۴۰۳ و بدون افشای داده)؛ مشتری اجازهٔ ورود به پنل ندارد.
- نشست معمولی مدیر کل بدون احراز دوباره به صفحات حساس ۴۰۳ می‌گیرد؛ رمز اشتباه نشست حساس نمی‌سازد؛ رمز درست نشست مستقل می‌سازد و نشست دیگر مدیر آن را به اشتراک نمی‌گذارد.
- proof در نشست دیگر، کانال دیگر، پس از لغو و پس از انقضا رد می‌شود و هیچ تغییری در اتصال ایجاد نمی‌کند.
- تعلیق واقعی ربات انتخاب‌شده را `suspended` می‌کند، ربات دوم را دست‌نخورده می‌گذارد، وب‌هوک تعلیق‌شده هیچ فراخوانی Telegram ایجاد نمی‌کند و تکرار proof ۴۰۳ می‌گیرد؛ بازیابی با proof تازه اتصال را فعال و ارسال وب‌هوک را دوباره برقرار می‌کند.
- نشست حساس جداگانه منقضی می‌شود، به هش رمز/نقش گره خورده و کنترل نقش در لایهٔ کنترل‌کننده نیز برای حساب پشتیبانی رد می‌شود.

خروجی‌ها (PHP 8.2، MariaDB 10.4.32 محلی):

- `php scripts/tests/admin-contract-access.php` با `utf8mb4_unicode_ci` و `utf8mb4_general_ci` و `ONLY_FULL_GROUP_BY` → exit 0: `Admin contract access passed: role isolation, independent re-authentication, one-time proof, suspend and restore webhook effects.`
- `seller-bot-registry.php` با هر دو collation → exit 0
- `managed-bot-request.php`، `managed-bot-provisioning.php`، `managed-bot-connection.php`، `admin-workspace.php` → exit 0
- `owner-credit-routes.php` با هر دو collation، `owner-report.php`، `checkout-drafts.php`، `native-workspace.php` → exit 0
- نصب و اجرای دوبارهٔ `table.php` روی نسخهٔ دورریختنی با پایگاه تازه و سپس حذف ستون‌ها/جدول: ستون‌های `suspended_at`/`suspended_by` و جدول `admin_sensitive_proof` در نصب و مهاجرت ساخته شدند → exit 0

## محدودیت و مانع

- آزمون‌های مرورگری CJS محلی (`storefront-p0.cjs` و `seller-bots.cjs`) روی Windows به دلیل محدودیت `symlink()` در محیط محلی اجرا نشدند؛ fixture سمت پنل برای جدول `admin` سازگار شد و منطق مسیر آن‌ها با آزمون HTTP بالا پوشش داده شد. CI لینوکس باید آن‌ها را تأیید کند.
- Production HOLD است؛ هیچ تلگرام واقعی، حساب واقعی، پول واقعی یا تغییر staging انجام نشد. پذیرش AG-05 و A02.06 در staging با مدیر واقعی باقی است.
