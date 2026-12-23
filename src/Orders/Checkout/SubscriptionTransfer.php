<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Runtime\SellerBotRegistry;
use PDO;

/** Custody changes independently of immutable orders, provider binding and accounting. */
final class SubscriptionTransfer
{
    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS checkout_subscription_transfer (
            id BINARY(16) PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL,
            owner_id BIGINT UNSIGNED NOT NULL, recipient_id BIGINT UNSIGNED NOT NULL,
            source_id BINARY(16) NULL, live_source BINARY(16) NULL UNIQUE,
            state ENUM('requested','offered','cancelled','declined','rotating','received') NOT NULL,
            created_at BIGINT UNSIGNED NOT NULL, expires_at BIGINT UNSIGNED NOT NULL,
            offered_at BIGINT UNSIGNED NULL, accepted_at BIGINT UNSIGNED NULL,
            write_at BIGINT UNSIGNED NULL, closed_at BIGINT UNSIGNED NULL,
            new_link VARBINARY(2048) NULL,
            KEY inbox (tenant_id,recipient_id,created_at),
            FOREIGN KEY (source_id) REFERENCES checkout_owner_item(item_id)
        ) ENGINE=InnoDB";
    }

    /** Only the authenticated recipient can create a code or accept a specific offer. */
    public static function handle(PDO $db, string $channel, int $actor, array $data): array
    {
        $config = CheckoutChannels::parse(getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true) ?: '{}')[$channel] ?? [];
        $owner = $config['registrationOwner'] ?? 0;
        $op = $data['handoff'] ?? null;
        $code = $data['code'] ?? '';
        $source = $data['source'] ?? '';
        $sender = $actor === $owner;
        if (array_diff(array_keys($data), ['handoff','code','source']) || !$owner || $actor <= 0 || !is_string($op) || !is_string($code) || !is_string($source)
            || !in_array($op, $sender ? ['offer','cancel'] : ['request','inbox','accept','decline'], true)
            || (!in_array($op, ['request','inbox'], true) && !preg_match('/\A[a-f0-9]{32}\z/', $code))
            || ($op === 'offer' && !preg_match('/\A[a-f0-9]{32}\z/', $source))) {
            throw new DomainException('Invalid transfer');
        }
        $seller = $config['sellerId'];
        $authorize = static function () use ($db, $config, $channel): void {
            if (SellerBotRegistry::status($db, $channel, $config, true) !== 'active') {
                throw new DomainException('Inactive seller');
            }
        };
        $scope = [$seller, $owner];
        $result = Store::tx($db, static function () use ($db, $authorize, $scope, $actor, $op, $source, $code, $sender): array {
            $authorize();
            $now = time();
            if ($op === 'request') {
                $read = $db->prepare("SELECT LOWER(HEX(id)) FROM checkout_subscription_transfer
                    WHERE tenant_id=? AND owner_id=? AND recipient_id=? AND state='requested' AND expires_at>?");
                $read->execute([...$scope, $actor, $now]);
                if (!$read->fetchColumn()) {
                    if (!StorePolicy::effective($db,$scope[0],true)['transfer']) throw new DomainException();
                    $db->prepare("INSERT INTO checkout_subscription_transfer
                        (id,tenant_id,owner_id,recipient_id,state,created_at,expires_at)
                        VALUES (UNHEX(?),?,?,?,'requested',?,?)")
                        ->execute([bin2hex(random_bytes(16)), ...$scope, $actor, $now, $now + 900]);
                }
            } elseif ($op !== 'inbox') {
                $read = $db->prepare('SELECT recipient_id,state,expires_at,LOWER(HEX(source_id)) AS source
                    FROM checkout_subscription_transfer WHERE tenant_id=? AND owner_id=? AND id=UNHEX(?) FOR UPDATE');
                $read->execute([...$scope, $code]);
                $row = $read->fetch(PDO::FETCH_ASSOC);
                if (!$row || (!$sender && (int) $row['recipient_id'] !== $actor)) throw new DomainException('Unknown transfer');
                if ($op === 'accept' && in_array($row['state'], ['rotating','received'], true)) {
                    return ['state' => $row['state']];
                }
                if ($row['expires_at'] <= $now) throw new DomainException('Expired transfer');
                if ($op === 'offer') {
                    if ($row['state'] === 'offered' && $row['source'] === $source) return ['state' => 'offered'];
                    if ($row['state'] !== 'requested') throw new DomainException('Used code');
                    if (!StorePolicy::effective($db,$scope[0],true)['transfer']) throw new DomainException();
                    $purchase = CheckoutRenewals::source($db, $scope[0], 'owner:' . $actor, $source, true);
                    if (empty($purchase['panel_name'])) throw new DomainException('Unverified purchase');
                    $db->prepare("UPDATE checkout_subscription_transfer SET live_source=NULL, state='cancelled', closed_at=?
                        WHERE live_source=UNHEX(?) AND state='offered' AND expires_at<=?")->execute([$now, $source, $now]);
                    OwnerQuote::generation($db, [$source]);
                    $db->prepare("UPDATE checkout_subscription_transfer SET state='offered', offered_at=?,
                        source_id=UNHEX(?), live_source=UNHEX(?) WHERE id=UNHEX(?)")->execute([$now, $source, $source, $code]);
                    return ['state' => 'offered'];
                }
                if ($row['state'] !== 'offered' && !($op === 'decline' && $row['state'] === 'requested')) {
                    throw new DomainException('Not offered');
                }
                if ($op === 'accept') {
                    if (!StorePolicy::effective($db,$scope[0],true)['transfer']) throw new DomainException();
                    $db->prepare("UPDATE checkout_subscription_transfer SET state='rotating', accepted_at=? WHERE id=UNHEX(?)")
                        ->execute([$now, $code]);
                    return ['state' => 'rotating'];
                }
                $db->prepare('UPDATE checkout_subscription_transfer SET state=?, live_source=NULL, closed_at=? WHERE id=UNHEX(?)')
                    ->execute([$sender ? 'cancelled' : 'declined', $now, $code]);
            }
            return ['state' => 'updated'];
        });

        if ($result['state'] === 'rotating') {
            self::complete($db, $authorize, $seller, $owner, $actor, $code);
        }
        if ($sender) return $result;
        return Store::tx($db, static function () use ($db, $authorize, $scope, $actor): array {
            $authorize();
            $read = $db->prepare("SELECT LOWER(HEX(t.id)) AS code,t.state,t.expires_at AS expiresAt,o.panel_name AS name,
                CASE WHEN t.state='received' THEN t.new_link END AS link,
                snap.observation,snap.observed_at AS observedAt
                FROM checkout_subscription_transfer t LEFT JOIN checkout_owner_item o ON o.item_id=t.source_id
                LEFT JOIN checkout_subscription_snapshot snap ON snap.tenant_id=t.tenant_id AND snap.service_id=t.source_id
                    AND snap.source='rebecca' AND snap.customer_id=CONCAT('owner:',t.owner_id)
                WHERE t.tenant_id=? AND t.owner_id=? AND t.recipient_id=?
                AND (t.state IN ('received','rotating') OR (t.state IN ('requested','offered') AND t.expires_at>?))
                ORDER BY t.created_at DESC");
            $read->execute([...$scope, $actor, time()]);
            $items = [];
            foreach ($read->fetchAll(PDO::FETCH_ASSOC) as $item) {
                $snapshot = json_decode($item['observation'] ?? '{}', true, 4, JSON_THROW_ON_ERROR);
                unset($item['observation']);
                $item['serviceExpiry'] = $snapshot['expire'] ?? null;
                $item['limitBytes'] = $snapshot['data_limit'] ?? null;
                $items[] = $item;
            }
            return ['items' => $items];
        });
    }

    private static function complete(PDO $db, callable $authorize, int $seller, int $owner, int $actor, string $code): void
    {
        $read = $db->prepare("SELECT LOWER(HEX(t.source_id)) AS source,t.write_at,r.subscription_url
            FROM checkout_subscription_transfer t JOIN checkout_seller_delivery_result r ON r.invoice_id=t.source_id
            WHERE t.id=UNHEX(?) AND t.tenant_id=? AND t.owner_id=? AND t.recipient_id=? AND t.state='rotating'");
        $read->execute([$code, $seller, $owner, $actor]);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        if (!$row) return;
        // Commit the attempt before sending. On a lost response, retry only the verification.
        $claim = static function () use ($db, $authorize, $code): bool {
            return Store::tx($db, static function () use ($db, $authorize, $code): bool {
                $authorize();
                $write = $db->prepare("UPDATE checkout_subscription_transfer SET write_at=?
                    WHERE id=UNHEX(?) AND state='rotating' AND write_at IS NULL");
                $write->execute([time(), $code]);
                return $write->rowCount() === 1;
            });
        };
        $router = new CheckoutDeliveryRouter($db, getenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES', true) ?: '');
        $link = $router->transfer($seller, 'owner:' . $owner, $row['source'], $row['subscription_url'],
            $row['write_at'] === null ? $claim : null);
        Store::tx($db, static function () use ($db, $authorize, $link, $code): void {
            $authorize();
            $db->prepare("UPDATE checkout_subscription_transfer SET state='received', new_link=?, closed_at=?
                WHERE id=UNHEX(?) AND state='rotating' AND write_at IS NOT NULL")->execute([$link, time(), $code]);
        });
    }
}
