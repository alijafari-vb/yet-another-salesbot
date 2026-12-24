<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\DirectCryptoSettings;
use Faoxima\Admin\Web\Pages\FinancePage;
use Faoxima\Admin\Web\Pages\PanelSettings;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Payments\Crypto\ManualCrypto;
use Faoxima\Services\Subscriptions\ServiceSearch;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';

$admin = Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
$sections = array_filter(PanelSettings::sections(), static fn (array $section): bool => $section[2] === 'payment');
$selected = is_string($_GET['section'] ?? null) && isset($sections[$_GET['section']]) ? $_GET['section'] : 'cards';
$section = $sections[$selected];
$sectionUrl = 'finance.php?section=' . rawurlencode($selected);
$_SESSION['panel_settings_key'] ??= bin2hex(random_bytes(32));
$sessionKey = $_SESSION['panel_settings_key'];
$flashKey = 'panel_finance_flash';
$flash = $_SESSION[$flashKey] ?? null;
unset($_SESSION[$flashKey]);

$error = '';
$cardError = '';
$cryptoError = '';
$cryptoWallets = [];
$cryptoReady = false;
$cards = [];
$editing = null;
$cardParam = $_GET['card'] ?? null;
$adding = $cardParam === 'new';
if ($selected === 'cards') {
    try {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_card'])) {
            $savedId = FinancePage::saveCard($pdo, $_POST, $admin, $sessionKey);
            $_SESSION[$flashKey] = ($_POST['card_id'] ?? '') === '' ? 'کارت اضافه شد.' : 'اطلاعات کارت ذخیره شد.';
            header('Location: ' . $sectionUrl . '&card=' . rawurlencode($savedId), true, 303);
            exit;
        }
    } catch (InvalidArgumentException $exception) {
        $cardError = $exception->getMessage();
        http_response_code(422);
    } catch (Throwable $exception) {
        error_log('[panel card save] ' . $exception::class . ' ' . $exception->getCode());
        $cardError = 'ذخیرهٔ کارت ممکن نشد.';
        http_response_code(503);
    }
    try {
        $cards = FinancePage::cards($pdo);
        if ($cardParam !== null && !$adding) {
            $selectedId = ServiceSearch::numericId($cardParam);
            $editing = $selectedId === null ? null : (array_column($cards, null, 'id')[$selectedId] ?? null);
            if ($editing === null && $cardError === '') {
                $cardError = 'کارت انتخاب‌شده پیدا نشد.';
                http_response_code(404);
            }
        }
    } catch (Throwable $exception) {
        error_log('[panel card list] ' . $exception::class . ' ' . $exception->getCode());
        $cardError = 'فهرست کارت‌ها از پایگاه داده خوانده نشد.';
        http_response_code(503);
    }
}
if ($selected === 'crypto') {
    try {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_crypto_wallet'])) {
            DirectCryptoSettings::save($pdo, $_POST, $sessionKey, $admin);
            $_SESSION[$flashKey] = 'تنظیمات کیف پول ذخیره شد.';
            header('Location: ' . $sectionUrl, true, 303);
            exit;
        }
    } catch (InvalidArgumentException $exception) {
        $cryptoError = $exception->getMessage();
        http_response_code(422);
    } catch (Throwable $exception) {
        error_log('[panel crypto wallet save] ' . $exception::class . ' ' . $exception->getCode());
        $cryptoError = 'ذخیرهٔ کیف پول ممکن نشد.';
        http_response_code(503);
    }
    try {
        $cryptoWallets = DirectCryptoSettings::wallets($pdo);
        $cryptoReady = ManualCrypto::crypto_active_wallets($pdo) !== [];
    } catch (Throwable $exception) {
        error_log('[panel crypto wallet list] ' . $exception::class . ' ' . $exception->getCode());
        $cryptoError = 'خواندن کیف پول‌ها ممکن نشد.';
        http_response_code(503);
    }
}
require __DIR__ . '/lib/settings-submit.php';

$navIcons = ['cards' => 'credit-card', 'payments' => 'wallet', 'crypto' => 'wallet', 'limits' => 'sliders', 'keys' => 'key', 'extras' => 'circle-info'];
$all = array_keys($section[3]);
$fieldGroups = match ($selected) {
    'cards' => [
        ['دریافت وجه', ['Cartstatus', 'card_display_mode', 'minbalancecart', 'maxbalancecart'], false],
        ['ارسال و بررسی رسید', ['Cartstatuspv', 'CartDirect', 'checkpaycartfirst', 'sbv_status'], false],
        ['تنظیمات تکمیلی کارت‌به‌کارت', ['autoconfirmcart', 'statuscardautoconfirm', 'helpcart', 'chashbackcart'], true],
    ],
    'limits' => [['شارژ بر اساس گروه کاربر', array_slice($all, 0, 2), false], ['مبالغ هر درگاه', array_slice($all, 2), true]],
    default => [['', $all, false]],
};
$sheetNote = match ($selected) {
    'keys' => 'وضعیت فیلدها از داده‌های ذخیره‌شده می‌آید. فیلد خالی کلید فعلی را حفظ می‌کند. NowPayments در صورت خالی بودن کلید اصلی از کلید قدیمی استفاده می‌کند.',
    'crypto' => 'حداکثرِ صفر یعنی سقف عمومی تعیین نشده است. محدودیت هر کیف پول هم در صدور فاکتور اعمال می‌شود.',
    default => '',
};
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>تنظیمات پرداخت | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <script src="js/theme.js?v=contrast1" defer></script>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw aw-editor">
    <header class="aw-page-title">
        <h1>تنظیمات پرداخت</h1>
        <a class="btn btn-outline" href="reports.php?tab=wallet"><?= Icons::icon('wallet') ?> گزارش گردش کیف پول</a>
    </header>
    <div class="aw-workbench">
        <details class="panel-section-switch" open>
            <summary><span>بخش تنظیمات</span><strong><?= $escape($section[0]) ?></strong><?= Icons::icon('chevron-down') ?></summary>
            <nav class="aw-side-tabs" aria-label="تنظیمات پرداخت">
                <?php foreach ($sections as $key => [$label]): ?>
                    <a href="finance.php?section=<?= $escape($key) ?>"<?= $key === $selected ? ' aria-current="page"' : '' ?>>
                        <?= Icons::icon($navIcons[$key]) ?><span><?= $escape($label) ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>
        </details>
        <div class="aw-workbench__body">
            <?php if ($flash !== null): ?><p class="aw-notice aw-notice--success" role="status"><?= $escape($flash) ?></p><?php endif; ?>
            <?php if ($error !== ''): ?><p class="aw-notice aw-notice--error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
            <?php if ($selected === 'cards'): ?>
                <?php require __DIR__ . '/lib/finance-cards.php'; ?>
            <?php endif; ?>
            <?php if ($selected === 'crypto' && !$cryptoReady && ($values['digistatus'] ?? null) === 'ondigi'): ?>
                <p class="aw-notice" role="status">نمایش روشن است. پس از افزودن یک کیف پول فعال، این روش به مشتریان نشان داده می‌شود.</p>
            <?php endif; ?>
            <?php require __DIR__ . '/lib/settings-sheet.php'; ?>
            <?php if ($selected === 'crypto'): ?>
                <?php require __DIR__ . '/lib/finance-crypto.php'; ?>
            <?php endif; ?>
        </div>
    </div>
</div></main></div></body></html>
