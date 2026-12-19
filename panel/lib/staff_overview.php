<?php

use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Admin\Web\Pages\TicketsRequestHelpers;

$pending = [];
$queueFailed = false;
$canReadTickets = PanelAccess::allows($result, 'tickets.php', 'GET', $adminnumber ?? null);
if ($canReadTickets) {
    try {
        $pending = $pdo->query('SELECT Tracking, name_departman FROM support_message WHERE id IN (' . TicketsRequestHelpers::LATEST
            . ') AND status ' . TicketsRequestHelpers::UNANSWERED . ' ORDER BY id ASC LIMIT 5')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $error) {
        $queueFailed = true;
        error_log('[staff ticket queue] ' . $error->getCode());
    }
}
$escapeStaff = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>نمای کلی | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <script src="js/theme.js?v=contrast1" defer></script>
</head>
<body><div id="container">
<?php require dirname(__DIR__) . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw">
    <header class="aw-hero">
        <div class="aw-hero__identity"><span class="aw-hero__mark"><?= Icons::icon('house') ?></span>
            <div><h1>نمای کلی</h1><p><?= $escapeStaff(PanelAccess::label($result, $adminnumber ?? null)) ?></p></div>
        </div>
    </header>
    <div class="aw-report-grid">
        <?php if ($canReadTickets): ?>
        <section class="aw-card">
            <header class="aw-card__head"><h2>تیکت‌های منتظر پاسخ</h2><a href="tickets.php?status=unanswered" class="text-link">مشاهدهٔ صف</a></header>
            <?php if ($queueFailed): ?><p role="alert">خواندن صف تیکت‌ها ناموفق بود.</p>
            <?php elseif (!$pending): ?><p>همهٔ تیکت‌ها پاسخ گرفته‌اند.</p>
            <?php else: ?><ul class="ux-queue">
                <?php foreach ($pending as $ticket): ?>
                    <li><a href="tickets.php?t=<?= rawurlencode((string)$ticket['Tracking']) ?>&amp;status=unanswered"><bdi><?= $escapeStaff((string)$ticket['Tracking']) ?></bdi>
                        <span><?= $escapeStaff((string)$ticket['name_departman']) ?></span><?= Icons::icon('chevron-left') ?></a></li>
                <?php endforeach; ?>
            </ul><?php endif; ?>
        </section>
        <?php endif; ?>
        <section class="aw-card"><header class="aw-card__head"><h2>یافتن کاربر</h2></header>
            <form method="get" action="users.php" class="ux-query" role="search">
                <label>شناسهٔ تلگرام، نام یا شمارهٔ تماس<input class="form-control" type="search" name="q" required></label>
                <button class="btn btn-primary">جست‌وجو</button>
            </form>
        </section>
    </div>
</div></main>
</div></body></html>
