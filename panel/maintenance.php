<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\MaintenanceEvidenceView;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Core\Cron\Schedules;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
require_once dirname(__DIR__) . '/jdf.php';
Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
header('Cache-Control: no-store');

$escape = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$stamp = static function (?int $epoch, string $missing = 'ثبت نشده') use ($escape): string {
    if ($epoch === null) {
        return $escape($missing);
    }
    return '<time datetime="' . gmdate('Y-m-d\TH:i:s\Z', $epoch) . '"><bdi>'
        . $escape(jdate('Y/m/d H:i:s', $epoch)) . '</bdi></time>';
};
$number = static fn (int|string $value): string => $escape(Pagination::fx_persian_num($value));
$observed = time();
$onlyIssues = ($_GET['view'] ?? '') === 'issues';
$where = $onlyIssues ? " WHERE state IN ('uncertain','failed') OR (state IN ('claimed','running') AND lease_expires > 0 AND lease_expires < UNIX_TIMESTAMP())" : '';
$jobRows = $backups = $backupTimes = $lastSuccess = $filteredTotal = null;
try {
    // Use the same count read, retaining failure separately from an actual zero.
    $count = $pdo->prepare("SELECT COUNT(*) FROM cron_task_state$where");
    $count->execute([]);
    $total = $count->fetchColumn();
    $filteredTotal = $total === false ? null : (int) $total;
} catch (Throwable $error) {
    error_log('[maintenance count] ' . $error->getCode());
}
$jobsPage = MaintenanceEvidenceView::jobPage((int) ($_GET['p'] ?? 1), $filteredTotal);
try {
    $jobRows = $pdo->query("SELECT job_key, worker, workers, state, lease_expires, next_attempt_at, UNIX_TIMESTAMP(updated_at) AS changed
        FROM cron_task_state$where ORDER BY updated_at DESC, task_key LIMIT " . $jobsPage['perPage'] . ' OFFSET ' . $jobsPage['offset'])->fetchAll(PDO::FETCH_ASSOC);
    $lastSuccess = $pdo->query("SELECT CONCAT(job_key, '#', worker), UNIX_TIMESTAMP(MAX(updated_at)) FROM cron_task_state
        WHERE state='completed' AND outcome IN ('completed','') GROUP BY job_key, worker")->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (PDOException $error) {
    error_log('[maintenance tasks] ' . $error->getCode());
}
try {
    $backupTimes = $pdo->query("SELECT UNIX_TIMESTAMP(MAX(created_at)),
        UNIX_TIMESTAMP(MAX(CASE WHEN state='sent' THEN updated_at END)) FROM cron_backup_delivery")->fetch(PDO::FETCH_NUM) ?: null;
    $backups = $pdo->query('SELECT occurrence, state, attempts, UNIX_TIMESTAMP(updated_at) AS changed
        FROM cron_backup_delivery ORDER BY id DESC LIMIT 5')->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $error) {
    error_log('[maintenance backup] ' . $error->getCode());
}
$jobs = MaintenanceEvidenceView::jobs($jobRows, $lastSuccess, Schedules::getCronJobDefinitions(), $observed);
$backups = MaintenanceEvidenceView::backups($backups);
$leaseLabels = [
    'expired' => 'مهلت اجرا گذشته',
    'boundary' => 'در مرز پایان مهلت',
    'remaining' => 'مهلت باقی است',
    'unknown' => 'مهلت نامشخص',
];
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>کرون و پشتیبان‌گیری | فاکسیما</title>
<link rel="stylesheet" href="css/theme.css?v=contrast1"><link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
<script src="js/theme.js?v=contrast1" defer></script>
<style>
    .aw-maintenance .aw-card { display: grid; gap: 12px; }
    .aw-maintenance .aw-card__head { flex-wrap: wrap; margin-block-end: 0; }
    .aw-maintenance .aw-tabs a, .aw-maintenance .aw-page-title a, .aw-maintenance .aw-card__head a {
        display: inline-flex; align-items: center; gap: 6px; min-height: 44px;
    }
    .aw-maintenance time { font-variant-numeric: tabular-nums; }
    .aw-maintenance__metrics { display: grid; gap: 8px; grid-template-columns: repeat(auto-fit, minmax(min(100%, 10rem), 1fr)); }
    .aw-maintenance__metrics > div { padding: 8px 11px; border: 1px solid var(--border-mid); border-radius: 9px; background: var(--surface-2); overflow-wrap: anywhere; }
    .aw-maintenance__metrics dt, .aw-maintenance td small { color: var(--text-muted); font-size: .82rem; }
    .aw-maintenance__metrics dd { margin-block-start: 4px; font-weight: 700; }
    .aw-maintenance__worker { display: block; }
    .aw-maintenance__lease { display: block; margin-block-start: 5px; }
    .aw-maintenance__lease[data-lease="expired"] { color: var(--sem-warning-fg); }
    .aw-maintenance .aw-status[data-state="ok"] { color: var(--sem-success-fg); background: var(--sem-success-bg); }
    .aw-maintenance .aw-status[data-state="fail"] { color: var(--sem-danger-fg); background: var(--sem-danger-bg); }
    .aw-maintenance .aw-status[data-state="pending"] { color: var(--sem-warning-fg); background: var(--sem-warning-bg); }
</style>
</head><body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw aw-maintenance">
    <header class="aw-page-title">
        <div><h1>کرون و پشتیبان‌گیری</h1><p class="aw-note">زمان مشاهدهٔ صفحه <?= $stamp($observed) ?> به وقت تهران</p></div>
        <a class="btn btn-outline" href="service_health.php"><?= Icons::icon('server') ?> سلامت موقعیت‌ها</a>
    </header>
    <section class="aw-card" aria-labelledby="maintenance-backups-title">
        <header class="aw-card__head"><h2 id="maintenance-backups-title">تحویل نسخهٔ پشتیبان</h2></header>
        <dl class="aw-maintenance__metrics">
            <div><dt>آخرین ساخت ثبت‌شدهٔ نسخهٔ پشتیبان</dt><dd><?= $stamp(MaintenanceEvidenceView::timestamp($backupTimes[0] ?? null), $backupTimes === null ? 'در دسترس نیست' : 'ثبت نشده') ?></dd></div>
            <div><dt>آخرین تحویل ثبت‌شده به تلگرام</dt><dd><?= $stamp(MaintenanceEvidenceView::timestamp($backupTimes[1] ?? null), $backupTimes === null ? 'در دسترس نیست' : 'ثبت نشده') ?></dd></div>
        </dl>
        <p class="aw-note">این زمان‌ها از سوابق ساخت و تحویل می‌آیند. تأیید بازیابی برای این سوابق در دست نیست.</p>
        <?php if ($backups === null): ?>
            <p class="aw-notice aw-notice--error" role="status">سوابق تحویل در دسترس نیست.</p>
        <?php elseif ($backups === []): ?>
            <p class="aw-notice">هنوز هیچ رکوردی برای تحویل ثبت نشده است.</p>
        <?php else: ?>
            <p class="aw-note"><?= $number(count($backups)) ?> رکورد اخیر تحویل</p>
            <div class="aw-table-wrap"><table class="aw-table aw-records"><thead><tr>
                <th scope="col">نوبت پشتیبان‌گیری</th><th scope="col">وضعیت ثبت‌شدهٔ ارسال</th><th scope="col">تلاش‌ها</th><th scope="col">آخرین تغییر</th>
            </tr></thead><tbody>
                <?php foreach ($backups as $row): ?>
                    <tr><td data-label="نوبت"><?= $stamp($row['occurrence']) ?></td>
                        <td data-label="وضعیت ارسال"><span class="aw-status" data-state="<?= $row['tone'] ?>"><?= $row['label'] ?></span></td>
                        <td data-label="تلاش‌ها"><?= $number($row['attempts']) ?></td><td data-label="آخرین تغییر"><?= $stamp($row['changed']) ?></td></tr>
                <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
    </section>
    <section class="aw-card" aria-labelledby="maintenance-jobs-title">
        <header class="aw-card__head"><h2 id="maintenance-jobs-title">سوابق پردازشگرها</h2><a class="text-link" href="settings.php?section=schedule">تنظیمات پایش</a></header>
        <nav class="aw-tabs" aria-label="فیلتر وضعیت اجرا">
            <a href="maintenance.php"<?= !$onlyIssues ? ' aria-current="page"' : '' ?>>همه</a>
            <a href="?view=issues"<?= $onlyIssues ? ' aria-current="page"' : '' ?>>نیازمند پیگیری</a>
        </nav>
        <?php if ($onlyIssues): ?>
            <p class="aw-note">فهرست پیگیری از ساعت پایگاه داده استفاده می‌کند. مهلت‌های نمایش‌داده‌شده با زمان مشاهدهٔ صفحه سنجیده می‌شوند.</p>
        <?php endif; ?>
        <dl class="aw-maintenance__metrics">
            <div><dt>کل نتایج این فیلتر</dt><dd id="maintenance-total"><?= $filteredTotal === null ? 'در دسترس نیست' : $number($filteredTotal) ?></dd></div>
            <div><dt>ردیف‌های همین صفحه</dt><dd id="maintenance-shown"><?= $jobs['rows'] === null ? 'در دسترس نیست' : $number(count($jobs['rows'])) ?></dd></div>
            <?php if ($jobs['rows'] !== null): ?>
                <div><dt>مهلت گذشته در همین صفحه</dt><dd id="maintenance-expired"><?= $number($jobs['expired']) ?></dd></div>
            <?php endif; ?>
        </dl>
        <?php if ($jobs['rows'] === null): ?>
            <p class="aw-notice aw-notice--error" role="status">سوابق اجرا در دسترس نیست.</p>
        <?php elseif ($jobs['rows'] === []): ?>
            <p class="aw-notice">موردی در این صفحه ثبت نشده است.</p>
        <?php else: ?>
            <div>
                <h3 id="maintenance-state-counts">وضعیت‌های ثبت‌شده در همین صفحه</h3>
                <dl class="aw-maintenance__metrics" aria-labelledby="maintenance-state-counts">
                    <?php foreach ($jobs['groups'] as $state => $group): ?>
                        <div data-job-count="<?= $state ?>"><dt><?= $group['label'] ?></dt><dd><?= $number($group['count']) ?></dd></div>
                    <?php endforeach; ?>
                </dl>
            </div>
            <div class="aw-table-wrap"><table class="aw-table aw-records"><thead><tr>
                <th scope="col">کار</th><th scope="col">وضعیت ثبت‌شده و مهلت</th><th scope="col">آخرین تغییر</th>
                <th scope="col">آخرین اجرای موفق ثبت‌شده</th><th scope="col">زمان تلاش بعدی</th>
            </tr></thead><tbody>
                <?php foreach ($jobs['rows'] as $row): ?>
                    <tr><td data-label="کار"><?= $escape($row['name']) ?>
                        <?php if ($row['worker'] !== null): ?><small class="aw-maintenance__worker">پردازشگر <?= $number($row['worker']) ?></small><?php endif; ?></td>
                        <td data-label="وضعیت و مهلت"><span class="aw-status" data-job-state="<?= $row['state'] ?>" data-state="<?= $row['tone'] ?>"><?= $row['label'] ?></span>
                            <?php if ($row['lease'] !== null): ?>
                                <small class="aw-maintenance__lease" data-lease="<?= $row['lease'] ?>">
                                    <?= $leaseLabels[$row['lease']] ?>
                                    <?php if ($row['deadline'] !== null): ?> · <?= $stamp($row['deadline']) ?><?php endif; ?>
                                </small>
                            <?php endif; ?>
                        </td>
                        <td data-label="آخرین تغییر"><?= $stamp($row['changed']) ?></td>
                        <td data-label="آخرین اجرای موفق"><?= $stamp($row['success'], $lastSuccess === null ? 'در دسترس نیست' : 'در سوابق موجود ثبت نشده') ?></td>
                        <td data-label="زمان تلاش بعدی"><?= $stamp($row['next']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody></table></div>
            <?php if ($filteredTotal !== null): ?>
                <?= Pagination::fx_pager_html($jobsPage['page'], $jobsPage['pages'], $filteredTotal, count($jobs['rows']), 'maintenance.php', $onlyIssues ? ['view'=>'issues'] : [], pageSize: $jobsPage['perPage']) ?>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div></main></div></body></html>
