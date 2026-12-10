<?php

use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Orders\Presentation\OrderDisplay;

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
<script src="js/theme.js?v=contrast1" defer>

</script>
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
                <a href="service.php" <?= !$openOnly ? 'aria-current="page"' : '' ?>>همهٔ عملیات</a>
                <a href="service.php?state=open" <?= $openOnly ? 'aria-current="page"' : '' ?>>عملیات معلق</a>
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
            <div class="invoice-overview">
                <div class="invoice-overview__main"><span class="invoice-overview__icon" aria-hidden="true"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('arrow-right-arrow-left', 'svg-icon'); ?></span><div><span>کل نتایج این فهرست</span><strong><?php echo Pagination::fx_persian_num(number_format($overview['total'])); ?><small>خدمت</small></strong></div></div>
                <div class="invoice-overview__detail"><span>نوع عملیات انتخاب‌شده</span><b><?php echo htmlspecialchars($svcStatusActive ? $svcTypeOptions[$svcStatus] : 'همهٔ عملیات', ENT_QUOTES, 'UTF-8'); ?></b></div>
                <div class="invoice-overview__detail"><span>بازهٔ نمایش</span><b><?php echo htmlspecialchars($df['active'] ? $df['label'] : 'تمام تاریخ‌ها', ENT_QUOTES, 'UTF-8'); ?></b></div>
                <?php if ($svcFilterActive): ?><a href="service.php" class="btn btn-outline btn-sm invoice-reset">پاک‌کردن فیلترها</a><?php endif; ?>
            </div>

            <section id="order-overview" class="card" aria-labelledby="order-overview-title" style="padding:16px; margin-block-end:16px">
                <h2 id="order-overview-title" style="font-size:1rem; margin:0">وضعیت‌های این صفحه</h2>
                <p style="color:var(--text-muted); margin:4px 0 12px">
                    <?= Pagination::fx_persian_num(number_format($overview['shown'])) ?> ردیف در این صفحه · شمارش وضعیت‌ها فقط برای همین صفحه است.
                </p>
                <?php if ($overview['shown'] > 0): ?>
                    <dl style="display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,8rem),1fr)); gap:8px; margin:0">
                        <?php foreach ($overview['groups'] as $key => $group): ?>
                            <div data-overview-group="<?= $key ?>" style="background:var(--surface-1); border:1px solid var(--border-mid); border-radius:var(--radius-md); padding:8px">
                                <dt><span class="fx-ops-badge" data-result="<?= $group['tone'] ?>"><?= $group['label'] ?></span></dt>
                                <dd style="font-size:1.2rem; font-weight:700; margin:4px 0 0"><?= Pagination::fx_persian_num($group['count']) ?></dd>
                            </div>
                        <?php endforeach; ?>
                    </dl>
                <?php endif; ?>
                <?php if ($overview['links'] !== []): ?>
                    <nav class="fx-ops-tabs" aria-label="فیلترهای سریع کل فهرست" style="margin-block-end:0; align-items:center">
                        <span style="color:var(--text-muted); font-size:.8rem">فیلتر کل فهرست</span>
                        <?php foreach ($overview['links'] as $link): ?>
                            <a href="<?= htmlspecialchars($link['href'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"><?= htmlspecialchars($link['label'], ENT_QUOTES, 'UTF-8') ?></a>
                        <?php endforeach; ?>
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
                                <th>وضعیت</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($listservices as $list):
                            $time = $list['time'];
                            if (is_numeric($time)) $time = jdate('Y/m/d | H:i', $time);
                            $display = OrderDisplay::webOperation($list['type'], $list['status'], $list['price']);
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
                                <td data-label="وضعیت">
                                    <span class="fx-ops-badge" data-result="<?= $display['state_marker'] ?>"><?= $serviceEscape($display['state_label']) ?></span>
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


