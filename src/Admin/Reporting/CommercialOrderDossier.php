<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use InvalidArgumentException;
use PDO;
use RuntimeException;

/** A single-order projection for an administrator already authorized for the supplied owner context. */
final class CommercialOrderDossier
{
    private const UNIT = 'toman';

    /** The caller owns a consistent read-only transaction for the complete multi-source projection. */
    public static function checkout(PDO $pdo, string $owner, string $checkoutId, ?string $invoiceId = null,
        string $walletAfter = '0', int $walletLimit = 20): array
    {
        CommercialReconciliationReport::validateReference($owner, 200);
        CommercialReconciliationReport::validateReference($checkoutId, 32);
        if ($invoiceId !== null) {
            CommercialReconciliationReport::validateReference($invoiceId, 200);
        }
        if (($state = self::connectionState($pdo, true)) !== 'available') {
            return self::empty('checkout', $state);
        }

        // The scoped wallet reader retains its exact checkout context even when its own table is unavailable.
        $wallet = CommercialReconciliationReport::wallet($pdo, $owner, $walletAfter, $walletLimit, $checkoutId);
        $checkout = $wallet['checkout'];
        if ($checkout === null) {
            return self::empty('checkout', $wallet['state']);
        }
        $foundInvoice = $checkout['invoice_id'];
        if ($invoiceId !== null && $invoiceId !== $foundInvoice) {
            return self::empty('checkout', $foundInvoice === null ? 'unresolved' : 'conflict');
        }

        $result = self::empty('checkout', 'available');
        $result['reference']['checkout_id'] = $checkout['checkout_id'];
        $result['reference']['invoice_id'] = $foundInvoice;
        $result['reference']['invoice_state'] = $foundInvoice === null ? 'unresolved' : 'verified';
        $result['identity']['billing_owner_id'] = $owner;
        $result['obligation'] = [
            'state' => $checkout['commitment'] === null ? 'unverified' : 'recorded',
            'unit' => self::UNIT, 'source' => 'checkout_order', 'checkout_id' => $checkout['checkout_id'],
            'operation' => $checkout['operation'], 'phase' => $checkout['phase'],
            'amount' => $checkout['commitment'], 'recorded_final' => $checkout['recorded_final'],
            'planned_wallet' => $checkout['planned_wallet'], 'planned_external' => $checkout['planned_external'],
            'funding_matches' => $checkout['funding_matches'],
        ];
        $result['payment'] = self::fields($checkout['payment'], ['state', 'order_id', 'report_id', 'journal_id', 'journal_state', 'recorded_amount', 'done'])
            + ['unit' => self::UNIT, 'source' => 'Payment_report'];
        $result['wallet'] = [
            'state' => $wallet['state'], 'source' => 'wallet_ledger', 'unit' => $wallet['unit'],
            'page_totals' => $wallet['page_totals'], 'next' => $wallet['next'], 'more' => $wallet['more'],
            'rows' => array_map(static fn (array $row): array => self::fields($row,
                ['cursor', 'direction', 'amount', 'category', 'id_order', 'ref_table', 'ref_id']), $wallet['rows']),
        ];
        if ($foundInvoice === null) {
            $result['stock']['state'] = $result['refund']['state'] = 'unresolved';
        } else {
            self::addStock($result, CommercialStockReport::invoice($pdo, $owner, $foundInvoice, $checkoutId));
        }
        return $result;
    }

    /** An exact invoice can supply local stock evidence even when its checkout is unknown. */
    public static function invoice(PDO $pdo, string $owner, string $invoiceId): array
    {
        CommercialReconciliationReport::validateReference($owner, 200);
        CommercialReconciliationReport::validateReference($invoiceId, 200);
        if (($state = self::connectionState($pdo, true)) !== 'available') {
            return self::empty('invoice', $state);
        }
        $stock = CommercialStockReport::invoice($pdo, $owner, $invoiceId);
        if ($stock['invoice_id'] !== $invoiceId) {
            return self::empty('invoice', $stock['state']);
        }

        $result = self::empty('invoice', 'available');
        $result['reference']['invoice_id'] = $invoiceId;
        $result['reference']['invoice_state'] = 'verified';
        $result['identity']['billing_owner_id'] = $owner;
        $result['obligation']['state'] = $result['payment']['state'] = $result['wallet']['state'] = 'unresolved';
        self::addStock($result, $stock);
        return $result;
    }

    /** Manual orders are selected by the authorized historical debtor. The journal and order share one SELECT. */
    public static function manual(PDO $pdo, string $debtorId, string $orderId, int $historyPage = 0): array
    {
        if (!ManualSales::validId($debtorId) || !ManualSales::validId($orderId) || $historyPage < 0 || $historyPage > 9999) {
            throw new InvalidArgumentException('commercial_dossier_invalid_manual_reference');
        }
        if (($state = self::connectionState($pdo, false)) !== 'available') {
            return self::empty('manual', $state);
        }
        try {
            $record = ManualSalesPeople::dossierOrderHistory($pdo, $debtorId, $orderId, $historyPage);
        } catch (RuntimeException) {
            return self::empty('manual', 'unavailable');
        }
        if ($record === null) {
            return self::empty('manual', 'absent');
        }

        $order = $record['order'];
        $result = self::empty('manual', 'available');
        $result['reference']['manual_order_id'] = $order['order_id'];
        $result['reference']['recorded_subscription_id'] = $order['recorded_subscription_id'];
        $result['identity']['historical_debtor_id'] = $order['debtor_id'];
        $result['identity']['current_owner_id'] = $order['current_owner_id'];
        $receivableState = match (true) {
            $order['attribution'] === 'conflict' => 'conflict',
            $order['attribution'] === 'assigned' && $order['ledger']['basis'] !== 'unverified' => 'recorded',
            default => 'unresolved',
        };
        $result['receivable'] = [
            'state' => $receivableState,
            'unit' => self::UNIT, 'source' => 'admin_manual_sale', 'phase' => $order['state'],
            'attribution' => $order['attribution'], 'evidence' => $order['evidence'], 'recorded_amount' => $order['amount'],
            'ledger' => $receivableState === 'recorded' ? $order['ledger'] : null,
            'delivery_at' => $order['delivery_at'], 'paid_at' => $order['paid_at'],
        ];
        $result['history'] = [
            'state' => 'available', 'unit' => self::UNIT, 'page' => $historyPage,
            'more' => $record['more'] && $historyPage < 9999,
            // Receipt reasons can contain private notes. Only revisions, actions, timestamps and amounts belong here.
            'events' => array_map(static fn (array $event): array => self::fields($event,
                ['revision', 'occurred_at', 'action', 'amount', 'old_amount', 'new_amount']), $record['events']),
        ];
        return $result;
    }

    private static function addStock(array &$result, array $stock): void
    {
        $result['stock'] = self::fields($stock, ['state', 'panel', 'stock_state', 'release_state', 'more_assignments', 'more_events']);
        $result['stock']['assignments'] = array_map(static fn (array $row): array => self::fields($row,
            ['stock_id', 'phase', 'mode', 'reserved_at', 'delivered_at', 'content_matches']), $stock['assignments']);
        $result['stock']['events'] = array_map(static fn (array $row): array => self::fields($row,
            ['event_id', 'stock_id', 'action', 'recorded_at']), $stock['events']);
        $result['refund'] = self::fields($stock['refund'], ['state', 'unit', 'amount', 'wallet_event_id', 'payment_report_id', 'order_id', 'invoice_id']);
        if ($stock['state'] === 'unavailable') {
            $result['refund']['state'] = 'unavailable';
        }
    }

    private static function connectionState(PDO $pdo, bool $multiSource): string
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            return 'unavailable';
        }
        return $multiSource && !$pdo->inTransaction() ? 'snapshot_required' : 'available';
    }

    private static function fields(array $row, array $keys): array
    {
        return array_intersect_key($row, array_flip($keys));
    }

    private static function empty(string $kind, string $state): array
    {
        $section = ['state' => $state === 'available' ? 'not_applicable' : 'not_read'];
        return [
            'schema_version' => 1, 'state' => $state, 'kind' => $kind,
            'reference' => ['checkout_id' => null, 'invoice_id' => null, 'invoice_state' => $section['state'],
                'manual_order_id' => null, 'recorded_subscription_id' => null],
            'identity' => ['billing_owner_id' => null, 'historical_debtor_id' => null, 'current_owner_id' => null],
            'obligation' => $section, 'payment' => $section,
            'wallet' => $section + ['unit' => self::UNIT, 'rows' => [], 'page_totals' => null, 'more' => false, 'next' => null],
            'stock' => $section + ['assignments' => [], 'events' => [], 'more_assignments' => false, 'more_events' => false],
            'refund' => $section + ['unit' => self::UNIT, 'amount' => null], 'receivable' => $section,
            'history' => $section + ['unit' => self::UNIT, 'events' => [], 'more' => false],
        ];
    }
}
