<?php

namespace Faoxima\Services\Fulfillment;

use PDO;
use Throwable;
use RuntimeException;
use Faoxima\Orders\Checkout\Checkout;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;

use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Payments\Fulfillment\Settlement;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Payments\Settlement\Refunds;
use Faoxima\Services\Renewal\ProviderRenewal;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;

final class Renewal
{
    public static function renew(array $context)
    {
        $order_id = $context['payment']['order_id'];
        $Payment_report = $context['payment']['report'];
        $steppay = $context['payment']['invoice_tag'];
        $Balance_id = $context['payment']['customer'];
        $rxCk = $context['payment']['checkout'];
        $rxToken = $context['fulfillment']['token'];
        $rxPhase = $context['fulfillment']['phase'];
        $rxBeforeState = $context['fulfillment']['before'];
        $rxTargetState = $context['fulfillment']['target'];
        $pdo =& $context['provider']['database'];
        $ManagePanel =& $context['provider']['panel'];
        $setting = $context['presentation']['settings'];
        $textbotlang =& $context['presentation']['language'];
        $keyboard =& $context['presentation']['keyboard'];
        $keyboardextendfnished =& $context['presentation']['renewal_keyboard'];
        $format_price_cart = $context['presentation']['price_display'];
        $paymentNote = $context['presentation']['payment_note'];
        $receipt = $context['presentation']['receipt'];
        $admin_ids = $context['reporting']['administrators'];
        $otherservice = $context['reporting']['extension'];
        $otherreport = $context['reporting']['general'];
        $errorreport = $context['reporting']['error'];

        $balanceformatsell = number_format(\Faoxima\Core\Database\Db::select("user", "Balance", "id", $Balance_id['id'], "select")['Balance'], 0);
        $partsdic = explode("%", $steppay[1]);
        $usernamepanel = $partsdic[0];
        $stmt = $pdo->prepare("SELECT * FROM service_other WHERE BINARY username = ? AND id_user = ? AND type = 'extend_user'
            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(value), value, NULL), '$.id_order')) = ? LIMIT 2");
        $stmt->execute([$usernamepanel, $Payment_report['id_user'], $partsdic[1] ?? '']);
        $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($orders) !== 1) {
            return \Faoxima\Payments\Fulfillment\Settlement::manualReview($pdo, $order_id, $rxToken, 'renewal_order_unresolved');
        }
        $data_order = $orders[0];
        $service_other = json_decode($data_order['value'], true);
        if ($data_order['status'] === 'paid') {
            return \Faoxima\Payments\Fulfillment\Settlement::manualReview($pdo, $order_id, $rxToken, 'renewal_order_already_paid');
        }
        $reference = Checkout::meta($rxCk);
        if (isset($reference['invoice_id'], $service_other['invoice_id'])
            && (string) $reference['invoice_id'] !== (string) $service_other['invoice_id']) {
            return \Faoxima\Payments\Fulfillment\Settlement::manualReview($pdo, $order_id, $rxToken, 'renewal_reference_mismatch');
        }
        $nameloc = SubscriptionInvoice::forPayment(
            $pdo, (string) $Payment_report['id_user'], $usernamepanel, $reference + $service_other,
            SubscriptionInvoice::paymentTime((string) ($Payment_report['time'] ?? ''))
        );
        if ($nameloc === null) {
            return \Faoxima\Payments\Fulfillment\Settlement::manualReview($pdo, $order_id, $rxToken, 'renewal_subscription_unresolved');
        }
        $lockedInvoice = (string) $nameloc['id_invoice'];
        if (!SubscriptionInvoice::holdChange($pdo, $lockedInvoice)) {
            return \Faoxima\Payments\Fulfillment\Settlement::abort($pdo, $order_id, $rxToken, 'subscription_change_in_progress', true);
        }
        try {
        if (SubscriptionInvoice::hasOpenTransfer($pdo, $lockedInvoice)) {
            return Settlement::abort($pdo, $order_id, $rxToken, 'subscription_change_in_progress', true);
        }
        $latest = SubscriptionInvoice::forPayment($pdo, (string) $Payment_report['id_user'], $usernamepanel, SubscriptionInvoice::paymentReference($nameloc));
        if ($latest === null) {
            return \Faoxima\Payments\Fulfillment\Settlement::manualReview($pdo, $order_id, $rxToken, 'renewal_subscription_changed');
        }
        $nameloc = $latest;
        $codeproduct = \Faoxima\Services\Renewal\Plans::renewalNormalizeProductCode($service_other['code_product'] ?? '');
        $rxReservationSel = is_array($service_other['reservation'] ?? null) ? $service_other['reservation'] : [];
        $marzban_list_get = \Faoxima\Core\Database\Db::select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
        $stageLease = null;
        $stageProof = null;
        try {
            $claim = RebeccaAccountClaims::forInvoice($pdo, $nameloc);
            if ($claim === null && (isset($rxTargetState['_rebecca']) || isset($rxTargetState['_rebecca_provider_id']))) {
                return Settlement::manualReview($pdo, $order_id, $rxToken, 'rebecca_paid_binding_unavailable');
            }
            if ($claim !== null) {
                if ((string) ($reference['invoice_id'] ?? $service_other['invoice_id'] ?? '') !== $nameloc['id_invoice']) {
                    return Settlement::manualReview($pdo, $order_id, $rxToken, 'rebecca_paid_renewal_identity_missing');
                }
                [$nameloc, $stageLease] = $claim->acquireInvoiceWriter($nameloc);
                $stageProof = $claim->invoiceEvidence($nameloc);
            }
        } catch (Throwable) {
            if ($stageLease !== null) {
                $claim->releaseInvoiceWriter($nameloc, $stageLease);
            }
            return Settlement::manualReview($pdo, $order_id, $rxToken, 'rebecca_paid_renewal_unverified');
        }
        try {
        $nationalStock = method_exists(StockPresentation::class, 'nmPanelNationalEnabled') && Inventory::nmPanelNationalEnabled($marzban_list_get);
        if ($claim !== null && ($nationalStock || !empty($nameloc['source_panel_code']))) {
            return Settlement::manualReview($pdo, $order_id, $rxToken, 'rebecca_paid_stock_renewal_unverified');
        }
        if ($codeproduct == "custom_volume") {
            $prodcut['code_product'] = "custom_volume";
            $prodcut['name_product'] = $nameloc['name_product'];
            $prodcut['price_product'] = $data_order['price'];
            $prodcut['Service_time'] = $service_other['Service_time'];
            $prodcut['Volume_constraint'] = $service_other['volumebuy'];
        } else {
            $prodcut = \Faoxima\Orders\Catalog\Products::nmProductByCodeForPanel(
                $pdo, $codeproduct, $nameloc['Service_location'], $Balance_id['agent']
            );
        }
        if (!is_array($prodcut)) {
            $reason = 'بازگشت وجه - محصول تمدید در دسترس نیست';
            $refund = $claim === null
                ? Refunds::paymentOnce($pdo, $Payment_report['id_order'], $Balance_id['id'], $Payment_report['price'], $reason, (string) ($nameloc['id_invoice'] ?? ''))
                : self::refundUnavailableProduct($pdo, $claim, $nameloc, $stageLease, $stageProof, $context, $data_order, $codeproduct, $reason);
            if ($refund === null) {
                return Settlement::manualReview($pdo, $order_id, $rxToken, 'rebecca_paid_product_unavailable_unverified');
            }
            if ($refund === 'refunded') {
                sendmessage($Balance_id['id'], \Faoxima\Telegram\Support\MessageTemplates::get('service_renewal_product_unavailable_refunded'), $keyboard, 'HTML');
            } elseif ($refund === 'failed') {
                sendmessage($Balance_id['id'], \Faoxima\Telegram\Support\MessageTemplates::get('service_renewal_product_unavailable_refund_failed'), $keyboard, 'HTML');
            }
            return $claim !== null && $rxCk === null
                ? Claims::result($refund === 'refunded' ? 'refunded' : 'failed', 'renewal_product_unavailable', ['refund' => $refund])
                : Settlement::fail($pdo, $order_id, $rxToken, 'renewal_product_unavailable', $refund);
        }
        if ($rxCk !== null) {
            $prodcut['price_product'] = (int) $rxCk['final_price'];
            if (is_numeric($service_other['volumebuy'] ?? null) && is_numeric($service_other['Service_time'] ?? null)) {
                $prodcut['Volume_constraint'] = $service_other['volumebuy'];
                $prodcut['Service_time'] = $service_other['Service_time'];
            }
            $prodcut['name_product'] = $service_other['name_product'] ?? $prodcut['name_product'];
        } elseif (isset($service_other['pricing_snapshot']) && is_numeric($data_order['price'] ?? null)) {
            $prodcut['price_product'] = $data_order['price'];
        }
        $rxWasTestService = $nameloc['name_product'] == "سرویس تست";
        $dateacc = date('Y/m/d H:i:s');
        $rxStatements = [];
        if ($nationalStock) {
            if ($rxPhase === 'reconcile') {
                return \Faoxima\Payments\Fulfillment\Settlement::manualReview($pdo, $order_id, $rxToken, 'national_stock_renewal_unverifiable', ['username' => (string) $nameloc['username']]);
            }
            if (!\Faoxima\Payments\Fulfillment\Settlement::prepare($pdo, $order_id, $rxToken, null, ['national_stock' => true])) {
                return \Faoxima\Payments\Fulfillment\Settlement::abort($pdo, $order_id, $rxToken, 'fulfillment_prepare_failed', true);
            }
            $stockNew = method_exists(\Faoxima\Services\Fulfillment\StockPresentation::class, 'nmStockReserveForProduct') ? \Faoxima\Services\Fulfillment\Inventory::nmStockReserveForProduct($pdo, $marzban_list_get, $prodcut, $Balance_id['id'], $nameloc['id_invoice'], 'paid_extend_national_stock') : false;
            if (!is_array($stockNew) || (string)($stockNew['content'] ?? '') === '') {
                if (is_array($stockNew) && is_callable([\Faoxima\Services\Fulfillment\Inventory::class, 'nmStockReleaseReservation'])) \Faoxima\Services\Fulfillment\Inventory::nmStockReleaseReservation($pdo, $stockNew);
                $__refundSt = \Faoxima\Payments\Settlement\Refunds::paymentOnce($pdo, $Payment_report['id_order'], $Balance_id['id'], $Payment_report['price'], 'بازگشت وجه - موجودی انبار تمام شده', (string)($nameloc['id_invoice'] ?? ''));
                if ($__refundSt === 'refunded') {
                    sendmessage($Balance_id['id'], \Faoxima\Telegram\Support\MessageTemplates::get('service_renewal_stock_empty_refunded'), $keyboard, 'HTML');
                } elseif ($__refundSt === 'failed') {
                    sendmessage($Balance_id['id'], \Faoxima\Telegram\Support\MessageTemplates::get('service_renewal_stock_empty_refund_failed'), $keyboard, 'HTML');
                }
                return \Faoxima\Payments\Fulfillment\Settlement::fail($pdo, $order_id, $rxToken, 'national_stock_empty', $__refundSt);
            }
            $rxStatements = \Faoxima\Orders\Checkout\Settlement::settlementStatements($rxCk, $order_id, $Balance_id['id'], -1, 'تمدید اشتراک');
            \Faoxima\Core\Database\Db::update("invoice", "name_product", $prodcut['name_product'], "id_invoice", $nameloc['id_invoice']);
            \Faoxima\Core\Database\Db::update("invoice", "price_product", $prodcut['price_product'], "id_invoice", $nameloc['id_invoice']);
            \Faoxima\Core\Database\Db::update("invoice", "Volume", $prodcut['Volume_constraint'], "id_invoice", $nameloc['id_invoice']);
            \Faoxima\Core\Database\Db::update("invoice", "Service_time", $prodcut['Service_time'], "id_invoice", $nameloc['id_invoice']);
            \Faoxima\Core\Database\Db::update("invoice", "Status", "active", "id_invoice", $nameloc['id_invoice']);
            \Faoxima\Core\Database\Db::update("invoice", "time_sell", time(), "id_invoice", $nameloc['id_invoice']);
            \Faoxima\Core\Database\Db::update("invoice", "user_info", $stockNew['content'], "id_invoice", $nameloc['id_invoice']);
            try { \Faoxima\Core\Database\Db::update("invoice", "source_panel_code", $marzban_list_get['code_panel'], "id_invoice", $nameloc['id_invoice']); } catch (Throwable $e) {}
            \Faoxima\Services\Fulfillment\DeliveryState::notificationCycleReset($nameloc['id_invoice'], array('volume_cycle', 'time_cycle'), array('volume', 'volume_report', 'time', 'time_report'));
            $invoiceNew = array_merge((array)$nameloc, ['name_product' => $prodcut['name_product'], 'price_product' => $prodcut['price_product'], 'Volume' => $prodcut['Volume_constraint'], 'Service_time' => $prodcut['Service_time'], 'time_sell' => time(), 'user_info' => $stockNew['content'], 'source_panel_code' => $marzban_list_get['code_panel']]);
            if (method_exists(\Faoxima\Services\Fulfillment\StockPresentation::class, 'nmStockDeliverConfig')) \Faoxima\Services\Fulfillment\StockPresentation::nmStockDeliverConfig($stockNew, $invoiceNew, '✅ تمدید اشتراک از انبار شبکه‌ملی با موفقیت انجام شد');
            $extend = ['status' => true, 'stock' => true];
        } else {
            $ManagePanel = \Faoxima\Services\Panels\PanelSetup::rxEnsureManagePanel();
            if (!is_object($ManagePanel)) {
                if (function_exists('rx_log_event')) {
                    rx_log_event('DIRECT_PAYMENT_NO_MANAGE_PANEL', 'ManagePanel unavailable; extend aborted without side effects', ['id_order' => $order_id]);
                }
                return \Faoxima\Payments\Fulfillment\Settlement::abort($pdo, $order_id, $rxToken, 'manage_panel_unavailable', true);
            }
            try {
                $DataUserOut = $claim === null ? $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username'])
                    : $claim->invoiceUser($nameloc);
            } catch (Throwable) {
                return Settlement::manualReview($pdo, $order_id, $rxToken, 'rebecca_paid_renewal_account_unverified');
            }
            $Balance_Low_user = 0;
            $rxRenewMode = \Faoxima\Services\Renewal\Plans::renewalMode($marzban_list_get['Methodextend'] ?? '');
            if (\Faoxima\Services\Renewal\ReservationCriteria::reservationStoredSelection($rxReservationSel) !== null) {
                $rxRenewMode = \Faoxima\Services\Renewal\Plans::renewalMode('رزرو اشتراک');
            }
            $rxQueuedRenewal = is_array($rxRenewMode) && !empty($rxRenewMode['queued']) && (string) ($rxReservationSel['trigger'] ?? '') !== 'immediate';
            $rxPolicy = is_array($rxRenewMode) ? (string) ($rxRenewMode['policy'] ?? '') : '';
            $rxResetUsage = is_array($rxRenewMode) && !empty($rxRenewMode['reset_usage']);
            if (is_array($rxRenewMode) && !empty($rxRenewMode['queued'])) {
                $rxPolicy = (string) ($rxReservationSel['policy'] ?? 'reset_all');
                $rxResetUsage = !empty($rxReservationSel['reset_usage']) && \Faoxima\Services\Renewal\Plans::renewalPolicyAllowsUsageReset($rxPolicy);
            }
            $rxExtendOptions = [
                'source' => 'payment',
                'ref' => $order_id,
                'id_user' => $Balance_id['id'],
                'price' => $Payment_report['price'],
                'reservation' => array_merge($rxReservationSel, ['payment_ref' => $order_id]),
            ];
            if ($claim !== null) {
                $rxExtendOptions += ['selected_invoice' => (string) $nameloc['id_invoice'], 'lock_owner' => $stageLease,
                    'op_id' => hash('sha256', 'rebecca-payment|' . $order_id . '|' . $nameloc['id_invoice']), '_rebecca' => $stageProof];
            }
            $rxExistingOp = null;
            if ($rxPhase === 'reconcile' && !$rxQueuedRenewal && ($marzban_list_get['type'] ?? '') !== 'Manualsale') {
                $rxServiceKey = \Faoxima\Services\Renewal\ReservationStore::serviceKey($nameloc['id_invoice'], $marzban_list_get['code_panel'], $nameloc['username']);
                try {
                    $lookup = static fn () => ReservationStore::opFindByRef($pdo, 'payment', (string) $order_id, $rxServiceKey);
                    $rxExistingOp = $claim === null ? $lookup() : ReservationStore::withExistingSchema($pdo, $lookup);
                } catch (Throwable $lookupError) {
                    return \Faoxima\Payments\Fulfillment\Settlement::reconcileLater($pdo, $order_id, $rxToken, 'renewal_operation_lookup_failed');
                }
                if (is_array($rxExistingOp) && (string) ($rxExistingOp['op_id'] ?? '') !== '') {
                    $rxExtendOptions['op_id'] = (string) $rxExistingOp['op_id'];
                    $rxExtendOptions['resume'] = true;
                }
            }
            $rxReconcilable = !$rxQueuedRenewal && is_array($rxRenewMode) && ($marzban_list_get['type'] ?? '') !== 'Manualsale'
                && (\Faoxima\Services\Fulfillment\Delivery::panelReconcilable($marzban_list_get) || ($marzban_list_get['type'] ?? '') === 'WGDashboard');
            $rxSnap = \Faoxima\Services\Fulfillment\ProviderState::snapshotFromDatauser($DataUserOut, (string) ($marzban_list_get['type'] ?? ''));
            $rxApply = true;
            $rxAfterState = null;
            if ($rxPhase === 'reconcile') {
                if ($claim !== null) {
                    if (($rxTargetState['_rebecca'] ?? null) !== $stageProof) {
                        return Settlement::manualReview($pdo, $order_id, $rxToken, 'rebecca_paid_renewal_operation_unverified');
                    }
                    if ($rxQueuedRenewal) {
                        $existing = ProviderRenewal::stagedQueue($pdo, (string) $order_id, $nameloc, $stageProof);
                        if ($existing === null) {
                            return Settlement::manualReview($pdo, $order_id, $rxToken, 'rebecca_paid_reservation_unverified');
                        }
                        $extend = ['status' => true, 'queued' => true, 'reconciled' => true, 'reservation_id' => (int) $existing['id']];
                        $rxApply = false;
                    } elseif (is_array($rxExistingOp)
                        && (Claims::decode($rxExistingOp['target_state'] ?? null)['_rebecca'] ?? null) === $stageProof) {
                        $rxTargetState = Claims::decode($rxExistingOp['target_state']);
                    } else {
                        return Settlement::manualReview($pdo, $order_id, $rxToken, 'rebecca_paid_renewal_operation_unverified');
                    }
                } elseif ($rxQueuedRenewal) {
                    if (!\Faoxima\Payments\Fulfillment\Settlement::markApplying($pdo, $order_id, $rxToken)) {
                        return \Faoxima\Payments\Fulfillment\Claims::result('already_processing', 'ownership_lost');
                    }
                } elseif (!$rxReconcilable || !is_array($rxBeforeState) || !is_array($rxTargetState)) {
                    return \Faoxima\Payments\Fulfillment\Settlement::manualReview($pdo, $order_id, $rxToken, 'renewal_result_unverifiable', ['username' => (string) $nameloc['username']]);
                } else {
                    $rxClass = \Faoxima\Services\Fulfillment\ProviderState::classify($rxSnap, $rxBeforeState, $rxTargetState);
                    if ($rxClass === 'unknown') {
                        return \Faoxima\Payments\Fulfillment\Settlement::defer($pdo, $order_id, $rxToken, 'renewal_panel_read_failed: ' . (string) ($rxSnap['error'] ?? ''));
                    }
                    if (\Faoxima\Services\Renewal\ReservationStore::resetStillPending($rxExistingOp, $rxSnap)) {
                        return \Faoxima\Payments\Fulfillment\Settlement::reconcileLater($pdo, $order_id, $rxToken, 'renewal_reset_confirmation_pending');
                    }
                    if ($rxClass === 'ambiguous') {
                        return \Faoxima\Payments\Fulfillment\Settlement::manualReview($pdo, $order_id, $rxToken, 'renewal_panel_state_ambiguous', ['username' => (string) $nameloc['username']]);
                    }
                    if ($rxClass === 'target') {
                        $rxApply = false;
                        $extend = ['status' => true, 'reconciled' => true];
                        $rxAfterState = \Faoxima\Services\Fulfillment\ProviderState::limits($rxSnap);
                        if ($rxExistingOp !== null) {
                            \Faoxima\Services\Renewal\ReservationStore::opUpdate($pdo, (string) $rxExistingOp['op_id'],
                                ['state' => 'verified', 'stage' => 'reconciled', 'result_state' => $rxAfterState, 'last_error' => null]);
                        }
                        $ManagePanel->rxRenewalLocalSuccess($marzban_list_get, (string) $nameloc['username'], (string) $nameloc['id_invoice']);
                    } elseif (!\Faoxima\Payments\Fulfillment\Settlement::markApplying($pdo, $order_id, $rxToken)) {
                        return \Faoxima\Payments\Fulfillment\Claims::result('already_processing', 'ownership_lost');
                    }
                }
            } else {
                $rxBeforeState = null;
                $rxTargetState = null;
                if ($rxRenewMode === null) {
                    \Faoxima\Services\Renewal\RenewalLog::rx_renewal_log('paid_method', 'unknown_renewal_method', ['panel' => $marzban_list_get, 'username' => (string) $nameloc['username'], 'invoice_id' => (string) ($nameloc['id_invoice'] ?? ''), 'invoice_status' => $nameloc['Status'] ?? null, 'method' => (string) ($marzban_list_get['Methodextend'] ?? ''), 'volume_gb' => $prodcut['Volume_constraint'] ?? null, 'days' => $prodcut['Service_time'] ?? null, 'ref' => (string) $order_id, 'mutation' => 'none']);
                    return \Faoxima\Payments\Fulfillment\Settlement::manualReview($pdo, $order_id, $rxToken, 'unknown_renewal_method: ' . (string) ($marzban_list_get['Methodextend'] ?? ''), ['username' => (string) $nameloc['username']]);
                }
                if ($rxReconcilable) {
                    if (empty($rxSnap['ok'])) {
                        \Faoxima\Services\Renewal\RenewalLog::rx_renewal_log('paid_snapshot', 'panel_read_failed', ['panel' => $marzban_list_get, 'username' => (string) $nameloc['username'], 'invoice_id' => (string) ($nameloc['id_invoice'] ?? ''), 'invoice_status' => $nameloc['Status'] ?? null, 'method' => (string) ($marzban_list_get['Methodextend'] ?? ''), 'volume_gb' => $prodcut['Volume_constraint'] ?? null, 'days' => $prodcut['Service_time'] ?? null, 'snapshot' => $rxSnap, 'ref' => (string) $order_id, 'mutation' => 'none']);
                        return \Faoxima\Payments\Fulfillment\Settlement::abort($pdo, $order_id, $rxToken, 'renewal_panel_read_failed', true);
                    }
                    if (!empty($rxSnap['exists'])) {
                        $rxPlan = \Faoxima\Services\Renewal\ProviderRenewal::renewalPlanForSnapshot($pdo, $rxSnap, $marzban_list_get, (string) $nameloc['username'], $rxPolicy, $rxResetUsage, $prodcut['Volume_constraint'], $prodcut['Service_time'], (string) $rxRenewMode['method'], null, ['stage' => 'paid_plan', 'invoice_id' => (string) ($nameloc['id_invoice'] ?? ''), 'ref' => (string) $order_id]);
                        if (empty($rxPlan['ok'])) {
                            $extend = ['status' => false, 'code' => (string) ($rxPlan['reason'] ?? 'renewal_refused'), 'no_mutation' => true, 'plan' => $rxPlan, 'msg' => 'renewal refused: ' . (string) ($rxPlan['reason'] ?? '')];
                            $rxApply = false;
                        } else {
                            $rxBeforeState = array_merge(\Faoxima\Services\Fulfillment\ProviderState::limits($rxSnap), [
                                'status' => (string) ($rxSnap['status'] ?? ''),
                                'username' => (string) $nameloc['username'],
                                'panel' => (string) $marzban_list_get['name_panel'],
                                'remaining' => $rxPlan['before_remaining'],
                                'method' => $rxPlan['method'],
                                'policy' => $rxPlan['policy'],
                            ]);
                            $rxTargetState = $rxPlan;
                        }
                    }
                }
                if ($claim !== null) {
                    $rxTargetState = ($rxTargetState ?? []) + ['_rebecca' => $stageProof];
                }
                if ($rxApply && !\Faoxima\Payments\Fulfillment\Settlement::prepare($pdo, $order_id, $rxToken, $rxBeforeState, $rxTargetState)) {
                    return \Faoxima\Payments\Fulfillment\Settlement::abort($pdo, $order_id, $rxToken, 'fulfillment_prepare_failed', true);
                }
            }
            if ($rxApply) {
                try {
                    $planForProvider = !empty($rxTargetState['rx_renewal_plan']) ? $rxTargetState
                        : ($claim === null ? $rxTargetState : null);
                    $extend = ProviderRenewal::apply(
                        $ManagePanel, $marzban_list_get, $prodcut, (string) $nameloc['username'], $planForProvider, $rxExtendOptions
                    );
                } catch (Throwable $rxPanelError) {
                    $pendingResult = \Faoxima\Payments\Fulfillment\Settlement::reconcileLater($pdo, $order_id, $rxToken, 'renewal_panel_exception: ' . $rxPanelError->getMessage());
                    if ($rxPhase !== 'reconcile') {
                        sendmessage($Balance_id['id'], \Faoxima\Services\Renewal\RenewalText::rxRenewalText('pending_verification'), $keyboard, 'HTML');
                    }
                    return $pendingResult;
                }
            }
            if (\Faoxima\Services\Renewal\ProviderRenewal::renewalIsPending($extend)) {
                $pendingResult = \Faoxima\Payments\Fulfillment\Settlement::reconcileLater($pdo, $order_id, $rxToken, 'renewal_result_unverified: ' . (string) ($extend['operation_id'] ?? '') . ' ' . (is_scalar($extend['msg'] ?? null) ? (string) $extend['msg'] : ''));
                if ($rxPhase !== 'reconcile') {
                    sendmessage($Balance_id['id'], \Faoxima\Services\Renewal\RenewalText::rxRenewalText('pending_verification'), $keyboard, 'HTML');
                }
                return $pendingResult;
            }
            if (in_array((string) ($extend['code'] ?? ''), ['renewal_in_progress', 'renewal_lock_unavailable', 'renewal_schema_unavailable'], true)
                || (($extend['code'] ?? '') === 'panel_read_failed' && !empty($extend['no_mutation']))) {
                return \Faoxima\Payments\Fulfillment\Settlement::defer($pdo, $order_id, $rxToken, 'renewal_deferred: ' . (string) $extend['code']);
            }
            if ($claim !== null && empty($extend['status']) && ($rxPhase === 'reconcile' || empty($extend['no_mutation']))) {
                return Settlement::manualReview($pdo, $order_id, $rxToken, 'rebecca_paid_renewal_result_unverified');
            }
            if ($claim === null && ($extend['status'] ?? false) == false && empty($extend['no_mutation']) && is_array($rxBeforeState) && is_array($rxTargetState)) {
                $rxPostSnap = \Faoxima\Services\Fulfillment\ProviderState::panelSnapshot($ManagePanel, (string) $nameloc['Service_location'], (string) $nameloc['username'], (string) ($marzban_list_get['type'] ?? ''));
                $rxClass = \Faoxima\Services\Fulfillment\ProviderState::classify($rxPostSnap, $rxBeforeState, $rxTargetState);
                if ($rxClass === 'target') {
                    $extend = ['status' => true, 'reconciled' => true];
                    $rxAfterState = \Faoxima\Services\Fulfillment\ProviderState::limits($rxPostSnap);
                    $ManagePanel->rxRenewalLocalSuccess($marzban_list_get, (string) $nameloc['username'], (string) $nameloc['id_invoice']);
                } else {
                    return \Faoxima\Payments\Fulfillment\Settlement::reconcileLater($pdo, $order_id, $rxToken, 'renewal_result_unknown: ' . (is_scalar($extend['msg'] ?? null) ? (string) $extend['msg'] : ''));
                }
            }
            if (!empty($extend['status']) && empty($extend['queued']) && is_array($rxTargetState) && $rxAfterState === null) {
                $rxVerify = is_array($extend['rx_renewal'] ?? null) ? $extend['rx_renewal'] : null;
                if ($rxVerify === null || empty($rxVerify['verified']) || !is_array($rxVerify['after'] ?? null)) {
                    return \Faoxima\Payments\Fulfillment\Settlement::reconcileLater($pdo, $order_id, $rxToken, 'renewal_result_unverified');
                }
                $rxAfterState = $rxVerify['after'];
            }
        if ($extend['status'] == false) {
            if ($rxExistingOp !== null && !empty($rxTargetState['reset_usage'])
                && in_array(\Faoxima\Services\Renewal\ReservationStore::opStage($rxExistingOp), ['reset_sent', 'reset_done', 'modify_sent'], true)) {
                return \Faoxima\Payments\Fulfillment\Settlement::reconcileLater($pdo, $order_id, $rxToken, 'renewal_resume_result_unverified');
            }
            $__refundEx = \Faoxima\Payments\Settlement\Refunds::paymentOnce($pdo, $Payment_report['id_order'], $Balance_id['id'], $Payment_report['price'], 'بازگشت وجه - خطا در تمدید اشتراک', (string)($nameloc['id_invoice'] ?? ''));
            if ($__refundEx === 'duplicate') {
                return \Faoxima\Payments\Fulfillment\Settlement::fail($pdo, $order_id, $rxToken, 'renewal_failed', $__refundEx);
            }
            if ($__refundEx === 'refunded') {
                sendmessage($Balance_id['id'], $textbotlang['users']['sell']['ErrorConfig'], $keyboard, 'HTML');
                sendmessage($Balance_id['id'], \Faoxima\Telegram\Support\MessageTemplates::get('service_renewal_failed_refunded', ['amount' => \Faoxima\Core\Support\Formatting::rxFormatToman($Payment_report['price'])]), $keyboard, 'HTML');
            } else {
                sendmessage($Balance_id['id'], \Faoxima\Telegram\Support\MessageTemplates::get('service_renewal_failed_refund_failed'), $keyboard, 'HTML');
            }
            $rxTopupExtendMsg = \Faoxima\Services\Renewal\RenewalText::rxRenewalFailureText($extend, \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_errors_renewal_support_error', "❌خطایی در تمدید اشتراک رخ داده با پشتیبانی در ارتباط باشید"));
            if (($extend['code'] ?? '') === 'manual_stock_empty') {
                $rxTopupExtendMsg = "❌ موجودی انبار برای این محصول تمام شده است.";
            }
            $extend['msg'] = \Faoxima\Services\Panels\PanelMessages::rx_panel_error_text($extend['msg'] ?? null, $extend['detail'] ?? null);
            $textreports = "
        خطای تمدید اشتراک
<blockquote>نام پنل : {$marzban_list_get['name_panel']}</blockquote>
<blockquote>نام اشتراک : {$nameloc['username']}</blockquote>
<blockquote>کد پیگیری پرداخت : {$order_id}</blockquote>
<blockquote>کد خطا : " . htmlspecialchars((string) ($extend['code'] ?? ''), ENT_QUOTES, 'UTF-8') . "</blockquote>
<blockquote>دلیل خطا : {$extend['msg']}</blockquote>";
            sendmessage($nameloc['id_user'], $rxTopupExtendMsg, null, 'HTML');
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $textreports,
                    'parse_mode' => "HTML"
                ]);
            }
            return \Faoxima\Payments\Fulfillment\Settlement::fail($pdo, $order_id, $rxToken, 'renewal_failed', $__refundEx);
        }
            $rxStatements = array_merge($rxStatements, \Faoxima\Orders\Checkout\Settlement::settlementStatements($rxCk, $order_id, $Balance_id['id'], -1, 'تمدید اشتراک'));
        }
        $paidAmount = (int) ($rxCk['final_price'] ?? $data_order['price']);
        $history = ['invoice_id' => $nameloc['id_invoice'], 'payment_order_id' => $order_id] + $service_other;
        $historyJson = json_encode($history, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (mb_strlen($historyJson, 'UTF-8') > 1000) {
            unset($history['pricing_snapshot'], $history['intent']);
            $historyJson = json_encode($history, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        $rxStatements[] = [
            "UPDATE service_other SET value = ?, status = 'paid', price = ?, output = ?, time = ? WHERE id = ? AND id_user = ?",
            [$historyJson, $paidAmount, json_encode($extend, JSON_THROW_ON_ERROR), date('Y/m/d H:i:s'), $data_order['id'], $Balance_id['id']],
        ];
        if ($claim !== null && $rxWasTestService) {
            $rxStatements[] = [
                'UPDATE invoice SET name_product=?, price_product=? WHERE BINARY id_invoice=? AND BINARY id_user=?
                    AND BINARY username=? AND BINARY Service_location=?',
                [$prodcut['name_product'], $prodcut['price_product'], $nameloc['id_invoice'],
                    $nameloc['id_user'], $nameloc['username'], $nameloc['Service_location']],
            ];
        }
        $rxCompletion = \Faoxima\Payments\Fulfillment\Settlement::complete($pdo, $order_id, $rxToken, ['operation' => 'getextenduser', 'invoice_id' => $nameloc['id_invoice'], 'panel' => $extend, 'target' => $rxTargetState ?? null], $rxStatements);
        if ($rxCompletion !== 'completed') {
            return \Faoxima\Payments\Fulfillment\Settlement::completionOutcome($pdo, $order_id, $rxToken, $rxCompletion);
        }
        if ($rxWasTestService && $claim === null) {
            \Faoxima\Core\Database\Db::update("invoice", "name_product", $prodcut['name_product'], "id_invoice", $nameloc['id_invoice']);
            \Faoxima\Core\Database\Db::update("invoice", "price_product", $prodcut['price_product'], "id_invoice", $nameloc['id_invoice']);
        } elseif ($codeproduct !== 'custom_volume' && \Faoxima\Services\Renewal\ProviderRenewal::renewalIsAppliedVerified($extend, $rxAfterState ?? null)) {
            \Faoxima\Services\Renewal\ProviderRenewal::renewalSyncInvoiceName($nameloc['id_invoice'] ?? '', $prodcut['name_product'] ?? '');
        }

        \Faoxima\Orders\Discounts\DiscountRules::logSale($pdo, [
            'id_user' => $Balance_id['id'],
            'id_invoice' => $nameloc['id_invoice'] ?? null,
            'Service_location' => $nameloc['Service_location'],
            'kind' => 'renewal',
            'name_product' => $prodcut['name_product'] ?? null,
            'amount' => $paidAmount,
            'source' => (string) ($rxCk['source'] ?? 'bot'),
        ]);
        \Faoxima\Orders\Checkout\Settlement::recordDiscount($pdo, (string) $Balance_id['id'], $order_id,
            (string) ($reference['discount_code'] ?? $service_other['discount_code'] ?? ''), $rxCk);
        $keyboardextendfnished = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['stateus']['backlist'], 'callback_data' => "backorder"],
                ],
                [
                    ['text' => $textbotlang['users']['stateus']['backservice'], 'callback_data' => "product_" . $nameloc['id_invoice']],
                ]
            ]
        ]);
        // Older checkouts quoted the full amount and credited the reward afterwards.
        if (empty($service_other['renewal_bonus_applied']) && empty($reference['renewal_bonus_applied'])) {
            $reward = \Faoxima\Cashback\RenewalReward::amount($pdo, $Balance_id, (float) $prodcut['price_product'], (int) $paidAmount, $order_id);
            if ($reward > 0 && \Faoxima\Cashback\Credits::creditOnce($pdo, $order_id, $Balance_id['id'], $reward,
                'chashbackextend', 'هدیه بازگشت وجه تمدید اشتراک') === 'credited') {
                sendmessage($Balance_id['id'], \Faoxima\Telegram\Support\MessageTemplates::get('service_renewal_cashback_gift', [
                    'amount' => \Faoxima\Core\Support\Formatting::rxFormatToman($reward),
                ]), null, 'HTML');
            }
        }
        $priceproductformat = number_format($prodcut['price_product']);
        if (!empty($extend['queued'])) {
            $rxQueuedSuccessTpl = (string) ($extend['reservation']['confirmation'] ?? \Faoxima\Services\Renewal\RenewalText::rxRenewalText('reservation_confirmed'));
            $textextend = \Faoxima\Telegram\Support\MessageTemplates::get('service_renewal_queued_summary', ['service' => $usernamepanel, 'product' => \Faoxima\Services\Subscriptions\PlanLabel::display($prodcut) ?? $prodcut['name_product'], 'price' => $priceproductformat], ['confirmation' => $rxQueuedSuccessTpl]);
        } else {
            $textextend = \Faoxima\Telegram\Support\MessageTemplates::get('service_renewal_success', ['service' => $usernamepanel, 'product' => \Faoxima\Services\Subscriptions\PlanLabel::display($prodcut) ?? $prodcut['name_product'], 'price' => $priceproductformat]);
            if (is_array($rxBeforeState ?? null) && is_array($rxAfterState ?? null)) {
                $textextend .= "\n" . \Faoxima\Services\Renewal\RenewalText::rxRenewalResultText($rxBeforeState, $rxAfterState);
            } elseif (($rxOutcomeText = \Faoxima\Services\Renewal\RenewalText::rxRenewalOutcomeText($extend)) !== '') {
                $textextend .= "\n" . $rxOutcomeText;
            }
            $rxSameLinkNote = \Faoxima\Services\Renewal\RenewalText::rxRenewalSameLinkNote($extend, (string) ($marzban_list_get['type'] ?? ''), $rxAfterState ?? null);
            if ($rxSameLinkNote !== '') {
                $textextend .= "\n\n" . $rxSameLinkNote;
            }
        }
        sendmessage($Balance_id['id'], $textextend, $keyboardextendfnished, 'HTML');
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_purchase_score_earned_2', "📌شما 2 امتیاز جدید کسب کردید."), null, 'html');
            $scorenew = $Balance_id['score'] + 2;
            \Faoxima\Core\Database\Db::update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        $timejalali = jdate('Y/m/d H:i:s');
        $text_report = "📣 جزئیات تمدید اکانت در ربات شما ثبت شد .

<blockquote>▫️آیدی عددی کاربر : <code>{$Balance_id['id']}</code></blockquote>
<blockquote>▫️نام کاربری کاربر : @{$Balance_id['username']}</blockquote>
<blockquote>▫️نام اشتراک :$usernamepanel</blockquote>
<blockquote>▫️موقعیت اشتراک : {$nameloc['Service_location']}</blockquote>
<blockquote>▫️نام محصول : {$prodcut['name_product']}</blockquote>
<blockquote>▫️حجم محصول : {$prodcut['Volume_constraint']}</blockquote>
<blockquote>▫️زمان محصول : {$prodcut['Service_time']}</blockquote>
<blockquote>▫️مبلغ تمدید : $priceproductformat تومان</blockquote>
<blockquote>▫️موجودی قبل از خرید : $balanceformatsell تومان</blockquote>
<blockquote>▫️زمان خرید : $timejalali</blockquote>";
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $otherservice,
                'text' => $text_report,
                'parse_mode' => "HTML"
            ]);
        }
        if (method_exists(\Faoxima\Telegram\Support\Texts::class, 'faoxima_public_purchase_log_event')) {
            \Faoxima\Telegram\Support\Texts::faoxima_public_purchase_log_event('renewal', [
                'user_id'    => $Balance_id['id'],
                'amount'     => $prodcut['name_product'],
                'price'      => $priceproductformat,
                'panel_name' => $marzban_list_get['name_panel'] ?? '',
                'category'   => $prodcut['category'] ?? '',
            ], $setting);
        }
        if ($claim === null && empty($extend['queued']) && (string) ($nameloc['Status'] ?? '') !== 'disablebyadmin') {
            \Faoxima\Core\Database\Db::update("invoice", "Status", "active", "id_invoice", $nameloc['id_invoice']);
        }
        if ($Payment_report['Payment_Method'] == "cart to cart" or $Payment_report['Payment_Method'] == "arze digital offline") {

            $rxFmtBalanceBeforeExtend = \Faoxima\Core\Support\Formatting::rxFormatToman($Balance_id['Balance']);
            $textconfrom = "✅ پرداخت تایید شده
🔋 تمدید اشتراک
🪪 نام اشتراک : $usernamepanel
🛍 نام محصول : {$prodcut['name_product']}
🌏 نام لوکیشن : {$nameloc['Service_location']}
👤 شناسه کاربر: <code>{$Balance_id['id']}</code>
🛒 کد پیگیری پرداخت: {$Payment_report['id_order']}
⚜️ نام کاربری: @{$Balance_id['username']}
💎 موجودی قبل تمدید  : {$rxFmtBalanceBeforeExtend}
💸 مبلغ پرداختی: $format_price_cart تومان
✍️ توضیحات : {$paymentNote}

";
            ReceiptMessage::updateReceipt($receipt, $textconfrom);
        }
        return \Faoxima\Payments\Fulfillment\Claims::result('completed');
        } finally {
            if ($stageLease !== null) {
                $claim->releaseInvoiceWriter($nameloc, $stageLease);
            }
        }
        } finally {
            SubscriptionInvoice::releaseChange($pdo, $lockedInvoice);
        }
    }

    private static function refundUnavailableProduct(PDO $pdo, RebeccaAccountClaims $claim, array $invoice, string $lease,
        array $proof, array $context, array $funding, string $code, string $reason): ?string
    {
        $payment = $context['payment'];
        $fulfillment = $context['fulfillment'];
        $id = (string) $payment['order_id'];
        $actor = (string) $invoice['id_user'];
        $fundingValue = Claims::decode($funding['value']);
        $tag = 'getextenduser|' . $invoice['username'] . '%' . ($fundingValue['id_order'] ?? '');
        if ($fulfillment['phase'] !== 'apply' || ($fulfillment['target'] ?? null) !== null || ($fulfillment['before'] ?? null) !== null
            || $code === '' || ($fundingValue['invoice_id'] ?? null) !== $invoice['id_invoice'] || empty($fundingValue['id_order'])
            || !in_array($funding['status'], ['unpaid', 'pending'], true)
            || (string) $payment['customer']['id'] !== $actor || (string) $payment['report']['id_order'] !== $id) {
            return null;
        }
        try {
            $read = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order=? LIMIT 2');
            $read->execute([$id]);
            $reports = $read->fetchAll(PDO::FETCH_ASSOC);
            if (count($reports) !== 1 || !self::freshRefundClaim($reports[0], Store::fetch($pdo, $id), $payment, $fulfillment, $actor, $tag)) {
                return null;
            }
            if (SubscriptionInvoice::stagedPending($pdo, $invoice) !== null) {
                return null;
            }
            // A prior operation or reservation for this payment may already have changed the provider.
            foreach ([
                "SELECT 1 FROM renewal_operation WHERE source='payment' AND BINARY ref=? LIMIT 1",
                "SELECT 1 FROM queued_renewal WHERE BINARY payment_ref=? LIMIT 1",
            ] as $sql) {
                $read = $pdo->prepare($sql);
                $read->execute([$id]);
                if ($read->fetchColumn() !== false) {
                    return null;
                }
            }
            $claim->invoiceUser($invoice);
            $claim->requireInvoiceWriter($invoice, $lease, $proof);

            return Store::tx($pdo, static function (PDO $pdo) use ($invoice, $payment, $fulfillment, $funding, $id, $actor, $tag, $code, $reason): ?string {
                $record = Store::lockRecord($pdo, $id);
                $report = Store::lockPayment($pdo, $id);
                if (!self::freshRefundClaim($report, $record, $payment, $fulfillment, $actor, $tag)) {
                    return null;
                }
                if ($payment['checkout'] !== null) {
                    if (!\Faoxima\Orders\Checkout\Schema::ensureSchema($pdo)) {
                        return null;
                    }
                    $read = $pdo->prepare('SELECT * FROM checkout_order WHERE checkout_id=? FOR UPDATE');
                    $read->execute([$payment['checkout']['checkout_id']]);
                    $checkout = $read->fetch(PDO::FETCH_ASSOC);
                    $meta = Checkout::meta($checkout ?: null);
                    if ($checkout === false || $checkout['settle_order_id'] !== $id || $checkout['id_user'] !== $actor
                        || $checkout['operation'] !== 'getextenduser' || $checkout['op_key'] !== $tag
                        || $checkout['checkout_id'] !== $payment['checkout']['checkout_id']
                        || ($meta['invoice_id'] ?? null) !== $invoice['id_invoice']
                        || ($meta['invoice_panel'] ?? null) !== $invoice['Service_location']) {
                        return null;
                    }
                }
                $read = $pdo->prepare("SELECT value FROM service_other WHERE id=? AND BINARY id_user=? AND BINARY username=?
                    AND type='extend_user' AND BINARY status=? FOR UPDATE");
                $read->execute([$funding['id'], $actor, $invoice['username'], $funding['status']]);
                if ($read->fetchColumn() !== $funding['value'] || SubscriptionInvoice::stagedPending($pdo, $invoice) !== null) {
                    return null;
                }
                // The catalog helper also returns false on SQL failure. Confirm absence with the same eligibility predicates.
                $agent = trim((string) ($payment['customer']['agent'] ?? ''));
                $scope = $agent === '' ? '' : " AND (FIND_IN_SET(?, REPLACE(agent, ' ', '')) > 0 OR agent IN ('all', 'allusers'))";
                $catalog = $pdo->prepare("SELECT 1 FROM product WHERE code_product=?
                    AND (FIND_IN_SET(?, Location) > 0 OR Location='/all')$scope LIMIT 1");
                $params = [$code, trim($invoice['Service_location'])];
                if ($agent !== '') {
                    $params[] = $agent;
                }
                $catalog->execute($params);
                if ($catalog->fetchColumn() !== false) {
                    return null;
                }
                $refund = Refunds::paymentOnce($pdo, $id, $actor, $report['price'], $reason, $invoice['id_invoice']);
                $finish = $pdo->prepare("UPDATE payment_fulfillment SET state='failed',last_error='renewal_product_unavailable',
                    lease_expires_at=NULL, updated_at=? WHERE BINARY id_order=? AND state='claimed' AND BINARY processing_token=?");
                $finish->execute([time(), $id, $fulfillment['token']]);
                if ($finish->rowCount() !== 1) {
                    throw new RuntimeException('rebecca_refund_claim_changed');
                }
                return $refund;
            });
        } catch (Throwable) {
            return null;
        }
    }

    private static function freshRefundClaim(?array $report, ?array $record, array $payment, array $fulfillment,
        string $actor, string $tag): bool
    {
        $id = (string) $payment['order_id'];
        return $report !== null && $record !== null && (string) $report['id_order'] === $id
            && (string) $report['id_user'] === $actor && $report['id_invoice'] === $tag
            && (string) $report['price'] === (string) $payment['report']['price']
            && $report['payment_Status'] === 'processing' && empty($report['direct_payment_done'])
            && $record['id_order'] === $id && $record['operation_type'] === 'getextenduser' && $record['state'] === 'claimed'
            && $record['processing_token'] === $fulfillment['token'] && (int) $record['lease_expires_at'] > time()
            && $record['before_state'] === null && $record['target_state'] === null
            && (!isset($record['payment_report_id']) || (string) $record['payment_report_id'] === (string) $report['id']);
    }
}
