<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\PanelReport;
use Faoxima\Admin\Reporting\CustomerCohortReport;
use Faoxima\Admin\Reporting\PurchaseRetentionReport;
use Faoxima\Admin\Reporting\ReportViewContext;
use Faoxima\Admin\Reporting\WalletAccountingReport;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
require_once dirname(__DIR__) . '/jdf.php';

$error = '';
$data = null;
$resolvedFilter = null;
$showRecords = false;
$strictAggregateTab = in_array($_GET['tab'] ?? null, ['wallet_accounting', 'purchase_retention'], true);
$recordScope = is_string($_GET['scope'] ?? null) && in_array($_GET['scope'], ['members', 'outgoing', 'unassigned'], true) ? $_GET['scope'] : '';
try {
    if ($strictAggregateTab && !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        throw new InvalidArgumentException(PanelReport::aggregateOnlyMessage($_GET['tab']));
    }
    $filter = $resolvedFilter = PanelReport::filters($_GET);
    $aggregateMessage = PanelReport::aggregateOnlyMessage($filter['tab']);
    if ($aggregateMessage !== null && (isset($_GET['download']) || ($_GET['view'] ?? '') === 'records'
        || ($strictAggregateTab && array_key_exists('view', $_GET)))) {
        http_response_code(400);
        throw new InvalidArgumentException($aggregateMessage);
    }
    if (($_GET['download'] ?? '') === 'records') PanelReport::downloadRecords($pdo, $filter, $recordScope);
    $showRecords = ($_GET['view'] ?? '') === 'records' && !isset($_GET['download']);
    $recordPage = filter_var($_GET['p'] ?? 1, FILTER_VALIDATE_INT);
    $data = PanelReport::load($pdo, $filter, $showRecords ? max(1, (int) $recordPage) : null, $recordScope);
    if (($_GET['download'] ?? null) === 'csv') {
        PanelReport::downloadCsv($filter, $data);
    }
} catch (InvalidArgumentException $exception) {
    if ($strictAggregateTab && http_response_code() < 400) {
        http_response_code(400);
    }
    $error = $exception->getMessage();
    $filter = PanelReport::filters(array_intersect_key($_GET, ['tab' => true]));
} catch (Throwable $exception) {
    error_log('[panel reports] ' . (PanelReport::aggregateOnlyMessage($filter['tab'] ?? '') !== null
        ? $exception::class . ' ' . $exception->getCode() : $exception->getMessage()));
    $error = 'دریافت گزارش ممکن نشد. دوباره تلاش کنید.';
    $filter = $filter ?? PanelReport::filters([]);
}
$isCohort = $filter['tab'] === 'cohorts';
$cohorts = $data['cohorts'] ?? null;
$isRepeat = $filter['tab'] === 'repeat_purchases';
$repeat = $data['repeat_purchases'] ?? null;
$isRecency = $filter['tab'] === 'purchase_recency';
$recency = $data['purchase_recency'] ?? null;
$isWalletAccounting = $filter['tab'] === 'wallet_accounting';
$walletAccounting = $data['wallet_accounting'] ?? null;
$isRetention = $filter['tab'] === 'purchase_retention';
$retention = $data['purchase_retention'] ?? null;
$aggregateOnly = PanelReport::aggregateOnlyMessage($filter['tab']) !== null;
$subtitle = match ($filter['tab']) {
    'cohorts' => 'مشاهدهٔ خرید ثبت‌شده پس از ثبت‌نام',
    'repeat_purchases' => 'توزیع تعداد خریدهای ثبت‌شده در بازهٔ انتخابی',
    'purchase_recency' => 'گروه‌های خریداران بر اساس زمان و تعداد خریدهای ثبت‌شده در بازهٔ انتخابی',
    'wallet_accounting' => 'گردش ثبت‌شده و کیفیت شواهد کیف پول در بازهٔ انتخابی',
    'purchase_retention' => 'تکرار خرید در ۷ و ۳۰ روز پس از اولین خرید مشاهده‌شده در بازه',
    default => 'عملکرد فروش، پرداخت‌ها و کاربران در بازهٔ انتخابی',
};
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$number = static fn ($value): string => Pagination::fx_persian_num(number_format((float) $value));
$day = static fn (DateTimeImmutable $value): string => jdate('Y/m/d', $value->getTimestamp());
$displayPeriod = $error !== '' && ($_GET['period'] ?? null) === 'custom' ? 'custom' : $filter['period'];
$activeFilters = ReportViewContext::activeFilters($filter);
$unit = ($data['amountLabel'] ?? '') !== '';
$rangeLabel = $resolvedFilter === null ? '' : $day($resolvedFilter['from']) . ' تا ' . $day($resolvedFilter['to']);
$periodLinks = ReportViewContext::periodParams($filter);
$reportUnavailable = $data !== null && ReportViewContext::unavailable($filter, $data);
$recordTitle = ReportViewContext::recordScopeLabel($recordScope);
$reportLink = static fn (array $extra): string => 'reports.php?' . http_build_query($extra + $periodLinks);
$rate = static fn (array $record): ?float => $record['registered'] === 0 ? null
    : 100 * $record['withEvidence'] / $record['registered'];
$formatRate = static fn (?float $value): string => $value === null ? '—'
    : Pagination::fx_persian_num(str_replace('.', '٫', number_format($value, 1))) . '٪';
$overview = [
    ['تعداد ثبت‌ها', $data['all']['quantity'] ?? 0, 'list', false, ''],
    ['کاربران یکتا', $data['all']['members'] ?? 0, 'users', false, 'members'],
];
if ($unit) {
    $overview[] = [$data['amountLabel'], $data['all']['net'], 'wallet', true, ''];
    if (in_array($filter['tab'], ['sales', 'wallet'], true) || (int) $data['all']['outgoing'] > 0) {
        $overview[] = ['مبالغ کاهشی', $data['all']['outgoing'], 'arrow-down', true, 'outgoing'];
    }
}
$trend = [];
if ($data !== null && !$aggregateOnly) {
    $monthly = $filter['from']->diff($filter['to'])->days > 45;
    $interval = new DateInterval($monthly ? 'P1M' : 'P1D');
    $start = $monthly ? $filter['from']->modify('first day of this month') : $filter['from'];
    $length = $monthly ? 12 + 1 : 46;
    for ($cursor = $start; $cursor <= $filter['to'] && count($trend) < $length; $cursor = $cursor->add($interval)) {
        $trend[$cursor->format($monthly ? 'Y-m' : 'Y-m-d')] = ['date' => $cursor, 'count' => 0, 'amount' => 0];
    }
    foreach ($data['trend'] as $entry) {
        $key = $monthly ? substr($entry['bucket'], 0, 7) : $entry['bucket'];
        if (isset($trend[$key])) {
            $trend[$key]['count'] += (int) $entry['quantity'];
            $trend[$key]['amount'] += (float) $entry['amount'];
        }
    }
}
$peak = $trend === [] ? 1 : max(1, max(array_column($trend, 'count')));
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>گزارش‌ها و تحلیل | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=<?= match ($filter['tab']) {
        'purchase_retention' => 'purchase-retention1', 'wallet_accounting' => 'wallet-accounting1',
        'purchase_recency' => 'purchase-recency1', 'repeat_purchases' => 'repeat1', 'cohorts' => 'cohorts2',
        default => 'cohorts1',
    } ?>">
    <script src="js/theme.js?v=contrast1" defer></script>
    <script src="js/admin-workspace.js?v=1" defer></script>
    <style>
        #report-summary, #report-records { scroll-margin-block-start: calc(var(--header-h, 64px) + 12px); }
        .report-context .aw-card__head { flex-wrap: wrap; gap: .55rem; }
        .report-context__facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 10rem), 1fr)); gap: .45rem; margin: .6rem 0 0; }
        .report-context__facts > div { min-width: 0; padding: .45rem .6rem; border-radius: .5rem; background: var(--surface-2); }
        .report-context__facts dt { color: var(--text-muted); font-size: .79rem; }
        .report-context__facts dd { margin: .18rem 0 0; color: var(--text-main); font-weight: 600; overflow-wrap: anywhere; }
        .report-context .btn:focus-visible { outline: 2px solid var(--accent-ink); outline-offset: 3px; }
    </style>
</head>
<body>
<div id="container">
    <?php require __DIR__ . '/header.php'; ?>
    <main id="main-content"><div class="wrapper aw">
        <header class="aw-hero">
            <div class="aw-hero__identity"><span class="aw-hero__mark"><?= Icons::icon('chart-bar') ?></span>
                <div><h1>گزارش‌ها و تحلیل</h1><p><?= $escape($subtitle) ?></p></div>
            </div>
            <div class="aw-filter__actions">
                <?php if ($rangeLabel !== ''): ?><div class="aw-hero__meta"><?= Icons::icon('clock') ?><bdi><?= $escape($rangeLabel) ?></bdi></div><?php endif; ?>
                <?php if ($data !== null && !$aggregateOnly): ?>
                    <a class="btn btn-outline" href="<?= $escape($reportLink(['download' => 'csv'] + $activeFilters)) ?>"><?= Icons::icon('download') ?> خروجی CSV</a>
                <?php endif; ?>
            </div>
        </header>
        <nav class="aw-tabs" aria-label="نوع گزارش">
            <a href="commercial_overview.php">نمای مالی مدیریت</a>
            <?php foreach (PanelReport::TABS as $key => $label): ?>
                <a href="<?= $escape($reportLink(['tab' => $key])) ?>"<?= $filter['tab'] === $key ? ' aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach; ?>
        </nav>
        <?php if ($filter['tab'] === 'sales'): ?>
            <nav class="aw-tabs" aria-label="تفکیک فروش">
                <?php foreach (['panel' => 'بر اساس موقعیت', 'product' => 'بر اساس پلن'] as $groupBy => $groupLabel): ?>
                    <a href="<?= $escape($reportLink(['group_by' => $groupBy, 'dimension' => ''] + $activeFilters)) ?>"<?= $filter['group_by'] === $groupBy ? ' aria-current="page"' : '' ?>><?= $groupLabel ?></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>

        <form class="aw-card aw-filter" method="get" action="reports.php" aria-label="فیلترهای گزارش">
            <input type="hidden" name="tab" value="<?= $escape($filter['tab']) ?>">
            <?php if ($filter['tab'] === 'sales'): ?><input type="hidden" name="group_by" value="<?= $filter['group_by'] ?>"><?php endif; ?>
            <?php if ($filter['tab'] === 'manual_sales'): ?>
                <label>نوع گزارش فروش دستی
                    <select name="manual_view" data-native-select>
                        <?php foreach (PanelReport::MANUAL_VIEWS as $key => $label): ?>
                            <option value="<?= $escape($key) ?>"<?= $filter['manual_view'] === $key ? ' selected' : '' ?>><?= $escape($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
            <label>بازهٔ گزارش
                <select name="period" data-report-period data-native-select>
                    <?php foreach (PanelReport::PRESETS as $key => $label): ?>
                    <option value="<?= $escape($key) ?>"<?= $displayPeriod === (string) $key ? ' selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label data-report-custom>از تاریخ <input name="from" dir="ltr" maxlength="10" value="<?= $escape(!$strictAggregateTab && is_string($_GET['from'] ?? null) && $error !== '' ? $_GET['from'] : $day($filter['from'])) ?>" placeholder="۱۴۰۵/۰۹/۰۱"></label>
            <label data-report-custom>تا تاریخ <input name="to" dir="ltr" maxlength="10" value="<?= $escape(!$strictAggregateTab && is_string($_GET['to'] ?? null) && $error !== '' ? $_GET['to'] : $day($filter['to'])) ?>" placeholder="۱۴۰۵/۰۹/۳۰"></label>
            <?php if ($data !== null && !$aggregateOnly): ?>
                <?php if ($filter['tab'] !== 'users'): ?>
                    <label><?= $escape($data['kindLabel']) ?>
                        <select name="kind" data-native-select>
                            <option value="">همه</option>
                            <?php foreach ($data['kindOptions'] as $key => $label): ?>
                                <option value="<?= $escape($key) ?>"<?= $filter['kind'] === (string) $key ? ' selected' : '' ?>><?= $escape($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endif; ?>
                <label><?= $escape($data['dimensionLabel']) ?>
                    <select name="dimension" data-native-select>
                        <option value="">همه</option>
                        <?php foreach ($data['options'] as $option): ?>
                            <option value="<?= $escape($option['dimension']) ?>"<?= $filter['dimension'] === $option['dimension'] ? ' selected' : '' ?>><?= $escape($option['dimension']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
            <div class="aw-filter__actions"><button type="submit" class="btn btn-primary"><?= Icons::icon('filter') ?> اعمال فیلتر</button>
                <a class="btn btn-outline" href="reports.php?tab=<?= $escape($filter['tab']) ?>">پاک‌کردن</a></div>
        </form>

        <section class="aw-card report-context" id="report-summary" aria-labelledby="report-context-title">
            <header class="aw-card__head">
                <div>
                    <h2 id="report-context-title">زمینهٔ گزارش</h2>
                    <p><?= $showRecords ? 'نمای ردیف‌های شواهد · شاخص‌های خلاصه به کل نتیجهٔ فیلترشده مربوط‌اند.' : 'نمای خلاصهٔ تجمیعی' ?></p>
                </div>
                <?php if ($showRecords): ?>
                    <a class="btn btn-outline" data-report-return href="<?= $escape(ReportViewContext::returnHref($resolvedFilter)) ?>">بازگشت به خلاصهٔ گزارش</a>
                <?php endif; ?>
            </header>
            <dl class="report-context__facts">
                <div><dt>گزارش</dt><dd data-context="report"><?= $escape(PanelReport::TABS[$filter['tab']]) ?></dd></div>
                <?php if ($resolvedFilter !== null): ?>
                    <div><dt>بازهٔ گزارش (تهران)</dt><dd data-context="range"><bdi><?= $escape($rangeLabel) ?></bdi></dd></div>
                    <div><dt>گروه‌بندی</dt><dd data-context="group"><?= $escape(ReportViewContext::groupLabel($resolvedFilter, $data)) ?></dd></div>
                    <?php if ($walletAccounting !== null): ?>
                        <div><dt>پایان مشاهده (تهران، بدون احتساب)</dt>
                            <dd><time datetime="<?= $escape(gmdate('Y-m-d\TH:i:s\Z', $walletAccounting['until'])) ?>" data-wallet-cutoff><bdi><?= $escape(jdate('Y/m/d H:i:s', $walletAccounting['until'])) ?></bdi></time></dd></div>
                    <?php endif; ?>
                    <?php if ($resolvedFilter['tab'] === 'manual_sales'): ?>
                        <div><dt>نمای فروش دستی</dt><dd data-context="manual-view"><?= $escape(PanelReport::MANUAL_VIEWS[$resolvedFilter['manual_view']]) ?></dd></div>
                    <?php endif; ?>
                    <?php if (!$aggregateOnly): ?>
                        <div><dt><?= $escape($data['kindLabel'] ?? 'نوع ثبت') ?></dt><dd data-context="kind"><bdi><?= $escape($resolvedFilter['kind'] === '' ? 'همه' : ($data['kindOptions'][$resolvedFilter['kind']] ?? $resolvedFilter['kind'])) ?></bdi></dd></div>
                        <div><dt>مقدار گروه انتخاب‌شده</dt><dd data-context="dimension"><bdi><?= $escape($resolvedFilter['dimension'] === '' ? 'همه' : $resolvedFilter['dimension']) ?></bdi></dd></div>
                    <?php endif; ?>
                    <?php if ($showRecords): ?><div><dt>دامنهٔ ردیف‌ها</dt><dd data-context="scope"><?= $escape($recordTitle) ?></dd></div><?php endif; ?>
                <?php else: ?>
                    <div><dt>بازه و فیلترها</dt><dd>اعمال نشدند</dd></div>
                <?php endif; ?>
            </dl>
        </section>

        <?php if ($error !== ''): ?>
            <p class="aw-notice aw-notice--error" role="alert"><?= $escape($error) ?></p>
        <?php elseif ($isCohort): ?>
            <?php if ($cohorts === null): ?>
                <p class="aw-notice aw-notice--error" role="status">منابع ثبت‌نام یا تاریخچهٔ خرید برای محاسبهٔ این گزارش در دسترس نیستند.</p>
            <?php else:
                $totals = $cohorts['totals'];
                $incomplete = $totals['registered'] - $totals['fullyObserved'];
                $windows = array_keys($totals['mature']);
                $renderMature = static function (array $window, int $registered) use ($rate, $formatRate, $number): void {
                    $share = $rate($window);
                    $pending = $registered - $window['registered'];
                    $state = $share !== null ? 'observed' : ($pending > 0 ? 'pending' : 'empty');
                    ?>
                    <div class="aw-cohorts__window" data-window-state="<?= $state ?>">
                        <?php if ($share !== null): ?>
                            <div class="aw-cohorts__share">
                                <bdi><?= $formatRate($share) ?></bdi>
                                <span><bdi><?= $number($window['withEvidence']) ?></bdi> از <bdi><?= $number($window['registered']) ?></bdi> نفر</span>
                            </div>
                            <span class="aw-cohorts__bar" aria-hidden="true"><i style="--cohort-share:<?= $share ?>%"></i></span>
                            <?php if ($pending > 0): ?><small><bdi><?= $number($pending) ?></bdi> نفر هنوز پنجرهٔ کامل ندارند</small><?php endif; ?>
                        <?php else: ?>
                            <span aria-hidden="true">—</span>
                            <small><?= $pending > 0 ? 'پنجره هنوز برای هیچ ثبت‌نامی کامل نشده' : 'بدون ثبت‌نام' ?></small>
                        <?php endif; ?>
                    </div>
                    <?php
                };
            ?>
                <section class="aw-card aw-cohorts" aria-labelledby="cohort-title">
                    <header class="aw-card__head aw-cohorts__head">
                        <div>
                            <h2 id="cohort-title">ثبت‌نام تا خرید</h2>
                            <p>تا <?= $number(CustomerCohortReport::OBSERVATION_DAYS) ?> روز پس از ثبت‌نام</p>
                        </div>
                        <p>زمان گزارش (تهران) <bdi><?= $escape(jdate('Y/m/d H:i:s', $cohorts['observedUntil'])) ?></bdi></p>
                    </header>
                    <dl class="aw-cohorts__metrics">
                        <div><dt>ثبت‌نام‌های دارای زمان معتبر</dt><dd><bdi><?= $number($totals['registered']) ?></bdi></dd></div>
                        <div><dt>کاربران دارای شاهد خرید</dt><dd><bdi><?= $number($totals['withEvidence']) ?></bdi></dd></div>
                        <div><dt>سهم از ثبت‌نام‌ها تا زمان گزارش</dt><dd><bdi><?= $formatRate($rate($totals)) ?></bdi></dd></div>
                    </dl>
                    <?php if ($incomplete > 0): ?>
                        <p class="aw-cohorts__partial" role="status">پنجرهٔ مشاهده برای <bdi><?= $number($incomplete) ?></bdi> ثبت‌نام هنوز کامل نشده است. سهم این گروه‌ها ممکن است تغییر کند.</p>
                    <?php endif; ?>
                    <?php if ($totals['registered'] === 0): ?>
                        <p class="aw-notice" role="status">در این بازه ثبت‌نامی با زمان معتبر پیدا نشد. سهم خرید قابل محاسبه نیست.</p>
                    <?php endif; ?>
                    <p class="aw-note" id="cohort-method">بازهٔ انتخابی، زمان ثبت‌نام را تعیین می‌کند. هر کاربر با حداقل یک شاهد ثبت‌شدهٔ خرید اشتراک در پنجرهٔ مشاهده یک‌بار شمرده می‌شود. ثبت‌های فاقد زمان معتبر کنار گذاشته می‌شوند. شاهد خرید لزوماً نخستین پرداخت کاربر را مشخص نمی‌کند.</p>
                    <section class="aw-cohorts__comparison" aria-labelledby="cohort-mature-title">
                        <h3 id="cohort-mature-title">نرخ خرید پس از تکمیل پنجره</h3>
                        <p class="aw-note" id="cohort-mature-method">مخرج هر نرخ فقط ثبت‌نام‌هایی است که فرصت مشاهدهٔ کامل همان پنجره را داشته‌اند. خرید از لحظهٔ ثبت‌نام تا پیش از پایان پنجره شمرده می‌شود.</p>
                        <div class="aw-cohorts__comparison-grid">
                            <?php foreach ($windows as $days): ?>
                                <div class="aw-cohorts__comparison-card" data-cohort-window="<?= $days ?>">
                                    <h4>پنجرهٔ <?= $number($days) ?> روزه</h4>
                                    <?php $renderMature($totals['mature'][$days], $totals['registered']); ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                    <?php if ($totals['registered'] > 0): ?>
                        <table class="aw-table aw-cohorts__table" role="table" aria-describedby="cohort-method cohort-mature-method">
                            <caption>گروه‌های <?= $cohorts['monthly'] ? 'ماهانهٔ میلادی' : 'روزانه' ?> بر اساس تاریخ ثبت‌نام</caption>
                            <thead role="rowgroup"><tr role="row">
                                <th scope="col" role="columnheader">دورهٔ ثبت‌نام</th>
                                <th scope="col" role="columnheader">ثبت‌نام‌ها</th>
                                <th scope="col" role="columnheader">دارای شاهد خرید و سهم</th>
                                <th scope="col" role="columnheader">پنجرهٔ مشاهده</th>
                                <?php foreach ($windows as $days): ?>
                                    <th scope="col" role="columnheader">نرخ در <?= $number($days) ?> روز کامل</th>
                                <?php endforeach; ?>
                            </tr></thead>
                            <tbody role="rowgroup">
                            <?php foreach ($cohorts['rows'] as $row):
                                $share = $rate($row);
                                $full = $row['registered'] === $row['fullyObserved'];
                            ?>
                                <tr role="row">
                                    <th scope="row" role="rowheader"><bdi><?= $escape($day($row['from'])) ?></bdi>
                                        <?php if ($row['from'] < $row['to']): ?> تا <bdi><?= $escape($day($row['to'])) ?></bdi><?php endif; ?></th>
                                    <td role="cell"><span class="aw-cohorts__mobile-label" aria-hidden="true">ثبت‌نام‌ها</span><bdi><?= $number($row['registered']) ?></bdi></td>
                                    <td role="cell">
                                        <span class="aw-cohorts__mobile-label" aria-hidden="true">دارای شاهد خرید و سهم</span>
                                        <div class="aw-cohorts__share">
                                            <span><bdi><?= $number($row['withEvidence']) ?></bdi> نفر</span>
                                            <bdi><?= $formatRate($share) ?></bdi>
                                        </div>
                                        <?php if ($share !== null): ?>
                                            <span class="aw-cohorts__bar" aria-hidden="true"><i style="--cohort-share:<?= $share ?>%"></i></span>
                                        <?php endif; ?>
                                    </td>
                                    <td role="cell" class="aw-cohorts__observation"><span class="aw-cohorts__mobile-label" aria-hidden="true">پنجرهٔ مشاهده</span>
                                        <?php if ($row['registered'] === 0): ?>—
                                        <?php elseif ($full): ?>کامل
                                        <?php else: ?><span class="aw-cohorts__observing">ناتمام</span> <bdi><?= $number($row['fullyObserved']) ?></bdi> از <bdi><?= $number($row['registered']) ?></bdi> کامل
                                        <?php endif; ?>
                                    </td>
                                    <?php foreach ($windows as $days): ?>
                                        <td role="cell" data-cohort-window="<?= $days ?>">
                                            <span class="aw-cohorts__mobile-label" aria-hidden="true">نرخ در <?= $number($days) ?> روز کامل</span>
                                            <?php $renderMature($row['mature'][$days], $row['registered']); ?>
                                        </td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        <?php elseif ($isRepeat): ?>
            <section class="aw-card aw-repeat" aria-labelledby="repeat-title">
                <header class="aw-card__head aw-repeat__head">
                    <div><h2 id="repeat-title">خرید تکراری در بازه</h2>
                        <p>تعداد فاکتورهای خرید اشتراک به‌ازای هر خریدار در بازهٔ انتخابی.</p></div>
                    <?php if ($repeat !== null): ?>
                        <p>شواهد پیش از <bdi><?= $escape(jdate('Y/m/d H:i:s', $repeat['until'])) ?></bdi> (تهران)</p>
                    <?php endif; ?>
                </header>
                <?php if ($reportUnavailable): ?>
                    <p class="aw-notice aw-notice--error" data-repeat-state="unavailable" role="status">منابع فاکتور یا تاریخچهٔ خرید برای محاسبهٔ گزارش در دسترس نیستند.</p>
                <?php elseif ($repeat !== null):
                    $buyers = $repeat['buyers'];
                    $repeatRate = $buyers === 0 ? null : 100 * $repeat['repeatBuyers'] / $buyers;
                ?>
                    <dl class="aw-repeat__summary">
                        <div><dt>خریداران ثبت‌شده در بازه</dt><dd data-repeat="buyers"><bdi><?= $number($buyers) ?></bdi></dd></div>
                        <div><dt>سهم خریداران با دو خرید یا بیشتر</dt><dd data-repeat="share"><bdi><?= $formatRate($repeatRate) ?></bdi></dd>
                            <dd class="aw-repeat__denominator"><bdi><?= $number($repeat['repeatBuyers']) ?></bdi> از <bdi><?= $number($buyers) ?></bdi> خریدار ثبت‌شده</dd></div>
                    </dl>
                    <?php if ($buyers === 0): ?>
                        <p class="aw-notice" data-repeat-state="empty" role="status">در این بازه خرید قابل شمارشی ثبت نشده است.</p>
                    <?php endif; ?>
                    <dl class="aw-repeat__groups" aria-label="گروه‌های تعداد خرید">
                        <?php foreach ([1 => 'یک خرید', 2 => 'دو خرید', 3 => 'سه خرید یا بیشتر'] as $group => $label):
                            $size = $repeat['groups'][$group];
                            $percent = $buyers === 0 ? 0 : round(100 * $size / $buyers, 2);
                        ?>
                            <div><dt><?= $label ?></dt><dd data-repeat-group="<?= $group ?>"><bdi><?= $number($size) ?></bdi> خریدار</dd>
                                <dd class="aw-repeat__bar" aria-hidden="true"><i style="--repeat-share:<?= $percent ?>%"></i></dd></div>
                        <?php endforeach; ?>
                    </dl>
                    <?php if ($repeat['undated'] || $repeat['invalidDated']): ?>
                        <div class="aw-notice aw-repeat__quality" data-repeat-state="invalid" role="status">
                            <strong>بخشی از شواهد قابل شمارش نیست.</strong>
                            <?php if ($repeat['invalidDated']): ?><p><bdi><?= $number($repeat['invalidDated']) ?></bdi> ردیف در بازه، شناسهٔ معتبر خریدار یا فاکتور ندارد.</p><?php endif; ?>
                            <?php if ($repeat['undated']): ?><p>در کل منابع، بازهٔ زمانی <bdi><?= $number($repeat['undated']) ?></bdi> ردیف به‌دلیل تاریخ نامعتبر یا غایب مشخص نیست.</p><?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <p class="aw-note">تمدید، خدمات اضافه، خرید آزمایشی و فروش دستی در شمارش جایی ندارند. سهم نمایش‌داده‌شده فقط به خریداران و خریدهای ثبت‌شده در همین بازه مربوط است.</p>
                <?php endif; ?>
            </section>
        <?php elseif ($isRecency): ?>
            <section class="aw-card aw-recency" aria-labelledby="recency-title">
                <header class="aw-card__head aw-recency__head">
                    <div><h2 id="recency-title">تازگی و تعداد خرید در بازه</h2>
                        <p>هر خریدار فقط در یک خانه شمارش می‌شود.</p></div>
                    <?php if ($recency !== null): ?>
                        <p>پایان مشاهده (تهران) <bdi data-recency-cutoff><?= $escape(jdate('Y/m/d H:i:s', $recency['until'])) ?></bdi></p>
                    <?php endif; ?>
                </header>
                <?php if ($reportUnavailable): ?>
                    <p class="aw-notice aw-notice--error" data-recency-state="unavailable" role="status">منابع فاکتور یا تاریخچهٔ خرید برای محاسبهٔ گزارش در دسترس نیستند.</p>
                <?php elseif ($recency !== null): ?>
                    <dl class="aw-repeat__summary aw-recency__summary">
                        <div><dt>کل خریداران قابل شمارش در بازه</dt><dd><bdi data-recency-buyers><?= $number($recency['buyers']) ?></bdi></dd></div>
                    </dl>
                    <?php if ($recency['buyers'] === 0): ?>
                        <p class="aw-notice" data-recency-state="empty" role="status">در این بازه خرید قابل شمارشی ثبت نشده است.</p>
                    <?php endif; ?>
                    <p class="aw-note" id="recency-method">فقط خریدهای ثبت‌شدهٔ همین بازه، از آغاز بازه تا پیش از پایان مشاهده، شمرده می‌شوند. فاصله از آخرین خرید قابل شمارش تا پایان مشاهده بر حسب دوره‌های کامل ۲۴ ساعته است.</p>
                    <table class="aw-table aw-recency__matrix" aria-describedby="recency-method">
                        <caption>تعداد خریداران یکتا در هر گروه</caption>
                        <thead><tr><th scope="col">روز از آخرین خرید</th><th scope="col">۱ خرید</th>
                            <th scope="col">۲ خرید</th><th scope="col">۳ خرید یا بیشتر</th><th scope="col">جمع</th></tr></thead>
                        <tbody>
                            <?php foreach ([0 => '۰ تا ۶', 7 => '۷ تا ۲۹', 30 => '۳۰ یا بیشتر'] as $age => $label):
                                $group = $recency['matrix'][$age]; ?>
                                <tr><th scope="row"><?= $label ?></th>
                                    <?php foreach ($group as $frequency => $count): ?>
                                        <td><bdi data-recency-cell="<?= $age ?>-<?= $frequency ?>"><?= $number($count) ?></bdi></td>
                                    <?php endforeach; ?>
                                    <td><bdi data-recency-row="<?= $age ?>"><?= $number(array_sum($group)) ?></bdi></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr><th scope="row">جمع</th>
                            <?php foreach ($recency['groups'] as $frequency => $count): ?>
                                <td><bdi data-recency-total="<?= $frequency ?>"><?= $number($count) ?></bdi></td>
                            <?php endforeach; ?>
                            <td><bdi><?= $number($recency['buyers']) ?></bdi></td></tr></tfoot>
                    </table>
                    <p class="aw-note" data-recency-state="<?= $recency['invalidDated'] || $recency['undated'] ? 'invalid' : 'quality' ?>">
                        <bdi><?= $number($recency['invalidDated']) ?></bdi> ردیف در بازه شناسهٔ معتبر خریدار یا فاکتور ندارد.
                        بازهٔ <bdi><?= $number($recency['undated']) ?></bdi> ردیف در کل منابع به‌دلیل تاریخ نامعتبر یا غایب مشخص نیست.
                    </p>
                    <p class="aw-note">تمدید، خدمات اضافه، خرید آزمایشی و فروش دستی شمرده نمی‌شوند. این گروه‌بندی فقط رفتار ثبت‌شده در بازه را توصیف می‌کند.</p>
                <?php endif; ?>
            </section>
        <?php elseif ($isRetention): ?>
            <section class="aw-card aw-retention" aria-labelledby="retention-title">
                <header class="aw-card__head aw-retention__head">
                    <div><h2 id="retention-title">پیگیری خرید تکراری</h2></div>
                    <?php if ($retention !== null): ?>
                        <p>پایان مشاهده (تهران، بدون احتساب)
                            <time datetime="<?= $escape(gmdate('Y-m-d\TH:i:s\Z', $retention['until'])) ?>" data-retention-cutoff><bdi><?= $escape(jdate('Y/m/d H:i:s', $retention['until'])) ?></bdi></time>
                        </p>
                    <?php endif; ?>
                </header>
                <?php if ($reportUnavailable): ?>
                    <p class="aw-notice aw-notice--error" data-retention-state="unavailable" role="status">منابع خرید برای محاسبهٔ گزارش در دسترس نیستند.</p>
                <?php elseif ($retention['state'] === 'over_limit'): ?>
                    <p class="aw-notice" data-retention-state="over_limit" role="status">شواهد از ظرفیت این گزارش بیشتر است. بازهٔ کوتاه‌تری برای اولین خرید انتخاب کنید.</p>
                <?php elseif ($retention['state'] === 'query_budget'): ?>
                    <p class="aw-notice" data-retention-state="query_budget" role="status">محاسبه در زمان مجاز کامل نشد. دوباره با بازهٔ کوتاه‌تری تلاش کنید.</p>
                <?php else:
                    $totals = $retention['totals'];
                    $pending = $totals['buyers'] - $totals['windows'][30]['observed'];
                    ?>
                    <?php if ($pending > 0): ?>
                        <p class="aw-notice" data-retention-state="pending" role="status">پیگیری ۳۰ روزهٔ <bdi><?= $number($pending) ?></bdi> خریدار هنوز کامل نشده است. با کامل‌شدن هر پنجره، خریدار به مخرج همان ستون اضافه می‌شود.</p>
                    <?php endif; ?>
                    <?php if ($retention['invalidDated'] || $retention['undated']): ?>
                        <p class="aw-notice" data-retention-state="partial" role="status">
                            بخشی از شواهد قابل شمارش نیست. <bdi><?= $number($retention['invalidDated']) ?></bdi> ردیف در دورهٔ مشاهده شناسهٔ معتبر ندارد.
                            زمان <bdi><?= $number($retention['undated']) ?></bdi> ردیف در کل منابع قابل تشخیص نیست.
                        </p>
                    <?php endif; ?>
                    <?php if ($totals['buyers'] === 0): ?>
                        <p class="aw-notice" data-retention-state="<?= $retention['invalidDated'] || $retention['undated'] ? 'no-countable' : 'empty' ?>" role="status">در این بازه خرید قابل شمارشی ثبت نشده است.</p>
                    <?php endif; ?>
                    <p class="aw-note" id="retention-method">اولین خرید ثبت‌شدهٔ هر خریدار در بازهٔ انتخابی، مبنای گروه‌بندی است. این خریدار ممکن است پیش از بازه هم خرید کرده باشد. خرید دیگری پس از زمان خرید مبنا و پیش از انتهای پنجره شمرده می‌شود. هر روزِ پیگیری ۲۴ ساعت است و پیگیری می‌تواند بعد از بازهٔ انتخابی ادامه پیدا کند. فروش دستی، سرویس تست و تمدید در محاسبه وارد نمی‌شوند.</p>
                    <p class="aw-note" id="retention-denominator">هر ستون تعداد خریداران دارای خرید مجدد از میان خریداران با پنجرهٔ کامل و درصد آن را نشان می‌دهد.</p>
                    <table class="aw-table aw-retention__table" aria-describedby="retention-method retention-denominator">
                        <caption>گروه‌های ماهانهٔ میلادی با تاریخ شروع و پایان شمسی</caption>
                        <thead><tr><th scope="col">تاریخ گروه</th><th scope="col">خریداران</th>
                            <?php foreach (PurchaseRetentionReport::WINDOWS as $days): ?>
                                <th scope="col"><?= $number($days) ?> روز</th>
                            <?php endforeach; ?>
                        </tr></thead>
                        <?php foreach (['tbody' => $retention['rows'], 'tfoot' => [$totals]] as $section => $rows): ?>
                            <<?= $section ?>>
                            <?php foreach ($rows as $row): ?>
                                <tr<?= $section === 'tfoot' ? ' data-retention-total' : '' ?>>
                                    <th scope="row"><?php if ($section === 'tfoot'): ?>کل بازه<?php else: ?>
                                        <bdi><?= $escape($day($row['from'])) ?></bdi>
                                        <?php if ($row['from'] < $row['to']): ?> تا <bdi><?= $escape($day($row['to'])) ?></bdi><?php endif; ?>
                                    <?php endif; ?></th>
                                    <td><bdi><?= $number($row['buyers']) ?></bdi></td>
                                    <?php foreach ($row['windows'] as $days => $metrics): ?>
                                        <td data-retention-window="<?= $days ?>">
                                            <bdi><?= $number($metrics['repeated']) ?></bdi> از <bdi><?= $number($metrics['observed']) ?></bdi>
                                            <span class="aw-retention__rate"><?php if ($metrics['observed'] === 0): ?>بدون پنجرهٔ کامل<?php else: ?>
                                                <bdi><?= $formatRate(100 * $metrics['repeated'] / $metrics['observed']) ?></bdi>
                                            <?php endif; ?></span>
                                        </td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                            </<?= $section ?>>
                        <?php endforeach; ?>
                    </table>
                <?php endif; ?>
            </section>
        <?php elseif ($isWalletAccounting): $walletSummary = $walletAccounting['summary'] ?? null; ?>
            <section class="aw-card aw-wallet-evidence" aria-labelledby="wallet-evidence-title">
                <header class="aw-card__head aw-wallet-evidence__head">
                    <div><h2 id="wallet-evidence-title">گردش ثبت‌شدهٔ کیف پول</h2>
                        <p id="wallet-evidence-unit">مبالغ به واحد قدیمیِ ثبت‌شده در کیف پول نمایش داده می‌شوند.</p></div>
                    <?php if ($walletSummary !== null): ?>
                        <p class="aw-wallet-evidence__count"><bdi dir="ltr" data-wallet-metric="row_count"><?= ReportViewContext::walletAmount((string) $walletSummary['row_count']) ?></bdi> ردیف ثبت‌شده</p>
                    <?php endif; ?>
                </header>
                <?php if ($reportUnavailable): ?>
                    <p class="aw-notice aw-wallet-evidence__status" data-wallet-state="unavailable" role="status"><?=
                        match ($walletAccounting['reason']) {
                            'aggregation_limit' => 'تعداد ردیف‌های این بازه از سقف گزارش بیشتر است. بازهٔ کوتاه‌تری انتخاب کنید.',
                            'query_budget' => 'خواندن این بازه در زمان مجاز تمام نشد. بازهٔ کوتاه‌تری انتخاب کنید.',
                            default => 'شواهد کیف پول برای این گزارش در دسترس نیستند.',
                        } ?></p>
                <?php elseif ($walletSummary !== null):
                    $walletPartial = $walletAccounting['state'] === 'partial';
                    ?>
                    <?php if ($walletPartial): ?>
                        <p class="aw-notice aw-wallet-evidence__status" data-wallet-state="partial" role="status">برخی شواهد ثبت ناقص‌اند. جمع مبالغ فقط از ردیف‌های دارای مبلغ و جهت معتبر محاسبه شده است.</p>
                    <?php elseif ($walletSummary['row_count'] === 0): ?>
                        <p class="aw-notice" data-wallet-state="empty" role="status">از آغاز بازه تا پیش از پایان مشاهده، ردیفی ثبت نشده است.</p>
                    <?php endif; ?>
                    <dl class="aw-wallet-evidence__metrics" aria-describedby="wallet-evidence-unit">
                        <?php foreach (['credit' => 'افزایش ثبت‌شده', 'debit' => 'کاهش ثبت‌شده', 'net' => 'گردش خالص ثبت‌شده'] as $metric => $label): ?>
                            <div><dt><?= $label ?></dt><dd><bdi dir="ltr" data-wallet-metric="<?= $metric ?>"><?= str_replace('٬', '٬<wbr>', $escape(ReportViewContext::walletAmount($walletSummary[$metric]))) ?></bdi></dd></div>
                        <?php endforeach; ?>
                    </dl>
                    <div class="aw-wallet-evidence__quality">
                        <h3>کیفیت شواهد</h3>
                        <dl>
                            <?php foreach ([
                                'missing_balance_after' => 'مانده پس از ثبت موجود نیست',
                                'malformed_balance_after' => 'مانده پس از ثبت خارج از محدودهٔ معتبر است',
                                'malformed_movement' => 'مبلغ یا جهت گردش نامعتبر است',
                            ] as $quality => $label): ?>
                                <div><dt><?= $label ?></dt><dd><bdi dir="ltr" data-wallet-quality="<?= $quality ?>"><?= ReportViewContext::walletAmount((string) $walletSummary[$quality]) ?></bdi></dd></div>
                            <?php endforeach; ?>
                        </dl>
                    </div>
                    <?php if ($walletAccounting['categories'] !== []): ?>
                        <div class="aw-table-wrap aw-wallet-evidence__breakdown" tabindex="0" role="region" aria-labelledby="wallet-category-caption">
                            <table class="aw-table" aria-describedby="wallet-evidence-unit">
                                <caption id="wallet-category-caption">تفکیک گردش بر اساس دسته</caption>
                                <thead><tr><th scope="col">دسته</th><th scope="col">ردیف</th><th scope="col">افزایش</th><th scope="col">کاهش</th><th scope="col">گردش خالص</th></tr></thead>
                                <tbody>
                                    <?php foreach ($walletAccounting['categories'] as $category): ?>
                                        <tr data-wallet-category="<?= $escape($category['category']) ?>">
                                            <th scope="row"><?= $escape(WalletAccountingReport::categoryLabel($category['category'])) ?></th>
                                            <?php foreach (['row_count', 'credit', 'debit', 'net'] as $key): ?>
                                                <td><bdi dir="ltr"><?= ReportViewContext::walletAmount((string) $category[$key]) ?></bdi></td>
                                            <?php endforeach; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
                <p class="aw-note">این گزارش گردش‌های ثبت‌شدهٔ بازه را نشان می‌دهد. محاسبهٔ ماندهٔ ابتدا و انتهای دوره، تطبیق حساب‌ها و سود و زیان به شواهد جداگانه نیاز دارد.</p>
            </section>
        <?php elseif ($data !== null): ?>
            <div class="aw-metrics">
                <?php foreach ($overview as [$label, $value, $icon, $money, $scope]): ?>
                    <a class="aw-card aw-metric" href="<?= $escape($reportLink(['view' => 'records', 'scope' => $scope] + $activeFilters)) ?>#report-records"><span class="aw-metric__icon"><?= Icons::icon($icon) ?></span>
                        <div><span class="aw-metric__label"><?= $escape($label) ?></span>
                            <strong><bdi><?= $reportUnavailable ? '—' : $number($value) ?></bdi><?php if ($money && !$reportUnavailable): ?> <small>تومان</small><?php endif; ?></strong></div>
                    </a>
                <?php endforeach; ?>
            </div>
            <?php if ($reportUnavailable): ?>
                <p class="aw-notice aw-notice--error" role="status">منبع فروش دستی برای محاسبهٔ گزارش در دسترس نیست.</p>
            <?php elseif ((int) $data['all']['quantity'] === 0): ?>
                <p class="aw-notice" role="status"><?= $showRecords ? 'برای بازه و فیلتر انتخاب‌شده ردیفی در این نما ثبت نشده است.' : 'برای بازه و فیلتر انتخاب‌شده داده‌ای ثبت نشده است.' ?></p>
            <?php else: ?>
                <?php if ($data['records'] === null): ?>
                    <a class="btn btn-outline" href="<?= $escape($reportLink(['view' => 'records'] + $activeFilters)) ?>#report-records"><?= Icons::icon('list') ?> ردیف‌های تشکیل‌دهندهٔ گزارش</a>
                <?php else: $records = $data['records']; ?>
                    <section class="aw-card aw-report-card" id="report-records">
                        <header class="aw-card__head"><h2><?= $escape($recordTitle) ?></h2>
                            <div class="aw-filter__actions">
                                <a class="text-link" href="<?= $escape($reportLink(['download' => 'records', 'scope' => $recordScope] + $activeFilters)) ?>">CSV ردیف‌ها</a>
                                <a class="text-link" href="<?= $escape($reportLink($activeFilters)) ?>">بستن جزئیات</a>
                            </div>
                        </header>
                        <?php if (!$records['rows']): ?>
                            <p class="aw-note" role="status">در این نما ردیفی ثبت نشده است.</p>
                        <?php else: ?>
                            <p class="aw-note">صفحهٔ <?= $number($records['page']) ?> از <?= $number($records['pages']) ?> · <?= $number(count($records['rows'])) ?> ردیف در این صفحه از <?= $number($records['total']) ?> ردیف در این نما</p>
                        <?php endif; ?>
                        <div class="aw-table-wrap"><table class="aw-table aw-records">
                            <thead><tr><th>زمان</th><th>نوع و مرجع ثبت</th><th>کاربر</th><?php if ($unit): ?><th>مبلغ (تومان)</th><?php endif; ?></tr></thead>
                            <tbody><?php foreach ($records['rows'] as $entry):
                                $reference = (string) $entry['reference'];
                                $source = $recordScope === 'members' ? 'user.php?id=' . rawurlencode($reference) : match ($filter['tab']) {
                                    'sales' => in_array($entry['kind'], ['purchase','refund'], true)
                                        ? 'invoice.php?q=' . rawurlencode('order:' . $reference)
                                        : 'service.php?q=' . rawurlencode('operation:' . $reference),
                                    'payments' => 'payment.php?q=' . rawurlencode('payment:' . $reference),
                                    'users' => 'user.php?id=' . rawurlencode($reference),
                                    default => '',
                                };
                            ?>
                                <tr><td data-label="زمان"><bdi><?= $escape(jdate('Y/m/d H:i', (int) $entry['event_at'])) ?></bdi></td>
                                    <td data-label="نوع و مرجع"><?= $escape($entry['kind'] === 'member' ? 'کاربر' : ($data['kindOptions'][$entry['kind']] ?? $entry['kind'])) ?> · <?php if ($source !== '' && $reference !== ''): ?>
                                        <a href="<?= $escape($source) ?>"><bdi><?= $escape($reference) ?></bdi></a>
                                    <?php else: ?><bdi><?= $escape($reference ?: '—') ?></bdi><?php endif; ?></td>
                                    <td data-label="کاربر"><?php if (ctype_digit((string) $entry['member_id'])): ?>
                                        <a href="user.php?id=<?= rawurlencode($entry['member_id']) ?>"><bdi><?= $escape($entry['member_id']) ?></bdi></a>
                                    <?php else: ?>—<?php endif; ?></td>
                                    <?php if ($unit): ?><td data-label="تومان"><bdi><?= $number($entry['amount']) ?></bdi></td><?php endif; ?></tr>
                            <?php endforeach; ?></tbody>
                        </table></div>
                        <?= Pagination::fx_pager_html($records['page'], $records['pages'], $records['total'], count($records['rows']), 'reports.php', ['view' => 'records', 'scope' => $recordScope] + $activeFilters + $periodLinks, pageSize: $records['pageSize']) ?>
                    </section>
                <?php endif; ?>
                <section class="aw-card aw-report-card" aria-labelledby="trend-title">
                    <div class="aw-card__head"><div><h2 id="trend-title">روند <?= $monthly ? 'ماهانهٔ میلادی' : 'روزانه' ?></h2>
                        <p>تعداد ثبت‌ها در هر <?= $monthly ? 'ماه' : 'روز' ?>، بر اساس زمان تهران</p></div></div>
                    <div class="aw-chart" aria-hidden="true">
                        <?php foreach ($trend as $point): ?>
                            <span class="aw-chart__column" title="<?= $escape($day($point['date'])) ?> • <?= $number($point['count']) ?>" style="--level:<?= round($point['count'] / $peak * 100, 2) ?>%"><i></i></span>
                        <?php endforeach; ?>
                    </div>
                    <div class="aw-chart__axis" aria-hidden="true"><span><bdi><?= $escape($day($filter['from'])) ?></bdi></span><span><bdi><?= $escape($day($filter['to'])) ?></bdi></span></div>
                    <details class="aw-trend-data"><summary>جدول روند</summary>
                        <div class="aw-table-wrap"><table class="aw-table">
                            <thead><tr><th>تاریخ</th><th>تعداد</th><?php if ($unit): ?><th>گردش مبلغ (تومان)</th><?php endif; ?></tr></thead>
                            <tbody><?php foreach ($trend as $point):
                                $pointStart = max($point['date'], $filter['from']);
                                $pointEnd = $monthly ? min($point['date']->modify('last day of this month'), $filter['to']) : $pointStart;
                                $pointUrl = $reportLink(['view' => 'records', 'period' => 'custom', 'from' => $pointStart->format('Y-m-d'), 'to' => $pointEnd->format('Y-m-d')] + $activeFilters);
                            ?><tr><td><a href="<?= $escape($pointUrl) ?>#report-records"><bdi><?= $escape($monthly ? $point['date']->format('Y-m') : $day($point['date'])) ?></bdi></a></td><td><?= $number($point['count']) ?></td>
                                <?php if ($unit): ?><td><bdi><?= $number($point['amount']) ?></bdi></td><?php endif; ?></tr><?php endforeach; ?></tbody>
                        </table></div>
                    </details>
                </section>
                <div class="aw-report-grid">
                    <?php foreach ([['تفکیک گزارش', $data['groups'], 'label'], [$data['dimensionLabel'], $data['details'], 'dimension']] as [$title, $rows, $column]): ?>
                    <section class="aw-card aw-report-card">
                        <div class="aw-card__head"><h2><?= $escape($title) ?></h2></div>
                        <div class="aw-table-wrap"><table class="aw-table">
                            <thead><tr><th>عنوان</th><th>تعداد</th><?php if ($unit): ?><th>مبلغ (تومان)</th><?php endif; ?></tr></thead>
                            <tbody>
                            <?php foreach ($rows as $item): ?><tr>
                                <td><?php if ($column === 'dimension' && $item[$column] !== null): ?>
                                    <a href="<?= $escape($reportLink(['view' => 'records', 'dimension' => $item[$column]] + $activeFilters)) ?>#report-records"><?= $escape($item[$column]) ?></a>
                                    <?php elseif ($column === 'label'): ?>
                                    <a href="<?= $escape($reportLink(['view' => 'records', 'kind' => $item['kind']] + $activeFilters)) ?>#report-records"><?= $escape($item[$column]) ?></a>
                                    <?php elseif ($column === 'dimension'): ?><a href="<?= $escape($reportLink(['view' => 'records', 'scope' => 'unassigned', 'dimension' => ''] + $activeFilters)) ?>#report-records">ثبت‌نشده</a>
                                    <?php else: ?><?= $escape($item[$column] ?? 'ثبت‌نشده') ?><?php endif; ?>
                                </td>
                                <td><?= $number($item['quantity']) ?></td>
                                <?php if ($unit): ?><td><bdi><?= $number($item['amount']) ?></bdi></td><?php endif; ?>
                            </tr><?php endforeach; ?>
                            </tbody>
                        </table></div>
                    </section>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($filter['tab'] === 'sales'): ?>
                <p class="aw-note">فروش خالص حاصل خرید، تمدید و خرید حجم و زمان پس از کسر بازگشت وجه است. فیلتر موقعیت از موقعیت فعلی اشتراک استفاده می‌کند و موقعیتِ سفارش‌های حذف‌شده ممکن است ثبت نشده باشد.</p>
            <?php elseif ($filter['tab'] === 'payments'): ?>
                <p class="aw-note">مبلغ دریافت فقط پرداخت‌های تأییدشدهٔ ثبت‌شده است. این مبلغ با فروش اشتراک یا گردش کیف پول جمع نمی‌شود.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div></main>
</div>
</body>
</html>
