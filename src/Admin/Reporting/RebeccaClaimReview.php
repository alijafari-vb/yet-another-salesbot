<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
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

    public static function page(
        PDO $pdo, string $code, int $offset = 0, string $status = 'all', ?string $account = null,
        string $kind = 'manual', ?string $reference = null
    ): array {
        if ($offset < 0 || $offset > Rebecca::INVENTORY_MAX_OFFSET || ($status !== 'all' && !isset(self::STATES[$status]))
            || ($account !== null && Rebecca::canonicalUserId($account) !== $account) || !in_array($kind, ['manual', 'invoice'], true)
            || ($reference !== null && (!RebeccaInventory::reviewReference($reference) || $account !== null
                || ($kind === 'manual' && !ManualSales::validId($reference))))) {
            return ['ok' => false, 'reason' => 'invalid_review'];
        }
        $panel = self::panel($pdo, $code);
        if ($panel === null) return ['ok' => false, 'reason' => 'panel_unavailable'];
        $schema = self::claimSchema($pdo);
        $order = $reference === null ? null : RebeccaInventory::orderEvidence($pdo, $code, $panel['name_panel'], $kind, $reference);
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
        $owners = RebeccaInventory::claimOwners($pdo, array_values(array_unique($ids['manual'])),
            array_values(array_unique($ids['invoice'])));
        $markers = RebeccaInventoryAdoption::reviewMarkers($pdo, array_values(array_unique($ids['manual'])));
        $corroboration = RebeccaInventory::claimCorroboration($pdo, $code, $panel['name_panel'], $providerIds);

        $links = [];
        $people = null;
        $rows = [];
        foreach ($claims as $claim) {
            $owner = $owners[$claim['owner_kind']][$claim['owner_id']] ?? null;
            $rows[] = self::record($claim, $panel, $owner, $markers['markers'], $corroboration);
        }
        if ($reference !== null && $order['state'] === 'found') {
            $order['evidence'] = self::orderStatus($order, $rows);
            if ($order['evidence'] === 'verified') {
                $links = $rows[0]['links'];
                if ($order['subscription_id'] !== null) {
                    $links['پروندهٔ دستی'] = 'manual_sales.php?subscription=' . rawurlencode($order['subscription_id']);
                    $links['سفارش دستی'] = 'manual_sales.php?order=' . rawurlencode($order['reference']);
                    $people = self::people($pdo, $order['subscription_id'], $order['reference']);
                }
            } else {
                // A manual order may have rival direct and invoice claims. Withhold all projected links.
                foreach ($rows as &$row) $row['links'] = [];
                unset($row);
            }
        } elseif ($account !== null && count($rows) === 1 && $rows[0]['evidence'] === 'verified' && $rows[0]['owner_kind'] === 'manual') {
            $people = self::people($pdo, $rows[0]['reference'], null);
        }

        return ['ok' => true, 'panel_name' => $panel['name_panel'], 'schema' => $schema, 'marker_schema' => $markers['state'],
            'rows' => $rows, 'more' => $more, 'order' => $order, 'links' => $links, 'people' => $people];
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
            $links = $kind === 'manual'
                ? ['پروندهٔ دستی' => 'manual_sales.php?subscription=' . rawurlencode($ref)]
                : ['سفارش ربات' => 'invoice.php?q=' . rawurlencode('order:' . $ref)];
        }
        return ['state' => $state, 'evidence' => $evidence, 'reference' => $ref, 'owner_kind' => $kind, 'provider_id' => $id,
            'attempted_at' => $claim['attempted_at'], 'updated_at' => $claim['updated_at'], 'can_probe' => $id !== null && $nameMatches,
            'marker' => $marker === null ? null : ($markerMatches ? 'recorded' : 'mismatch'), 'links' => $links];
    }

    private static function orderStatus(array $order, array $rows): string
    {
        if ($rows === []) return RebeccaInventory::isRetiredPhase($order['phase']) ? 'retired' : 'historical';
        if (count($rows) > 1) return 'mismatch';
        $claim = $rows[0];
        if ($claim['evidence'] !== 'verified') return $claim['evidence'];
        if ($order['provider_id'] !== $claim['provider_id']) return 'mismatch';
        return RebeccaInventory::isRetiredPhase($order['phase']) ? 'retired' : 'verified';
    }

    private static function people(PDO $pdo, string $subscription, ?string $order): array
    {
        $schema = ManualSalesPeopleMigration::inspect($pdo)['state'];
        if ($schema !== 'ready') return ['state' => $schema, 'current' => null, 'debtor' => null];
        $current = self::select($pdo, 'SELECT p.id FROM admin_manual_subscription_person b
            JOIN admin_manual_person p ON p.id=b.person_id WHERE b.subscription_id=?', [$subscription])[0]['id'] ?? null;
        $debtor = $order === null ? null : (self::select($pdo, 'SELECT p.id FROM admin_manual_order_debtor d
            JOIN admin_manual_person p ON p.id=d.person_id WHERE d.order_id=? AND d.subscription_id=?',
            [$order, $subscription])[0]['id'] ?? null);
        return ['state' => 'ready', 'current' => $current !== null && ManualSales::validId($current) ? $current : null,
            'debtor' => $debtor !== null && ManualSales::validId($debtor) ? $debtor : null];
    }

    private static function select(PDO $pdo, string $sql, array $params = []): array
    {
        $stmt = $pdo->prepare($sql);
        if ($stmt === false || !$stmt->execute($params)) throw new RuntimeException('rebecca_claim_review_read_failed');
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
