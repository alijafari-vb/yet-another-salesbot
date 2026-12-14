<?php

namespace Faoxima\Orders\Checkout;

use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use PDO;
use Throwable;
use RuntimeException;

final class Settlement
{
    public static function findForReport($runtimePdo, array $report): ?array
    {
        if (!($runtimePdo instanceof PDO) || !self::isServicePayment($report) || !Schema::ensureSchema($runtimePdo)) {
            return null;
        }
        try {
            return self::lookupForReport($runtimePdo, $report);
        } catch (Throwable $e) {
            Checkout::log('CHECKOUT_FIND_FAILED', $e->getMessage(), ['id_order' => $report['id_order'] ?? '']);
            return null;
        }
    }

    private static function isServicePayment(array $report): bool
    {
        [$operation] = Checkout::keyParts((string) ($report['id_invoice'] ?? ''));
        return in_array($operation, Checkout::operations(), true);
    }

    private static function lookupForReport(PDO $pdo, array $report): ?array
    {
        $orderId = (string) ($report['id_order'] ?? '');
        $userId = (string) ($report['id_user'] ?? '');
        if ($orderId !== '') {
            $stmt = $pdo->prepare("SELECT * FROM checkout_order WHERE payment_order_id = ? AND id_user = ? ORDER BY id DESC LIMIT 1");
            if (!$stmt->execute([$orderId, $userId])) {
                throw new RuntimeException('checkout_payment_lookup_failed');
            }
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row !== false) {
                return $row;
            }
        }
        $stmt = $pdo->prepare("SELECT * FROM checkout_order WHERE id_user = ? AND op_key = ? AND status IN ('awaiting_payment', 'confirmed', 'expired', 'cancelled', 'completed', 'failed', 'resolved_credit', 'awaiting_choice') ORDER BY (status = 'awaiting_payment') DESC, id DESC LIMIT 1");
        if (!$stmt->execute([$userId, (string) ($report['id_invoice'] ?? '')])) {
            throw new RuntimeException('checkout_operation_lookup_failed');
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public static function resolveWalletShortfall(PDO $pdo, array $ck, string $orderId, string $userId, int $paid, int $now, string $reason = 'wallet_insufficient'): array
    {
        self::releaseDiscount($pdo, $ck);
        \Faoxima\Wallet\Balance\Balances::incrementLocked($pdo, $userId, $paid);
        $after = $pdo->prepare("SELECT Balance FROM user WHERE id = ?");
        $after->execute([$userId]);
        $balanceAfter = (int) $after->fetchColumn();
        $pdo->prepare(
            "INSERT INTO wallet_ledger (id_user, direction, amount, balance_after, category, description, id_order, ref_table, ref_id, fulfillment_key) VALUES (?, 'credit', ?, ?, 'checkout_credit', ?, ?, 'checkout_order', ?, ?)"
        )->execute([$userId, $paid, $balanceAfter, ($reason === 'discount_unavailable' ? 'اعتبار پرداخت تأییدشده - کد تخفیف دیگر قابل استفاده نیست' : 'اعتبار پرداخت تأییدشده - موجودی کیف پول برای تکمیل خرید کافی نبود'), $orderId, (string) $ck['checkout_id'], 'ckcredit:' . $orderId]);
        $pdo->prepare(
            "UPDATE checkout_order SET status = 'resolved_credit', resolution = 'wallet_credit', wallet_state = 'none', settle_order_id = ?, payment_order_id = ?, fulfillment_state = 'credited', updated_at = ? WHERE checkout_id = ?"
        )->execute([$orderId, $orderId, $now, $ck['checkout_id']]);
        $pdo->prepare(
            "UPDATE payment_fulfillment SET state = 'completed', result_state = ?, lease_expires_at = NULL, completed_at = ?, updated_at = ? WHERE id_order = ?"
        )->execute([json_encode(['resolved' => 'wallet_credit', 'credited' => $paid, 'balance_after' => $balanceAfter]), $now, $now, $orderId]);
        $paidRow = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'paid', direct_payment_done = 1 WHERE id_order = ? AND COALESCE(direct_payment_done, 0) = 0");
        $paidRow->execute([$orderId]);
        if ($paidRow->rowCount() < 1) {
            throw new RuntimeException('checkout_credit_finalize_failed');
        }
        $ck['status'] = 'resolved_credit';
        return ['action' => 'resolved_credit', 'checkout' => $ck, 'code' => $reason, 'credited' => $paid];
    }

    public static function gateFulfillment($runtimePdo, array $report, string $token, array $attempt = []): array
    {
        $pdo = $runtimePdo;
        if (!self::isServicePayment($report)) {
            return ['action' => 'legacy', 'checkout' => null, 'code' => 'legacy'];
        }
        if (!($pdo instanceof PDO)) {
            return ['action' => 'error', 'checkout' => null, 'code' => 'checkout_schema_unavailable'];
        }
        $orderId = (string) ($report['id_order'] ?? '');
        $userId = (string) ($report['id_user'] ?? '');
        if ($orderId === '' || $userId === '') {
            return ['action' => 'error', 'checkout' => null, 'code' => 'checkout_identity_unavailable'];
        }
        $ck0 = null;
        $stage = null;
        try {
            [$operation] = Checkout::keyParts((string) $report['id_invoice']);
            if ($operation === 'getextenduser') {
                $ck0 = self::readExistingCheckout($pdo, $report);
                $stage = self::paidRenewalContext($pdo, $report, $attempt, $ck0);
            }
            $schemaReady = $stage === null ? Schema::ensureSchema($pdo)
                : Store::tx($pdo, static fn (PDO $pdo): bool => Schema::ensureSchema($pdo));
            if (!$schemaReady) {
                return ['action' => 'error', 'checkout' => null, 'code' => 'checkout_schema_unavailable'];
            }
            if ($stage === null || $ck0 === null) {
                $ck0 = self::lookupForReport($pdo, $report);
            }
            if ($ck0 === null) {
                return ['action' => 'legacy', 'checkout' => null, 'code' => 'legacy'];
            }
            if ($stage === null && !$pdo->inTransaction() && !\Faoxima\Payments\Fulfillment\Schema::ensureSchema($pdo)) {
                return ['action' => 'error', 'checkout' => $ck0, 'code' => 'fulfillment_schema_unavailable'];
            }
            if ($stage === null) {
                $out = self::settleCheckout($pdo, $ck0, $report, $token, null);
            } else {
                if (!self::checkoutMatchesRenewal($ck0, $stage['invoice'], $report)) {
                    return ['action' => 'review', 'checkout' => $ck0, 'code' => 'rebecca_checkout_funding_changed'];
                }
                $claim = $stage['claim'];
                try {
                    [$invoice, $lease] = $claim->acquireInvoiceWriter($stage['invoice']);
                } catch (RuntimeException $error) {
                    if ($error->getMessage() === 'rebecca_claim_service_busy') {
                        return ['action' => 'busy', 'checkout' => $ck0, 'code' => 'rebecca_checkout_service_busy'];
                    }
                    throw $error;
                }
                try {
                    if (!empty($invoice['source_panel_code']) || SubscriptionInvoice::hasOpenTransfer($pdo, $invoice['id_invoice'])) {
                        return ['action' => 'review', 'checkout' => $ck0, 'code' => 'rebecca_checkout_original_service_unavailable'];
                    }
                    $proof = $claim->invoiceEvidence($invoice);
                    $stage['invoice'] = $invoice;
                    $stage['proof'] = $proof;
                    $stage['lease'] = $lease;
                    $stage['fresh_observation'] = false;
                    $record = Store::fetch($pdo, $orderId);
                    if (!self::resumedCheckout($ck0, $orderId) && self::freshRenewalRecord($record)
                        && ($record['processing_token'] ?? null) === $token
                        && SubscriptionInvoice::stagedPending($pdo, $invoice) === null && !self::hasPriorRenewal($pdo, $orderId)) {
                        $claim->invoiceUser($invoice);
                        $stage['fresh_observation'] = true;
                    }
                    $out = self::settleCheckout($pdo, $ck0, $report, $token, $stage);
                } finally {
                    $claim->releaseInvoiceWriter($invoice, $lease);
                }
            }
        } catch (Throwable $e) {
            \Faoxima\Orders\Checkout\Checkout::log('CHECKOUT_GATE_FAILED', $e->getMessage(), ['id_order' => $orderId]);
            $review = $stage !== null || $e instanceof \InvalidArgumentException;
            return ['action' => $review ? 'review' : 'error', 'checkout' => $ck0,
                'code' => $review ? 'rebecca_checkout_unverified' : 'error'];
        }
        \Faoxima\Orders\Checkout\Checkout::clearUserCache($userId);
        \Faoxima\Payments\Fulfillment\Store::clearCache(['Payment_report', 'user']);
        return $out;
    }

    public static function allowsLegacyLateCredit(PDO $pdo, array $report, array $attempt): bool
    {
        [$operation] = Checkout::keyParts((string) $report['id_invoice']);
        if ($operation !== 'getextenduser') {
            return true;
        }
        try {
            return self::paidRenewalContext($pdo, $report, $attempt, self::readExistingCheckout($pdo, $report)) === null;
        } catch (Throwable) {
            return false;
        }
    }

    private static function readExistingCheckout(PDO $pdo, array $report): ?array
    {
        try {
            return self::lookupForReport($pdo, $report);
        } catch (\PDOException $error) {
            if ($error->getCode() === '42S02') {
                return null;
            }
            throw $error;
        }
    }

    private static function paidRenewalContext(PDO $pdo, array $report, array $attempt, ?array $checkout): ?array
    {
        [, $key] = Checkout::keyParts((string) $report['id_invoice']);
        [$username, $quoteId] = array_pad(explode('%', $key, 2), 2, '');
        $actor = (string) $report['id_user'];
        $proof = Claims::decode($attempt['target_state'] ?? null) ?? [];
        $before = Claims::decode($attempt['before_state'] ?? null) ?? [];
        $typed = isset($proof['_rebecca']) || isset($proof['_rebecca_provider_id']) || isset($before['_rebecca']);
        $quote = null;
        try {
            $read = $pdo->prepare("SELECT * FROM service_other WHERE BINARY id_user=? AND username=? AND BINARY username=? AND type='extend_user'
                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(value),value,NULL),'$.id_order'))=? LIMIT 2");
            $read->execute([$actor, $username, $username, $quoteId]);
            $quotes = $read->fetchAll(PDO::FETCH_ASSOC);
            $quote = count($quotes) === 1 ? $quotes[0] : null;
        } catch (\PDOException $error) {
            if ($typed || $error->getCode() !== '42S02') {
                throw $error;
            }
        }
        $value = Claims::decode($quote['value'] ?? null) ?? [];
        $reference = Checkout::meta($checkout);
        $invoiceIds = array_values(array_unique(array_filter([
            (string) ($value['invoice_id'] ?? ''), (string) ($reference['invoice_id'] ?? ''),
            (string) ($proof['_rebecca']['invoice'] ?? ''),
        ], static fn (string $id): bool => $id !== '')));
        if ($invoiceIds !== []) {
            $marks = implode(',', array_fill(0, count($invoiceIds), '?'));
            $read = $pdo->prepare("SELECT * FROM invoice WHERE id_invoice IN ($marks) AND BINARY id_invoice IN ($marks)");
            $read->execute([...$invoiceIds, ...$invoiceIds]);
        } else {
            $read = $pdo->prepare("SELECT * FROM invoice WHERE username=? AND BINARY username=?
                ORDER BY EXISTS (SELECT 1 FROM marzban_panel WHERE BINARY name_panel=BINARY invoice.Service_location
                    AND type='rebecca') DESC LIMIT 2");
            $read->execute([$username, $username]);
        }
        $rows = $read->fetchAll(PDO::FETCH_ASSOC);
        $invoice = $rows[0] ?? null;
        $claim = null;
        foreach ($rows as $row) {
            $claim = RebeccaAccountClaims::forInvoice($pdo, $row);
            if ($claim !== null) {
                $invoice = $row;
                break;
            }
        }
        if ($claim === null && !$typed) {
            return null;
        }
        if ($claim === null || count($rows) !== 1 || count($invoiceIds) > 1 || $quote === null || $quoteId === ''
            || (string) ($value['invoice_id'] ?? '') !== $invoice['id_invoice'] || $invoice['username'] !== $username
            || (string) $invoice['id_user'] !== $actor || !in_array($quote['status'], ['unpaid','pending'], true)
            || SubscriptionInvoice::sharesPanelAccount($pdo, $invoice)) {
            throw new \InvalidArgumentException('rebecca_checkout_renewal_identity_missing');
        }
        return ['claim' => $claim, 'invoice' => $invoice, 'quote' => $quote, 'quote_id' => $quoteId];
    }

    private static function resumedCheckout(array $checkout, string $order): bool
    {
        return (string) ($checkout['settle_order_id'] ?? '') === $order
            && in_array($checkout['status'], ['awaiting_payment','confirmed','expired'], true);
    }

    private static function freshRenewalRecord(?array $record): bool
    {
        return $record !== null && $record['state'] === 'claimed' && (int) $record['lease_expires_at'] > time()
            && $record['operation_type'] === 'getextenduser' && $record['before_state'] === null && $record['target_state'] === null;
    }

    private static function hasPriorRenewal(PDO $pdo, string $order): bool
    {
        foreach ([
            "SELECT 1 FROM renewal_operation WHERE source='payment' AND ref=? AND BINARY ref=? LIMIT 1",
            'SELECT 1 FROM queued_renewal WHERE payment_ref=? AND BINARY payment_ref=? LIMIT 1',
        ] as $sql) {
            $read = $pdo->prepare($sql);
            $read->execute([$order, $order]);
            if ($read->fetchColumn() !== false) {
                return true;
            }
        }
        return false;
    }

    private static function sameRenewalFunding(PDO $pdo, array $original, array $payment, array $record, array $checkout, array $stage): bool
    {
        $invoice = $stage['invoice'];
        $actor = (string) $invoice['id_user'];
        $id = (string) $payment['id_order'];
        if ((string) $payment['id'] !== (string) $original['id'] || $id !== (string) $original['id_order']
            || (string) $payment['id_user'] !== $actor || $payment['id_invoice'] !== $original['id_invoice']
            || (string) $payment['price'] !== (string) $original['price'] || $record['id_order'] !== $id
            || !in_array($payment['payment_Status'], ['processing','reconciling'], true)
            || (int) $record['lease_expires_at'] <= time() || $record['operation_type'] !== 'getextenduser'
            || (isset($record['payment_report_id']) && (string) $record['payment_report_id'] !== (string) $payment['id'])
            || !self::checkoutMatchesRenewal($checkout, $invoice, $payment)) {
            return false;
        }
        $quote = $stage['quote'];
        $read = $pdo->prepare("SELECT id,value,status,price FROM service_other WHERE BINARY id_user=? AND username=? AND BINARY username=? AND type='extend_user'
            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(value),value,NULL),'$.id_order'))=? LIMIT 2 FOR UPDATE");
        $read->execute([$actor, $invoice['username'], $invoice['username'], $stage['quote_id']]);
        $rows = $read->fetchAll(PDO::FETCH_ASSOC);
        return count($rows) === 1 && (string) $rows[0]['id'] === (string) $quote['id']
            && $rows[0]['status'] === $quote['status'] && $rows[0]['value'] === $quote['value']
            && (string) $rows[0]['price'] === (string) $quote['price'];
    }

    private static function checkoutMatchesRenewal(array $checkout, array $invoice, array $payment): bool
    {
        $meta = Checkout::meta($checkout);
        return $checkout['operation'] === 'getextenduser' && $checkout['op_key'] === $payment['id_invoice']
            && $checkout['id_user'] === (string) $invoice['id_user'] && ($meta['invoice_id'] ?? null) === $invoice['id_invoice']
            && ($meta['invoice_panel'] ?? null) === $invoice['Service_location']
            && in_array((string) ($checkout['payment_order_id'] ?? ''), ['', (string) $payment['id_order']], true);
    }

    private static function settleCheckout(PDO $pdo, array $checkout, array $report, string $token, ?array $stage): array
    {
        $orderId = (string) $report['id_order'];
        $userId = (string) $report['id_user'];
        return Checkout::tx($pdo, static function (PDO $pdo) use ($checkout, $report, $orderId, $userId, $token, $stage) {
            $now = time();
            $payment = \Faoxima\Payments\Fulfillment\Store::lockPayment($pdo, $orderId);
            if ($payment === null) {
                return ['action' => 'error', 'checkout' => $checkout, 'code' => 'payment_missing'];
            }
            if ((int) ($payment['direct_payment_done'] ?? 0) === 1) {
                return ['action' => 'deny', 'checkout' => $checkout, 'code' => 'already_done', 'terminal' => true];
            }
            $record = \Faoxima\Payments\Fulfillment\Store::lockRecord($pdo, $orderId);
            if ($record === null || !hash_equals((string) ($record['processing_token'] ?? ''), $token)
                || !in_array((string) $record['state'], ['claimed', 'applying', 'reconciling'], true)) {
                return ['action' => 'error', 'checkout' => $checkout, 'code' => 'not_owner'];
            }
            $ck = Checkout::lock($pdo, (string) $checkout['checkout_id'], $userId);
            if ($ck === null) {
                return ['action' => 'error', 'checkout' => $checkout, 'code' => 'checkout_missing'];
            }
            if ($stage !== null && !self::sameRenewalFunding($pdo, $report, $payment, $record, $ck, $stage)) {
                return ['action' => 'review', 'checkout' => $ck, 'code' => 'rebecca_checkout_funding_changed'];
            }
            if ($stage !== null) {
                $stage['claim']->requireInvoiceWriter($stage['invoice'], $stage['lease'], $stage['proof']);
            }
            $paid = (int) round((float) ($payment['price'] ?? 0));
            $wallet = (int) $ck['wallet_amount'];
            $status = (string) $ck['status'];
            $owner = (string) ($ck['settle_order_id'] ?? '');
            if (self::resumedCheckout($ck, $orderId)) {
                return ['action' => 'proceed', 'checkout' => $ck, 'code' => 'resumed'];
            }
            if ($stage !== null && (!$stage['fresh_observation'] || !self::freshRenewalRecord($record)
                || SubscriptionInvoice::stagedPending($pdo, $stage['invoice']) !== null || self::hasPriorRenewal($pdo, $orderId))) {
                return ['action' => 'review', 'checkout' => $ck, 'code' => 'rebecca_checkout_prior_effect_unresolved'];
            }
            $deny = static function (string $code) use ($pdo, $ck, $payment, $orderId, $token, $stage): array {
                if ($stage === null) {
                    return ['action' => 'deny', 'checkout' => $ck, 'code' => $code];
                }
                $refund = self::refundUnsecured($pdo, $payment, 'بازگشت وجه - سفارش دیگر قابل تکمیل نیست (' . $code . ')');
                $update = $pdo->prepare("UPDATE payment_fulfillment SET state='failed',last_error=?,lease_expires_at=NULL,updated_at=?
                    WHERE BINARY id_order=? AND BINARY processing_token=? AND state='claimed'");
                $update->execute(['checkout_denied:' . $code, time(), $orderId, $token]);
                if ($update->rowCount() !== 1) {
                    throw new RuntimeException('rebecca_checkout_refund_claim_changed');
                }
                return ['action' => 'denied_refund', 'checkout' => $ck, 'code' => $code, 'refund' => $refund];
            };
            if (in_array($status, ['completed', 'resolved_credit'], true) || $owner !== '') {
                return $deny('already_settled');
            }
            if (in_array($status, ['cancelled', 'failed'], true)) {
                return $deny($status);
            }
            if ($paid + 1 < (int) $ck['external_amount']) {
                return $deny('amount_mismatch');
            }
            if (!self::reserveDiscount($pdo, $ck)) {
                if ($paid <= 0) {
                    return $deny('discount_unavailable');
                }
                return self::resolveWalletShortfall($pdo, $ck, $orderId, $userId, $paid, $now, 'discount_unavailable');
            }
            if ($wallet > 0) {
                $lockStmt = $pdo->prepare("SELECT Balance FROM user WHERE id = ? FOR UPDATE");
                $lockStmt->execute([$userId]);
                $balance = $lockStmt->fetchColumn();
                if ($balance === false) {
                    return ['action' => 'error', 'checkout' => $ck, 'code' => 'user_missing'];
                }
                if ((int) $balance < $wallet) {
                    if ($paid <= 0) {
                        return $deny('amount_mismatch');
                    }
                    return self::resolveWalletShortfall($pdo, $ck, $orderId, $userId, $paid, $now);
                }
                $pdo->prepare("UPDATE user SET Balance = Balance - ? WHERE id = ? AND Balance >= ?")->execute([$wallet, $userId, $wallet]);
                $after = $pdo->prepare("SELECT Balance FROM user WHERE id = ?");
                $after->execute([$userId]);
                $balanceAfter = (int) $after->fetchColumn();
                $pdo->prepare(
                    "INSERT INTO wallet_ledger (id_user, direction, amount, balance_after, category, description, id_order, ref_table, ref_id, fulfillment_key) VALUES (?, 'debit', ?, ?, 'checkout', ?, ?, 'checkout_order', ?, ?)"
                )->execute([$userId, $wallet, $balanceAfter, 'سهم کیف پول از پرداخت ترکیبی سرویس', $orderId, (string) $ck['checkout_id'], 'ckwallet:' . (string) $ck['checkout_id']]);
            }
            $pdo->prepare(
                "UPDATE checkout_order SET status = 'awaiting_payment', wallet_state = ?, settle_order_id = ?, payment_order_id = ?, fulfillment_state = 'processing', updated_at = ? WHERE checkout_id = ?"
            )->execute([$wallet > 0 ? 'debited' : 'none', $orderId, $orderId, $now, $ck['checkout_id']]);
            return ['action' => 'proceed', 'checkout' => $ck, 'code' => 'settled'];
        });
    }

    public static function settlementStatements(?array $ck, string $orderId, $userId, int $legacyAmount = 0, string $description = 'پرداخت ترکیبی سرویس'): array
    {
        $userId = (string) $userId;
        if ($ck === null) {
            if ($legacyAmount === -1) {
                return [["UPDATE user SET Balance = 0 WHERE id = ?", [$userId]]];
            }
            if ($legacyAmount <= 0) {
                return [];
            }
            return [["UPDATE user SET Balance = GREATEST(Balance - ?, 0) WHERE id = ?", [$legacyAmount, $userId]]];
        }
        return [[
            "UPDATE checkout_order SET status = 'completed', resolution = 'service', fulfillment_state = 'completed', payment_order_id = ?, updated_at = ? WHERE checkout_id = ? AND settle_order_id = ?",
            [$orderId, time(), (string) $ck['checkout_id'], $orderId],
        ]];
    }

    public static function reserveDiscount(PDO $pdo, array $checkout): bool
    {
        $code = trim((string) (Checkout::meta($checkout)['discount_code'] ?? ''));
        if ($code === '') {
            return true;
        }
        $result = \Faoxima\Orders\Discounts\SellDiscounts::discountMarkUsedAtomic(
            $pdo, $code, (string) $checkout['id_user'], 'sell', 'checkout:' . $checkout['checkout_id']
        );
        if (in_array($result['reason'] ?? '', ['db_error', 'db_unavailable'], true)) {
            throw new RuntimeException('discount_reservation_unavailable');
        }
        return !empty($result['ok']);
    }

    public static function releaseDiscount(PDO $pdo, array $checkout): void
    {
        $code = trim((string) (Checkout::meta($checkout)['discount_code'] ?? ''));
        if ($code !== '' && !\Faoxima\Orders\Discounts\SellDiscounts::releaseWalletDiscount(
            $pdo, $code, ['id' => $checkout['id_user']], 'checkout:' . $checkout['checkout_id']
        )) {
            throw new RuntimeException('discount_release_unavailable');
        }
    }

    public static function recordDiscount(PDO $pdo, string $owner, string $orderId, string $code, ?array $checkout = null): void
    {
        if ($code === '') {
            return;
        }
        try {
            if (!empty(Checkout::meta($checkout)['discount_code'])) {
                $reserved = $pdo->prepare("SELECT 1 FROM Giftcodeconsumed WHERE id_user = ? AND code = ?
                    AND kind = 'sell' AND related_order = ? AND released = 0 LIMIT 1");
                $reserved->execute([$owner, $code, 'checkout:' . $checkout['checkout_id']]);
                if ($reserved->fetchColumn() !== false) {
                    return;
                }
            }
        } catch (Throwable $error) {
            Checkout::log('CHECKOUT_DISCOUNT_READ_FAILED', $error->getMessage(), ['id_order' => $orderId]);
            return;
        }
        $result = \Faoxima\Orders\Discounts\SellDiscounts::discountMarkUsedAtomic($pdo, $code, $owner, 'sell', $orderId);
        if (empty($result['ok'])) {
            Checkout::log('CHECKOUT_DISCOUNT_RECORD_FAILED', (string) ($result['reason'] ?? 'unknown'), ['id_order' => $orderId]);
        }
    }

    public static function releaseForReport($runtimePdo, $report, string $newStatus = 'cancelled', string $reason = 'payment_closed', bool $force = false): string
    {
        $pdo = $runtimePdo;
        if (!is_array($report) || !($pdo instanceof PDO)) {
            return 'noop';
        }
        $ck = self::findForReport($runtimePdo, $report);
        if ($ck === null) {
            return 'noop';
        }
        try {
            return \Faoxima\Orders\Checkout\Checkout::tx($runtimePdo, function (PDO $pdo) use ($ck, $report, $newStatus, $reason) {
                $ck = \Faoxima\Orders\Checkout\Checkout::lock($pdo, (string) $ck['checkout_id'], null);
                if ($ck === null || in_array((string) $ck['status'], ['completed', 'resolved_credit'], true) || (string) ($ck['settle_order_id'] ?? '') !== '') {
                    return 'noop';
                }
                $orderId = (string) ($report['id_order'] ?? '');
                $live = "'" . implode("','", \Faoxima\Orders\Checkout\Checkout::livePaymentStatuses()) . "'";
                $others = $pdo->prepare("SELECT COUNT(*) FROM Payment_report WHERE id_user = ? AND id_invoice = ? AND id_order <> ? AND payment_Status IN ($live)");
                $others->execute([(string) $ck['id_user'], (string) $ck['op_key'], $orderId]);
                if ((int) $others->fetchColumn() > 0) {
                    return 'still_live';
                }
                $own = $pdo->prepare("SELECT payment_Status FROM Payment_report WHERE id_order = ? LIMIT 1");
                $own->execute([$orderId]);
                if (in_array((string) $own->fetchColumn(), array_merge(\Faoxima\Orders\Checkout\Checkout::fulfillingPaymentStatuses(), ['paid']), true)) {
                    return 'in_fulfillment';
                }
                self::releaseDiscount($pdo, $ck);
                if (!in_array((string) $ck['status'], ['cancelled', 'expired', 'failed'], true)) {
                    $pdo->prepare("UPDATE checkout_order SET status = ?, fulfillment_state = ?, updated_at = ? WHERE checkout_id = ?")
                        ->execute([$newStatus, $reason, time(), $ck['checkout_id']]);
                }
                return 'released';
            });
        } catch (Throwable $e) {
            \Faoxima\Orders\Checkout\Checkout::log('CHECKOUT_RELEASE_FAILED', $e->getMessage(), ['id_order' => $report['id_order'] ?? '']);
            return 'error';
        }
    }

    public static function releaseForOrder($runtimePdo, string $orderId, string $newStatus = 'cancelled', string $reason = 'payment_closed', bool $force = false): string
    {
        $pdo = $runtimePdo;
        if ($orderId === '' || !($pdo instanceof PDO)) {
            return 'noop';
        }
        try {
            $stmt = $pdo->prepare("SELECT * FROM Payment_report WHERE id_order = ? LIMIT 1");
            $stmt->execute([$orderId]);
            $report = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return 'error';
        }
        return is_array($report) ? self::releaseForReport($runtimePdo, $report, $newStatus, $reason) : 'noop';
    }

    public static function releaseFailedFulfillment($runtimePdo, string $orderId, string $reason): string
    {
        $pdo = $runtimePdo;
        if ($orderId === '' || !($pdo instanceof PDO) || !\Faoxima\Orders\Checkout\Schema::ensureSchema($runtimePdo)) {
            return 'noop';
        }
        try {
            $out = \Faoxima\Orders\Checkout\Checkout::tx($runtimePdo, function (PDO $pdo) use ($orderId, $reason) {
                $stmt = $pdo->prepare("SELECT * FROM checkout_order WHERE settle_order_id = ? ORDER BY id DESC LIMIT 1 FOR UPDATE");
                $stmt->execute([$orderId]);
                $ck = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($ck === false || in_array((string) $ck['status'], ['completed', 'resolved_credit', 'failed'], true)) {
                    return 'noop';
                }
                $wallet = (int) $ck['wallet_amount'];
                $restored = false;
                if ((string) $ck['wallet_state'] === 'debited' && $wallet > 0) {
                    $userId = (string) $ck['id_user'];
                    $pdo->prepare("SELECT Balance FROM user WHERE id = ? FOR UPDATE")->execute([$userId]);
                    \Faoxima\Wallet\Balance\Balances::incrementLocked($pdo, $userId, $wallet);
                    $after = $pdo->prepare("SELECT Balance FROM user WHERE id = ?");
                    $after->execute([$userId]);
                    $pdo->prepare(
                        "INSERT INTO wallet_ledger (id_user, direction, amount, balance_after, category, description, id_order, ref_table, ref_id, fulfillment_key) VALUES (?, 'credit', ?, ?, 'refund', ?, ?, 'checkout_order', ?, ?)"
                    )->execute([$userId, $wallet, (int) $after->fetchColumn(), 'بازگشت سهم کیف پول - خرید تکمیل نشد', $orderId, (string) $ck['checkout_id'], 'ckwalletrefund:' . (string) $ck['checkout_id']]);
                    $restored = true;
                }
                self::releaseDiscount($pdo, $ck);
                $pdo->prepare("UPDATE checkout_order SET status = 'failed', wallet_state = ?, fulfillment_state = ?, updated_at = ? WHERE checkout_id = ?")
                    ->execute([$restored ? 'refunded' : (string) $ck['wallet_state'], substr($reason, 0, 20), time(), $ck['checkout_id']]);
                return $restored ? 'wallet_restored' : 'failed';
            });
        } catch (Throwable $e) {
            \Faoxima\Orders\Checkout\Checkout::log('CHECKOUT_FAILURE_RELEASE_FAILED', $e->getMessage(), ['id_order' => $orderId]);
            return 'error';
        }
        if (is_callable([\Faoxima\Payments\Fulfillment\Store::class, 'clearCache'])) {
            \Faoxima\Payments\Fulfillment\Store::clearCache(['user']);
        }
        return $out;
    }

    public static function refundUnsecured($runtimePdo, array $report, string $description): string
    {
        if (!is_callable([\Faoxima\Payments\Settlement\Refunds::class, 'paymentOnce'])) {
            return 'failed';
        }
        return \Faoxima\Payments\Settlement\Refunds::paymentOnce($runtimePdo, (string) $report['id_order'], (string) $report['id_user'], $report['price'], $description, null);
    }
}
