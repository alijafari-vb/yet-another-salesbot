<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesPeople as People;
use Faoxima\Admin\Reporting\RebeccaInventory;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Pagination;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
$admin = Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
$actor = (string) $admin['id_admin'];
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$e = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$url = static fn (array $query = []): string => 'manual_sales_people.php' . ($query === [] ? '' : '?' . http_build_query($query));
$legacy = static fn (array $query): string => 'manual_sales.php?' . http_build_query($query);
$redirect = static function (array $query = []) use ($url): never {
    header('Location: ' . $url($query), true, 303);
    exit;
};
$input = static function (array $source, string $key): string {
    if (!is_string($source[$key] ?? '')) {
        throw new InvalidArgumentException('input');
    }
    return $source[$key] ?? '';
};
$id = static function (array $source, string $key) use ($input): string {
    $value = $input($source, $key);
    if (!ManualSales::validId($value)) {
        throw new InvalidArgumentException('id');
    }
    return $value;
};
$size = 20;
$maxPage = 5000;
$pageNumber = static function (string $key) use ($input, $maxPage): int {
    $value = $input($_GET, $key);
    if ($value !== '' && (preg_match('/\A[0-9]{1,4}\z/', $value) !== 1 || (int) $value > $maxPage)) {
        throw new InvalidArgumentException('page');
    }
    return (int) $value;
};
$number = static fn (string|int $value): string => Pagination::fx_persian_num(
    preg_replace('/(?<=\d)(?=(?:\d{3})+$)/', '٬', (string) $value)
);
$amount = static fn (string $value): string => '<bdi dir="ltr">'
    . str_replace('٬', '٬<wbr>', $e($number($value))) . '</bdi> تومان';
$providerId = static fn (?string $value): string => $value === null || $value === '' ? 'نامشخص' : $value;
$labels = [
    'unassigned' => 'بدون بدهکار ثبت‌شده', 'orphan' => 'مرجع ناقص', 'conflict' => 'مغایرت اتصال',
    'retired' => 'خارج از دفتر فعال', 'uncertain' => 'نتیجهٔ نامطمئن', 'failed' => 'انجام‌نشده',
    'missing' => 'نگاشت بدون سفارش منبع',
];
$operations = ['create' => 'ایجاد شخص', 'subscription' => 'اتصال اولیهٔ اشتراک', 'debtor' => 'ثبت بدهکار تاریخی سفارش'];
$contextError = 'نشانی یا شناسهٔ واردشده معتبر نیست.';
$unavailable = 'دفتر اشخاص در دسترس نیست. پس از بررسی وضعیت نصب یا اتصال، صفحه را دوباره باز کنید.';
$stale = 'بازبینی معتبر نیست یا قبلاً استفاده شده است. وضعیت فعلی را در پرونده بررسی کنید.';
$flash = $_SESSION['fx_people_flash'] ?? null;
unset($_SESSION['fx_people_flash']);
$ready = false;
$person = $order = $preview = $reconciliation = null;
$identityReview = null;
$identityReviewUnavailable = false;
$rows = $subscriptions = $retainedSubscriptions = $orders = $reviewRows = [];
$personId = $orderId = $review = $search = '';
$filter = 'all';
$includeArchived = ($_GET['ledger'] ?? null) === 'retained';
$ledgerContext = $includeArchived ? ['ledger' => 'retained'] : [];
$archiveHistory = null;
$historyPage = 0;
$directoryArgs = [];
$page = $subscriptionPage = $retainedSubscriptionPage = $orderPage = 0;
$error = '';
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$return = [];
$assignment = [];
$target = $selectedPerson = null;
$assignmentTarget = static function (array $context) use ($pdo): array {
    $target = People::workflowEvidence($pdo, $context['subscription'], $context['order'] ?? null);
    if ($target === null || ($context['assign'] === 'debtor'
            ? $target['order_id'] !== $context['order'] || $target['debtor_state'] !== 'unassigned'
            : !$target['has_delivered'] || $target['has_current'])) {
        throw new DomainException('target');
    }
    return $target;
};
$sourcePage = static fn (array $context): array => isset($context['order'])
    ? ['order' => $context['order']] : ['subscription' => $context['subscription']];

try {
    People::checkWorkspace($pdo);
    $ready = true;
    $now = time();
    $intents = array_filter($_SESSION['fx_people_intents'] ?? [],
        static fn (array $entry): bool => $entry['expires'] >= $now && $entry['actor'] === $actor);
    if ($post) {
        $action = $input($_POST, '_action');
        if ($action === 'confirm') {
            $token = $input($_POST, 'intent');
            $intent = preg_match('/\A[0-9a-f]{48}\z/', $token) ? ($intents[$token] ?? null) : null;
            if ($intent === null) {
                $_SESSION['fx_people_flash'] = ['error', $stale];
                $redirect();
            }
            unset($intents[$token]);
            $_SESSION['fx_people_intents'] = $intents;
            $context = $intent['context'] ?? [];
            if ($context !== []) {
                $return = $context;
                People::requireWorkflowSchema($pdo);
            } elseif (isset($intent['person'])) {
                $return = ['person' => $intent['person']];
            }
            if ($intent['kind'] === 'create') {
                if ($context !== []) $assignmentTarget($context);
                $createdPerson = People::createPerson($pdo, $intent['name']);
                $return = $context === [] ? ['person' => $createdPerson] : $context + ['selected' => $createdPerson];
                $message = 'شخص ایجاد شد.';
            } else {
                $expected = $context === [] ? null : $intent['target'];
                $created = $intent['kind'] === 'subscription'
                    ? People::linkSubscription($pdo, $intent['subscription'], $intent['person'], $actor, $expected)
                    : People::linkOrderDebtor($pdo, $intent['order'], $intent['subscription'], $intent['person'], $actor, $expected);
                $message = $created ? 'انتساب ثبت شد.' : 'این انتساب از قبل ثبت شده است.';
                $return = $context === [] ? ['person' => $intent['person']] : $sourcePage($context);
                if ($context === [] && $intent['kind'] === 'debtor') $return['order'] = $intent['order'];
            }
            $_SESSION['fx_people_flash'] = ['status', $message];
            if ($context !== [] && $intent['kind'] !== 'create') {
                unset($_SESSION['fx_people_flash']);
                $_SESSION['fx_manual_notice'] = $message;
                header('Location: ' . $legacy($return), true, 303);
                exit;
            }
            $redirect($return);
        }
    }

    $assignmentKind = $input($_GET, 'assign');
    if ($assignmentKind !== '') {
        if (!in_array($assignmentKind, ['subscription', 'debtor'], true)
            || array_key_exists('person', $_GET) || array_key_exists('review', $_GET) || array_key_exists('preview', $_GET)
            || ($assignmentKind === 'subscription' && array_key_exists('order', $_GET))) {
            throw new InvalidArgumentException('operation');
        }
        $assignment = ['assign' => $assignmentKind, 'subscription' => $id($_GET, 'subscription')];
        if ($assignmentKind === 'debtor') $assignment['order'] = $id($_GET, 'order');
        $return = $assignment;
        $target = $assignmentTarget($assignment);
    }

    if ($post) {
        if ($action !== 'preview') {
            throw new InvalidArgumentException('operation');
        }
        $kind = $input($_POST, 'kind');
        if (!isset($operations[$kind])) {
            throw new InvalidArgumentException('operation');
        }
        $intent = ['kind' => $kind, 'actor' => $actor, 'expires' => $now + 600];
        if ($assignment !== []) {
            if ($kind !== 'create' && $kind !== $assignment['assign']) throw new InvalidArgumentException('operation');
            $intent['context'] = $assignment;
            $intent['target'] = $target;
        }
        if ($kind === 'create') {
            $intent['name'] = People::normalizeDisplayName($input($_POST, 'name'));
        } else {
            $targetPerson = $assignment === [] ? $id($_GET, 'person') : $id($_POST, 'person');
            $person = People::personSummary($pdo, $targetPerson);
            if ($person === null) {
                throw new DomainException('person');
            }
            if ($assignment === []) {
                $return = ['person' => $targetPerson];
                $subscriptionId = $id($_POST, 'subscription');
                $selectedOrder = $kind === 'debtor' ? $id($_POST, 'order') : null;
                $target = People::assignmentTarget($pdo, $subscriptionId, $selectedOrder);
                if ($target === null || ($target['person_id'] !== null && $target['person_id'] !== $targetPerson)
                    || ($kind === 'debtor' && isset($target['recorded_subscription_id']) && $target['recorded_subscription_id'] !== $subscriptionId)) {
                    throw new DomainException('target');
                }
            } else {
                $subscriptionId = $assignment['subscription'];
                $selectedOrder = $assignment['order'] ?? null;
            }
            $intent += ['person' => $targetPerson, 'name' => $person['display_name'], 'subscription' => $subscriptionId,
                'order' => $selectedOrder, 'target' => $target];
        }
        $token = bin2hex(random_bytes(24));
        $intents[$token] = $intent;
        $_SESSION['fx_people_intents'] = array_slice($intents, -8, null, true);
        $redirect(['preview' => $token]);
    }

    $token = $input($_GET, 'preview');
    if ($token !== '') {
        $preview = preg_match('/\A[0-9a-f]{48}\z/', $token) ? ($intents[$token] ?? null) : null;
        if ($preview === null) {
            $error = $stale;
            http_response_code(404);
        }
    } elseif ($assignment !== []) {
        $page = $pageNumber('page');
        $search = $input($_GET, 'q');
        $selectedPerson = array_key_exists('selected', $_GET) ? People::personSummary($pdo, $id($_GET, 'selected')) : null;
        $rows = People::directory($pdo, $page * $size, $size + 1, $search);
    } else {
        $personId = array_key_exists('person', $_GET) ? $id($_GET, 'person') : '';
        $orderId = array_key_exists('order', $_GET) ? $id($_GET, 'order') : '';
        $review = $input($_GET, 'review');
        if (($review !== '' && (!isset($labels[$review]) || $personId !== '')) || ($orderId !== '' && $personId === '')) {
            throw new InvalidArgumentException('context');
        }
        if ($personId !== '') {
            $directorySearch = $_GET['q'] ?? '';
            $directoryStatus = $_GET['status'] ?? '';
            $directoryPage = $_GET['page'] ?? '';
            $directoryArgs = array_filter([
                'q' => is_string($directorySearch) && strlen($directorySearch) <= 480 ? $directorySearch : '',
                'status' => in_array($directoryStatus, ['debtor', 'settled'], true) ? $directoryStatus : '',
                'page' => is_string($directoryPage) && preg_match('/\A[0-9]{1,4}\z/', $directoryPage)
                    && (int) $directoryPage <= $maxPage ? (int) $directoryPage : 0,
            ], static fn ($value): bool => $value !== '' && $value !== 0) + $ledgerContext;
            $person = People::dossier($pdo, $personId);
            if ($person === null) {
                throw new DomainException('not_found');
            }
            if ($orderId !== '') {
                $order = People::dossierOrder($pdo, $personId, $orderId);
                if ($order === null) {
                    throw new DomainException('not_found');
                }
                if ($order['ledger']['basis'] === 'archived' && $order['attribution'] === 'assigned') {
                    $historyPage = $pageNumber('events');
                    try {
                        $history = People::dossierOrderHistory($pdo, $personId, $orderId, $historyPage);
                        if (($history['order']['ledger']['basis'] ?? null) === 'archived'
                            && $history['order']['attribution'] === 'assigned') {
                            $order = $history['order'];
                            $archiveHistory = $history;
                        }
                    } catch (Throwable $exception) {
                        error_log('[manual people] Archived history ' . $exception::class . ' ' . $exception->getCode());
                    }
                }
                if ($order['state'] !== null) {
                    try {
                        $identityReview = RebeccaInventory::manualReviewUrl($pdo, $order['order_id']);
                    } catch (Throwable $exception) {
                        $identityReviewUnavailable = true;
                        error_log('[manual people] Identity review ' . $exception::class . ' ' . $exception->getCode());
                    }
                }
            } else {
                $subscriptionPage = $pageNumber('subscriptions_page');
                $orderPage = $pageNumber('orders_page');
                $subscriptions = People::subscriptions($pdo, $personId, $subscriptionPage * $size, $size + 1, includeDetails: true);
                if ($includeArchived) {
                    $retainedSubscriptionPage = $pageNumber('retained_subscriptions_page');
                    $retainedSubscriptions = People::dossierSubscriptions($pdo, $personId, $retainedSubscriptionPage * $size, $size + 1);
                }
                $orders = People::dossierOrders($pdo, $personId, offset: $orderPage * $size, limit: $size + 1);
            }
        } elseif ($review !== '') {
            $page = $pageNumber('page');
            $reviewRows = $review === 'missing'
                ? People::missingOrderBindings($pdo, $page * $size, $size + 1)
                : People::reviewOrders($pdo, $review, $page * $size, $size + 1);
        } else {
            $page = $pageNumber('page');
            $search = $input($_GET, 'q');
            $filter = array_key_exists('status', $_GET) ? $input($_GET, 'status') : 'all';
            $directoryArgs = array_filter(['q' => $search, 'status' => $filter === 'all' ? '' : $filter, 'page' => $page],
                static fn ($value): bool => $value !== '' && $value !== 0) + $ledgerContext;
            $rows = People::directoryLedger($pdo, $search, $filter, $page * $size, $size + 1, includeArchived: $includeArchived);
            $reconciliation = People::reconcile($pdo);
        }
    }
} catch (InvalidArgumentException | DomainException $exception) {
    $error = $exception instanceof DomainException ? 'رکورد یا اتصال معتبر در این پرونده پیدا نشد یا وضعیت آن تغییر کرده است.'
        : ($exception->getMessage() === 'manual_person_invalid_name' ? 'نام یا عبارت جست‌وجو معتبر نیست.' : $contextError);
    if ($post) {
        $_SESSION['fx_people_flash'] = ['error', $error];
        $redirect($return);
    }
    http_response_code($exception instanceof DomainException ? 404 : 400);
} catch (Throwable $exception) {
    error_log('[manual people] workspace unavailable ' . $exception::class . ' ' . $exception->getCode());
    $error = $unavailable;
    $ready = false;
    if ($post) {
        $_SESSION['fx_people_flash'] = ['error', 'نتیجهٔ ثبت مشخص نیست. پیش از تلاش دوباره وضعیت فعلی را بررسی کنید.'];
        $redirect($return);
    }
    http_response_code(503);
}

$payment = static fn (array $row): string => match (true) {
    $row['state'] === null => 'نامشخص',
    ($row['ledger']['basis'] ?? null) === 'archived' => match ($row['ledger']['settlement']) {
        'paid' => 'دریافت ثبت‌شده در بایگانی',
        'outstanding' => 'مانده در بایگانی',
        default => 'سفارش بایگانی‌شدهٔ بدون دریافت',
    },
    $row['state'] !== 'delivered' => ManualSales::recordedPayment($row) ?? 'خارج از تسویهٔ فعال',
    $row['amount'] === '0' => 'تسویهٔ بدون دریافت',
    $row['paid_at'] !== null => ManualSales::recordedPayment($row),
    default => 'مانده دارد',
};
$canOpenOrder = static fn (array $row): bool => $row['state'] !== null && $row['state'] !== 'deleted'
    && !in_array($row['evidence'], ['orphan', 'conflict'], true) && (bool) $row['source_subscription_exists']
    && ManualSales::validId($row['order_id']) && ManualSales::validId($row['source_subscription_id'] ?? '');
$paginate = static function (int $current, bool $more, string $key, array $query, string $section = '') use ($url, $e, $maxPage): void {
    if ($current === 0 && !$more) {
        return;
    }
    ?>
    <nav class="aw-filter__actions" aria-label="صفحه‌بندی">
        <?php if ($current > 0): ?><a class="btn btn-outline" rel="prev" href="<?= $e($url([$key => $current - 1] + $query) . $section) ?>">قبلی</a><?php endif; ?>
        <?php if ($more && $current < $maxPage): ?><a class="btn btn-outline" rel="next" href="<?= $e($url([$key => $current + 1] + $query) . $section) ?>">بعدی</a><?php endif; ?>
    </nav>
    <?php
};
$totals = static function (array $values, string $countLabel = 'سفارش‌های فعال') use ($number, $amount): void {
    ?>
    <dl class="ms-facts">
        <div><dt><?= $countLabel ?></dt><dd><?= $number($values['orders']) ?></dd></div>
        <div><dt>مبلغ کل</dt><dd><?= $amount($values['booked']) ?></dd></div>
        <div><dt>مبلغ دارای ثبت تسویه</dt><dd><?= $amount($values['paid']) ?></dd></div>
        <div><dt>مانده</dt><dd><?= $amount($values['outstanding']) ?></dd></div>
    </dl>
    <?php
};
$csrf = Csrf::fx_csrf_field();
$title = match (true) {
    $preview !== null => 'بازبینی ' . $operations[$preview['kind']],
    $assignment !== [] => $assignment['assign'] === 'debtor' ? 'انتخاب بدهکار تاریخی سفارش' : 'انتخاب شخص برای اشتراک',
    $order !== null => 'بدهکار تاریخی سفارش',
    $person !== null => 'پروندهٔ شخص',
    isset($labels[$review]) => 'بازبینی · ' . $labels[$review],
    default => 'اشخاص فروش دستی',
};
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $title ?> | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <link rel="stylesheet" href="css/manual-sales.css?v=3">
    <script src="js/theme.js?v=contrast1" defer></script>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw ms-workspace">
    <nav class="aw-filter__actions" aria-label="مسیر دفتر اشخاص">
        <a href="manual_sales.php">فروش دستی مدیریت</a>
        <?php if ($assignment === [] && $preview === null): ?>
            <a href="manual_sales.php?tab=sale">صدور اشتراک دستی</a>
            <a href="rebecca_inventory.php?view=claims">سوابق هویت ربکا</a>
        <?php endif; ?>
        <?php if ($assignment !== []): ?><a href="<?= $e($legacy($sourcePage($assignment))) ?>">بازگشت به سند فروش دستی</a><?php endif; ?>
        <?php if ($personId !== '' || $review !== '' || $preview !== null): ?><a href="<?= $e($url($directoryArgs)) ?>">فهرست اشخاص</a><?php endif; ?>
        <?php if ($orderId !== '' && $person !== null): ?><a href="<?= $e($url(['person' => $person['id']] + $directoryArgs)) ?>">پروندهٔ شخص</a><?php endif; ?>
    </nav>
    <header class="aw-page-title">
        <h1<?= $error === '' && ($flash === null || $flash[0] !== 'error') ? ' tabindex="-1" autofocus' : '' ?>><?= $title ?></h1>
        <?php if ($reconciliation !== null): ?><a class="btn btn-outline" href="#create-title">ایجاد شخص</a><?php endif; ?>
    </header>
    <?php if ($flash !== null): ?>
        <div class="aw-notice <?= $flash[0] === 'error' ? 'aw-notice--error' : 'aw-notice--success' ?>"
            <?= $flash[0] === 'error' ? 'role="alert" tabindex="-1" autofocus' : 'role="status"' ?>><?= $e($flash[1]) ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="aw-notice aw-notice--error" role="alert" tabindex="-1"<?= $flash === null || $flash[0] !== 'error' ? ' autofocus' : '' ?>>
            <p><?= $e($error) ?></p>
            <?php if (!$ready): ?>
                <a class="btn btn-outline" href="<?= $e($url(array_filter(['person' => $personId, 'review' => $review, 'order' => $orderId,
                    'q' => $search, 'status' => $filter, 'page' => $page, 'subscriptions_page' => $subscriptionPage, 'orders_page' => $orderPage]) + $ledgerContext)) ?>">بازخوانی</a>
            <?php else: ?><a class="btn btn-outline" href="<?= $url() ?>">بازگشت به فهرست</a><?php endif; ?>
        </div>
    <?php elseif ($preview !== null): ?>
        <section class="aw-card">
            <dl class="ms-facts">
                <div><dt>نام شخص</dt><dd><bdi><?= $e($preview['name']) ?></bdi></dd></div>
                <?php if (isset($preview['person'])): ?>
                    <div><dt>شناسهٔ شخص</dt><dd><bdi><?= $e($preview['person']) ?></bdi></dd></div>
                <?php endif; ?>
                <?php if (isset($preview['target'])): ?>
                    <div><dt>کد اشتراک در دفتر دستی</dt><dd><bdi><?= $e($preview['subscription'] ?? $preview['context']['subscription']) ?></bdi></dd></div>
                    <div><dt>نام اشتراک</dt><dd><bdi><?= $e($preview['target']['username']) ?></bdi></dd></div>
                    <div><dt>موقعیت</dt><dd><bdi><?= $e($preview['target']['panel_name']) ?></bdi></dd></div>
                    <div><dt>شناسهٔ حساب در پنل سرویس</dt><dd><bdi><?= $e($providerId($preview['target']['provider_id'])) ?></bdi></dd></div>
                <?php endif; ?>
                <?php if ($previewOrder = ($preview['order'] ?? $preview['context']['order'] ?? null)): ?>
                    <div><dt>کد سفارش</dt><dd><bdi><?= $e($previewOrder) ?></bdi></dd></div>
                <?php endif; ?>
            </dl>
            <p id="intent-effect"><?= match ($preview['kind']) {
                'subscription' => 'این اتصال فقط برای اشتراک جاری ثبت می‌شود. بدهکار سفارش‌های پیشین جداگانه ثبت می‌شود.',
                'debtor' => 'این انتساب فقط بدهکار همین سفارش تحویل‌شده را ثبت می‌کند. مبلغ، وضعیت پرداخت و اتصال جاری اشتراک دست‌نخورده می‌مانند.',
                default => 'شخص جدید مستقل از اشتراک‌ها و شناسه‌های بیرونی ایجاد می‌شود.',
            } ?></p>
            <form method="post" action="<?= $url() ?>" aria-describedby="intent-effect">
                <?= $csrf ?><input type="hidden" name="_action" value="confirm"><input type="hidden" name="intent" value="<?= $e($token) ?>">
                <div class="aw-filter__actions"><button type="submit" class="btn btn-primary">تأیید <?= $operations[$preview['kind']] ?></button>
                    <a class="btn btn-outline" href="<?= $e($url($preview['context']
                        ?? (isset($preview['person']) ? ['person' => $preview['person']] : []))) ?>">بازگشت</a></div>
            </form>
        </section>
    <?php elseif ($assignment !== [] && $target !== null): ?>
        <section class="aw-card">
            <dl class="ms-facts">
                <div><dt>کد اشتراک در دفتر دستی</dt><dd><bdi><?= $e($assignment['subscription']) ?></bdi></dd></div>
                <div><dt>اشتراک</dt><dd><bdi><?= $e($target['username']) ?></bdi></dd></div>
                <div><dt>موقعیت</dt><dd><bdi><?= $e($target['panel_name']) ?></bdi></dd></div>
                <?php if (isset($assignment['order'])): ?>
                    <div><dt>کد سفارش</dt><dd><bdi><?= $e($assignment['order']) ?></bdi></dd></div>
                    <div><dt>مبلغ سفارش</dt><dd><?= $amount($target['amount']) ?></dd></div>
                    <div><dt>وضعیت پرداخت</dt><dd><?= $payment($target) ?></dd></div>
                <?php endif; ?>
            </dl>
        </section>
        <section class="aw-card" aria-labelledby="select-person">
            <h2 id="select-person">اشخاص موجود</h2>
            <form method="get" action="<?= $url() ?>" class="aw-form">
                <?php foreach ($assignment as $key => $value): ?><input type="hidden" name="<?= $e($key) ?>" value="<?= $e($value) ?>"><?php endforeach; ?>
                <label class="aw-field">جست‌وجو با نام یا شناسهٔ شخص<input name="q" maxlength="120" value="<?= $e($search) ?>"></label>
                <div class="aw-filter__actions"><button class="btn btn-outline">جست‌وجو</button></div>
            </form>
            <?php if ($rows === [] && $selectedPerson === null): ?>
                <p>شخصی پیدا نشد.</p>
            <?php else:
                // The newly created person may be outside the current page. Keep them available for explicit preview.
                $choices = array_column(array_slice($rows, 0, $size), null, 'id');
                if ($selectedPerson !== null) $choices = [$selectedPerson['id'] => $selectedPerson] + $choices;
                ?>
                <form method="post" action="<?= $e($url($assignment)) ?>" class="aw-form">
                    <?= $csrf ?><input type="hidden" name="_action" value="preview"><input type="hidden" name="kind" value="<?= $e($assignment['assign']) ?>">
                    <label class="aw-field">شخص موردنظر
                        <select name="person" required>
                            <option value="">انتخاب کنید</option>
                            <?php foreach ($choices as $choice): ?>
                                <?php if (!ManualSales::validId($choice['id'])) continue; ?>
                                <option value="<?= $e($choice['id']) ?>"<?= $choice['id'] === ($selectedPerson['id'] ?? null) ? ' selected' : '' ?>><?= $e($choice['display_name']) ?> · <?= $e($choice['id']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <div class="aw-filter__actions"><button class="btn btn-primary">بازبینی انتساب</button></div>
                </form>
            <?php endif; ?>
            <?php $paginate($page, count($rows) > $size, 'page', $assignment + ['q' => $search]); ?>
        </section>
        <form method="post" action="<?= $e($url($assignment)) ?>" class="aw-card aw-form" aria-labelledby="new-assignment-person">
            <h2 id="new-assignment-person">ایجاد شخص جدید</h2>
            <?= $csrf ?><input type="hidden" name="_action" value="preview"><input type="hidden" name="kind" value="create">
            <label class="aw-field">نام شخص<input name="name" maxlength="120" required></label>
            <div class="aw-filter__actions"><button class="btn btn-outline">بازبینی ایجاد شخص</button></div>
        </form>
    <?php elseif ($order !== null): ?>
        <section class="aw-card" aria-label="جزئیات انتساب">
            <dl class="ms-facts">
                <div><dt>بدهکار ثبت‌شده</dt><dd><bdi><?= $e($person['display_name']) ?></bdi> · <bdi><?= $e($person['id']) ?></bdi></dd></div>
                <div><dt>کد سفارش</dt><dd><bdi><?= $e($order['order_id']) ?></bdi></dd></div>
                <div><dt>شخص فعلی اشتراک</dt><dd>
                    <?php if (ManualSales::validId($order['current_owner_id'] ?? '')): ?>
                        <a href="<?= $e($url(['person' => $order['current_owner_id']] + $directoryArgs)) ?>"><bdi><?= $e($order['current_owner_id']) ?></bdi></a>
                    <?php else: ?>نامشخص<?php endif; ?>
                </dd></div>
                <div><dt>کد اشتراک هنگام ثبت</dt><dd><bdi><?= $e($order['recorded_subscription_id']) ?></bdi></dd></div>
                <div><dt>وضعیت انتساب</dt><dd><?= $labels[$order['evidence']] ?? 'دارای بدهکار ثبت‌شده' ?></dd></div>
                <div><dt>مبلغ سفارش</dt><dd><?= $order['amount'] !== null ? $amount($order['amount']) : 'نامشخص' ?></dd></div>
                <div><dt>وضعیت پرداخت سفارش منبع</dt><dd><?= $payment($order) ?></dd></div>
                <?php if ($order['ledger']['basis'] === 'archived' && $order['attribution'] === 'assigned'): ?>
                    <div><dt>ماندهٔ بایگانی</dt><dd><?= $amount($order['ledger']['outstanding']) ?></dd></div>
                <?php endif; ?>
            </dl>
            <?php if (ManualSales::needsSettlementReview($order)): ?>
                <p class="aw-notice"><?= $e(ManualSales::AMOUNT_REVIEW_REQUIRED) ?></p>
            <?php endif; ?>
            <?php if ($canOpenOrder($order)): ?><p><a class="btn btn-outline" href="<?= $e($legacy(['order' => $order['order_id'], 'from_person' => $personId])) ?>">مشاهدهٔ سفارش و سوابق مالی</a></p><?php endif; ?>
            <?php if ($identityReview !== null): ?><p><a class="btn btn-outline" href="<?= $e($identityReview) ?>">بازبینی هویت و عملیات ربکا</a></p>
            <?php elseif ($identityReviewUnavailable): ?><p class="aw-note">شواهد تطبیق هویت در دسترس نیست.</p><?php endif; ?>
        </section>
        <?php if ($order['ledger']['basis'] === 'archived' && $order['attribution'] === 'assigned'): ?>
            <section class="aw-card" aria-labelledby="archive-history">
                <h2 id="archive-history" tabindex="-1">سوابق مالی بایگانی</h2>
                <?php if ($archiveHistory === null): ?><p>سوابق مالی در دسترس نیست.</p>
                <?php elseif ($archiveHistory['events'] === []): ?><p>در این صفحه سابقه‌ای ثبت نشده است.</p>
                <?php else: ?><ul>
                    <?php foreach ($archiveHistory['events'] as $entry): ?>
                        <li><?= match ($entry['action']) {
                            'received' => 'دریافت ' . $amount($entry['amount']),
                            'reversed' => 'ابطال دریافت ' . $amount(ltrim($entry['amount'], '-')),
                            default => 'اصلاح مبلغ از ' . $amount($entry['old_amount']) . ' به ' . $amount($entry['new_amount']),
                        } ?> · <bdi><?= $e($entry['reason']) ?></bdi></li>
                    <?php endforeach; ?>
                </ul><?php endif; ?>
                <?php $paginate($historyPage, $archiveHistory !== null && $archiveHistory['more'],
                    'events', ['person' => $personId, 'order' => $orderId] + $directoryArgs, '#archive-history'); ?>
            </section>
        <?php endif; ?>
    <?php elseif ($person !== null): ?>
        <section class="aw-card" aria-labelledby="person-title">
            <h2 id="person-title"><bdi><?= $e($person['display_name']) ?></bdi></h2>
            <p>شناسهٔ شخص <bdi><?= $e($personId) ?></bdi></p>
            <h3>جمع سفارش‌های فعال با بدهکار ثبت‌شده</h3>
            <?php $totals($person['active']); ?>
            <h3>جمع دفتر کامل شخص با بایگانی</h3>
            <?php $totals($person['ledger'], 'سفارش‌های تحویل‌شده'); ?>
            <?php if ($person['settlement_review_orders'] > 0): ?>
                <p class="aw-notice"><a href="#orders-title"><?= $number($person['settlement_review_orders']) ?> سفارش نیازمند بررسی تسویه</a></p>
            <?php endif; ?>
        </section>
        <div class="aw-report-grid">
            <form method="post" action="<?= $e($url(['person' => $personId])) ?>" class="aw-card aw-form" aria-labelledby="link-title">
                <h2 id="link-title">اتصال اولیهٔ اشتراک</h2>
                <?= $csrf ?><input type="hidden" name="_action" value="preview"><input type="hidden" name="kind" value="subscription">
                <label class="aw-field">کد اشتراک در دفتر دستی<input name="subscription" dir="ltr" required maxlength="16" pattern="[0-9a-f]{16}"></label>
                <p class="aw-note">برای چند اشتراک، هر کد را جداگانه بازبینی و تأیید کنید.</p>
                <button class="btn btn-primary">بازبینی اتصال</button>
            </form>
            <form method="post" action="<?= $e($url(['person' => $personId])) ?>" class="aw-card aw-form" aria-labelledby="debtor-title">
                <h2 id="debtor-title">ثبت بدهکار تاریخی سفارش</h2>
                <?= $csrf ?><input type="hidden" name="_action" value="preview"><input type="hidden" name="kind" value="debtor">
                <label class="aw-field">کد اشتراک در دفتر دستی<input name="subscription" dir="ltr" required maxlength="16" pattern="[0-9a-f]{16}"></label>
                <label class="aw-field">کد سفارش<input name="order" dir="ltr" required maxlength="16" pattern="[0-9a-f]{16}"></label>
                <p class="aw-note">شخص این پرونده به‌عنوان بدهکار همین سفارش انتخاب می‌شود.</p>
                <button class="btn btn-primary">بازبینی بدهکار</button>
            </form>
        </div>
        <section class="aw-card" aria-labelledby="subscriptions-title">
            <h2 id="subscriptions-title">اتصال‌های جاری اشتراک</h2>
            <p><a href="manual_sales.php?tab=subscriptions">انتخاب اشتراک از دفتر دستی</a></p>
            <?php if ($subscriptions === []): ?><p>در این صفحه اتصالی ثبت نشده است.</p><?php else: ?>
                <ul><?php foreach (array_slice($subscriptions, 0, $size) as $subscription): ?>
                    <li><?php if ($subscription['evidence'] === 'linked' && ManualSales::validId($subscription['subscription_id'])): ?>
                        <a href="<?= $e($legacy(['subscription' => $subscription['subscription_id'], 'from_person' => $personId])) ?>"><bdi><?= $e($subscription['username']) ?></bdi> · <bdi><?= $e($subscription['subscription_id']) ?></bdi></a>
                        <span> · <bdi><?= $e($subscription['panel_name']) ?></bdi> · شناسهٔ پنل <bdi><?= $e($providerId($subscription['provider_id'])) ?></bdi></span>
                    <?php else: ?><bdi><?= $e($subscription['subscription_id']) ?></bdi> · مرجع اشتراک در دسترس نیست<?php endif; ?></li>
                <?php endforeach; ?></ul>
            <?php endif; ?>
            <?php $paginate($subscriptionPage, count($subscriptions) > $size, 'subscriptions_page', ['person' => $personId, 'orders_page' => $orderPage] + $directoryArgs); ?>
        </section>
        <?php if ($includeArchived): ?>
            <section class="aw-card" aria-labelledby="retained-subscriptions-title">
                <h2 id="retained-subscriptions-title" tabindex="-1">اشتراک‌ها در دفتر کامل شخص</h2>
                <?php if ($retainedSubscriptions === []): ?><p>در این صفحه سابقهٔ اشتراکی وجود ندارد.</p><?php else: ?>
                    <ul><?php foreach (array_slice($retainedSubscriptions, 0, $size) as $reference): ?>
                        <li><bdi><?= $e($reference['subscription_id']) ?></bdi>
                            <?php if ($reference['source_exists'] && ManualSales::validId($reference['subscription_id'])): ?>
                                · <a href="<?= $e($legacy(['subscription' => $reference['subscription_id'], 'from_person' => $personId])) ?>"><bdi><?= $e($reference['username']) ?></bdi></a>
                                <?php if ($reference['is_current_owner']): ?> · شخص فعلی همین پرونده است
                                <?php elseif (ManualSales::validId($reference['current_owner_id'] ?? '')): ?>
                                    · شخص فعلی <a href="<?= $e($url(['person' => $reference['current_owner_id']] + $directoryArgs)) ?>"><bdi><?= $e($reference['current_owner_id']) ?></bdi></a>
                                <?php endif; ?>
                            <?php else: ?> · مرجع فعلی در دسترس نیست<?php endif; ?>
                            <br>ماندهٔ کل اشتراک <?= $amount($reference['ledger']['outstanding']) ?>
                            <br>ماندهٔ منتسب به این شخص <?= $amount($reference['attributed']['outstanding']) ?>
                        </li>
                    <?php endforeach; ?></ul>
                <?php endif; ?>
                <?php $paginate($retainedSubscriptionPage, count($retainedSubscriptions) > $size, 'retained_subscriptions_page',
                    ['person' => $personId, 'subscriptions_page' => $subscriptionPage, 'orders_page' => $orderPage] + $directoryArgs,
                    '#retained-subscriptions-title'); ?>
            </section>
        <?php else: ?>
            <p><a class="btn btn-outline" href="<?= $e($url(['person' => $personId, 'ledger' => 'retained'] + $directoryArgs)) ?>#retained-subscriptions-title">مشاهدهٔ دفتر کامل اشتراک‌ها</a></p>
        <?php endif; ?>
        <section class="aw-card" aria-labelledby="orders-title">
            <h2 id="orders-title">سفارش‌های دارای بدهکار تاریخی</h2>
            <p class="aw-note">این سابقه شامل سفارش‌های خارج از دفتر فعال هم می‌شود. اتصال جاری اشتراک جداگانه نمایش داده می‌شود.</p>
            <?php if ($orders === []): ?><p>در این صفحه سفارشی به این شخص منتسب نشده است.</p><?php else: ?>
                <ul><?php foreach (array_slice($orders, 0, $size) as $row): ?>
                    <li><a href="<?= $e($url(['person' => $personId, 'order' => $row['order_id']] + $directoryArgs)) ?>">سفارش <bdi><?= $e($row['order_id']) ?></bdi></a>
                        · <?= $labels[$row['evidence']] ?? $payment($row) ?>
                        <?php if (($row['ledger']['basis'] ?? null) === 'archived' && $row['attribution'] === 'assigned'): ?> · <?= $payment($row) ?><?php endif; ?>
                        <?php if (ManualSales::needsSettlementReview($row)): ?> · تسویه نیازمند بررسی<?php endif; ?>
                        <?php if ($row['amount'] !== null): ?> · <?= $amount($row['amount']) ?><?php endif; ?></li>
                <?php endforeach; ?></ul>
            <?php endif; ?>
            <?php $paginate($orderPage, count($orders) > $size, 'orders_page', ['person' => $personId, 'subscriptions_page' => $subscriptionPage] + $directoryArgs); ?>
        </section>
    <?php elseif ($review !== ''): ?>
        <section class="aw-card" aria-labelledby="review-title">
            <h2 id="review-title"><?= $labels[$review] ?></h2>
            <?php if ($reviewRows === []): ?><p>در این صفحه موردی برای بازبینی نیست.</p><?php else: ?>
                <div class="aw-table-wrap"><table class="aw-table aw-records" role="table" aria-labelledby="review-title">
                    <thead role="rowgroup"><tr role="row"><th scope="col">سفارش</th><th scope="col">کد اشتراک</th><th scope="col">شخص ثبت‌شده</th><th scope="col">مبلغ ثبت‌شده</th></tr></thead>
                    <tbody role="rowgroup"><?php foreach (array_slice($reviewRows, 0, $size) as $row): ?>
                        <tr role="row"><td role="cell" data-label="سفارش"><?php if ($review !== 'missing' && $canOpenOrder($row)): ?>
                            <a href="<?= $e($legacy(['order' => $row['order_id']])) ?>"><bdi><?= $e($row['order_id']) ?></bdi></a>
                        <?php else: ?><bdi><?= $e($row['order_id']) ?></bdi><?php endif; ?></td>
                        <td role="cell" data-label="کد اشتراک"><bdi><?= $e($row['source_subscription_id'] ?? $row['subscription_id'] ?? $row['recorded_subscription_id'] ?? 'نامشخص') ?></bdi>
                            <?php if ($review === 'conflict'): ?><br>هنگام انتساب <bdi><?= $e($row['recorded_subscription_id']) ?></bdi><?php endif; ?></td>
                        <td role="cell" data-label="شخص ثبت‌شده"><bdi><?= $e($row['debtor_id'] ?? $row['person_id'] ?? 'نامشخص') ?></bdi></td>
                        <td role="cell" data-label="مبلغ ثبت‌شده"><?= isset($row['amount']) ? $amount($row['amount']) : 'نامشخص' ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
            <?php $paginate($page, count($reviewRows) > $size, 'page', ['review' => $review]); ?>
        </section>
    <?php elseif ($reconciliation !== null):
        $scopeArgs = array_diff_key($directoryArgs, ['page' => true, 'ledger' => true]);
        ?>
        <section class="aw-card" aria-labelledby="directory-title">
            <h2 id="directory-title">فهرست اشخاص</h2>
            <nav class="aw-tabs" aria-label="مبنای فیلتر مانده">
                <a href="<?= $e($url($scopeArgs)) ?>"<?= !$includeArchived ? ' aria-current="true"' : '' ?>>دفتر فعال</a>
                <a href="<?= $e($url($scopeArgs + ['ledger' => 'retained'])) ?>"<?= $includeArchived ? ' aria-current="true"' : '' ?>>دفتر کامل با بایگانی</a>
            </nav>
            <form class="aw-filter" method="get" action="<?= $url() ?>">
                <?php if ($includeArchived): ?><input type="hidden" name="ledger" value="retained"><?php endif; ?>
                <label class="aw-field">نام یا شناسهٔ شخص<input type="search" name="q" dir="auto" maxlength="120" value="<?= $e($search) ?>"></label>
                <div class="aw-field"><label for="directory-status">وضعیت مانده</label>
                    <select id="directory-status" name="status"><?php foreach (['all' => 'همه', 'debtor' => $includeArchived ? 'دارای مانده در دفتر کامل' : 'دارای بدهی فعال',
                        'settled' => $includeArchived ? 'بدون مانده در دفتر کامل' : 'بدون بدهی فعال'] as $key => $label): ?>
                        <option value="<?= $key ?>"<?= $key === $filter ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
                    </select>
                </div>
                <button class="btn btn-primary">نمایش اشخاص</button>
                <?php if ($search !== '' || $filter !== 'all'): ?><a class="btn btn-outline" href="<?= $e($url($ledgerContext)) ?>">پاک کردن فیلترها</a><?php endif; ?>
            </form>
            <?php if ($rows === []): ?><p role="status">در این صفحه شخصی پیدا نشد.</p><?php else: ?>
                <div class="aw-table-wrap"><table class="aw-table aw-records" role="table" aria-labelledby="directory-title">
                    <thead role="rowgroup"><tr role="row"><th scope="col">شخص</th><th scope="col">ماندهٔ منتسب</th></tr></thead>
                    <tbody role="rowgroup"><?php foreach (array_slice($rows, 0, $size) as $row): ?>
                        <tr role="row"><td role="cell" data-label="شخص"><a href="<?= $e($url(['person' => $row['id']] + $directoryArgs)) ?>"><bdi><?= $e($row['display_name']) ?></bdi><br><small><bdi><?= $e($row['id']) ?></bdi></small></a></td>
                            <td role="cell" data-label="ماندهٔ منتسب"><?= $amount($row['active']['outstanding']) ?><br>
                                <small><?= $row['active']['outstanding'] === '0' ? 'بدون بدهی فعال' : 'دارای بدهی فعال' ?></small>
                                <br>ماندهٔ دفتر کامل <?= $amount($row['ledger']['outstanding']) ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
            <?php $paginate($page, count($rows) > $size, 'page', ['q' => $search, 'status' => $filter] + $ledgerContext); ?>
        </section>
        <div class="aw-report-grid">
            <section class="aw-card" aria-label="کل دفتر فعال"><h2>کل دفتر فعال</h2><?php $totals($reconciliation['active']); ?></section>
            <section class="aw-card" aria-label="منتسب به اشخاص"><h2>منتسب به اشخاص</h2><?php $totals($reconciliation['assigned']); ?></section>
            <section class="aw-card" aria-label="بدون انتساب معتبر"><h2>بدون انتساب معتبر</h2><?php $totals($reconciliation['unassigned']); ?></section>
        </div>
        <div class="aw-report-grid">
            <section class="aw-card" aria-label="کل دفتر با بایگانی"><h2>کل دفتر با بایگانی</h2><?php $totals($reconciliation['ledger'], 'سفارش‌های تحویل‌شده'); ?></section>
            <section class="aw-card" aria-label="فقط بایگانی"><h2>فقط بایگانی</h2><?php $totals($reconciliation['archived'], 'سفارش‌های بایگانی‌شده'); ?></section>
            <section class="aw-card" aria-label="ماندهٔ منتسب و بدون انتساب در دفتر کامل">
                <h2>انتساب در دفتر کامل</h2>
                <dl class="ms-facts">
                    <div><dt>ماندهٔ منتسب</dt><dd><?= $amount($reconciliation['ledger_assigned']['outstanding']) ?></dd></div>
                    <div><dt>ماندهٔ بدون انتساب معتبر</dt><dd><?= $amount($reconciliation['ledger_unassigned']['outstanding']) ?></dd></div>
                </dl>
            </section>
        </div>
        <section class="aw-card" aria-labelledby="evidence-title">
            <h2 id="evidence-title">موارد نیازمند بازبینی</h2>
            <p>طبق گزارش فعلی فروش دستی، سفارش‌های بازنشسته در جمع فعال منظور نمی‌شوند. ثبت تسویهٔ صفر سند دریافت وجه نیست.</p>
            <nav class="aw-tabs" aria-label="دسته‌های بازبینی">
                <?php foreach ($labels as $key => $label): ?>
                    <a href="<?= $e($url(['review' => $key])) ?>"><?= $label ?> · <?= $number($reconciliation['evidence'][$key] ?? $reconciliation['missing_order_bindings']) ?></a>
                <?php endforeach; ?>
            </nav>
            <?php if ($reconciliation['missing_subscription_bindings'] > 0): ?>
                <p>اتصال بدون مرجع اشتراک · <?= $number($reconciliation['missing_subscription_bindings']) ?></p>
            <?php endif; ?>
        </section>
        <form class="aw-card aw-form" method="post" action="<?= $url() ?>" aria-labelledby="create-title">
            <h2 id="create-title" tabindex="-1">ایجاد شخص</h2>
            <?= $csrf ?><input type="hidden" name="_action" value="preview"><input type="hidden" name="kind" value="create">
            <label class="aw-field">نام نمایشی<input name="name" dir="auto" maxlength="120" required></label>
            <button class="btn btn-primary">بازبینی ایجاد شخص</button>
        </form>
    <?php endif; ?>
</div></main></div></body></html>
