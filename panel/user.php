<?php

use Faoxima\Admin\Web\Pages\UserProfile;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;

require_once __DIR__ . '/../src/bootstrap.php';
$adminWebPage = 'user.php';

// legacy runtime bootstrap (global scope): session settings, config.php, ad_boot.php and library loads
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_httponly', '1');
\Faoxima\Admin\Web\Support\Csrf::fx_session_start();
require_once __DIR__ . '/../config.php';
if (!@include_once __DIR__ . '/lib/ad_boot.php') { http_response_code(503); header('Retry-After: 3600'); exit; }
require_once __DIR__ . '/lib/csrf.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../jdf.php';

if (\Faoxima\Admin\Web\Pages\UserRequest::handle(
        _csrf: $_csrf,
        act: $act,
        adminnumber: $adminnumber ?? null,
        agent_display: $agent_display,
        otherservice: $otherservice,
        paymentreports: $paymentreports,
        pdo: $pdo ?? null,
        profileView: $profileView,
        query: $query,
        section: $section,
        setting: $setting,
        st: $st,
        status: $status,
        status_class: $status_class,
        status_label: $status_label,
        user: $user,
        userCodes: $userCodes,
        userGiftCodes: $userGiftCodes,
        value: $value
    ) !== true) {
    unset($adminWebPage);
    return;
}

unset($adminWebPage);

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$num = static fn (int $value): string => Pagination::fx_persian_num(number_format($value, 0, '.', '٬'));
$userId = (string) $user['id'];
$username = trim((string) $user['username']);
$archived = !empty($user['activity_archive']);
$balance = (int) ($user['Balance'] ?? 0);
$balanceLabel = ltrim($num($balance), '-');
$listContext = UserProfile::listContext($_GET);
$listUrl = 'users.php' . ($listContext === [] ? '' : '?' . http_build_query($listContext, '', '&', PHP_QUERY_RFC3986));
$profileUrl = static fn (string $view = 'overview', string $fragment = ''): string => UserProfile::url($userId, $listContext, $view, $fragment);
$profileAction = $profileUrl($profileView);
$profileSubscriptionFilters = array_filter(
    array_intersect_key($_GET, array_flip(['profile_sub_status', 'profile_sub_sort'])),
    static fn (mixed $value): bool => is_string($value) && strlen($value) <= 40
);
$profileMessageFeedback = $_SESSION['user_message_feedback'] ?? null;
if (($profileMessageFeedback[0] ?? null) === $userId) {
    unset($_SESSION['user_message_feedback']);
} else {
    $profileMessageFeedback = null;
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>مدیریت کاربر <?= $escape($username === '' ? $userId : $username) ?> | پنل فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/subscriptions.css?v=6">
    <link rel="stylesheet" href="css/activity.css?v=contrast1">
    <link rel="stylesheet" href="css/user-profile.css?v=1">
    <script src="js/theme.js?v=contrast1" defer></script>
    <script src="js/money-input.js?v=fx1" defer></script>
    <script src="js/user-profile.js?v=2" defer></script>
</head>
<body class="fx-user-detail">
<section id="container">
    <?php require __DIR__ . '/header.php'; ?>
    <main id="main-content">
        <div class="wrapper user-profile" data-profile-view="<?= $escape($profileView) ?>">
            <nav class="user-profile-crumb" aria-label="مسیر صفحه">
                <a href="<?= $escape($listUrl) ?>"><?= Icons::icon('arrow-right') ?> فهرست کاربران</a>
                <span>مدیریت کاربر</span>
            </nav>

            <header class="user-profile-hero">
                <div class="user-profile-identity">
                    <span class="user-profile-avatar"><?= Icons::icon('user') ?></span>
                    <div class="user-profile-name">
                        <div class="user-profile-title">
                            <h1><?php if ($username !== ''): ?><a href="https://t.me/<?= rawurlencode(ltrim($username, '@')) ?>" target="_blank" rel="noopener noreferrer" aria-label="مشاهدهٔ <?= $escape($username) ?> در تلگرام"><bdi dir="ltr">@<?= $escape(ltrim($username, '@')) ?></bdi><?= Icons::icon('paper-plane') ?></a><?php else: ?>کاربر <bdi dir="ltr"><?= $escape($userId) ?></bdi><?php endif; ?></h1>
                            <span class="badge <?= $status_class ?>"><?= $status_label ?></span>
                        </div>
                        <?php if (!$archived && $profileView === 'overview'): ?>
                            <p class="user-profile-mobile-balance">
                                <?= $balance < 0 ? 'بدهی کیف پول' : 'ماندهٔ کیف پول' ?>
                                <strong data-negative="<?= $balance < 0 ? 'true' : 'false' ?>"><bdi><?= $balanceLabel ?></bdi> تومان</strong>
                            </p>
                        <?php endif; ?>
                        <div class="user-profile-meta">
                            <?php if (!$archived): ?><span><?= $escape($agent_display) ?></span><?php endif; ?>
                            <span class="user-profile-id">شناسهٔ تلگرام <bdi dir="ltr"><?= $escape($userId) ?></bdi>
                                <button type="button" class="user-profile-copy" data-copy-user="<?= $escape($userId) ?>" aria-label="کپی شناسهٔ تلگرام" title="کپی شناسهٔ تلگرام"><?= Icons::icon('copy') ?></button>
                            </span>
                            <span class="user-profile-copy-status" role="status"></span>
                        </div>
                    </div>
                </div>
                <?php if (!$archived): ?>
                    <div class="user-profile-hero-actions">
                        <?php if ($__hdr_can_manage_subscriptions && $profileView === 'overview'): ?>
                            <button type="button" class="btn btn-primary" data-profile-dialog="modal-add-balance" aria-haspopup="dialog"><?= Icons::icon('plus') ?> افزایش موجودی</button>
                            <button type="button" class="btn btn-outline" data-profile-dialog="modal-low-balance" aria-haspopup="dialog"><?= Icons::icon('minus') ?> کسر موجودی</button>
                        <?php endif; ?>
                        <button type="button" class="btn btn-outline" data-profile-dialog="modal-send-msg" aria-haspopup="dialog"><?= Icons::icon('message') ?> ارسال پیام</button>
                    </div>
                <?php endif; ?>
            </header>

            <?php if ($profileMessageFeedback): ?>
                <p class="user-profile-feedback" data-result="<?= $profileMessageFeedback[1] ? 'ok' : 'error' ?>" role="status"><?= $escape($profileMessageFeedback[2]) ?></p>
            <?php endif; ?>

            <?php if ($__hdr_can_manage_subscriptions && !$archived): ?>
                <nav class="user-profile-nav" aria-label="بخش‌های مدیریت کاربر">
                    <?php foreach (UserProfile::VIEWS as $view => [$label, $icon]): ?>
                        <a href="<?= $escape($profileUrl($view)) ?>"<?= $view === $profileView ? ' aria-current="page"' : '' ?>><?= Icons::icon($icon) ?> <?= $label ?></a>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>

            <?php if ($profileView === 'overview'): ?>
                <div class="user-profile-overview">
                    <div class="user-profile-primary">
                        <?php if ($__hdr_can_manage_subscriptions): ?>
                            <?php require __DIR__ . '/lib/subscriptions/profile.php'; ?>
                        <?php endif; ?>
                        <?php require __DIR__ . '/lib/user-profile/links.php'; ?>
                    </div>
                    <?php require __DIR__ . '/lib/user-profile/account.php'; ?>
                </div>
            <?php elseif ($profileView === 'settings'): ?>
                <?php require __DIR__ . '/lib/user-profile/settings.php'; ?>
            <?php else:
                $activityUser = $userId;
                $activityInvoice = '';
                $activityPath = 'user.php';
                $activityScope = ['id' => $userId, 'profile_view' => $profileView] + $listContext + $profileSubscriptionFilters;
                if ($profileView === 'wallet') {
                    $activityFixedSource = 'wallet_ledger';
                    require __DIR__ . '/lib/user-profile/wallet.php';
                }
                require __DIR__ . '/lib/activity/timeline.php';
            endif; ?>
        </div>
    </main>
</section>
<?php if (!$archived) require __DIR__ . '/lib/user-profile/dialogs.php'; ?>
</body>
</html>
