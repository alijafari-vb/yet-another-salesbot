<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Admin\Web\Support\PanelSensitive;
use Faoxima\Orders\Checkout\CheckoutChannels;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
if (!@include_once __DIR__ . '/lib/ad_boot.php') { http_response_code(503); exit; }
header('Cache-Control: no-store');
$admin = PanelAccess::current();
if (!is_array($admin)) { http_response_code(403); exit('دسترسی غیرمجاز'); }

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$channels = [];
try {
    $channels = CheckoutChannels::parse(\Faoxima\Orders\Checkout\CheckoutChannelStore::config($pdo ?? null) ?: '{}');
} catch (\InvalidArgumentException | \JsonException) {
    $channels = [];
}
$allowed = ['suspend_bot', 'restore_bot'];
$input = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$next = 'index.php';
if (is_string($input['next'] ?? null)
    && preg_match('/\A([a-z][a-z0-9_]*\.php)(?:\?([A-Za-z0-9_%\-=&.]{0,300}))?\z/', $input['next'], $nextMatch)
    && in_array($nextMatch[1], ['index.php', 'shopsettings.php', 'providers.php', 'finance.php', 'payment.php', 'service_health.php', 'readiness.php', 'maintenance.php'], true)) {
    $next = $nextMatch[1] . (isset($nextMatch[2]) && $nextMatch[2] !== '' ? '?' . $nextMatch[2] : '');
}
$action = is_string($input['action'] ?? null) && in_array($input['action'], $allowed, true) ? $input['action'] : null;
$channel = is_string($input['channel'] ?? null) && isset($channels[$input['channel']]) ? $input['channel'] : null;
$error = '';
$proof = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_proof'])) {
    $cancelAction = is_string($_POST['cancel_action'] ?? null) ? $_POST['cancel_action'] : '';
    $cancelChannel = is_string($_POST['cancel_channel'] ?? null) ? $_POST['cancel_channel'] : '';
    $cancelProof = is_string($_POST['cancel_proof'] ?? null) ? $_POST['cancel_proof'] : '';
    $cancelTarget = 'bot:' . $cancelChannel;
    if (!in_array($cancelAction, $allowed, true) || $cancelChannel === ''
        || !isset($channels[$cancelChannel])
        || !PanelSensitive::cancel($pdo, $admin, session_id(), $cancelAction, $cancelTarget, $cancelProof)) {
        http_response_code(403);
        $error = 'درخواست لغوشده معتبر نبود.';
    } else {
        $_SESSION['shop_save_notice'] = 'درخواست تغییر اتصال لغو شد.';
        header('Location: shopsettings.php#seller-bots', true, 303);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
    try {
        PanelSensitive::verifyPassword($pdo, $admin, $_POST['password']);
        PanelSensitive::grant($_SESSION, $admin);
        if ($action !== null && $channel !== null) {
            $proof = PanelSensitive::issue($pdo, $admin, session_id(), $action, 'bot:' . $channel);
        } elseif ($action !== null || $channel !== null) {
            throw new InvalidArgumentException('عملیات انتخاب‌شده معتبر نیست.');
        } else {
            header('Location: ' . $next, true, 303);
            exit;
        }
    } catch (InvalidArgumentException $exception) {
        http_response_code(422);
        $error = $exception->getMessage();
    }
}

function render_sensitive_head(string $title): void
{
    echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</title>'
        . '<link rel="stylesheet" href="css/theme.css?v=contrast1"><body><main class="wrapper aw">';
}
?>
<?php if ($proof !== null): ?>
    <?php render_sensitive_head('تأیید عملیات حساس'); ?>
    <section class="aw-card">
        <header class="aw-card__head"><h2><?= $action === 'suspend_bot' ? 'تأیید تعلیق اتصال' : 'تأیید بازیابی اتصال' ?></h2></header>
        <p>این تأیید یک‌بارمصرف است و تا <?= (int) (PanelSensitive::PROOF_TTL / 60) ?> دقیقه اعتبار دارد. برای کانال <bdi><?= $escape($channel) ?></bdi> ادامه دهید یا درخواست را لغو کنید.</p>
        <form method="post" action="shopsettings.php" autocomplete="off">
            <?= Csrf::fx_csrf_field() ?>
            <input type="hidden" name="reauth_action" value="<?= $escape($action) ?>">
            <input type="hidden" name="reauth_channel" value="<?= $escape($channel) ?>">
            <input type="hidden" name="reauth_proof" value="<?= $escape($proof) ?>">
            <button type="submit" class="btn btn-primary"><?= $action === 'suspend_bot' ? 'تعلیق اتصال' : 'بازیابی اتصال' ?></button>
        </form>
        <form method="post" action="sensitive.php">
            <?= Csrf::fx_csrf_field() ?>
            <input type="hidden" name="cancel_action" value="<?= $escape($action) ?>">
            <input type="hidden" name="cancel_channel" value="<?= $escape($channel) ?>">
            <input type="hidden" name="cancel_proof" value="<?= $escape($proof) ?>">
            <button type="submit" class="btn btn-outline">لغو درخواست</button>
        </form>
    </section>
<?php else: ?>
    <?php render_sensitive_head('احراز دوباره'); ?>
    <section class="aw-card">
        <header class="aw-card__head"><h2>احراز دوباره مدیر کل</h2></header>
        <?php if ($error !== ''): ?><p class="aw-notice aw-notice--error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
        <p>برای دسترسی به قرارداد، درگاه و سلامت زیرساخت یا تعلیق و بازیابی اتصال، رمز عبور حساب مدیر کل را دوباره وارد کنید. این نشست حساس جدا از نشست معمولی و کوتاه‌مدت است.</p>
        <form method="post" action="sensitive.php" autocomplete="off">
            <?= Csrf::fx_csrf_field() ?>
            <input type="hidden" name="next" value="<?= $escape($next) ?>">
            <?php if ($action !== null): ?><input type="hidden" name="action" value="<?= $escape($action) ?>"><?php endif; ?>
            <?php if ($channel !== null): ?><input type="hidden" name="channel" value="<?= $escape($channel) ?>"><?php endif; ?>
            <label class="aw-field">رمز عبور<input type="password" name="password" required autocomplete="current-password"></label>
            <button type="submit" class="btn btn-primary">تأیید هویت</button>
            <a class="btn btn-outline" href="<?= $escape($next) ?>">بازگشت</a>
        </form>
    </section>
<?php endif; ?>
</main></body></html>
