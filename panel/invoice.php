<?php

require_once __DIR__ . '/../src/bootstrap.php';
$adminWebPage = 'invoice.php';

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
require_once __DIR__ . '/lib/extra_filter.php';
require_once __DIR__ . '/lib/csrf.php';

if (\Faoxima\Admin\Web\Pages\InvoiceRequest::handle(
        df: $df,
        invDateKeep: $invDateKeep,
        invDeleteBlocked: $invDeleteBlocked,
        invDeleteNote: $invDeleteNote,
        invExtraKeep: $invExtraKeep,
        invFilterActive: $invFilterActive,
        invFilterCriteria: $invFilterCriteria,
        invFilterParams: $invFilterParams,
        invQ: $invQ,
        invStatus: $invStatus,
        invStatusActive: $invStatusActive,
        invStatusOptions: $invStatusOptions,
        installationOwner: $adminnumber ?? null,
        listinvoice: $listinvoice,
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
$recordFilterLabels = array_diff_key($invFilterCriteria, ['جستجو' => true]);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>سفارش‌های خرید | ربات فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/record-list.css?v=1">
    <script src="js/theme.js?v=record-list1" defer></script>
</head>
<body>

<section id="container">
    <?php include("header.php"); ?>

    <section id="main-content">
        <div class="wrapper fx-page-list fx-page-invoices record-workspace">

            <header class="record-heading">
                <span class="record-heading__icon" aria-hidden="true"><?= \Faoxima\Admin\Web\Support\Icons::icon('cart-check-round') ?></span>
                <div class="record-heading__text">
                    <h1>سفارش‌های خرید</h1>
                    <p>سفارش را پیدا کنید و وضعیت خرید یا اشتراک را پیگیری کنید.</p>
                </div>
                <?php if ($__hdr_can_manage_subscriptions): ?>
                    <a class="record-action" href="payment.php">تراکنش‌ها <?= \Faoxima\Admin\Web\Support\Icons::icon('arrow-left') ?></a>
                <?php endif; ?>
            </header>

            <?= \Faoxima\Admin\Web\Support\BulkDelete::fx_bulk_delete_flash_html() ?>
            <?= \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_flash_html() ?>

            <div class="record-search">
                <?php echo \Faoxima\Admin\Web\Support\SearchFilter::fx_search_ui('invoice.php', $invQ, array_merge(['status' => $invStatus !== '' ? $invStatus : null], $invDateKeep, $invExtraKeep), $__hdr_can_manage_subscriptions ? 'شماره سفارش، نام یا لینک اشتراک' : 'شماره سفارش، شناسهٔ تلگرام یا نام اشتراک', 'q', $__hdr_can_manage_subscriptions); ?>
                <?php if ($recordFilterLabels !== []): ?>
                    <div class="record-filters">
                        <?php foreach ($recordFilterLabels as $label): ?>
                            <span><?= htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                        <?php endforeach; ?>
                        <a class="record-action" href="invoice.php">پاک‌کردن فیلترها</a>
                    </div>
                <?php endif; ?>
            </div>

            <details class="wrapper fx-page-list fx-filter-drawer fx-page-invoices record-filter-drawer">
                <summary class="fx-filter-drawer__summary">
                    <span class="fx-filter-drawer__icon" aria-hidden="true"><?= \Faoxima\Admin\Web\Support\Icons::icon('filter') ?></span>
                    <span class="fx-filter-drawer__text"><strong>فیلترهای بیشتر</strong><small>وضعیت و بازهٔ زمانی</small></span>
                    <span class="fx-filter-drawer__chevron" aria-hidden="true"><?= \Faoxima\Admin\Web\Support\Icons::icon('chevron-down') ?></span>
                </summary>

            <?php echo \Faoxima\Admin\Web\Support\StatusFilter::fx_status_filter_ui('invoice.php', $invStatusOptions, $invStatus, array_merge(['q' => $invQ !== '' ? $invQ : null], $invDateKeep, $invExtraKeep)); ?>

            <?php if ($__hdr_can_manage_subscriptions && $invDeleteBlocked): ?>
                <div class="alert" style="background:var(--color-warning-soft); border:1px solid var(--color-warning); color:var(--color-warning); padding:12px 16px; border-radius:var(--radius-md); margin-bottom:18px;">حذف همهٔ نتایج برای این جست‌وجو یا ترکیب فیلترها در دسترس نیست.</div>
            <?php endif; ?>

            <?php $fxFd = \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_parts('invoice.php', $invFilterParams, ($__hdr_can_manage_subscriptions && $invFilterActive && !$invDeleteBlocked) ? (int)$pg['total'] : 0, $invFilterCriteria, '', $invDeleteNote); ?>
            <?php $fxFdExtra = $fxFd['button'] !== '' ? '<div class="fx-date-filter__active">' . htmlspecialchars($invDeleteNote, ENT_QUOTES, 'UTF-8') . '</div>' : ''; ?>
            <?php echo \Faoxima\Admin\Web\Support\DateFilter::fx_date_filter_ui('invoice.php', '', array_merge(['q' => $invQ !== '' ? $invQ : null, 'status' => $invStatus !== '' ? $invStatus : null], $invExtraKeep), '', $fxFd['button'], $fxFd['form'] . $fxFdExtra, true); ?>
            </details>

            <div class="card invoice-results">
                <div class="invoice-results__head">
                    <h2>سفارش‌ها</h2>
                    <span class="record-count"><bdi><?= number_format((int) $pg['total']) ?></bdi> سفارش</span>
                </div>
                <?php if ($listinvoice === []): ?>
                    <p class="record-empty"><?= ($invFilterActive || $invDeleteBlocked) ? 'موردی برای این انتخاب پیدا نشد.' : 'هنوز سفارشی ثبت نشده است.' ?></p>
                <?php endif; ?>
<?php $invBulkAction = \Faoxima\Admin\Web\Support\Pagination::fx_qs(array_merge($invFilterParams, ['p' => (isset($_GET['p']) && is_string($_GET['p']) && ctype_digit($_GET['p'])) ? $_GET['p'] : null])); ?>
                <form method="POST" action="<?php echo htmlspecialchars('invoice.php' . ($invBulkAction !== '' ? '?' . $invBulkAction : ''), ENT_QUOTES, 'UTF-8'); ?>" id="bulk-form">
                <?php echo \Faoxima\Admin\Web\Support\Csrf::fx_csrf_field(); ?>
                <input type="hidden" name="action" value="bulk_delete">
                <?php if ($listinvoice !== []): ?>
                <div class="table-wrap">
                    <table id="invoiceTable" class="display app-table app-table--summary" style="width:100%">
                        <thead>
                            <tr>
                                <?php if ($__hdr_can_manage_subscriptions): ?><th><input type="checkbox" id="check-all" aria-label="انتخاب همه ردیف‌های این صفحه" onclick="faoximaToggleAll(this)"></th><?php endif; ?>
                                <th>شماره سفارش</th>
                                <th class="record-compact-hidden">شناسهٔ تلگرام کاربر</th>
                                <th>نام اشتراک</th>
                                <th class="record-secondary">شناسهٔ اشتراک</th>
                                <th class="record-secondary">موقعیت اشتراک</th>
                                <th>نام پلن</th>
                                <th class="record-compact-hidden">تاریخ سفارش</th>
                                <th>مبلغ (تومان)</th>
                                <th>وضعیت</th>
                                <th>پیگیری</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($listinvoice as $list):
                            $time_sell = $list['time_sell'];
                            if (is_numeric($time_sell)) $time_sell = jdate('Y/m/d | H:i', $time_sell);
                            $statusText = htmlspecialchars($invStatusOptions[$list['Status']] ?? 'وضعیت نامشخص', ENT_QUOTES, 'UTF-8');
                            $statusClass = 'badge-gray';
                            switch ($list['Status']) {
                                case 'unpaid':         $statusText = 'در انتظار پرداخت'; $statusClass = 'badge-unpaid'; break;
                                case 'active':         $statusText = 'فعال';            $statusClass = 'badge-active'; break;
                                case 'disabledn':      $statusText = 'ناموجود در پنل';   $statusClass = 'badge-gray';   break;
                                case 'disabled':       $statusText = 'غیرفعال شده';     $statusClass = 'badge-gray';   break;
                                case 'end_of_time':    $statusText = 'اتمام زمان';      $statusClass = 'badge-danger'; break;
                                case 'end_of_volume':  $statusText = 'اتمام حجم';       $statusClass = 'badge-danger'; break;
                                case 'sendedwarn':     $statusText = 'هشدار پایانی';    $statusClass = 'badge-warning';break;
                                case 'send_on_hold':   $statusText = 'در انتظار اولین اتصال'; $statusClass = 'badge-info'; break;
                                case 'removebyuser':   $statusText = 'حذف توسط کاربر';   $statusClass = 'badge-gray';   break;
                                case 'removebyadmin':  $statusText = 'حذف توسط ادمین';   $statusClass = 'badge-danger'; break;
                                case 'nm_refund_pending':
                                case 'pending':       $statusClass = 'badge-warning'; break;
                            }
                            $price = ($list['price_product'] == 0) ? 'رایگان' : number_format($list['price_product']);
                        ?>
                            <tr data-detail-row data-detail-title="سفارش <?php echo htmlspecialchars((string)$list['id_invoice'], ENT_QUOTES, 'UTF-8'); ?>">
                                <?php if ($__hdr_can_manage_subscriptions): ?><td class="record-select"><label class="fx-check-row"><input type="checkbox" name="ids[]" aria-label="انتخاب سفارش <?= htmlspecialchars((string) $list['id_invoice'], ENT_QUOTES, 'UTF-8') ?>" value="<?php echo htmlspecialchars($list['id_invoice'], ENT_QUOTES, 'UTF-8'); ?>"></label></td><?php endif; ?>
                                <td class="record-reference" data-label="شماره سفارش" data-summary="1"><bdi class="invoice-reference">#<?php echo htmlspecialchars((string)$list['id_invoice'], ENT_QUOTES, 'UTF-8'); ?></bdi></td>
                                <td class="record-compact-hidden" data-label="شناسهٔ تلگرام کاربر">
                                    <a href="user.php?id=<?= rawurlencode((string) $list['id_user']) ?>" class="record-link">
                                        <?= htmlspecialchars((string) $list['id_user'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                                    </a>
                                </td>
                                <td class="record-name" data-label="نام اشتراک" data-summary="1">
                                    <?php if ($__hdr_can_manage_subscriptions && isset(\Faoxima\Admin\Web\Pages\SubscriptionsPage::statuses()[$list['Status']])): ?>
                                        <a class="record-link" href="subscriptions.php?id=<?= rawurlencode($list['id_invoice']) ?>"><bdi><?= htmlspecialchars($list['username'], ENT_QUOTES, 'UTF-8') ?></bdi></a>
                                    <?php else: ?>
                                        <bdi class="invoice-config"><?php echo htmlspecialchars($list['username'], ENT_QUOTES, 'UTF-8'); ?></bdi>
                                    <?php endif; ?>
                                </td>
                                <td class="record-secondary" data-label="شناسهٔ اشتراک"><bdi><?= htmlspecialchars(\Faoxima\Services\Subscriptions\ServiceSearch::cachedPanelUserId($list) ?? '—', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></bdi></td>
                                <td class="record-secondary" data-label="موقعیت اشتراک"><span class="invoice-location"><?php echo htmlspecialchars($list['Service_location'], ENT_QUOTES, 'UTF-8'); ?></span></td>
                                <td data-label="نام پلن"><span class="invoice-product"><?= \Faoxima\Services\Subscriptions\PlanLabel::escapedDisplay($list) ?></span></td>
                                <td class="record-compact-hidden" data-label="تاریخ سفارش" style="direction:ltr; text-align:right;"><span class="invoice-date"><?php echo htmlspecialchars((string)$time_sell, ENT_QUOTES, 'UTF-8'); ?></span></td>
                                <td class="record-money" data-label="مبلغ (تومان)" data-summary="1"><span class="invoice-amount"><bdi><?php echo $price; ?></bdi><?php if ((float)$list['price_product'] !== 0.0): ?> <small class="currency-unit">تومان</small><?php endif; ?></span></td>
                                <td class="record-status" data-label="وضعیت" data-summary="1"><span class="badge <?php echo $statusClass; ?>"><?php echo $statusText; ?></span></td>
                                <td class="record-row-actions" data-label="پیگیری" data-summary="1">
                                    <button class="record-action record-details" type="button" data-record-details aria-haspopup="dialog">جزئیات <?= \Faoxima\Admin\Web\Support\Icons::icon('chevron-left') ?></button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php
                    $invKeep = array_merge(['q' => $invQ !== '' ? $invQ : null], $invExtraKeep);
                    foreach (['dpreset', 'ddays', 'dfrom', 'dto', 'status'] as $dk) {
                        if (isset($_GET[$dk]) && $_GET[$dk] !== '') $invKeep[$dk] = $_GET[$dk];
                    }
                    echo \Faoxima\Admin\Web\Support\Pagination::fx_pager_html($pg['page'], $pg['pages'], $pg['total'], count($listinvoice), 'invoice.php', $invKeep);
                    ?>
                </div>
                <?php endif; ?>
                <div class="record-bulk">
                    <button type="submit" class="btn btn-soft-danger btn-sm js-bulk-delete-btn" style="display:none;" onclick="return confirm('آیا از حذف سفارش‌های انتخاب‌شده مطمئن هستید؟')">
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


