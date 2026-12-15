<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use Faoxima\Services\Subscriptions\SubscriptionCleanup;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use PDO;
use RuntimeException;

/** Historical claims and independently recorded local evidence. No provider or writer calls. */
final class RebeccaClaimReview
{
    public const STATES = [
        'reserved' => 'رزرو شده',
        'attempted' => 'تلاش ثبت شده',
        'observed' => 'شناسه مشاهده شده',
        'review' => 'نیازمند بازبینی',
        'confirmed' => 'تأیید ثبت‌شده',
        'rejected' => 'رد شده',
        'retiring' => 'در حال بازنشستگی',
        'retired' => 'بازنشسته',
    ];

    private const TABLE = 'rebecca_account_claim';
    private const FIELDS = 'owner_kind, owner_id, panel_id, binding, alias, username, provider_id, state,
        CAST(attempted_at AS CHAR) AS attempted_at, CAST(updated_at AS CHAR) AS updated_at';
    private const JOURNAL_LIMIT = 8;
    private const JOURNALS = [
        'admin_manual_sale_payment' => ['sale_id', 'revision', 'action'],
        'admin_manual_sale' => ['id', 'subscription_id', 'panel_code', 'panel_name', 'state', 'created_at'],
        'admin_manual_subscription_rename' => ['id', 'subscription_id', 'panel_id', 'panel_code', 'panel_name', 'binding', 'provider_id', 'state', 'updated_at'],
        'renewal_operation' => ['id', 'op_id', 'source', 'ref', 'service_key', 'name_panel', 'id_invoice', 'state', 'target_state', 'finalize_state'],
        'queued_renewal' => ['id', 'id_invoice', 'id_user', 'name_panel', 'code_panel', 'status', 'fulfillment'],
        'payment_fulfillment' => ['id', 'id_order', 'operation_type', 'state', 'target_state'],
        'cancel_service' => ['id', 'id_invoice', 'id_user', 'status', 'panel_user_id'],
        'service_other' => ['id', 'id_user', 'type', 'status', 'value'],
        'invoice' => ['id_invoice', 'id_user', 'Service_location', 'username', 'notifctions'],
    ];

    public static function page(
        PDO $pdo, string $code, int $offset = 0, string $status = 'all', ?string $account = null,
        string $kind = 'manual', ?string $reference = null, int $orderOffset = 0
    ): array {
        if ($offset < 0 || $offset > Rebecca::INVENTORY_MAX_OFFSET || ($status !== 'all' && !isset(self::STATES[$status]))
            || $orderOffset < 0 || $orderOffset > Rebecca::INVENTORY_MAX_OFFSET || ($orderOffset !== 0 && $account === null)
            || ($account !== null && Rebecca::canonicalUserId($account) !== $account) || !in_array($kind, ['manual', 'invoice'], true)
            || ($reference !== null && (!RebeccaInventory::reviewReference($reference) || $account !== null
                || ($kind === 'manual' && !ManualSales::validId($reference))))) {
            return ['ok' => false, 'reason' => 'invalid_review'];
        }
        $panel = self::panel($pdo, $code);
        if ($panel === null) return ['ok' => false, 'reason' => 'panel_unavailable'];
        $schema = self::claimSchema($pdo);
        $order = $reference === null ? null : RebeccaInventory::orderEvidence($pdo, $code, $panel['name_panel'], $kind, $reference);
        if ($kind === 'manual' && isset($order['invoice_id'])) {
            $source = RebeccaInventory::orderEvidence($pdo, $code, $panel['name_panel'], 'invoice', $order['invoice_id']);
            if ($source['state'] !== 'found' || $source['provider_id'] !== $order['provider_id']) {
                $order['subscription_conflict'] = true;
                $order['invoice_id'] = null;
            } elseif ($order['provider_id'] === null) {
                $order['invoice_id'] = null;
            }
        }
        $claims = $schema === 'ready' ? self::claims($pdo, $panel['id'], $offset, $status, $account, $order) : [];
        $limit = Rebecca::INVENTORY_PAGE_SIZE;
        $more = count($claims) > $limit;
        $claims = array_slice($claims, 0, $limit);
        $ids = ['manual' => [], 'invoice' => []];
        $providerIds = [];
        foreach ($claims as $claim) {
            if ($claim['panel_id'] === $panel['id'] && $claim['binding'] === $panel['binding']
                && RebeccaInventory::reviewReference($claim['owner_id'])) {
                $ids[$claim['owner_kind']][] = $claim['owner_id'];
                if ($claim['state'] === 'confirmed' && ($providerId = Rebecca::canonicalUserId($claim['provider_id'])) !== null) {
                    $providerIds[] = $providerId;
                }
            }
        }
        if (($order['subscription_id'] ?? null) !== null) $ids['manual'][] = $order['subscription_id'];
        if ($account !== null) $providerIds[] = $account;
        if (isset($order['provider_id'])) $providerIds[] = $order['provider_id'];
        $corroboration = RebeccaInventory::claimCorroboration($pdo, $code, $panel['name_panel'], array_values(array_unique($providerIds)));
        $localAccount = $account === null ? null : ($corroboration[$account] ?? ['classification' => 'limit']);
        $selectedSub = $localAccount['manual_id'] ?? null;
        if ($selectedSub !== null) $ids['manual'][] = $selectedSub;
        $owners = RebeccaInventory::claimOwners($pdo, array_values(array_unique($ids['manual'])),
            array_values(array_unique($ids['invoice'])));
        $markers = RebeccaInventoryAdoption::reviewMarkers($pdo, array_values(array_unique($ids['manual'])));

        $links = [];
        $people = null;
        $review = null;
        $rows = [];
        foreach ($claims as $claim) {
            $owner = $owners[$claim['owner_kind']][$claim['owner_id']] ?? null;
            $rows[] = self::record($claim, $panel, $owner, $markers['markers'], $corroboration);
        }
        if ($reference !== null && $order['state'] === 'found') {
            $order['evidence'] = self::orderStatus($order, $rows,
                $corroboration[$order['provider_id']] ?? null);
            if ($order['evidence'] === 'verified') {
                $links = $rows[0]['links'];
                if ($order['subscription_id'] !== null) {
                    $links['سفارش دستی'] = 'manual_sales.php?order=' . rawurlencode($order['reference']);
                }
            } else {
                // A manual order may have rival direct and invoice claims. Withhold all projected links.
                foreach ($rows as &$row) {
                    $row['links'] = [];
                    if ($order['evidence'] === 'mismatch') $row['can_probe'] = false;
                }
                unset($row);
            }
            $review = self::reviewOrder($pdo, $panel, $order, $markers);
            if ($order['recorded_subscription'] !== null && in_array($order['evidence'], ['verified', 'historical', 'retired'], true)) {
                $people = self::people($pdo, $order['subscription_id'], $order['reference'], $order['recorded_subscription']);
            }
        } elseif ($account !== null) {
            $review = self::reviewAccount($pdo, $panel, $account, $rows, $localAccount, $markers, $orderOffset);
            if ($selectedSub !== null && $review['state'] === 'observed') {
                $people = self::people($pdo, $selectedSub);
            }
        }

        return ['ok' => true, 'panel_name' => $panel['name_panel'], 'schema' => $schema, 'marker_schema' => $markers['state'],
            'rows' => $rows, 'more' => $more, 'order' => $order, 'links' => $links, 'people' => $people, 'review' => $review];
    }

    private static function panel(PDO $pdo, string $code): ?array
    {
        $scope = Rebecca::rebeccaInventoryScope($pdo, $code);
        if ($scope === null) return null;
        $rows = self::select($pdo, "SELECT CAST(id AS CHAR) AS id, code_panel, name_panel, url_panel
            FROM marzban_panel WHERE LOWER(code_panel)=LOWER(?) AND type='rebecca' AND status='active' LIMIT 2", [$code]);
        $row = $rows[0] ?? null;
        if (count($rows) !== 1 || $row['code_panel'] !== $code || $row['name_panel'] !== $scope['panel_name']
            || Rebecca::canonicalUserId($row['id']) !== $row['id'] || !is_string($row['url_panel'])) return null;
        // The admitted CORE-044 tuple is exact. Never emit its origin or digest.
        $binding = hash('sha256', json_encode([$row['id'], $code, $row['name_panel'], Rebecca::rebeccaGetBaseUrl($row['url_panel'])],
            JSON_THROW_ON_ERROR));
        return ['id' => $row['id'], 'code_panel' => $code, 'name_panel' => $row['name_panel'], 'binding' => $binding];
    }

    private static function claimSchema(PDO $pdo): string
    {
        try {
            return RebeccaAccountClaims::available($pdo) ? 'ready' : 'absent';
        } catch (RuntimeException $error) {
            if ($error->getMessage() === 'rebecca_claim_schema_incompatible') return 'incompatible';
            throw $error;
        }
    }

    private static function claims(PDO $pdo, string $panelId, int $offset, string $status, ?string $id, ?array $order): array
    {
        if ($order !== null) {
            if ($order['state'] !== 'found') return [];
            $params = $or = [];
            foreach (['manual' => $order['subscription_id'], 'invoice' => $order['invoice_id']] as $kind => $ref) {
                if ($ref === null) continue;
                $or[] = '(owner_kind=? AND owner_id=?)';
                $params[] = $kind;
                $params[] = $ref;
            }
            return $or === [] ? [] : self::select($pdo, 'SELECT ' . self::FIELDS . ' FROM ' . self::TABLE
                . ' WHERE ' . implode(' OR ', $or) . ' ORDER BY owner_kind, owner_id LIMIT 2', $params);
        }
        $where = 'panel_id=?';
        $params = [$panelId];
        if ($id !== null) {
            $where .= ' AND provider_id=?';
            $params[] = $id;
            $offset = 0;
        } elseif ($status !== 'all') {
            $where .= ' AND state=?';
            $params[] = $status;
        }
        $limit = Rebecca::INVENTORY_PAGE_SIZE + 1;
        return self::select($pdo, 'SELECT ' . self::FIELDS . ' FROM ' . self::TABLE
            . " WHERE $where ORDER BY owner_kind, owner_id LIMIT $limit OFFSET $offset", $params);
    }

    private static function record(array $claim, array $panel, ?array $owner, array $markers, ?array $corroboration): array
    {
        $sameBinding = $claim['panel_id'] === $panel['id'] && $claim['binding'] === $panel['binding'];
        if (!$sameBinding) {
            return ['state' => null, 'evidence' => 'scope_mismatch', 'reference' => null, 'owner_kind' => $claim['owner_kind'],
                'provider_id' => null, 'attempted_at' => null, 'updated_at' => null, 'can_probe' => false, 'marker' => null, 'links' => []];
        }
        $kind = $claim['owner_kind'];
        $ref = RebeccaInventory::reviewReference($claim['owner_id']) ? $claim['owner_id'] : null;
        $id = Rebecca::canonicalUserId($claim['provider_id']);
        $state = $claim['state'];
        $nameMatches = preg_match('/\A[A-Za-z0-9._@-]{3,32}\z/', $claim['username']) === 1
            && $claim['alias'] === strtolower($claim['username']);
        $marker = $kind === 'manual' ? ($markers[$ref] ?? null) : null;
        $markerMatches = $marker !== null && $id !== null && RebeccaInventoryAdoption::markerMatches($marker, $panel['code_panel'], $id);
        $localMatches = $id !== null && $owner !== null && $owner['username'] === $claim['username']
            && RebeccaInventory::claimOwnerMatches($owner, $kind, $panel['code_panel'], $panel['name_panel'], $id);
        $local = $corroboration[$id] ?? null;
        $evidence = match (true) {
            !$nameMatches || $ref === null || ($kind === 'manual' && !ManualSales::validId($ref))
                || ($claim['provider_id'] !== null && $id === null) || ($marker !== null && !$markerMatches) => 'mismatch',
            $state === 'retired' => 'retired',
            $state !== 'confirmed' => 'unresolved',
            $owner === null => 'owner_absent',
            !$localMatches || $claim['attempted_at'] === null || $claim['attempted_at'] === '0' => 'mismatch',
            $corroboration === null => 'local_limit',
            ($local['classification'] ?? null) === 'retired' => 'retired',
            ($local[$kind === 'manual' ? 'manual_id' : 'invoice_id'] ?? null) !== $ref => 'mismatch',
            default => 'verified',
        };
        $links = [];
        if ($evidence === 'verified') {
            if ($kind === 'manual') {
                $links['بازبینی حساب در دفتر محلی'] = 'rebecca_inventory.php?' . http_build_query(
                    ['view' => 'claims', 'panel' => $panel['code_panel'], 'claim_id' => $id]);
            } elseif (($document = RebeccaInventory::invoiceDocument($ref)) !== null) {
                $links['سفارش ربات'] = $document;
            }
        }
        return ['state' => $state, 'evidence' => $evidence, 'reference' => $ref, 'owner_kind' => $kind, 'provider_id' => $id,
            'attempted_at' => $claim['attempted_at'], 'updated_at' => $claim['updated_at'], 'can_probe' => $id !== null && $nameMatches,
            'marker' => $marker === null ? null : ($markerMatches ? 'recorded' : 'mismatch'), 'links' => $links];
    }

    private static function orderStatus(array $order, array $rows, ?array $local): string
    {
        if (($order['subscription_conflict'] ?? false) || ($local['classification'] ?? null) === 'conflict') return 'mismatch';
        if (RebeccaInventory::isRetiredPhase($order['phase'])) return 'retired';
        if ($rows === []) return 'historical';
        if (count($rows) > 1) return 'mismatch';
        $claim = $rows[0];
        if ($claim['evidence'] !== 'verified') return $claim['evidence'];
        if ($order['provider_id'] !== $claim['provider_id']) return 'mismatch';
        return 'verified';
    }

    private static function reviewOrder(PDO $pdo, array $panel, array $order, array $markers): array
    {
        $state = match ($order['evidence']) {
            'verified' => 'observed',
            'retired' => 'retired',
            'mismatch', 'scope_mismatch' => 'conflict',
            default => 'unverified',
        };
        $manual = $order['kind'] === 'manual' ? $order['reference'] : null;
        $sub = $state === 'conflict' ? null : $order['subscription_id'];
        $invoice = $state === 'conflict' ? null : $order['invoice_id'];
        $id = $state === 'conflict' ? null : $order['provider_id'];
        $links = [];
        if ($manual !== null && $order['subscription_id'] !== null && !RebeccaInventory::isRetiredPhase($order['phase'])) {
            $links['سفارش ثبت‌شدهٔ دستی'] = 'manual_sales.php?order=' . rawurlencode($manual);
        } elseif ($manual === null && ($document = RebeccaInventory::invoiceDocument($order['reference'])) !== null) {
            $links['سفارش ثبت‌شدهٔ ربات'] = $document;
        }
        if ($id !== null) $links['بازبینی حساب در دفتر محلی'] = 'rebecca_inventory.php?' . http_build_query(
            ['view' => 'claims', 'panel' => $panel['code_panel'], 'claim_id' => $id]);
        return ['state' => $state, 'provider_id' => $id, 'local_links' => $links,
            'subscription' => $sub, 'invoice' => $invoice, 'orders' => null,
            'order_ledger' => $manual === null ? null : ($order['ledger'] ?? null),
            'marker' => RebeccaInventoryAdoption::provenance($markers, $sub, $panel['code_panel'], $id),
            'effects' => self::effects($pdo, $panel, $sub, $invoice, $id, $manual, $order['order_kind'] ?? null)];
    }

    private static function reviewAccount(PDO $pdo, array $panel, string $id, array $rows, array $local, array $markers, int $orderOffset): array
    {
        $state = match (true) {
            $local['classification'] === 'conflict' || count($rows) > 1
                || in_array($rows[0]['evidence'] ?? null, ['mismatch', 'scope_mismatch'], true) => 'conflict',
            $local['classification'] === 'retired' || ($rows[0]['evidence'] ?? null) === 'retired' => 'retired',
            $local['classification'] === 'limit' || ($rows !== [] && $rows[0]['evidence'] !== 'verified') => 'unverified',
            $local['classification'] === 'unbound' => 'absent',
            default => 'observed',
        };
        $code = $panel['code_panel'];
        $sub = in_array($state, ['observed', 'retired'], true) ? ($local['manual_id'] ?? null) : null;
        $invoice = in_array($state, ['observed', 'retired'], true) ? ($local['invoice_id'] ?? null) : null;
        $links = $invoice === null || !RebeccaInventory::reviewReference($invoice) ? []
            : ['بازبینی سفارش ثبت‌شدهٔ ربات' => RebeccaInventory::reviewUrl($code, 'invoice', $invoice)];
        return ['state' => $state, 'provider_id' => $id, 'local_links' => $links, 'subscription' => $sub, 'invoice' => $invoice,
            'orders' => $sub === null ? null : RebeccaInventory::accountOrders($pdo, $code, $panel['name_panel'], $sub, $orderOffset),
            'marker' => RebeccaInventoryAdoption::provenance($markers, $sub, $code, $id),
            'effects' => $sub === null && $invoice === null ? [] : self::effects($pdo, $panel, $sub, $invoice, $id)];
    }

    /**
     * Read persisted journal metadata only. An exact historical order is enough for its own payment
     * entries. Service effects need an independent panel/binding/provider proof.
     */
    private static function effects(
        PDO $pdo, array $panel, ?string $sub, ?string $invoice, ?string $id, ?string $order = null, ?string $orderKind = null
    ): array {
        $columns = self::journalColumns($pdo);
        $effects = [];
        if ($order !== null) {
            $effects['manual_payment'] = self::journal($pdo, $columns, 'admin_manual_sale_payment',
                "SELECT action AS phase FROM admin_manual_sale_payment WHERE sale_id=? ORDER BY revision DESC LIMIT 9",
                [$order], static fn (array $row): string => in_array($row['phase'], ['received', 'reversed'], true)
                    ? $row['phase'] : 'unverified');
        }
        if ($sub === null && $invoice === null) return $effects;
        $name = $panel['name_panel'];
        $code = $panel['code_panel'];
        $expected = $id === null ? null : ['binding' => $panel['binding'], 'id' => $id];
        $actor = null;
        $invoiceProof = null;
        if ($invoice !== null && isset($columns['invoice'])) {
            $record = RebeccaInventory::orderEvidence($pdo, $code, $name, 'invoice', $invoice);
            // A manual order's source invoice is a pointer. Check its panel and stable ID independently.
            if ($record['state'] === 'found' && ($order === null || $record['provider_id'] === $id)) {
                $rows = self::select($pdo, "SELECT id_user AS actor, username, notifctions FROM invoice
                    WHERE id_invoice=? AND BINARY id_invoice=? AND BINARY Service_location=? LIMIT 2", [$invoice, $invoice, $name]);
                $source = count($rows) === 1 ? $rows[0] : null;
                if ($source !== null) {
                    $actor = (string) $source['actor'];
                    if ($expected !== null && $record['provider_id'] === $id && $actor !== '') {
                        $invoiceProof = ['invoice' => $invoice, 'actor' => $actor] + $expected;
                    }
                    $effects += self::invoiceAttempts($invoice, $source + ['Service_location' => $name], $invoiceProof);
                }
            }
        }

        $target = 'IF(JSON_VALID(target_state),target_state,NULL)';
        $proof = "JSON_EXTRACT($target,'$._rebecca')";
        // The writer's inv: key truncates at 191 characters. Keep its full invoice ID and exact panel as independent discriminators.
        $service = ReservationStore::serviceKey($invoice ?? $sub, '', '');
        $open = "(state IN ('applying','uncertain','reconciling','manual_review') OR (state='verified' AND finalize_state='pending'))";
        $where = $invoice === null ? "(id_invoice IS NULL OR id_invoice='') AND BINARY source=?"
            : 'BINARY id_invoice=?';
        $params = [$service, $service, $name, $invoice ?? ManualSaleProvisioning::SOURCE];
        $renewalState = static function (array $row) use ($id, $invoice, $invoiceProof): string {
            $stable = json_decode($row['stable'] ?? 'null', true);
            if ($id === null || $stable === null) return 'unverified';
            if ($stable !== $id) return 'conflict';
            return self::effectState($row, $invoice === null ? true : self::proofMatches($row['proof'], $invoiceProof));
        };
        $renewal = "SELECT op_id, ref, source, service_key, name_panel, id_invoice, $proof AS proof,
            JSON_EXTRACT($target,'$._rebecca_provider_id') AS stable, CASE WHEN $open THEN 'pending'
            WHEN state='verified' THEN 'observed' WHEN state IN ('failed','rejected') THEN 'failed'
            ELSE 'unverified' END AS phase FROM renewal_operation";
        $effects['renewal'] = self::journal($pdo, $columns, 'renewal_operation',
            "$renewal WHERE service_key=? AND BINARY service_key=? AND BINARY name_panel=? AND $where AND $open ORDER BY id DESC LIMIT 9",
            $params, $renewalState);
        if ($orderKind === 'renew') {
            $effects['order_renewal'] = self::journal($pdo, $columns, 'renewal_operation',
                "$renewal WHERE op_id=? AND BINARY op_id=? LIMIT 2", [$order, $order],
                static fn (array $row): string => $row['ref'] === $order && $row['source'] === ManualSaleProvisioning::SOURCE
                    && $row['service_key'] === $service && $row['name_panel'] === $name
                    && ($row['id_invoice'] === '' ? null : $row['id_invoice']) === $invoice ? $renewalState($row) : 'conflict');
        }
        if ($sub !== null) {
            $effects['manual_order'] = self::journal($pdo, $columns, 'admin_manual_sale',
                "SELECT 'pending' AS phase FROM admin_manual_sale WHERE subscription_id=?
                 AND BINARY panel_code=? AND BINARY panel_name=? AND state IN ('provisioning','review')
                 ORDER BY state, created_at DESC, id LIMIT 9", [$sub, $code, $name], static fn (): string => 'pending');
            $effects['rename'] = self::journal($pdo, $columns, 'admin_manual_subscription_rename',
                "SELECT panel_id, panel_code, panel_name, binding, provider_id,
                    CASE WHEN state IN ('attempted','review') THEN 'pending' WHEN state='confirmed' THEN 'observed'
                    WHEN state='rejected' THEN 'failed' ELSE 'unverified' END AS phase
                 FROM admin_manual_subscription_rename WHERE subscription_id=?
                 ORDER BY (state IN ('attempted','review')) DESC, updated_at DESC, id LIMIT 9", [$sub],
                static fn (array $row): string => self::effectState($row, $id === null ? null : (
                    $row['panel_id'] === $panel['id'] && $row['panel_code'] === $code && $row['panel_name'] === $name
                    && $row['binding'] === $panel['binding'] && $row['provider_id'] === $id)));
        }
        if ($invoice === null) return $effects;
        if ($actor === null) {
            return $effects + array_fill_keys(['queue', 'payment', 'paid_renewal', 'refund', 'service', 'archive', 'cleanup'], self::emptyJournal('unverified'));
        }

        $paymentState = static fn (array $row): string => self::effectState($row, self::proofMatches($row['proof'], $invoiceProof));
        $queueProof = "JSON_EXTRACT(IF(JSON_VALID(fulfillment),fulfillment,NULL),'$._rebecca')";
        $queueOpen = ReservationStore::unresolvedSql() . ",'uncertain','manual_review'";
        $effects['queue'] = self::journal($pdo, $columns, 'queued_renewal',
            "SELECT $queueProof AS proof, 'pending' AS phase FROM queued_renewal
             WHERE status IN ($queueOpen) AND BINARY id_invoice=? AND BINARY id_user=? AND BINARY name_panel=? AND BINARY code_panel=?
             ORDER BY id DESC LIMIT 9", [$invoice, $actor, $name, $code], $paymentState);
        $effects['payment'] = self::journal($pdo, $columns, 'payment_fulfillment',
            "SELECT $proof AS proof, 'pending' AS phase FROM payment_fulfillment
             WHERE state IN ('applying','reconciling','manual_review') AND BINARY JSON_UNQUOTE(JSON_EXTRACT($proof,'$.invoice'))=?
             ORDER BY id DESC LIMIT 9", [$invoice], $paymentState);
        $renewalProof = "JSON_EXTRACT(IF(JSON_VALID(r.target_state),r.target_state,NULL),'$._rebecca')";
        $paymentProof = "JSON_EXTRACT(IF(JSON_VALID(p.target_state),p.target_state,NULL),'$._rebecca')";
        $effects['paid_renewal'] = self::journal($pdo, $columns, 'payment_fulfillment',
            "SELECT r.op_id, r.ref, $renewalProof AS renewal_proof, $paymentProof AS proof, 'observed' AS phase
             FROM renewal_operation r JOIN payment_fulfillment p ON p.id_order=r.ref AND BINARY p.id_order=BINARY r.ref
             WHERE r.service_key=? AND BINARY r.service_key=? AND BINARY r.id_invoice=? AND BINARY r.name_panel=?
                AND r.source='payment' AND r.state='verified' AND p.operation_type='getextenduser' AND p.state='completed'
             ORDER BY r.id DESC LIMIT 9", [$service, $service, $invoice, $name],
            static function (array $row) use ($invoice, $invoiceProof): string {
                if ($row['op_id'] !== hash('sha256', 'rebecca-payment|' . $row['ref'] . '|' . $invoice)) return 'conflict';
                $payment = self::proofMatches($row['proof'], $invoiceProof);
                $renewal = self::proofMatches($row['renewal_proof'], $invoiceProof);
                return self::effectState($row, $payment === false || $renewal === false ? false
                    : ($payment === null || $renewal === null ? null : true));
            }, requires: ['renewal_operation']);
        $effects['refund'] = self::journal($pdo, $columns, 'cancel_service',
            "SELECT panel_user_id, 'pending' AS phase FROM cancel_service
             WHERE id_invoice=? AND BINARY id_invoice=? AND BINARY id_user=? AND status IN ('waiting','processing')
             ORDER BY id DESC LIMIT 9", [$invoice, $invoice, $actor],
            static fn (array $row): string => self::effectState($row, $id === null || $row['panel_user_id'] === null
                ? null : $row['panel_user_id'] === $id));
        $value = 'IF(JSON_VALID(value),value,NULL)';
        $serviceProof = "COALESCE(JSON_EXTRACT($value,'$._rebecca'), JSON_EXTRACT($value,'$.identity'))";
        $invoiceRef = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT($serviceProof,'$.invoice')),
            JSON_UNQUOTE(JSON_EXTRACT($value,'$.invoice_id')), JSON_UNQUOTE(JSON_EXTRACT($value,'$.invoice')))";
        $effects['service'] = self::journal($pdo, $columns, 'service_other',
            "SELECT $serviceProof AS proof, 'pending' AS phase FROM service_other
             WHERE status IN ('pending','review','processing')
             AND type IN ('wallet_renewal','extra_user','extra_time_user','extra_not_user','change_location','transfertouser',
                 'subscription_status','subscription_rotate')
             AND BINARY id_user=? AND BINARY $invoiceRef=? ORDER BY id DESC LIMIT 9",
            [$actor, $invoice], $paymentState);
        return $effects;
    }

    private static function invoiceAttempts(string $invoice, array $source, ?array $proof): array
    {
        if (!in_array($source['notifctions'], [null, ''], true) && !is_object(json_decode($source['notifctions']))) {
            return array_fill_keys(['archive', 'cleanup'], self::emptyJournal('unverified'));
        }
        $source['id_invoice'] = $invoice;
        $source['id_user'] = $source['actor'];
        $attempts = ['archive' => SubscriptionInvoice::archiveAttempt($source), 'cleanup' => SubscriptionCleanup::recordedAttempt($source)];
        $effects = [];
        foreach ($attempts as $kind => $attempt) {
            $matches = self::proofMatches($attempt[$kind === 'archive' ? 'identity' : '_rebecca'] ?? null, $proof);
            if ($kind === 'cleanup' && $matches === true && SubscriptionCleanup::pendingAttempt($source) === null) $matches = false;
            $state = $attempt === null ? 'absent' : self::effectState(['phase' => 'pending'], $matches);
            $effects[$kind] = $attempt === null ? self::emptyJournal($state)
                : ['state' => $state, 'counts' => [$state => 1], 'more' => false];
        }
        return $effects;
    }

    private static function proofMatches(mixed $raw, ?array $expected): ?bool
    {
        $proof = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($proof) || $expected === null) return null;
        return count($proof) === count($expected) && array_filter($expected,
            static fn (string $value, string $key): bool => ($proof[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH) === [];
    }

    private static function effectState(array $row, ?bool $matches): string
    {
        return match ($matches) {
            true => $row['phase'], false => 'conflict', null => 'unverified',
        };
    }

    private static function journalColumns(PDO $pdo): array
    {
        $names = array_keys(self::JOURNALS);
        $marks = implode(',', array_fill(0, count($names), '?'));
        $rows = self::select($pdo, "SELECT c.TABLE_NAME, c.COLUMN_NAME FROM information_schema.COLUMNS c
            JOIN information_schema.TABLES t USING (TABLE_SCHEMA, TABLE_NAME)
            WHERE c.TABLE_SCHEMA=DATABASE() AND t.ENGINE='InnoDB' AND c.TABLE_NAME IN ($marks)", $names);
        $found = [];
        foreach ($rows as $row) $found[$row['TABLE_NAME']][] = $row['COLUMN_NAME'];
        return array_filter(self::JOURNALS, static fn (array $required, string $name): bool =>
            array_diff($required, $found[$name] ?? []) === [], ARRAY_FILTER_USE_BOTH);
    }

    private static function emptyJournal(string $state): array
    {
        return ['state' => $state, 'counts' => [], 'more' => false];
    }

    private static function journal(
        PDO $pdo, array $columns, string $table, string $sql, array $params, callable $classify, array $requires = []
    ): array {
        if (!isset($columns[$table]) || array_diff($requires, array_keys($columns)) !== []) return self::emptyJournal('unverified');
        $rows = self::select($pdo, $sql, $params);
        if ($rows === []) return self::emptyJournal('absent');
        $counts = array_count_values(array_map($classify, array_slice($rows, 0, self::JOURNAL_LIMIT)));
        $states = ['conflict', 'unverified', 'pending', 'observed', 'failed', 'received', 'reversed'];
        $state = array_values(array_intersect($states, array_keys($counts)))[0];
        return ['state' => in_array($state, ['received', 'reversed'], true) ? 'observed' : $state,
            'counts' => $counts, 'more' => count($rows) > self::JOURNAL_LIMIT];
    }

    private static function people(PDO $pdo, ?string $subscription, ?string $order = null, ?string $recordedSubscription = null): array
    {
        $schema = ManualSalesPeopleMigration::inspect($pdo)['state'];
        if ($schema !== 'ready') return ['state' => $schema, 'current' => null, 'debtor' => null];
        $current = $subscription === null ? null : (self::select($pdo, 'SELECT p.id FROM admin_manual_subscription_person b
            JOIN admin_manual_person p ON p.id=b.person_id WHERE b.subscription_id=?', [$subscription])[0]['id'] ?? null);
        $debtorRow = $order === null ? null : (self::select($pdo, 'SELECT p.id, d.subscription_id FROM admin_manual_order_debtor d
            LEFT JOIN admin_manual_person p ON p.id=d.person_id WHERE d.order_id=? LIMIT 1', [$order])[0] ?? null);
        $debtor = $debtorRow['subscription_id'] ?? null;
        $debtorConflict = $debtorRow !== null && ($debtor !== $recordedSubscription
            || !is_string($debtorRow['id']) || !ManualSales::validId($debtorRow['id']));
        return ['state' => 'ready', 'current' => $current !== null && ManualSales::validId($current) ? $current : null,
            'debtor' => $debtorConflict ? null : ($debtorRow['id'] ?? null), 'debtor_conflict' => $debtorConflict];
    }

    private static function select(PDO $pdo, string $sql, array $params = []): array
    {
        $stmt = $pdo->prepare($sql);
        if ($stmt === false || !$stmt->execute($params)) throw new RuntimeException('rebecca_claim_review_read_failed');
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
