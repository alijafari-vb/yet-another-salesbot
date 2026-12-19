<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use PDO;

final class CustomerIdentitySchema
{
    public static function installV1(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS customer_identity_method (
            type VARBINARY(24) NOT NULL, issuer VARBINARY(191) NOT NULL, external_id VARBINARY(255) NOT NULL,
            user_id VARCHAR(32) NOT NULL, PRIMARY KEY (type, issuer, external_id)
        ) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE IF NOT EXISTS customer_identity_request (
            challenge_hash BINARY(32) PRIMARY KEY, issuer VARBINARY(191) NOT NULL, external_id VARBINARY(255) NOT NULL,
            browser_hash BINARY(32) NOT NULL, expected_user_id VARCHAR(32) NOT NULL, expires_at INT UNSIGNED NOT NULL,
            confirmed TINYINT NOT NULL DEFAULT 0,
            KEY idx_customer_request_browser (issuer, external_id, browser_hash),
            KEY idx_customer_request_expiry (expires_at)
        ) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE IF NOT EXISTS customer_web_session (
            issuer VARBINARY(191) NOT NULL, external_id VARBINARY(255) NOT NULL, browser_hash BINARY(32) NOT NULL,
            token_hash BINARY(32) NOT NULL, user_id VARCHAR(32) NOT NULL, expires_at INT UNSIGNED NOT NULL,
            PRIMARY KEY (issuer, external_id, browser_hash), KEY idx_customer_web_session_expiry (expires_at)
        ) ENGINE=InnoDB');
    }

    public static function pruneExpired(PDO $pdo): array
    {
        $now = time();
        $counts = [];
        foreach (['customer_identity_request', 'customer_web_session'] as $table) {
            $delete = $pdo->prepare("DELETE FROM $table WHERE expires_at <= ? ORDER BY expires_at LIMIT 500");
            $delete->execute([$now]);
            $counts[$table] = $delete->rowCount();
        }
        return $counts;
    }
}
