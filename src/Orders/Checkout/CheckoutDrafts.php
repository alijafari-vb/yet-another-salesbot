<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Payments\Fulfillment\Store;
use LogicException;
use PDO;
use PDOException;

/** Pre-payment quotes scoped to a seller and customer assigned by the server. */
final class CheckoutDrafts
{
    private const DUE = 'expired_at IS NULL AND expires_at <= ?';

    public static function tableDdl(): string
    {
        return "CREATE TABLE IF NOT EXISTS checkout_draft (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            tenant_id BIGINT UNSIGNED NOT NULL,
            customer_id VARBINARY(128) NOT NULL,
            request_reference VARBINARY(128) NOT NULL,
            operation_key VARBINARY(500) NOT NULL,
            final_price BIGINT UNSIGNED NOT NULL,
            delivery_terms TEXT NULL,
            created_at BIGINT UNSIGNED NOT NULL,
            expires_at BIGINT UNSIGNED NOT NULL,
            expired_at BIGINT UNSIGNED NULL,
            forapp_account VARBINARY(64) NULL,
            wholesale_toman BIGINT UNSIGNED NULL,
            loyalty_points BIGINT UNSIGNED NULL,
            UNIQUE KEY uniq_checkout_draft_request (tenant_id,customer_id,request_reference),
            KEY idx_checkout_draft_due (expired_at,expires_at,id),
            KEY idx_checkout_draft_forapp (tenant_id,forapp_account,final_price,expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    }

    public static function open(PDO $pdo, int $tenantId, string $customerId, string $reference, string $operationKey, int $amount,
        int $now, ?array $terms = null, ?string $forappAccount = null, ?int $wholesaleToman = null, ?int $loyaltyPoints = null): ?array
    {
        [$operation, $target] = Checkout::keyParts($operationKey);
        if ($tenantId <= 0 || $customerId === '' || strlen($customerId) > 128 || $reference === '' || strlen($reference) > 128
            || $target === '' || strlen($operationKey) > 500 || !in_array($operation, Checkout::operations(), true)
            || $amount <= 0 || $now <= 0 || ($wholesaleToman !== null && $wholesaleToman <= 0) || ($loyaltyPoints ?? 0) < 0) {
            return null;
        }
        $insert = $pdo->prepare('INSERT INTO checkout_draft
            (tenant_id,customer_id,request_reference,operation_key,final_price,delivery_terms,forapp_account,wholesale_toman,loyalty_points,created_at,expires_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id');
        $insert->execute([$tenantId, $customerId, $reference, $operationKey, $amount,
            $terms === null ? null : json_encode($terms, JSON_THROW_ON_ERROR), $forappAccount, $wholesaleToman,
            $loyaltyPoints, $now, $now + RX_CK_CHOICE_TTL]);

        $read = $pdo->prepare('SELECT * FROM checkout_draft WHERE tenant_id=? AND customer_id=? AND request_reference=?');
        $read->execute([$tenantId, $customerId, $reference]);
        $draft = $read->fetch(PDO::FETCH_ASSOC);
        return $draft !== false && $draft['operation_key'] === $operationKey && (int) $draft['final_price'] === $amount ? $draft : null;
    }

    public static function find(PDO $pdo, int $tenantId, string $customerId, int $draftId): ?array
    {
        $read = $pdo->prepare('SELECT * FROM checkout_draft WHERE tenant_id=? AND customer_id=? AND id=?');
        $read->execute([$tenantId, $customerId, $draftId]);
        return $read->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function rateVersion(?array $draft): ?string
    {
        if (!is_array($draft)) return null;
        if (isset($draft['rate_version']) && is_string($draft['rate_version']) && $draft['rate_version'] !== '') {
            return $draft['rate_version'];
        }
        if (!isset($draft['delivery_terms']) || !is_string($draft['delivery_terms']) || $draft['delivery_terms'] === '') {
            return null;
        }
        $terms = json_decode($draft['delivery_terms'], true);
        return is_array($terms) && isset($terms['rateVersion']) && is_string($terms['rateVersion']) && $terms['rateVersion'] !== ''
            ? $terms['rateVersion'] : null;
    }

    public static function lockActive(PDO $pdo, int $tenantId, string $customerId, int $draftId, int $now): ?array
    {
        if (!$pdo->inTransaction()) {
            throw new LogicException('A draft lock requires a transaction.');
        }
        $read = $pdo->prepare('SELECT * FROM checkout_draft WHERE tenant_id=? AND customer_id=? AND id=?
            AND expired_at IS NULL AND expires_at > ? FOR UPDATE');
        $read->execute([$tenantId, $customerId, $draftId, $now]);
        return $read->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function hasDue(PDO $pdo, int $now): bool
    {
        return self::due($pdo, $now, 1) !== [];
    }

    public static function expire(PDO $pdo, int $tenantId, int $draftId, int $now): bool
    {
        return Store::tx($pdo, static function (PDO $pdo) use ($tenantId, $draftId, $now): bool {
            $update = $pdo->prepare('UPDATE checkout_draft SET expired_at=? WHERE tenant_id=? AND id=? AND ' . self::DUE);
            $update->execute([$now, $tenantId, $draftId, $now]);
            if ($update->rowCount() !== 1) {
                return false;
            }
            $read = $pdo->prepare('SELECT wholesale_toman,customer_id FROM checkout_draft WHERE id = ?');
            $read->execute([$draftId]);
            $draft = $read->fetch(PDO::FETCH_ASSOC);
            if (str_starts_with($draft['customer_id'], 'owner:')) {
                OwnerQuote::releaseUnused($pdo, $tenantId, $draftId);
            }
            if ($draft['wholesale_toman'] !== null) {
                SellerCredit::releaseUnpaid($pdo, $tenantId, $draftId, $now);
            }
            return true;
        });
    }

    public static function expireDue(PDO $pdo, int $now): int
    {
        $count = 0;
        foreach (self::due($pdo, $now, 100) as $job) {
            $count += (int) self::expire($pdo, (int) $job['tenant_id'], (int) $job['id'], $now);
        }
        return $count;
    }

    private static function due(PDO $pdo, int $now, int $limit): array
    {
        try {
            $read = $pdo->prepare('SELECT id,tenant_id FROM checkout_draft WHERE ' . self::DUE . " ORDER BY expires_at,id LIMIT $limit");
            $read->execute([$now]);
            return $read->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $error) {
            if ($error->getCode() === '42S02') {
                return [];
            }
            throw $error;
        }
    }
}
