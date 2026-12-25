<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionStatus;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/** Read model only. Imported subscriptions never enter checkout, fulfillment or the ledger. */
final class CheckoutSubscriptions
{
    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS checkout_subscription_snapshot (
            tenant_id BIGINT UNSIGNED NOT NULL,
            customer_id VARBINARY(128) NOT NULL,
            source ENUM('rebecca','import') NOT NULL,
            service_id BINARY(16) NOT NULL,
            observed_at BIGINT UNSIGNED NULL,
            first_seen BIGINT UNSIGNED NOT NULL,
            observation TEXT NOT NULL,
            PRIMARY KEY (tenant_id, source, service_id),
            KEY customer_services (tenant_id, customer_id, source, first_seen)
        ) ENGINE=InnoDB";
    }

    /** The worker has already verified the panel, owner, account and service binding. */
    public static function verified(PDO $db, int $seller, string $customer, string $id, array $remote): void
    {
        try {
            self::observe($db, $seller, $customer, $id, $remote);
        } catch (\Throwable $error) {
            // A missing projection during rolling upgrade must never repeat an external write.
            error_log('[subscription-snapshot] ' . $error::class . ' ' . $error->getCode());
        }
    }

    public static function observe(PDO $db, int $seller, string $customer, string $id, array $remote): void
    {
        self::save($db, $seller, $customer, 'rebecca', $id, $remote, time());
    }

    /** Trusted migration input only. Identity must come from an approved ownership mapping. */
    public static function import(PDO $db, int $seller, string $customer, string $id, array $data, ?int $observed): void
    {
        self::save($db, $seller, $customer, 'import', $id, $data, $observed);
    }

    private static function save(PDO $db, int $seller, string $customer, string $source, string $id, array $data, ?int $observed): void
    {
        if ($seller < 1 || $customer === '' || strlen($customer) > 128 || !preg_match('/\A[a-f0-9]{32}\z/', $id)
            || ($observed !== null && ($observed < 1 || $observed > time()))) {
            throw new InvalidArgumentException('Invalid subscription identity or observation time');
        }
        $info = [];
        foreach (['used_traffic', 'data_limit', 'expire'] as $field) {
            if (is_int($data[$field] ?? null) && $data[$field] >= 0) $info[$field] = $data[$field];
        }
        if (in_array($data['status'] ?? null, ['active', 'expired', 'disabled', 'limited', 'on_hold'], true)) {
            $info['status'] = $data['status'];
        }
        if (is_string($data['subscriptionName'] ?? null) && $data['subscriptionName'] !== ''
            && mb_strlen($data['subscriptionName']) <= 80) {
            $info['subscriptionName'] = $data['subscriptionName'];
        }
        foreach (['tag', 'memo'] as $field) {
            if (is_string($data[$field] ?? null) && mb_strlen($data[$field]) <= 120) $info[$field] = $data[$field];
        }
        if (is_bool($data['wholesale'] ?? null)) $info['wholesale'] = $data['wholesale'];
        $write = $db->prepare('INSERT INTO checkout_subscription_snapshot
            (tenant_id, customer_id, source, service_id, observed_at, first_seen, observation)
            VALUES (?, ?, ?, UNHEX(?), ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                observation = IF(customer_id = VALUES(customer_id) AND VALUES(observed_at) >= COALESCE(observed_at,0),
                    VALUES(observation), observation),
                observed_at = IF(customer_id = VALUES(customer_id) AND VALUES(observed_at) >= COALESCE(observed_at,0),
                    VALUES(observed_at), observed_at)');
        $write->execute([$seller, $customer, $source, $id, $observed, time(), json_encode($info, JSON_THROW_ON_ERROR)]);
        $check = $db->prepare('SELECT customer_id FROM checkout_subscription_snapshot
            WHERE tenant_id = ? AND source = ? AND service_id = UNHEX(?)');
        $check->execute([$seller, $source, $id]);
        if ($check->fetchColumn() !== $customer) throw new RuntimeException('Subscription owner conflict');
    }

    public static function page(PDO $db, int $seller, string $customer, ?string $linked, ?string $after, int $size = 25, ?int $registeredOwner = null): array
    {
        if ($size < 1 || $size > 25) throw new InvalidArgumentException('Invalid service page size');
        $scope = [$seller, $customer, $linked ?? $customer];
        $sql = "SELECT * FROM (
            SELECT CONCAT('p', LOWER(HEX(i.id))) AS cursor_id, i.issued_at AS started, s.source, s.observed_at, s.observation,
                d.delivery_terms AS delivery_terms
            FROM checkout_seller_invoice i JOIN checkout_draft d ON i.draft_id = d.id
            JOIN checkout_seller_delivery f ON f.invoice_id = i.id
            LEFT JOIN checkout_subscription_snapshot s ON s.tenant_id = d.tenant_id AND s.customer_id = d.customer_id
                AND s.source = 'rebecca' AND s.service_id = i.id
            WHERE d.tenant_id = ? AND d.customer_id IN (?, ?) AND f.state = 'delivered' AND d.operation_key LIKE ?
            UNION ALL
            SELECT CONCAT('i', LOWER(HEX(service_id))), first_seen, source, observed_at, observation, NULL
            FROM checkout_subscription_snapshot WHERE tenant_id = ? AND customer_id IN (?, ?) AND source = 'import'
        ";
        $params = [...$scope, CheckoutChannels::PURCHASE_KEY . '%', ...$scope];
        // Show custody without granting access to the prior owner's invoices or pricing.
        if ($registeredOwner !== null && preg_match('/\A[1-9][0-9]{0,18}\z/', $customer)) {
            $sql .= " UNION ALL
                SELECT CONCAT('t', LOWER(HEX(t.id))), t.closed_at, 'rebecca', s.observed_at, s.observation, NULL
                FROM checkout_subscription_transfer t
                LEFT JOIN checkout_subscription_snapshot s ON s.tenant_id=t.tenant_id AND s.service_id=t.source_id
                    AND s.source='rebecca' AND s.customer_id=CONCAT('owner:',t.owner_id)
                WHERE t.tenant_id=? AND t.owner_id=? AND t.recipient_id=? AND t.state='received'";
            array_push($params, $seller, $registeredOwner, $customer);
        }
        $sql .= ') services';
        if ($after !== null) {
            $sql .= ' WHERE started < ? OR (started = ? AND cursor_id < ?)';
            [$stamp, $cursor] = explode('-', $after);
            array_push($params, $stamp, $stamp, $cursor);
        }
        $read = $db->prepare($sql . ' ORDER BY started DESC, cursor_id DESC LIMIT ' . ($size + 1));
        $read->execute($params);
        $rows = $read->fetchAll(PDO::FETCH_ASSOC);
        $now = time();
        $items = [];
        foreach (array_slice($rows, 0, $size) as $row) {
            $id = substr($row['cursor_id'], 1);
            $info = json_decode($row['observation'] ?? '[]', true, 4, JSON_THROW_ON_ERROR);
            $terms = json_decode($row['delivery_terms'] ?? 'null', true, 4, JSON_THROW_ON_ERROR);
            if (!is_array($terms)) $terms = [];
            $status = SubscriptionStatus::providerState($info, $now);
            $subscriptionName = is_string($terms['subscriptionName'] ?? null) ? $terms['subscriptionName']
                : (is_string($info['subscriptionName'] ?? null) ? $info['subscriptionName'] : null);
            $items[] = [
                'service_id' => $id,
                ...($row['cursor_id'][0] === 't' ? ['transferred' => true] : []),
                'invoice_id' => $row['cursor_id'][0] === 'p' ? $id : null,
                'source' => $row['source'], 'status' => $status,
                'subscriptionName' => $subscriptionName,
                'tag' => is_string($terms['tag'] ?? null) ? $terms['tag'] : (is_string($info['tag'] ?? null) ? $info['tag'] : ''),
                'memo' => is_string($terms['memo'] ?? null) ? $terms['memo'] : (is_string($info['memo'] ?? null) ? $info['memo'] : ''),
                'wholesale' => (bool)($terms['wholesale'] ?? $info['wholesale'] ?? false),
                'observed_at' => $row['observed_at'] === null ? null : (int) $row['observed_at'],
                'used_bytes' => $info['used_traffic'] ?? null,
            ] + ServiceSearch::usage(['Status' => $status, 'panel_usage' => $info], $now);
        }
        return ['items' => $items, 'next' => count($rows) > $size ? $rows[$size - 1]['started'] . '-' . $rows[$size - 1]['cursor_id'] : null];
    }
}
