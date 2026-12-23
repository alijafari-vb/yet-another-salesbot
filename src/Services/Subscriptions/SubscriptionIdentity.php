<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use Faoxima\Core\Database\SelectCache;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use PDO;
use RuntimeException;

/** Append observations only while holding the invoice row lock. Names never grant access. */
final class SubscriptionIdentity
{
    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS subscription_identity_history (
            sequence_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            service_key BINARY(16) NOT NULL, invoice_id VARBINARY(800) NOT NULL,
            owner_id VARBINARY(160) NOT NULL, panel VARBINARY(800) NOT NULL,
            account_name VARBINARY(800) NOT NULL, provider_id VARBINARY(32),
            recorded_at BIGINT UNSIGNED NOT NULL,
            KEY by_invoice (invoice_id,sequence_id), KEY by_service (service_key,sequence_id),
            KEY former_name (account_name,invoice_id)
        ) ENGINE=InnoDB";
    }

    public static function record(PDO $db, array $row): string
    {
        if (!$db->inTransaction()) {
            throw new RuntimeException('Identity change requires a locked subscription');
        }
        $id = (string) $row['id_invoice'];
        $read = $db->prepare('SELECT LOWER(HEX(service_key)), owner_id, panel, account_name, provider_id
            FROM subscription_identity_history WHERE invoice_id=? ORDER BY sequence_id DESC LIMIT 1 FOR UPDATE');
        $read->execute([$id]);
        $last = $read->fetch(PDO::FETCH_NUM);
        $key = $last[0] ?? bin2hex(random_bytes(16));
        $state = [(string) $row['id_user'], $row['Service_location'], $row['username'], ServiceSearch::cachedPanelUserId($row)];
        if (!$last || array_slice($last, 1) !== $state) {
            $db->prepare('INSERT INTO subscription_identity_history
                (service_key,invoice_id,owner_id,panel,account_name,provider_id,recorded_at)
                VALUES (UNHEX(?),?,?,?,?,?,UNIX_TIMESTAMP())')->execute([$key, $id, ...$state]);
        }
        return $key;
    }

    /** Reconcile an already applied provider rename, including a lost reply. Never issue a remote rename. */
    public static function reconcileName(PDO $db, object $provider, string $id, string $owner, string $expected, string $name): string
    {
        if (!preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/', $name) || !SubscriptionInvoice::holdChange($db, $id)) {
            throw new RuntimeException('Invalid or busy subscription');
        }
        try {
            $row = SubscriptionRefunds::invoice($db, $id, $owner);
            $known = $row ? ServiceSearch::cachedPanelUserId($row) : null;
            if ($known === null || !in_array($row['username'], [$expected, $name], true) || !SubscriptionRefunds::eligible($row)) {
                throw new RuntimeException('Verified subscription required');
            }
            $panel = $row['Service_location'];
            $type = $db->prepare('SELECT type FROM marzban_panel WHERE name_panel=?');
            $type->execute([$panel]);
            if ($type->fetchAll(PDO::FETCH_COLUMN) !== ['rebecca']) {
                throw new RuntimeException('Unsupported panel');
            }
            $remote = $provider->DataUser($panel, $name, 'links', $id);
            if (($remote['username'] ?? null) !== $name || !in_array($remote['status'] ?? '', ['active','on_hold'], true)
                || ServiceSearch::numericId($remote['panel_user_id'] ?? null) !== $known) {
                throw new RuntimeException('Provider identity mismatch');
            }
            $key = Store::tx($db, static function (PDO $db) use ($row, $id, $owner, $name, $known): string {
                $current = SubscriptionRefunds::invoice($db, $id, $owner, true);
                if ($current !== $row || SubscriptionInvoice::pendingMutation($db, $row) !== null
                    || SubscriptionInvoice::sharesPanelAccount($db, array_replace($row, ['username' => $name]))) {
                    throw new RuntimeException('Conflicting subscription change');
                }
                $key = self::record($db, $row);
                if ($name !== $row['username']) {
                    $info = json_decode($row['user_info'], true, 512, JSON_THROW_ON_ERROR);
                    $info = array_intersect_key($info, array_flip(['expire','data_limit','used_traffic','traffic_sample','status']));
                    $info += ['username' => $name, 'panel_user_id' => $known];
                    $json = json_encode($info, JSON_THROW_ON_ERROR);
                    $db->prepare('UPDATE invoice SET username=?, user_info=? WHERE id_invoice=? AND id_user=?')
                        ->execute([$name, $json, $id, $owner]);
                    self::record($db, array_replace($row, ['username' => $name, 'user_info' => $json]));
                }
                return $key;
            });
            SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $id);
            SubscriptionStatus::invalidate($panel, $expected, $id);
            SubscriptionStatus::invalidate($panel, $name, $id);
            return $key;
        } finally {
            SubscriptionInvoice::releaseChange($db, $id);
        }
    }
}
