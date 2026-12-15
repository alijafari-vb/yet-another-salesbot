<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSubscriptionRename as Rename;
use Faoxima\Admin\Web\Support\Csrf;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
$admin = Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
$actor = (string) $admin['id_admin'];
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$subscription = $_GET['subscription'] ?? null;
$validSubscription = is_string($subscription) && ManualSales::validId($subscription);
$fromPerson = $_GET['from_person'] ?? null;
$context = $validSubscription ? ['subscription' => $subscription] : [];
if ($validSubscription && is_string($fromPerson) && ManualSales::validId($fromPerson)) {
    $context['from_person'] = $fromPerson;
}
$url = 'manual_subscription_rename.php' . ($context ? '?' . http_build_query($context) : '');
$back = 'manual_sales.php?' . http_build_query(['tab' => 'subscriptions'] + $context);
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$notices = [
    'confirmed' => 'تغییر نام تأیید شد و نام فعلی اشتراک به‌روز شد.',
    'rejected' => 'پنل تغییر نام را رد کرد. نام فعلی اشتراک را بررسی کنید.',
    'review' => 'نتیجهٔ تغییر نام هنوز تأیید نشده است. وضعیت را بدون ارسال دوبارهٔ درخواست بررسی کنید.',
    'stale' => 'تأیید قبلی معتبر نیست. اگر اشتراک در دسترس است، دوباره پیش‌نمایش بگیرید.',
    'unavailable' => 'این درخواست قابل انجام نیست. هویت، وضعیت اشتراک یا دسترسی پنل را بررسی کنید.',
];
$action = $_POST['_action'] ?? null;
$editRequested = ($_GET['edit'] ?? null) === '1';
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$state = 'unavailable';
$workspace = $preview = null;
$nonce = '';
$editName = null;
$recoverNonce = '';
$flash = $_SESSION['fx_rename_flash'] ?? null;
$pending = $_SESSION['fx_rename_intent'] ?? null;
$recovery = $_SESSION['fx_rename_recovery'] ?? null;
$matches = static fn ($value): bool => is_array($value) && ($value['actor'] ?? null) === $actor
    && ($value['subscription'] ?? null) === $subscription && ($value['expires'] ?? 0) > time();

if ($post) {
    Csrf::fx_csrf_guard();
    $state = 'stale';
    try {
        if (!$validSubscription || !in_array($action, ['preview', 'confirm', 'recover'], true)) {
            throw new InvalidArgumentException('rename_invalid_request');
        }
        if ($action === 'preview') {
            unset($_SESSION['fx_rename_intent']);
            $name = $_POST['new_name'] ?? null;
            if (!Rename::validName($name)) {
                throw new InvalidArgumentException('rename_invalid_name');
            }
            $intent = Rename::preview($pdo, $subscription, $actor, $name);
            $_SESSION['fx_rename_intent'] = ['actor' => $actor, 'subscription' => $subscription, 'expires' => time() + 300, 'intent' => $intent];
            $state = '';
        } else {
            $entry = $action === 'confirm' ? $pending : $recovery;
            $expected = $action === 'confirm' ? ($entry['intent']['id'] ?? '') : ($entry['nonce'] ?? '');
            $token = $_POST['intent'] ?? null;
            if ($matches($entry) && is_string($token) && hash_equals($expected, $token)) {
                unset($_SESSION[$action === 'confirm' ? 'fx_rename_intent' : 'fx_rename_recovery']);
                // Commit the one-time token consumption before provider I/O.
                session_write_close();
                try {
                    $state = $action === 'confirm' ? Rename::apply($pdo, $entry['intent'])
                        : Rename::recover($pdo, $subscription, $entry['operation'], $actor);
                    if ($state === 'attempted') {
                        $state = 'review';
                    }
                } finally {
                    Csrf::fx_session_start();
                }
            }
        }
    } catch (Throwable) {
        $state = 'unavailable';
    }
    $_SESSION['fx_rename_flash'] = ['actor' => $actor, 'subscription' => $subscription, 'expires' => time() + 120, 'state' => $state];
    header('Location: ' . $url, true, 303);
    exit;
}

if ($matches($flash)) {
    unset($_SESSION['fx_rename_flash']);
}
if ($validSubscription) {
    try {
        $workspace = Rename::workspace($pdo, $subscription);
        $operation = $workspace['operation'];
        if (in_array($operation['state'] ?? null, ['attempted', 'review'], true)) {
            $state = 'review';
            $recoverNonce = bin2hex(random_bytes(16));
            $_SESSION['fx_rename_recovery'] = [
                'actor' => $actor, 'subscription' => $subscription, 'expires' => time() + 300, 'operation' => $operation['id'], 'nonce' => $recoverNonce,
            ];
        } else {
            $state = $operation['state'] ?? 'ready';
            if ($matches($pending) && $pending['intent']['old_name'] === $workspace['username']) {
                if ($editRequested) {
                    $editName = $pending['intent']['new_name'];
                } else {
                    $preview = $pending['intent'];
                    $nonce = $preview['id'];
                    $state = 'preview';
                }
            }
        }
    } catch (Throwable) {
        $workspace = null;
    }
}
$notice = $matches($flash) ? ($notices[$flash['state']] ?? '') : '';
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>تغییر نام اشتراک دستی</title>
<link rel="stylesheet" href="css/theme.css?v=contrast1">
<link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
<link rel="stylesheet" href="css/manual-sales.css?v=3">
<script src="js/theme.js?v=contrast1" defer></script>
</head>
<body>
<main id="main-content" data-rename-state="<?= $escape($state) ?>"><div class="wrapper aw ms-workspace">
<nav class="aw-filter__actions" aria-label="مسیر تغییر نام">
    <a href="manual_sales.php?tab=subscriptions">اشتراک‌های دستی</a>
    <?php if ($validSubscription): ?><a href="<?= $escape($back) ?>">بازگشت به جزئیات اشتراک</a><?php endif; ?>
    <span aria-current="page">تغییر نام</span>
</nav>
<section class="aw-card" aria-labelledby="rename-heading">
<h1 id="rename-heading" tabindex="-1"<?= $editName === null ? ' autofocus' : '' ?>>تغییر نام اشتراک دستی</h1>
<?php if ($notice !== ''): ?><p class="aw-notice" role="status"><?= $escape($notice) ?></p><?php endif; ?>
<?php if ($workspace === null): ?>
<p>تغییر نام برای این اشتراک در دسترس نیست.</p>
<?php else: ?>
<dl class="ms-facts">
<div><dt>نام فعلی</dt><dd><bdi><?= $escape($workspace['username']) ?></bdi></dd></div>
<div><dt>کد اشتراک در دفتر دستی</dt><dd><bdi><?= $escape($subscription) ?></bdi></dd></div>
<?php if ($state === 'preview' || $state === 'review'): ?>
<div><dt>نام درخواستی</dt><dd><bdi><?= $escape(($preview ?? $operation)['new_name']) ?></bdi></dd></div>
<?php endif; ?>
</dl>
<?php if ($state === 'review'): ?>
<?php if ($notice === ''): ?><p class="aw-notice"><?= $escape($notices['review']) ?></p><?php endif; ?>
<form class="aw-form" method="post" action="<?= $escape($url) ?>">
<?= Csrf::fx_csrf_field() ?>
<input type="hidden" name="_action" value="recover">
<input type="hidden" name="intent" value="<?= $escape($recoverNonce) ?>">
<button class="btn btn-primary" type="submit">بررسی وضعیت در پنل</button>
</form>
<?php elseif ($preview !== null): ?>
<p>تأیید، نام اشتراک را در Rebecca تغییر می‌دهد. ممکن است لینک اشتراک عوض شود.</p>
<form class="aw-form" method="post" action="<?= $escape($url) ?>">
<?= Csrf::fx_csrf_field() ?>
<input type="hidden" name="_action" value="confirm">
<input type="hidden" name="intent" value="<?= $escape($nonce) ?>">
<div class="aw-filter__actions">
    <button class="btn btn-primary" type="submit">تأیید تغییر نام</button>
    <a class="btn btn-outline" href="<?= $escape($url . '&edit=1') ?>">ویرایش نام پیشنهادی</a>
</div>
</form>
<?php else: ?>
<form class="aw-form" method="post" action="<?= $escape($url) ?>">
<?= Csrf::fx_csrf_field() ?>
<input type="hidden" name="_action" value="preview">
<label class="aw-field" for="rename-new">نام جدید
<input id="rename-new" name="new_name" dir="ltr"<?= $editName === null ? '' : ' autofocus value="' . $escape($editName) . '"' ?> minlength="3" maxlength="32" pattern="[a-zA-Z0-9._@\-]{3,32}" required autocomplete="off" spellcheck="false"></label>
<button class="btn btn-primary" type="submit">پیش‌نمایش تغییر نام</button>
</form>
<?php endif; ?>
<?php endif; ?>
</section>
</div></main>
</body>
</html>
