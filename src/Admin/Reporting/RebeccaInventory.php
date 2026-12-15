<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Services\Panels\Drivers\Rebecca;
use PDO;
use RuntimeException;

final class RebeccaInventory
{
    private const LOCAL_LIMIT = 250;
    public const CLASSIFICATIONS = [
        'manual' => 'متصل به دفتر دستی',
        'bot' => 'متصل به سفارش ربات',
        'both' => 'اتصال مشترک تأییدشده',
        'conflict' => 'اتصال مبهم یا متعارض',
        'retired' => 'بازنشسته',
        'unbound' => 'اتصال محلی شناخته‌شده ندارد',
    ];
    public const REVIEW_REASONS = [
        'provider_duplicate' => 'رکورد تکراری یا نام‌های کاربری مشابه',
        'incomplete_local_evidence' => 'هویت محلی ناقص یا نامعتبر',
        'local_binding_conflict' => 'رکوردهای محلی ناسازگار',
    ];
    public const LOCAL_STATES = [
        'unverified' => 'شناسه یا شواهد محلی تأیید نشده',
        'conflict' => 'تعارض بین رکوردهای محلی',
        'retired' => 'سابقهٔ بازنشستگی',
        'recorded' => 'شناسهٔ ثبت‌شده در دادهٔ محلی',
    ];
    private const MANUAL_FIELDS = "x.id, x.panel_code, x.panel_name, x.username, x.provider_id, x.source_invoice, x.identity_hash,
        EXISTS (SELECT 1 FROM admin_manual_sale m WHERE m.subscription_id=x.id AND m.state='deleted'
            AND m.delivery_at IS NOT NULL) AS has_retired,
        EXISTS (SELECT 1 FROM admin_manual_sale m WHERE m.subscription_id=x.id AND m.state='delivered') AS has_active";
    private const ID_CACHE = "JSON_EXTRACT(IF(JSON_VALID(user_info),user_info,NULL),'$.panel_user_id')";
    private const NAME_CACHE = "JSON_EXTRACT(IF(JSON_VALID(user_info),user_info,NULL),'$.username')";
    private const ID_VALUE = 'JSON_UNQUOTE(' . self::ID_CACHE . ')';
    private const INVOICE_FIELDS = 'id_invoice, Service_location, username, Status, bottype, ' . self::ID_VALUE . ' AS provider_id,
        JSON_TYPE(' . self::ID_CACHE . ') AS id_type, JSON_TYPE(' . self::NAME_CACHE . ') AS name_type,
        JSON_UNQUOTE(' . self::NAME_CACHE . ') AS cached_name';
    private const INVOICE_CURRENT = [
        'active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold',
        'disabled', 'disablebyadmin', 'limited', 'expired', 'on_hold', 'disabledn',
    ];

    public static function panels(PDO $pdo): array
    {
        $rows = self::select($pdo, "SELECT code_panel, name_panel FROM marzban_panel
            WHERE type='rebecca' AND status='active' ORDER BY name_panel, id LIMIT 101");
        if (count($rows) > 100) throw new RuntimeException('inventory_panel_directory_limit');
        return array_values(array_filter($rows, static fn (array $panel): bool =>
            is_string($panel['code_panel']) && Rebecca::validInventoryPanelCode($panel['code_panel'])
            && is_string($panel['name_panel']) && $panel['name_panel'] !== ''));
    }

    public static function page(PDO $pdo, string $panelCode, int $offset = 0): array
    {
        return self::classify($pdo, Rebecca::rebeccaInventoryPage($pdo, $panelCode, $offset));
    }

    public static function account(PDO $pdo, string $panelCode, string $id): array
    {
        return self::classify($pdo, Rebecca::rebeccaInventoryAccount($pdo, $panelCode, $id));
    }

    public static function reviewReference(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9._-]{1,200}\z/', $value) === 1;
    }

    /** Link from an already authorized manual order or debtor dossier. No provider lookup. */
    public static function manualReviewUrl(PDO $pdo, string $reference): ?string
    {
        if (!ManualSales::validId($reference)) return null;
        $rows = self::select($pdo, "SELECT m.panel_code, m.panel_name FROM admin_manual_sale m
            JOIN marzban_panel p ON LOWER(p.code_panel)=LOWER(m.panel_code) AND p.type='rebecca' AND p.status='active'
            WHERE m.id=? LIMIT 2", [$reference]);
        $code = $rows[0]['panel_code'] ?? '';
        if (count($rows) !== 1 || !Rebecca::validInventoryPanelCode($code)) return null;
        $panel = Rebecca::rebeccaInventoryScope($pdo, $code);
        return $panel !== null && $panel['panel_name'] === $rows[0]['panel_name']
            ? self::reviewUrl($code, 'manual', $reference) : null;
    }

    public static function reviewUrl(string $code, string $kind, string $reference): string
    {
        return 'rebecca_inventory.php?' . http_build_query(['view' => 'claims', 'panel' => $code, 'source' => $kind, 'reference' => $reference]);
    }

    /** Match the existing ServiceSearch exact order syntax so a link cannot fall back to a text search. */
    public static function invoiceDocument(string $reference): ?string
    {
        return preg_match('/\A[A-Za-z0-9_-]{1,200}\z/', $reference) === 1
            ? 'invoice.php?q=' . rawurlencode('order:' . $reference) : null;
    }

    /** Most recent local orders for one exact subscription and panel, with no names or delivery data. */
    public static function accountOrders(PDO $pdo, string $code, string $name, string $subscription, int $offset = 0): array
    {
        $page = ManualSales::subscriptionOrders($pdo, $subscription, $offset, panel: ['code' => $code, 'name' => $name]);
        $orders = [];
        foreach ($page['rows'] as $row) {
            if (!ManualSales::validId($row['id'])) continue;
            $orders[] = ['reference' => $row['id'], 'phase' => self::recordedState($row['state']),
                'amount' => self::recordedAmount($row['amount']), 'paid_at' => $row['paid_at'],
                'ledger' => $row['ledger'],
                'kind' => self::recordedState($row['order_kind']), 'href' => self::reviewUrl($code, 'manual', $row['id'])];
        }
        return ['rows' => $orders, 'more' => $page['more']];
    }

    /** Existing order evidence on precisely the requested panel. Amounts are read as decimal text. */
    public static function orderEvidence(PDO $pdo, string $code, string $name, string $kind, string $reference): array
    {
        if (!self::reviewReference($reference) || !in_array($kind, ['manual', 'invoice'], true)
            || ($kind === 'manual' && !ManualSales::validId($reference))) {
            return ['state' => 'absent'];
        }
        if ($kind === 'invoice') {
            $rows = self::select($pdo, 'SELECT ' . self::INVOICE_FIELDS . ', price_product FROM invoice
                WHERE id_invoice=? AND BINARY id_invoice=BINARY ? LIMIT 2', [$reference, $reference]);
            if ($rows === []) return ['state' => 'absent'];
            if (count($rows) !== 1) return ['state' => 'conflict'];
            $row = $rows[0];
            if ($row['Service_location'] !== $name) return ['state' => 'scope_mismatch'];
            $provider = Rebecca::canonicalUserId($row['provider_id']);
            $valid = $provider !== null && self::validLocalRecord($row, $kind, $code, $name, $provider);
            return ['state' => 'found', 'reference' => $reference, 'kind' => $kind, 'phase' => self::recordedState($row['Status']),
                'amount' => self::recordedAmount($row['price_product']), 'paid_at' => null, 'subscription_id' => null,
                'invoice_id' => $row['bottype'] === ManualSales::INVOICE_TYPE ? null : $reference, 'recorded_subscription' => null,
                'provider_id' => $valid ? $provider : null];
        }

        $rows = self::select($pdo, 'SELECT m.panel_code AS order_code, m.panel_name AS order_panel, m.state, CAST(m.amount AS CHAR) AS amount,
            CAST(m.paid_at AS CHAR) AS paid_at, CAST(m.delivery_at AS CHAR) AS delivery_at, m.order_kind, m.subscription_id,
            s.id, s.panel_code, s.panel_name, s.provider_id,
            s.source_invoice, s.identity_hash FROM admin_manual_sale m LEFT JOIN admin_manual_subscription s ON s.id=m.subscription_id
            WHERE m.id=? AND BINARY m.id=BINARY ? LIMIT 2', [$reference, $reference]);
        if ($rows === []) return ['state' => 'absent'];
        if (count($rows) !== 1) return ['state' => 'conflict'];
        $row = $rows[0];
        if ($row['order_code'] !== $code || $row['order_panel'] !== $name) return ['state' => 'scope_mismatch'];
        $provider = Rebecca::canonicalUserId($row['provider_id']);
        $validSubscription = is_string($row['subscription_id']) && ManualSales::validId($row['subscription_id']);
        $hasSubscription = $validSubscription && $row['id'] === $row['subscription_id']
            && $row['panel_code'] === $code && $row['panel_name'] === $name;
        $valid = $hasSubscription && $provider !== null && self::validLocalRecord($row, $kind, $code, $name, $provider);
        return ['state' => 'found', 'reference' => $reference, 'kind' => $kind, 'phase' => self::recordedState($row['state']),
            'amount' => $row['amount'], 'paid_at' => $row['paid_at'], 'order_kind' => self::recordedState($row['order_kind']),
            'ledger' => ManualSales::orderLedger($row),
            'subscription_id' => $hasSubscription ? $row['id'] : null,
            'recorded_subscription' => ($hasSubscription || $row['id'] === null) && $validSubscription
                ? $row['subscription_id'] : null,
            'subscription_conflict' => !$hasSubscription && $row['id'] !== null,
            'invoice_id' => $hasSubscription && self::reviewReference($row['source_invoice']) ? $row['source_invoice'] : null,
            'provider_id' => $valid ? $provider : null];
    }

    /** Exact owner rows for bounded claim pages. Internal projection; cache and names are never exposed. */
    public static function claimOwners(PDO $pdo, array $manualIds, array $invoiceIds): array
    {
        $manual = $manualIds === [] ? [] : self::select($pdo, 'SELECT id, panel_code, panel_name, username, provider_id, source_invoice,
            identity_hash FROM admin_manual_subscription WHERE id IN (' . self::markers($manualIds) . ')', $manualIds);
        $invoices = $invoiceIds === [] ? [] : self::select($pdo, 'SELECT ' . self::INVOICE_FIELDS
            . ' FROM invoice WHERE id_invoice IN (' . self::markers($invoiceIds) . ')', $invoiceIds);
        return ['manual' => array_column($manual, null, 'id'), 'invoice' => array_column($invoices, null, 'id_invoice')];
    }

    public static function claimOwnerMatches(array $row, string $kind, string $code, string $name, string $id): bool
    {
        return self::validLocalRecord($row, $kind, $code, $name, $id)
            && ($kind === 'manual' ? $row['source_invoice'] === null
                : $row['bottype'] !== ManualSales::INVOICE_TYPE
                    && in_array(strtolower((string) $row['Status']), self::INVOICE_CURRENT, true));
    }

    /** Check known rival local bindings in the same bounded batch without looking up by username. */
    public static function claimCorroboration(PDO $pdo, string $code, string $name, array $ids): ?array
    {
        if ($ids === []) return [];
        $candidates = self::candidates($pdo, $code, $name, $ids, []);
        if ($candidates === null) return null;
        [$manual, $invoices] = $candidates;
        $result = [];
        foreach ($ids as $id) {
            $result[$id] = self::localEvidence(['id' => $id, 'username' => '', 'status' => null], $manual, $invoices, $code, $name, false);
        }
        return $result;
    }

    public static function isRetiredPhase(?string $phase): bool
    {
        return in_array(strtolower($phase ?? ''), ['deleted', 'removebyadmin', 'removedbyadmin', 'removebyuser', 'refunded'], true);
    }

    private static function recordedState(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[A-Za-z_]{1,24}\z/', $value) === 1 ? $value : null;
    }

    private static function recordedAmount(mixed $value): ?string
    {
        return is_string($value) && strlen($value) <= 200 && preg_match('/\A-?[0-9]+(?:\.[0-9]+)?\z/', $value) === 1
            ? $value : null;
    }

    /** Page through scoped local records. Recorded IDs remain unverified at the provider in this view. */
    public static function localPage(PDO $pdo, string $panelCode, string $source, int $offset = 0): array
    {
        if (!in_array($source, ['manual', 'invoice'], true) || $offset < 0 || $offset > Rebecca::INVENTORY_MAX_OFFSET) {
            return ['ok' => false, 'reason' => 'invalid_page'];
        }
        $scope = Rebecca::rebeccaInventoryScope($pdo, $panelCode);
        if ($scope === null) return ['ok' => false, 'reason' => 'panel_unavailable'];

        $name = $scope['panel_name'];
        $limit = Rebecca::INVENTORY_PAGE_SIZE;
        $window = $limit + 1;
        if ($source === 'manual') {
            $rows = self::select($pdo, 'SELECT ' . self::MANUAL_FIELDS . " FROM admin_manual_subscription x
                WHERE x.panel_code=? OR x.panel_name=? ORDER BY x.id LIMIT $window OFFSET $offset", [$panelCode, $name]);
        } else {
            $rows = self::select($pdo, 'SELECT ' . self::INVOICE_FIELDS . " FROM invoice
                WHERE Service_location=? ORDER BY id_invoice LIMIT $window OFFSET $offset", [$name]);
        }
        $result = ['ok' => true] + $scope + ['source' => $source, 'offset' => $offset, 'limit' => $limit,
            'more' => count($rows) > $limit, 'records' => []];
        if ($rows === []) return $result;
        $rows = array_slice($rows, 0, $limit);
        $ids = $names = [];
        foreach ($rows as $row) {
            $id = Rebecca::canonicalUserId($row['provider_id']);
            if ($id === null || !self::validLocalRecord($row, $source, $panelCode, $name, $id)) continue;
            $ids[] = $id;
            if (self::validLocalUsername($row['username'])) $names[] = strtolower($row['username']);
        }
        $candidates = $ids === [] ? [[], []] : self::candidates($pdo, $panelCode, $name, array_values(array_unique($ids)),
            array_values(array_unique($names)));
        if ($candidates === null) return ['ok' => false, 'reason' => 'local_evidence_limit'];
        [$manual, $invoices] = $candidates;
        foreach ($rows as $row) {
            $id = Rebecca::canonicalUserId($row['provider_id']);
            $valid = $id !== null && self::validLocalRecord($row, $source, $panelCode, $name, $id);
            $state = 'unverified';
            $reason = 'incomplete_local_evidence';
            if ($valid) {
                $evidence = self::localEvidence(['id' => $id,
                    'username' => self::validLocalUsername($row['username']) ? $row['username'] : '', 'status' => null],
                    $manual, $invoices, $panelCode, $name, false);
                $state = match ($evidence['classification']) {
                    'conflict', 'retired' => $evidence['classification'],
                    'unbound' => 'unverified',
                    default => 'recorded',
                };
                $reason = $state === 'unverified' ? 'incomplete_local_evidence' : $evidence['review_reason'];
            }
            $reference = $source === 'manual' ? $row['id'] : $row['id_invoice'];
            $result['records'][] = [
                'reference' => is_string($reference) && preg_match('/\A[A-Za-z0-9._-]{1,200}\z/', $reference) ? $reference : null,
                'provider_id' => $id, 'can_verify' => $valid && $state !== 'unverified', 'state' => $state, 'review_reason' => $reason,
            ];
        }
        return $result;
    }

    private static function classify(PDO $pdo, array $response): array
    {
        if (!$response['ok'] || $response['accounts'] === []) return $response;

        $code = $response['panel_code'];
        $name = $response['panel_name'];
        $ids = array_column($response['accounts'], 'id');
        $names = array_map('strtolower', array_column($response['accounts'], 'username'));
        $candidates = self::candidates($pdo, $code, $name, array_values(array_unique($ids)), array_values(array_unique($names)));
        if ($candidates === null) return ['ok' => false, 'reason' => 'local_evidence_limit'];
        [$manual, $invoices] = $candidates;

        $idCounts = array_count_values($ids);
        $nameCounts = array_count_values($names);
        $response['accounts'] = array_map(static function (array $account) use ($manual, $invoices, $code, $name, $idCounts, $nameCounts): array {
            $lower = strtolower($account['username']);
            $ambiguous = $idCounts[$account['id']] > 1 || $nameCounts[$lower] > 1;
            return $account + self::localEvidence($account, $manual, $invoices, $code, $name, $ambiguous);
        }, $response['accounts']);
        return $response;
    }

    private static function candidates(PDO $pdo, string $code, string $name, array $ids, array $names): ?array
    {
        $idMarks = self::markers($ids);
        $nameMarks = $names === [] ? 'NULL' : self::markers($names);
        $max = self::LOCAL_LIMIT + 1;
        $manual = self::select($pdo, 'SELECT ' . self::MANUAL_FIELDS . " FROM admin_manual_subscription x
            WHERE (x.panel_code=? OR x.panel_name=?)
            AND (x.provider_id IN ($idMarks) OR LOWER(x.username) IN ($nameMarks)) LIMIT $max", [$code, $name, ...$ids, ...$names]);
        if (count($manual) > self::LOCAL_LIMIT) return null;

        $sourceIds = array_values(array_unique(array_filter(array_column($manual, 'source_invoice'), self::validInvoiceId(...))));
        $sourceCondition = $sourceIds === [] ? '' : ' OR id_invoice IN (' . self::markers($sourceIds) . ')';
        // Include name-only evidence without selecting the private cache payload.
        $invoices = self::select($pdo, 'SELECT ' . self::INVOICE_FIELDS . " FROM invoice WHERE (Service_location=?$sourceCondition)
            AND (" . self::ID_VALUE . " IN ($idMarks) OR LOWER(username) IN ($nameMarks)$sourceCondition) LIMIT $max",
            [$name, ...$sourceIds, ...$ids, ...$names, ...$sourceIds]);
        return count($invoices) > self::LOCAL_LIMIT ? null : [$manual, $invoices];
    }

    private static function localEvidence(array $account, array $manual, array $invoices, string $code, string $name, bool $ambiguous): array
    {
        $id = $account['id'];
        $username = strtolower($account['username']);
        $local = $bot = $mirrors = $source = [];
        $retired = $account['status'] === 'deleted';
        $reason = $ambiguous ? 'provider_duplicate' : null;

        foreach ($manual as $row) {
            if ($row['provider_id'] !== $id && ($username === '' || strtolower((string) $row['username']) !== $username)) continue;
            $reference = $row['source_invoice'];
            if (self::validInvoiceId($reference)) $source[] = $reference;
            if (!self::validLocalRecord($row, 'manual', $code, $name, $id)) {
                $reason ??= 'incomplete_local_evidence';
                continue;
            }
            $retired = $retired || ((bool) $row['has_retired'] && !(bool) $row['has_active']);
            $local[] = $row;
        }

        foreach ($invoices as $row) {
            if ($row['provider_id'] !== $id && ($username === '' || strtolower((string) $row['username']) !== $username)
                && !in_array($row['id_invoice'], $source, true)) continue;
            $retired = $retired || self::isRetiredPhase($row['Status']);
            if (!self::validLocalRecord($row, 'invoice', $code, $name, $id)) {
                $reason ??= 'incomplete_local_evidence';
                continue;
            }
            if ($row['bottype'] === ManualSales::INVOICE_TYPE) {
                $mirrors[] = $row['id_invoice'];
            } else {
                $bot[] = $row['id_invoice'];
            }
        }

        $manualId = $local[0]['id'] ?? null;
        $manualSource = $local[0]['source_invoice'] ?? null;
        $invoiceId = $bot[0] ?? null;
        if ($reason !== null || count($local) > 1 || count($bot) > 1 || count($mirrors) > 1
            || ($mirrors !== [] && $mirrors[0] !== $manualSource)
            || ($manualId !== null && $invoiceId !== null && $manualSource !== $invoiceId)
            || ($manualSource !== null && $bot === [] && $mirrors === [])) {
            return ['classification' => 'conflict', 'review_reason' => $reason ?? 'local_binding_conflict',
                'retired_evidence' => $retired, 'manual_id' => null, 'invoice_id' => null];
        }
        $classification = match (true) {
            $retired => 'retired',
            $manualId !== null && $invoiceId !== null => 'both',
            $manualId !== null => 'manual',
            $invoiceId !== null => 'bot',
            default => 'unbound',
        };
        return ['classification' => $classification, 'review_reason' => null, 'retired_evidence' => $retired,
            'manual_id' => $manualId, 'invoice_id' => $invoiceId];
    }

    private static function validLocalRecord(array $row, string $source, string $code, string $name, string $id): bool
    {
        if ($row['provider_id'] !== $id) return false;
        if ($source === 'manual') {
            return $row['panel_code'] === $code && $row['panel_name'] === $name
                && is_string($row['id']) && ManualSales::validId($row['id'])
                && ($row['source_invoice'] === null || self::validInvoiceId($row['source_invoice']))
                && ($row['identity_hash'] === null || $row['identity_hash'] === hash('sha256', 'provider:' . $id));
        }
        return $row['Service_location'] === $name && self::validInvoiceId($row['id_invoice'])
            && in_array($row['id_type'], ['STRING', 'INTEGER'], true)
            && (in_array($row['name_type'], [null, 'NULL'], true)
                || ($row['name_type'] === 'STRING' && $row['cached_name'] === $row['username']))
            && (in_array(strtolower((string) $row['Status']), self::INVOICE_CURRENT, true) || self::isRetiredPhase($row['Status']));
    }

    private static function validLocalUsername(mixed $name): bool
    {
        return is_string($name) && preg_match('/\A[A-Za-z0-9._@-]{3,32}\z/', $name) === 1;
    }

    private static function validInvoiceId(mixed $id): bool
    {
        return is_string($id) && $id !== '' && strlen($id) <= 200 && !preg_match('/[\x00-\x20\x7f]/', $id);
    }

    private static function markers(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    private static function select(PDO $pdo, string $sql, array $params = []): array
    {
        $stmt = $pdo->prepare($sql);
        if ($stmt === false || !$stmt->execute($params)) throw new RuntimeException('inventory_local_read_failed');
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
