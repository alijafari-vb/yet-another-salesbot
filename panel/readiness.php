<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\SalesReadinessView;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Services\Panels\SalesReadiness;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
require_once dirname(__DIR__) . '/jdf.php';

$error = '';
$result = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (($_POST['action'] ?? '') !== 'check') {
        http_response_code(400);
        exit;
    }
    if ((int) ($_SESSION['panel_readiness_request'] ?? 0) > time() - 30) {
        $_SESSION['panel_readiness_error'] = 'چند لحظه صبر کنید و دوباره بررسی کنید.';
    } else {
        $_SESSION['panel_readiness_request'] = time();
        try {
            require_once dirname(__DIR__) . '/panels.php';
            $live = SalesReadiness::rx_sr_evaluate(true);
            $_SESSION['panel_readiness_result'] = $live;
        } catch (Throwable $exception) {
            error_log('[web sales readiness] ' . $exception::class);
            $_SESSION['panel_readiness_error'] = 'بررسی زنده تکمیل نشد.';
        }
    }
    header('Location: readiness.php', true, 303);
    exit;
}
$error = $_SESSION['panel_readiness_error'] ?? '';
unset($_SESSION['panel_readiness_error']);
$result = $_SESSION['panel_readiness_result'] ?? null;
if (!is_array($result) || (int) ($result['time'] ?? 0) <= time() - 900) {
    try {
        $result = SalesReadiness::rx_sr_evaluate(false);
    } catch (Throwable $exception) {
        error_log('[web sales readiness] ' . $exception::class);
        $error = 'دریافت وضعیت آمادگی فروش ممکن نشد.';
        $result = null;
    }
}

$view = $result === null ? null : SalesReadinessView::present($result);
$sourceLabels = [
    'configuration' => 'بررسی تنظیمات بدون اتصال زنده',
    'recorded' => 'نتیجهٔ ثبت‌شدهٔ بررسی زنده',
    'unknown' => 'منشأ نتیجه نامشخص است.',
];
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>آمادگی فروش | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <script src="js/theme.js?v=contrast1" defer></script>
    <style>
        .aw-readiness .aw-hero__identity { align-items: flex-start; }
        .aw-readiness .aw-hero h1 { margin-block-end: 6px; }
        .aw-readiness-time { display: flex; flex-wrap: wrap; gap: 0 7px; }
        .aw-readiness-time time { color: var(--text-main); font-variant-numeric: tabular-nums; }
        .aw-readiness-head { flex-wrap: wrap; }
        .aw-readiness .aw-readiness-order select { min-height: 44px; margin-block-start: 4px; }
        .aw-readiness-steps { margin: 0; padding: 0; list-style: none; }
        .aw-readiness .aw-checkline { overflow-wrap: anywhere; }
        .aw-readiness .aw-checkline .aw-status { justify-self: end; }
        .aw-readiness .aw-status[data-state="ok"] { color: var(--sem-success-fg); background: var(--sem-success-bg); }
        .aw-readiness .aw-status[data-state="fail"] { color: var(--sem-danger-fg); background: var(--sem-danger-bg); }
        .aw-readiness .aw-status[data-state="pending"] { color: var(--sem-warning-fg); background: var(--sem-warning-bg); }
        .aw-readiness .aw-readiness-notes { grid-column: 1 / -1; margin: 3px 0; color: var(--text-muted); font-size: .83rem; }
        .aw-readiness-action { display: inline-flex; align-items: center; gap: 7px; min-height: 44px; justify-self: start; }
        .aw-readiness-action:dir(ltr) svg { transform: scaleX(-1); }
        .aw-readiness details.aw-detail { display: block; }
        .aw-readiness .aw-detail > summary { min-height: 44px; align-content: center; }
        .aw-readiness .aw-detail ul.aw-readiness-steps { padding: 0; }
        .aw-readiness .aw-detail li { padding-block: 6px; }
        .aw-readiness .aw-detail .aw-status { margin-inline-end: 5px; }
        @media (max-width: 460px) {
            .aw-readiness-order { flex-basis: 100%; }
        }
    </style>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw aw-readiness">
    <nav aria-label="مسیر صفحه"><a class="text-link" href="workspace.php?area=monitoring"><?= Icons::icon('arrow-right') ?> گزارش و نظارت</a></nav>
    <header class="aw-hero">
        <div class="aw-hero__identity">
            <span class="aw-hero__mark"><?= Icons::icon('circle-check') ?></span>
            <div><h1>آمادگی فروش</h1>
                <?php if ($view !== null): ?>
                    <?php [$tone, $label] = $view['verdict']; ?>
                    <p><span class="aw-status" data-state="<?= $tone ?>"><?= $label ?></span></p>
                    <p><strong><?= $sourceLabels[$view['source']] ?></strong></p>
                    <p class="aw-readiness-time">
                        <?php if ($view['time'] !== null): ?>
                            زمان شروع بررسی
                            <time datetime="<?= gmdate('Y-m-d\TH:i:s\Z', $view['time']) ?>"><bdi><?= $escape(jdate('Y/m/d H:i:s', $view['time'])) ?></bdi></time>
                            <span>به وقت تهران</span>
                        <?php else: ?>
                            زمان بررسی ثبت نشده است.
                        <?php endif; ?>
                    </p>
                    <?php if ($view['source'] === 'recorded'): ?>
                        <p>مرحلهٔ پرداخت بر اساس تنظیمات ثبت شده است.</p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
        <form method="post">
            <?= Csrf::fx_csrf_field() ?>
            <button type="submit" class="btn btn-primary" name="action" value="check"><?= Icons::icon('refresh') ?> بررسی زنده</button>
        </form>
    </header>
    <?php if ($error !== ''): ?><p class="aw-notice aw-notice--error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
    <?php if ($view !== null): ?>
        <div id="aw-readiness-results" class="aw">
            <section class="aw-card">
                <header class="aw-card__head aw-readiness-head">
                    <div>
                        <h2>مراحل خرید مشتری</h2>
                        <p>مسیر کامل <?= Pagination::fx_persian_num($view['ready_paths']) ?> از <?= Pagination::fx_persian_num($view['active']) ?> موقعیت فعال</p>
                    </div>
                    <?php if ($view['checks'] !== []): ?>
                        <div class="aw-field aw-readiness-order" hidden>
                            <label for="aw-readiness-order">ترتیب مراحل</label>
                            <select id="aw-readiness-order" data-native-select aria-controls="aw-readiness-results">
                                <option value="priority">نیازمند پیگیری اول</option>
                                <option value="journey">ترتیب خرید</option>
                            </select>
                        </div>
                    <?php endif; ?>
                </header>
                <?php if ($view['checks'] === []): ?>
                    <p class="aw-note">هیچ مرحله‌ای در این نتیجه ثبت نشده است.</p>
                <?php else: ?>
                    <ul class="aw-readiness-steps" data-readiness-steps role="list">
                        <?php foreach ($view['checks'] as $stage): ?>
                            <li class="aw-checkline" data-position="<?= $stage['position'] ?>">
                                <div><h3><?= $escape($stage['name']) ?></h3><p><?= $escape($stage['message']) ?></p></div>
                                <span class="aw-status" data-state="<?= $stage['state'] ?>"><?= $stage['status'] ?></span>
                                <?php if ($stage['link'] !== null): ?>
                                    <a class="text-link aw-readiness-action" href="<?= $stage['link'][0] ?>"><?= Icons::icon('arrow-left') ?> <?= $stage['link'][1] ?></a>
                                <?php endif; ?>
                                <?php if ($stage['lines'] !== []): ?>
                                    <ul class="aw-readiness-notes"><?php foreach ($stage['lines'] as $line): ?><li><?= $escape($line) ?></li><?php endforeach; ?></ul>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
            <?php if ($view['paths'] !== []): ?>
                <section class="aw-card">
                    <header class="aw-card__head"><h2>جزئیات هر موقعیت</h2></header>
                    <?php foreach ($view['paths'] as $path): ?>
                        <details class="aw-checkline aw-detail">
                            <summary><bdi><?= $escape($path['panel']) ?></bdi> <bdi><?= $escape($path['type']) ?></bdi></summary>
                            <?php if ($path['stages'] === []): ?>
                                <p class="aw-note">هیچ مرحله‌ای برای این موقعیت ثبت نشده است.</p>
                            <?php else: ?>
                                <ul class="aw-readiness-steps" data-readiness-steps role="list">
                                    <?php foreach ($path['stages'] as $stage): ?>
                                        <li data-position="<?= $stage['position'] ?>">
                                            <span class="aw-status" data-state="<?= $stage['state'] ?>"><?= $stage['status'] ?></span>
                                            <?= $escape($stage['name']) ?> · <?= $escape($stage['message']) ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </details>
                    <?php endforeach; ?>
                </section>
            <?php endif; ?>
        </div>
        <?php if ($view['checks'] !== []): ?>
            <script>
                (() => {
                    const order = document.getElementById('aw-readiness-order');
                    const lists = Array.from(document.querySelectorAll('#aw-readiness-results [data-readiness-steps]'), list => {
                        const priority = Array.from(list.children);
                        const journey = priority.slice().sort((a, b) => Number(a.dataset.position) - Number(b.dataset.position));
                        return {list, priority, journey};
                    });
                    const updateOrder = () => {
                        for (const {list, priority, journey} of lists) {
                            list.append(...(order.value === 'journey' ? journey : priority));
                        }
                    };
                    order.addEventListener('change', updateOrder);
                    if (order.value === 'journey') updateOrder();
                    order.parentElement.hidden = false;
                })();
            </script>
        <?php endif; ?>
    <?php endif; ?>
</div></main></div></body></html>
