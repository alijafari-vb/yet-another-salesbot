<?php

namespace Faoxima\Services\Fulfillment;

use Faoxima\Orders\Checkout\Settlement as CheckoutSettlement;
use Faoxima\Telegram\Support\PaymentPresentation;
use PDO;
use RuntimeException;
use Throwable;

final class PaymentDelivery
{
    public static function deliver(&$pdo, &$ManagePanel, PaymentPresentation $telegram, $order_id, $image = 'images.jpg', $rxToken = null, $commissionSettings = null)
    {
        $order_id = (string) $order_id;
        $rxPf = \Faoxima\Payments\Fulfillment\Claims::begin($pdo, $order_id, $rxToken !== null ? (string) $rxToken : null);
        if (empty($rxPf['proceed'])) {
            return $rxPf['result'];
        }
        $rxToken = (string) $rxPf['token'];
        $rxPhase = (string) $rxPf['phase'];
        $rxBeforeState = \Faoxima\Payments\Fulfillment\Claims::decode($rxPf['record']['before_state'] ?? null);
        $rxTargetState = \Faoxima\Payments\Fulfillment\Claims::decode($rxPf['record']['target_state'] ?? null);
        $buyreport =\Faoxima\Core\Database\Db::select("topicid", "idreport", "report", "buyreport", "select")['idreport'];
        $admin_ids = \Faoxima\Core\Database\Db::select("admin", "id_admin", null, null, "FETCH_COLUMN");
        $otherservice = \Faoxima\Core\Database\Db::select("topicid", "idreport", "report", "otherservice", "select")['idreport'];
        $otherreport = \Faoxima\Core\Database\Db::select("topicid", "idreport", "report", "otherreport", "select")['idreport'];
        $errorreport = \Faoxima\Core\Database\Db::select("topicid", "idreport", "report", "errorreport", "select")['idreport'];
        $porsantreport = \Faoxima\Core\Database\Db::select("topicid", "idreport", "report", "porsantreport", "select")['idreport'];
        $setting = \Faoxima\Core\Database\Db::select("setting", "*");
        $Payment_report = \Faoxima\Core\Database\Db::select("Payment_report", "*", "id_order", $order_id, "select", ['cache' => false]);
        if (!is_array($Payment_report)) {
            return \Faoxima\Payments\Fulfillment\Settlement::abort($pdo, $order_id, $rxToken, 'payment_report_unavailable', true);
        }
        if (($rxPf['record']['operation_type'] ?? '') === 'getextenduser'
            && \Faoxima\Payments\Fulfillment\Claims::operationType($Payment_report['id_invoice'] ?? '') !== 'getextenduser') {
            return \Faoxima\Payments\Fulfillment\Settlement::manualReview($pdo, $order_id, $rxToken, 'paid_renewal_operation_changed');
        }
        if (($rxPf['record']['operation_type'] ?? '') === 'getconfigafterpay'
            && \Faoxima\Payments\Fulfillment\Claims::operationType($Payment_report['id_invoice'] ?? '') !== 'getconfigafterpay') {
            return \Faoxima\Payments\Fulfillment\Settlement::manualReview($pdo, $order_id, $rxToken, 'paid_purchase_operation_changed');
        }
        try {
            $stock = Purchase::paidStockPreflight($pdo, $Payment_report, $rxPhase, $rxTargetState);
        } catch (Throwable $error) {
            error_log('Paid stock preflight unavailable: ' . $error->getMessage());
            $stock = ['held' => true, 'stock' => false];
        }
        if ($stock['held']) {
            return \Faoxima\Payments\Fulfillment\Settlement::manualReview($pdo, $order_id, $rxToken, InventoryProvisioning::REVIEW_REQUIRED);
        }
        $gateway = (string) ($Payment_report['Payment_Method'] ?? '');
        $lateCredit = in_array($gateway, ['rialit', 'tetraminator'], true)
            && (int) ($Payment_report[$gateway . '_abandoned_at'] ?? 0) > 0;
        if ($lateCredit && !CheckoutSettlement::allowsLegacyLateCredit($pdo, $Payment_report, $rxPf['record'])) {
            return \Faoxima\Payments\Fulfillment\Settlement::manualReview($pdo, $order_id, $rxToken, 'rebecca_late_gateway_credit_requires_review');
        }
        if ((string) ($Payment_report['Payment_Method'] ?? '') === 'rialit' && (int) ($Payment_report['rialit_abandoned_at'] ?? 0) > 0) {
            $rxLateCredit = \Faoxima\Wallet\Ledger\FulfillmentCredit::walletCredit($pdo, $order_id, $rxToken, $Payment_report['id_user'], (int) $Payment_report['price'], 'topup_gateway', 'تأیید پرداخت ریالیت پس از انصراف');
            if ($rxLateCredit === 'already_completed') {
                return \Faoxima\Payments\Fulfillment\Claims::result('already_completed', 'rialit_cancelled_already_credited');
            }
            if ($rxLateCredit !== 'credited') {
                return \Faoxima\Payments\Fulfillment\Settlement::abort($pdo, $order_id, $rxToken, 'rialit_cancelled_credit_failed', true);
            }
            sendmessage($Payment_report['id_user'], \Faoxima\Telegram\Support\MessageTemplates::get('payment_rialit_late_approved_wallet', ['amount' => number_format((int) $Payment_report['price'])]), null, 'HTML');
            return \Faoxima\Payments\Fulfillment\Claims::result('completed', 'wallet_credit', ['resolved' => 'wallet_credit']);
        }
        if ((string) ($Payment_report['Payment_Method'] ?? '') === 'tetraminator' && (int) ($Payment_report['tetraminator_abandoned_at'] ?? 0) > 0) {
            $rxLateCredit = \Faoxima\Wallet\Ledger\FulfillmentCredit::walletCredit($pdo, $order_id, $rxToken, $Payment_report['id_user'], (int) $Payment_report['price'], 'topup_gateway', 'تأیید پرداخت تترامیناتور پس از انصراف');
            if ($rxLateCredit === 'already_completed') {
                return \Faoxima\Payments\Fulfillment\Claims::result('already_completed', 'tetraminator_cancelled_already_credited');
            }
            if ($rxLateCredit !== 'credited') {
                return \Faoxima\Payments\Fulfillment\Settlement::abort($pdo, $order_id, $rxToken, 'tetraminator_cancelled_credit_failed', true);
            }
            sendmessage($Payment_report['id_user'], \Faoxima\Telegram\Support\MessageTemplates::get('payment_tetraminator_late_approved_wallet', ['amount' => number_format((int) $Payment_report['price'])]), null, 'HTML');
            return \Faoxima\Payments\Fulfillment\Claims::result('completed', 'wallet_credit', ['resolved' => 'wallet_credit']);
        }
        $receipt = $telegram->receipt($Payment_report);
        $keyboard =& $telegram->keyboard;
        $paymentNote = \Faoxima\Payments\Settlement\PendingInvoices::formatPaymentReportNote($Payment_report['dec_not_confirmed'] ?? null);
        $format_price_cart = number_format($Payment_report['price']);
        $Balance_id = \Faoxima\Core\Database\Db::select("user", "*", "id", $Payment_report['id_user'], "select");
        $steppay = explode("|", $Payment_report['id_invoice']);
        $stockExpected = $stock['stock'];
        $purchaseEligibility = static function (PDO $lockedDb, array $payment, array $checkout, array $record, string $phase)
            use (&$stockExpected): bool {
            $readiness = Purchase::lockedPaidStockReadiness($lockedDb, $payment, $checkout, $record, $phase, $stockExpected);
            if ($readiness['held']) {
                return false;
            }
            $stockExpected = $readiness['stock'];
            return true;
        };
        $rxGate = CheckoutSettlement::gateFulfillment($pdo, $Payment_report, $rxToken, $rxPf['record'], $purchaseEligibility);
        $rxCk = is_array($rxGate['checkout'] ?? null) ? $rxGate['checkout'] : null;
        $rxGateAction = (string) ($rxGate['action'] ?? 'error');
        $rxGateCode = (string) ($rxGate['code'] ?? 'unknown');
        if ($rxGateAction === 'review') {
            return \Faoxima\Payments\Fulfillment\Settlement::manualReview($pdo, $order_id, $rxToken, $rxGateCode);
        }
        if ($rxGateAction === 'busy') {
            return \Faoxima\Payments\Fulfillment\Settlement::abort($pdo, $order_id, $rxToken, $rxGateCode, true);
        }
        if ($rxGateAction === 'error') {
            return \Faoxima\Payments\Fulfillment\Settlement::abort($pdo, $order_id, $rxToken, 'checkout_gate_error:' . $rxGateCode, true);
        }
        if ($rxGateAction === 'resolved_credit') {
            $amount = \Faoxima\Core\Support\Formatting::rxFormatToman($rxGate['credited']);
            $text = $rxGateCode === 'discount_unavailable'
                ? "ظرفیت کد تخفیف تمام شده بود. مبلغ $amount تومان به کیف پول شما اضافه شد."
                : \Faoxima\Telegram\Support\MessageTemplates::get('payment_wallet_insufficient_credited', ['amount' => $amount]);
            sendmessage($Balance_id['id'], $text, $keyboard, 'HTML');
            return \Faoxima\Payments\Fulfillment\Claims::result('completed', 'wallet_credit', ['resolved' => 'wallet_credit']);
        }
        if (in_array($rxGateAction, ['deny', 'denied_refund'], true)) {
            if (!empty($rxGate['terminal'])) {
                return \Faoxima\Payments\Fulfillment\Claims::result('already_completed', 'direct_payment_done');
            }
            if ($rxPhase === 'reconcile') {
                return \Faoxima\Payments\Fulfillment\Settlement::manualReview($pdo, $order_id, $rxToken, 'checkout_gate_denied_during_reconcile: ' . $rxGateCode, ['id_order' => $order_id]);
            }
            $__refundCk = $rxGateAction === 'denied_refund' ? $rxGate['refund']
                : CheckoutSettlement::refundUnsecured($pdo, $Payment_report, 'بازگشت وجه - سفارش دیگر قابل تکمیل نیست (' . $rxGateCode . ')');
            if ($__refundCk === 'refunded') {
                sendmessage($Balance_id['id'], \Faoxima\Telegram\Support\MessageTemplates::get('payment_order_unfulfillable_refunded'), $keyboard, 'HTML');
            } elseif ($__refundCk === 'failed') {
                sendmessage($Balance_id['id'], \Faoxima\Telegram\Support\MessageTemplates::get('payment_order_unfulfillable_refund_failed'), $keyboard, 'HTML');
            }
            if ($rxGateAction === 'denied_refund' && (string) ($rxCk['settle_order_id'] ?? '') !== $order_id) {
                return \Faoxima\Payments\Fulfillment\Claims::result(
                    $__refundCk === 'refunded' ? 'refunded' : 'failed', 'checkout_denied:' . $rxGateCode, ['refund' => $__refundCk]
                );
            }
            return \Faoxima\Payments\Fulfillment\Settlement::fail($pdo, $order_id, $rxToken, 'checkout_denied:' . $rxGateCode, $__refundCk);
        }
        if (!in_array($rxGateAction, ['proceed', 'legacy'], true)) {
            return \Faoxima\Payments\Fulfillment\Settlement::abort($pdo, $order_id, $rxToken, 'checkout_gate_error:' . $rxGateCode, true);
        }
        $context = [
            'payment' => [
                'order_id' => $order_id,
                'report' => $Payment_report,
                'invoice_tag' => $steppay,
                'customer' => $Balance_id,
                'checkout' => $rxCk,
                'stock_expected' => $stockExpected,
            ],
            'fulfillment' => [
                'token' => $rxToken,
                'phase' => $rxPhase,
                'before' => $rxBeforeState,
                'target' => $rxTargetState,
            ],
            'provider' => [
                'database' => &$pdo,
                'panel' => &$ManagePanel,
                'commission_settings' => $commissionSettings,
            ],
            'presentation' => [
                'settings' => $setting,
                'language' => &$telegram->language,
                'templates' => &$telegram->templates,
                'keyboard' => &$keyboard,
                'renewal_keyboard' => &$telegram->renewalKeyboard,
                'request_user' => &$telegram->requestUser,
                'image' => $image,
                'price_display' => $format_price_cart,
                'payment_note' => $paymentNote,
                'receipt' => $receipt,
            ],
            'reporting' => [
                'administrators' => $admin_ids,
                'purchase' => $buyreport,
                'extension' => $otherservice,
                'general' => $otherreport,
                'error' => $errorreport,
                'affiliate' => $porsantreport,
            ],
        ];
        if ($steppay[0] == "getconfigafterpay") {
            return Purchase::purchase($context);
        }
        if ($steppay[0] == "getextenduser") {
            $context['fulfillment']['phase'] = $rxPhase === 'fresh' ? 'apply' : $rxPhase;
            try {
                return Renewal::renew($context);
            } catch (RuntimeException $error) {
                if ($error->getMessage() !== InventoryProvisioning::REVIEW_REQUIRED) {
                    throw $error;
                }
                return \Faoxima\Payments\Fulfillment\Settlement::manualReview($pdo, $order_id, $rxToken, InventoryProvisioning::REVIEW_REQUIRED);
            }
        }
        if ($steppay[0] == "getextravolumeuser") {
            return ServiceExtensions::addVolume($context);
        }
        if ($steppay[0] == "getextratimeuser") {
            return ServiceExtensions::addTime($context);
        }
        return WalletTopUp::topUp($context);
    }
}
