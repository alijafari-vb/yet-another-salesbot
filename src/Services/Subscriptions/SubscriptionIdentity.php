<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use Faoxima\Core\Database\SelectCache;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Panels\Drivers\RebeccaException;
use PDO;
use RuntimeException;
use Throwable;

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
            $key = self::applyNameLocked($db, $row, $id, $owner, $name, $known);
            SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $id);
            SubscriptionStatus::invalidate($panel, $expected, $id);
            SubscriptionStatus::invalidate($panel, $name, $id);
            return $key;
        } finally {
            SubscriptionInvoice::releaseChange($db, $id);
        }
    }

    private static function applyNameLocked(PDO $db, array $row, string $id, string $owner, string $name, string $known): string
    {
        return Store::tx($db, static function (PDO $db) use ($row, $id, $owner, $name, $known): string {
            $current = SubscriptionRefunds::invoice($db, $id, $owner, true);
            if ($current !== $row || SubscriptionInvoice::pendingMutation($db, $row) !== null
                || SubscriptionInvoice::sharesPanelAccount($db, array_replace($row, ['username' => $name]))) {
                throw new RuntimeException('Conflicting subscription change');
            }
            $key = self::record($db, $row);
            if ($name !== $row['username']) {
                $info = json_decode($row['user_info'], true, 512, JSON_THROW_ON_ERROR);
                $info = is_array($info) ? array_intersect_key($info, array_flip(['expire','data_limit','used_traffic','traffic_sample','status'])) : [];
                $info += ['username' => $name, 'panel_user_id' => $known];
                $json = json_encode($info, JSON_THROW_ON_ERROR);
                $db->prepare('UPDATE invoice SET username=?, user_info=? WHERE id_invoice=? AND id_user=?')
                    ->execute([$name, $json, $id, $owner]);
                self::record($db, array_replace($row, ['username' => $name, 'user_info' => $json]));
            }
            return $key;
        });
    }

    /**
     * Rename a provider account by its immutable ID and commit the verified identity change locally.
     * Ambiguous provider outcomes stay untouched for explicit reconciliation; never guesses or retries a second PATCH.
     */
    public static function rename(PDO $db, object $provider, string $id, string $owner, string $expected, string $name, ?int $adminId = null): array
    {
        $result = static fn (bool $ok, string $status, string $code, string $message, array $extra = []): array =>
            array_merge(['ok' => $ok, 'status' => $status, 'code' => $code, 'message' => $message, 'old' => $expected, 'new' => $name], $extra);
        if (!preg_match('/\A[A-Za-z0-9._@-]{3,32}\z/', $name) || $expected === '' || $name === $expected) {
            return $result(false, 'rejected', Rebecca::ERR_INVALID_REQUEST, 'Invalid rename request');
        }
        if (!SubscriptionInvoice::holdChange($db, $id)) {
            return $result(false, 'conflict', Rebecca::ERR_CONFLICT, 'Another subscription change is in progress');
        }
        try {
            $row = SubscriptionRefunds::invoice($db, $id, $owner);
            $known = $row ? ServiceSearch::cachedPanelUserId($row) : null;
            if ($row === null) {
                return $result(false, 'not_found', Rebecca::ERR_NOT_FOUND, 'Subscription not found');
            }
            if ($known === null || !SubscriptionRefunds::eligible($row)) {
                return $result(false, 'rejected', Rebecca::ERR_IDENTITY_MISMATCH, 'Verified subscription with a stable provider ID is required');
            }
            $panel = (string) $row['Service_location'];
            $type = $db->prepare('SELECT type FROM marzban_panel WHERE name_panel=?');
            $type->execute([$panel]);
            if ($type->fetchAll(PDO::FETCH_COLUMN) !== ['rebecca']) {
                return $result(false, 'rejected', Rebecca::ERR_CAPABILITY_MISSING, 'Unsupported panel');
            }
            if (!in_array($row['username'], [$expected, $name], true)) {
                return $result(false, 'conflict', Rebecca::ERR_CONFLICT, 'Local subscription name changed');
            }
            if (SubscriptionInvoice::pendingMutation($db, $row) !== null
                || SubscriptionInvoice::sharesPanelAccount($db, array_replace($row, ['username' => $name]))) {
                return $result(false, 'conflict', Rebecca::ERR_CONFLICT, 'Conflicting subscription change');
            }
            if ($row['username'] === $name) {
                $read = self::readProviderName($provider, $panel, $known, $name, $id);
                if (($read['status'] ?? '') === 'Unsuccessful' || ($read['username'] ?? null) !== $name
                    || ServiceSearch::numericId($read['panel_user_id'] ?? null) !== $known) {
                    return $result(false, 'review_required', Rebecca::ERR_RECONCILIATION_REQUIRED, 'Local name changed but provider identity is not confirmed');
                }
                return $result(true, 'already_renamed', 'already_renamed', 'Subscription already has the verified requested name', ['panel_user_id' => $known]);
            }
            $baseline = self::readProviderName($provider, $panel, $known, $expected, $id);
            if (($baseline['status'] ?? '') === 'Unsuccessful') {
                $failureCode = (string) ($baseline['code'] ?? Rebecca::ERR_UNAVAILABLE);
                return $result(false, $failureCode === Rebecca::ERR_NOT_FOUND ? 'not_found' : 'rejected', $failureCode,
                    (string) ($baseline['msg'] ?? 'Provider lookup failed'));
            }
            if (($baseline['username'] ?? null) !== $expected || !in_array($baseline['status'] ?? '', ['active', 'on_hold'], true)
                || ServiceSearch::numericId($baseline['panel_user_id'] ?? null) !== $known) {
                return $result(false, 'rejected', Rebecca::ERR_IDENTITY_MISMATCH, 'Provider identity mismatch');
            }
            if ($adminId !== null && isset($baseline['admin_id']) && ServiceSearch::numericId($baseline['admin_id']) !== $adminId) {
                return $result(false, 'rejected', Rebecca::ERR_IDENTITY_MISMATCH, 'Provider admin mismatch');
            }
            if (!method_exists($provider, 'RenameUser')) {
                return $result(false, 'rejected', Rebecca::ERR_CAPABILITY_MISSING, 'Provider rename capability is unavailable');
            }
            $rawBaseline = is_array($baseline['raw'] ?? null) ? $baseline['raw'] : [
                'id' => ServiceSearch::numericId($baseline['panel_user_id'] ?? null),
                'username' => $baseline['username'] ?? $expected,
                'status' => $baseline['status'] ?? '',
                'admin_id' => $baseline['admin_id'] ?? null,
                'service_id' => $baseline['service_id'] ?? null,
                'note' => $baseline['note'] ?? null,
                'used_traffic' => $baseline['used_traffic'] ?? null,
                'expire' => $baseline['expire'] ?? null,
                'data_limit' => $baseline['data_limit'] ?? null,
            ];
            try {
                $remote = $provider->RenameUser($panel, $expected, $name, (int) $known, $adminId, $rawBaseline);
            } catch (RebeccaException $failure) {
                $code = $failure->errorCode;
                $details = $failure->details;
                return $result(false, in_array($code, [Rebecca::ERR_RECONCILIATION_REQUIRED, Rebecca::ERR_INCOMPLETE_RESPONSE], true)
                    || !empty($details['applied']) ? 'review_required' : 'rejected', $code, $failure->getMessage(), [
                        'applied' => $details['applied'] ?? null,
                    ]);
            } catch (Throwable $failure) {
                return $result(false, 'review_required', Rebecca::ERR_RECONCILIATION_REQUIRED, 'Provider rename outcome requires reconciliation', ['applied' => null]);
            }
            if (($remote['status'] ?? false) === false) {
                $code = (string) ($remote['code'] ?? Rebecca::ERR_UNAVAILABLE);
                $review = in_array($code, [Rebecca::ERR_RECONCILIATION_REQUIRED, Rebecca::ERR_INCOMPLETE_RESPONSE], true)
                    || !empty($remote['applied']);
                return $result(false, $review ? 'review_required' : ($code === Rebecca::ERR_NOT_FOUND ? 'not_found' :
                    ($code === Rebecca::ERR_CONFLICT ? 'conflict' : 'rejected')), $code,
                    (string) ($remote['msg'] ?? 'Provider rename failed'), ['applied' => $remote['applied'] ?? null]);
            }
            $after = is_array($remote['data'] ?? null) ? $remote['data'] : [];
            if (($after['username'] ?? null) !== $name || ServiceSearch::numericId($after['id'] ?? null) !== $known) {
                return $result(false, 'review_required', Rebecca::ERR_RECONCILIATION_REQUIRED, 'Provider rename read-back identity is incomplete');
            }
            foreach (['admin_id', 'service_id', 'note', 'used_traffic', 'expire', 'data_limit', 'status'] as $key) {
                $beforeValue = $rawBaseline[$key] ?? null;
                $afterValue = $after[$key] ?? null;
                if (is_numeric($beforeValue) && is_numeric($afterValue)) {
                    $same = (int) $beforeValue === (int) $afterValue;
                } else {
                    $same = $beforeValue === $afterValue;
                }
                if (!$same) {
                    return $result(false, 'review_required', Rebecca::ERR_IDENTITY_MISMATCH, 'Provider rename changed protected subscription fields', ['field' => $key]);
                }
            }
            $key = self::applyNameLocked($db, $row, $id, $owner, $name, $known);
            SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $id);
            SubscriptionStatus::invalidate($panel, $expected, $id);
            SubscriptionStatus::invalidate($panel, $name, $id);
            return $result(true, 'renamed', 'renamed', 'Subscription renamed and locally verified', [
                'panel_user_id' => $known, 'identity_key' => $key, 'response_lost' => !empty($remote['response_lost']),
            ]);
        } catch (Throwable $failure) {
            return $result(false, 'review_required', Rebecca::ERR_RECONCILIATION_REQUIRED, 'Local rename commit requires reconciliation');
        } finally {
            SubscriptionInvoice::releaseChange($db, $id);
        }
    }

    private static function readProviderName(object $provider, string $panel, string $known, string $username, string $invoiceId): array
    {
        if (method_exists($provider, 'DataUserById')) {
            return $provider->DataUserById($panel, (int) $known, $username);
        }
        return $provider->DataUser($panel, $username, 'links', $invoiceId, (int) $known);
    }
}
