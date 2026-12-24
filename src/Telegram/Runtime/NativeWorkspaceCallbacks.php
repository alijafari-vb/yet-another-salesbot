<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use DomainException;
use Faoxima\Api\Runtime\BankFundingWorkspace;
use Faoxima\Api\Runtime\SellerCreditWorkspace;
use Faoxima\Orders\Checkout\BankFunding;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Keyboard\NativeWorkspace;
use PDO;

/** Server-side tokens, role checks and real destination data for NativeWorkspace v3 buttons. */
final class NativeWorkspaceCallbacks
{
    private const ROUTES = [
        'mainBot/agencyFund', 'mainBot/fundStatus', 'ownerBot/agencyFund', 'ownerBot/fundStatus',
        'ownerBot/creditHub', 'ownerBot/chat', 'ownerBot/payg', 'sellerBot/chat',
    ];
    private const TTL = 900;

    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS workspace_callback_token (
            token_hash BINARY(32) NOT NULL PRIMARY KEY,
            route VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            actor_id BIGINT UNSIGNED NOT NULL,
            channel VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            tenant_id BIGINT UNSIGNED NOT NULL,
            expires_at INT UNSIGNED NOT NULL,
            consumed_at INT UNSIGNED NULL,
            KEY idx_workspace_callback_expiry (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }

    public static function issue(PDO $db, string $channelName, array $channel, int $actor, string $route): string
    {
        return 'v3:' . self::issueRaw($db, $channelName, $channel, $actor, $route);
    }

    public static function issueRaw(PDO $db, string $channelName, array $channel, int $actor, string $route): string
    {
        if (!in_array($route, self::ROUTES, true)) throw new DomainException('Unknown workspace destination');
        if (!self::allowed($channel, $actor, $route)) {
            throw new DomainException('Destination is not allowed for this actor');
        }
        $tenant = isset($channel['sellerId']) ? (int) $channel['sellerId'] : 0;
        if ($tenant <= 0) throw new DomainException('Unknown workspace shop');
        $token = bin2hex(random_bytes(16));
        $db->prepare('INSERT INTO workspace_callback_token
            (token_hash,route,actor_id,channel,tenant_id,expires_at) VALUES (?,?,?,?,?,?)')
            ->execute([hash('sha256', $token, true), $route, $actor, $channelName, $tenant, time() + self::TTL]);
        return $token;
    }

    public static function consume(
        PDO $db,
        string $channelName,
        array $channel,
        int $actor,
        string $callbackData
    ): ?string {
        if (!preg_match('/\Av3:([a-f0-9]{32})\z/', $callbackData, $match)) return null;
        $hash = hash('sha256', $match[1], true);
        return Store::tx($db, static function () use ($db, $channelName, $channel, $actor, $hash): ?string {
            $now = time();
            $read = $db->prepare('SELECT route,actor_id,channel,tenant_id,expires_at,consumed_at
                FROM workspace_callback_token WHERE token_hash=? FOR UPDATE');
            $read->execute([$hash]);
            $row = $read->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['consumed_at'] !== null || (int) $row['expires_at'] <= $now
                || $row['channel'] !== $channelName || (int) $row['actor_id'] !== $actor
                || (int) $row['tenant_id'] !== (int) ($channel['sellerId'] ?? 0)
                || !in_array($row['route'], self::ROUTES, true)
                || !self::allowed($channel, $actor, (string) $row['route'])) {
                return null;
            }
            $db->prepare('UPDATE workspace_callback_token SET consumed_at=? WHERE token_hash=?')
                ->execute([$now, $hash]);
            return (string) $row['route'];
        });
    }

    /** Real destination payload: scoped workspace data plus freshly issued operational buttons. */
    public static function response(
        PDO $db,
        string $channelName,
        array $channels,
        array $channel,
        int $actor,
        string $route
    ): array {
        if (!in_array($route, self::ROUTES, true)) throw new DomainException('Unknown workspace destination');
        if ($route === 'ownerBot/chat' || $route === 'sellerBot/chat') {
            $link = (string) (getenv('FAOXIMA_SELLER_MINIAPP_URL') ?: '/app/seller.php?channel=' . rawurlencode($channelName));
            if (!str_contains($link, 'channel=')) $link .= (str_contains($link, '?') ? '&' : '?') . 'channel=' . rawurlencode($channelName);
            $brand = \Faoxima\Telegram\Runtime\AgentShop::brand($db, $channel, ['name' => 'فروشگاه']);
            [$text, $buttons] = SellerChatMenu::render($db, $channels, $channelName, $channel, $brand['name'], $link, $actor, 'menu');
            return ['text' => $text, 'parse_mode' => 'HTML',
                'link_preview_options' => ['is_disabled' => true],
                'reply_markup' => ['inline_keyboard' => $buttons]];
        }
        $definition = NativeWorkspace::definition($route);
        $lines = self::dataLines($db, $channelName, $channels, $channel, $actor, $route);
        $actions = [];
        foreach (array_keys($definition['actions']) as $key) {
            $target = self::targetFor($route, $key);
            $raw = self::issueRaw($db, $channelName, $channel, $actor, $target);
            $actions[$key] = $key === 'wcMethod' ? ['method' => 'manual', 'token' => $raw] : $raw;
        }
        return NativeWorkspace::message($route, ['facts' => [], 'lines' => $lines, 'actions' => $actions]);
    }

    /** Legacy main-bot webhook entry: menu commands issue v3 tokens and callback queries consume them. */
    public static function handleLegacyUpdate(
        PDO $db,
        array $channels,
        string $channelName,
        array $update,
        ?callable $sender = null,
        ?int $ownerId = null
    ): bool {
        $channel = $channels[$channelName] ?? [];
        if (!$channel) return false;
        if ($ownerId !== null && $ownerId > 0) $channel['registrationOwner'] = $ownerId;
        $send = $sender ?? static function (string $method, array $payload): void {
            if (function_exists('telegram')) telegram($method, $payload);
        };
        $callback = $update['callback_query'] ?? null;
        if (is_array($callback) && is_string($callback['data'] ?? null)
            && str_starts_with($callback['data'], 'v3:')) {
            $actor = (int) ($callback['from']['id'] ?? 0);
            $chatId = (int) ($callback['message']['chat']['id'] ?? 0);
            if ($actor <= 0 || $chatId <= 0) return true;
            $route = self::consume($db, $channelName, $channel, $actor, $callback['data']);
            if ($route === null) {
                $payload = ['chat_id' => $chatId, 'text' => 'این دکمه معتبر یا مجاز نیست.',
                    'link_preview_options' => ['is_disabled' => true]];
            } else {
                $payload = self::response($db, $channelName, $channels, $channel, $actor, $route);
                $payload['chat_id'] = $chatId;
            }
            $send('sendMessage', $payload);
            if (is_string($callback['id'] ?? null)) {
                $send('answerCallbackQuery', ['callback_query_id' => $callback['id']]);
            }
            return true;
        }
        $text = trim((string) ($update['message']['text'] ?? ''));
        $menuRoute = match ($text) {
            '/agencyfund' => 'mainBot/agencyFund',
            '/fundstatus' => 'mainBot/fundStatus',
            default => null,
        };
        if ($menuRoute === null) return false;
        $actor = (int) ($update['message']['from']['id'] ?? 0);
        $chatId = (int) ($update['message']['chat']['id'] ?? 0);
        if ($actor <= 0 || $chatId <= 0) return true;
        if (!self::allowed($channel, $actor, $menuRoute)) {
            $send('sendMessage', ['chat_id' => $chatId, 'text' => 'این بخش برای حساب شما در دسترس نیست.']);
            return true;
        }
        $payload = self::response($db, $channelName, $channels, $channel, $actor, $menuRoute);
        $payload['chat_id'] = $chatId;
        $send('sendMessage', $payload);
        return true;
    }

    public static function allowed(array $channel, int $actor, string $route): bool
    {
        if (!in_array($route, self::ROUTES, true) || $actor <= 0) return false;
        if (!isset($channel['registrationOwner'], $channel['sellerId']) || (int) $channel['sellerId'] <= 0) {
            return false;
        }
        if ($route === 'sellerBot/chat') return true;
        $owner = (int) ($channel['registrationOwner'] ?? $channel['cardOwner'] ?? 0);
        // Main/owner management and funding destinations stay owner-only.
        return $owner > 0 && $actor === $owner;
    }

    private static function targetFor(string $route, string $key): string
    {
        if (str_starts_with($route, 'mainBot/')) {
            if ($route === 'mainBot/agencyFund' && in_array($key, ['wcCreate', 'wcMethod', 'wcAmount'], true)) {
                return 'mainBot/agencyFund';
            }
            if ($route === 'mainBot/agencyFund' && $key === 'agency') return 'mainBot/fundStatus';
            if ($route === 'mainBot/fundStatus') {
                return $key === 'wcNew' ? 'mainBot/agencyFund' : 'mainBot/fundStatus';
            }
            return $route;
        }
        if ($key === 'creditHub' || in_array($key, ['creditHub', 'rates3', 'wcEntry', 'stockList'], true)) {
            return 'ownerBot/creditHub';
        }
        if (in_array($key, ['wcNew', 'refresh', 'wcAlert', 'bulk'], true)) {
            return str_contains($route, 'fundStatus') ? 'ownerBot/fundStatus' : 'ownerBot/agencyFund';
        }
        if (in_array($key, ['wcAmount', 'wcMethod', 'wcCreate'], true)) return 'ownerBot/agencyFund';
        if (in_array($key, ['payg', 'mtCase', 'mtCustom', 'mtExplain'], true)) return 'ownerBot/payg';
        if (in_array($key, ['write', 'chat', 'view', '@owner', 'people', 'chatPlan', 'inbox', 'bulkAccept'], true)) {
            return 'ownerBot/chat';
        }
        return $route;
    }

    private static function dataLines(
        PDO $db,
        string $channelName,
        array $channels,
        array $channel,
        int $actor,
        string $route
    ): array {
        if ($route === 'ownerBot/creditHub' || $route === 'ownerBot/payg') {
            $model = SellerCreditWorkspace::read($db, $channelName, $channels, null, $actor);
            if ($model) return self::workspaceLines($model);
        }
        if ($route === 'ownerBot/agencyFund' || $route === 'ownerBot/fundStatus') {
            $workspaceRoute = $route === 'ownerBot/agencyFund' ? 'owner/agencyFund' : 'owner/fundStatus';
            $model = BankFundingWorkspace::handle($db, $channelName, $channels, (string) $actor, null, $actor,
                ['route' => $workspaceRoute, 'funding' => true, 'phase' => 'read', 'context' => []]);
            if ($model) return self::workspaceLines($model);
        }
        $tenant = (int) $channel['sellerId'];
        $credit = SellerCredit::statement($db, $tenant);
        if ($route === 'mainBot/fundStatus') {
            $history = BankFunding::agencyHistory($db, $tenant, (string) $actor);
            $lines = ['پیگیری شارژ نمایندگی'];
            if ($history) {
                foreach (array_slice($history, 0, 3) as $entry) {
                    $lines[] = substr($entry['id'], -8) . ' · ' . number_format($entry['amountToman']) . ' تومان';
                }
            } else $lines[] = 'درخواست شارژی ثبت نشده است.';
            return $lines;
        }
        $lines = [$route === 'mainBot/agencyFund' ? 'شارژ حساب نمایندگی' : 'اعتبار نمایندگی'];
        if ($credit) {
            $lines[] = 'اعتبار قابل استفاده · ' . number_format($credit['purchaseCapacityToman']) . ' تومان';
            $lines[] = 'بدهی · ' . number_format($credit['outstandingToman']) . ' تومان';
        } else $lines[] = 'اعتبار نمایندگی برای این حساب تنظیم نشده است.';
        $destination = BankFunding::destination($channelName, $channel);
        if ($destination) $lines[] = 'مقصد مرکزی · ' . $destination['holder'];
        return $lines;
    }

    private static function workspaceLines(array $model): array
    {
        $lines = [];
        if (!empty($model['message'])) $lines[] = (string) $model['message'];
        $values = $model['values'] ?? [];
        uksort($values, static fn (string $a, string $b): int => (int) ltrim($a, 't') <=> (int) ltrim($b, 't'));
        $keys = array_keys($values);
        for ($i = 0; $i < count($keys); $i += 2) {
            $label = (string) $values[$keys[$i]];
            $next = $keys[$i + 1] ?? null;
            $lines[] = $next === null ? $label : $label . ' · ' . (string) $values[$next];
        }
        foreach ($model['rows'] ?? [] as $row) {
            $line = trim(($row['label'] ?? '') . ' · ' . ($row['detail'] ?? '') . ' · ' . ($row['value'] ?? ''));
            if ($line !== '') $lines[] = $line;
        }
        return $lines;
    }
}
