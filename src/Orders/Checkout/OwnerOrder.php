<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Runtime\SellerBotRegistry;
use PDO;

/** Owner orders use the normal invoice, delivery lease and wholesale hold, never a retail receipt. */
final class OwnerOrder
{
    public static function schema(): string
    {
        return 'CREATE TABLE IF NOT EXISTS checkout_owner_sale (
            invoice_id BINARY(16) PRIMARY KEY,
            tenant_id BIGINT UNSIGNED NOT NULL,
            sale_toman BIGINT UNSIGNED NOT NULL, cost_toman BIGINT UNSIGNED NOT NULL,
            profit_toman BIGINT NOT NULL, delivered_at BIGINT UNSIGNED NOT NULL,
            KEY owner_sales (tenant_id,delivered_at),
            FOREIGN KEY (invoice_id) REFERENCES checkout_owner_item(item_id),
            FOREIGN KEY (invoice_id) REFERENCES checkout_seller_delivery(invoice_id)
        ) ENGINE=InnoDB';
    }

    private static function authorize(PDO $db, string $channel, int $actor): int
    {
        $config = CheckoutChannels::parse(getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true) ?: '{}')[$channel] ?? null;
        if (($config['registrationOwner'] ?? null) !== $actor
            || SellerBotRegistry::status($db, $channel, $config, true) !== 'active') {
            throw new DomainException('Inactive seller owner');
        }
        return $config['sellerId'];
    }

    /** Delivery workers have no client session. Check the live registration again before panel access. */
    public static function active(PDO $db, int $seller, int $actor): bool
    {
        $channels = getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true);
        if (!$channels) return false;
        foreach (CheckoutChannels::parse($channels) as $name => $config) {
            if ($config['sellerId'] === $seller && ($config['registrationOwner'] ?? null) === $actor) {
                return SellerBotRegistry::active($db, $name, $config);
            }
        }
        return false;
    }

    public static function recent(PDO $db, string $channel, int $actor): array
    {
        return Store::tx($db, static function () use ($db, $channel, $actor): array {
            $seller = self::authorize($db, $channel, $actor);
            $read = $db->prepare('SELECT LOWER(HEX(o.item_id)) FROM checkout_owner_item o
                JOIN checkout_seller_invoice i ON i.id=o.item_id AND i.draft_id=o.draft_id
                WHERE o.tenant_id=? AND o.owner_id=? AND o.position_no=1
                ORDER BY i.issued_at DESC, o.draft_id DESC LIMIT 10');
            $read->execute([$seller, $actor]);
            return $read->fetchAll(PDO::FETCH_COLUMN);
        });
    }

    public static function confirm(PDO $db, string $channel, int $actor, string $reference): array
    {
        return self::order($db, $channel, $actor, $reference, true);
    }

    public static function status(PDO $db, string $channel, int $actor, string $reference): array
    {
        return self::order($db, $channel, $actor, $reference, false);
    }

    private static function order(PDO $db, string $channel, int $actor, string $reference, bool $confirm): array
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/', $reference)) throw new DomainException('Invalid order');
        return Store::tx($db, static function () use ($db, $channel, $actor, $reference, $confirm): array {
            $seller = self::authorize($db, $channel, $actor);
            $head = $db->prepare('SELECT request_reference FROM checkout_owner_item
                WHERE item_id=UNHEX(?) AND tenant_id=? AND owner_id=? AND position_no=1');
            $head->execute([$reference, $seller, $actor]);
            $group = $head->fetchColumn();
            if ($group === false) throw new DomainException('Unknown owner order');
            $scope = [$seller, $actor, $group];
            $read = $db->prepare('SELECT LOWER(HEX(o.item_id)) AS id,o.panel_name,o.offer_key,o.draft_id,
                d.operation_key,d.final_price,d.wholesale_toman,d.delivery_terms,d.expires_at,d.expired_at,d.customer_id,
                t.state AS transfer_state,LOWER(HEX(t.id)) AS transfer_code,t.expires_at AS transfer_expiry,
                j.state,l.expires_at AS retry_at,r.subscription_url,s.sale_toman,s.cost_toman,s.profit_toman
                FROM checkout_owner_item o JOIN checkout_draft d ON o.draft_id=d.id AND d.tenant_id=o.tenant_id
                LEFT JOIN checkout_seller_renewal x ON x.invoice_id=o.item_id
                LEFT JOIN checkout_subscription_transfer t ON t.live_source=COALESCE(x.source_invoice_id,o.item_id)
                LEFT JOIN checkout_seller_delivery j ON j.invoice_id=o.item_id
                LEFT JOIN checkout_seller_delivery_lease l ON l.invoice_id=o.item_id
                LEFT JOIN checkout_seller_delivery_result r ON r.invoice_id=o.item_id
                LEFT JOIN checkout_owner_sale s ON s.invoice_id=o.item_id AND s.tenant_id=o.tenant_id
                WHERE o.tenant_id=? AND o.owner_id=? AND o.request_reference=? ORDER BY o.position_no');
            $read->execute($scope);
            $rows = $read->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) throw new DomainException('Missing owner items');
            $renewal = str_starts_with($rows[0]['operation_key'], CheckoutRenewals::KEY);
            $sources = array_map(static fn ($row) => $renewal
                ? substr($row['operation_key'], strlen(CheckoutRenewals::KEY)) : $row['id'], $rows);
            $confirmed = $rows[0]['state'] !== null || $confirm;
            if ($rows[0]['state'] === null && $confirm) {
                if ($renewal && !str_starts_with($group, OwnerQuote::generation($db, $sources))) {
                    throw new DomainException('Superseded renewal quote');
                }
                if (count($rows)>1 && !StorePolicy::effective($db,$seller,true)['bulk']) throw new DomainException();
                self::enqueue($db, $seller, $actor, $rows);
                $read->execute($scope);
                $rows = $read->fetchAll(PDO::FETCH_ASSOC);
            }
            $sale = $cost = $profit = $delivered = 0;
            $items = [];
            $config = CheckoutChannels::parse(getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true))[$channel];
            $config = SellerPlans::channel($db, $config);
            $terms = $config['offers'][$rows[0]['offer_key']] ?? [];
            $plan = json_decode($rows[0]['delivery_terms'], true, 6, JSON_THROW_ON_ERROR);
            foreach ($rows as $i => $row) {
                if ($row['customer_id'] !== 'owner:' . $actor || ($row['state'] !== null) !== $confirmed
                    || (!$confirmed && ($row['expires_at'] <= time() || $row['expired_at'] !== null))) {
                    throw new DomainException('Inconsistent owner order');
                }
                $done = $row['state'] === 'delivered' && $row['sale_toman'] !== null;
                if ($done) {
                    ++$delivered;
                    $sale += (int) $row['sale_toman'];
                    $cost += (int) $row['cost_toman'];
                    $profit += (int) $row['profit_toman'];
                }
                $transfer = $row['transfer_state'];
                if ($transfer === 'offered' && $row['transfer_expiry'] <= time()) $transfer = null;
                $available = $done && $transfer === null && !empty($plan['renewalEnabled']);
                $items[] = ['id' => $row['id'], 'name' => $row['panel_name'],
                    'source' => $sources[$i],
                    'transfer' => $transfer, 'transferable' => $available,
                    'cancelCode' => $transfer === 'offered' ? $row['transfer_code'] : null,
                    'renewable' => $available
                        && isset($terms['renewalPrice'], $terms['renewalWholesalePrice']),
                    'state' => $done ? 'delivered' : ($row['retry_at'] === null && $row['state'] === 'ready_for_delivery' ? 'queued' : 'pending'),
                    'link' => $done && !in_array($transfer, ['rotating','received'], true) ? $row['subscription_url'] : null,
                    'sale' => (int) $row['sale_toman'], 'cost' => (int) $row['cost_toman'], 'profit' => (int) $row['profit_toman']];
            }
            $first = $rows[0];
            if (!$confirmed) {
                $sale = count($items) * (int) $first['final_price'];
                $cost = count($items) * (int) $first['wholesale_toman'];
                $profit = $sale - $cost;
            }
            return ['renewal' => $renewal, 'confirmed' => $confirmed, 'reference' => $reference, 'offer' => $first['offer_key'],
                'durationDays' => $plan['durationDays'], 'dataLimitBytes' => $plan['dataLimitBytes'],
                'unitPrice' => (int) $first['final_price'], 'unitCost' => (int) $first['wholesale_toman'],
                'expiresAt' => (int) $first['expires_at'], 'quantity' => count($items), 'items' => $items,
                'delivered' => $delivered, 'sale' => $sale, 'cost' => $cost, 'profit' => $profit];
        });
    }

    /** All holds or none. The outer registration lock serializes app and bot replays. */
    private static function enqueue(PDO $db, int $seller, int $actor, array $rows): void
    {
        $now = time();
        $issue = $db->prepare('INSERT INTO checkout_seller_invoice (id,draft_id,issued_at) VALUES (UNHEX(?),?,?)');
        $job = $db->prepare("INSERT INTO checkout_seller_delivery (invoice_id,state) VALUES (UNHEX(?),'ready_for_delivery')");
        foreach ($rows as $row) {
            $draft = CheckoutDrafts::lockActive($db, $seller, 'owner:' . $actor, (int) $row['draft_id'], $now);
            if (!$draft || $row['state'] !== null || $draft['request_reference'] !== $row['id']
                || $draft['wholesale_toman'] === null || $draft['forapp_account'] !== null) {
                throw new DomainException('Invalid or expired owner quote');
            }
            $issue->execute([$row['id'], $row['draft_id'], $now]);
            $job->execute([$row['id']]);
            if (str_starts_with($row['operation_key'], CheckoutRenewals::KEY)) {
                CheckoutRenewals::attach($db, $seller, 'owner:' . $actor, $row['id'],
                    substr($row['operation_key'], strlen(CheckoutRenewals::KEY)), $now);
            }
            SellerCredit::reserve($db, $seller, $row['id'], (int) $draft['wholesale_toman'], $now);
        }
    }
}
