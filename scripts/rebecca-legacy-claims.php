<?php

declare(strict_types=1);

use Faoxima\Services\Subscriptions\RebeccaAccountClaims as Claims;
use Faoxima\Services\Subscriptions\InvoiceDeletion;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;

if (PHP_SAPI !== 'cli' || realpath($argv[0] ?? '') === __FILE__) {
    http_response_code(404);
    exit(2);
}

/** Only aggregate evidence leaves this command. A blocked batch has no apply digest. */
function legacyClaimMigration(PDO $pdo, string $schema, ?string $expectedDigest): array
{
    $apply = $expectedDigest !== null;
    $report = ['format' => 'yasb-rebecca-legacy-claims-v1', 'mode' => $apply ? 'apply' : 'plan',
        'total' => ['invoice' => 0, 'manual' => 0, 'linked_manual' => 0],
        'outcomes' => ['confirmed' => 0, 'ready' => 0, 'historical' => 0, 'unfunded_drafts' => 0, 'blocked' => 0],
        'reasons' => []];
    if ($pdo->inTransaction()) {
        throw new RuntimeException('Unexpected transaction');
    }
    $lock = 'yasb:rebecca-claim-schema:' . substr(hash('sha256', $schema), 0, 38);
    if ($apply) {
        $statement = $pdo->prepare('SELECT GET_LOCK(?, 5)');
        $statement->execute([$lock]);
        if ((int) $statement->fetchColumn() !== 1) {
            return ['status' => 'lock_unavailable'] + $report;
        }
    }

    try {
        $pdo->exec($apply ? 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'
            : 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $pdo->beginTransaction();
        $guard = claimMaintenanceObservation($pdo);
        if ($guard['claim_schema']['state'] !== 'ready' || $guard['lease_schema']['state'] !== 'ready'
            || $guard['rename_schema']['state'] === 'incompatible') {
            return ['status' => 'incompatible'] + $report;
        }
        foreach ($guard['pending'] as $journal => $counts) {
            if (array_sum($counts ?? []) !== 0) {
                $report['reasons']['pending_' . $journal] = array_sum($counts);
            }
        }

        $block = static function (string $reason, int $count = 1) use (&$report): void {
            $report['outcomes']['blocked'] += $count;
            $report['reasons'][$reason] = ($report['reasons'][$reason] ?? 0) + $count;
        };
        $orphans = (int) $pdo->query("SELECT COUNT(*) FROM rebecca_account_claim c
            WHERE NOT EXISTS (SELECT 1 FROM marzban_panel p
                WHERE BINARY CAST(p.id AS CHAR) = BINARY c.panel_id AND p.type='rebecca')")->fetchColumn();
        if ($orphans > 0) {
            $block('claim_panel_missing', $orphans);
        }
        $rowLock = $apply ? ' FOR UPDATE' : '';
        $invoices = $pdo->prepare('SELECT id_invoice,id_user,username,Service_location,Status,notifctions,user_info,
            source_panel_code,time_sell, ' . ServiceSearch::ADMIN_STATUS . ' AS migration_visible FROM invoice
            WHERE Service_location=? ORDER BY BINARY id_invoice LIMIT 2049' . $rowLock);
        $manuals = $pdo->prepare('SELECT id,panel_code,panel_name,username,source_invoice,provider_id,link,created_at FROM admin_manual_subscription
            WHERE panel_code=? OR panel_name=? ORDER BY BINARY id LIMIT 2049' . $rowLock);
        $manualOrders = $pdo->prepare("SELECT COUNT(*) AS orders,
            COALESCE(SUM(state='delivered' AND order_kind='sale'), 0) AS delivered,
            COALESCE(SUM(state NOT IN ('failed','deleted')), 0) AS nonterminal
            FROM admin_manual_sale WHERE subscription_id=?");
        $unfunded = $pdo->prepare('SELECT 1 FROM invoice WHERE id_invoice=? AND BINARY id_invoice=? AND '
            . InvoiceDeletion::eligible() . "
            AND NOT EXISTS (SELECT 1 FROM service_other o WHERE o.id_user=invoice.id_user
                AND (o.username=invoice.username OR BINARY o.value=BINARY invoice.id_invoice))
            AND NOT EXISTS (SELECT 1 FROM checkout_order c WHERE c.id_user=invoice.id_user AND (
                c.op_key=CONCAT('getconfigafterpay|', invoice.username) OR c.target=invoice.username
                OR BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(c.meta), c.meta, NULL), '$.invoice_id'))=BINARY invoice.id_invoice
                OR BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(c.meta), c.meta, NULL), '$.order_id'))=BINARY invoice.id_invoice))
            AND NOT EXISTS (SELECT 1 FROM wallet_ledger w WHERE w.id_user=invoice.id_user
                AND (BINARY w.id_order=BINARY invoice.id_invoice OR BINARY w.ref_id=BINARY invoice.id_invoice))
            AND NOT EXISTS (SELECT 1 FROM payment_fulfillment f WHERE
                BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(f.target_state), f.target_state, NULL), '$.invoice_id'))=BINARY invoice.id_invoice
                OR BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(f.target_state), f.target_state, NULL), '$._rebecca.invoice'))=BINARY invoice.id_invoice
                OR BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(f.result_state), f.result_state, NULL), '$.invoice_id'))=BINARY invoice.id_invoice)
            AND NOT EXISTS (SELECT 1 FROM invoice_sales_history h WHERE h.id_invoice=invoice.id_invoice)
            AND NOT EXISTS (SELECT 1 FROM sale_ledger s WHERE s.id_invoice=invoice.id_invoice)
            AND NOT EXISTS (SELECT 1 FROM nm_config_stock n WHERE BINARY n.assigned_invoice=BINARY invoice.id_invoice)
            AND NOT EXISTS (SELECT 1 FROM nm_config_stock_log n WHERE BINARY n.id_invoice=BINARY invoice.id_invoice)
            AND NOT EXISTS (SELECT 1 FROM admin_manual_subscription m WHERE BINARY m.source_invoice=BINARY invoice.id_invoice)
            AND NOT EXISTS (SELECT 1 FROM rebecca_account_claim c WHERE c.owner_kind='invoice' AND c.owner_id=BINARY invoice.id_invoice)
            LIMIT 1");
        $records = [];
        $seen = [];
        $proofs = [];
        $deadline = hrtime(true) + 90_000_000_000;
        $observe = static function (Claims $claims, string $panelId, string $kind, array $row)
            use (&$report, &$records, &$seen, &$proofs, $block, $deadline): void {
            if (hrtime(true) > $deadline) {
                $block('time_budget_exceeded');
                return;
            }
            try {
                $record = $claims->legacyMigrationRecord($kind, $row);
            } catch (InvalidArgumentException $error) {
                $code = $error->getMessage();
                $block(in_array($code, ['pending_operation', 'historical_identity_conflict', 'existing_claim_conflict',
                    'provider_identity_unverified', 'provider_account_not_found', 'provider_read_denied',
                    'provider_read_failed', 'provider_account_name_mismatch', 'provider_account_id_mismatch',
                    'provider_account_status_unverified', 'historical_credential_missing', 'historical_credential_conflict',
                    'historical_creation_unverified',
                    'provider_snapshot_incomplete', 'rebecca_claim_local_conflict', 'rebecca_claim_invalid_intent'], true)
                    ? $code : 'local_operation_or_identity_conflict');
                return;
            }
            $account = $panelId . ':' . $record['id'];
            $alias = $panelId . ':' . strtolower($row['username']);
            if (isset($seen['account'][$account]) || isset($seen['alias'][$alias])) {
                $block('duplicate_provider_account_or_alias');
                return;
            }
            $seen['account'][$account] = $seen['alias'][$alias] = true;
            $proofs[] = $record['proof'];
            $report['outcomes'][$record['state']]++;
            if ($record['state'] === 'ready') {
                $records[] = [$claims, $kind, $row, $record];
            }
        };

        $panels = $pdo->query("SELECT * FROM marzban_panel WHERE type='rebecca' ORDER BY id LIMIT 33");
        $panels = $panels->fetchAll(PDO::FETCH_ASSOC);
        if (count($panels) > 32) {
            return ['status' => 'inventory_limit_exceeded'] + $report;
        }
        foreach ($panels as $panel) {
            $invoices->execute([$panel['name_panel']]);
            $invoiceRows = $invoices->fetchAll(PDO::FETCH_ASSOC);
            $manuals->execute([$panel['code_panel'], $panel['name_panel']]);
            $manualRows = $manuals->fetchAll(PDO::FETCH_ASSOC);
            if (count($invoiceRows) > 2048 || count($manualRows) > 2048) {
                return ['status' => 'inventory_limit_exceeded'] + $report;
            }
            if ($invoiceRows === [] && $manualRows === []) {
                continue;
            }
            try {
                $claims = Claims::forPanel($pdo, $panel);
            } catch (InvalidArgumentException) {
                $claims = null;
            }
            if ($claims === null) {
                $block('panel_binding_unverified', count($invoiceRows) + count($manualRows));
                continue;
            }
            $byId = array_column($invoiceRows, null, 'id_invoice');
            foreach ($invoiceRows as $row) {
                $report['total']['invoice']++;
                if ($row['Service_location'] !== $panel['name_panel']) {
                    $block('panel_binding_unverified');
                } elseif (strtolower((string) $row['Status']) === 'unpaid') {
                    $unfunded->execute([$row['id_invoice'], $row['id_invoice']]);
                    if ($unfunded->fetchColumn() === false || !empty($row['source_panel_code'])
                        || SubscriptionInvoice::hasOpenTransfer($pdo, $row['id_invoice'])
                        || SubscriptionInvoice::stagedPending($pdo, $row) !== null
                        || SubscriptionInvoice::pendingMutation($pdo, $row) !== null) {
                        $block('unpaid_local_evidence_requires_review');
                    } elseif (hrtime(true) > $deadline) {
                        $block('time_budget_exceeded');
                    } else {
                        try {
                            $proofs[] = $claims->legacyDraftAbsenceProof($row);
                            $report['outcomes']['unfunded_drafts']++;
                        } catch (InvalidArgumentException $error) {
                            $code = $error->getMessage();
                            $block(in_array($code, ['unpaid_provider_absence_unverified', 'provider_read_denied',
                                'provider_read_failed'], true) ? $code : 'unpaid_local_identity_requires_review');
                        }
                    }
                } elseif (!(int) $row['migration_visible']) {
                    // The cleanup worker records these terminal states after confirming removal.
                    if (in_array($row['Status'], ['removebyadmin', 'removedbyadmin', 'removebyuser',
                        'refunded', 'Unsuccessful', 'removeTime', 'removevolume'], true)
                        && empty($row['source_panel_code']) && !SubscriptionInvoice::hasOpenTransfer($pdo, $row['id_invoice'])
                        && SubscriptionInvoice::stagedPending($pdo, $row) === null
                        && SubscriptionInvoice::pendingMutation($pdo, $row) === null) {
                        $report['outcomes']['historical']++;
                    } else {
                        $status = strtolower((string) $row['Status']);
                        $known = ['wallet_pending', 'processing', 'manual_review', 'pending',
                            'removed', 'deleted', 'cancel', 'removebyadmin', 'removedbyadmin', 'removebyuser',
                            'refunded', 'unsuccessful', 'removetime', 'removevolume'];
                        $block('invoice_status_requires_review_' . (in_array($status, $known, true) ? $status : 'other'));
                    }
                } else {
                    $observe($claims, (string) $panel['id'], Claims::INVOICE, $row);
                }
            }
            foreach ($manualRows as $row) {
                $linked = $row['source_invoice'] !== null;
                $report['total'][$linked ? 'linked_manual' : 'manual']++;
                if ($row['panel_code'] !== $panel['code_panel'] || $row['panel_name'] !== $panel['name_panel']) {
                    $block('panel_binding_unverified');
                } elseif ($linked) {
                    $origin = $byId[$row['source_invoice']] ?? [];
                    if (($origin['id_invoice'] ?? null) !== $row['source_invoice'] || $origin['username'] !== $row['username']) {
                        $block('linked_invoice_conflict');
                    }
                } else {
                    $manualOrders->execute([$row['id']]);
                    $orders = $manualOrders->fetch(PDO::FETCH_ASSOC);
                    if ((int) $orders['delivered'] > 0) {
                        $observe($claims, (string) $panel['id'], Claims::MANUAL, $row);
                    } elseif ((int) $orders['orders'] > 0 && (int) $orders['nonterminal'] === 0 && $row['provider_id'] === null) {
                        $report['outcomes']['historical']++;
                    } else {
                        $block('manual_sale_requires_review');
                    }
                }
            }
        }

        if ($report['reasons'] !== []) {
            ksort($report['reasons']);
            return ['status' => 'blocked'] + $report;
        }
        $digest = hash('sha256', serialize([$report['format'], $schema,
            $pdo->query('SELECT CONCAT(@@hostname,\':\',@@port)')->fetchColumn(), $report['total'], $report['outcomes'], $proofs]));
        if (!$apply) {
            return ['status' => $records === [] ? 'covered' : 'ready', 'digest' => $digest] + $report;
        }
        if (!hash_equals($expectedDigest, $digest)) {
            return ['status' => 'plan_changed'] + $report;
        }
        foreach ($records as [$claims, $kind, $row, $record]) {
            $claims->migrateLegacyRecord($kind, $row, $record);
        }
        $pdo->commit();
        return ['status' => 'applied', 'migrated' => count($records), 'digest' => $digest] + $report;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($apply) {
            $statement = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $statement->execute([$lock]);
        }
    }
}
