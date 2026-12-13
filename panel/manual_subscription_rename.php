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

$subscription = $_GET['subscription'] ?? null;
$validSubscription = is_string($subscription) && ManualSales::validId($subscription);
$url = 'manual_subscription_rename.php' . ($validSubscription ? '?subscription=' . rawurlencode($subscription) : '');
$back = 'manual_sales.php?tab=subscriptions' . ($validSubscription ? '&subscription=' . rawurlencode($subscription) : '');
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$notices = [
    'confirmed' => 'تغییر نام تأیید شد و نام فعلی اشتراک به‌روز شد.',
    'rejected' => 'پنل تغییر نام را رد کرد. نام فعلی اشتراک را بررسی کنید.',
    'review' => 'نتیجهٔ تغییر نام هنوز تأیید نشده است. وضعیت را بدون ارسال دوبارهٔ درخواست بررسی کنید.',
    'stale' => 'تأیید قبلی معتبر نیست. اگر اشتراک در دسترس است، دوباره پیش‌نمایش بگیرید.',
    'unavailable' => 'این درخواست قابل انجام نیست. هویت، وضعیت اشتراک یا دسترسی پنل را بررسی کنید.',
];
$action = $_POST['_action'] ?? null;
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$state = 'unavailable';
$workspace = $preview = null;
$nonce = '';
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
                $preview = $pending['intent'];
                $nonce = $preview['id'];
                $state = 'preview';
            }
        }
    } catch (Throwable) {
        $workspace = null;
    }
}
$notice = $matches($flash) ? ($notices[$flash['state']] ?? '') : '';
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>تغییر نام اشتراک دستی</title>
<style>
:root { color-scheme: light; font-family: system-ui, sans-serif; background: #f0f4f8; color: #17233c; }
body { margin: 0; }
main { box-sizing: border-box; max-width: 46rem; margin: clamp(1rem, 6vw, 4rem) auto; padding: 0 1rem; }
section { padding: clamp(1rem, 4vw, 2rem); background: white; border: 1px solid #d5deeb; border-radius: 1rem; }
h1 { margin-block: 0 1rem; font-size: clamp(1.35rem, 4vw, 1.8rem); }
a { color: #16409e; }
form { display: grid; gap: .75rem; margin-block-start: 1rem; }
input, button { box-sizing: border-box; font: inherit; padding: .6rem .8rem; border-radius: .55rem; }
input { width: 100%; border: 1px solid #737f97; color: inherit; background: white; }
button { justify-self: start; border: 1px solid #12377f; background: #17438e; color: white; cursor: pointer; }
:focus-visible { outline: 3px solid #b65b00; outline-offset: 3px; }
.notice { padding: .75rem 1rem; background: #f1f5ff; border-inline-start: .25rem solid #2c52a0; }
dl { display: grid; grid-template-columns: minmax(0, auto) minmax(0, 1fr); gap: .45rem .8rem; }
dd { margin: 0; overflow-wrap: anywhere; }
nav { margin-block-end: 1rem; }
</style>
</head>
<body>
<main data-rename-state="<?= $escape($state) ?>">
<nav aria-label="اشتراک"><a href="<?= $escape($back) ?>">بازگشت به اشتراک‌های دستی</a></nav>
<section aria-labelledby="rename-heading">
<h1 id="rename-heading">تغییر نام اشتراک دستی</h1>
<?php if ($notice !== ''): ?><p class="notice" role="status"><?= $escape($notice) ?></p><?php endif; ?>
<?php if ($workspace === null): ?>
<p>تغییر نام برای این اشتراک در دسترس نیست.</p>
<?php else: ?>
<dl><dt>نام فعلی</dt><dd><bdi><?= $escape($workspace['username']) ?></bdi></dd>
<?php if ($state === 'preview' || $state === 'review'): ?>
<dt>نام درخواستی</dt><dd><bdi><?= $escape(($preview ?? $operation)['new_name']) ?></bdi></dd>
<?php endif; ?>
</dl>
<?php if ($state === 'review'): ?>
<?php if ($notice === ''): ?><p class="notice"><?= $escape($notices['review']) ?></p><?php endif; ?>
<form method="post" action="<?= $escape($url) ?>">
<?= Csrf::fx_csrf_field() ?>
<input type="hidden" name="_action" value="recover">
<input type="hidden" name="intent" value="<?= $escape($recoverNonce) ?>">
<button type="submit">بررسی وضعیت در پنل</button>
</form>
<?php elseif ($preview !== null): ?>
<p>تأیید، نام اشتراک را در Rebecca تغییر می‌دهد. ممکن است لینک اشتراک عوض شود.</p>
<form method="post" action="<?= $escape($url) ?>">
<?= Csrf::fx_csrf_field() ?>
<input type="hidden" name="_action" value="confirm">
<input type="hidden" name="intent" value="<?= $escape($nonce) ?>">
<button type="submit">تأیید تغییر نام</button>
</form>
<?php else: ?>
<form method="post" action="<?= $escape($url) ?>">
<?= Csrf::fx_csrf_field() ?>
<input type="hidden" name="_action" value="preview">
<label for="rename-new">نام جدید</label>
<input id="rename-new" name="new_name" dir="ltr" minlength="3" maxlength="32" pattern="[a-zA-Z0-9._@\-]{3,32}" required autocomplete="off" spellcheck="false">
<button type="submit">پیش‌نمایش تغییر نام</button>
</form>
<?php endif; ?>
<?php endif; ?>
</section>
</main>
</body>
</html>
