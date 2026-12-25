<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use PDO;

/**
 * Owner period report reconciled against the checkout ledger.
 * Management sales, collections, final and estimated cost are kept apart.
 */
final class OwnerReport
{
    public const GROUPS = ['node' => 'زیرساخت', 'support' => 'پشتیبانی', 'fee' => 'کارمزد', 'other' => 'سایر هزینه‌ها'];
    private const STATUSES = ['all', 'problem', 'delivered', 'awaiting_payment', 'ready_for_delivery',
        'delivering', 'review_required', 'expired', 'pending', 'approved', 'rejected', 'active', 'disabled',
        'limited', 'on_hold', 'unknown'];

    public static function schema(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS checkout_owner_expense (
                tenant_id BIGINT UNSIGNED NOT NULL,
                reference VARBINARY(128) NOT NULL,
                group_key VARCHAR(16) NOT NULL,
                amount_toman BIGINT NOT NULL,
                note VARCHAR(300) CHARACTER SET utf8mb4 NOT NULL,
                actor VARBINARY(64) NOT NULL,
                recorded_at BIGINT UNSIGNED NOT NULL,
                reverses VARBINARY(128) NULL,
                PRIMARY KEY (tenant_id, reference),
                KEY owner_expense_period (tenant_id, recorded_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS checkout_owner_expense_review (
                tenant_id BIGINT UNSIGNED NOT NULL,
                request_id BINARY(16) NOT NULL,
                actor VARBINARY(64) NOT NULL,
                reference VARBINARY(128) NOT NULL,
                group_key VARCHAR(16) NOT NULL,
                amount_toman BIGINT UNSIGNED NOT NULL,
                note VARCHAR(300) CHARACTER SET utf8mb4 NOT NULL,
                token_hash BINARY(32) NOT NULL,
                expires_at BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (tenant_id, request_id),
                KEY owner_expense_review_expiry (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
    }

    public static function postExpense(PDO $db, int $seller, string $actor, string $reference, string $group,
        int $amount, string $note, int $now): string
    {
        if ($seller <= 0 || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $reference)
            || !isset(self::GROUPS[$group]) || $amount <= 0 || $amount > 1000000000
            || trim($note) === '' || mb_strlen(trim($note)) > 300 || $now <= 0) {
            throw new InvalidArgumentException('Invalid expense document');
        }
        $note = trim($note);
        $work = static function () use ($db, $seller, $actor, $reference, $group, $amount, $note, $now): string {
            $read = $db->prepare('SELECT group_key, amount_toman, note, actor FROM checkout_owner_expense
                WHERE tenant_id=? AND reference=?');
            $read->execute([$seller, $reference]);
            $previous = $read->fetch(PDO::FETCH_ASSOC);
            if ($previous !== false) {
                if ($previous['group_key'] !== $group || (int) $previous['amount_toman'] !== $amount
                    || $previous['note'] !== $note) {
                    throw new \DomainException('Conflicting expense reference');
                }
                return 'replayed';
            }
            $db->prepare('INSERT INTO checkout_owner_expense
                (tenant_id,reference,group_key,amount_toman,note,actor,recorded_at)
                VALUES (?,?,?,?,?,?,?)')
                ->execute([$seller, $reference, $group, $amount, $note, $actor, $now]);
            return 'recorded';
        };
        return $db->inTransaction() ? $work() : Store::tx($db, $work);
    }

    /** @return array{from:int,until:int,expenses:list<array<string,mixed>>,totals:array<string,int>} */
    public static function expenses(PDO $db, int $seller, int $from, int $until): array
    {
        $read = $db->prepare('SELECT reference,group_key,amount_toman,note,actor,recorded_at,reverses
            FROM checkout_owner_expense WHERE tenant_id=? AND recorded_at>=? AND recorded_at<?
            ORDER BY recorded_at DESC, reference DESC');
        $read->execute([$seller, $from, $until]);
        $rows = [];
        $totals = array_fill_keys(array_keys(self::GROUPS), 0);
        foreach ($read->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $amount = (int) $row['amount_toman'];
            if (isset($totals[$row['group_key']])) $totals[$row['group_key']] += $amount;
            $rows[] = ['reference' => (string) $row['reference'], 'group' => (string) $row['group_key'],
                'amountToman' => $amount, 'note' => (string) $row['note'], 'actor' => (string) $row['actor'],
                'recordedAt' => (int) $row['recorded_at'],
                'reverses' => $row['reverses'] === null ? null : (string) $row['reverses']];
        }
        return ['from' => $from, 'until' => $until, 'expenses' => $rows, 'totals' => $totals,
            'totalToman' => array_sum($totals)];
    }

    /** Shared owner orders tab. Status filters run before the display cap in the same way as the report. */
    public static function orderList(PDO $db, int $seller, string $status = 'all'): array
    {
        if ($seller <= 0 || !in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('Invalid order status');
        }
        return self::orders($db, $seller, 1, time() + 1, $status);
    }

    /** @return array<string,mixed> */
    public static function report(PDO $db, int $seller, int $from, int $until, ?string $status = null): array
    {
        if ($seller <= 0 || $from <= 0 || $until <= $from) throw new InvalidArgumentException('Invalid report range');
        $status = $status === null || $status === '' ? 'all' : $status;
        if (!in_array($status, self::STATUSES, true)) throw new InvalidArgumentException('Unknown report status');

        $retail = self::retailSales($db, $seller, $from, $until);
        $admin = self::adminSales($db, $seller, $from, $until);
        $refunds = self::refundTotals($db, $seller, $from, $until);

        $retailGross = 0;
        $retailNet = 0;
        $finalCost = 0;
        $estimatedCost = 0;
        $unknownCostInvoices = 0;
        $orderItems = [];
        $sharesBasis = [];

        foreach ($retail as $row) {
            $paidInPeriod = $row['paid_at'] !== null && (int) $row['paid_at'] >= $from && (int) $row['paid_at'] < $until;
            $gross = $paidInPeriod ? (int) $row['final_price'] : 0;
            $refund = (int) $row['refunded_period'];
            $net = $gross - $refund;
            $retailGross += $gross;
            $retailNet += $net;
            $cost = null;
            $kind = 'unknown';
            if (!$paidInPeriod) {
                // A refund-only period carries the refund and its wholesale reversal on the same document row.
                $cost = -(int) $row['wholesale_refunded_period'];
                $kind = 'final';
                $finalCost += $cost;
            } elseif ($row['hold_state'] === 'captured' && $row['hold_amount'] !== null) {
                $cost = (int) $row['hold_amount'] - (int) $row['wholesale_refunded_period'];
                $kind = 'final';
                $finalCost += $cost;
            } elseif ($row['draft_wholesale'] !== null) {
                $cost = (int) $row['draft_wholesale'];
                $kind = 'estimated';
                $estimatedCost += $cost;
            } else {
                $unknownCostInvoices++;
            }
            $order = ['invoice' => $row['invoice'], 'source' => 'retail', 'customer' => $row['customer_id'],
                'issuedAt' => (int) $row['issued_at'], 'paidAt' => $row['paid_at'] === null ? null : (int) $row['paid_at'],
                'paymentInPeriod' => $paidInPeriod,
                'grossToman' => $gross, 'refundToman' => $refund,
                'netToman' => $net, 'costToman' => $cost, 'costKind' => $kind,
                'delivery' => $row['delivery_state'], 'payment' => $row['payment_id']];
            $orderItems[] = $order;
            if ($net > 0) {
                $sharesBasis[] = ['key' => $row['invoice'], 'weight' => $net, 'source' => 'retail'];
            }
        }
        $adminSales = 0;
        $adminCost = 0;
        $adminFinalCost = 0;
        foreach ($admin as $row) {
            $adminSales += (int) $row['sale_toman'];
            $adminCost += (int) $row['cost_toman'];
            $adminFinalCost += (int) $row['cost_toman'];
            $orderItems[] = ['invoice' => $row['invoice'], 'source' => 'admin',
                'customer' => $row['customer_id'], 'issuedAt' => (int) $row['issued_at'],
                'paidAt' => (int) $row['delivered_at'], 'grossToman' => (int) $row['sale_toman'],
                'refundToman' => 0, 'netToman' => (int) $row['sale_toman'],
                'costToman' => (int) $row['cost_toman'], 'costKind' => 'final',
                'delivery' => $row['delivery_state'], 'payment' => null];
            $sharesBasis[] = ['key' => $row['invoice'], 'weight' => (int) $row['sale_toman'], 'source' => 'admin'];
        }
        $adminProfit = $adminSales - $adminCost;
        $finalCost += $adminFinalCost;
        $retailCost = $finalCost - $adminFinalCost;

        $expenses = self::expenses($db, $seller, $from, $until);
        $fees = $expenses['totals']['fee'];
        $otherExpenses = $expenses['totalToman'] - $fees;
        $expensesTotal = $expenses['totalToman'];

        $allocation = self::allocate($sharesBasis, $expensesTotal);
        $allocatedByKey = [];
        foreach ($allocation['shares'] as $share) $allocatedByKey[$share['key']] = $share['allocatedToman'];
        foreach ($orderItems as &$item) {
            $item['allocatedExpenseToman'] = $allocatedByKey[$item['invoice']] ?? 0;
        }
        unset($item);

        $totalSales = $retailNet + $adminSales;
        $totalCost = $retailCost + $adminCost + $estimatedCost;
        $margin = $totalSales - $totalCost;
        $contribution = $margin - $expensesTotal;

        $credit = SellerCredit::statement($db, $seller);
        $gaps = [];
        $gaps[] = 'مبلغ پیش از تخفیف در مدل فروشگاه ذخیره نمی‌شود؛ فروش ناخالص بر پایهٔ مبلغ نهایی فاکتور محاسبه شد.';
        if ($unknownCostInvoices > 0) {
            $gaps[] = self::digits((string) $unknownCostInvoices) . ' سفارش بهای تمام‌شدهٔ ثبت‌شده ندارد و در محاسبهٔ حاشیه لحاظ نشد.';
        }
        if ($estimatedCost > 0) {
            $gaps[] = 'بخشی از بهای مستقیم برآوردی است و با ثبت برداشت قطعی اعتبار جایگزین می‌شود.';
        }
        if ($expensesTotal > 0 && $allocation['unallocatedToman'] > 0) {
            $gaps[] = self::amount($allocation['unallocatedToman']) . ' تومان هزینه بدون فروش قابل تسهیم ماند.';
        }
        if ($credit === null) {
            $gaps[] = 'حساب اعتبار عمده برای این فروشگاه ثبت نشده است.';
        } elseif (!$credit['reconciled']) {
            $gaps[] = 'مانده و رزرو اعتبار عمده نیازمند تطبیق است.';
        }
        $gaps[] = 'ماندهٔ هدیه در دادهٔ کیف مشتری ذخیره نمی‌شود؛ به‌عنوان نامعلوم نمایش داده می‌شود.';

        $collections = self::collections($db, $seller, $from, $until);
        $wallets = self::wallets($db, $seller, $from, $until);
        if ($wallets['gapToman'] !== 0) {
            $gaps[] = 'اختلاف ' . self::amount(abs($wallets['gapToman'])) . ' تومان میان گردش و ماندهٔ کیف‌ها.';
        }
        $services = self::services($db, $seller, $status);
        $receipts = self::receipts($db, $seller, $from, $until, $status);
        $orders = self::orders($db, $seller, $from, $until, $status);
        if ($services['unknown'] > 0) {
            $gaps[] = self::digits((string) $services['unknown']) . ' سرویس بدون وضعیت مشاهده‌شده ثبت شده است.';
        }
        if ($receipts['truncated']) {
            $gaps[] = 'ریز رسیدها به ' . self::amount(count($receipts['items'])) . ' ردیف محدود است از مجموع '
                . self::amount($receipts['matchedCount']) . ' ردیف منطبق؛ جمع وضعیت‌ها کامل است.';
        }
        if ($orders['truncated']) {
            $gaps[] = 'ریز سفارش‌ها به ' . self::amount(count($orders['items'])) . ' ردیف محدود است از مجموع '
                . self::amount($orders['matchedCount']) . ' ردیف منطبق؛ جمع وضعیت‌ها کامل است.';
        }

        return [
            'sellerId' => $seller,
            'from' => $from,
            'until' => $until,
            'statusFilter' => $status,
            'unit' => 'whole_toman',
            'sales' => [
                'retailGrossToman' => $retailGross,
                'discountsToman' => null,
                'refundsToman' => $refunds['retail'],
                'wholesaleRefundsToman' => $refunds['wholesale'],
                'retailNetToman' => $retailNet,
                'retailOrders' => count($retail),
                'adminSalesToman' => $adminSales,
                'adminCostToman' => $adminCost,
                'adminProfitToman' => $adminProfit,
                'totalSalesToman' => $totalSales,
                'orderCount' => count($retail) + count($admin),
            ],
            'cost' => [
                'finalToman' => $finalCost,
                'retailFinalToman' => $retailCost,
                'adminFinalToman' => $adminCost,
                'estimatedToman' => $estimatedCost,
                'totalToman' => $totalCost,
                'unknownOrders' => $unknownCostInvoices,
            ],
            'marginToman' => $margin,
            'expenses' => [
                'byGroup' => $expenses['totals'],
                'feesToman' => $fees,
                'otherToman' => $otherExpenses,
                'totalToman' => $expensesTotal,
                'documents' => $expenses['expenses'],
            ],
            'contributionToman' => $contribution,
            'credit' => $credit,
            'collections' => $collections,
            'wallets' => $wallets,
            'services' => $services,
            'receipts' => $receipts,
            'orders' => $orders,
            'allocation' => $allocation,
            'orderItems' => $orderItems,
            'statusOptions' => self::STATUSES,
            'gaps' => $gaps,
        ];
    }

    private static function retailSales(PDO $db, int $seller, int $from, int $until): array
    {
        $read = $db->prepare("SELECT LOWER(HEX(i.id)) AS invoice, d.customer_id, d.final_price, d.wholesale_toman AS draft_wholesale,
            i.issued_at, p.received_at AS paid_at, p.payment_id, delivery.state AS delivery_state,
            h.state AS hold_state, h.amount_toman AS hold_amount,
            COALESCE((SELECT SUM(r.amount_toman) FROM checkout_seller_refund r
                WHERE r.tenant_id=d.tenant_id AND r.invoice_id=i.id AND r.recorded_at>=? AND r.recorded_at<?),0) AS refunded_period,
            COALESCE((SELECT SUM(r.wholesale_toman) FROM checkout_seller_refund r
                WHERE r.tenant_id=d.tenant_id AND r.invoice_id=i.id AND r.recorded_at>=? AND r.recorded_at<?),0) AS wholesale_refunded_period
            FROM checkout_seller_invoice i
            JOIN checkout_draft d ON d.id=i.draft_id
            JOIN checkout_seller_delivery delivery ON delivery.invoice_id=i.id
            LEFT JOIN checkout_seller_payment p ON p.invoice_id=i.id AND p.tenant_id=d.tenant_id
            LEFT JOIN checkout_seller_credit_hold h ON h.invoice_id=i.id AND h.tenant_id=d.tenant_id
            WHERE d.tenant_id=? AND (
                (p.received_at>=? AND p.received_at<?)
                OR EXISTS (SELECT 1 FROM checkout_seller_refund r
                    WHERE r.tenant_id=d.tenant_id AND r.invoice_id=i.id AND r.recorded_at>=? AND r.recorded_at<?)
            )
            ORDER BY COALESCE(p.received_at, i.issued_at), i.id");
        $read->execute([$from, $until, $from, $until, $seller, $from, $until, $from, $until]);
        return $read->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function adminSales(PDO $db, int $seller, int $from, int $until): array
    {
        $read = $db->prepare("SELECT LOWER(HEX(s.invoice_id)) AS invoice, d.customer_id, s.sale_toman, s.cost_toman,
            s.delivered_at, i.issued_at, delivery.state AS delivery_state
            FROM checkout_owner_sale s
            JOIN checkout_seller_invoice i ON i.id=s.invoice_id
            JOIN checkout_draft d ON d.id=i.draft_id AND d.tenant_id=s.tenant_id
            JOIN checkout_seller_delivery delivery ON delivery.invoice_id=i.id
            WHERE s.tenant_id=? AND s.delivered_at>=? AND s.delivered_at<?
            ORDER BY s.delivered_at, s.invoice_id");
        $read->execute([$seller, $from, $until]);
        return $read->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function refundTotals(PDO $db, int $seller, int $from, int $until): array
    {
        $read = $db->prepare('SELECT COALESCE(SUM(amount_toman),0) AS retail, COALESCE(SUM(wholesale_toman),0) AS wholesale,
            COUNT(*) AS count FROM checkout_seller_refund WHERE tenant_id=? AND recorded_at>=? AND recorded_at<?');
        $read->execute([$seller, $from, $until]);
        $row = $read->fetch(PDO::FETCH_ASSOC) ?: ['retail' => 0, 'wholesale' => 0, 'count' => 0];
        return ['retail' => (int) $row['retail'], 'wholesale' => (int) $row['wholesale'], 'count' => (int) $row['count']];
    }

    private static function collections(PDO $db, int $seller, int $from, int $until): array
    {
        $read = $db->prepare("SELECT COALESCE(SUM(CASE WHEN payment_id NOT LIKE 'wallet/%' THEN amount_toman ELSE 0 END),0) AS external_receipts,
            COALESCE(SUM(CASE WHEN payment_id LIKE 'wallet/%' THEN amount_toman ELSE 0 END),0) AS wallet_paid
            FROM checkout_seller_payment WHERE tenant_id=? AND received_at>=? AND received_at<?");
        $read->execute([$seller, $from, $until]);
        $payments = $read->fetch(PDO::FETCH_ASSOC) ?: ['external_receipts' => 0, 'wallet_paid' => 0];
        $wallet = $db->prepare("SELECT COALESCE(SUM(CASE WHEN kind='topup' THEN delta_toman ELSE 0 END),0) AS topups,
            COALESCE(SUM(CASE WHEN kind='purchase' THEN -delta_toman ELSE 0 END),0) AS purchases,
            COALESCE(SUM(CASE WHEN kind='refund' THEN delta_toman ELSE 0 END),0) AS refunds
            FROM checkout_customer_wallet_entry WHERE tenant_id=? AND posted_at>=? AND posted_at<?");
        $wallet->execute([$seller, $from, $until]);
        $walletEntry = $wallet->fetch(PDO::FETCH_ASSOC) ?: ['topups' => 0, 'purchases' => 0, 'refunds' => 0];
        $pending = $db->prepare("SELECT COUNT(*) FROM checkout_card_receipt WHERE tenant_id=? AND state='pending'
            AND submitted_at>=? AND submitted_at<?");
        $pending->execute([$seller, $from, $until]);
        return [
            'externalReceiptsToman' => (int) $payments['external_receipts'],
            'walletTopupsToman' => (int) $walletEntry['topups'],
            'walletPaymentsToman' => (int) $walletEntry['purchases'],
            'walletRefundsToman' => (int) $walletEntry['refunds'],
            'walletRecordedPaymentsToman' => (int) $payments['wallet_paid'],
            'pendingReceipts' => (int) $pending->fetchColumn(),
        ];
    }

    private static function wallets(PDO $db, int $seller, int $from, int $until): array
    {
        $balance = $db->prepare('SELECT COALESCE(SUM(balance_toman),0) FROM checkout_customer_wallet WHERE tenant_id=?');
        $balance->execute([$seller]);
        $current = (int) $balance->fetchColumn();
        $ledger = $db->prepare('SELECT COALESCE(SUM(delta_toman),0) FROM checkout_customer_wallet_entry WHERE tenant_id=?');
        $ledger->execute([$seller]);
        $allEntries = (int) $ledger->fetchColumn();
        $open = $db->prepare('SELECT COALESCE(SUM(delta_toman),0) FROM checkout_customer_wallet_entry WHERE tenant_id=? AND posted_at<?');
        $open->execute([$seller, $from]);
        $opening = (int) $open->fetchColumn();
        $moves = $db->prepare('SELECT COALESCE(SUM(delta_toman),0) FROM checkout_customer_wallet_entry WHERE tenant_id=? AND posted_at>=? AND posted_at<?');
        $moves->execute([$seller, $from, $until]);
        $movements = (int) $moves->fetchColumn();
        return [
            'openingToman' => $opening,
            'movementsToman' => $movements,
            'closingToman' => $opening + $movements,
            'currentToman' => $current,
            'giftToman' => null,
            'nonGiftToman' => $current,
            'gapToman' => $current - $allEntries,
        ];
    }

    private static function services(PDO $db, int $seller, string $status): array
    {
        $read = $db->prepare('SELECT source, service_id, customer_id, observed_at, observation
            FROM checkout_subscription_snapshot WHERE tenant_id=?');
        $read->execute([$seller]);
        $counts = [];
        $items = [];
        $unknown = 0;
        foreach ($read->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $info = json_decode((string) $row['observation'], true);
            $state = is_array($info) && isset($info['status']) && is_string($info['status']) ? $info['status'] : 'unknown';
            if ($state === 'unknown') $unknown++;
            $counts[$state] = ($counts[$state] ?? 0) + 1;
            if ($status !== 'all' && $status !== 'problem' && $status !== $state) continue;
            if ($status === 'problem' && $state === 'active') continue;
            $items[] = ['service' => bin2hex((string) $row['service_id']), 'source' => (string) $row['source'],
                'customer' => (string) $row['customer_id'], 'status' => $state,
                'observedAt' => $row['observed_at'] === null ? null : (int) $row['observed_at'],
                'usedBytes' => is_array($info) && isset($info['used_traffic']) ? (int) $info['used_traffic'] : null,
                'limitBytes' => is_array($info) && isset($info['data_limit']) ? (int) $info['data_limit'] : null,
                'expire' => is_array($info) && isset($info['expire']) ? (int) $info['expire'] : null];
        }
        ksort($counts);
        $active = $counts['active'] ?? 0;
        return ['total' => array_sum($counts), 'active' => $active, 'unknown' => $unknown,
            'byStatus' => $counts, 'items' => $items];
    }

    private static function receipts(PDO $db, int $seller, int $from, int $until, string $status): array
    {
        $base = 'r.tenant_id=? AND r.submitted_at>=? AND r.submitted_at<?';
        $countsRead = $db->prepare("SELECT r.state, COUNT(*) AS c FROM checkout_card_receipt r
            WHERE $base GROUP BY r.state");
        $countsRead->execute([$seller, $from, $until]);
        $counts = [];
        foreach ($countsRead->fetchAll(PDO::FETCH_ASSOC) as $row) $counts[(string) $row['state']] = (int) $row['c'];
        $condition = '';
        if ($status === 'problem') $condition = " AND r.state IN ('pending','rejected')";
        elseif ($status !== 'all') $condition = ' AND r.state=?';
        $matchedParams = [$seller, $from, $until];
        if ($status !== 'all' && $status !== 'problem') $matchedParams[] = $status;
        $matched = $db->prepare("SELECT COUNT(*) FROM checkout_card_receipt r WHERE $base$condition");
        $matched->execute($matchedParams);
        $matchedCount = (int) $matched->fetchColumn();
        $read = $db->prepare("SELECT LOWER(HEX(r.receipt_id)) AS receipt, LOWER(HEX(r.invoice_id)) AS invoice,
            r.state, r.submitted_at, r.reviewed_at, h.reason
            FROM checkout_card_receipt r
            LEFT JOIN checkout_receipt_review h ON h.receipt_id=r.receipt_id AND h.tenant_id=r.tenant_id
            WHERE $base$condition
            ORDER BY r.submitted_at, r.receipt_id LIMIT 201");
        $read->execute($matchedParams);
        $rows = $read->fetchAll(PDO::FETCH_ASSOC);
        $truncated = count($rows) > 200;
        if ($truncated) array_pop($rows);
        $items = [];
        foreach ($rows as $row) {
            $state = (string) $row['state'];
            $problem = in_array($state, ['pending', 'rejected'], true);
            $items[] = ['receipt' => $row['receipt'], 'invoice' => $row['invoice'], 'state' => $state,
                'submittedAt' => (int) $row['submitted_at'],
                'reviewedAt' => $row['reviewed_at'] === null ? null : (int) $row['reviewed_at'],
                'reason' => $row['reason'] === null ? null : (string) $row['reason'], 'problem' => $problem];
        }
        return ['counts' => $counts, 'total' => array_sum($counts),
            'problemCount' => ($counts['pending'] ?? 0) + ($counts['rejected'] ?? 0),
            'matchedCount' => $matchedCount, 'truncated' => $truncated, 'items' => $items];
    }

    private static function orders(PDO $db, int $seller, int $from, int $until, string $status): array
    {
        $base = 'd.tenant_id=? AND i.issued_at>=? AND i.issued_at<?';
        $fromSql = 'FROM checkout_seller_invoice i
            JOIN checkout_draft d ON d.id=i.draft_id
            JOIN checkout_seller_delivery delivery ON delivery.invoice_id=i.id';
        $stateSql = "CASE WHEN delivery.state <> 'delivered' AND d.expired_at IS NOT NULL
            THEN 'expired' ELSE delivery.state END";
        $countsRead = $db->prepare("SELECT state, COUNT(*) AS c FROM (SELECT $stateSql AS state $fromSql WHERE $base) counted GROUP BY state");
        $countsRead->execute([$seller, $from, $until]);
        $counts = [];
        foreach ($countsRead->fetchAll(PDO::FETCH_ASSOC) as $row) $counts[(string) $row['state']] = (int) $row['c'];
        $condition = '';
        $matchedParams = [$seller, $from, $until];
        if ($status === 'problem') {
            $condition = " AND $stateSql <> 'delivered'";
        } elseif ($status !== 'all') {
            $condition = " AND $stateSql=?";
            $matchedParams[] = $status;
        }
        $matched = $db->prepare("SELECT COUNT(*) $fromSql WHERE $base$condition");
        $matched->execute($matchedParams);
        $matchedCount = (int) $matched->fetchColumn();
        $read = $db->prepare("SELECT LOWER(HEX(i.id)) AS invoice, d.customer_id, i.issued_at, d.final_price,
            d.expired_at, $stateSql AS state, p.payment_id
            $fromSql
            LEFT JOIN checkout_seller_payment p ON p.invoice_id=i.id AND p.tenant_id=d.tenant_id
            WHERE $base$condition
            ORDER BY i.issued_at, i.id LIMIT 301");
        $read->execute($matchedParams);
        $rows = $read->fetchAll(PDO::FETCH_ASSOC);
        $truncated = count($rows) > 300;
        if ($truncated) array_pop($rows);
        $items = [];
        foreach ($rows as $row) {
            $state = (string) $row['state'];
            $problem = $state !== 'delivered';
            $items[] = ['invoice' => $row['invoice'], 'customer' => (string) $row['customer_id'],
                'status' => $state, 'issuedAt' => (int) $row['issued_at'],
                'amountToman' => (int) $row['final_price'],
                'expiredAt' => $row['expired_at'] === null ? null : (int) $row['expired_at'],
                'paid' => $row['payment_id'] !== null, 'problem' => $problem];
        }
        return ['counts' => $counts, 'total' => array_sum($counts),
            'problemCount' => array_sum($counts) - ($counts['delivered'] ?? 0),
            'matchedCount' => $matchedCount, 'truncated' => $truncated, 'items' => $items];
    }

    /** @param list<array{key:string,weight:int,source:string}> $entries */
    private static function allocate(array $entries, int $total): array
    {
        $useBc = function_exists('bcmul') && function_exists('bcdiv') && function_exists('bcmod')
            && function_exists('bcadd') && function_exists('bccomp');
        $sumString = '0';
        $sumInt = 0;
        $sumOverflow = false;
        $weights = [];
        foreach ($entries as $entry) {
            $weight = max(0, (int) $entry['weight']);
            $weights[$entry['key']] = $weight;
            if ($useBc) {
                $sumString = bcadd($sumString, (string) $weight);
            } elseif (!$sumOverflow) {
                if ($sumInt > PHP_INT_MAX - $weight) {
                    $sumOverflow = true;
                    $sumString = self::decimalAdd((string) $sumInt, (string) $weight);
                } else {
                    $sumInt += $weight;
                    $sumString = (string) $sumInt;
                }
            } else {
                $sumString = self::decimalAdd($sumString, (string) $weight);
            }
        }
        $sum = $useBc ? self::numericValue($sumString) : ($sumOverflow ? $sumString : $sumInt);
        $sumIsBig = is_string($sum);
        $sumString = (string) $sum;
        $shares = [];
        foreach ($entries as $entry) {
            $weight = $weights[$entry['key']];
            $shares[$entry['key']] = ['key' => $entry['key'], 'source' => $entry['source'],
                'weight' => $entry['weight'], 'numerator' => 0, 'denominator' => $sum,
                'allocatedToman' => 0, 'remainder' => 0];
        }
        if ($total <= 0 || $sum === 0 || $sum === '0') {
            return ['basis' => 'net_sales', 'totalToman' => $total, 'weightToman' => $sum,
                'allocatedToman' => 0, 'unallocatedToman' => $total, 'shares' => array_values($shares)];
        }
        $allocated = 0;
        foreach ($shares as &$share) {
            $weight = $weights[$share['key']];
            $quotient = 0;
            $remainder = 0;
            $numerator = 0;
            if (!$sumIsBig && $weight <= intdiv(PHP_INT_MAX, max(1, $total))) {
                $numerator = $total * $weight;
                $quotient = intdiv($numerator, (int) $sum);
                $remainder = $numerator % (int) $sum;
            } elseif ($useBc) {
                $product = bcmul((string) $total, (string) $weight);
                $quotient = (int) bcdiv($product, $sumString, 0);
                $remainder = self::numericValue(bcmod($product, $sumString));
                $numerator = self::numericValue($product);
            } else {
                $product = self::decimalMultiply((string) $total, (string) $weight);
                [$quotientString, $remainderString] = self::decimalDivMod($product, $sumString);
                $quotient = (int) $quotientString;
                $remainder = self::numericValue($remainderString);
                $numerator = self::numericValue($product);
            }
            $share['numerator'] = $numerator;
            $share['allocatedToman'] = $quotient;
            $share['remainder'] = $remainder;
            $allocated += $quotient;
        }
        unset($share);
        $leftover = $total - $allocated;
        if ($leftover > 0) {
            $order = array_keys($shares);
            usort($order, static function (string $a, string $b) use ($shares): int {
                $comparison = self::compareNumeric($shares[$b]['remainder'], $shares[$a]['remainder']);
                return $comparison !== 0 ? $comparison : strcmp($a, $b);
            });
            for ($i = 0; $i < $leftover; $i++) $shares[$order[$i % count($order)]]['allocatedToman']++;
        }
        return ['basis' => 'net_sales', 'totalToman' => $total, 'weightToman' => $sum,
            'allocatedToman' => $total, 'unallocatedToman' => 0,
            'shares' => array_map(static function (array $share): array {
                unset($share['remainder']);
                return $share;
            }, array_values($shares))];
    }

    private static function numericValue(string $value)
    {
        $value = ltrim(trim($value), '0');
        if ($value === '') return 0;
        $max = (string) PHP_INT_MAX;
        if (strlen($value) < strlen($max) || (strlen($value) === strlen($max) && strcmp($value, $max) <= 0)) {
            return (int) $value;
        }
        return $value;
    }

    private static function compareNumeric($left, $right): int
    {
        $left = ltrim((string) $left, '0');
        $right = ltrim((string) $right, '0');
        $left = $left === '' ? '0' : $left;
        $right = $right === '' ? '0' : $right;
        $max = (string) PHP_INT_MAX;
        $leftInt = strlen($left) < strlen($max) || (strlen($left) === strlen($max) && strcmp($left, $max) <= 0);
        $rightInt = strlen($right) < strlen($max) || (strlen($right) === strlen($max) && strcmp($right, $max) <= 0);
        if ($leftInt && $rightInt) return ((int) $left) <=> ((int) $right);
        return strlen($left) <=> strlen($right) ?: strcmp($left, $right);
    }

    private static function decimalAdd(string $left, string $right): string
    {
        $left = ltrim($left, '0');
        $right = ltrim($right, '0');
        $i = strlen($left) - 1;
        $j = strlen($right) - 1;
        $carry = 0;
        $result = '';
        while ($i >= 0 || $j >= 0 || $carry > 0) {
            $sum = $carry + ($i >= 0 ? (int) $left[$i--] : 0) + ($j >= 0 ? (int) $right[$j--] : 0);
            $result = (string) ($sum % 10) . $result;
            $carry = intdiv($sum, 10);
        }
        return ltrim($result, '0') ?: '0';
    }

    private static function decimalMultiply(string $left, string $right): string
    {
        $left = ltrim($left, '0');
        $right = ltrim($right, '0');
        if ($left === '' || $right === '') return '0';
        $digits = array_fill(0, strlen($left) + strlen($right), 0);
        for ($i = strlen($left) - 1; $i >= 0; $i--) {
            for ($j = strlen($right) - 1; $j >= 0; $j--) {
                $digits[$i + $j + 1] += (int) $left[$i] * (int) $right[$j];
            }
        }
        for ($i = count($digits) - 1; $i > 0; $i--) {
            $digits[$i - 1] += intdiv($digits[$i], 10);
            $digits[$i] %= 10;
        }
        return ltrim(implode('', $digits), '0') ?: '0';
    }

    private static function decimalCompare(string $left, string $right): int
    {
        $left = ltrim($left, '0') ?: '0';
        $right = ltrim($right, '0') ?: '0';
        if (strlen($left) !== strlen($right)) return strlen($left) <=> strlen($right);
        return strcmp($left, $right) <=> 0;
    }

    private static function decimalSubtract(string $left, string $right): string
    {
        $i = strlen($left) - 1;
        $j = strlen($right) - 1;
        $borrow = 0;
        $result = '';
        while ($i >= 0) {
            $digit = (int) $left[$i--] - $borrow - ($j >= 0 ? (int) $right[$j--] : 0);
            if ($digit < 0) {
                $digit += 10;
                $borrow = 1;
            } else {
                $borrow = 0;
            }
            $result = (string) $digit . $result;
        }
        return ltrim($result, '0') ?: '0';
    }

    /** @return array{0:string,1:string} */
    private static function decimalDivMod(string $dividend, string $divisor): array
    {
        $dividend = ltrim($dividend, '0') ?: '0';
        $divisor = ltrim($divisor, '0') ?: '0';
        if ($divisor === '0') return ['0', '0'];
        if (self::decimalCompare($dividend, $divisor) < 0) return ['0', $dividend];
        $quotient = '';
        $remainder = '0';
        foreach (str_split($dividend) as $digit) {
            $remainder = ltrim($remainder . $digit, '0') ?: '0';
            $count = 0;
            while (self::decimalCompare($remainder, $divisor) >= 0) {
                $remainder = self::decimalSubtract($remainder, $divisor);
                $count++;
            }
            $quotient .= (string) $count;
        }
        return [ltrim($quotient, '0') ?: '0', $remainder];
    }

    private static function amount(int $value): string
    {
        $negative = $value < 0;
        $grouped = preg_replace('/\B(?=(?:[0-9]{3})+\b)/', '٬', (string) abs($value));
        return ($negative ? '-' : '') . self::digits($grouped);
    }

    private static function digits(string $value): string
    {
        return strtr($value, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    }
}
