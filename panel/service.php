<?php

use Faoxima\Orders\Presentation\OrderEvidence;
use Faoxima\Admin\Web\Pages\ServiceQueueView;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Admin\Web\Support\PanelAccess;

require_once __DIR__ . '/../src/bootstrap.php';
$adminWebPage = 'service.php';

// legacy runtime bootstrap (global scope): session settings, config.php, ad_boot.php and library loads
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_httponly', '1');
\Faoxima\Admin\Web\Support\Csrf::fx_session_start();
require_once __DIR__ . '/../config.php';
if (!@include_once __DIR__ . '/lib/ad_boot.php') { http_response_code(503); header('Retry-After: 3600'); exit; }
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/lib/bulk_delete.php';
require_once __DIR__ . '/lib/date_filter.php';
require_once __DIR__ . '/lib/status_filter.php';
require_once __DIR__ . '/lib/search_filter.php';

if (\Faoxima\Admin\Web\Pages\ServiceRequest::handle(
        df: $df,
        listservices: $listservices,
        pdo: $pdo ?? null,
        pg: $pg,
        svcDateKeep: $svcDateKeep,
        svcFilterActive: $svcFilterActive,
        svcFilterCriteria: $svcFilterCriteria,
        svcFilterParams: $svcFilterParams,
        svcQ: $svcQ,
        svcStatus: $svcStatus,
        svcStatusActive: $svcStatusActive,
        svcTypeOptions: $svcTypeOptions,
        overview: $overview
    ) !== true) {
    unset($adminWebPage);
    return;
}

unset($adminWebPage);
$openOnly = ($_GET['state'] ?? '') === 'open';
$stateFilter = $openOnly ? ['state' => 'open'] : [];
$queue = ServiceQueueView::present($listservices, $svcFilterParams, $openOnly);
$serviceEscape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>عملیات اشتراک | ربات فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/activity.css?v=contrast1">
    <script src="js/theme.js?v=contrast1" defer></script>
    <style>
        .fx-service-queue { padding: clamp(14px, 2.4vw, 22px); margin-block-end: 16px; }
        .fx-service-queue h2 { font-size: 1.05rem; margin: 0; }
        .fx-service-queue h3 { font-size: .88rem; margin: 0 0 8px; }
        .fx-service-queue p { color: var(--text-muted); margin: 4px 0 0; overflow-wrap: anywhere; }
        .fx-service-queue .fx-ops-tabs { margin-block: 12px; }
        .fx-service-queue .fx-ops-tabs a { min-height: 44px; }
        .fx-service-queue .fx-ops-tabs a[aria-current="page"] { color: var(--accent-ink); }
        .fx-service-queue a:focus-visible { outline: 2px solid var(--accent-ink); outline-offset: 3px; }
        .fx-service-queue__context, .fx-service-queue__counts { display: grid; gap: 8px; margin: 12px 0 0; }
        .fx-service-queue__context { grid-template-columns: repeat(auto-fit, minmax(min(100%, 10rem), 1fr)); }
        .fx-service-queue__counts { grid-template-columns: repeat(auto-fit, minmax(min(100%, 8rem), 1fr)); }
        .fx-service-queue__context > div, .fx-service-queue__counts > div { min-width: 0; padding: 8px 10px; border: 1px solid var(--border-mid); border-radius: var(--radius-md); background: var(--surface-1); }
        .fx-service-queue .invoice-overview__main { margin-block: 4px 0; min-width: 0; }
        .fx-service-queue .invoice-overview__main strong { font-size: 1.35rem; }
        .fx-service-queue__context dt { color: var(--text-muted); font-size: .8rem; }
        .fx-service-queue dd { margin: 3px 0 0; color: var(--text-main); font-weight: 700; overflow-wrap: anywhere; }
        .fx-service-queue__counts dd { font-size: 1.1rem; }
        .fx-service-queue__counts :is(.badge, .fx-ops-badge) { white-space: normal; overflow-wrap: anywhere; }
        .fx-service-queue__breakdown { margin-block-start: 16px; }
        .fx-service-queue .invoice-reset { display: inline-flex; align-items: center; min-height: 44px; margin-block-start: 10px; }
    </style>
</head>
<body>

<section id="container">
    <?php include("header.php"); ?>

    <section id="main-content">
        <div class="wrapper fx-page-list fx-page-services">

            <div class="page-head">
                <div>
                    <div class="page-head__title">
                        <svg class="svg-icon svg-lg" viewBox="0 0 138.518 138.518" aria-hidden="true"><g fill="currentColor" stroke="none"><path d="M20.547,112.328c2.083,0,3.771,1.691,3.771,3.776c0,2.079-1.688,3.765-3.771,3.765c-2.084,0-3.773-1.686-3.773-3.765C16.774,114.02,18.463,112.328,20.547,112.328z"/><path d="M20.547,78.709c2.083,0,3.771,1.69,3.771,3.775c0,2.08-1.688,3.766-3.771,3.766c-2.084,0-3.773-1.686-3.773-3.766C16.774,80.399,18.463,78.709,20.547,78.709z"/><circle cx="20.547" cy="48.862" r="3.771"/><path d="M14.478,126.589c-2.881,0-5.244-2.354-5.244-5.248v-10.484c0-2.895,2.363-5.247,5.244-5.247h48.603c0-0.011,0-0.011,0-0.022c0-4.422,0.792-8.656,2.169-12.618H14.478c-2.881,0-5.244-2.362-5.244-5.253V77.236c0-2.893,2.363-5.246,5.244-5.246h68.345c5.56-3.126,11.962-4.923,18.779-4.923c5.976,0,11.62,1.408,16.668,3.85l-1.686-9.757c1.708-1.866,2.782-4.331,2.782-7.058V43.617c0-0.117-0.057-0.208-0.057-0.32L108.848,5.211C108.53,2.35,105.654,0,102.446,0h-81.53c-3.207,0-6.09,2.35-6.404,5.211L4.049,43.297c0,0.112-0.055,0.203-0.055,0.32v10.484c0,2.722,1.071,5.192,2.78,7.058L4.049,76.914c0,0.115-0.055,0.208-0.055,0.322v10.485c0,2.719,1.071,5.192,2.78,7.059l-2.725,15.754c0,0.114-0.055,0.207-0.055,0.322v10.484c0,5.784,4.706,10.49,10.484,10.49h58.999c-1.521-1.631-2.91-3.371-4.13-5.242H14.478L14.478,126.589z M9.239,43.617c0-2.893,2.365-5.25,5.246-5.25h94.401c2.885,0,5.248,2.358,5.248,5.25v10.484c0,2.893-2.363,5.25-5.248,5.25H14.478c-2.881,0-5.244-2.357-5.244-5.25V43.617H9.239z"/><path d="M101.603,72.679c-18.178,0-32.919,14.73-32.919,32.92c0,18.178,14.741,32.919,32.919,32.919c18.181,0,32.921-14.741,32.921-32.919C134.523,87.42,119.783,72.679,101.603,72.679z M118.064,110.534h-11.531v11.519h-9.871v-11.519H85.133v-9.883h11.529V89.133h9.871v11.519h11.531V110.534z"/></g></svg>
                        عملیات اشتراک
                    </div>
                    <div class="page-head__sub">گزارش تمدید، انتقال، تغییر موقعیت و سایر عملیات</div>
                </div>
            </div>

            <?php echo \Faoxima\Admin\Web\Support\BulkDelete::fx_bulk_delete_flash_html(); ?>

            <?php echo \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_flash_html(); ?>

            <?php if (isset($_SESSION['service_reconciliation'])): ?>
                <p class="alert alert-info" role="status"><?= $serviceEscape($_SESSION['service_reconciliation']) ?></p>
                <?php unset($_SESSION['service_reconciliation']); ?>
            <?php endif; ?>
            <nav aria-label="خرید و عملیات اشتراک" class="fx-ops-tabs">
                <?php if (PanelAccess::allows($__header_admin, 'invoice.php', 'GET', $__owner)): ?>
                    <a href="invoice.php">سفارش‌های خرید</a>
                <?php endif; ?>
                <a href="payment.php">تراکنش‌ها</a>
                <a href="receipts.php">رسیدها</a>
                <a href="cancelService.php">بازگشت وجه</a>
                <?php if ($__hdr_can_manage_subscriptions): ?>
                    <a href="activity.php?activity_source=service_other#activity-history">سوابق ثبت‌شده</a>
                <?php endif; ?>
            </nav>
            <form id="reconcileMove" method="post" action="service.php?state=open">
                <?= \Faoxima\Admin\Web\Support\Csrf::fx_csrf_field() ?>
            </form>
            <section id="service-queue" class="card fx-service-queue" aria-labelledby="service-queue-title">
                <h2 id="service-queue-title">نمای عملیات اشتراک</h2>
                <nav aria-label="دامنهٔ عملیات" class="fx-ops-tabs">
                    <a href="<?= $serviceEscape($queue['all_href']) ?>" <?= !$openOnly ? 'aria-current="page"' : '' ?>>همهٔ عملیات</a>
                    <a href="<?= $serviceEscape($queue['open_href']) ?>" <?= $openOnly ? 'aria-current="page"' : '' ?>>عملیات معلق</a>
                </nav>
                <?php if ($openOnly): ?>
                    <p>نمای معلق شامل عملیات ثبت‌شده در انتظار پردازش، در حال پردازش و نیازمند بررسی است.</p>
                <?php endif; ?>
                <div class="invoice-overview__main"><div>
                    <span>کل نتایج این نما</span>
                    <strong id="service-queue-total"><?= Pagination::fx_persian_num(number_format($overview['total'])) ?></strong>
                </div></div>
                <dl class="fx-service-queue__context">
                    <div><dt>نوع عملیات</dt><dd><?= $serviceEscape($svcStatusActive ? $svcTypeOptions[$svcStatus] : 'همهٔ انواع') ?></dd></div>
                    <div><dt>بازهٔ زمانی</dt><dd>
                        <?php if (isset($queue['date']['dfrom'])): ?>
                            <bdi><?= $serviceEscape($queue['date']['dfrom']) ?></bdi> تا <bdi><?= $serviceEscape($queue['date']['dto']) ?></bdi>
                        <?php else: ?>
                            <?= $serviceEscape($df['active'] ? $df['label'] : 'تمام تاریخ‌ها') ?>
                        <?php endif; ?>
                    </dd></div>
                    <?php if ($svcQ !== ''): ?>
                        <div><dt>عبارت جستجو</dt><dd>
                            <?php if ($queue['search_omitted']): ?>
                                هنگام تغییر نما پاک می‌شود.
                            <?php else: ?>
                                <bdi><?= $serviceEscape($queue['search']) ?></bdi>
                            <?php endif; ?>
                        </dd></div>
                    <?php endif; ?>
                </dl>
                <?php if ($svcFilterActive): ?><a href="<?= $serviceEscape($queue['reset_href']) ?>" class="btn btn-outline btn-sm invoice-reset">پاک‌کردن فیلترها</a><?php endif; ?>
            </section>

            <section id="order-overview" class="card fx-service-queue" aria-labelledby="order-overview-title">
                <h2 id="order-overview-title">نوع و وضعیت ثبت‌شده در این صفحه</h2>
                <?php if ($overview['shown'] > 0): ?>
                    <p><?= Pagination::fx_persian_num(number_format($overview['shown'])) ?> ردیف در این صفحه. تأیید وضعیت فعلی اشتراک به بررسی جداگانه نیاز دارد.</p>
                    <div class="fx-service-queue__breakdown">
                        <h3 id="service-queue-states">وضعیت ثبت‌شده</h3>
                        <dl class="fx-service-queue__counts" aria-labelledby="service-queue-states">
                            <?php foreach ($overview['groups'] as $key => $group): ?>
                                <div data-overview-group="<?= $key ?>">
                                    <dt><span class="fx-ops-badge" data-result="<?= $group['tone'] ?>"><?= $group['label'] ?></span></dt>
                                    <dd><?= Pagination::fx_persian_num($group['count']) ?></dd>
                                </div>
                            <?php endforeach; ?>
                        </dl>
                    </div>
                    <div class="fx-service-queue__breakdown">
                        <h3 id="service-queue-types">نوع عملیات</h3>
                        <dl class="fx-service-queue__counts" aria-labelledby="service-queue-types">
                            <?php foreach ($queue['types'] as $type): ?>
                                <div>
                                    <dt><span class="badge <?= $type['marker'] ?>"><?= $serviceEscape($type['label']) ?></span></dt>
                                    <dd><?= Pagination::fx_persian_num($type['count']) ?></dd>
                                </div>
                            <?php endforeach; ?>
                        </dl>
                    </div>
                <?php else: ?>
                    <p>۰ ردیف در این صفحه. هیچ عملیاتی با این نما و فیلترها پیدا نشد.</p>
                <?php endif; ?>
                <?php if ($overview['links'] !== [] && !$queue['search_omitted']): ?>
                    <nav class="fx-ops-tabs" aria-label="فیلترهای سریع کل فهرست">
                        <a href="<?= $serviceEscape($openOnly ? $queue['all_href'] : $queue['open_href']) ?>"><?= $serviceEscape($overview['links'][0]['label']) ?></a>
                    </nav>
                <?php endif; ?>
            </section>

            <details class="wrapper fx-page-list fx-filter-drawer fx-page-services">
                <summary class="fx-filter-drawer__summary">
                    <span class="fx-filter-drawer__icon" aria-hidden="true"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('filter', 'svg-icon'); ?></span>
                    <span class="fx-filter-drawer__text"><strong>جستجو و فیلترها</strong><small>جستجو، وضعیت و بازهٔ زمانی</small></span>
                    <span class="fx-filter-drawer__action"><span class="fx-filter-drawer__show">نمایش فیلترها</span><span class="fx-filter-drawer__hide">بستن فیلترها</span></span>
                    <span class="fx-filter-drawer__chevron" aria-hidden="true"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('chevron-down', 'svg-icon'); ?></span>
                </summary>
            <?php echo \Faoxima\Admin\Web\Support\SearchFilter::fx_search_ui('service.php', $svcQ, array_merge(['status' => $svcStatus !== '' ? $svcStatus : null], $svcDateKeep, $stateFilter), 'شناسهٔ عملیات، شناسهٔ تلگرام کاربر یا نام اشتراک…'); ?>

            <?php echo \Faoxima\Admin\Web\Support\StatusFilter::fx_status_filter_ui('service.php', $svcTypeOptions, $svcStatus, array_merge(['q' => $svcQ !== '' ? $svcQ : null], $svcDateKeep, $stateFilter), 'status', 'فیلتر بر اساس نوع عملیات'); ?>

            <?php $fxFd = \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_parts('service.php', $svcFilterParams, $__hdr_can_manage_subscriptions && $svcFilterActive ? (int)$pg['total'] : 0, $svcFilterCriteria); ?>
            <?php echo \Faoxima\Admin\Web\Support\DateFilter::fx_date_filter_ui('service.php', '', ['q' => $svcQ !== '' ? $svcQ : null, 'status' => $svcStatus !== '' ? $svcStatus : null] + $stateFilter, '', $fxFd['button'], $fxFd['form'], true); ?>
            </details>

            <div class="card invoice-results">
                <div class="invoice-results__head"><div><h2>آرشیو عملیات اشتراک</h2><p>جزئیات تمدید، انتقال، تغییر موقعیت و سایر عملیات</p></div><span class="invoice-page-count"><?php echo strtr(number_format(count($listservices)), ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']); ?> خدمت در این صفحه</span></div>
                <form method="POST" action="service.php" id="bulk-form">
                <?php echo \Faoxima\Admin\Web\Support\Csrf::fx_csrf_field(); ?>
                <input type="hidden" name="action" value="bulk_delete">
                <div class="table-wrap">
                    <table id="servicesTable" class="display app-table app-table--summary" style="width:100%">
                        <thead>
                            <tr>
                                <?php if ($__hdr_can_manage_subscriptions): ?><th><input type="checkbox" id="check-all" aria-label="انتخاب همه ردیف‌های این صفحه" onclick="faoximaToggleAll(this)"></th><?php endif; ?>
                                <th>شناسه</th>
                                <th>شناسهٔ تلگرام کاربر</th>
                                <th>نام اشتراک</th>
                                <th>زمان ثبت عملیات</th>
                                <th>قیمت (تومان)</th>
                                <th>نوع عملیات</th>
                                <th>وضعیت ثبت‌شده</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($listservices as $index => $list):
                            $time = $list['time'];
                            if (is_numeric($time)) $time = jdate('Y/m/d | H:i', $time);
                            $display = $queue['displays'][$index];
                            $evidence = OrderEvidence::fromRecord('o', $list['type'], $list['status']);
                        ?>
                            <tr data-detail-row data-detail-title="عملیات #<?php echo $list['id']; ?>">
                                <?php if ($__hdr_can_manage_subscriptions): ?><td><?php if (!in_array($list['type'], ['admin_subscription_status', 'change_location', 'transfertouser'], true) && !in_array($list['status'], ['pending', 'review', 'processing'], true)): ?><label class="fx-check-row"><input type="checkbox" name="ids[]" aria-label="انتخاب عملیات <?= (int) $list['id'] ?>" value="<?php echo $list['id']; ?>"></label><?php endif; ?></td><?php endif; ?>
                                <td data-label="شناسه" data-summary="1"><bdi class="invoice-reference">#<?= $list['type'] === 'change_location' ? \Faoxima\Services\Subscriptions\SubscriptionRelocation::tracking((int) $list['id']) : ($list['type'] === 'transfertouser' ? 'FXT-' . (int) $list['id'] : (int) $list['id']) ?></bdi></td>
                                <td data-label="شناسهٔ تلگرام کاربر">
                                    <a href="user.php?id=<?= rawurlencode((string) $list['id_user']) ?>" class="text-link">
                                        <?= $serviceEscape($list['id_user']) ?>
                                    </a>
                                </td>
                                <td data-label="نام اشتراک" style="direction:ltr; text-align:right;" data-summary="1"><bdi class="invoice-config"><?php echo htmlspecialchars($list['username'], ENT_QUOTES, 'UTF-8'); ?></bdi></td>
                                <td data-label="زمان ثبت عملیات" style="direction:ltr; text-align:right;"><span class="invoice-date"><?php echo htmlspecialchars((string)$time, ENT_QUOTES, 'UTF-8'); ?></span></td>
                                <td data-label="قیمت (تومان)" data-summary="1"><span class="invoice-amount"><bdi><?= $display['amount_label'] ?></bdi><?php if ($display['show_currency']): ?> <small class="currency-unit">تومان</small><?php endif; ?></span></td>
                                <td data-label="نوع عملیات" data-summary="1"><span class="badge <?= $display['kind_marker'] ?>"><?= $serviceEscape($display['kind_label']) ?></span></td>
                                <td data-label="وضعیت ثبت‌شده">
                                    <span class="fx-ops-badge" data-result="<?= $display['state_marker'] ?>"><?= $serviceEscape($display['state_label']) ?></span><br><small class="text-muted" data-order-evidence="<?= $evidence['state'] ?>"><?= $serviceEscape($evidence['note']) ?></small>
                                    <?php if (in_array($list['type'], ['change_location', 'transfertouser'], true)):
                                        $move = json_decode((string) $list['value'], true);
                                        if (!empty($move['invoice_id'])): ?>
                                            <?php if ($__hdr_can_manage_subscriptions): ?><br><a class="text-link" href="subscriptions.php?id=<?= rawurlencode($move['invoice_id']) ?>">مشاهدهٔ اشتراک</a><?php endif; ?>
                                            <?php if (($move['old_panel'] ?? '') !== '' && ($move['new_panel'] ?? '') !== ''): ?>
                                                <br><small><?= $serviceEscape($move['old_panel']) ?> ← <?= $serviceEscape($move['new_panel']) ?></small>
                                            <?php endif; ?>
                                            <div class="fx-ops-actions">
                                            <?php if ($__hdr_can_manage_subscriptions && $list['type'] === 'change_location' && in_array($list['status'], ['pending', 'review'], true)): ?>
                                                <button type="submit" form="reconcileMove" name="reconcile_move" value="<?= (int) $list['id'] ?>" class="btn btn-outline btn-sm">بازبینی مبدأ و مقصد</button>
                                                <button type="submit" form="reconcileMove" name="resume_move" value="<?= (int) $list['id'] ?>" class="btn btn-outline btn-sm" onclick="return confirm('در صورت تأیید هویت هر دو اشتراک، حذف مبدأ و ثبت مقصد ادامه پیدا کند؟')">ادامهٔ انتقال پس از تأیید</button>
                                            <?php elseif ($__hdr_can_manage_subscriptions && $list['type'] === 'transfertouser' && in_array($list['status'], ['pending', 'review'], true)): ?>
                                                <button type="submit" form="reconcileMove" name="reconcile_transfer" value="<?= (int) $list['id'] ?>" class="btn btn-outline btn-sm">بازبینی انتقال مالکیت</button>
                                            <?php endif; ?>
                                            </div>
                                        <?php endif;
                                    endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php
                    $svcKeep = ['q' => $svcQ !== '' ? $svcQ : null] + $stateFilter;
                    foreach (['dpreset', 'ddays', 'dfrom', 'dto', 'status'] as $dk) {
                        if (isset($_GET[$dk]) && $_GET[$dk] !== '') $svcKeep[$dk] = $_GET[$dk];
                    }
                    echo \Faoxima\Admin\Web\Support\Pagination::fx_pager_html($pg['page'], $pg['pages'], $pg['total'], count($listservices), 'service.php', $svcKeep);
                    ?>
                </div>
                <div style="padding:12px 0;">
                    <button type="submit" class="btn btn-soft-danger btn-sm js-bulk-delete-btn" style="display:none;" onclick="return confirm('آیا از حذف رکوردهای انتخاب‌شده مطمئن هستید؟')">
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('trash', 'svg-icon'); ?> حذف انتخاب‌شده‌ها
                    </button>
                </div>
                </form>
            </div>

        </div>
    </section>
</section>
<script src="js/bulk-select.js?v=fx2"></script>
<script>
  function faoximaToggleAll(master, formId) {
    var scope = formId ? document.getElementById(formId) : document;
    scope.querySelectorAll('input[name="ids[]"]:not(:disabled)').forEach(function(cb) {
      if (cb.checked === master.checked) return;
      cb.checked = master.checked;
      cb.dispatchEvent(new Event('change', { bubbles: true }));
    });
  }
  FxBulkSelect.init({
    scope: 'default',
    checkboxSelector: 'input[name="ids[]"]',
    scopeRoot: document.getElementById('bulk-form'),
    formEl: document.getElementById('bulk-form'),
    deleteButtonSelector: '.js-bulk-delete-btn',
    clearOnQueryFlags: ['bulk']
  });
</script>
</body>
</html>


