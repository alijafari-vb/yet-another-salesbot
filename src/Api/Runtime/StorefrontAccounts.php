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
            "CREATE TABLE IF NOT EXISTS storefront_recovery (
                account_id BINARY(16) NOT NULL, digest BINARY(32) NOT NULL,
                PRIMARY KEY (account_id, digest),
                FOREIGN KEY (account_id) REFERENCES storefront_account(id)
            ) ENGINE=InnoDB",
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

    private static function input(array $keys): array
    {
        if (trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]) !== 'application/json') {
            Response::fail(415, 'JSON required');
        }
        $body = file_get_contents('php://input', false, null, 0, 2049);
        $data = strlen($body) <= 2048 ? json_decode($body, true, 3) : null;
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
        $input = self::input($action === 'recover' ? ['username', 'password', 'code'] : ['username', 'password']);
        $login = strtolower($input['username']);
        $password = $input['password'];
        if (!preg_match('/\A[a-z0-9_]{3,32}\z/', $login)
            || !preg_match('/\A.{6,128}\z/us', $password)) {
            Response::badRequest('Invalid username or password format');
        }
        // Only a trusted proxy adapter may set this non-HTTP server parameter.
        $client = $_SERVER['FAOXIMA_STOREFRONT_CLIENT_IP'] ?? '';
        if (!is_string($client) || !filter_var($client, FILTER_VALIDATE_IP)) {
            $client = $_SERVER['REMOTE_ADDR'] ?? '';
        }
        self::limit($db, 'ip:' . (filter_var($client, FILTER_VALIDATE_IP) ? inet_ntop(inet_pton($client)) : ''), 60);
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
        $query = $db->prepare('SELECT LOWER(HEX(id)) AS id, password_hash, revision FROM storefront_account WHERE login_key=?');
        $query->execute([$login]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if ($action === 'recover') {
            $hash = password_hash($password, PASSWORD_ARGON2ID);
            $db->beginTransaction();
            $consume = $db->prepare('DELETE FROM storefront_recovery WHERE account_id=UNHEX(?) AND digest=UNHEX(?)');
            $consume->execute([$row['id'] ?? null, hash('sha256', $input['code'])]);
            if ($consume->rowCount() !== 1) {
                $db->rollBack();
                Response::unauthorized('Invalid credentials');
            }
            $db->prepare('UPDATE storefront_account SET password_hash=?, revision=revision+1 WHERE id=UNHEX(?)')
                ->execute([$hash, $row['id']]);
            $db->commit();
            Response::ok(['authenticated' => false]);
        }
        if (!password_verify($password, $row['password_hash'] ?? self::DUMMY) || !$row) {
            Response::unauthorized('Invalid credentials');
        }
        return ['id' => $row['id'], 'revision' => (int) $row['revision'], 'username' => $login];
    }

    public static function current(PDO $db, array $account): bool
    {
        $query = $db->prepare('SELECT revision FROM storefront_account WHERE id=UNHEX(?)');
        $query->execute([$account['id']]);
        return (int) $query->fetchColumn() === $account['revision'];
    }

    public static function reauthenticate(PDO $db, array $account, mixed $password): void
    {
        self::limit($db, 'manage:' . $account['id'], 10);
        $query = $db->prepare('SELECT password_hash FROM storefront_account WHERE id=UNHEX(?) AND revision=?');
        $query->execute([$account['id'], $account['revision']]);
        $hash = $query->fetchColumn();
        if (!is_string($password) || !is_string($hash) || !password_verify($password, $hash)) {
            Response::unauthorized('Invalid credentials');
        }
    }

    public static function manage(PDO $db, array $account, string $action): void
    {
        $id = $account['id'];
        if ($action === 'end-all') {
            $db->prepare('UPDATE storefront_account SET revision=revision+1 WHERE id=UNHEX(?)')->execute([$id]);
            return;
        }
        $input = self::input($action === 'change' ? ['password', 'replacement'] : ['password']);
        self::reauthenticate($db, $account, $input['password']);
        if ($action === 'change' && !preg_match('/\A.{6,128}\z/us', $input['replacement'])) {
            Response::badRequest();
        }
        $db->beginTransaction();
        $lock = $db->prepare('SELECT revision FROM storefront_account WHERE id=UNHEX(?) FOR UPDATE');
        $lock->execute([$id]);
        if ((int) $lock->fetchColumn() !== $account['revision']) {
            $db->rollBack();
            Response::unauthorized();
        }
        $db->prepare('DELETE FROM storefront_recovery WHERE account_id=UNHEX(?)')->execute([$id]);
        if ($action === 'change') {
            $db->prepare('UPDATE storefront_account SET password_hash=?, revision=revision+1 WHERE id=UNHEX(?)')
                ->execute([password_hash($input['replacement'], PASSWORD_ARGON2ID), $id]);
            $db->commit();
            return;
        }
        $insert = $db->prepare('INSERT INTO storefront_recovery VALUES (UNHEX(?), UNHEX(?))');
        $codes = [];
        for ($i = 0; $i < 5; ++$i) {
            $codes[] = $code = bin2hex(random_bytes(16));
            $insert->execute([$id, hash('sha256', $code)]);
        }
        $db->commit();
        Response::ok(['codes' => $codes]);
    }
}
