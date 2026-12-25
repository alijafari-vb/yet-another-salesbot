<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Gateway;

use DomainException;
use Faoxima\Orders\Checkout\CheckoutChannelStore;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Telegram\Runtime\CheckoutConversation;
use Faoxima\Payments\Fulfillment\Store;
use PDO;
use Throwable;

/** Persistent transport route registry. It never holds bot tokens or route credentials. */
final class Routes
{
    public const CAPABILITIES = ['primaryMiniApp', 'sellerSupport', 'sellerCards', 'sellerPlans', 'telegramUpdates'];
    public const KINDS = ['direct', 'relay', 'worker'];

    public static function schema(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS checkout_gateway_route (
                route VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
                peer VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                kind ENUM('direct','relay','worker') NOT NULL,
                base_url VARCHAR(512) CHARACTER SET ascii COLLATE ascii_bin NULL,
                notify_url VARCHAR(512) CHARACTER SET ascii COLLATE ascii_bin NULL,
                priority SMALLINT UNSIGNED NOT NULL DEFAULT 100,
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                capabilities TEXT NULL,
                mismatch TEXT NULL,
                state ENUM('unknown','up','down','mismatch') NOT NULL DEFAULT 'unknown',
                failures SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                backoff_until BIGINT UNSIGNED NOT NULL DEFAULT 0,
                last_ok_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
                last_error_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
                last_error VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                created_at BIGINT UNSIGNED NOT NULL,
                updated_at BIGINT UNSIGNED NOT NULL,
                KEY route_peer_state (peer,enabled,state,priority)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS checkout_gateway_channel_route (
                channel VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                route VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                created_at BIGINT UNSIGNED NOT NULL,
                updated_at BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (channel,route),
                KEY channel_route_route (route,enabled)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
    }

    public static function names(string $value): bool
    {
        return preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $value) === 1;
    }

    public static function register(PDO $db, string $route, array $spec, ?array $peers = null): array
    {
        if (!self::names($route)) throw new DomainException('Invalid route name.');
        $peer = $spec['peer'] ?? null;
        $kind = $spec['kind'] ?? 'relay';
        $priority = $spec['priority'] ?? 100;
        if (!is_string($peer) || !self::names($peer) || !in_array($kind, self::KINDS, true)
            || !is_int($priority) || $priority < 1 || $priority > 9999) {
            throw new DomainException('Invalid route specification.');
        }
        $baseUrl = self::url($spec['base_url'] ?? null, false);
        $notifyUrl = self::url($spec['notify_url'] ?? null, true);
        if ($baseUrl === null && $notifyUrl === null) throw new DomainException('A route requires an endpoint.');
        $capabilities = [];
        if (isset($spec['capabilities'])) {
            if (!is_array($spec['capabilities'])) throw new DomainException('Invalid route capabilities.');
            foreach ($spec['capabilities'] as $key => $value) {
                if (!in_array($key, self::CAPABILITIES, true) || !is_bool($value)) {
                    throw new DomainException('Invalid route capability.');
                }
                $capabilities[$key] = $value;
            }
        }
        $mismatches = $peers !== null ? self::mismatchForPeer($peer, $capabilities, $peers) : [];
        $state = $mismatches === [] ? 'unknown' : 'mismatch';
        $error = $mismatches === [] ? null : 'capability_mismatch';
        $channelList = $spec['channels'] ?? [];
        if (!is_array($channelList) || !array_is_list($channelList)) throw new DomainException('Invalid route channels.');
        foreach ($channelList as $channel) {
            if (!is_string($channel) || !self::names($channel)) throw new DomainException('Invalid route channel.');
        }
        $now = time();
        $work = static function () use ($db, $route, $peer, $kind, $baseUrl, $notifyUrl, $priority, $capabilities,
            $mismatches, $state, $error, $channelList, $now): array {
            $lock = $db->prepare('SELECT route FROM checkout_gateway_route WHERE route=? FOR UPDATE');
            $lock->execute([$route]);
            $exists = $lock->fetchColumn() !== false;
            $payload = json_encode($capabilities, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $mismatchJson = $mismatches === [] ? null : json_encode($mismatches, JSON_THROW_ON_ERROR);
            if (!$exists) {
                $db->prepare('INSERT INTO checkout_gateway_route
                    (route,peer,kind,base_url,notify_url,priority,enabled,capabilities,mismatch,state,last_error,created_at,updated_at)
                    VALUES (?,?,?,?,?,?,1,?,?,?,?,?,?)')
                    ->execute([$route, $peer, $kind, $baseUrl, $notifyUrl, $priority, $payload, $mismatchJson,
                        $state, $error, $now, $now]);
            } else {
                $db->prepare('UPDATE checkout_gateway_route SET peer=?,kind=?,base_url=?,notify_url=?,priority=?,
                    capabilities=?,mismatch=?,state=?,failures=0,backoff_until=0,last_error=?,updated_at=? WHERE route=?')
                    ->execute([$peer, $kind, $baseUrl, $notifyUrl, $priority, $payload, $mismatchJson,
                        $state, $error, $now, $route]);
            }
            if ($channelList !== []) {
                foreach ($channelList as $channel) self::bind($db, $channel, $route, $now);
            }
            return self::route($db, $route) ?? throw new DomainException('Route was not saved.');
        };
        return $db->inTransaction() ? $work() : Store::tx($db, $work);
    }

    public static function bind(PDO $db, string $channel, string $route, ?int $now = null): bool
    {
        if (!self::names($channel) || !self::names($route)) throw new DomainException('Invalid channel route.');
        $now ??= time();
        $work = static function () use ($db, $channel, $route, $now): bool {
            $read = $db->prepare('SELECT route FROM checkout_gateway_route WHERE route=?');
            $read->execute([$route]);
            if ($read->fetchColumn() === false) return false;
            $db->prepare('INSERT INTO checkout_gateway_channel_route (channel,route,enabled,created_at,updated_at)
                VALUES (?,?,1,?,?) ON DUPLICATE KEY UPDATE enabled=1,updated_at=VALUES(updated_at)')
                ->execute([$channel, $route, $now, $now]);
            return true;
        };
        return $db->inTransaction() ? $work() : Store::tx($db, $work);
    }

    public static function openChannel(PDO $db, string $channel): void
    {
        try {
            $mapped = $db->prepare('SELECT 1 FROM checkout_gateway_channel_route WHERE channel=? AND enabled=1 LIMIT 1');
            $mapped->execute([$channel]);
            if ($mapped->fetchColumn() !== false) return;
            $routes = $db->query("SELECT route FROM checkout_gateway_route
                WHERE enabled=1 AND state<>'mismatch' AND (base_url IS NOT NULL OR notify_url IS NOT NULL)
                ORDER BY CASE kind WHEN 'worker' THEN 0 WHEN 'relay' THEN 1 ELSE 2 END, priority, route")
                ->fetchAll(PDO::FETCH_COLUMN);
            if ($routes !== []) self::bind($db, $channel, (string) $routes[0]);
        } catch (Throwable) {
        }
    }

    public static function closeChannel(PDO $db, string $channel): void
    {
        try {
            $db->prepare('DELETE FROM checkout_gateway_channel_route WHERE channel=?')->execute([$channel]);
        } catch (Throwable) {
        }
    }

    /** Keep dynamic V1.02 channel availability in sync with route mappings. */
    public static function syncChannel(PDO $db, string $channel): void
    {
        try {
            $stored = CheckoutChannelStore::find($db, $channel);
            if ($stored === null) {
                self::closeChannel($db, $channel);
                return;
            }
            $state = (string) $stored['row']['state'];
            if (in_array($state, ['suspended', 'revoked'], true)) {
                self::closeChannel($db, $channel);
                return;
            }
            $mapped = $db->prepare('SELECT 1 FROM checkout_gateway_channel_route WHERE channel=? AND enabled=1 LIMIT 1');
            $mapped->execute([$channel]);
            if ($mapped->fetchColumn() !== false) return;
            $routes = $db->query("SELECT route FROM checkout_gateway_route
                WHERE enabled=1 AND state<>'mismatch' AND (base_url IS NOT NULL OR notify_url IS NOT NULL)
                ORDER BY CASE kind WHEN 'worker' THEN 0 WHEN 'relay' THEN 1 ELSE 2 END, priority, route")
                ->fetchAll(PDO::FETCH_COLUMN);
            if ($routes !== []) self::bind($db, $channel, (string) $routes[0]);
        } catch (Throwable) {
            // Route registry is additive; existing direct channels keep working before installation.
        }
    }

    public static function webhookUrl(PDO $db, string $channel): ?string
    {
        try {
            $query = $db->prepare("SELECT r.base_url FROM checkout_gateway_channel_route m
                JOIN checkout_gateway_route r ON r.route=m.route
                WHERE m.channel=? AND m.enabled=1 AND r.enabled=1 AND r.state<>'mismatch'
                AND r.base_url IS NOT NULL ORDER BY r.priority, r.route LIMIT 1");
            $query->execute([$channel]);
            $base = $query->fetchColumn();
            return is_string($base) && $base !== '' ? rtrim($base, '/') . '/webhook?channel=' . rawurlencode($channel) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function allowsChannel(PDO $db, string $peer, string $channel): bool
    {
        if (!self::names($peer) || !self::names($channel)) return false;
        try {
            $query = $db->prepare("SELECT 1 FROM checkout_gateway_channel_route m
                JOIN checkout_gateway_route r ON r.route=m.route
                WHERE m.channel=? AND r.peer=? AND m.enabled=1 AND r.enabled=1 AND r.state<>'mismatch' LIMIT 1");
            $query->execute([$channel, $peer]);
            if ($query->fetchColumn() === false) return false;
            $row = $db->prepare('SELECT state FROM checkout_dynamic_channel WHERE channel=? LIMIT 1');
            $row->execute([$channel]);
            $state = $row->fetchColumn();
            return $state === false || in_array($state, ['pending', 'active'], true);
        } catch (Throwable) {
            return false;
        }
    }

    public static function select(PDO $db, string $channel, ?string $peer = null, ?int $now = null, ?array $required = null): ?array
    {
        $now ??= time();
        try {
            $sql = "SELECT r.* FROM checkout_gateway_channel_route m
                JOIN checkout_gateway_route r ON r.route=m.route
                WHERE m.channel=? AND m.enabled=1 AND r.enabled=1 AND r.state<>'mismatch'
                AND (r.backoff_until=0 OR r.backoff_until<=?)";
            $params = [$channel, $now];
            if ($peer !== null) {
                $sql .= ' AND r.peer=?';
                $params[] = $peer;
            }
            $sql .= ' ORDER BY r.priority, r.route';
            $query = $db->prepare($sql);
            $query->execute($params);
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ($required !== null) {
                    $capabilities = json_decode((string) ($row['capabilities'] ?? ''), true) ?: [];
                    foreach ($required as $key => $value) {
                        if (($capabilities[$key] ?? null) !== $value) continue 2;
                    }
                }
                return self::decorate($row);
            }
        } catch (Throwable) {
        }
        return null;
    }

    public static function hasMappedRoutes(PDO $db, string $channel, string $peer): bool
    {
        try {
            $query = $db->prepare('SELECT 1 FROM checkout_gateway_channel_route m
                JOIN checkout_gateway_route r ON r.route=m.route
                WHERE m.channel=? AND r.peer=? LIMIT 1');
            $query->execute([$channel, $peer]);
            return $query->fetchColumn() !== false;
        } catch (Throwable) {
            return false;
        }
    }

    public static function routesForNotify(PDO $db, string $channel, string $peer, ?int $now = null): array
    {
        $now ??= time();
        try {
            $query = $db->prepare("SELECT r.* FROM checkout_gateway_channel_route m
                JOIN checkout_gateway_route r ON r.route=m.route
                WHERE m.channel=? AND r.peer=? AND m.enabled=1 AND r.enabled=1 AND r.state<>'mismatch'
                AND r.notify_url IS NOT NULL AND (r.backoff_until=0 OR r.backoff_until<=?)
                ORDER BY r.priority, r.route");
            $query->execute([$channel, $peer, $now]);
            return array_map([self::class, 'decorate'], $query->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable) {
            return [];
        }
    }

    public static function nextBackoff(PDO $db, string $channel, string $peer): int
    {
        try {
            $query = $db->prepare("SELECT MIN(r.backoff_until) FROM checkout_gateway_channel_route m
                JOIN checkout_gateway_route r ON r.route=m.route
                WHERE m.channel=? AND r.peer=? AND m.enabled=1 AND r.enabled=1 AND r.state='down'");
            $query->execute([$channel, $peer]);
            $value = $query->fetchColumn();
            return is_numeric($value) ? (int) $value : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    public static function recordSuccess(PDO $db, string $route, ?int $now = null): void
    {
        $now ??= time();
        $db->prepare("UPDATE checkout_gateway_route SET state='up',failures=0,backoff_until=0,
            last_ok_at=?,last_error=NULL,updated_at=? WHERE route=? AND state<>'mismatch'")
            ->execute([$now, $now, $route]);
    }

    public static function recordFailure(PDO $db, string $route, string $error, ?int $now = null): void
    {
        $now ??= time();
        $error = preg_replace('/[^a-zA-Z0-9_.:-]/', '_', $error) ?: 'unavailable';
        $error = substr($error, 0, 64);
        $work = static function () use ($db, $route, $error, $now): void {
            $read = $db->prepare('SELECT failures FROM checkout_gateway_route WHERE route=? FOR UPDATE');
            $read->execute([$route]);
            $failures = $read->fetchColumn();
            if ($failures === false) return;
            $next = min(8, (int) $failures + 1);
            $backoff = min(300, 1 << $next);
            $db->prepare("UPDATE checkout_gateway_route SET state='down',failures=?,backoff_until=?,
                last_error_at=?,last_error=?,updated_at=? WHERE route=? AND state<>'mismatch'")
                ->execute([$next, $now + $backoff, $now, $error, $now, $route]);
        };
        if ($db->inTransaction()) $work();
        else Store::tx($db, $work);
    }

    public static function observeCapabilities(PDO $db, string $peer, array $reported, array $peerConfig): array
    {
        $reported = array_intersect_key($reported, array_flip(self::CAPABILITIES));
        foreach ($reported as $key => $value) {
            if (!is_bool($value)) $reported[$key] = false;
        }
        $mismatches = [];
        foreach (self::CAPABILITIES as $key) {
            $expected = ($peerConfig[$key] ?? false) === true;
            $actual = ($reported[$key] ?? false) === true;
            if ($expected !== $actual) $mismatches[] = $key;
        }
        $now = time();
        $read = $db->prepare('SELECT route,capabilities FROM checkout_gateway_route WHERE peer=?');
        $read->execute([$peer]);
        $updateMismatch = $db->prepare("UPDATE checkout_gateway_route SET state='mismatch',mismatch=?,
            last_error='capability_mismatch',updated_at=? WHERE route=?");
        $clear = $db->prepare("UPDATE checkout_gateway_route SET state='unknown',mismatch=NULL,last_error=NULL,updated_at=?
            WHERE route=? AND state='mismatch'");
        foreach ($read->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $declared = json_decode((string) ($row['capabilities'] ?? ''), true) ?: [];
            $declaredMismatch = self::mismatchForPeer($peer, $declared, [$peer => $peerConfig]);
            $combined = array_values(array_unique(array_merge($declaredMismatch, $mismatches)));
            if ($combined !== []) {
                $updateMismatch->execute([json_encode($combined, JSON_THROW_ON_ERROR), $now, $row['route']]);
            } else {
                $clear->execute([$now, $row['route']]);
            }
        }
        return $mismatches;
    }

    public static function channelRegistry(PDO $db, array $channels, string $peer, array $peerConfig, array $data): array
    {
        $reported = is_array($data['capabilities'] ?? null) ? $data['capabilities'] : [];
        $mismatches = self::observeCapabilities($db, $peer, $reported, $peerConfig);
        if ($mismatches !== []) return ['mismatches' => $mismatches, 'channels' => []];
        $routeQuery = $db->prepare("SELECT r.route FROM checkout_gateway_route r
            WHERE r.peer=? AND r.enabled=1 AND r.state<>'mismatch'
            AND (r.backoff_until=0 OR r.backoff_until<=?) ORDER BY r.priority, r.route");
        $routeQuery->execute([$peer, time()]);
        $routes = $routeQuery->fetchAll(PDO::FETCH_COLUMN);
        if ($routes === []) throw new DomainException('Route unavailable.');
        $placeholders = implode(',', array_fill(0, count($routes), '?'));
        $query = $db->prepare("SELECT DISTINCT m.channel FROM checkout_gateway_channel_route m
            WHERE m.enabled=1 AND m.route IN ($placeholders) ORDER BY m.channel");
        $query->execute($routes);
        $result = [];
        $peerKey = (string) ($peerConfig['key'] ?? '');
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $channel) {
            $channel = (string) $channel;
            if (!isset($channels[$channel]) || !is_array($channels[$channel])) continue;
            try {
                $row = $db->prepare('SELECT state FROM checkout_dynamic_channel WHERE channel=? LIMIT 1');
                $row->execute([$channel]);
                $state = $row->fetchColumn();
                if ($state !== false && !in_array($state, ['pending', 'active'], true)) continue;
                $config = $channels[$channel];
                $token = (string) ($config['botToken'] ?? '');
                $secret = (string) ($config['webhookSecret'] ?? '');
                if ($token === '' || $secret === '') continue;
                $entry = [
                    'botToken' => $token,
                    'webhookTag' => Protocol::webhookTag($peerKey, $secret),
                ];
                if (isset($config['registrationOwner'])) $entry['seller'] = true;
                $storeUrl = $config['storeUrl'] ?? null;
                if (!is_string($storeUrl) || $storeUrl === '') {
                    $base = getenv('FAOXIMA_SELLER_MINIAPP_URL', true) ?: '';
                    if (is_string($base) && $base !== '') $storeUrl = CheckoutConversation::miniAppLink($base, $channel);
                }
                if (is_string($storeUrl) && $storeUrl !== '') $entry['storeUrl'] = $storeUrl;
                $result[$channel] = $entry;
            } catch (Throwable) {
                continue;
            }
        }
        return ['mismatches' => [], 'channels' => $result];
    }

    public static function health(PDO $db, ?string $peer = null): array
    {
        $sql = 'SELECT route,peer,kind,base_url,notify_url,priority,enabled,capabilities,mismatch,state,failures,
            backoff_until,last_ok_at,last_error_at,last_error,updated_at FROM checkout_gateway_route';
        $params = [];
        if ($peer !== null) {
            $sql .= ' WHERE peer=?';
            $params[] = $peer;
        }
        $sql .= ' ORDER BY peer,priority,route';
        $query = $db->prepare($sql);
        $query->execute($params);
        $rows = [];
        $bind = $db->prepare('SELECT channel FROM checkout_gateway_channel_route WHERE route=? AND enabled=1 ORDER BY channel');
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $bind->execute([$row['route']]);
            $rows[] = [
                'route' => $row['route'], 'peer' => $row['peer'], 'kind' => $row['kind'],
                'priority' => (int) $row['priority'], 'enabled' => (bool) $row['enabled'],
                'base_url' => self::safeUrl($row['base_url']), 'notify_url' => self::safeUrl($row['notify_url']),
                'capabilities' => json_decode((string) ($row['capabilities'] ?? ''), true) ?: [],
                'mismatch' => json_decode((string) ($row['mismatch'] ?? ''), true) ?: [],
                'state' => $row['state'], 'failures' => (int) $row['failures'],
                'backoff_until' => (int) $row['backoff_until'], 'last_ok_at' => (int) $row['last_ok_at'],
                'last_error_at' => (int) $row['last_error_at'], 'last_error' => $row['last_error'],
                'channels' => $bind->fetchAll(PDO::FETCH_COLUMN),
            ];
        }
        return $rows;
    }

    public static function route(PDO $db, string $route): ?array
    {
        $query = $db->prepare('SELECT * FROM checkout_gateway_route WHERE route=?');
        $query->execute([$route]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::decorate($row) : null;
    }

    public static function remove(PDO $db, string $route): bool
    {
        $work = static function () use ($db, $route): bool {
            $db->prepare('DELETE FROM checkout_gateway_channel_route WHERE route=?')->execute([$route]);
            $db->prepare('DELETE FROM checkout_gateway_route WHERE route=?')->execute([$route]);
            return true;
        };
        return $db->inTransaction() ? $work() : Store::tx($db, $work);
    }

    public static function setEnabled(PDO $db, string $route, bool $enabled): bool
    {
        $query = $db->prepare('UPDATE checkout_gateway_route SET enabled=?,updated_at=? WHERE route=?');
        $query->execute([$enabled ? 1 : 0, time(), $route]);
        return $query->rowCount() === 1;
    }

    public static function markUp(PDO $db, string $route): bool
    {
        $query = $db->prepare("UPDATE checkout_gateway_route SET state='up',failures=0,backoff_until=0,
            last_ok_at=?,last_error=NULL,updated_at=? WHERE route=? AND state<>'mismatch'");
        $now = time();
        $query->execute([$now, $now, $route]);
        return $query->rowCount() === 1;
    }

    public static function markDown(PDO $db, string $route, string $error = 'operator_down', ?int $backoff = null): bool
    {
        $query = $db->prepare("SELECT 1 FROM checkout_gateway_route WHERE route=?");
        $query->execute([$route]);
        if ($query->fetchColumn() === false) return false;
        if ($backoff !== null) {
            $now = time();
            $update = $db->prepare("UPDATE checkout_gateway_route SET state='down',failures=failures+1,
                backoff_until=?,last_error_at=?,last_error=?,updated_at=? WHERE route=?");
            $update->execute([$now + max(0, $backoff), $now, self::error($error), $now, $route]);
            return true;
        }
        self::recordFailure($db, $route, $error);
        return true;
    }

    private static function mismatchForPeer(string $peer, array $capabilities, array $peers): array
    {
        if (!isset($peers[$peer]) || !is_array($peers[$peer])) return [];
        if ($capabilities === []) return [];
        $mismatches = [];
        foreach ($capabilities as $key => $value) {
            $expected = ($peers[$peer][$key] ?? false) === true;
            if ($expected !== $value) $mismatches[] = $key;
        }
        return $mismatches;
    }

    private static function decorate(array $row): array
    {
        foreach (['route', 'peer', 'kind', 'state'] as $key) $row[$key] = (string) $row[$key];
        $row['priority'] = (int) $row['priority'];
        $row['enabled'] = (bool) $row['enabled'];
        $row['failures'] = (int) $row['failures'];
        $row['backoff_until'] = (int) $row['backoff_until'];
        if (isset($row['capabilities'])) {
            $row['capabilities'] = json_decode((string) $row['capabilities'], true) ?: [];
        }
        if (isset($row['mismatch'])) {
            $row['mismatch'] = json_decode((string) $row['mismatch'], true) ?: [];
        }
        return $row;
    }

    private static function url(mixed $value, bool $notify): ?string
    {
        if ($value === null || $value === '') return null;
        if (!is_string($value) || strlen($value) > 512) throw new DomainException('Invalid route endpoint.');
        $parts = parse_url($value);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            throw new DomainException('Invalid route endpoint.');
        }
        if (($parts['scheme'] ?? '') === 'http' && !in_array($parts['host'], ['127.0.0.1', 'localhost'], true)) {
            throw new DomainException('Plain HTTP route is limited to loopback.');
        }
        if ($notify && ($parts['path'] ?? '') !== '/notify') throw new DomainException('Invalid route notify path.');
        return $value;
    }

    private static function safeUrl(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') return null;
        $parts = parse_url($value);
        if (!is_array($parts)) return null;
        return ($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
    }

    private static function error(string $error): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_.:-]/', '_', $error) ?: 'unavailable';
        return substr($safe, 0, 64);
    }
}
