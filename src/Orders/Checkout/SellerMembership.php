<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Api\Runtime\SellerReview;
use Faoxima\Payments\Fulfillment\Store;
use PDO;

final class SellerMembership
{
    // Checkout can be installed before the account tables. Provisioning checks both sides.
    public static function schema(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS seller_membership (
                application_id BINARY(16) PRIMARY KEY, tenant_id BIGINT UNSIGNED NULL UNIQUE,
                tier ENUM('standard','plus') NOT NULL DEFAULT 'standard',
                suspended TINYINT UNSIGNED NOT NULL DEFAULT 0, expires_at BIGINT UNSIGNED NULL,
                revision BIGINT UNSIGNED NOT NULL DEFAULT 1, reason VARCHAR(180) NOT NULL DEFAULT ''
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS seller_membership_event (
                application_id BINARY(16) NOT NULL, revision BIGINT UNSIGNED NOT NULL,
                operation VARCHAR(16) NOT NULL, reviewer VARCHAR(255) NOT NULL, reason VARCHAR(180) NOT NULL,
                tier VARCHAR(16) NOT NULL, suspended TINYINT UNSIGNED NOT NULL, expires_at BIGINT UNSIGNED NULL,
                changed_at DATETIME(6) NOT NULL, PRIMARY KEY(application_id,revision),
                FOREIGN KEY(application_id) REFERENCES seller_membership(application_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];
    }

    private static function describe(array $row): array
    {
        $until = isset($row['expires_at']) ? (int) $row['expires_at'] : null;
        $status = !empty($row['suspended']) ? 'suspended' : ($until !== null && $until <= time() ? 'expired' : 'active');
        $level = $row['tier'] ?? 'standard';
        return ['status' => $status, 'level' => $level, 'revision' => (int) ($row['revision'] ?? 1),
            'expiresAt' => $until, 'reason' => $row['reason'] ?? '',
            'support' => $status === 'active' && $level === 'plus' ? 'seller' : 'platform'];
    }

    public static function read(PDO $db, string $reference, bool $lock = false): array
    {
        $q = $db->prepare('SELECT * FROM seller_membership WHERE application_id=UNHEX(?)' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([$reference]);
        $row = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        return self::describe($row) + ['wholesaleBound' => isset($row['tenant_id'])];
    }

    public static function listing(PDO $db, int $source): array
    {
        $q = $db->prepare('SELECT HEX(a.id) AS reference, u.login_key AS username, m.*
            FROM seller_application a JOIN storefront_account u ON a.account_id=u.id
            JOIN seller_draft_member d ON d.application_id=a.id AND d.account_id=a.account_id
            LEFT JOIN seller_membership m ON m.application_id=a.id
            WHERE a.source_id=? AND d.revoked_at IS NULL ORDER BY a.accepted_at DESC,a.id');
        $q->execute([$source]);
        return array_map(static fn ($row) => self::describe($row) +
            ['reference' => $row['reference'], 'username' => $row['username']], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function lock(PDO $db, string $ref): array
    {
        if (!preg_match('/\A[0-9a-fA-F]{32}\z/', $ref)) throw new DomainException();
        $q = $db->prepare('SELECT a.source_id FROM seller_application a JOIN seller_draft_member d
            ON d.application_id=a.id AND d.account_id=a.account_id
            WHERE a.id=UNHEX(?) AND d.revoked_at IS NULL FOR UPDATE');
        $q->execute([$ref]);
        $source = $q->fetchColumn();
        if (!$source) throw new DomainException();
        // Pre-upgrade accepted drafts have no membership row until first management action.
        $db->prepare('INSERT INTO seller_membership (application_id) VALUES (UNHEX(?))
            ON DUPLICATE KEY UPDATE application_id=application_id')->execute([$ref]);
        $q = $db->prepare('SELECT * FROM seller_membership WHERE application_id=UNHEX(?) FOR UPDATE');
        $q->execute([$ref]);
        return ['source' => (int) $source] + $q->fetch(PDO::FETCH_ASSOC);
    }

    /** Only the trusted provisioning process may associate an existing checkout tenant. */
    public static function bind(PDO $db, string $reference, int $tenant): void
    {
        Store::tx($db, static fn () => self::bindLocked($db, $reference, $tenant));
    }

    public static function bindLocked(PDO $db, string $reference, int $tenant): void
    {
        if (!$db->inTransaction()) throw new DomainException();
        $row = self::lock($db, $reference);
        if ($tenant <= 0 || $tenant === $row['source']
            || ($row['tenant_id'] !== null && (int) $row['tenant_id'] !== $tenant)) {
            throw new DomainException();
        }
        $db->prepare('UPDATE seller_membership SET tenant_id=? WHERE application_id=UNHEX(?)')->execute([$tenant, $reference]);
    }

    public static function change(PDO $db, int $source, string $reference, int $revision, string $operation, string $reason, string $admin): void
    {
        $reason = trim($reason);
        if (!SellerReview::authorized($admin) || !preg_match('/\A[^\p{C}]{1,180}\z/u', str_replace('‌', ' ', $reason))) {
            throw new DomainException();
        }
        Store::tx($db, static function () use ($db, $source, $reference, $revision, $operation, $reason, $admin): void {
            $check = $db->prepare('SELECT username FROM admin WHERE username=? LOCK IN SHARE MODE');
            $check->execute([$admin]);
            if ($check->fetchColumn() !== $admin) throw new DomainException();
            $row = self::lock($db, $reference);
            if ($row['source'] !== $source || (int) $row['revision'] !== $revision) throw new DomainException();
            $tier = $row['tier'];
            $suspended = (int) $row['suspended'];
            $until = $row['expires_at'];
            if ($operation === 'renew') {
                $until = max(time(), (int) $until) + 30 * 86400;
            } elseif (in_array($operation, ['plus', 'standard'], true) && $tier !== $operation) {
                $tier = $operation;
            } elseif (($operation === 'suspend' && !$suspended) || ($operation === 'resume' && $suspended)) {
                $suspended = (int) ($operation === 'suspend');
            } else {
                throw new DomainException();
            }
            $db->prepare('UPDATE seller_membership SET tier=?, suspended=?, expires_at=?, revision=revision+1, reason=?
                WHERE application_id=UNHEX(?)')->execute([$tier, $suspended, $until, $reason, $reference]);
            $db->prepare('INSERT INTO seller_membership_event
                (application_id,revision,operation,reviewer,reason,tier,suspended,expires_at,changed_at)
                VALUES (UNHEX(?),?,?,?,?,?,?,?,UTC_TIMESTAMP(6))')
                ->execute([$reference, $revision + 1, $operation, $admin, $reason, $tier, $suspended, $until]);
        });
    }

    public static function tenant(PDO $db, int $tenant, bool $lock = false): ?array
    {
        $q = $db->prepare('SELECT * FROM seller_membership WHERE tenant_id=?' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([$tenant]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        // A revoked or missing owner cannot keep selling or answering as the seller.
        $owner = $db->prepare('SELECT 1 FROM seller_application a JOIN seller_draft_member d
            ON a.id=d.application_id AND a.account_id=d.account_id WHERE a.id=? AND d.revoked_at IS NULL');
        $owner->execute([$row['application_id']]);
        if (!$owner->fetchColumn()) $row['suspended'] = 1;
        return self::describe($row);
    }
}
