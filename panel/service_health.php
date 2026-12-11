<?php

use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Cron\Monitoring\PanelHealth;
use Faoxima\Cron\Monitoring\PanelHealthOverview;

require_once __DIR__ . '/../src/bootstrap.php';
Csrf::fx_session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/lib/ad_boot.php';
if (!$pdo instanceof PDO) {
    http_response_code(503);
    exit;
}
require_once __DIR__ . '/../jdf.php';
Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
header('Cache-Control: no-store');
$adminWebPage = 'service_health.php';

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$when = static fn (mixed $value): string => empty($value) ? '—' : jdate('Y/m/d H:i', (int) $value);
$snapshot = time();
$error = false;
try {
    $panels = PanelHealth::listing($pdo, $snapshot);
} catch (Throwable $exception) {
    $panels = [];
    $error = true;
    error_log('[panel health] listing failed: ' . $exception::class);
}
$overview = PanelHealthOverview::present($panels, $snapshot);
$networkLabels = ['success' => 'اتصال موفق', 'failed' => 'اتصال ناموفق', 'stale' => 'نمونهٔ نیازمند بررسی', 'waiting' => 'بدون نمونه'];
$sampleNotes = [
    'missing' => 'هنوز آزمونی ثبت نشده است.',
    'aged' => 'زمان نمونه از بازهٔ تازگی گذشته است.',
    'future' => 'زمان نمونه در آینده است. ساعت ثبت را بررسی کنید.',
    'clock_skew' => 'زمان نمونه کمی جلوتر از زمان مشاهده است.',
];
$num = static fn (mixed $value): string => Pagination::fx_persian_num(number_format((int) $value));
$duration = static function (int $seconds) use ($num): string {
    if ($seconds < 60) {
        return $num($seconds) . ' ثانیه';
    }
    $units = [];
    foreach ([86400 => 'روز', 3600 => 'ساعت', 60 => 'دقیقه'] as $size => $label) {
        if ($seconds >= $size) {
            $units[] = $num(intdiv($seconds, $size)) . ' ' . $label;
            $seconds %= $size;
        }
    }
    return implode(' و ', $units);
};
$timeQuality = ['unknown' => 'نامشخص', 'invalid' => 'نامعتبر', 'future' => 'در آینده'];
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>سلامت موقعیت‌ها</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/activity.css?v=rel033">
    <script src="js/theme.js?v=contrast1" defer></script>
</head>
<body>
<section id="container">
    <?php require __DIR__ . '/header.php'; ?>
    <main id="main-content" class="fx-page-list">
        <div class="wrapper fx-page-list">
            <header class="fx-ops-heading">
                <div class="fx-activity__heading">
                    <span class="fx-activity__symbol"><?= Icons::icon('chart-bar') ?></span>
                    <div><h1>سلامت موقعیت‌ها</h1><p>آزمون‌های ثبت‌شدهٔ اتصال و صف‌های باز هر موقعیت</p></div>
                </div>
                <a class="btn btn-outline" href="service.php?state=open"><?= Icons::icon('list') ?> عملیات معلق</a>
            </header>
            <?php if ($error): ?>
                <p class="fx-activity__empty" role="alert">دادهٔ پایش در دسترس نیست. وضعیت اتصال پایگاه داده را بررسی کنید.</p>
            <?php elseif ($panels === []): ?>
                <p class="fx-activity__empty" role="status">هنوز موقعیتی ثبت نشده است.</p>
            <?php else: ?>
                <section class="fx-health-summary" aria-labelledby="fx-health-summary-title">
                    <div>
                        <h2 id="fx-health-summary-title">خلاصهٔ همهٔ موقعیت‌ها</h2>
                        <p>زمان مشاهده <time datetime="<?= $escape(gmdate(DATE_ATOM, $overview['snapshot'])) ?>"><bdi><?= $escape($when($overview['snapshot'])) ?></bdi></time></p>
                    </div>
                    <p>بازهٔ تازگی نمونه <?= $num(PanelHealth::FRESH_SECONDS / 60) ?> دقیقه است. دسترس‌پذیری سرویس نیاز به بررسی جداگانه دارد.</p>
                </section>
                <p class="fx-health-evidence-note">سن صف از زمان ثبت‌شده محاسبه می‌شود. در سفارش، این زمان می‌تواند با آخرین تغییر فاکتور عوض شده باشد.</p>
                <dl class="fx-health-totals">
                    <?php foreach ($networkLabels as $state => $label): ?>
                        <div data-health-total="<?= $state ?>"><dt><span class="fx-ops-badge" data-result="<?= $state ?>"><?= $label ?></span></dt><dd><?= $num($overview['totals'][$state]) ?></dd></div>
                    <?php endforeach; ?>
                </dl>
                <form id="fx-health-filters" class="fx-health-filters" aria-label="فیلتر موقعیت‌ها" hidden>
                    <div><label for="fx-health-state">وضعیت نمونه</label>
                        <select id="fx-health-state" data-native-select aria-controls="fx-health-results">
                            <option value="all">همهٔ نمونه‌ها</option>
                            <?php foreach ($networkLabels as $state => $label): ?>
                                <option value="<?= $state ?>"><?= $label ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div><label for="fx-health-sale">تنظیم فروش</label>
                        <select id="fx-health-sale" data-native-select aria-controls="fx-health-results">
                            <option value="all">همهٔ موقعیت‌ها</option>
                            <option value="active">فروش فعال</option>
                            <option value="inactive">فروش غیرفعال</option>
                        </select>
                    </div>
                    <div><label for="fx-health-backlog">صف‌های باز</label>
                        <select id="fx-health-backlog" data-native-select aria-controls="fx-health-results">
                            <option value="all">همهٔ موقعیت‌ها</option>
                            <option value="any">دارای سفارش یا تمدید باز</option>
                            <option value="orders">دارای سفارش باز</option>
                            <option value="renewals">دارای تمدید باز</option>
                            <option value="none">بدون مورد باز</option>
                        </select>
                    </div>
                    <div><label for="fx-health-sort">ترتیب</label>
                        <select id="fx-health-sort" data-native-select aria-controls="fx-health-results">
                            <option value="default">ترتیب پیش‌فرض</option>
                            <option value="priority">اولویت بررسی نمونه</option>
                            <option value="orders">بیشترین سفارش باز</option>
                            <option value="renewals">بیشترین تمدید باز</option>
                        </select>
                    </div>
                    <button class="btn btn-outline fx-health-reset" type="reset">پاک کردن فیلترها</button>
                </form>
                <p id="fx-health-count" class="fx-health-count" role="status"><?= $num(count($overview['panels'])) ?> از <?= $num(count($overview['panels'])) ?> موقعیت</p>
                <p id="fx-health-no-results" class="fx-activity__empty" hidden>موقعیتی با این فیلترها پیدا نشد.</p>
                <div id="fx-health-results" class="fx-health-grid">
                    <?php foreach ($overview['panels'] as $row): $panel = $row['panel']; ?>
                        <article class="fx-health-panel" data-state="<?= $row['state'] ?>" data-sale="<?= $row['sale'] ?>"
                                 data-orders="<?= $row['orders'] ?>" data-renewals="<?= $row['renewals'] ?>"
                                 data-priority="<?= $row['priority'] ?>" data-position="<?= $row['position'] ?>">
                            <header>
                                <div><h2><bdi><?= $escape($panel['name_panel']) ?></bdi></h2><span><bdi><?= $escape($panel['type']) ?></bdi> · <?= $row['sale'] === 'active' ? 'فروش فعال' : 'فروش غیرفعال' ?></span></div>
                                <span class="fx-ops-badge" data-result="<?= $row['state'] ?>"><?= $networkLabels[$row['state']] ?></span>
                            </header>
                            <?php if (isset($sampleNotes[$row['sample_detail']])): ?>
                                <p class="fx-health-sample-note"><?= $sampleNotes[$row['sample_detail']] ?></p>
                            <?php endif; ?>
                            <dl>
                                <div><dt>آخرین آزمون</dt><dd><bdi><?= $escape($when($panel['checked_at'])) ?></bdi></dd></div>
                                <div><dt>آخرین اتصال موفق</dt><dd><bdi><?= $escape($when($panel['successful_at'])) ?></bdi></dd></div>
                                <?php foreach (['order' => ['سفارش باز', 'پرداخت‌نشده / در انتظار', 'orders'],
                                    'renewal' => ['تمدید باز', 'موارد حل‌نشدهٔ صف', 'renewals']] as $queue => [$label, $note, $field]):
                                    $evidence = $row[$queue . '_age']; ?>
                                    <div class="fx-health-queue" data-queue="<?= $queue ?>">
                                        <dt><?= $label ?></dt>
                                        <dd><bdi><?= $num($row[$field]) ?></bdi><small><?= $note ?></small>
                                            <?php if ($evidence['state'] !== 'empty'): ?>
                                                <small class="fx-health-age" data-age-state="<?= $evidence['state'] ?>">
                                                    <?= match ($evidence['state']) {
                                                        'known' => 'سن قدیمی‌ترین زمان ثبت‌شده ' . $duration($evidence['seconds']),
                                                        'unknown' => 'سن قابل تعیین نیست',
                                                        default => 'شواهد زمانی در دسترس نیست',
                                                    } ?>
                                                </small>
                                                <?php if ($evidence['counts'] !== null): ?>
                                                    <small class="fx-health-time-quality">
                                                        <?php foreach ($timeQuality as $kind => $quality): ?>
                                                            <span data-time-quality="<?= $kind ?>"><?= $quality ?> <bdi><?= $num($evidence['counts'][$kind]) ?></bdi></span>
                                                        <?php endforeach; ?>
                                                    </small>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </dd>
                                    </div>
                                <?php endforeach; ?>
                            </dl>
                            <a class="btn btn-outline btn-sm" href="subscriptions.php?panel=<?= rawurlencode($panel['name_panel']) ?>">اشتراک‌های این موقعیت <?= Icons::icon('chevron-left') ?></a>
                        </article>
                    <?php endforeach; ?>
                </div>
                <script>
                (() => {
                    const form = document.getElementById('fx-health-filters');
                    const results = document.getElementById('fx-health-results');
                    const rows = Array.from(results.children, element => ({
                        element, ...element.dataset,
                        orders: Number(element.dataset.orders), renewals: Number(element.dataset.renewals),
                        priority: Number(element.dataset.priority), position: Number(element.dataset.position)
                    }));
                    const [state, sale, backlog, sort] = form.querySelectorAll('select');
                    const count = document.getElementById('fx-health-count');
                    const empty = document.getElementById('fx-health-no-results');
                    const number = new Intl.NumberFormat('fa-IR');
                    const backlogFilters = new Map([
                        ['any', row => row.orders > 0 || row.renewals > 0],
                        ['orders', row => row.orders > 0],
                        ['renewals', row => row.renewals > 0],
                        ['none', row => row.orders === 0 && row.renewals === 0]
                    ]);
                    const sorters = new Map([
                        ['priority', (a, b) => a.priority - b.priority],
                        ['orders', (a, b) => b.orders - a.orders],
                        ['renewals', (a, b) => b.renewals - a.renewals]
                    ]);
                    let lastSort = 'default';
                    function show() {
                        const stateValue = state.value || 'all';
                        const saleValue = sale.value || 'all';
                        const hasBacklog = backlogFilters.get(backlog.value);
                        const sortValue = sorters.has(sort.value) ? sort.value : 'default';
                        if (sortValue !== lastSort) {
                            const compare = sorters.get(sortValue);
                            rows.sort((a, b) => (compare ? compare(a, b) : 0) || a.position - b.position);
                            const ordered = document.createDocumentFragment();
                            for (const row of rows) ordered.append(row.element);
                            results.append(ordered);
                            lastSort = sortValue;
                        }
                        let visible = 0;
                        for (const row of rows) {
                            const matches = (stateValue === 'all' || row.state === stateValue)
                                && (saleValue === 'all' || row.sale === saleValue)
                                && (!hasBacklog || hasBacklog(row));
                            row.element.hidden = !matches;
                            visible += Number(matches);
                        }
                        empty.hidden = visible !== 0;
                        count.textContent = number.format(visible) + ' از ' + number.format(rows.length) + ' موقعیت';
                    }
                    form.addEventListener('change', show);
                    form.addEventListener('reset', event => {
                        event.preventDefault();
                        state.value = 'all';
                        sale.value = 'all';
                        backlog.value = 'all';
                        sort.value = 'default';
                        show();
                    });
                    form.addEventListener('submit', event => event.preventDefault());
                    form.hidden = false;
                })();
                </script>
            <?php endif; ?>
        </div>
    </main>
</section>
</body>
</html>
