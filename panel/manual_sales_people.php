<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualLedger;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesAssignments;
use Faoxima\Admin\Reporting\ManualSalesDossier;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
$actorId = (string) Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null)['id_admin'];
Csrf::fx_csrf_guard();
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit;
}

$input = static fn (string $key): string => is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
$post = static fn (string $key): string => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$number = static fn (string $value): string => Pagination::fx_persian_num(preg_replace('/\B(?=(\d{3})+(?!\d))/', '٬', $value));
$url = static fn (array $args = []): string => 'manual_sales_people.php' . ($args ? '?' . http_build_query($args) : '');
$personId = $input('person');
$search = mb_substr($input('q'), 0, 120, 'UTF-8');
$balances = ['' => 'همه مشتریان', 'outstanding' => 'دارای بدهی', 'settled' => 'تسویه‌شده'];
$balance = $input('balance');
if (!isset($balances[$balance])) {
    $balance = '';
}
$searchArgs = $search !== '' ? ['q' => $search] : [];
$balanceArgs = $balance !== '' ? ['balance' => $balance] : [];
$directoryArgs = $searchArgs + $balanceArgs;
$directoryPage = max(1, min(9999, (int) $input('page')));
$directoryReturn = $directoryArgs + ($directoryPage > 1 ? ['page' => $directoryPage] : []);
$profile = $people = $target = null;
$history = [];
$assign = $input('assign');
$peopleWriteReady = false;
$notice = $_SESSION['fx_dossier_notice'] ?? null;
unset($_SESSION['fx_dossier_notice']);
$error = '';
try {
    if (ManualLedger::active($pdo)) {
        require __DIR__ . '/manual_sales_people_ledger.php';
        exit;
    }
    if (!ManualSalesDossier::available($pdo)) {
        http_response_code(503);
        $error = 'پرونده مشتریان برای این نصب آماده نیست. پس از بررسی و آماده‌سازی اتصال سفارش‌ها، دوباره این صفحه را باز کنید.';
    } else {
        require __DIR__ . '/lib/manual-sales-assignment.php';
    }
    if ($error === '' && $assign === '' && $personId !== '') {
        $profile = ManualSalesDossier::person($pdo, $personId, (int) $input('orders'), (int) $input('subscriptions'));
        if ($profile === null) {
            http_response_code(404);
            $error = 'پرونده مشتری پیدا نشد.';
        } elseif ($peopleWriteReady) {
            $history = ManualSalesAssignments::history($pdo, $personId);
        }
    } elseif ($error === '' && $assign === '') {
        $people = ManualSalesDossier::people($pdo, $search, $directoryPage, $balance);
    }
} catch (InvalidArgumentException $exception) {
    http_response_code($target !== null ? 409 : 422);
    $error = $exception->getMessage();
    if ($assign === '' && $personId === '') {
        $people = ManualSalesDossier::people($pdo, $search, $directoryPage, $balance);
    }
} catch (Throwable $exception) {
    error_log('[manual dossier] ' . $exception::class . ' ' . $exception->getCode());
    http_response_code(503);
    $error = 'پرونده مشتری فعلاً در دسترس نیست. دوباره تلاش کنید.';
}

$pager = static function (array $result, string $key, array $args) use ($escape, $url): void {
    if ($result['page'] <= 1 && !$result['more']) {
        return;
    }
    ?>
    <nav class="ms-pagination" aria-label="صفحه‌بندی">
        <?php if ($result['page'] > 1): ?>
            <a class="btn btn-outline" href="<?= $escape($url([$key => $result['page'] - 1] + $args)) ?>">صفحه قبل</a>
        <?php endif; ?>
        <?php if ($result['more'] && $result['page'] < 9999): ?>
            <a class="btn btn-outline" href="<?= $escape($url([$key => $result['page'] + 1] + $args)) ?>">صفحه بعد</a>
        <?php endif; ?>
    </nav>
    <?php
};
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>پرونده مشتریان | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <link rel="stylesheet" href="css/manual-sales.css?v=9">
    <script src="js/theme.js?v=contrast1" defer></script>
</head>
<body><div id="container">
<?php
$panelHeaderSchemaSetup = false;
require __DIR__ . '/header.php';
?>
<main id="main-content"><div class="wrapper aw ms-workspace ms-dossier">
    <header class="aw-page-title panel-workspace-intro">
        <div class="panel-workspace-intro__identity">
            <span class="panel-workspace-intro__icon"><?= Icons::icon('users') ?></span>
            <div>
                <?php if ($profile !== null): ?><span class="panel-workspace-intro__eyebrow">پرونده مشتری</span><?php endif; ?>
                <h1><?= $escape($assign === 'owner' ? 'انتساب مالک اشتراک' : ($assign === 'debtor' ? 'انتساب بدهکار سفارش' : ($profile['person']['display_name'] ?? 'پرونده مشتریان'))) ?></h1>
                <?php if ($profile !== null): ?><p>شناسه پرونده <bdi><?= $escape($personId) ?></bdi></p><?php endif; ?>
            </div>
        </div>
        <a class="btn btn-outline" href="<?= $personId !== '' || $assign !== '' ? $escape($url($directoryReturn)) : 'manual_sales.php' ?>">
            <?= Icons::icon('arrow-right') ?> <?= $personId !== '' || $assign !== '' ? 'فهرست مشتریان' : 'فروش دستی' ?>
        </a>
    </header>
    <?php if ($notice !== null): ?><p class="aw-notice aw-notice--success" role="status"><?= $escape($notice) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="aw-notice aw-notice--error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
    <?php if ($target !== null && $peopleWriteReady): ?>
        <?php require __DIR__ . '/lib/manual-sales-assignment-view.php'; ?>
    <?php elseif ($people !== null): ?>
        <?php if ($peopleWriteReady): ?>
            <?php $newPersonUrl = $url(); require __DIR__ . '/lib/manual-sales-person-form.php'; ?>
        <?php endif; ?>
        <section class="aw-card ms-dossier-clients" aria-labelledby="directory-title">
            <header class="ms-dossier-directory-head">
                <div>
                    <h2 id="directory-title">مانده حساب مشتریان</h2>
                    <nav class="ms-dossier-filters" aria-label="وضعیت حساب">
                        <?php foreach ($balances as $key => $label): ?>
                            <a href="<?= $escape($url(($key !== '' ? ['balance' => $key] : []) + $searchArgs)) ?>"
                                <?= $key === $balance ? 'aria-current="page"' : '' ?>><?= $label ?></a>
                        <?php endforeach; ?>
                    </nav>
                </div>
                <form class="aw-filter" method="get">
                    <?php if ($balance !== ''): ?><input type="hidden" name="balance" value="<?= $escape($balance) ?>"><?php endif; ?>
                    <label class="aw-field">نام یا شناسه مشتری <input name="q" maxlength="120" type="search" value="<?= $escape($search) ?>"></label>
                    <button class="btn btn-primary" type="submit">جست‌وجو</button>
                </form>
            </header>
            <?php if ($people['items'] === []): ?>
                <div class="ms-dossier-empty">
                    <p><?= $search === '' && $balance === '' ? 'هنوز پرونده‌ای ثبت نشده است.' : 'پرونده‌ای مطابق این جست‌وجو و فیلتر پیدا نشد.' ?></p>
                    <?php if ($directoryArgs !== []): ?><a class="btn btn-outline" href="<?= $escape($url()) ?>">نمایش همه مشتریان</a><?php endif; ?>
                </div>
            <?php endif; ?>
            <ul class="ms-dossier-list">
                <?php foreach ($people['items'] as $entry): ?>
                    <li><a href="<?= $escape($url(['person' => $entry['id']] + $directoryReturn)) ?>">
                        <span><strong><?= $escape($entry['display_name']) ?></strong><small>شناسه <bdi><?= $escape($entry['id']) ?></bdi></small></span>
                        <span class="ms-dossier-client-balance">
                            <?php if ((int) $entry['orders'] === 0): ?>
                                <span class="ms-state">بدون سفارش تحویل‌شده</span>
                            <?php elseif ($entry['outstanding'] === '0'): ?>
                                <span class="ms-state" data-state="paid">تسویه‌شده</span>
                            <?php else: ?>
                                <strong><bdi><?= $number($entry['outstanding']) ?></bdi> <span>تومان</span></strong>
                                <small>مانده حساب</small>
                            <?php endif; ?>
                        </span>
                        <?= Icons::icon('chevron-left', 'svg-icon ms-dossier-chevron') ?>
                    </a></li>
                <?php endforeach; ?>
            </ul>
            <?php $pager($people, 'page', $directoryArgs); ?>
        </section>
    <?php elseif ($profile !== null): ?>
        <dl class="ms-dossier-totals" aria-label="جمع سفارش‌های تحویل‌شده">
            <?php foreach (['outstanding' => ['مانده بدهی', 'wallet'], 'collected' => ['دریافت‌شده', 'check'], 'booked' => ['مبلغ کل سفارش‌ها', 'receipt']] as $key => [$label, $icon]): ?>
                <div class="aw-card<?= $key === 'outstanding' ? ' ms-dossier-balance' : '' ?>">
                    <dt><span class="ms-dossier-metric-icon"><?= Icons::icon($icon) ?></span><?= $label ?></dt><dd><bdi><?= $number($profile['totals'][$key]) ?></bdi> <small>تومان</small></dd>
                </div>
            <?php endforeach; ?>
        </dl>
        <div class="ms-dossier-grid">
            <section class="aw-card ms-dossier-orders">
                <header class="aw-card__head ms-dossier-section-head">
                    <span class="ms-dossier-metric-icon"><?= Icons::icon('receipt') ?></span>
                    <div><h2>سفارش‌های این مشتری</h2><p><?= $number((string) $profile['totals']['orders']) ?> سفارش تحویل‌شده</p></div>
                </header>
                <?php if ($profile['orders']['items'] === []): ?><p>سفارش تحویل‌شده‌ای به این مشتری منتسب نشده است.</p><?php endif; ?>
                <ul class="ms-dossier-list">
                    <?php foreach ($profile['orders']['items'] as $order): ?>
                        <li><a href="<?= $escape('manual_sales.php?' . http_build_query(['order' => $order['id']])) ?>">
                            <div><strong><?= $escape(ManualSales::kindLabel($order)) ?> · <bdi><?= $escape($order['username']) ?></bdi></strong>
                            <small>مالک فعلی اشتراک: <?= $escape($order['owner_name'] ?? 'مشخص نشده') ?></small></div>
                            <div class="ms-dossier-order-value"><strong><bdi><?= $number($order['amount']) ?></bdi> تومان</strong>
                            <small class="ms-state" data-state="<?= $order['paid_at'] !== null ? 'paid' : (ManualSales::collected($order) > 0 ? 'partial' : 'due') ?>"><?= $escape(ManualSales::status($order)) ?></small></div>
                            <?= Icons::icon('chevron-left', 'svg-icon ms-dossier-chevron') ?>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
                <?php $pager($profile['orders'], 'orders', ['person' => $personId, 'subscriptions' => $profile['subscriptions']['page']] + $directoryReturn); ?>
            </section>
            <section class="aw-card">
                <header class="aw-card__head ms-dossier-section-head">
                    <span class="ms-dossier-metric-icon"><?= Icons::icon('server-stack') ?></span>
                    <h2>اشتراک‌های فعلی مشتری</h2>
                </header>
                <?php if ($profile['subscriptions']['items'] === []): ?><p>اشتراک فعلی به این پرونده پیوند نخورده است.</p><?php endif; ?>
                <ul class="ms-dossier-list">
                    <?php foreach ($profile['subscriptions']['items'] as $subscription): ?>
                        <li><a href="<?= $escape('manual_sales.php?' . http_build_query(['subscription' => $subscription['id']])) ?>">
                            <span><strong><bdi><?= $escape($subscription['username']) ?></bdi></strong><small><?= $escape($subscription['panel_name']) ?></small></span>
                            <?= Icons::icon('chevron-left', 'svg-icon ms-dossier-chevron') ?>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
                <?php $pager($profile['subscriptions'], 'subscriptions', ['person' => $personId, 'orders' => $profile['orders']['page']] + $directoryReturn); ?>
            </section>
        </div>
        <?php if ($history !== []): ?>
            <details class="aw-card aw-detail ms-dossier-new">
                <summary>آخرین رویدادهای پرونده</summary>
                <ul class="ms-assignment__history">
                    <?php foreach ($history as $event): ?>
                        <li><strong><?= ['created' => 'ایجاد پرونده', 'owner' => 'انتساب مالک', 'debtor' => 'انتساب بدهکار'][$event['operation']] ?? 'رویداد پرونده' ?></strong>
                            <?php if ($event['reason'] !== ''): ?><span><?= $escape($event['reason']) ?></span><?php endif; ?>
                            <small>اپراتور <bdi><?= $escape($event['actor_id']) ?></bdi>
                                <?php if ($event['subscription_id'] !== null): ?> · اشتراک <bdi><?= $escape($event['subscription_id']) ?></bdi><?php endif; ?>
                                <?php if ($event['order_id'] !== null): ?> · سفارش <bdi><?= $escape($event['order_id']) ?></bdi><?php endif; ?>
                            </small>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
    <?php endif; ?>
</div></main></div></body></html>
