<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\PanelSettings;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\PanelAccess;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';

$admin = PanelAccess::current();
$sections = PanelSettings::sections();
$selected = is_string($_GET['section'] ?? null) && isset($sections[$_GET['section']]) ? $_GET['section'] : 'bot';
$section = $sections[$selected];
if ($section[2] === 'payment') {
    header('Location: finance.php?section=' . rawurlencode($selected), true, 303);
    exit;
}
$sectionUrl = 'settings.php?section=' . rawurlencode($selected);
$_SESSION['panel_settings_key'] ??= bin2hex(random_bytes(32));
$sessionKey = $_SESSION['panel_settings_key'];
$flashKey = 'panel_settings_flash';
$flash = $_SESSION[$flashKey] ?? null;
unset($_SESSION[$flashKey]);
$error = '';
require __DIR__ . '/lib/settings-submit.php';

$sectionsNav = [
    'bot' => ['ثبت‌نام و دسترسی', 'users'],
    'app' => ['ربات و مینی‌اپ', 'keyboard'],
    'schedule' => ['یادآوری و پایش', 'clock'],
    'reporting' => ['گزارش تلگرام', 'paper-plane'],
];
$activeSection = $selected === 'topics' ? 'reporting' : $selected;
$all = array_keys($section[3]);
$fieldGroups = match ($selected) {
    'bot' => [
        ['دسترسی و ثبت‌نام', array_slice($all, 0, 9), false],
        ['نمایندگی و پشتیبانی', array_slice($all, 9, 6), false],
        ['ضد هرزنامه', array_slice($all, 15), true],
    ],
    'schedule' => [
        ['هشدارها و پایش', ['daywarn', 'volumewarn', 'on_hold_day', 'panel_curl_timeout'], false],
        ['مهلت حذف خودکار اشتراک', ['removedayc', 'cronvolumere'], false],
        ['', ['cron_status'], false],
    ],
    default => [['', $all, false]],
};
$sheetNote = match ($selected) {
    'reporting' => 'با تغییر گروه، شناسهٔ تاپیک‌های قبلی پاک می‌شود.',
    'schedule' => 'هر نوع حذف خودکار را جداگانه روشن کنید. مهلت حجم از نخستین تشخیص اتمام حجم حساب می‌شود. صفر یعنی حذف در نخستین بررسی واجد شرایط. سابقهٔ خرید حفظ می‌شود.',
    default => '',
};
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>تنظیمات ربات و مینی‌اپ | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <link rel="stylesheet" href="css/settings-workspace.css?v=1">
    <script src="js/theme.js?v=contrast1" defer></script>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw aw-editor settings-workspace">
    <header class="aw-page-title panel-workspace-intro">
        <div class="panel-workspace-intro__identity">
            <span class="panel-workspace-intro__icon"><?= Icons::icon('gear') ?></span>
            <div><h1>تنظیمات ربات و مینی‌اپ</h1><p>مدیریت دسترسی، رفتار ربات و گزارش‌های تلگرام</p></div>
        </div>
        <a class="btn btn-outline" href="activity.php?activity_source=panel_settings"><?= Icons::icon('clock') ?> سوابق تغییرات</a>
    </header>
    <div class="aw-workbench">
        <details class="panel-section-switch" open>
            <summary><?= Icons::icon($sectionsNav[$activeSection][1], 'svg-icon settings-section-icon') ?><span><small>بخش تنظیمات</small><strong><?= $escape($sectionsNav[$activeSection][0]) ?></strong></span><?= Icons::icon('chevron-down') ?></summary>
            <nav class="aw-side-tabs" aria-label="تنظیمات ربات و مینی‌اپ">
                <?php foreach ($sectionsNav as $key => [$label, $icon]): ?>
                    <a href="settings.php?section=<?= $escape($key) ?>"<?= $key === $activeSection ? ' aria-current="page"' : '' ?>>
                        <span class="settings-section-icon"><?= Icons::icon($icon) ?></span><span><?= $escape($label) ?></span>
                    </a>
                <?php endforeach; ?>
                <a class="aw-side-tabs__link" href="finance.php"><span class="settings-section-icon"><?= Icons::icon('wallet') ?></span><span>تنظیمات پرداخت</span></a>
            </nav>
        </details>
        <div class="aw-workbench__body">
            <?php if ($activeSection === 'reporting'): ?>
                <nav class="aw-subtabs" aria-label="گزارش تلگرام">
                    <a href="settings.php?section=reporting"<?= $selected === 'reporting' ? ' aria-current="page"' : '' ?>>گروه گزارش</a>
                    <a href="settings.php?section=topics"<?= $selected === 'topics' ? ' aria-current="page"' : '' ?>>تاپیک‌ها</a>
                </nav>
            <?php endif; ?>
            <?php if ($flash !== null): ?><p class="aw-notice aw-notice--success" role="status"><?= $escape($flash) ?></p><?php endif; ?>
            <?php if ($error !== ''): ?><p class="aw-notice aw-notice--error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
            <?php require __DIR__ . '/lib/settings-sheet.php'; ?>
        </div>
    </div>
</div></main></div></body></html>
