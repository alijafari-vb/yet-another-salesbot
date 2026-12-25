<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use DomainException;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\CheckoutDeliveryRouter;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerMembership;
use PDO;

/** A dedicated web-only destination is assigned once. Only a confirmed trial becomes visible. */
final class SellerPublication
{
    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS seller_publication (
            application_id BINARY(16) PRIMARY KEY, revision BIGINT UNSIGNED NOT NULL,
            channel VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
            tenant_id BIGINT UNSIGNED NOT NULL UNIQUE, target_hash BINARY(32) NOT NULL,
            published_at DATETIME(6) NOT NULL,
            FOREIGN KEY (application_id, revision) REFERENCES seller_trial(application_id, revision)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }

    /** While the application is locked, swap only previously published brand references. */
    public static function history(PDO $db, array $draft, string $action, array $data): ?array
    {
        $ref = $draft['reference'];
        $query = $db->prepare('SELECT HEX(h.generation) AS generation, h.visible_revision, h.previous_revision,
                v.snapshot AS visible, b.snapshot AS previous FROM seller_brand_history h
            JOIN seller_trial v ON v.application_id=h.application_id AND v.revision=h.visible_revision
            JOIN seller_trial b ON b.application_id=h.application_id AND b.revision=h.previous_revision
            WHERE h.application_id=UNHEX(?)');
        $query->execute([$ref]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if ($action === 'seller-restore') {
            if (!$row || $data['revision'] !== (string) $draft['revision'] || $data['generation'] !== $row['generation']) {
                throw new DomainException();
            }
            $swap = $db->prepare('UPDATE seller_brand_history SET visible_revision=?,previous_revision=?,generation=?
                WHERE application_id=UNHEX(?) AND generation=UNHEX(?)');
            $swap->execute([$row['previous_revision'], $row['visible_revision'], random_bytes(16), $ref, $row['generation']]);
            if ($swap->rowCount() !== 1) throw new DomainException();
            $query->execute([$ref]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
        }
        if (!$row) return null;
        $result = ['generation' => $row['generation']];
        foreach (['visible', 'previous'] as $side) {
            $snapshot = json_decode($row[$side], true, 8, JSON_THROW_ON_ERROR);
            $result[$side] = ['name' => $snapshot['brand'], 'appearance' => $snapshot['appearance'] ?? null,
                'revision' => (string) $row[$side . '_revision']];
        }
        return $result;
    }

    private static function supply(string $routes, int $tenant, string $target): ?string
    {
        if ($routes === '') return null;
        $plan = CheckoutDeliveryRouter::plan($routes, $tenant, $target);
        if (!$plan) return null;
        return hash('sha256', json_encode([$target, $plan['durationDays'], $plan['dataLimitBytes']], JSON_THROW_ON_ERROR), true);
    }

    /** Called under the same owner, draft and membership locks as trial confirmation. */
    public static function update(PDO $db, array $draft, array $setup, string $action, array $data): ?string
    {
        $ref = $draft['reference'];
        $read = $db->prepare('SELECT channel,tenant_id,revision FROM seller_publication WHERE application_id=UNHEX(?)');
        $read->execute([$ref]);
        $current = $read->fetch(PDO::FETCH_ASSOC);
        $revision = $current ? (string) $current['revision'] : null;
        if ($action !== 'seller-publish') return $revision;

        $receipt = $setup['receipt'];
        if (!$receipt || $data['revision'] !== (string) $draft['revision'] || $data['slug'] !== $setup['slug']
            || $data['receipt'] !== $receipt['id'] || !preg_match('/\A.{2,40}\z/u', $receipt['brand'])) {
            throw new DomainException();
        }
        if ($revision === $data['revision']) return $revision;

        $channels = CheckoutChannels::parse(\Faoxima\Orders\Checkout\CheckoutChannelStore::config($db) ?: '{}');
        $routes = getenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES', true);
        ksort($channels);
        foreach ($channels as $name => $slot) {
            $source = $slot['publicationSource'] ?? null;
            $tenant = $slot['sellerId'];
            if (!$source || $channels[$source]['sellerId'] !== (int) $draft['source_id']
                || ($current && ($name !== $current['channel'] || $tenant !== (int) $current['tenant_id']))) continue;
            $offer = $slot['offers'][$receipt['offer']] ?? null;
            $base = $channels[$source]['offers'][$receipt['offer']] ?? null;
            if (!$offer || !$base || $offer['target'] !== $base['target']
                || ($offer['wholesalePrice'] ?? null) !== $receipt['cost']
                || ($offer['renewalWholesalePrice'] ?? null) !== $receipt['renewalCost']
                || !$routes || !($hash = self::supply($routes, $tenant, $offer['target']))
                || $hash !== self::supply($routes, (int) $draft['source_id'], $base['target'])
                || !StorefrontAccounts::enabled($db, $name, $tenant)) continue;

            // Serialize competing applicants on the existing destination, not an absent publication.
            $lock = $db->prepare('SELECT tenant_id FROM checkout_seller_credit WHERE tenant_id=? FOR UPDATE');
            $lock->execute([$tenant]);
            if (!$lock->fetchColumn()) continue;
            $owner = $db->prepare('SELECT HEX(application_id) FROM seller_membership WHERE tenant_id=? FOR UPDATE');
            $owner->execute([$tenant]);
            $assigned = $owner->fetchColumn();
            if ($current ? $assigned !== $ref : $assigned !== false) continue;
            if (!$current) {
                $history = $db->prepare('SELECT 1 FROM checkout_draft WHERE tenant_id=? LIMIT 1');
                $history->execute([$tenant]);
                if ($history->fetchColumn()) continue;
            }
            $credit = SellerCredit::statement($db, $tenant);
            if (!$credit || !$credit['reconciled'] || $credit['suspended'] || (int) $credit['purchaseCapacityToman'] < (int) $receipt['cost']) continue;
            SellerMembership::bindLocked($db, $ref, $tenant);
            if ($current) {
                $db->prepare('INSERT INTO seller_brand_history (application_id,visible_revision,previous_revision,generation)
                    VALUES (UNHEX(?),?,?,?) ON DUPLICATE KEY UPDATE previous_revision=visible_revision,
                    visible_revision=?,generation=?')->execute([$ref, $data['revision'], $revision, random_bytes(16),
                        $data['revision'], random_bytes(16)]);
                $db->prepare('UPDATE seller_publication SET revision=?, target_hash=?, published_at=UTC_TIMESTAMP(6)
                    WHERE application_id=UNHEX(?)')->execute([$data['revision'], $hash, $ref]);
            } else {
                $db->prepare('INSERT INTO seller_publication (application_id,revision,channel,tenant_id,target_hash,published_at)
                    VALUES (UNHEX(?),?,?,?,?,UTC_TIMESTAMP(6))')->execute([$ref, $data['revision'], $name, $tenant, $hash]);
            }
            return $data['revision'];
        }
        throw new DomainException();
    }

    /** HTML and manifest entry points only need a connection for managed addresses. */
    public static function database(): PDO
    {
        define('FAOXIMA_LAZY_MYSQLI', true);
        require dirname(__DIR__, 3) . '/config.php';
        return $pdo;
    }

    public static function resolve(PDO $db, string $slug, array $channels): ?array
    {
        $q = $db->prepare('SELECT a.source_id, p.channel FROM seller_setup s
            JOIN seller_application a ON a.id=s.application_id
            LEFT JOIN seller_publication p ON p.application_id=s.application_id WHERE s.slug=?');
        $q->execute([$slug]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        foreach ($channels as $name => $channel) {
            if ($channel['sellerId'] !== (int) $row['source_id']) continue;
            if ($row['channel'] === null) return [$name, $slug];
            if (($channels[$row['channel']]['publicationSource'] ?? null) === $name) return [$row['channel'], null];
        }
        return null;
    }

    public static function storefront(PDO $db, string $name, array $channels): ?array
    {
        $slot = $channels[$name];
        $q = $db->prepare('SELECT t.snapshot, b.snapshot AS branding, p.target_hash, s.slug FROM seller_publication p
            LEFT JOIN seller_brand_history h ON h.application_id=p.application_id
            LEFT JOIN seller_trial b ON b.application_id=h.application_id AND b.revision=h.visible_revision
            JOIN seller_trial t ON t.application_id=p.application_id AND t.revision=p.revision
            JOIN seller_setup s ON s.application_id=p.application_id
            JOIN seller_application a ON a.id=p.application_id
            JOIN seller_membership m ON m.application_id=p.application_id AND m.tenant_id=p.tenant_id
            WHERE p.channel=? AND p.tenant_id=? AND a.source_id=?');
        $q->execute([$name, $slot['sellerId'], $channels[$slot['publicationSource']]['sellerId']]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $sale = json_decode($row['snapshot'], true, 8, JSON_THROW_ON_ERROR);
        $brand = $row['branding'] === null ? $sale : json_decode($row['branding'], true, 8, JSON_THROW_ON_ERROR);
        $appearance = $brand['appearance'] ?? null;
        $themes = ['sea' => ['◈', '#15539c'], 'forest' => ['✳', '#12604b'], 'plum' => ['✦', '#68398d']];
        $slot['brand'] = ['name' => $brand['brand'], 'mark' => '✦', 'accent' => $slot['brand']['accent'] ?? '#64a8e8'];
        $slot['publicSlug'] = $row['slug'];
        if ($appearance) {
            if (isset($themes[$appearance['theme']])) {
                [$slot['brand']['mark'], $slot['brand']['accent']] = $themes[$appearance['theme']];
            }
            $slot['brand']['appearance'] = $appearance;
        }
        $offer = $slot['offers'][$sale['offer']] ?? null;
        $slot['offers'] = [];
        // Keep order history available if the product is withdrawn or its supply terms change.
        $routes = getenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES', true) ?: '';
        if ($offer && self::supply($routes, $slot['sellerId'], $offer['target']) === $row['target_hash']
            && ($offer['wholesalePrice'] ?? null) === $sale['cost']
            && ($offer['renewalWholesalePrice'] ?? null) === $sale['renewalCost']) {
            $slot['offers'][$sale['offer']] = ['label' => $sale['label'], 'finalPrice' => $sale['price'],
                'renewalPrice' => $sale['renewal']] + $offer;
        }
        return $slot;
    }
}
