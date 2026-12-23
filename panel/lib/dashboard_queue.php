<?php

use Faoxima\Admin\Web\Pages\DashboardQueue;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;

$queueEscape = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$queues = DashboardQueue::items($pdo);
$attention = array_filter($queues, static fn (array $queue): bool => $queue[3] !== 0);
$clear = array_diff_key($queues, $attention);
$renderQueues = static function (array $items) use ($queueEscape): void {
    ?>
    <div class="dashboard-queue__grid">
        <?php foreach ($items as [$label, $icon, $href, $quantity]): ?>
            <a class="dashboard-queue__item" href="<?= $queueEscape($href) ?>">
                <span class="aw-metric__icon"><?= Icons::icon($icon) ?></span>
                <span class="dashboard-queue__label"><?= $queueEscape($label) ?></span>
                <bdi class="dashboard-queue__count" data-pending="<?= (int) ($quantity > 0) ?>"><?= $quantity === null ? 'نامشخص' : Pagination::fx_persian_num(number_format($quantity)) ?></bdi>
            </a>
        <?php endforeach; ?>
    </div>
    <?php
};
?>
<section class="dashboard-queue aw" aria-labelledby="dashboard-queue-title">
    <header class="aw-card__head"><span class="aw-metric__icon"><?= Icons::icon('clock') ?></span><h2 id="dashboard-queue-title">منتظر اقدام</h2></header>
    <?php if ($attention !== []): ?>
        <?php $renderQueues($attention); ?>
    <?php else: ?>
        <p class="dashboard-queue__clear"><?= Icons::icon('check') ?> صف‌های اقدام خالی‌اند.</p>
    <?php endif; ?>
    <?php if ($clear !== []): ?>
        <details class="dashboard-queue__disclosure">
            <summary><span>صف‌های بدون مورد</span><?= Icons::icon('chevron-down') ?></summary>
            <?php $renderQueues($clear); ?>
        </details>
    <?php endif; ?>
</section>
