<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use PDO;

/** Free, automatically approved applications. A draft grants no live checkout or admin permissions. */
final class SellerEnrollment
{
    public static function schema(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS seller_application (
                id BINARY(16) PRIMARY KEY, account_id BINARY(16) NOT NULL UNIQUE,
                source_id BIGINT UNSIGNED NOT NULL, terms_version VARCHAR(32) NOT NULL,
                sample_toman BIGINT UNSIGNED NOT NULL, accepted_at DATETIME(6) NOT NULL,
                FOREIGN KEY (account_id) REFERENCES storefront_account(id)
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS seller_shop_draft (
                application_id BINARY(16) PRIMARY KEY, brand VARCHAR(48) NOT NULL DEFAULT '',
                revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
                FOREIGN KEY (application_id) REFERENCES seller_application(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS seller_draft_member (
                application_id BINARY(16) NOT NULL, account_id BINARY(16) NOT NULL,
                revoked_at DATETIME(6) NULL, PRIMARY KEY (application_id, account_id),
                FOREIGN KEY (application_id) REFERENCES seller_shop_draft(application_id),
                FOREIGN KEY (account_id) REFERENCES storefront_account(id)
            ) ENGINE=InnoDB",
        ];
    }

    public static function policy(string $origin, string $channel, int $seller): ?array
    {
        $config = json_decode(getenv('YASB_FREE_SELLER_AUTO', true) ?: '{}', true);
        if (($config['origin'] ?? null) !== $origin || ($config['channel'] ?? null) !== $channel
            || ($config['seller'] ?? null) !== $seller || !is_int($config['wholesaleToman'] ?? null)
            || $config['wholesaleToman'] < 1 || $config['wholesaleToman'] > 1000000000) {
            return null;
        }
        return ['source' => $seller, 'terms' => 'free-prepaid-v1', 'sample' => $config['wholesaleToman']];
    }

    public static function handle(PDO $db, array $account, array $policy, string $action): void
    {
        $data = StorefrontAccounts::input(match ($action) {
            'seller-apply' => ['password', 'terms', 'sample'],
            'seller-save' => ['brand', 'revision'],
            default => [],
        });
        if ($action === 'seller-apply') {
            if ($data['terms'] !== $policy['terms'] || $data['sample'] !== (string) $policy['sample']) {
                Response::fail(409, 'Review current terms');
            }
            StorefrontAccounts::reauthenticate($db, $account, $policy['source'], $data['password']);
        }
        if ($action === 'seller-save' && (!preg_match('/\A[\p{L}\p{N}][\p{L}\p{N}\p{M} .\x{200C}-]{1,47}\z/u', trim($data['brand']))
            || !preg_match('/\A[1-9][0-9]{0,18}\z/', $data['revision']))) {
            Response::badRequest();
        }
        try {
            $result = self::transact($db, $account, $policy, $action, $data);
        } catch (DomainException) {
            Response::fail(409, 'Reload account');
        }
        Response::ok($result);
    }

    public static function transact(PDO $db, array $account, array $policy, string $action, array $data): array
    {
        return Store::tx($db, static function () use ($db, $account, $policy, $action, $data): array {
            $owner = $account['id'];
            $lock = $db->prepare('SELECT revision FROM storefront_account WHERE id=UNHEX(?) FOR UPDATE');
            $lock->execute([$owner]);
            if ((int) $lock->fetchColumn() !== $account['revision'] || !StorefrontAccounts::current($db, $account)) {
                throw new DomainException();
            }
            $query = $db->prepare('SELECT HEX(a.id) AS reference, a.source_id, a.accepted_at, d.brand, d.revision,
                m.account_id IS NOT NULL AND m.revoked_at IS NULL AS active
                FROM seller_application a LEFT JOIN seller_shop_draft d ON d.application_id=a.id
                LEFT JOIN seller_draft_member m ON m.application_id=a.id AND m.account_id=a.account_id
                WHERE a.account_id=UNHEX(?) FOR UPDATE');
            $query->execute([$owner]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!$row && $action === 'seller-apply') {
                $id = bin2hex(random_bytes(16));
                $db->prepare('INSERT INTO seller_application
                    (id,account_id,source_id,terms_version,sample_toman,accepted_at)
                    VALUES (UNHEX(?),UNHEX(?),?,?,?,UTC_TIMESTAMP(6))')
                    ->execute([$id, $owner, $policy['source'], $policy['terms'], $policy['sample']]);
                $db->prepare('INSERT INTO seller_shop_draft (application_id) VALUES (UNHEX(?))')->execute([$id]);
                $db->prepare('INSERT INTO seller_draft_member (application_id,account_id) VALUES (UNHEX(?),UNHEX(?))')
                    ->execute([$id, $owner]);
                $query->execute([$owner]);
                $row = $query->fetch(PDO::FETCH_ASSOC);
            }
            if (!$row && $action === 'seller') {
                return ['state' => 'eligible'] + $policy;
            }
            if (!$row || (int) $row['source_id'] !== $policy['source'] || !$row['active']) {
                throw new DomainException();
            }
            if ($action === 'seller-save') {
                $brand = trim($data['brand']);
                if ($row['brand'] !== $brand) {
                    if ((string) $row['revision'] !== $data['revision']) {
                        throw new DomainException();
                    }
                    $db->prepare('UPDATE seller_shop_draft SET brand=?, revision=revision+1 WHERE application_id=UNHEX(?)')
                        ->execute([$brand, $row['reference']]);
                    $row['brand'] = $brand;
                    ++$row['revision'];
                }
            }
            return ['state' => 'draft', 'reference' => $row['reference'], 'acceptedAt' => $row['accepted_at'],
                'brand' => $row['brand'], 'revision' => (string) $row['revision']];
        });
    }
}
