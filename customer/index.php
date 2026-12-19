<?php

declare(strict_types=1);

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");

if (getenv('FAOXIMA_CUSTOMER_IDENTITY_STAGING') !== '1') {
    http_response_code(404);
    exit;
}
if (!in_array($_SERVER['HTTPS'] ?? '', ['on', '1'], true)) {
    http_response_code(403);
    exit;
}
$subject = $_SERVER['FAOXIMA_AUTHENTICATED_SUBJECT'] ?? null;
if (!is_string($subject) || $subject === '' || strlen($subject) > 255) {
    http_response_code(401);
    exit;
}

$telegramApp = getenv('FAOXIMA_CUSTOMER_IDENTITY_TELEGRAM_APP') ?: '';
$browserApi = getenv('FAOXIMA_CUSTOMER_IDENTITY_BROWSER_API') ?: '';
if (preg_match('~\A[A-Za-z][A-Za-z0-9_]{4,31}(?:/[A-Za-z][A-Za-z0-9_]{2,31})?\z~', $telegramApp) !== 1
    || ($browserApi !== '' && preg_match('~\A/[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*(?:\.php)?\z~', $browserApi) !== 1)) {
    http_response_code(503);
    exit;
}
$browserApi = $browserApi ?: '../api/customer-identity.php';
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>حساب مشتری فاکسیما</title>
    <link rel="stylesheet" href="assets/identity.css?v=2">
    <script type="module" src="assets/identity.js?v=2"></script>
</head>
<body>
    <header class="topbar"><span class="brand-mark" aria-hidden="true">F</span> فاکسیما</header>
    <main id="identity" data-api="<?= htmlspecialchars($browserApi, ENT_QUOTES, 'UTF-8') ?>"
        data-telegram-app="<?= htmlspecialchars($telegramApp, ENT_QUOTES, 'UTF-8') ?>">
        <section class="identity-card" aria-labelledby="page-title">
            <h1 id="page-title" tabindex="-1">اتصال حساب تلگرام</h1>
            <p id="description">در حال بررسی وضعیت حساب…</p>
            <p id="feedback" role="status"></p>

            <form id="new" hidden novalidate>
                <label for="telegram-id">شناسهٔ عددی تلگرام</label>
                <input id="telegram-id" dir="ltr" type="text" inputmode="numeric" autocomplete="off" maxlength="16"
                    placeholder="123456789" aria-describedby="id-hint" required>
                <p id="id-error" class="field-error" hidden>شناسهٔ عددی معتبر تلگرام را وارد کنید.</p>
                <p class="hint" id="id-hint">شناسهٔ حسابی را وارد کنید که در ربات فاکسیما استفاده می‌کنید.</p>
                <button class="primary" type="submit">ساخت پیوند اتصال</button>
            </form>

            <div id="pending" class="actions" hidden>
                <dl class="request-data">
                    <div><dt>شناسهٔ تلگرام</dt><dd><bdi id="pending-id" dir="ltr"></bdi></dd></div>
                    <div><dt>کد تطبیق</dt><dd><bdi id="match-code" dir="ltr"></bdi></dd></div>
                </dl>
                <a id="open-telegram" class="primary" target="_blank" rel="noopener noreferrer">باز کردن تلگرام</a>
                <button id="complete" class="secondary" type="button">بررسی تأیید تلگرام</button>
                <button id="cancel" class="quiet" type="button">لغو درخواست</button>
            </div>

            <div id="linked" class="actions" hidden>
                <button id="issue" class="primary" type="button">ورود به حساب وب</button>
            </div>

            <div id="connected" class="actions" hidden>
                <dl class="request-data"><div><dt>شناسهٔ تلگرام</dt><dd><bdi id="connected-id" dir="ltr"></bdi></dd></div></dl>
                <button id="logout" class="secondary" type="button">خروج از حساب وب</button>
            </div>

            <div id="retry" class="actions" hidden>
                <button id="retry-status" class="secondary" type="button">بررسی دوباره</button>
            </div>
            <noscript><p>برای ادامه، جاوااسکریپت مرورگر را فعال کنید.</p></noscript>
        </section>
    </main>
</body>
</html>
