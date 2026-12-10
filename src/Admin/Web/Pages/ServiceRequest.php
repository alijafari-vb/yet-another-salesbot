<?php

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Orders\Presentation\OrderOverview;
use Faoxima\Services\Subscriptions\ServiceSearch;

/**
 * Handler stage. Inherited by value: $pdo.
 * Inherited or exported by reference: $df, $listservices, $pg, $svcDateKeep, $svcFilterActive, $svcFilterCriteria, $svcFilterParams, $svcQ, $svcStatus, $svcStatusActive, $svcTypeOptions, $overview.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class ServiceRequest
{
    public static function handle(
        &$df,
        &$listservices,
        $pdo,
        &$pg,
        &$svcDateKeep,
        &$svcFilterActive,
        &$svcFilterCriteria,
        &$svcFilterParams,
        &$svcQ,
        &$svcStatus,
        &$svcStatusActive,
        &$svcTypeOptions,
        &$overview = null
    ) {
        \Faoxima\Admin\Web\Support\Csrf::fx_admin_require_access($pdo);
        $openOnly = ($_GET['state'] ?? '') === 'open';
        if (isset($_POST['reconcile_move']) || isset($_POST['resume_move']) || isset($_POST['reconcile_transfer'])) {
            \Faoxima\Admin\Web\Support\Csrf::fx_admin_require_access($pdo, ['administrator'], $GLOBALS['adminnumber'] ?? null);
            \Faoxima\Admin\Web\Support\Csrf::fx_csrf_guard();
            $reference = $_POST['resume_move'] ?? $_POST['reconcile_move'] ?? $_POST['reconcile_transfer'];
            if (!is_string($reference) || !preg_match('/^[1-9][0-9]{0,9}$/D', $reference)) {
                http_response_code(400);
                exit('شمارهٔ پیگیری عملیات معتبر نیست.');
            }
            require_once dirname(__DIR__, 4) . '/panels.php';
            $provider = new \ManagePanel();
            $_SESSION['service_reconciliation'] = isset($_POST['reconcile_move']) || isset($_POST['resume_move'])
                ? \Faoxima\Services\Subscriptions\SubscriptionRelocation::reconcile($pdo, $provider, (int) $reference, isset($_POST['resume_move']))
                : \Faoxima\Services\Subscriptions\SubscriptionTransfer::reconcile($pdo, $provider, (int) $reference);
            header('Location: service.php?state=open', true, 303);
            exit;
        }
        $deletable = "(type IS NULL OR type NOT IN ('admin_subscription_status', 'change_location', 'transfertouser')) AND COALESCE(status, '') NOT IN ('pending', 'review', 'processing')";

        if (!empty($_POST['action']) && $_POST['action'] === 'bulk_delete') {
            \Faoxima\Admin\Web\Support\Csrf::fx_csrf_guard();
            $requestedIds = $_POST['ids'] ?? [];
            $requestedIds = is_array($requestedIds) ? $requestedIds : [];
            $deletedCount = \Faoxima\Admin\Web\Support\BulkDelete::fx_bulk_delete_ids($pdo, 'service_other', 'id', $requestedIds, scope: $deletable);
            \Faoxima\Admin\Web\Support\BulkDelete::fx_bulk_delete_redirect('service.php', count($requestedIds), $deletedCount);
        }





        $svcQ = trim((string)($_GET['q'] ?? ''));
        $df = \Faoxima\Admin\Web\Support\DateFilter::fx_date_filter_resolve();
        $svcTypeOptions = [
            'extend_user'          => 'تمدید اشتراک',
            'extend_user_by_admin' => 'تمدید توسط ادمین',
            'extra_user'           => 'حجم اضافه',
            'extra_time_user'      => 'زمان اضافه',
            'transfertouser'       => 'انتقال اشتراک',
            'extends_not_user'     => 'تمدید (خارج از لیست)',
            'change_location'      => 'تغییر موقعیت',
            'admin_subscription_status' => 'تغییر وضعیت توسط مدیر',
        ];
        $svcStatus = \Faoxima\Admin\Web\Support\StatusFilter::fx_status_filter_current();

        [$whereSql, $whereParams] = \Faoxima\Admin\Web\Pages\ServiceRequestHelpers::fx_service_history_filters($svcQ, $df, $svcStatus, $svcTypeOptions);

        $svcStatusActive = $svcStatus !== '' && isset($svcTypeOptions[$svcStatus]);
        if ($openOnly) {
            $whereSql .= " AND status IN ('pending', 'review', 'processing')";
        }
        $svcFilterActive = $svcQ !== '' || $df['active'] || $svcStatusActive;
        $svcDateKeep = \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_date_params('', $df['active']);
        $svcFilterParams = array_merge(['q' => $svcQ !== '' ? $svcQ : null, 'status' => $svcStatusActive ? $svcStatus : null], $svcDateKeep, $openOnly ? ['state' => 'open'] : []);
        $svcFilterCriteria = \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_criteria($svcStatusActive ? $svcTypeOptions[$svcStatus] : '', $df, $svcQ, 'نوع خدمت');
        if (\Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_requested()) {
            [$fdMatched, $fdDeleted, $fdFailed] = $svcFilterActive
                ? array_pad(\Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_where($pdo, 'service_other', "($whereSql) AND $deletable", $whereParams), 3, false)
                : [0, 0, false];
            \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_redirect('service.php', $svcFilterParams, $fdMatched, $fdDeleted, '', $fdFailed);
        }

        [$pg, $listservices] = \Faoxima\Admin\Web\Pages\ServiceRequestHelpers::fx_service_history_page($pdo, $whereSql, $whereParams);
        $overview = OrderOverview::operations($listservices, $pg['total']);
        $overview['links'] = [];
        if (!ServiceSearch::isPrivate($svcQ)) {
            $query = Pagination::fx_qs($svcFilterParams, ['state' => $openOnly ? null : 'open']);
            $overview['links'][] = [
                'label' => $openOnly ? 'همهٔ وضعیت‌های عملیات' : 'عملیات معلق',
                'href' => 'service.php' . ($query === '' ? '' : '?' . $query),
            ];
        }

        return true;
    }
}
