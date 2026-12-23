<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use PDO;
use PDOException;

final class StorefrontAccounts
{
    // Match the cost of a real lookup even when the name is absent.
    private const DUMMY = '$argon2id$v=19$m=65536,t=4,p=1$djZkdnc5eHVYUnl2bE1ncg$PAyPO6TTvQP1eVAcNV2QCgNIq3IYg/fKmf19VefMd4o';

    public static function schema(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS storefront_account (
                id BINARY(16) PRIMARY KEY, login_key VARBINARY(32) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL, revision BIGINT UNSIGNED NOT NULL DEFAULT 1
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS storefront_legacy_owner (
                tenant_id BIGINT UNSIGNED NOT NULL, customer VARBINARY(68) NOT NULL,
                account_id BINARY(16) NOT NULL, claimed_at BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (tenant_id, customer), UNIQUE KEY account_scope (account_id, tenant_id),
                FOREIGN KEY (account_id) REFERENCES storefront_account(id)
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS storefront_login_limit (
                bucket BINARY(32) PRIMARY KEY, expires BIGINT NOT NULL, attempts INT UNSIGNED NOT NULL,
                INDEX (expires)
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS storefront_shop_password (
                account_id BINARY(16) NOT NULL, tenant_id BIGINT UNSIGNED NOT NULL, password_hash VARCHAR(255) NOT NULL,
                changed_at DATETIME(6) NOT NULL,
                PRIMARY KEY (account_id, tenant_id),
                FOREIGN KEY (account_id) REFERENCES storefront_account(id)
            ) ENGINE=InnoDB",
            ...SellerEnrollment::schema(),
        ];
    }

    public static function setting(string $channel, int $seller): string
    {
        return "web_password_{$seller}_{$channel}";
    }

    public static function enabled(PDO $db, string $channel, int $seller): bool
    {
        $query = $db->prepare('SELECT value FROM shopSetting WHERE Namevalue = ?');
        $query->execute([self::setting($channel, $seller)]);
        return $query->fetchColumn() === 'on';
    }

    private static function limit(PDO $db, string $key, int $maximum): void
    {
        $bucket = hash('sha256', $key);
        $db->prepare('INSERT INTO storefront_login_limit VALUES (UNHEX(?), UNIX_TIMESTAMP()+300, 1)
            ON DUPLICATE KEY UPDATE attempts = IF(expires <= UNIX_TIMESTAMP(), 1, attempts+1),
                expires = IF(expires <= UNIX_TIMESTAMP(), UNIX_TIMESTAMP()+300, expires)')->execute([$bucket]);
        $query = $db->prepare('SELECT attempts FROM storefront_login_limit WHERE bucket=UNHEX(?)');
        $query->execute([$bucket]);
        if ($query->fetchColumn() > $maximum) {
            Response::fail(429, 'Please try again later');
        }
        if (random_int(1, 50) === 1) {
            $db->exec('DELETE FROM storefront_login_limit WHERE expires <= UNIX_TIMESTAMP() LIMIT 200');
        }
    }

    public static function input(array $keys, array $optional = []): array
    {
        if (trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]) !== 'application/json') {
            Response::fail(415, 'JSON required');
        }
        $body = file_get_contents('php://input', false, null, 0, 2049);
        $data = strlen($body) <= 2048 ? json_decode($body, true, 3) : null;
        if (is_array($data)) $keys = array_merge($keys, array_intersect($optional, array_keys($data)));
        if (!is_array($data) || count($data) !== count($keys)) {
            Response::badRequest();
        }
        foreach ($keys as $key) {
            if (!is_string($data[$key] ?? null)) {
                Response::badRequest();
            }
        }
        return $data;
    }

    public static function claimed(PDO $db, int $seller, string $customer): bool
    {
        $query = $db->prepare('SELECT 1 FROM storefront_legacy_owner WHERE tenant_id=? AND customer=?');
        $query->execute([$seller, $customer]);
        return (bool) $query->fetchColumn();
    }

    public static function customer(PDO $db, int $seller, string $id): string
    {
        $query = $db->prepare('SELECT customer FROM storefront_legacy_owner WHERE tenant_id=? AND account_id=UNHEX(?)');
        $query->execute([$seller, $id]);
        return $query->fetchColumn() ?: 'web:' . hash('sha256', json_encode(['account', $seller, $id], JSON_THROW_ON_ERROR));
    }

    public static function authenticate(PDO $db, string $action, int $seller, ?string $legacy): array
    {
        $input = self::input(['username', 'password']);
        $login = strtolower($input['username']);
        $password = $input['password'];
        if (!preg_match('/\A[a-z0-9_]{3,32}\z/', $login)
            || !preg_match('/\A.{6,128}\z/us', $password)) {
            Response::badRequest('Invalid username or password format');
        }
        self::limitClient('ip:', $db, 60);
        self::limit($db, $action . ':' . $login, 10);
        if ($action === 'register' || $action === 'migrate') {
            $id = bin2hex(random_bytes(16));
            $hash = password_hash($password, PASSWORD_ARGON2ID);
            $db->beginTransaction();
            try {
                $db->prepare('INSERT INTO storefront_account (id, login_key, password_hash) VALUES (UNHEX(?), ?, ?)')
                    ->execute([$id, $login, $hash]);
                if ($action === 'migrate') {
                    $db->prepare('INSERT INTO storefront_legacy_owner (tenant_id,customer,account_id,claimed_at)
                        VALUES (?,?,UNHEX(?),UNIX_TIMESTAMP())')->execute([$seller, $legacy, $id]);
                }
                $db->commit();
            } catch (PDOException $error) {
                $db->rollBack();
                if (($error->errorInfo[1] ?? null) === 1062) {
                    Response::fail(409, 'Username unavailable');
                }
                throw $error;
            }
            return ['id' => $id, 'revision' => 1, 'username' => $login];
        }
        $query = $db->prepare('SELECT LOWER(HEX(a.id)) AS id, COALESCE(p.password_hash,a.password_hash) AS password_hash,
            a.revision FROM storefront_account a LEFT JOIN storefront_shop_password p
            ON p.account_id=a.id AND p.tenant_id=? WHERE a.login_key=?');
        $query->execute([$seller, $login]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!password_verify($password, $row['password_hash'] ?? self::DUMMY) || !$row) {
            Response::unauthorized('Invalid credentials');
        }
        return ['id' => $row['id'], 'revision' => (int) $row['revision'], 'username' => $login];
    }

    public static function limitClient(string $prefix, PDO $db, int $maximum): void
    {
        // Only a trusted proxy adapter may set this non-HTTP server parameter.
        $client = $_SERVER['FAOXIMA_STOREFRONT_CLIENT_IP'] ?? '';
        if (!is_string($client) || !filter_var($client, FILTER_VALIDATE_IP)) {
            $client = $_SERVER['REMOTE_ADDR'] ?? '';
        }
        self::limit($db, $prefix . (filter_var($client, FILTER_VALIDATE_IP) ? inet_ntop(inet_pton($client)) : ''), $maximum);
    }

    public static function current(PDO $db, array $account): bool
    {
        $query = $db->prepare('SELECT revision FROM storefront_account WHERE id=UNHEX(?)');
        $query->execute([$account['id']]);
        return (int) $query->fetchColumn() === $account['revision']
            && (!isset($account['grant']) || StorefrontTelegramAuth::validGrant($db, $account));
    }

    public static function reauthenticate(PDO $db, array $account, int $seller, mixed $password): void
    {
        self::limit($db, 'manage:' . $account['id'], 10);
        $query = $db->prepare('SELECT COALESCE(p.password_hash,a.password_hash) FROM storefront_account a
            LEFT JOIN storefront_shop_password p ON p.account_id=a.id AND p.tenant_id=? WHERE a.id=UNHEX(?) AND a.revision=?');
        $query->execute([$seller, $account['id'], $account['revision']]);
        $hash = $query->fetchColumn();
        if (!is_string($password) || !is_string($hash) || !password_verify($password, $hash)) {
            Response::unauthorized('Invalid credentials');
        }
    }

    public static function manage(PDO $db, array $account, int $seller, string $action): void
    {
        $id = $account['id'];
        if ($action === 'end-all') {
            $db->prepare('UPDATE storefront_account SET revision=revision+1 WHERE id=UNHEX(?)')->execute([$id]);
            return;
        }
        $input = self::input(['password', 'replacement']);
        self::reauthenticate($db, $account, $seller, $input['password']);
        $hash = self::replacement($input['replacement']);
        \Faoxima\Payments\Fulfillment\Store::tx($db, static function () use ($db, $account, $seller, $hash): void {
            self::replacePassword($db, $account, $seller, $hash);
        });
    }

    public static function replacement(string $password): string
    {
        if (!preg_match('/\A.{6,128}\z/us', $password)) {
            Response::badRequest();
        }
        return password_hash($password, PASSWORD_ARGON2ID);
    }

    // The original credential remains valid only in shops without their own replacement.
    // A bot approval must never set a password for another seller.
    public static function replacePassword(PDO $db, array $account, int $seller, string $hash): void
    {
        $update = $db->prepare('UPDATE storefront_account SET revision=revision+1 WHERE id=UNHEX(?) AND revision=?');
        $update->execute([$account['id'], $account['revision']]);
        if ($update->rowCount() !== 1) {
            throw new \DomainException('Account changed');
        }
        $db->prepare('INSERT INTO storefront_shop_password (account_id,tenant_id,password_hash,changed_at) VALUES (UNHEX(?),?,?,NOW(6))
            ON DUPLICATE KEY UPDATE password_hash=?,changed_at=NOW(6)')->execute([$account['id'], $seller, $hash, $hash]);
    }
}
