<?php

require_once __DIR__ . '/../src/bootstrap.php';
$adminWebPage = 'payment.php';

// legacy runtime bootstrap (global scope): session settings, config.php, ad_boot.php and library loads
\Faoxima\Admin\Web\Support\Csrf::fx_session_start();
require_once __DIR__ . '/../config.php';
if (!@include_once __DIR__ . '/lib/ad_boot.php') { http_response_code(503); header('Retry-After: 3600'); exit; }
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/lib/bulk_delete.php';
require_once __DIR__ . '/lib/date_filter.php';
require_once __DIR__ . '/lib/status_filter.php';
require_once __DIR__ . '/lib/search_filter.php';
require_once __DIR__ . '/lib/extra_filter.php';
require_once __DIR__ . '/lib/csrf.php';

if (\Faoxima\Admin\Web\Pages\PaymentRequest::handle(
        df: $df,
        listpayment: $listpayment,
        payDateKeep: $payDateKeep,
        payExtraKeep: $payExtraKeep,
        payFilterActive: $payFilterActive,
        payFilterCriteria: $payFilterCriteria,
        payFilterParams: $payFilterParams,
        payMethodLabels: $payMethodLabels,
        payQ: $payQ,
        payStatus: $payStatus,
        payStatusActive: $payStatusActive,
        payStatusOptions: $payStatusOptions,
        pdo: $pdo ?? null,
        pg: $pg,
        query: $query,
        result: $result,
        v: $v
    ) !== true) {
    unset($adminWebPage);
    return;
}

unset($adminWebPage);
$recordFilterLabels = array_diff_key($payFilterCriteria, ['جستجو' => true]);

$payDeliveryQueue = ($payExtraKeep['delivery'] ?? '') === 'open';
$payPurchaseLinks = \Faoxima\Admin\Web\Pages\PaymentRequest::purchaseLinks($pdo, $listpayment);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>تراکنش‌ها | ربات فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/record-list.css?v=1">
    <script src="js/theme.js?v=record-list1" defer></script>
    <script src="js/payment-reference.js?v=1" defer></script>
</head>
<body>

<section id="container">
    <?php include("header.php"); ?>

    <section id="main-content">
        <div class="wrapper fx-page-list fx-page-payments record-workspace">

            <header class="record-heading">
                <span class="record-heading__icon" aria-hidden="true"><?= \Faoxima\Admin\Web\Support\Icons::icon('coins') ?></span>
                <div class="record-heading__text">
                    <h1>تراکنش‌ها</h1>
                    <p>پرداخت‌ها را پیدا کنید و وضعیت تحویل خرید را پیگیری کنید.</p>
                </div>
                <a class="record-action" href="<?= $payDeliveryQueue ? 'payment.php' : 'payment.php?delivery=open' ?>">
                    <?= $payDeliveryQueue ? 'همهٔ تراکنش‌ها' : 'صف پیگیری تحویل' ?> <?= \Faoxima\Admin\Web\Support\Icons::icon('arrow-left') ?>
                </a>
            </header>

            <?= \Faoxima\Admin\Web\Support\BulkDelete::fx_bulk_delete_flash_html() ?>
            <?= \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_flash_html() ?>

            <div class="record-search">
                <?php echo \Faoxima\Admin\Web\Support\SearchFilter::fx_search_ui('payment.php', $payQ, array_merge(['status' => $payStatus !== '' ? $payStatus : null], $payDateKeep, $payExtraKeep), 'کد پیگیری یا شناسهٔ تلگرام'); ?>
                <?php if ($recordFilterLabels !== []): ?>
                    <div class="record-filters">
                        <?php foreach ($recordFilterLabels as $label): ?>
                            <span><?= htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                        <?php endforeach; ?>
                        <a class="record-action" href="<?= $payDeliveryQueue ? 'payment.php?delivery=open' : 'payment.php' ?>">پاک‌کردن فیلترها</a>
                    </div>
                <?php endif; ?>
            </div>

            <details class="wrapper fx-page-list fx-filter-drawer fx-page-payments record-filter-drawer">
                <summary class="fx-filter-drawer__summary">
                    <span class="fx-filter-drawer__icon" aria-hidden="true"><?= \Faoxima\Admin\Web\Support\Icons::icon('filter') ?></span>
                    <span class="fx-filter-drawer__text"><strong>فیلترهای بیشتر</strong><small>وضعیت و بازهٔ زمانی</small></span>
                    <span class="fx-filter-drawer__chevron" aria-hidden="true"><?= \Faoxima\Admin\Web\Support\Icons::icon('chevron-down') ?></span>
                </summary>

            <?php echo \Faoxima\Admin\Web\Support\StatusFilter::fx_status_filter_ui('payment.php', $payStatusOptions, $payStatus, array_merge(['q' => $payQ !== '' ? $payQ : null], $payDateKeep, $payExtraKeep)); ?>

            <?php $fxFd = \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_parts('payment.php', $payFilterParams, $payFilterActive && ($_GET['delivery'] ?? '') !== 'open' ? (int)$pg['total'] : 0, $payFilterCriteria); ?>
            <?php echo \Faoxima\Admin\Web\Support\DateFilter::fx_date_filter_ui('payment.php', '', array_merge(['q' => $payQ !== '' ? $payQ : null, 'status' => $payStatus !== '' ? $payStatus : null], $payExtraKeep), '', $fxFd['button'], $fxFd['form'], true); ?>
            </details>

            <div class="card invoice-results">
                <div class="invoice-results__head">
                    <h2><?= $payDeliveryQueue ? 'پرداخت‌های در صف تحویل' : 'همهٔ تراکنش‌ها' ?></h2>
                    <span class="record-count"><bdi><?= number_format((int) $pg['total']) ?></bdi> تراکنش</span>
                </div>
                <?php if ($listpayment === []): ?>
                    <p class="record-empty"><?= $payFilterActive ? 'موردی برای این انتخاب پیدا نشد.' : 'هنوز تراکنشی ثبت نشده است.' ?></p>
                <?php endif; ?>
                <form method="POST" action="payment.php" id="bulk-form">
                <?php echo \Faoxima\Admin\Web\Support\Csrf::fx_csrf_field(); ?>
                <input type="hidden" name="action" value="bulk_delete">
                <?php if ($listpayment !== []): ?>
                <div class="table-wrap">
                    <table id="paymentTable" class="display app-table app-table--summary" style="width:100%">
                        <thead>
                            <tr>
                                <th><input type="checkbox" id="check-all" aria-label="انتخاب همه ردیف‌های این صفحه" onclick="faoximaToggleAll(this)"></th>
                                <th class="record-compact-hidden">شناسهٔ تلگرام کاربر</th>
                                <th>کد پیگیری پرداخت</th>
                                <th>مبلغ (تومان)</th>
                                <th class="record-compact-hidden">زمان</th>
                                <th>روش پرداخت</th>
                                <th>وضعیت</th>
                                <th>پیگیری</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($listpayment as $list):
                            $method = $list['Payment_Method'];
                            if (is_string($method) && isset($payMethodLabels[$method])) $method = $payMethodLabels[$method];
                            $statusText = $list['payment_Status'] ?: 'وضعیت نامشخص'; $badgeClass = 'badge-gray';
                            switch ($list['payment_Status']) {
                                case 'paid':    $statusText='پرداخت موفق';    $badgeClass='badge-success'; break;
                                case 'Unpaid':  $statusText='ناموفق';        $badgeClass='badge-danger';  break;
                                case 'expire':  $statusText='منقضی شده';     $badgeClass='badge-gray';    break;
                                case 'reject':  $statusText='رد شده';        $badgeClass='badge-danger';  break;
                                case 'cancelled': $statusText='لغو شده';     $badgeClass='badge-gray';    break;
                                case 'manual_review': $statusText='نیازمند بررسی'; $badgeClass='badge-warning'; break;
                                case 'processing': $statusText='در حال پردازش'; $badgeClass='badge-info'; break;
                                case 'reconciling': $statusText='در حال تطبیق'; $badgeClass='badge-info'; break;
                                case 'waiting': $statusText='در انتظار تایید'; $badgeClass='badge-warning'; break;
                            }
                        ?>
                            <tr data-detail-row data-detail-title="پرداخت <?php echo htmlspecialchars($list['id_order'], ENT_QUOTES, 'UTF-8'); ?>">
                                <td class="record-select"><label class="fx-check-row"><input type="checkbox" name="ids[]" aria-label="انتخاب تراکنش <?= htmlspecialchars((string) $list['id_order'], ENT_QUOTES, 'UTF-8') ?>" value="<?php echo (int)$list['id']; ?>"></label></td>
                                <td class="record-compact-hidden" data-label="شناسهٔ تلگرام کاربر">
                                    <a href="user.php?id=<?= rawurlencode((string) $list['id_user']) ?>" class="record-link">
                                        <?= htmlspecialchars((string) $list['id_user'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                                    </a>
                                </td>
                                <td class="record-reference" data-label="کد پیگیری پرداخت" data-summary="1">
                                    <span class="record-copy">
                                        <bdi class="invoice-reference" data-reference-text><?= htmlspecialchars((string) $list['id_order'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></bdi>
                                        <button class="record-copy__button" type="button" data-copy-reference aria-label="کپی کد پیگیری" title="کپی کد پیگیری"><?= \Faoxima\Admin\Web\Support\Icons::icon('copy') ?></button>
                                        <span class="record-copy__status" role="status"></span>
                                    </span>
                                </td>
                                <td class="record-money" data-label="مبلغ (تومان)" data-summary="1"><span class="invoice-amount"><bdi><?php echo number_format($list['price']); ?></bdi><small class="currency-unit">تومان</small></span></td>
                                <td class="record-compact-hidden" data-label="زمان"><bdi class="invoice-date"><?= htmlspecialchars(ctype_digit((string) $list['time']) ? jdate('Y/m/d | H:i', (int) $list['time']) : (string) $list['time'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></bdi></td>
                                <td class="record-name" data-label="روش پرداخت" data-summary="1"><span class="payment-method"><?php echo htmlspecialchars((string) $method, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span></td>
                                <td class="record-status" data-label="وضعیت" data-summary="1"><span class="badge <?= $badgeClass ?>"><?= htmlspecialchars($statusText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span></td>
                                <td class="record-row-actions" data-label="پیگیری" data-summary="1">
                                    <?php if (isset($payPurchaseLinks[$list['id']])): ?>
                                        <a class="record-link" href="invoice.php?q=<?= rawurlencode('order:' . $payPurchaseLinks[$list['id']]) ?>">مشاهدهٔ سفارش <?= \Faoxima\Admin\Web\Support\Icons::icon('arrow-left') ?></a>
                                    <?php endif; ?>
                                    <button class="record-action record-details" type="button" data-record-details aria-haspopup="dialog">جزئیات <?= \Faoxima\Admin\Web\Support\Icons::icon('chevron-left') ?></button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php
                    $payKeep = array_merge(['q' => $payQ !== '' ? $payQ : null], $payExtraKeep);
                    foreach (['dpreset', 'ddays', 'dfrom', 'dto', 'status'] as $dk) {
                        if (isset($_GET[$dk]) && $_GET[$dk] !== '') $payKeep[$dk] = $_GET[$dk];
                    }
                    echo \Faoxima\Admin\Web\Support\Pagination::fx_pager_html($pg['page'], $pg['pages'], $pg['total'], count($listpayment), 'payment.php', $payKeep);
                    ?>
                </div>
                <?php endif; ?>
                <div class="record-bulk">
                    <button type="submit" class="btn btn-soft-danger btn-sm js-bulk-delete-btn" style="display:none;" onclick="return confirm('آیا از حذف تراکنش‌های انتخاب‌شده مطمئن هستید؟')">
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


