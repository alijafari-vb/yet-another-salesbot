<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Runtime\SellerBotRegistry;
use PDO;
use PDOException;

/** Server-side owner preview. Only authenticated Telegram identities may be supplied by callers. */
final class OwnerQuote
{
    public static function schema(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS checkout_owner_prefix (
                tenant_id BIGINT UNSIGNED PRIMARY KEY, prefix VARBINARY(16) NOT NULL UNIQUE
            ) ENGINE=InnoDB',
            'CREATE TABLE IF NOT EXISTS checkout_owner_item (
                item_id BINARY(16) PRIMARY KEY,
                tenant_id BIGINT UNSIGNED NOT NULL, owner_id BIGINT UNSIGNED NOT NULL,
                request_reference VARBINARY(128) NOT NULL, position_no BIGINT UNSIGNED NOT NULL,
                offer_key VARBINARY(128) NOT NULL, base_name VARBINARY(64) NOT NULL,
                panel_name VARBINARY(100) NOT NULL, reserved TINYINT NULL DEFAULT 1,
                UNIQUE KEY active_name (panel_name,reserved), draft_id BIGINT UNSIGNED NOT NULL UNIQUE,
                UNIQUE KEY owner_position (tenant_id,owner_id,request_reference,position_no),
                FOREIGN KEY (draft_id) REFERENCES checkout_draft(id)
            ) ENGINE=InnoDB',
        ];
    }

    public static function open(PDO $db, string $channel, int $actor, string $reference, string $offer,
        string $base, int $quantity = 1): array
    {
        $config = CheckoutChannels::parse(getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true) ?: '{}')[$channel] ?? null;
        if (($config['registrationOwner'] ?? null) !== $actor || $quantity < 1 || $reference === ''
            || strlen($reference) > 128 || strlen($offer) > 128 || strlen($base) > 64
            || !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $base)) throw new DomainException('Invalid owner quote');
        $seller = $config['sellerId'];
        return Store::tx($db, static function () use ($db, $seller, $channel, $actor, $reference, $offer, $base, $quantity, $config): array {
            // The registration lock serializes both first use and retries with credential revocation.
            if (SellerBotRegistry::status($db, $channel, $config, true) !== 'active') {
                throw new DomainException('Inactive seller');
            }
            $credit = self::credit($db, $seller);
            $scope = [$seller, $actor, $reference];
            $read = $db->prepare('SELECT LOWER(HEX(i.item_id)) AS id,i.panel_name AS name,i.base_name,i.offer_key,
                d.final_price,d.wholesale_toman,d.expires_at,d.expired_at,d.delivery_terms
                FROM checkout_owner_item i JOIN checkout_draft d ON d.id=i.draft_id AND d.tenant_id=i.tenant_id
                WHERE i.tenant_id=? AND i.owner_id=? AND i.request_reference=? ORDER BY i.position_no');
            $read->execute($scope);
            $rows = $read->fetchAll(PDO::FETCH_ASSOC);
            $now = time();
            $config = SellerPlans::channel($db, $config);
            $terms = $config['offers'][$offer] ?? null;
            $cost = (int) ($rows[0]['wholesale_toman'] ?? $terms['wholesalePrice'] ?? 0);
            $price = (int) ($rows[0]['final_price'] ?? $terms['finalPrice'] ?? 0);
            if (!$rows && $quantity>1 && !StorePolicy::effective($db,$seller,true)['bulk']) throw new DomainException();
            if ($cost <= 0 || $price <= 0 || $quantity > intdiv(PHP_INT_MAX, max($cost, $price))
                || $quantity > intdiv((int) $credit['purchaseCapacityToman'], $cost)) throw new DomainException('Unavailable terms');
            if (!$rows) {
                $prefix = self::prefix($db, $seller, $channel);
                // No retail payment route, loyalty grant, invoice or credit hold for a preview.
                unset($config['forappAccount'], $config['offers'][$offer]['loyaltyPoints']);
                $insert = $db->prepare('INSERT INTO checkout_owner_item
                    (item_id,tenant_id,owner_id,request_reference,position_no,offer_key,base_name,draft_id,panel_name)
                    VALUES (UNHEX(?),?,?,?,?,?,?,?,?)');
                for ($i = 1; $i <= $quantity; ++$i) {
                    $id = bin2hex(random_bytes(16));
                    $quote = CheckoutOffers::quote($db, $config, 'owner:' . $actor, $id, $offer, null, $now);
                    if ($quote['status'] !== 'ok' || time() >= $quote['draft']['expires_at']) throw new DomainException('Unavailable owner plan');
                    $stem = $prefix . '-' . $base . ($quantity > 1 ? sprintf('-%02d', $i) : '');
                    self::allocate($stem, static fn ($name) => $insert->execute(
                        [$id, ...$scope, $i, $offer, $base, $quote['draft']['id'], $name]));
                }
                $read->execute($scope);
                $rows = $read->fetchAll(PDO::FETCH_ASSOC);
            }
            if (count($rows) !== $quantity) throw new DomainException('Changed quantity');
            $now = time();
            $items = [];
            foreach ($rows as $row) {
                if ($row['base_name'] !== $base || $row['offer_key'] !== $offer || $row['expired_at'] !== null
                    || $row['expires_at'] <= $now) throw new DomainException('Changed or expired owner quote');
                $items[] = ['id' => $row['id'], 'name' => $row['name'], 'panelKey' => 'checkout-' . $row['id']];
            }
            $plan = json_decode($rows[0]['delivery_terms'], true, 6, JSON_THROW_ON_ERROR);
            return ['reference' => $items[0]['id'], 'offer' => $offer, 'durationDays' => $plan['durationDays'], 'dataLimitBytes' => $plan['dataLimitBytes'],
                'items' => $items, 'unitPrice' => $price, 'unitCost' => $cost, 'quantity' => $quantity,
                'sale' => $price * $quantity, 'cost' => $cost * $quantity, 'profit' => ($price - $cost) * $quantity,
                'expiresAt' => (int) $rows[0]['expires_at']];
        });
    }

    private static function credit(PDO $db, int $seller): array
    {
        // Match SellerCredit::reserve lock order before any repeatable-read snapshot is created.
        $member = $db->prepare('SELECT tenant_id FROM seller_membership WHERE tenant_id=? FOR UPDATE');
        $member->execute([$seller]);
        $member->fetchColumn();
        $lock = $db->prepare('SELECT tenant_id FROM checkout_seller_credit WHERE tenant_id=? FOR UPDATE');
        $lock->execute([$seller]);
        if (!$lock->fetchColumn()) throw new DomainException('Missing seller credit');
        $membership = SellerMembership::tenant($db, $seller, true);
        if ($membership !== null && $membership['status'] !== 'active') throw new DomainException('Inactive membership');
        $credit = SellerCredit::statement($db, $seller);
        if (!$credit || !$credit['reconciled']) throw new SellerCreditConflict('credit_terms_unavailable');
        if ($credit['suspended']) throw new SellerCreditConflict('seller_suspended');
        return $credit;
    }

    public static function renew(PDO $db, string $channel, int $actor, string $reference, ?int $index = null): array
    {
        $order = OwnerOrder::status($db, $channel, $actor, $reference);
        $items = $index === null ? $order['items'] : [$order['items'][$index] ?? null];
        foreach ($items as $item) {
            if (empty($item['renewable'])) throw new DomainException('Unavailable subscription');
        }
        $config = CheckoutChannels::parse(getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true) ?: '{}')[$channel] ?? null;
        $offer = $order['offer'];
        $id = Store::tx($db, static function () use ($db, $channel, $actor, $config, $offer, $items): string {
            if (($config['registrationOwner'] ?? null) !== $actor
                || SellerBotRegistry::status($db, $channel, $config, true) !== 'active') {
                throw new DomainException('Inactive seller owner');
            }
            $seller = $config['sellerId'];
            $credit = self::credit($db, $seller);
            $generation = self::generation($db, array_column($items, 'source'));
            $now = time();
            $existing = $db->prepare('SELECT LOWER(HEX(o.item_id)) FROM checkout_owner_item o
                JOIN checkout_draft d ON d.id=o.draft_id
                WHERE o.tenant_id=? AND o.owner_id=? AND o.request_reference LIKE ? AND o.position_no=1
                AND d.expired_at IS NULL AND d.expires_at>? LIMIT 1');
            $existing->execute([$seller, $actor, $generation . '%', $now]);
            if ($id = $existing->fetchColumn()) return $id;

            $config = SellerPlans::channel($db, $config);
            $terms = $config['offers'][$offer] ?? [];
            $price = $terms['renewalPrice'] ?? 0;
            $cost = $terms['renewalWholesalePrice'] ?? 0;
            if (count($items)>1 && !StorePolicy::effective($db,$seller,true)['bulk']) throw new DomainException();
            if ($cost <= 0 || $price <= 0 || count($items) > intdiv(PHP_INT_MAX, max($cost, $price))
                || count($items) > intdiv((int) $credit['purchaseCapacityToman'], $cost)) throw new DomainException('Unavailable terms');
            unset($config['forappAccount'], $config['offers'][$offer]['renewalLoyaltyPoints']);
            $group = $generation . bin2hex(random_bytes(8));
            // Only the original purchase holds the unique panel name.
            $insert = $db->prepare('INSERT INTO checkout_owner_item
                (item_id,tenant_id,owner_id,request_reference,position_no,offer_key,base_name,draft_id,panel_name,reserved)
                SELECT UNHEX(?),tenant_id,owner_id,?,?,offer_key,base_name,?,panel_name,NULL FROM checkout_owner_item
                WHERE item_id=UNHEX(?) AND tenant_id=? AND owner_id=? AND offer_key=? AND reserved=1');
            foreach ($items as $i => $item) {
                $id = bin2hex(random_bytes(16));
                $head ??= $id;
                $quote = CheckoutOffers::quote($db, $config, 'owner:' . $actor, $id, $offer, $item['source'], $now);
                if ($quote['status'] !== 'ok') throw new DomainException('Unavailable renewal');
                $insert->execute([$id, $group, $i + 1, $quote['draft']['id'], $item['source'], $seller, $actor, $offer]);
                if ($insert->rowCount() !== 1) throw new DomainException('Missing owner subscription');
            }
            return $head;
        });
        return OwnerOrder::status($db, $channel, $actor, $id);
    }

    /** Invalidate overlapping single and group previews even after another renewal finishes. */
    public static function generation(PDO $db, array $sources): string
    {
        $read = $db->prepare("SELECT COUNT(*) AS issued, SUM(j.state <> 'delivered') AS pending
            FROM checkout_seller_renewal r JOIN checkout_seller_delivery j ON j.invoice_id=r.invoice_id
            WHERE r.source_invoice_id=UNHEX(?)");
        $custody = $db->prepare("SELECT 1 FROM checkout_subscription_transfer WHERE live_source=UNHEX(?)
            AND (state IN ('rotating','received') OR expires_at>?)");
        $versions = [];
        foreach ($sources as $source) {
            $custody->execute([$source, time()]);
            if ($custody->fetchColumn()) throw new DomainException('Subscription transfer in progress');
            $read->execute([$source]);
            $row = $read->fetch(PDO::FETCH_ASSOC);
            if ($row['pending']) throw new DomainException('Unresolved renewal');
            $versions[$source] = (int) $row['issued'];
        }
        return 'renew:' . hash('sha256', json_encode($versions, JSON_THROW_ON_ERROR)) . ':';
    }

    /** Keep the name history but release the unique slot only for an unissued draft. */
    public static function releaseUnused(PDO $db, int $seller, int $draft): void
    {
        if (!$db->inTransaction()) throw new \LogicException('Missing expiry transaction');
        $db->prepare('UPDATE checkout_owner_item i JOIN checkout_draft d ON d.id=i.draft_id
            LEFT JOIN checkout_seller_invoice v ON v.draft_id=d.id SET i.reserved=NULL
            WHERE i.tenant_id=? AND i.draft_id=? AND d.expired_at IS NOT NULL AND v.id IS NULL')
            ->execute([$seller, $draft]);
    }

    private static function prefix(PDO $db, int $seller, string $channel): string
    {
        $read = $db->prepare('SELECT prefix FROM checkout_owner_prefix WHERE tenant_id=?');
        $read->execute([$seller]);
        $prefix = $read->fetchColumn();
        if ($prefix !== false) return $prefix;
        $insert = $db->prepare('INSERT INTO checkout_owner_prefix (tenant_id,prefix) VALUES (?,?)');
        return self::allocate(substr(str_replace('-', '', $channel), 0, 10),
            static fn ($name) => $insert->execute([$seller, $name]));
    }

    /** The database decides collisions, including two stores whose shortened prefixes match. */
    private static function allocate(string $stem, callable $insert): string
    {
        $name = $stem;
        for ($attempt = 0; $attempt < 32; ++$attempt) {
            try {
                $insert($name);
                return $name;
            } catch (PDOException $error) {
                if (($error->errorInfo[1] ?? null) !== 1062) throw $error;
                $name = $stem . '-' . random_int(100, $attempt < 8 ? 999 : 99999);
            }
        }
        throw new DomainException('No unique service name available');
    }
}
