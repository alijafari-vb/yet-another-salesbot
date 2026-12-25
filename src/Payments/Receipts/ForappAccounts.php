<?php

declare(strict_types=1);

namespace Faoxima\Payments\Receipts;

use DomainException;
use Faoxima\Orders\Checkout\CheckoutChannelStore;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Payments\Fulfillment\Store;
use PDO;
use Throwable;

/** Self-service ForUp collection account for the primary storefront. Stores only key hashes. */
final class ForappAccounts
{
    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS checkout_forapp_account (
            channel VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            account VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
            key_hash BINARY(32) NOT NULL,
            state ENUM('active','revoked') NOT NULL DEFAULT 'active',
            revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
            created_by VARCHAR(255) NOT NULL,
            created_at INT UNSIGNED NOT NULL,
            rotated_by VARCHAR(255) NULL,
            rotated_at INT UNSIGNED NULL,
            revoked_by VARCHAR(255) NULL,
            revoked_at INT UNSIGNED NULL,
            last_used_at INT UNSIGNED NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }

    public static function auditSchema(): string
    {
        return "CREATE TABLE IF NOT EXISTS checkout_forapp_account_audit (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            channel VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            account VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            action ENUM('create','rotate','revoke') NOT NULL,
            actor VARCHAR(255) NOT NULL,
            revision BIGINT UNSIGNED NOT NULL,
            at INT UNSIGNED NOT NULL,
            KEY audit_account (channel,account,id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }

    public static function primaryName(): string
    {
        return getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
    }

    public static function current(PDO $db, ?string $channel = null): ?array
    {
        $channel ??= self::primaryName();
        try {
            $query = $db->prepare('SELECT channel,account,state,revision,created_by,created_at,rotated_by,rotated_at,
                revoked_by,revoked_at,last_used_at FROM checkout_forapp_account WHERE channel=? LIMIT 1');
            $query->execute([$channel]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function active(PDO $db, string $channel): ?array
    {
        $row = self::current($db, $channel);
        return $row && $row['state'] === 'active' ? $row : null;
    }

    public static function findByAccount(PDO $db, string $account): ?array
    {
        try {
            $query = $db->prepare("SELECT channel,account,key_hash,state,revision FROM checkout_forapp_account
                WHERE account=? AND state='active' LIMIT 1");
            $query->execute([$account]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function recordUse(PDO $db, string $channel, string $account): void
    {
        try {
            $db->prepare("UPDATE checkout_forapp_account SET last_used_at=? WHERE channel=? AND account=? AND state='active'")
                ->execute([time(), $channel, $account]);
        } catch (Throwable) {
        }
    }

    public static function create(PDO $db, string $channel, string $actor, ?string $requestedAccount = null): array
    {
        self::assertPrimary($db, $channel);
        $account = $requestedAccount === null || trim($requestedAccount) === ''
            ? 'forapp-' . bin2hex(random_bytes(6)) : strtolower(trim($requestedAccount));
        if (!preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $account)) {
            throw new DomainException('ForUp account name is invalid.');
        }
        $key = null;
        $revision = Store::tx($db, static function () use ($db, $channel, $actor, $account, &$key): int {
            $query = $db->prepare('SELECT account,state,revision FROM checkout_forapp_account WHERE channel=? FOR UPDATE');
            $query->execute([$channel]);
            $existing = $query->fetch(PDO::FETCH_ASSOC);
            if ($existing && $existing['state'] === 'active') {
                throw new DomainException('An active ForUp account already exists.');
            }
            self::assertUnique($db, $account, $channel);
            for ($attempt = 0; $attempt < 4; $attempt++) {
                $candidate = bin2hex(random_bytes(32));
                if (!hash_equals(Settings::apiKey($db), $candidate) && self::hashAvailable($db, $candidate, $channel)) {
                    $key = $candidate;
                    break;
                }
            }
            if (!is_string($key)) throw new DomainException('Could not generate a unique ForUp key.');
            $hash = hash('sha256', $key, true);
            $now = time();
            if ($existing) {
                $next = (int) $existing['revision'] + 1;
                $db->prepare("UPDATE checkout_forapp_account SET account=?,key_hash=?,state='active',revision=?,
                    created_by=?,created_at=?,rotated_by=NULL,rotated_at=NULL,revoked_by=NULL,revoked_at=NULL,last_used_at=NULL
                    WHERE channel=?")->execute([$account, $hash, $next, $actor, $now, $channel]);
                self::audit($db, $channel, $account, 'create', $actor, $next, $now);
                return $next;
            }
            $db->prepare("INSERT INTO checkout_forapp_account
                (channel,account,key_hash,state,revision,created_by,created_at) VALUES (?,?,?,'active',1,?,?)")
                ->execute([$channel, $account, $hash, $actor, $now]);
            self::audit($db, $channel, $account, 'create', $actor, 1, $now);
            return 1;
        });
        return ['account' => $account, 'key' => $key, 'revision' => $revision,
            'callback' => self::callbackUrl($db, $account), 'header' => 'X-API-Key'];
    }

    public static function rotate(PDO $db, string $channel, string $actor, int $expectedRevision): array
    {
        self::assertPrimary($db, $channel);
        $key = null;
        $account = null;
        $revision = Store::tx($db, static function () use ($db, $channel, $actor, $expectedRevision, &$key, &$account): int {
            $query = $db->prepare('SELECT account,key_hash,state,revision FROM checkout_forapp_account WHERE channel=? FOR UPDATE');
            $query->execute([$channel]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['state'] !== 'active' || (int) $row['revision'] !== $expectedRevision) {
                throw new DomainException('ForUp account changed or is not active.');
            }
            $account = (string) $row['account'];
            for ($attempt = 0; $attempt < 4; $attempt++) {
                $candidate = bin2hex(random_bytes(32));
                if (!hash_equals(Settings::apiKey($db), $candidate) && self::hashAvailable($db, $candidate, $channel)) {
                    $key = $candidate;
                    break;
                }
            }
            if (!is_string($key)) throw new DomainException('Could not generate a unique ForUp key.');
            $next = (int) $row['revision'] + 1;
            $now = time();
            $db->prepare('UPDATE checkout_forapp_account SET key_hash=?,revision=?,rotated_by=?,rotated_at=? WHERE channel=?')
                ->execute([hash('sha256', $key, true), $next, $actor, $now, $channel]);
            self::audit($db, $channel, (string) $account, 'rotate', $actor, $next, $now);
            return $next;
        });
        return ['account' => (string) $account, 'key' => $key, 'revision' => $revision,
            'callback' => self::callbackUrl($db, (string) $account), 'header' => 'X-API-Key'];
    }

    public static function revoke(PDO $db, string $channel, string $actor, int $expectedRevision): bool
    {
        self::assertPrimary($db, $channel);
        return Store::tx($db, static function () use ($db, $channel, $actor, $expectedRevision): bool {
            $query = $db->prepare('SELECT account,state,revision FROM checkout_forapp_account WHERE channel=? FOR UPDATE');
            $query->execute([$channel]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['state'] !== 'active' || (int) $row['revision'] !== $expectedRevision) return false;
            $now = time();
            $update = $db->prepare("UPDATE checkout_forapp_account SET state='revoked',revision=revision+1,
                revoked_by=?,revoked_at=? WHERE channel=? AND state='active'");
            $update->execute([$actor, $now, $channel]);
            if ($update->rowCount() !== 1) return false;
            self::audit($db, $channel, (string) $row['account'], 'revoke', $actor, (int) $row['revision'] + 1, $now);
            return true;
        });
    }

    public static function summary(PDO $db, ?string $channel = null): array
    {
        $channel ??= self::primaryName();
        $row = self::current($db, $channel);
        $envChannels = [];
        try {
            $envChannels = CheckoutChannels::parse(CheckoutChannelStore::baseConfig());
        } catch (Throwable) {
        }
        $envAccount = $envChannels[$channel]['forappAccount'] ?? null;
        $active = $row && $row['state'] === 'active';
        $account = $active ? (string) $row['account'] : ($envAccount ? (string) $envAccount : null);
        $source = $active ? 'dynamic' : ($envAccount ? 'env' : 'none');
        $revision = $row ? (int) $row['revision'] : 0;
        $callback = $account ? self::callbackUrl($db, $account) : null;
        return [
            'channel' => $channel,
            'allowed' => self::primaryAllowed($db, $channel),
            'source' => $source,
            'state' => $row ? (string) $row['state'] : ($envAccount ? 'env' : 'none'),
            'account' => $account,
            'revision' => $revision,
            'dynamic' => $row ? [
                'account' => (string) $row['account'], 'state' => (string) $row['state'],
                'created_by' => (string) $row['created_by'], 'created_at' => (int) $row['created_at'],
                'rotated_by' => $row['rotated_by'], 'rotated_at' => $row['rotated_at'] === null ? null : (int) $row['rotated_at'],
                'revoked_by' => $row['revoked_by'], 'revoked_at' => $row['revoked_at'] === null ? null : (int) $row['revoked_at'],
                'last_used_at' => $row['last_used_at'] === null ? null : (int) $row['last_used_at'],
            ] : null,
            'env_fallback' => $envAccount ? ['account' => (string) $envAccount] : null,
            'callback' => $callback,
            'header' => 'X-API-Key',
            'last_used_at' => $row && $row['last_used_at'] !== null ? (int) $row['last_used_at'] : null,
        ];
    }

    private static function assertPrimary(PDO $db, string $channel): void
    {
        if (!self::primaryAllowed($db, $channel)) {
            throw new DomainException('ForUp collection is available only for the primary storefront.');
        }
    }

    private static function primaryAllowed(PDO $db, string $channel): bool
    {
        if ($channel !== self::primaryName()) return false;
        try {
            $channels = CheckoutChannels::parse(CheckoutChannelStore::config($db));
        } catch (Throwable) {
            return false;
        }
        return isset($channels[$channel]) && empty($channels[$channel]['manualCardOnly'])
            && !isset($channels[$channel]['registrationOwner']);
    }

    private static function assertUnique(PDO $db, string $account, string $channel): void
    {
        $query = $db->prepare('SELECT channel FROM checkout_forapp_account WHERE account=? AND channel<>? LIMIT 1');
        $query->execute([$account, $channel]);
        if ($query->fetchColumn() !== false) throw new DomainException('ForUp account is already registered.');
        try {
            $channels = CheckoutChannels::parse(CheckoutChannelStore::baseConfig());
            foreach ($channels as $name => $config) {
                if (($config['forappAccount'] ?? null) === $account) {
                    throw new DomainException('ForUp account is already registered.');
                }
            }
        } catch (DomainException $error) {
            throw $error;
        } catch (Throwable) {
        }
    }

    private static function hashAvailable(PDO $db, string $key, string $channel): bool
    {
        $query = $db->prepare('SELECT 1 FROM checkout_forapp_account WHERE key_hash=? AND channel<>? LIMIT 1');
        $query->execute([hash('sha256', $key, true), $channel]);
        return $query->fetchColumn() === false;
    }

    private static function audit(PDO $db, string $channel, string $account, string $action, string $actor, int $revision, int $now): void
    {
        try {
            $db->prepare('INSERT INTO checkout_forapp_account_audit
                (channel,account,action,actor,revision,at) VALUES (?,?,?,?,?,?)')
                ->execute([$channel, $account, $action, $actor, $revision, $now]);
        } catch (Throwable) {
            // Additive audit table may not exist before an installer rerun.
        }
    }

    private static function callbackUrl(PDO $db, string $account): string
    {
        $base = '';
        try {
            if (method_exists(ReceiptRuntime::class, 'rx_sbv_webhook_url')) {
                $base = (string) ReceiptRuntime::rx_sbv_webhook_url();
            }
        } catch (Throwable) {
        }
        if ($base === '') {
            $origin = getenv('FAOXIMA_STOREFRONT_WEB_ORIGIN', true);
            if (is_string($origin) && preg_match('~\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z~', $origin)) {
                $base = rtrim($origin, '/') . '/payment/forapp.php';
            }
        }
        if ($base === '') $base = '/payment/forapp.php';
        return $base . '?account=' . rawurlencode($account);
    }
}
