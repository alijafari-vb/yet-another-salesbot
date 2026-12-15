<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Core\Database\PdoQueries;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

/** Administrator projections. Callers authorize the administrator and select the owner context. */
final class CommercialReconciliationReport
{
    private const UNIT = 'toman';
    private const REPORT_AMOUNT = '^(0|[1-9][0-9]{0,18})([.][0-9]{1,6})?$';

    /** Existing manual ledger semantics, including retired delivered orders and missing attribution. */
    public static function receivables(PDO $pdo): array
    {
        try {
            return ['state' => 'available', 'source' => 'admin_manual_sale', 'unit' => self::UNIT,
                'totals' => ManualSalesPeople::reconcile($pdo)];
        } catch (RuntimeException) {
            return ['state' => 'unavailable', 'source' => 'admin_manual_sale', 'unit' => self::UNIT, 'totals' => null];
        }
    }

    /** Global/person totals remain separate from bounded lists. Use a caller snapshot for multi-read consistency. */
    public static function person(PDO $pdo, string $person, int $offset = 0, int $limit = 20): array
    {
        self::validateLimit($limit);
        if ($offset < 0 || $offset > 10000) {
            throw new InvalidArgumentException('commercial_invalid_offset');
        }
        $empty = ['person' => null, 'subscriptions' => [], 'orders' => [], 'more_subscriptions' => false, 'more_orders' => false];
        try {
            $dossier = ManualSalesPeople::dossier($pdo, $person);
            if ($dossier === null) {
                return ['state' => 'absent', 'unit' => self::UNIT] + $empty;
            }
            $subscriptions = ManualSalesPeople::dossierSubscriptions($pdo, $person, $offset, $limit + 1);
            $orders = ManualSalesPeople::dossierOrders($pdo, $person, offset: $offset, limit: $limit + 1);
            return ['state' => 'available', 'unit' => self::UNIT, 'person' => $dossier,
                'subscriptions' => array_slice($subscriptions, 0, $limit), 'orders' => array_slice($orders, 0, $limit),
                'more_subscriptions' => count($subscriptions) > $limit, 'more_orders' => count($orders) > $limit];
        } catch (RuntimeException) {
            return ['state' => 'unavailable', 'unit' => self::UNIT] + $empty;
        }
    }

    /** Cursor is the last returned checkout row ID. Totals apply only to the returned page. */
    public static function checkouts(PDO $pdo, string $owner, string $after = '0', int $limit = 20): array
    {
        return self::checkoutPage($pdo, $owner, $after, $limit, null);
    }

    /** Read one immutable checkout in the caller's authorized owner context. */
    public static function checkout(PDO $pdo, string $owner, string $checkout): array
    {
        self::validateReference($checkout, 32);
        $page = self::checkoutPage($pdo, $owner, '0', 2, $checkout);
        if ($page['state'] !== 'available') {
            return ['state' => $page['state'], 'checkout' => null];
        }
        return match (count($page['rows'])) {
            0 => ['state' => 'absent', 'checkout' => null],
            1 => ['state' => 'available', 'checkout' => $page['rows'][0]],
            default => ['state' => 'conflict', 'checkout' => null],
        };
    }

    private static function checkoutPage(PDO $pdo, string $owner, string $after, int $limit, ?string $checkout): array
    {
        self::validateReference($owner, 200);
        self::validateCursor($after);
        self::validateLimit($limit);
        $window = $limit + 1;
        $params = [$owner, $owner, $after];
        $criteria = '';
        if ($checkout !== null) {
            $criteria = ' AND checkout_id=? AND BINARY checkout_id=?';
            array_push($params, $checkout, $checkout);
        }
        $amount = self::REPORT_AMOUNT;
        try {
            $rows = (new PdoQueries($pdo))->fetchAll("WITH candidates AS (
                SELECT id, checkout_id, id_user, operation, op_key, final_price, wallet_amount, external_amount,
                    status, payment_order_id, settle_order_id, JSON_EXTRACT(IF(JSON_VALID(meta), meta, NULL), '$.invoice_id') AS invoice_json,
                    JSON_EXTRACT(IF(JSON_VALID(meta), meta, NULL), '$.invoice_panel') AS panel_json
                FROM checkout_order WHERE id_user=? AND BINARY id_user=? AND id>CAST(? AS UNSIGNED)$criteria
                ORDER BY id LIMIT $window
            ), evidence AS (
                SELECT c.*, CAST(j.id AS CHAR) AS journal_id, j.state AS journal_state,
                    (j.state='failed' AND BINARY j.last_error='national_stock_empty' AND
                        JSON_TYPE(JSON_EXTRACT(IF(JSON_VALID(j.target_state), j.target_state, NULL), '$.national_stock'))='BOOLEAN' AND
                        JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(j.target_state), j.target_state, NULL), '$.national_stock'))='true' AND
                        JSON_TYPE(JSON_EXTRACT(IF(JSON_VALID(j.target_state), j.target_state, NULL), '$.invoice_id'))='STRING' AND
                        BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(j.target_state), j.target_state, NULL), '$.invoice_id'))=BINARY i.id_invoice) AS stock_empty,
                    CAST(p.id AS CHAR) AS report_id, CAST(p.price AS CHAR) AS report_amount, p.payment_Status AS report_state,
                    p.direct_payment_done AS report_done, i.id_invoice AS invoice_id,
                    (c.final_price>=0 AND c.wallet_amount>=0 AND c.external_amount>=0 AND
                        CAST(c.wallet_amount AS DECIMAL(30,0))+CAST(c.external_amount AS DECIMAL(30,0))=c.final_price) AS funding_matches,
                    CASE WHEN c.status IN ('awaiting_payment','confirmed','completed','failed','expired','cancelled','resolved_credit')
                        AND c.final_price>=0 THEN c.final_price END AS commitment,
                    CASE WHEN BINARY p.payment_Status='paid' AND c.external_amount>0
                        AND CASE WHEN p.price REGEXP '$amount' THEN CAST(p.price AS DECIMAL(26,6)) END=c.external_amount
                        THEN c.external_amount END AS confirmed_external
                FROM (SELECT * FROM candidates ORDER BY id LIMIT $limit) c
                LEFT JOIN payment_fulfillment j ON j.id_order=c.payment_order_id AND BINARY j.id_order=BINARY c.payment_order_id
                LEFT JOIN Payment_report p ON p.id=j.payment_report_id AND BINARY j.operation_type=BINARY c.operation
                    AND BINARY p.id_order=BINARY c.payment_order_id AND BINARY p.id_user=BINARY c.id_user
                    AND BINARY p.id_invoice=BINARY c.op_key
                    AND NOT EXISTS (SELECT 1 FROM checkout_order rival WHERE rival.payment_order_id=c.payment_order_id
                        AND BINARY rival.payment_order_id=BINARY c.payment_order_id AND BINARY rival.id_user=BINARY c.id_user AND rival.id<>c.id)
                LEFT JOIN invoice i ON JSON_TYPE(c.invoice_json)='STRING' AND JSON_TYPE(c.panel_json)='STRING'
                    AND i.id_invoice=JSON_UNQUOTE(c.invoice_json) AND BINARY i.id_invoice=BINARY JSON_UNQUOTE(c.invoice_json)
                    AND BINARY i.Service_location=BINARY JSON_UNQUOTE(c.panel_json) AND BINARY i.id_user=BINARY c.id_user
            )
            SELECT e.*, CAST(COALESCE(SUM(commitment) OVER (),0) AS CHAR) AS commitment_total,
                CAST(COALESCE(SUM(confirmed_external) OVER (),0) AS CHAR) AS external_total,
                COUNT(commitment) OVER () AS commitment_count, COUNT(confirmed_external) OVER () AS external_count,
                (SELECT COUNT(*) FROM candidates)>$limit AS more
            FROM evidence e ORDER BY id", $params);
        } catch (PDOException) {
            return self::page('unavailable', [], false, null, null);
        }
        $projected = array_map(static function (array $row): array {
            $storedAmount = $row['report_amount'];
            $storedAmount = is_string($storedAmount) && preg_match('~\A' . substr(self::REPORT_AMOUNT, 1, -1) . '\z~', $storedAmount) === 1
                ? $storedAmount : null;
            $paymentState = match (true) {
                $row['confirmed_external'] !== null => 'verified',
                (bool) $row['funding_matches'] && (string) $row['external_amount'] === '0'
                    && (string) ($row['payment_order_id'] ?? '') === '' => 'not_applicable',
                $row['report_id'] === null && $row['journal_id'] !== null => 'unresolved',
                $row['report_id'] !== null && $row['report_state'] === 'paid' && $storedAmount !== null => 'conflict',
                default => 'unverified',
            };
            return ['cursor' => (string) $row['id'], 'checkout_id' => $row['checkout_id'], 'phase' => $row['status'],
                'operation' => $row['operation'], 'invoice_id' => $row['invoice_id'], 'recorded_final' => (string) $row['final_price'],
                'commitment' => $row['commitment'] === null ? null : (string) $row['commitment'],
                'planned_wallet' => (string) $row['wallet_amount'], 'planned_external' => (string) $row['external_amount'],
                'funding_matches' => (bool) $row['funding_matches'], 'settle_order_id' => $row['settle_order_id'],
                'payment' => ['state' => $paymentState, 'order_id' => $row['payment_order_id'], 'report_id' => $row['report_id'],
                    'journal_id' => $row['report_id'] === null ? null : $row['journal_id'],
                    'journal_state' => $row['report_id'] === null ? null : $row['journal_state'],
                    'recorded_amount' => $storedAmount, 'done' => $row['report_id'] === null ? null : (bool) $row['report_done'],
                    'known_stock_empty' => $row['report_id'] !== null && (bool) $row['stock_empty']]];
        }, $rows);
        $first = $rows[0] ?? [];
        return self::page('available', $projected, (bool) ($first['more'] ?? false),
            $projected === [] ? null : $projected[array_key_last($projected)]['cursor'],
            ['checkout_commitments' => $first['commitment_total'] ?? '0', 'verified_external' => $first['external_total'] ?? '0',
                'commitment_count' => (int) ($first['commitment_count'] ?? 0), 'verified_external_count' => (int) ($first['external_count'] ?? 0)]);
    }

    /** Exact recorded wallet amounts. The checkout filter reports only established namespaced references. */
    public static function wallet(PDO $pdo, string $owner, string $after = '0', int $limit = 20,
        ?string $checkout = null): array
    {
        self::validateReference($owner, 200);
        self::validateCursor($after);
        self::validateLimit($limit);
        $window = $limit + 1;
        $params = [$owner, $owner, $after];
        $criteria = '';
        $context = [];
        if ($checkout !== null) {
            $record = self::checkout($pdo, $owner, $checkout);
            if ($record['state'] !== 'available') {
                return self::page($record['state'], [], false, null, null) + ['checkout' => null];
            }
            $c = $record['checkout'];
            $context = ['checkout' => $c];
            $order = $c['payment']['order_id'];
            $criteria = " AND ((BINARY ref_table='checkout_order' AND BINARY ref_id=?
                    AND ((BINARY id_order=? AND id_order<>'') OR (BINARY id_order=? AND id_order<>'')))
                OR (BINARY category='refund' AND direction='credit' AND BINARY id_order=? AND id_order<>'' AND
                    ((BINARY ref_table='Payment_report' AND BINARY ref_id=?) OR (BINARY ref_table='invoice' AND BINARY ref_id=?))))";
            $boundOrder = $c['payment']['report_id'] === null ? null : $order;
            array_push($params, $checkout, $order, $c['settle_order_id'], $boundOrder, $boundOrder, $c['invoice_id']);
        }
        try {
            $rows = (new PdoQueries($pdo))->fetchAll("WITH candidates AS (
                SELECT id, direction, amount, category, id_order, ref_table, ref_id
                FROM wallet_ledger WHERE id_user=? AND BINARY id_user=? AND id>CAST(? AS UNSIGNED)$criteria ORDER BY id LIMIT $window
            ) SELECT CAST(id AS CHAR) AS row_id, direction, CAST(amount AS CHAR) AS amount, category, id_order, ref_table, ref_id,
                CAST(COALESCE(SUM(CASE WHEN direction='debit' AND amount>0 THEN amount END) OVER (),0) AS CHAR) AS debit,
                CAST(COALESCE(SUM(CASE WHEN direction='credit' AND amount>0 THEN amount END) OVER (),0) AS CHAR) AS credit,
                SUM(CASE WHEN amount<=0 OR direction NOT IN ('debit','credit') THEN 1 ELSE 0 END) OVER () AS unresolved,
                (SELECT COUNT(*) FROM candidates)>$limit AS more FROM (SELECT * FROM candidates ORDER BY id LIMIT $limit) page ORDER BY id", $params);
        } catch (PDOException) {
            return self::page('unavailable', [], false, null, null) + $context;
        }
        $first = $rows[0] ?? [];
        $totals = ['wallet_debit' => $first['debit'] ?? '0', 'wallet_credit' => $first['credit'] ?? '0',
            'unresolved' => (int) ($first['unresolved'] ?? 0)];
        $internal = array_flip(['row_id', 'debit', 'credit', 'unresolved', 'more']);
        $projected = array_map(static fn (array $row): array => ['cursor' => $row['row_id']] + array_diff_key($row, $internal), $rows);
        return self::page('available', $projected, (bool) ($first['more'] ?? false),
            $rows === [] ? null : $rows[array_key_last($rows)]['row_id'], $totals) + $context;
    }

    private static function page(string $state, array $rows, bool $more, ?string $cursor, ?array $totals): array
    {
        return ['state' => $state, 'unit' => self::UNIT, 'rows' => $rows, 'more' => $more,
            'next' => $more ? $cursor : null, 'page_totals' => $totals];
    }

    public static function validateReference(string $value, int $limit): void
    {
        if ($value === '' || strlen($value) > $limit || trim($value) !== $value || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new InvalidArgumentException('commercial_invalid_reference');
        }
    }

    private static function validateLimit(int $limit): void
    {
        if ($limit < 1 || $limit > 50) {
            throw new InvalidArgumentException('commercial_invalid_page_size');
        }
    }

    private static function validateCursor(string $after): void
    {
        if (preg_match('/\A(?:0|[1-9][0-9]{0,19})\z/', $after) !== 1
            || (strlen($after) === 20 && strcmp($after, '18446744073709551615') > 0)) {
            throw new InvalidArgumentException('commercial_invalid_cursor');
        }
    }
}
