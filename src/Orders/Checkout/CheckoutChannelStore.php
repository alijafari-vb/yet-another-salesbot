<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use PDO;
use Throwable;

/** Loads ENV channels plus encrypted, owner-connected dynamic seller channels. */
final class CheckoutChannelStore
{
    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS checkout_dynamic_channel (
            channel VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            seller_id BIGINT UNSIGNED NOT NULL UNIQUE,
            owner_id BIGINT UNSIGNED NULL,
            bot_id BIGINT UNSIGNED NULL UNIQUE,
            token_hash BINARY(32) NOT NULL,
            payload MEDIUMBLOB NOT NULL,
            state ENUM('pending','active','suspended','revoked') NOT NULL DEFAULT 'pending',
            revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
            created_at INT UNSIGNED NOT NULL,
            updated_at INT UNSIGNED NOT NULL,
            UNIQUE KEY uniq_dynamic_token (token_hash),
            KEY dynamic_owner_state (owner_id,state)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }

    public static function baseConfig(): string
    {
        $raw = getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true);
        return is_string($raw) ? $raw : '';
    }

    public static function config(?PDO $db = null, ?string $base = null): string
    {
        $base ??= self::baseConfig();
        $channels = trim($base) === '' ? [] : json_decode($base, true);
        if (!is_array($channels)) return $base;
        $db ??= self::database();
        $changed = false;
        if ($db instanceof PDO) {
            try {
                $rows = $db->query("SELECT channel,seller_id,owner_id,bot_id,payload,state,revision
                    FROM checkout_dynamic_channel WHERE state IN ('pending','active','suspended') ORDER BY channel")
                    ->fetchAll(PDO::FETCH_ASSOC);
                $usedSellers = [];
                foreach ($channels as $name => $channel) {
                    if (is_array($channel) && isset($channel['sellerId'])) {
                        $usedSellers[(int) $channel['sellerId']] = (string) $name;
                    }
                }
                foreach ($rows as $row) {
                    $name = (string) $row['channel'];
                    if (!preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $name)) continue;
                    $seller = (int) $row['seller_id'];
                    if ($seller <= 0) continue;
                    if (isset($usedSellers[$seller]) && $usedSellers[$seller] !== $name) continue;
                    try {
                        $payload = json_decode(ChannelSecrets::decrypt((string) $row['payload']), true, 12, JSON_THROW_ON_ERROR);
                    } catch (Throwable) {
                        continue;
                    }
                    if (!is_array($payload) || (int) ($payload['sellerId'] ?? 0) !== $seller) continue;
                    if (isset($channels[$name]) && is_array($channels[$name])) {
                        $existing = $channels[$name];
                        if (isset($payload['registrationOwner'], $payload['agentSetup'], $payload['botToken'])) {
                            unset($existing['webOnly'], $existing['managedOwner'], $existing['publicationSource']);
                        }
                        $channels[$name] = array_replace($existing, $payload);
                    } else {
                        $channels[$name] = $payload;
                    }
                    $usedSellers[$seller] = $name;
                    $changed = true;
                }
            } catch (Throwable) {
                // Missing additive table or unavailable DB: keep the ENV fallback unchanged.
            }
            try {
                $primary = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
                if (isset($channels[$primary]) && is_array($channels[$primary])
                    && !isset($channels[$primary]['registrationOwner'])) {
                    $row = $db->query("SELECT channel,account,revision FROM checkout_forapp_account
                        WHERE state='active' AND channel=" . $db->quote($primary) . " LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                    if (is_array($row) && isset($row['account']) && $row['account'] !== '') {
                        $channels[$primary]['forappAccount'] = (string) $row['account'];
                        $channels[$primary]['forappKey'] = hash('sha256',
                            'dynamic-forapp-slot|' . $primary . '|' . $row['account'] . '|' . (int) $row['revision']);
                        $changed = true;
                    }
                }
            } catch (Throwable) {
                // No dynamic ForUp account yet or legacy schema.
            }
        }
        if (!$changed) return $base;
        try {
            return json_encode($channels, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (Throwable) {
            return $base;
        }
    }

    /** Rows with decrypted payloads for service checks; never expose them to clients. */
    public static function all(PDO $db): array
    {
        $rows = [];
        $query = $db->query('SELECT channel,seller_id,owner_id,bot_id,token_hash,payload,state,revision,created_at,updated_at
            FROM checkout_dynamic_channel ORDER BY channel');
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            try {
                $payload = json_decode(ChannelSecrets::decrypt((string) $row['payload']), true, 12, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                continue;
            }
            if (is_array($payload)) $rows[(string) $row['channel']] = ['row' => $row, 'payload' => $payload];
        }
        return $rows;
    }

    public static function find(PDO $db, string $channel): ?array
    {
        try {
            $query = $db->prepare('SELECT channel,seller_id,owner_id,bot_id,token_hash,payload,state,revision,created_at,updated_at
                FROM checkout_dynamic_channel WHERE channel=? LIMIT 1');
            $query->execute([$channel]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) return null;
            $payload = json_decode(ChannelSecrets::decrypt((string) $row['payload']), true, 12, JSON_THROW_ON_ERROR);
            return is_array($payload) ? ['row' => $row, 'payload' => $payload] : null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function findByOwner(PDO $db, int $owner): ?array
    {
        try {
            $query = $db->prepare("SELECT channel FROM checkout_dynamic_channel WHERE owner_id=?
                AND state IN ('pending','active','suspended') ORDER BY updated_at DESC LIMIT 1");
            $query->execute([$owner]);
            $channel = $query->fetchColumn();
            return is_string($channel) ? self::find($db, $channel) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function save(PDO $db, string $channel, array $config, string $state = 'pending',
        ?int $expectedRevision = null): array
    {
        if (!preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $channel)
            || !is_int($config['sellerId'] ?? null) || $config['sellerId'] <= 0
            || !is_int($config['registrationOwner'] ?? null) || $config['registrationOwner'] <= 0
            || !is_string($config['botToken'] ?? null)
            || !preg_match('/\A([1-9][0-9]{0,15}):[A-Za-z0-9_-]{10,128}\z/', $config['botToken'], $bot)) {
            throw new DomainException('Dynamic channel configuration is invalid.');
        }
        if (!in_array($state, ['pending', 'active', 'suspended', 'revoked'], true)) {
            throw new DomainException('Dynamic channel state is invalid.');
        }
        $tokenHash = hash('sha256', $config['botToken'], true);
        $payload = ChannelSecrets::encrypt(json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $work = static function () use ($db, $channel, $config, $state, $expectedRevision, $bot, $tokenHash, $payload): array {
            $query = $db->prepare('SELECT revision FROM checkout_dynamic_channel WHERE channel=? FOR UPDATE');
            $query->execute([$channel]);
            $existing = $query->fetchColumn();
            if ($existing !== false && $expectedRevision !== null && (int) $existing !== $expectedRevision) {
                throw new DomainException('Channel changed concurrently.');
            }
            if ($existing === false && $expectedRevision !== null) {
                throw new DomainException('Channel changed concurrently.');
            }
            try {
                if ($existing === false) {
                    $now = time();
                    $db->prepare('INSERT INTO checkout_dynamic_channel
                        (channel,seller_id,owner_id,bot_id,token_hash,payload,state,revision,created_at,updated_at)
                        VALUES (?,?,?,?,?,?,?,1,?,?)')
                        ->execute([$channel, $config['sellerId'], $config['registrationOwner'], (int) $bot[1],
                            $tokenHash, $payload, $state, $now, $now]);
                    $revision = 1;
                } else {
                    $db->prepare('UPDATE checkout_dynamic_channel SET seller_id=?,owner_id=?,bot_id=?,token_hash=?,
                        payload=?,state=?,revision=revision+1,updated_at=? WHERE channel=?')
                        ->execute([$config['sellerId'], $config['registrationOwner'], (int) $bot[1],
                            $tokenHash, $payload, $state, time(), $channel]);
                    $revision = (int) $existing + 1;
                }
            } catch (\PDOException $error) {
                if (($error->errorInfo[1] ?? null) === 1062) {
                    throw new DomainException('Bot, token or shop is already connected to another channel.');
                }
                throw $error;
            }
            return ['channel' => $channel, 'state' => $state, 'revision' => $revision, 'bot_id' => (int) $bot[1]];
        };
        $result = $db->inTransaction() ? $work() : Store::tx($db, $work);
        if (!$db->inTransaction()) \Faoxima\Telegram\Gateway\Routes::syncChannel($db, $channel);
        return $result;
    }

    public static function markState(PDO $db, string $channel, string $state, ?int $expectedRevision = null): bool
    {
        if (!in_array($state, ['pending', 'active', 'suspended', 'revoked'], true)) return false;
        $work = static function () use ($db, $channel, $state, $expectedRevision): bool {
            $query = $db->prepare('SELECT revision FROM checkout_dynamic_channel WHERE channel=? FOR UPDATE');
            $query->execute([$channel]);
            $revision = $query->fetchColumn();
            if ($revision === false || ($expectedRevision !== null && (int) $revision !== $expectedRevision)) return false;
            $update = $db->prepare('UPDATE checkout_dynamic_channel SET state=?,revision=revision+1,updated_at=? WHERE channel=?');
            $update->execute([$state, time(), $channel]);
            return $update->rowCount() === 1;
        };
        $result = $db->inTransaction() ? $work() : Store::tx($db, $work);
        if ($result && !$db->inTransaction()) \Faoxima\Telegram\Gateway\Routes::syncChannel($db, $channel);
        return $result;
    }

    public static function delete(PDO $db, string $channel, ?int $expectedRevision = null): bool
    {
        $work = static function () use ($db, $channel, $expectedRevision): bool {
            $query = $db->prepare('SELECT revision FROM checkout_dynamic_channel WHERE channel=? FOR UPDATE');
            $query->execute([$channel]);
            $revision = $query->fetchColumn();
            if ($revision === false || ($expectedRevision !== null && (int) $revision !== $expectedRevision)) return false;
            $db->prepare('DELETE FROM checkout_dynamic_channel WHERE channel=?')->execute([$channel]);
            return true;
        };
        $result = $db->inTransaction() ? $work() : Store::tx($db, $work);
        if ($result && !$db->inTransaction()) \Faoxima\Telegram\Gateway\Routes::syncChannel($db, $channel);
        return $result;
    }

    public static function database(): ?PDO
    {
        if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) return $GLOBALS['pdo'];
        $dsn = getenv('FAOXIMA_TEST_DSN', true);
        if (is_string($dsn) && $dsn !== '') {
            try {
                static $testDb = null;
                if ($testDb instanceof PDO) return $testDb;
                return $testDb = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
                    getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            } catch (Throwable) {
                return null;
            }
        }
        return null;
    }
}
