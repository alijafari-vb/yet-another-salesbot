<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Admin\Web\Support\PanelNavigation;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Payments\Receipts\ReceiptActions;
use Faoxima\Payments\Receipts\ReceiptRuntime;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';

$adminWebPage = 'workspace.php';
$admin = PanelAccess::current() ?? [];
$areas = PanelNavigation::areas($admin, $adminnumber ?? null);
$key = $_GET['area'] ?? '';
if ($key === 'infrastructure') {
    header('Location: workspace.php?area=settings', true, 302);
    exit;
}
$area = is_string($key) ? ($areas[$key] ?? null) : null;
$invalid = $key !== '' && $area === null;
if ($invalid) {
    http_response_code(404);
}
$title = $area[0] ?? 'ابزارهای مدیریت';
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$favoriteButton = static function (string $url, string $label) use ($escape): string {
    return '<button type="button" class="panel-favorite-btn" hidden data-favorite="' . $escape($url)
        . '" aria-pressed="false" aria-label="' . $escape('دسترسی سریع به ' . $label) . '">'
        . Icons::icon('star') . '</button>';
};
$queueCounts = [];
if ($key === 'finance' && $area !== null) {
    try {
        $queueCounts['receipts.php'] = (int) $pdo->query('SELECT COUNT(*) FROM Payment_report WHERE '
            . ReceiptActions::rxReceiptListScopeSql() . " AND payment_Status = 'waiting'")->fetchColumn();
        if (ReceiptRuntime::rx_sbv_has_schema()) {
            $queueCounts['forapp.php'] = (int) $pdo->query("SELECT COUNT(*) FROM card_sms_payment csp
                JOIN Payment_report pr ON pr.id_order = csp.id_order WHERE pr.payment_Status = 'waiting'")->fetchColumn();
        }
    } catch (Throwable $exception) {
        error_log('[web finance directory queue] ' . $exception::class);
    }
}
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $escape($title) ?> | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <script src="js/theme.js?v=contrast1" defer></script>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper panel-directory">
    <header class="aw-page-title panel-workspace-intro panel-directory__head">
        <div class="panel-workspace-intro__identity">
            <span class="panel-workspace-intro__icon"><?= Icons::icon($area[1] ?? 'grid') ?></span>
            <div><h1><?= $escape($title) ?></h1></div>
        </div>
        <?php if ($area !== null || $invalid): ?>
            <a href="workspace.php" class="btn btn-outline"><?= Icons::icon('arrow-right') ?> همهٔ ابزارها</a>
        <?php elseif (!$invalid): ?>
            <label class="panel-tool-filter" hidden>
                <?= Icons::icon('search') ?>
                <input type="search" data-tool-filter aria-label="فیلتر ابزارها" placeholder="جست‌وجو با نام یا کاربرد ابزار" autocomplete="off">
            </label>
        <?php endif; ?>
    </header>
    <?php if ($invalid): ?>
        <p class="card" role="status">این بخش در دسترس نیست.</p>
    <?php elseif ($area === null): ?>
        <p data-tool-status role="status" aria-live="polite"></p>
        <div class="panel-directory__grid">
            <?php foreach ($areas as $areaKey => [$name, $icon, $sections]):
                $url = 'workspace.php?area=' . rawurlencode($areaKey);
                $items = array_merge(...array_values($sections));
            ?>
                <section class="card panel-tool-group" data-tool-group="<?= $escape($name) ?>">
                    <h2><a href="<?= $escape($url) ?>" class="panel-tool-title">
                        <span class="panel-directory__icon"><?= Icons::icon($icon) ?></span>
                        <?= $escape($name) ?>
                        <?= Icons::icon('chevron-left', 'svg-icon panel-directory__arrow') ?>
                    </a></h2>
                    <ul>
                        <?php foreach ($items as $index => [$toolUrl, $label, $toolIcon, $description]): ?>
                            <li class="panel-tool-row" data-tool-text="<?= $escape($label . ' ' . $description) ?>"<?= $index >= 3 ? ' hidden' : '' ?>>
                                <a href="<?= $escape($toolUrl) ?>"><?= Icons::icon($toolIcon) ?><span><?= $escape($label) ?></span></a>
                                <?= $favoriteButton($toolUrl, $label) ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if (count($items) > 3): ?>
                        <a class="panel-tool-all" href="<?= $escape($url) ?>">همهٔ <?= Pagination::fx_persian_num(count($items)) ?> ابزار این بخش <?= Icons::icon('chevron-left') ?></a>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <div class="panel-directory__sections">
            <?php foreach ($area[2] as $sectionTitle => $items): ?>
                <section class="card panel-directory__section">
                    <h2><?= $escape($sectionTitle) ?></h2>
                    <ul>
                        <?php foreach ($items as [$url, $label, $icon, $description]): ?>
                            <li class="panel-tool-row"><a href="<?= $escape($url) ?>">
                                <span class="panel-directory__icon"><?= Icons::icon($icon) ?></span>
                                <span><strong><?= $escape($label) ?></strong>
                                    <?php if (!empty($queueCounts[$url])): ?><span class="aw-status" data-state="pending"><?= Pagination::fx_persian_num($queueCounts[$url]) ?> در انتظار</span><?php endif; ?>
                                    <small><?= $escape($description) ?></small></span>
                                <?= Icons::icon('chevron-left', 'svg-icon panel-directory__arrow') ?>
                            </a><?= $favoriteButton($url, $label) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div></main></div></body></html>
