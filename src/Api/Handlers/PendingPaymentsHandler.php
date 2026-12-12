<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use Throwable;

final class PendingPaymentsHandler extends \Faoxima\Api\Handlers\BaseHandler
{
    private const MAX_AGE_SEC = 86400;

    public function handle(): void
    {
        $this->requireMethod('GET');

        $userId = (string)($this->user['id'] ?? '');
        if ($userId === '') {
            \Faoxima\Api\Runtime\Response::ok(['pending' => []]);
        }

        $trackingSql = "'processing','reconciling','manual_review'";
        $hasFulfillment = \Faoxima\Core\Database\Db::rxTableColumnPresent(
            \Faoxima\Api\Runtime\Db::pdo(), 'payment_fulfillment', 'state'
        );
        $flowMatch = "SELECT 1 FROM payment_fulfillment flow WHERE flow.id_order = Payment_report.id_order";
        $fulfillment = $hasFulfillment ? "OR EXISTS ($flowMatch AND flow.state IN ('claimed','applying','reconciling','manual_review'))" : '';
        $manualReview = $hasFulfillment ? "OR EXISTS ($flowMatch AND flow.state = 'manual_review')" : '';

        try {
            $rows = \Faoxima\Api\Runtime\Db::fetchAll(
                "SELECT id, id_order, time, price, payment_Status, Payment_Method, source, tonpay_gateway_mode, atlaspay_gateway_mode,
                        dec_not_confirmed, crypto_currency, crypto_tx_hash, tonpay_invoice_id, cubepay_payment_link, blupal_invoice_id, atlaspay_order_id,
                        rialit_token, rialit_status, rialit_created_at, rialit_payer_amount, rialit_payer_fee,
                        tetraminator_pay_id, tetraminator_status, tetraminator_created_at, tetraminator_payment_url, tetraminator_abandoned_at,
                        CASE WHEN payment_Status = 'manual_review' $manualReview THEN 'manual_review'
                             WHEN payment_Status IN ($trackingSql) $fulfillment THEN 'processing' END AS tracking_status
                   FROM Payment_report
                  WHERE id_user = :u
                    AND ((payment_Status IN ($trackingSql) $fulfillment)
                         OR (payment_Status IN ('Unpaid','waiting','AwaitingHash','pending','expire')
                         OR (Payment_Method = 'tonpay' AND tonpay_gateway_mode = 'custom'
                             AND payment_Status = 'cancelled' AND tonpay_remote_status = 'pending'))
                    AND (Payment_Method <> 'rialit' OR COALESCE(rialit_abandoned_at, 0) = 0)
                    AND (Payment_Method <> 'tetraminator' OR COALESCE(tetraminator_abandoned_at, 0) = 0)
                     AND Payment_Method IN ('plisio','nowpayment','digitaltron','arze digital offline','cart to cart','carttocart_pv','iranpay2','tonpay','rialit','tetraminator','cubepay','blupal','variza','abangateway','atlaspay'))

                  ORDER BY tracking_status IS NULL, id DESC
                  LIMIT 30",
                [':u' => $userId]
            );
        } catch (Throwable $e) {
            \Faoxima\Api\Runtime\Logger::userFacing('PendingPayments fetch failed', ['exception' => $e::class]);
            \Faoxima\Api\Runtime\Response::fail(503, 'دریافت فهرست پرداخت‌های در انتظار ممکن نشد. دوباره تلاش کنید.');
            return;
        }

        if ($rows === []) {
            \Faoxima\Api\Runtime\Response::ok(['pending' => []]);
        }

        $now = time();
        $sbvMap = [];
        if (method_exists(\Faoxima\Payments\Receipts\ReceiptRuntime::class, 'rx_sbv_has_schema') && \Faoxima\Payments\Receipts\Settings::hasSchema(\Faoxima\Api\Runtime\Db::pdo())) {
            $sbvIds = array_values(array_filter(array_map(static function ($r) {
                return (string) ($r['id_order'] ?? '');
            }, $rows)));
            if (!empty($sbvIds)) {
                try {
                    $sbvRows = \Faoxima\Api\Runtime\Db::fetchAll(
                        'SELECT id_order, expires_at, state FROM card_sms_payment WHERE id_order IN (' . implode(',', array_fill(0, count($sbvIds), '?')) . ')',
                        $sbvIds
                    );
                    foreach ((array) $sbvRows as $sr) {
                        $sbvMap[(string) $sr['id_order']] = $sr;
                    }
                } catch (Throwable $e) {
                    $sbvMap = [];
                }
            }
        }
        $sbvActive = method_exists(\Faoxima\Payments\Receipts\ReceiptRuntime::class, 'rx_sbv_active_payment') ? \Faoxima\Payments\Receipts\ReceiptOrders::activePayment(\Faoxima\Api\Runtime\Db::pdo(), $userId) : null;
        $pending = [];
        $labels = [];
        try {
            $txtRows = \Faoxima\Api\Runtime\Db::fetchAll("SELECT id_text, text FROM textbot");
            if (is_array($txtRows)) {
                foreach ($txtRows as $tr) {
                    if (isset($tr['id_text'])) {
                        $labels[$tr['id_text']] = trim((string)($tr['text'] ?? ''));
                    }
                }
            }
        } catch (Throwable $e) {}

        $resolveMethodLabel = static function (string $method) use ($labels): string {
            $m = strtolower(trim($method));
            switch ($m) {
                case 'cart to cart':
                case 'carttocart_pv':
                case 'carttocart':
                    return !empty($labels['carttocart']) ? $labels['carttocart'] : 'کارت‌به‌کارت';
                case 'iranpay2':
                    return !empty($labels['iranpay3']) ? $labels['iranpay3'] : 'ترونادو';
                case 'tonpay':
                    return !empty($labels['tonpay']) ? $labels['tonpay'] : 'تون‌پی';
                case 'rialit':
                    return !empty($labels['rialit']) ? $labels['rialit'] : '💚 ریالیت';
                case 'tetraminator':
                    return !empty($labels['tetraminator']) ? $labels['tetraminator'] : '💎 تترامیناتور';
                case 'cubepay':
                    return !empty($labels['cubepay']) ? $labels['cubepay'] : 'کیوب‌پی';
                case 'blupal':
                    return !empty($labels['blupal']) ? $labels['blupal'] : 'بلوپال';
                case 'variza':
                    return !empty($labels['variza']) ? $labels['variza'] : 'واریزا';
                case 'abangateway':
                    return !empty($labels['abangateway']) ? $labels['abangateway'] : 'آبان گیت وی';
                case 'atlaspay':
                    return !empty($labels['atlaspay']) ? $labels['atlaspay'] : 'اطلس‌پی';
                case 'zarinpal':
                    return !empty($labels['zarinpal']) ? $labels['zarinpal'] : 'زرین‌پال';
                case 'plisio':
                    return !empty($labels['textnowpayment']) ? $labels['textnowpayment'] : 'پرداخت ارزی (Plisio)';
                case 'nowpayment':
                    return !empty($labels['textsnowpayment']) ? $labels['textsnowpayment'] : 'NowPayments';
                case 'digitaltron':
                case 'arze digital offline':
                case 'crypto_offline':
                    return \Faoxima\Payments\Crypto\ManualCrypto::crypto_payment_label($labels['textnowpaymenttron'] ?? null);
                case 'star telegram':
                case 'startelegrams':
                    return !empty($labels['text_star_telegram']) ? $labels['text_star_telegram'] : 'Telegram Stars';
                case 'paymentnotverify':
                    return !empty($labels['textpaymentnotverify']) ? $labels['textpaymentnotverify'] : 'تایید پرداخت دستی';
                default:
                    return $method;
            }
        };

        foreach ($rows as $r) {
            $createdAt = $this->parseLegacyTime((string)($r['time'] ?? ''));
            $tracking = (string) ($r['tracking_status'] ?? '');
            if ($createdAt === null && !$tracking) continue;
            $createdAt ??= $now;
            $customCancelEligible = null;

            $method = (string)$r['Payment_Method'];
            $methodLc = strtolower($method);
            $hashVal = trim((string)($r['crypto_tx_hash'] ?? ''));
            $decVal = trim((string)($r['dec_not_confirmed'] ?? ''));

            if ($tracking) {
                $pending[] = [
                    'order_id' => (string) $r['id_order'],
                    'method' => $method,
                    'method_label' => $resolveMethodLabel($method),
                    'amount' => (int) $r['price'],
                    'status' => $tracking,
                    'created_at' => $createdAt,
                    'tracking_only' => true,
                    'read_only' => true,
                ];
                continue;
            }

            if ($methodLc === 'arze digital offline') {
                if ($hashVal === '') continue;
            } elseif (in_array($methodLc, ['cart to cart', 'carttocart_pv'], true)) {
                if ($decVal === '' && !isset($sbvMap[(string) $r['id_order']])) continue;
            } elseif ($methodLc === 'tonpay') {
                if (trim((string)($r['tonpay_invoice_id'] ?? '')) === '') continue;
            } elseif ($methodLc === 'tetraminator') {
                if (trim((string)($r['tetraminator_pay_id'] ?? '')) === '') continue;
            } elseif ($methodLc === 'cubepay') {
                if (trim((string)($r['cubepay_payment_link'] ?? '')) === '') continue;
            } elseif ($methodLc === 'blupal') {
                if (trim((string)($r['blupal_invoice_id'] ?? '')) === '') continue;
            } elseif ($methodLc === 'atlaspay') {
                if (trim((string)($r['atlaspay_order_id'] ?? '')) === '') continue;
            } elseif (in_array($methodLc, ['plisio', 'nowpayment', 'digitaltron', 'iranpay2', 'variza', 'abangateway'], true)) {
                if ($decVal === '') continue;
            }

            if ($createdAt + self::MAX_AGE_SEC < $now && !($methodLc === 'tonpay' && (string) ($r['payment_Status'] ?? '') !== 'expire' && method_exists(\Faoxima\Payments\Gateways\Tonpay\BotRuntime::class, 'tonpayCustomFetchReport') && \Faoxima\Payments\Gateways\Tonpay\PaymentOrders::fetchReport(\Faoxima\Api\Runtime\Db::pdo(), (string) $r['id_order']) !== null)) continue;

            $status = (string)($r['payment_Status'] ?? '');
            $windowSec = $this->methodWindow($method, false);
            $expiresAt = isset($sbvMap[(string) $r['id_order']]) ? (int) $sbvMap[(string) $r['id_order']]['expires_at'] : $createdAt + $windowSec;
            if ($methodLc === 'tonpay' && $status !== 'expire' && method_exists(\Faoxima\Payments\Gateways\Tonpay\BotRuntime::class, 'tonpayCustomFetchReport')) {
                $customRow = \Faoxima\Payments\Gateways\Tonpay\PaymentOrders::fetchReport(\Faoxima\Api\Runtime\Db::pdo(), (string) $r['id_order']);
                if ($customRow !== null) {
                    if (is_callable([\Faoxima\Payments\Gateways\Tonpay\PaymentOrders::class, 'buildState'])) {
                        $customCancelEligible = !empty(\Faoxima\Payments\Gateways\Tonpay\PaymentOrders::buildState($customRow)['can_cancel']);
                    }
                    if ((int) ($customRow['tonpay_review_deadline_at'] ?? 0) > 0) {
                        $expiresAt = (int) $customRow['tonpay_review_deadline_at'];
                    }
                    if ($customCancelEligible) {
                        $expiresAt = max($expiresAt, $now + 60);
                    }
                }
            }
            if ($methodLc === 'atlaspay' && method_exists(\Faoxima\Payments\Gateways\Atlaspay\BotRuntime::class, 'atlaspayCustomFetchReport')) {
                $atlasRow = \Faoxima\Payments\Gateways\Atlaspay\PaymentOrders::fetchReport(\Faoxima\Api\Runtime\Db::pdo(), (string) $r['id_order']);
                if ($atlasRow !== null) {
                    $atlasState = \Faoxima\Payments\Gateways\Atlaspay\PaymentOrders::buildState($atlasRow);
                    if ($atlasState['deadline_at'] > 0 && $atlasState['phase'] === 'awaiting_payment') {
                        $expiresAt = $atlasState['deadline_at'];
                    } elseif ($atlasState['open'] || in_array($atlasState['phase'], ['confirming', 'manual_review'], true)) {
                        $expiresAt = max($now + 60, $createdAt + 7200);
                    }
                }
            }
            $rialitLinkExpiresAt = 0;
            $rialitLinkAvailable = false;
            $rialitAwaitingResult = false;
            if ($methodLc === 'rialit') {
                if (in_array(strtolower((string) ($r['rialit_status'] ?? '')), ['expired','cancelled'], true)) continue;
                $rialitCreated = (int) ($r['rialit_created_at'] ?? 0);
                if ($rialitCreated <= 0) {
                    $rialitCreated = $createdAt;
                }
                $rialitLinkExpiresAt = $rialitCreated > 0 ? $rialitCreated + 1800 : 0;
                $expiresAt = $rialitLinkExpiresAt;
                $rialitRemote = strtolower(trim((string) ($r['rialit_status'] ?? '')));
                $rialitLinkAvailable = trim((string) ($r['rialit_token'] ?? '')) !== '' && $rialitLinkExpiresAt > 0 && $now < $rialitLinkExpiresAt && !in_array($rialitRemote, ['paid', 'expired', 'cancelled'], true);
                $rialitAwaitingResult = !$rialitLinkAvailable;
            }
            $tetraminatorLinkExpiresAt = 0;
            $tetraminatorLinkAvailable = false;
            $tetraminatorAwaitingResult = false;
            if ($methodLc === 'tetraminator') {
                $tetraminatorCreated = (int) ($r['tetraminator_created_at'] ?? 0);
                if ($tetraminatorCreated <= 0) {
                    $tetraminatorCreated = $createdAt;
                }
                $tetraminatorLinkExpiresAt = $tetraminatorCreated > 0 ? $tetraminatorCreated + TETRAMINATOR_LINK_TTL_SECONDS : 0;
                $expiresAt = $tetraminatorLinkExpiresAt;
                $tetraminatorLinkAvailable = in_array(strtolower($status), ['unpaid', 'pending', 'waiting'], true)
                    && trim((string) ($r['tetraminator_payment_url'] ?? '')) !== ''
                    && $tetraminatorLinkExpiresAt > 0 && $now < $tetraminatorLinkExpiresAt
                    && strtolower(trim((string) ($r['tetraminator_status'] ?? ''))) !== 'paid';
                $tetraminatorAwaitingResult = !$tetraminatorLinkAvailable;
            }
            if ($status !== 'expire' && $expiresAt < $now && $methodLc !== 'rialit' && $methodLc !== 'tetraminator') {
                continue;
            }

            $pending[] = [
                'order_id'      => (string)$r['id_order'],
                'method'        => $method,
                'method_label'  => $resolveMethodLabel($method),
                'amount'        => (int)$r['price'],
                'status'        => (string)$r['payment_Status'],
                'created_at'    => $createdAt,
                'expires_at'    => $expiresAt,
                'remaining_sec' => max(0, $expiresAt - $now),
                'currency_code' => trim((string)($r['crypto_currency'] ?? '')) ?: null,
                'read_only'     => !isset($sbvMap[(string) $r['id_order']]) && !PaymentStatusHandler::canContinueInMiniApp($r),
                'verify'        => isset($sbvMap[(string) $r['id_order']]),
                'rialit'        => $methodLc === 'rialit' ? [
                    'token' => trim((string)($r['rialit_token'] ?? '')),
                    'remote_status' => strtolower(trim((string)($r['rialit_status'] ?? ''))),
                    'link_available' => $rialitLinkAvailable,
                    'link_expires_at' => $rialitLinkExpiresAt,
                    'awaiting_result' => $rialitAwaitingResult,
                    'payer_amount' => (int)($r['rialit_payer_amount'] ?? 0),
                    'payer_fee' => (int)($r['rialit_payer_fee'] ?? 0),
                ] : null,
                'tetraminator'  => $methodLc === 'tetraminator' ? [
                    'pay_id' => trim((string)($r['tetraminator_pay_id'] ?? '')),
                    'remote_status' => strtolower(trim((string)($r['tetraminator_status'] ?? ''))),
                    'link_available' => $tetraminatorLinkAvailable,
                    'link_expires_at' => $tetraminatorLinkExpiresAt,
                    'awaiting_result' => $tetraminatorAwaitingResult,
                ] : null,
                'cancellable'   => isset($sbvMap[(string) $r['id_order']]) && $sbvActive !== null && (string) $sbvActive['id_order'] === (string) $r['id_order'] && !empty($sbvActive['cancellable']),
                'cancel_eligible' => $customCancelEligible,
                'resumable'     => isset($sbvMap[(string) $r['id_order']]) && $sbvActive !== null && (string) $sbvActive['id_order'] === (string) $r['id_order'] && !empty($sbvActive['resumable']),
            ];
            if (isset($sbvMap[(string) $r['id_order']]) && $sbvActive !== null && (string) $sbvActive['id_order'] === (string) $r['id_order']) {
                $pending[count($pending) - 1]['amount'] = (int) $sbvActive['payable_toman'];
            }
        }

        \Faoxima\Api\Runtime\Response::ok(['pending' => $pending]);
    }


    private function methodWindow(string $method, bool $iranian): int
    {
        if (strtolower($method) === 'cubepay') {
            return 3600;
        }
        if (strtolower($method) === 'variza') {
            return 3600;
        }
        if (strtolower($method) === 'atlaspay') {
            return 1200;
        }
        if (strtolower($method) === 'tonpay') {
            return 86400;
        }
        if (strtolower($method) === 'rialit') {
            return 1800;
        }
        if (strtolower($method) === 'tetraminator') {
            return TETRAMINATOR_LINK_TTL_SECONDS;
        }
        return 1800;
    }


    private function parseLegacyTime(string $raw): ?int
    {
        $raw = trim($raw);
        if ($raw === '') return null;
        if (ctype_digit($raw)) return (int)$raw;

        return \Faoxima\Services\Subscriptions\SubscriptionInvoice::paymentTime($raw);
    }
}
