<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Services\Panels\SalesReadiness;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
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
if ($result === null || (int) $result['time'] <= time() - 900) {
    try {
        $result = SalesReadiness::rx_sr_evaluate(false);
    } catch (Throwable $exception) {
        error_log('[web sales readiness] ' . $exception::class);
        $error = 'دریافت وضعیت آمادگی فروش ممکن نشد.';
        $result = null;
    }
}

$labels = ['ok' => 'آماده', 'fail' => 'نیاز به اصلاح', 'pending' => 'تأیید نشده'];
$verdicts = ['ready' => ['ok', 'آمادهٔ فروش'], 'not_ready' => ['fail', 'مسیر فروش کامل نیست'], 'unknown' => ['pending', 'در انتظار تأیید']];
$links = [
    1 => ['providers.php', 'مدیریت موقعیت‌ها'],
    2 => ['service_health.php', 'سلامت موقعیت‌ها'],
    3 => ['product.php', 'مدیریت پلن‌ها'],
    4 => ['providers.php', 'تنظیمات تحویل'],
    5 => ['finance.php', 'تنظیمات پرداخت'],
    6 => ['settings.php', 'تنظیمات دسترسی'],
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
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw aw-readiness">
    <nav aria-label="مسیر صفحه"><a class="text-link" href="workspace.php?area=monitoring"><?= Icons::icon('arrow-right') ?> گزارش و نظارت</a></nav>
    <header class="aw-hero">
        <div class="aw-hero__identity">
            <span class="aw-hero__mark"><?= Icons::icon('circle-check') ?></span>
            <div><h1>آمادگی فروش</h1>
                <?php if ($result !== null): ?>
                    <?php [$tone, $label] = $verdicts[$result['verdict']] ?? $verdicts['unknown']; ?>
                    <p><span class="aw-status" data-state="<?= $tone ?>"><?= $label ?></span>
                        <?= $result['live'] ? $escape(jdate('Y/m/d H:i:s', $result['time'])) : 'بررسی تنظیمات بدون اتصال زنده' ?></p>
                <?php endif; ?>
            </div>
        </div>
        <form method="post">
            <?= Csrf::fx_csrf_field() ?>
            <button type="submit" class="btn btn-primary" name="action" value="check"><?= Icons::icon('refresh') ?> بررسی زنده</button>
        </form>
    </header>
    <?php if ($error !== ''): ?><p class="aw-notice aw-notice--error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
    <?php if ($result !== null): ?>
        <section class="aw-card">
            <header class="aw-card__head">
                <h2>مراحل خرید مشتری</h2>
                <span class="aw-note">مسیر کامل <?= Pagination::fx_persian_num($result['ready_paths']) ?> از <?= Pagination::fx_persian_num($result['active']) ?> موقعیت فعال</span>
            </header>
            <?php foreach ($result['checks'] as $step => $check): ?>
                <div class="aw-checkline">
                    <div><h3><?= $escape($check['label']) ?></h3><p><?= $escape($check['m']) ?></p></div>
                    <span class="aw-status" data-state="<?= $escape($check['s']) ?>"><?= $labels[$check['s']] ?? 'نامشخص' ?></span>
                    <div>
                        <?php if (!empty($check['lines'])): ?><ul><?php foreach ($check['lines'] as $line): ?><li><?= $escape($line) ?></li><?php endforeach; ?></ul><?php endif; ?>
                        <?php if (isset($links[$step])): ?><a class="text-link" href="<?= $links[$step][0] ?>"><?= $links[$step][1] ?></a><?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
        <?php if ($result['paths'] !== []): ?>
            <section class="aw-card">
                <header class="aw-card__head"><h2>جزئیات هر موقعیت</h2></header>
                <?php foreach ($result['paths'] as $path): ?>
                    <details class="aw-checkline aw-detail">
                        <summary><?= $escape($path['panel']) ?> <bdi><?= $escape($path['type']) ?></bdi></summary>
                        <ul>
                            <?php foreach ($path['stages'] as $step => $check): ?>
                                <li><span class="aw-status" data-state="<?= $escape($check['s']) ?>"><?= $labels[$check['s']] ?? 'نامشخص' ?></span>
                                    <?= $escape($result['checks'][$step]['label']) ?> · <?= $escape($check['m']) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </details>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</div></main></div></body></html>
