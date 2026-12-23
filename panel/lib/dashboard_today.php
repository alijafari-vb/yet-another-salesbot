<?php

use Faoxima\Admin\Reporting\PanelReport;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;

$todayStart = new DateTimeImmutable('today', new DateTimeZone('Asia/Tehran'));
$todaySummary = PanelReport::dashboardSummary($pdo, ['today' => $todayStart->getTimestamp()], time())['today'];
$todayDate = $todayStart->format('Y-m-d');
$todayFilter = ['period' => 'custom', 'from' => $todayDate, 'to' => $todayDate, 'view' => 'records'];
?>
<section class="dashboard-queue aw" aria-labelledby="dashboard-today-title">
    <header class="aw-card__head"><span class="aw-metric__icon"><?= Icons::icon('chart-bar') ?></span><h2 id="dashboard-today-title">خلاصهٔ امروز</h2></header>
    <div class="aw-metrics">
        <?php foreach ([['کاربران جدید', 'users', 'users', '', false], ['خریدهای اولیه', 'purchases', 'sales', 'purchase', false],
            ['تمدیدها', 'renewals', 'sales', 'extend_user', false], ['فروش خالص', 'net_sales', 'sales', '', true]] as [$label, $metric, $tab, $kind, $money]): ?>
            <a class="aw-card aw-metric<?= $money ? ' aw-metric--revenue' : '' ?>" href="reports.php?<?= htmlspecialchars(http_build_query($todayFilter + ['tab' => $tab, 'kind' => $kind]), ENT_QUOTES, 'UTF-8') ?>#report-records">
                <span class="aw-metric__icon"><?= Icons::icon($money ? 'wallet' : ($tab === 'users' ? 'users' : 'receipt')) ?></span>
                <span><span class="aw-metric__label"><?= $label ?></span><strong><bdi><?= $todaySummary[$metric] === null ? 'نامشخص' : Pagination::fx_persian_num(number_format($todaySummary[$metric])) ?></bdi>
                    <?php if ($money && $todaySummary[$metric] !== null): ?><small>تومان</small><?php endif; ?></strong></span>
            </a>
        <?php endforeach; ?>
    </div>
</section>
