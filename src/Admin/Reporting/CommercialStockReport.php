<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Core\Database\PdoQueries;
use Faoxima\Services\Fulfillment\Inventory;
use Faoxima\Services\Fulfillment\InventoryProvisioning;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

/** Local stock evidence for an authorized administrator. No provider, delivery or settlement calls. */
final class CommercialStockReport
{
    /** The caller supplies the product already resolved for the configured panel. */
    public static function availability(PDO $pdo, string $panelCode, array $product): array
    {
        CommercialReconciliationReport::validateReference($panelCode, 200);
        try {
            $panels = (new PdoQueries($pdo))->fetchAll('SELECT id, code_panel, name_panel, type,
                national_net_status, stock_source_panel FROM marzban_panel WHERE code_panel=? LIMIT 2', [$panelCode]);
            if ($panels === []) {
                return ['state' => 'absent'];
            }
            if (count($panels) !== 1 || $panels[0]['code_panel'] !== $panelCode || ($panels[0]['type'] ?? '') === '') {
                return ['state' => 'conflict'];
            }
            $panel = $panels[0];
            if (!Inventory::nmPanelNationalEnabled($panel) || !InventoryProvisioning::permitsStock($pdo, $panel)) {
                return ['state' => 'not_eligible'];
            }
            // The legacy predicate returns false for both no match and a failed SELECT.
            if (Inventory::nmStockHasAvailableForProduct($pdo, $panel, $product)) {
                return ['state' => 'available'];
            }
            return ['state' => Inventory::verifyInstalled($pdo) ? 'unverified' : 'unavailable'];
        } catch (RuntimeException | InvalidArgumentException) {
            return ['state' => 'unavailable'];
        }
    }

    /** A checkout, when provided, must match the same invoice and owner before results are used. */
    public static function invoice(PDO $pdo, string $owner, string $invoice, ?string $checkout = null, int $limit = 8): array
    {
        CommercialReconciliationReport::validateReference($owner, 200);
        CommercialReconciliationReport::validateReference($invoice, 200);
        if ($checkout !== null) {
            CommercialReconciliationReport::validateReference($checkout, 32);
        }
        if ($limit < 1 || $limit > 50) {
            throw new InvalidArgumentException('commercial_invalid_page_size');
        }
        $empty = ['invoice_id' => null, 'panel' => null, 'stock_state' => 'unverified', 'assignments' => [],
            'events' => [], 'more_assignments' => false, 'more_events' => false,
            'release_state' => 'unverified', 'refund' => ['state' => 'unverified', 'amount' => null, 'unit' => 'toman']];
        try {
            $db = new PdoQueries($pdo);
            $invoices = $db->fetchAll('SELECT id_invoice, Service_location,
                source_panel_code FROM invoice WHERE id_invoice=? AND BINARY id_invoice=? AND BINARY id_user=? LIMIT 2',
                [$invoice, $invoice, $owner]);
            if (count($invoices) !== 1) {
                return ['state' => $invoices === [] ? 'absent' : 'conflict'] + $empty;
            }
            $result = ['invoice_id' => $invoice, 'panel' => $invoices[0]['Service_location']] + $empty;
            if (!Inventory::verifyInstalled($pdo)) {
                return ['state' => 'unavailable'] + $result;
            }
            $window = $limit + 1;
            $assignments = $db->fetchAll("SELECT CAST(s.id AS CHAR) AS stock_id,
                s.status AS phase, s.assigned_mode AS mode, CAST(s.reserved_at AS CHAR) AS reserved_at,
                CAST(s.delivered_at AS CHAR) AS delivered_at, BINARY s.assigned_user=? AS owner_matches,
                (NULLIF(TRIM(i.user_info),'') IS NOT NULL AND BINARY TRIM(i.user_info)=BINARY TRIM(s.content)) AS content_matches
                FROM nm_config_stock s JOIN invoice i ON i.id_invoice=? AND BINARY i.id_invoice=? AND BINARY i.id_user=?
                WHERE s.assigned_invoice=? AND BINARY s.assigned_invoice=?
                ORDER BY COALESCE(s.delivered_at,s.reserved_at,s.created_at,0) DESC, s.id DESC LIMIT $window",
                [$owner, $invoice, $invoice, $owner, $invoice, $invoice]);
            $events = $db->fetchAll("SELECT CAST(id AS CHAR) AS event_id, CAST(stock_id AS CHAR) AS stock_id,
                action, CAST(created_at AS CHAR) AS recorded_at FROM nm_config_stock_log
                WHERE id_invoice=? AND BINARY id_invoice=? AND BINARY id_user=?
                    AND action IN ('reserved','delivered','released') ORDER BY id DESC LIMIT $window", [$invoice, $invoice, $owner]);
        } catch (PDOException) {
            return ['state' => 'unavailable'] + $empty;
        }

        $result['more_assignments'] = count($assignments) > $limit;
        $result['more_events'] = count($events) > $limit;
        $result['events'] = array_slice($events, 0, $limit);
        foreach (array_slice($assignments, 0, $limit) as $row) {
            if ($row['owner_matches']) {
                $result['assignments'][] = array_diff_key($row, ['owner_matches' => true]);
            }
        }
        $latest = $assignments[0] ?? null;
        $result['stock_state'] = match (true) {
            $latest === null => 'unverified',
            !$latest['owner_matches'] => 'conflict',
            $latest['phase'] === 'delivered' && !(bool) $latest['content_matches'] => 'conflict',
            in_array($latest['phase'], ['reserved', 'delivered'], true) => $latest['phase'],
            default => 'unverified',
        };
        // The current release writer clears assignment and logs without invoice/owner. Only scoped events prove a release.
        $result['release_state'] = in_array('released', array_column($result['events'], 'action'), true) ? 'recorded' : 'unverified';
        if ($checkout !== null) {
            $wallet = CommercialReconciliationReport::wallet($pdo, $owner, limit: 50, checkout: $checkout);
            $record = $wallet['checkout'];
            if ($record === null || $record['invoice_id'] !== $invoice) {
                $result['refund']['state'] = $record === null ? $wallet['state'] : 'conflict';
            } else {
                $result['refund'] = self::refund($invoice, $record, $wallet);
                if ($result['stock_state'] === 'unverified' && $record['payment']['known_stock_empty']) {
                    $result['stock_state'] = $result['refund']['state'] === 'verified' ? 'known_empty' : 'unresolved';
                } elseif ($result['stock_state'] === 'unverified'
                    && in_array($record['payment']['journal_state'], ['claimed', 'applying', 'reconciling', 'manual_review'], true)) {
                    $result['stock_state'] = 'held';
                } elseif ($result['stock_state'] === 'unverified' && $record['payment']['state'] === 'unresolved') {
                    $result['stock_state'] = 'unresolved';
                }
            }
        }
        return ['state' => 'available'] + $result;
    }

    private static function refund(string $invoice, array $checkout, array $wallet): array
    {
        $empty = ['amount' => null, 'unit' => 'toman'];
        $payment = $checkout['payment'];
        if ($payment['report_id'] === null) {
            return ['state' => 'unverified'] + $empty;
        }
        if ($wallet['state'] !== 'available' || $wallet['more']) {
            return ['state' => $wallet['more'] ? 'unverified' : $wallet['state']] + $empty;
        }
        $credits = array_values(array_filter($wallet['rows'], static fn (array $row): bool =>
            $row['direction'] === 'credit' && $row['category'] === 'refund' && $row['id_order'] === $payment['order_id']
            && (($row['ref_table'] === 'invoice' && $row['ref_id'] === $invoice)
                || ($row['ref_table'] === 'Payment_report' && $row['ref_id'] === $payment['order_id']))));
        if ($credits === []) {
            return ['state' => 'unverified'] + $empty;
        }
        if (count($credits) > 1 || !$payment['done']) {
            return ['state' => 'conflict'] + $empty;
        }
        $credit = $credits[0];
        $recorded = $payment['recorded_amount'];
        // Only a whole recorded amount can agree exactly with this integer wallet posting.
        $normalized = $recorded !== null && str_contains($recorded, '.') ? rtrim(rtrim($recorded, '0'), '.') : $recorded;
        if (!$checkout['funding_matches'] || $normalized !== $checkout['planned_external'] || $normalized !== $credit['amount']
            || $credit['amount'] === '0') {
            return ['state' => 'conflict'] + $empty;
        }
        return ['state' => 'verified', 'amount' => $credit['amount'], 'unit' => 'toman', 'wallet_event_id' => $credit['cursor'],
            'payment_report_id' => $payment['report_id'], 'order_id' => $payment['order_id'], 'invoice_id' => $invoice];
    }
}
