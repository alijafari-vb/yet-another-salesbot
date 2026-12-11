<?php

require_once __DIR__ . '/../src/bootstrap.php';
$adminWebPage = 'login.php';

// legacy runtime bootstrap (global scope): session settings, config.php, ad_boot.php and library loads
if (!defined('FAOXIMA_SKIP_BOTAPI_ROUTER')) {
    define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
}


register_shutdown_function(static function () {
    $err = error_get_last();
    if (!$err) return;
    $fatal = [E_ERROR, E_PARSE, E_COMPILE_ERROR, E_CORE_ERROR, E_USER_ERROR];
    if (!in_array($err['type'], $fatal, true)) return;

    while (ob_get_level() > 0) { @ob_end_clean(); }
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
    }
    @error_log('[panel/login] fatal: ' . $err['message'] . ' @ ' . (string)$err['file'] . ':' . (int)$err['line']);
    $msg = 'خطای داخلی رخ داد. جزئیات در لاگ سرور ثبت شد.';
    echo '<!DOCTYPE html><html lang="fa" dir="rtl" data-theme="dark"><meta charset="utf-8">'
       . '<title>خطای سرور</title>'
       . '<body style="font-family:sans-serif;background:#1B1B1D;color:#F4F4F5;padding:32px;">'
       . '<h2>خطای داخلی سرور</h2><pre style="white-space:pre-wrap">' . $msg . '</pre>'
       . '</body></html>';
});

\Faoxima\Admin\Web\Support\Csrf::fx_session_start();
require_once __DIR__ . '/../config.php';
if (!@include_once __DIR__ . '/lib/ad_boot.php') { http_response_code(503); header('Retry-After: 3600'); exit; }
require_once __DIR__ . '/lib/csrf.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../jdf.php';

if (\Faoxima\Admin\Web\Pages\LoginRequest::handle(
        ip_denied: $ip_denied,
        otherreport: $otherreport,
        password: $password,
        pdo: $pdo ?? null,
        result: $result,
        setting: $setting,
        texterrr: $texterrr,
        user_ip: $user_ip,
        username: $username
    ) !== true) {
    unset($adminWebPage);
    return;
}

unset($adminWebPage);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="dark" data-color="blue">
<head>
    <script>
    (function(){try{document.documentElement.setAttribute('data-theme',localStorage.getItem('faoxima_theme')==='light'?'light':'dark');
    var c=localStorage.getItem('faoxima_color');
    if(c)document.documentElement.setAttribute('data-color',c);}catch(e){}})();
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>ورود به پنل مدیریت | فاکسیما</title>
    <link rel="manifest" href="manifest.webmanifest">
    <script src="pwa.js" defer></script>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/ads.css?v=adtheme112">
    <style>
        [data-pwa] { margin-block: .5rem; }
        [data-pwa] [hidden] { display: none !important; }
        [data-pwa-install] { min-block-size: 44px; }
        [data-theme="dark"] .login-page .login-card {
            background: radial-gradient(ellipse at 0% 0%, var(--accent-soft), transparent 65%), var(--surface-1);
        }
    </style>
<script src="js/theme.js?v=contrast1" defer>

</script>
</head>
<body class="login-page">

<?php if ($ip_denied): ?>
    <div class="ip-card">
        <span style="font-size:48px; color: var(--accent);"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('shield-halved', 'svg-icon'); ?></span>
        <h2>دسترسی غیرمجاز</h2>
        <p>IP فعلی شما در لیست IPهای مجاز این حساب قرار ندارد.<br>برای ورود، از IP مجاز استفاده کنید یا تنظیمات IP این حساب را از طریق ربات مدیریت کنید.</p>
        <div class="ip-box"><?php echo htmlspecialchars($user_ip, ENT_QUOTES, 'UTF-8'); ?></div>
    </div>
<?php else: ?>

    <div class="login-card">
        <div class="login-terminal-bar">
            <span class="terminal__lights"><i></i><i></i><i></i></span>
        </div>

        <div class="login-body">
            <h2>پنل مدیریت فاکسیما</h2>
            <p>برای ادامه، اطلاعات حساب خود را وارد کنید.</p>
            <aside data-pwa aria-label="نسخهٔ نصب‌پذیر" hidden>
                <button type="button" class="btn btn-outline" data-pwa-install hidden>نصب پنل مدیریت</button>
                <p data-pwa-offline role="status" hidden>این دستگاه آفلاین است. برای ادامه دوباره به اینترنت وصل شوید.</p>
            </aside>

            <?php if (!empty($texterrr)): ?>
                <div class="alert alert-error">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('circle-exclamation', 'svg-icon'); ?>
                    <span><?php echo htmlspecialchars($texterrr, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            <?php endif; ?>

            <form method="post">
                <?= \Faoxima\Admin\Web\Support\Csrf::fx_csrf_field() ?>
                <div class="form-group">
                    <label class="form-label" for="loginUsername">نام کاربری</label>
                    <div class="input-icon-wrap">
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('user', 'svg-icon'); ?>
                        <input type="text" id="loginUsername" name="username" autocomplete="username" class="form-control" placeholder="نام کاربری..." required autofocus>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="passwordInput">رمز عبور</label>
                    <div class="input-icon-wrap">
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('lock', 'svg-icon'); ?>
                        <input type="password" name="password" autocomplete="current-password" id="passwordInput" class="form-control" placeholder="••••••••" required>
                        <button type="button" class="toggle-pass" onclick="togglePass(this)" aria-controls="passwordInput" aria-label="نمایش رمز">
                            <span id="eye-icon"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('eye', 'svg-icon'); ?></span>
                        </button>
                    </div>
                </div>

                <button type="submit" name="login" class="btn btn-primary btn-block mt-2">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('arrow-left', 'svg-icon'); ?>
                    ورود به پنل
                </button>
            </form>

            <p class="text-muted mt-2" style="font-size:11px;">
                <?php echo \Faoxima\Admin\Web\Support\Icons::icon('circle-info', 'svg-icon'); ?>
                IP شما: <span style="direction:ltr;"><?php echo htmlspecialchars($user_ip, ENT_QUOTES, 'UTF-8'); ?></span>
            </p>

            
            <div id="fxAdBanner" data-endpoint="ad_api.php" data-nonce="<?php echo htmlspecialchars((string)$_SESSION['fx_ad_nonce'], ENT_QUOTES, 'UTF-8'); ?>" hidden></div>

            <div class="login-social" style="display:flex; gap:10px; justify-content:center; margin-top:18px; padding-top:14px; border-top:1px solid var(--border-soft);">
                <a href="https://t.me/faoxima" target="_blank" rel="noopener noreferrer"
                   aria-label="کانال تلگرام فاکسیما"
                   title="کانال تلگرام فاکسیما"
                   style="display:inline-flex; align-items:center; justify-content:center; width:38px; height:38px; border-radius:var(--radius-md); background:var(--accent-soft, rgba(59,130,246,0.12)); color:var(--accent, #3b82f6); transition:transform .15s ease, background .15s ease;"
                   onmouseover="this.style.transform='translateY(-2px)';"
                   onmouseout="this.style.transform='translateY(0)';">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('telegram', 'svg-icon'); ?>
                </a>
                <a href="https://github.com/Mmd-Amir/Faoxima" target="_blank" rel="noopener noreferrer"
                   aria-label="مخزن گیت‌هاب فاکسیما"
                   title="مخزن گیت‌هاب فاکسیما"
                   style="display:inline-flex; align-items:center; justify-content:center; width:38px; height:38px; border-radius:var(--radius-md); background:var(--accent-soft, rgba(59,130,246,0.12)); color:var(--accent, #3b82f6); transition:transform .15s ease, background .15s ease;"
                   onmouseover="this.style.transform='translateY(-2px)';"
                   onmouseout="this.style.transform='translateY(0)';">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('github', 'svg-icon'); ?>
                </a>
            </div>

            <p class="text-muted" style="text-align:center; font-size:11px; margin-top:14px; direction:ltr; font-family:'JetBrains Mono',monospace;">
                <?php
                    $__loginVer = trim((string)@file_get_contents(__DIR__ . '/../version'));
                    if ($__loginVer === '') $__loginVer = '1.3.5';
                    echo 'v' . htmlspecialchars(ltrim($__loginVer, 'vV'), ENT_QUOTES, 'UTF-8');
                ?>
            </p>
        </div>
    </div>

<?php endif; ?>

<?php if (!$ip_denied): ?>
<script src="js/ads.js?v=ad1" defer></script>
<?php endif; ?>
<script>
    var SVG_EYE      = '<svg class="svg-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>';
    var SVG_EYE_SLASH = '<svg class="svg-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>';
    function togglePass(button) {
        var inp = document.getElementById('passwordInput');
        var icn = document.getElementById('eye-icon');
        if (!inp || !icn) return;
        if (inp.type === 'password') {
            inp.type = 'text';
            icn.innerHTML = SVG_EYE_SLASH;
            button.setAttribute('aria-label', 'پنهان کردن رمز');
        } else {
            inp.type = 'password';
            icn.innerHTML = SVG_EYE;
            button.setAttribute('aria-label', 'نمایش رمز');
        }
    }
</script>
</body>
</html>


