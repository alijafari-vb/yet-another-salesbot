<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use DomainException;
use Faoxima\Core\Http\CurlRequest;
use Faoxima\Orders\Checkout\CheckoutChannelStore;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Gateway\Routes;
use PDO;
use Throwable;

/** Self-service connection, validation and rotation of a reseller bot. */
final class SellerBotConnection
{
    private const WEBHOOK_ALLOWED = ['message', 'callback_query'];
    private const MENU_TEXT = 'باز کردن فروشگاه';

    public static function dispatch(PDO $db, string $owner, array $data, ?callable $telegram = null): array
    {
        $operation = $data['operation'] ?? null;
        return match ($operation) {
            'connect' => self::connect($db, $owner, $data, $telegram),
            'bot-rotate' => self::rotate($db, $owner, $data, $telegram),
            'bot-suspend' => self::suspend($db, $owner, $data, $telegram),
            'bot-restore' => self::restore($db, $owner, $data, $telegram),
            'bot-disconnect' => self::disconnect($db, $owner, $data, $telegram),
            default => throw new DomainException('Unknown seller bot action.'),
        };
    }

    public static function state(PDO $db, string $owner, array $channels, ?callable $telegram = null): ?array
    {
        if (!self::eligibleOwner($db, $owner)) return null;
        $row = self::ownerRow($db, $owner);
        if ($row === null) {
            foreach ($channels as $channel) {
                if (CheckoutChannels::directSupport($channel)
                    && (int) ($channel['registrationOwner'] ?? 0) === (int) $owner) return null;
            }
            return ['state' => 'ready', 'mode' => 'token', 'suggestion' => 'فروشگاه من'];
        }
        $name = (string) $row['channel'];
        if ($row['state'] === 'revoked') {
            $previous = CheckoutChannelStore::find($db, $name);
            $title = $previous['payload']['brand']['name'] ?? 'فروشگاه من';
            return ['state' => 'ready', 'mode' => 'token', 'suggestion' => $title];
        }
        $stored = CheckoutChannelStore::find($db, $name);
        if ($stored === null || !isset($channels[$name])) return null;
        $channel = $channels[$name];
        $status = SellerBotRegistry::status($db, $name, $channel);
        $username = explode('/', (string) ($channel['identityApp'] ?? ''))[0];
        $url = preg_match('/\A[A-Za-z][A-Za-z0-9_]{3,31}\z/', $username) === 1 ? 'https://t.me/' . $username : '';
        if ($status === 'active') {
            return ['state' => 'active', 'mode' => 'token', 'url' => $url, 'manage' => $url . '?start=manage'];
        }
        if ($status === 'suspended') {
            return ['state' => 'suspended', 'mode' => 'token', 'url' => $url];
        }
        if ($stored['row']['state'] === 'pending') {
            $command = $db->inTransaction()
                ? SellerBotRegistry::issueLocked($db, $name, $channel, 'owner-connect')
                : SellerBotRegistry::issue($db, $name, $channel, 'owner-connect');
            return ['state' => 'pending', 'mode' => 'token',
                'url' => $url . '?start=' . substr($command, strlen('/start '))];
        }
        return ['state' => 'ready', 'mode' => 'token',
            'suggestion' => $stored['payload']['brand']['name'] ?? 'فروشگاه من'];
    }

    private static function connectLocked(PDO $db, string $owner, array $data, ?callable $telegram = null): array
    {
        self::assertOwner($db, $owner);
        \Faoxima\Orders\Checkout\ChannelSecrets::assertConfigured();
        if (array_diff(array_keys($data), ['operation', 'title', 'logo', 'token'])
            || !isset($data['title'], $data['logo'], $data['token'])
            || !is_string($data['title']) || !is_string($data['logo']) || !is_string($data['token'])) {
            throw new DomainException('Seller bot connection data is incomplete.');
        }
        $title = trim($data['title']);
        $logo = $data['logo'];
        if (!preg_match('/\A[\p{L}\p{N}][\p{L}\p{M}\p{N} ._\x{200C}-]{1,39}\z/u', $title)
            || !preg_match('/\A[A-Za-z0-9_-]{1536}\z/', $logo)) {
            throw new DomainException('Seller bot name or logo is invalid.');
        }
        $pixels = base64_decode(strtr($logo, '-_', '+/'), true);
        if (!is_string($pixels) || strlen($pixels) !== 1152) throw new DomainException('Seller bot logo is invalid.');
        $token = self::validateTokenFormat($data['token']);
        $botId = (int) explode(':', $token, 2)[0];
        $call = $telegram ?? [self::class, 'telegram'];
        $channels = CheckoutChannels::parse(CheckoutChannelStore::config($db));
        $existing = self::ownerRow($db, $owner);
        $target = $existing['channel'] ?? null;
        $sellerId = null;
        $previous = null;
        if ($existing !== null) {
            $stored = CheckoutChannelStore::find($db, (string) $target);
            if ($stored !== null) {
                $previous = $stored;
                $sellerId = (int) $stored['payload']['sellerId'];
            } elseif (isset($channels[$target])) {
                $sellerId = (int) ($channels[$target]['sellerId'] ?? 0);
            }
            if ($existing['state'] !== 'revoked') {
                $current = $channels[$target] ?? null;
                if ($current === null) throw new DomainException('Shop channel is unavailable.');
                $registry = SellerBotRegistry::status($db, (string) $target, $current);
                if ($registry === 'active' && hash_equals((string) ($current['botToken'] ?? ''), $token)) {
                    return self::activeView((string) $target, $current);
                }
                if ($existing['state'] === 'pending' && hash_equals((string) ($current['botToken'] ?? ''), $token)) {
                    $result = Store::tx($db, static fn () => AgentShop::setup($db, $owner, $channels,
                        ['operation' => 'activate', 'title' => $title, 'logo' => $logo, 'proof' => hash('sha256', $token)]));
                    if (!is_array($result) || $result['state'] !== 'pending') {
                        throw new DomainException('Seller bot challenge could not be issued.');
                    }
                    self::ensureWebhook($call, $db, $token, (string) $current['webhookSecret'], (string) $target, (int) $owner);
                    return ['state' => 'pending', 'mode' => 'token', 'url' => $result['url']];
                }
                throw new DomainException('This shop already has a bot. Rotate the token or disconnect first.');
            }
        }
        if ($target === null) {
            $env = [];
            foreach ($channels as $name => $channel) {
                if (CheckoutChannels::directSupport($channel)
                    && (int) ($channel['registrationOwner'] ?? 0) === (int) $owner) {
                    $env[$name] = $channel;
                }
            }
            if (count($env) > 1) throw new DomainException('Multiple shop channels belong to this owner.');
            if (count($env) === 1) {
                $target = (string) array_key_first($env);
                $sellerId = (int) $env[$target]['sellerId'];
                $current = $env[$target];
                $registry = SellerBotRegistry::status($db, $target, $current);
                if ($registry === 'active' && hash_equals((string) ($current['botToken'] ?? ''), $token)) {
                    return self::activeView($target, $current);
                }
                if ($registry === 'active') {
                    throw new DomainException('This shop already has a bot. Rotate the token or disconnect first.');
                }
            } else {
                $target = 'shop-' . $owner;
                $sellerId = (int) $owner;
                if (!preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $target) || $sellerId <= 0
                    || $sellerId > 9007199254740991) throw new DomainException('Seller shop identity is invalid.');
                foreach ($channels as $name => $channel) {
                    if ($name === $target || (int) ($channel['sellerId'] ?? 0) === $sellerId) {
                        throw new DomainException('Shop channel or seller already exists.');
                    }
                }
            }
        }
        $target = (string) $target;
        $sellerId = (int) $sellerId;
        foreach ($channels as $name => $channel) {
            if ((string) $name === $target) continue;
            $existingToken = (string) ($channel['botToken'] ?? '');
            if ($existingToken !== '' && (strstr($existingToken, ':', true) === (string) $botId
                || hash_equals(hash('sha256', $existingToken), hash('sha256', $token)))) {
                throw new DomainException('This bot is already connected to another shop.');
            }
        }
        $tokenHash = hash('sha256', $token, true);
        self::assertNoDynamicDuplicate($db, $target, $botId, $tokenHash);
        $registryConflict = $db->prepare('SELECT channel,tenant_id,owner_id,confirmed_at FROM seller_bot_registry
            WHERE bot_id=? OR channel=? OR tenant_id=? LIMIT 2');
        $registryConflict->execute([$botId, $target, $sellerId]);
        foreach ($registryConflict->fetchAll(PDO::FETCH_ASSOC) as $registry) {
            if ($registry['channel'] !== $target || (int) $registry['tenant_id'] !== $sellerId
                || (int) $registry['owner_id'] !== (int) $owner) {
                throw new DomainException('This bot or shop registration belongs to another seller.');
            }
            if ($registry['confirmed_at'] !== null) {
                $stored = CheckoutChannelStore::find($db, $target);
                $old = $stored['payload']['botToken'] ?? '';
                if ($old === '' || !hash_equals((string) $registry['channel'], $target)) {
                    throw new DomainException('Shop registration is already confirmed.');
                }
            }
        }
        $me = $call($token, 'getMe', []);
        if (!is_array($me) || ($me['is_bot'] ?? null) !== true || ($me['id'] ?? null) !== $botId
            || !is_string($me['username'] ?? null)
            || !preg_match('/\A[A-Za-z][A-Za-z0-9_]{3,31}\z/', $me['username'])) {
            throw new DomainException('Telegram rejected this bot token.');
        }
        $username = $me['username'];
        $storeUrl = self::storeUrl($target);
        $webhookUrl = self::webhookUrl($target, $db);
        $webhookSecret = bin2hex(random_bytes(32));
        $storedExisting = CheckoutChannelStore::find($db, $target);
        if ($previous === null && $storedExisting !== null) {
            $previous = $storedExisting;
            $sellerId = (int) $storedExisting['payload']['sellerId'];
        }
        $config = self::buildChannelConfig($db, $channels, $target, $sellerId, $owner, $username, $title, $token, $webhookSecret);
        $stored = CheckoutChannelStore::save($db, $target, $config, 'pending',
            $previous !== null ? (int) $previous['row']['revision'] : null);
        $newRevision = (int) $stored['revision'];
        try {
            self::configureBot($call, $db, $token, $webhookSecret, $target, (int) $owner, $storeUrl);
        } catch (Throwable $error) {
            self::rollbackDynamic($db, $target, $previous, $newRevision);
            throw $error;
        }
        try {
            $after = CheckoutChannels::parse(CheckoutChannelStore::config($db));
            $channel = $after[$target] ?? null;
            if (!is_array($channel)) throw new DomainException('Shop channel was not saved.');
            $registry = $db->prepare('SELECT confirmed_at FROM seller_bot_registry WHERE channel=? AND tenant_id=? AND owner_id=?');
            $registry->execute([$target, $sellerId, (int) $owner]);
            $confirmed = $registry->fetchColumn();
            if ($confirmed !== false && $confirmed !== null) {
                $db->prepare('INSERT INTO seller_bot_profile (bot_id,title,pixels) VALUES (?,?,?)
                    ON DUPLICATE KEY UPDATE title=VALUES(title),pixels=VALUES(pixels)')
                    ->execute([$botId, $title, $pixels]);
                $command = SellerBotRegistry::issue($db, $target, $channel, 'owner-reconnect');
                $result = ['state' => 'pending', 'url' => 'https://t.me/' . $username . '?start=' . substr($command, strlen('/start '))];
            } else {
                $result = Store::tx($db, static fn () => AgentShop::setup($db, $owner, $after,
                    ['operation' => 'activate', 'title' => $title, 'logo' => $logo, 'proof' => hash('sha256', $token)]));
            }
            if (!is_array($result) || $result['state'] !== 'pending' || !isset($result['url'])) {
                throw new DomainException('Seller bot challenge could not be issued.');
            }
        } catch (Throwable $error) {
            try {
                $call($token, 'setChatMenuButton', ['chat_id' => (int) $owner, 'menu_button' => ['type' => 'default']]);
            } catch (Throwable) {
            }
            try {
                $call($token, 'setWebhook', ['url' => '']);
            } catch (Throwable) {
            }
            self::rollbackDynamic($db, $target, $previous, $newRevision);
            throw $error;
        }
        return ['state' => 'pending', 'mode' => 'token', 'url' => $result['url']];
    }

    private static function rotateLocked(PDO $db, string $owner, array $data, ?callable $telegram = null): array
    {
        self::assertOwner($db, $owner);
        \Faoxima\Orders\Checkout\ChannelSecrets::assertConfigured();
        if (array_diff(array_keys($data), ['operation', 'token']) || !is_string($data['token'] ?? null)) {
            throw new DomainException('A fresh bot token is required.');
        }
        $token = self::validateTokenFormat($data['token']);
        $call = $telegram ?? [self::class, 'telegram'];
        $channels = CheckoutChannels::parse(CheckoutChannelStore::config($db));
        [$name, $oldConfig, $stored] = self::ownedChannel($db, $owner, $channels);
        if ($name === null || $oldConfig === null) throw new DomainException('No connected shop bot found.');
        $oldToken = (string) $oldConfig['botToken'];
        if (hash_equals($oldToken, $token)) {
            $view = self::state($db, $owner, $channels, $call);
            return $view ?? self::activeView($name, $oldConfig);
        }
        $botId = (int) explode(':', $token, 2)[0];
        $oldBotId = (int) explode(':', $oldToken, 2)[0];
        if ($botId !== $oldBotId) throw new DomainException('Rotation requires a new token for the same bot.');
        self::assertNoDynamicDuplicate($db, $name, $botId, hash('sha256', $token, true));
        foreach ($channels as $other => $channel) {
            if ($other === $name) continue;
            $otherToken = (string) ($channel['botToken'] ?? '');
            if ($otherToken !== '' && hash_equals(hash('sha256', $otherToken), hash('sha256', $token))) {
                throw new DomainException('This bot token is already connected to another shop.');
            }
        }
        $me = $call($token, 'getMe', []);
        if (!is_array($me) || ($me['id'] ?? null) !== $botId || ($me['is_bot'] ?? null) !== true
            || !is_string($me['username'] ?? null)) {
            throw new DomainException('Telegram rejected this bot token.');
        }
        $username = $me['username'];
        $webhookSecret = bin2hex(random_bytes(32));
        $newConfig = $oldConfig;
        $newConfig['botToken'] = $token;
        $newConfig['webhookSecret'] = $webhookSecret;
        $newConfig['identityApp'] = $username;
        $storeUrl = self::storeUrl($name);
        $saved = CheckoutChannelStore::save($db, $name, $newConfig, 'pending',
            $stored !== null ? (int) $stored['row']['revision'] : null);
        $newRevision = (int) $saved['revision'];
        Routes::openChannel($db, $name);
        try {
            self::configureBot($call, $db, $token, $webhookSecret, $name, (int) $owner, $storeUrl, true);
        } catch (Throwable $error) {
            self::rollbackDynamic($db, $name, $stored, $newRevision);
            throw $error;
        }
        try {
            $call($oldToken, 'setWebhook', ['url' => '']);
        } catch (Throwable) {
        }
        try {
            SellerBotRegistry::revoke($db, $name, $oldConfig, 'owner-rotate');
            $after = CheckoutChannels::parse(CheckoutChannelStore::config($db));
            $command = SellerBotRegistry::issue($db, $name, $after[$name], 'owner-rotate');
        } catch (Throwable $error) {
            self::rollbackDynamic($db, $name, $stored, $newRevision);
            try {
                self::configureBot($call, $db, $oldToken, (string) $oldConfig['webhookSecret'], $name, (int) $owner, $storeUrl, true);
            } catch (Throwable) {
            }
            throw $error;
        }
        return ['state' => 'pending', 'mode' => 'token',
            'url' => 'https://t.me/' . $username . '?start=' . substr($command, strlen('/start '))];
    }

    private static function suspendLocked(PDO $db, string $owner, array $data, ?callable $telegram = null): array
    {
        self::assertOwner($db, $owner);
        if (array_diff(array_keys($data), ['operation'])) throw new DomainException('Unexpected seller bot fields.');
        $call = $telegram ?? [self::class, 'telegram'];
        $channels = CheckoutChannels::parse(CheckoutChannelStore::config($db));
        [$name, $config, $stored] = self::ownedChannel($db, $owner, $channels);
        if ($name === null || $config === null) throw new DomainException('No connected shop bot found.');
        if (SellerBotRegistry::status($db, $name, $config) !== 'active') {
            throw new DomainException('Only an active bot can be suspended.');
        }
        $call($config['botToken'], 'setWebhook', ['url' => '']);
        try {
            if (!SellerBotRegistry::suspend($db, $name, $config, 'owner:' . $owner)) {
                throw new DomainException('Bot state changed before suspension.');
            }
            self::persistState($db, $name, $config, $stored, 'suspended');
        } catch (Throwable $error) {
            try {
                self::configureBot($call, $db, $config['botToken'], $config['webhookSecret'], $name, (int) $owner, self::storeUrl($name));
            } catch (Throwable) {
            }
            throw $error;
        }
        return ['state' => 'suspended', 'mode' => 'token'];
    }

    private static function restoreLocked(PDO $db, string $owner, array $data, ?callable $telegram = null): array
    {
        self::assertOwner($db, $owner);
        if (array_diff(array_keys($data), ['operation'])) throw new DomainException('Unexpected seller bot fields.');
        $call = $telegram ?? [self::class, 'telegram'];
        $channels = CheckoutChannels::parse(CheckoutChannelStore::config($db));
        [$name, $config, $stored] = self::ownedChannel($db, $owner, $channels);
        if ($name === null || $config === null) throw new DomainException('No connected shop bot found.');
        if (SellerBotRegistry::status($db, $name, $config) !== 'suspended') {
            throw new DomainException('Only a suspended bot can be restored.');
        }
        if (!SellerBotRegistry::restore($db, $name, $config, 'owner:' . $owner)) {
            throw new DomainException('Bot state changed before restore.');
        }
        Routes::openChannel($db, $name);
        try {
            self::configureBot($call, $db, $config['botToken'], $config['webhookSecret'], $name, (int) $owner,
                self::storeUrl($name), true);
            self::persistState($db, $name, $config, $stored, 'active');
            Routes::openChannel($db, $name);
        } catch (Throwable $error) {
            Routes::closeChannel($db, $name);
            try {
                SellerBotRegistry::suspend($db, $name, $config, 'owner:' . $owner);
            } catch (Throwable) {
            }
            throw $error;
        }
        return self::activeView($name, $config);
    }

    private static function disconnectLocked(PDO $db, string $owner, array $data, ?callable $telegram = null): array
    {
        self::assertOwner($db, $owner);
        if (array_diff(array_keys($data), ['operation'])) throw new DomainException('Unexpected seller bot fields.');
        $call = $telegram ?? [self::class, 'telegram'];
        $channels = CheckoutChannels::parse(CheckoutChannelStore::config($db));
        [$name, $config, $stored] = self::ownedChannel($db, $owner, $channels);
        if ($name === null || $config === null) throw new DomainException('No connected shop bot found.');
        $call($config['botToken'], 'setWebhook', ['url' => '']);
        $status = SellerBotRegistry::status($db, $name, $config);
        if (in_array($status, ['active', 'suspended'], true)) {
            if (!SellerBotRegistry::revoke($db, $name, $config, 'owner:' . $owner)) {
                throw new DomainException('Bot state changed before disconnect.');
            }
        }
        self::persistState($db, $name, $config, $stored, 'revoked');
        $previous = CheckoutChannelStore::find($db, $name);
        $title = $previous['payload']['brand']['name'] ?? 'فروشگاه من';
        return ['state' => 'ready', 'mode' => 'token', 'suggestion' => $title];
    }

    public static function connect(PDO $db, string $owner, array $data, ?callable $telegram = null): array
    {
        return self::locked($db, $owner, static fn () => self::connectLocked($db, $owner, $data, $telegram));
    }

    public static function rotate(PDO $db, string $owner, array $data, ?callable $telegram = null): array
    {
        return self::locked($db, $owner, static fn () => self::rotateLocked($db, $owner, $data, $telegram));
    }

    public static function suspend(PDO $db, string $owner, array $data, ?callable $telegram = null): array
    {
        return self::locked($db, $owner, static fn () => self::suspendLocked($db, $owner, $data, $telegram));
    }

    public static function restore(PDO $db, string $owner, array $data, ?callable $telegram = null): array
    {
        return self::locked($db, $owner, static fn () => self::restoreLocked($db, $owner, $data, $telegram));
    }

    public static function disconnect(PDO $db, string $owner, array $data, ?callable $telegram = null): array
    {
        return self::locked($db, $owner, static fn () => self::disconnectLocked($db, $owner, $data, $telegram));
    }

    private static function locked(PDO $db, string $owner, callable $operation): array
    {
        $key = 'yasb.sellerbot.' . sha1($owner);
        $lock = $db->prepare('SELECT GET_LOCK(?, 5)');
        $lock->execute([$key]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new DomainException('Another seller bot change is in progress.');
        }
        try {
            return $operation();
        } finally {
            try {
                $release = $db->prepare('SELECT RELEASE_LOCK(?)');
                $release->execute([$key]);
            } catch (Throwable) {
            }
        }
    }

    private static function persistState(PDO $db, string $name, array $config, ?array $stored, string $state): void
    {
        try {
            if ($stored !== null) {
                CheckoutChannelStore::markState($db, $name, $state, (int) $stored['row']['revision']);
            } else {
                CheckoutChannelStore::save($db, $name, $config, $state, null);
            }
        } catch (Throwable) {
            // The registry state is already authoritative; keep the action result on storage drift.
        }
    }

    private static function activeView(string $name, array $channel): array
    {
        $username = explode('/', (string) ($channel['identityApp'] ?? ''))[0];
        $url = preg_match('/\A[A-Za-z][A-Za-z0-9_]{3,31}\z/', $username) === 1 ? 'https://t.me/' . $username : '';
        return ['state' => 'active', 'mode' => 'token', 'url' => $url, 'manage' => $url . '?start=manage'];
    }

    private static function ensureWebhook(callable $call, PDO $db, string $token, string $secret, string $channel, int $owner): void
    {
        self::configureBot($call, $db, $token, $secret, $channel, $owner, self::storeUrl($channel), true);
    }

    private static function configureBot(callable $call, PDO $db, string $token, string $secret, string $channel, int $owner,
        string $storeUrl, bool $allowSame = false): void
    {
        $webhookUrl = self::webhookUrl($channel, $db);
        $info = $call($token, 'getWebhookInfo', []);
        if (!is_array($info)) throw new DomainException('Telegram webhook state is unavailable.');
        $current = (string) ($info['url'] ?? '');
        if ($current !== '' && $current !== $webhookUrl) {
            throw new DomainException('This bot already has another webhook.');
        }
        $webhookTouched = false;
        $menuTouched = false;
        try {
            $webhookTouched = true;
            if ($call($token, 'setWebhook', ['url' => $webhookUrl, 'secret_token' => $secret,
                'allowed_updates' => self::WEBHOOK_ALLOWED]) !== true) {
                throw new DomainException('Telegram did not register the bot webhook.');
            }
            $verified = $call($token, 'getWebhookInfo', []);
            if (!is_array($verified) || ($verified['url'] ?? null) !== $webhookUrl) {
                throw new DomainException('The bot webhook did not match the storefront endpoint.');
            }
            $menu = ['type' => 'web_app', 'text' => self::MENU_TEXT, 'web_app' => ['url' => $storeUrl]];
            $menuTouched = true;
            if ($call($token, 'setChatMenuButton', ['chat_id' => $owner, 'menu_button' => $menu]) !== true) {
                throw new DomainException('Telegram did not set the Mini App menu.');
            }
            $verifiedMenu = $call($token, 'getChatMenuButton', ['chat_id' => $owner]);
            if (!is_array($verifiedMenu) || ($verifiedMenu['type'] ?? null) !== 'web_app'
                || ($verifiedMenu['text'] ?? null) !== self::MENU_TEXT
                || ($verifiedMenu['web_app']['url'] ?? null) !== $storeUrl) {
                throw new DomainException('The Mini App menu did not match the shop.');
            }
        } catch (Throwable $error) {
            if ($menuTouched) {
                try {
                    $call($token, 'setChatMenuButton', ['chat_id' => $owner, 'menu_button' => ['type' => 'default']]);
                } catch (Throwable) {
                }
            }
            if ($webhookTouched && !$allowSame) {
                try {
                    $call($token, 'setWebhook', ['url' => '']);
                } catch (Throwable) {
                }
            }
            throw $error instanceof DomainException ? $error : new DomainException('Could not configure the seller bot connection.');
        }
    }

    private static function rollbackDynamic(PDO $db, string $channel, ?array $previous, int $newRevision): void
    {
        try {
            if ($previous !== null) {
                CheckoutChannelStore::save($db, $channel, $previous['payload'], (string) $previous['row']['state'],
                    $newRevision);
            } else {
                CheckoutChannelStore::delete($db, $channel, $newRevision);
            }
            Routes::syncChannel($db, $channel);
        } catch (Throwable) {
        }
    }

    private static function buildChannelConfig(PDO $db, array $channels, string $target, int $sellerId,
        string $owner, string $username, string $title, string $token, string $secret): array
    {
        $existing = $channels[$target] ?? null;
        if (is_array($existing)) {
            $config = $existing;
            unset($config['manualCardOnly']);
        } else {
            $primary = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
            $template = $channels[$primary] ?? (reset($channels) ?: null);
            if (!is_array($template)) throw new DomainException('A storefront catalog is required before connecting a bot.');
            $user = $db->prepare('SELECT agent FROM user WHERE id=?');
            $user->execute([$owner]);
            $agent = (string) $user->fetchColumn();
            $offers = [];
            foreach ((array) ($template['offers'] ?? []) as $key => $offer) {
                if (!is_array($offer) || !is_string($key)) continue;
                $prices = is_array($offer['agentPrices'][$agent] ?? null)
                    ? array_replace($offer, $offer['agentPrices'][$agent]) : $offer;
                $offers[$key] = $prices;
            }
            if ($offers === []) throw new DomainException('No storefront offers are configured.');
            $config = [
                'sellerId' => $sellerId,
                'registrationOwner' => (int) $owner,
                'identityApp' => $username,
                'agentSetup' => true,
                'offers' => $offers,
            ];
        }
        $config['botToken'] = $token;
        $config['webhookSecret'] = $secret;
        $config['registrationOwner'] = (int) $owner;
        $config['agentSetup'] = true;
        $config['identityApp'] = $username;
        $config['sellerId'] = $sellerId;
        $config['brand'] = ['name' => $title, 'mark' => mb_substr($title, 0, 1), 'accent' => '#155e75'];
        unset($config['webOnly'], $config['managedOwner'], $config['publicationSource'], $config['forappKey'],
            $config['forappAccount'], $config['paymentSigningKey'], $config['paymentInstructions'], $config['customerWallet']);
        return $config;
    }

    private static function ownedChannel(PDO $db, string $owner, array $channels): array
    {
        $row = self::ownerRow($db, $owner);
        if ($row !== null && isset($channels[$row['channel']])
            && CheckoutChannels::directSupport($channels[$row['channel']])) {
            $name = (string) $row['channel'];
            return [$name, $channels[$name], CheckoutChannelStore::find($db, $name)];
        }
        $matches = [];
        foreach ($channels as $name => $channel) {
            if (CheckoutChannels::directSupport($channel)
                && (int) ($channel['registrationOwner'] ?? 0) === (int) $owner) {
                $matches[$name] = $channel;
            }
        }
        if (count($matches) !== 1) return [null, null, null];
        $name = (string) array_key_first($matches);
        return [$name, $matches[$name], CheckoutChannelStore::find($db, $name)];
    }

    private static function ownerRow(PDO $db, string $owner): ?array
    {
        try {
            $query = $db->prepare('SELECT channel,state,revision FROM checkout_dynamic_channel WHERE owner_id=?
                ORDER BY updated_at DESC LIMIT 1');
            $query->execute([(int) $owner]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function assertNoDynamicDuplicate(PDO $db, string $channel, int $botId, string $tokenHash): void
    {
        try {
            $query = $db->prepare('SELECT channel FROM checkout_dynamic_channel
                WHERE (bot_id=? OR token_hash=?) AND channel<>? LIMIT 1');
            $query->execute([$botId, $tokenHash, $channel]);
            if ($query->fetchColumn() !== false) {
                throw new DomainException('This bot token is already connected to another shop.');
            }
        } catch (DomainException $error) {
            throw $error;
        } catch (Throwable) {
        }
    }

    private static function assertOwner(PDO $db, string $owner): void
    {
        if (!self::eligibleOwner($db, $owner)) {
            throw new DomainException('Only an eligible seller owner may connect a shop bot.');
        }
    }

    private static function eligibleOwner(PDO $db, string $owner): bool
    {
        if (!preg_match('/\A[1-9][0-9]{0,15}\z/', $owner)) return false;
        try {
            $query = $db->prepare('SELECT agent,expire,User_Status FROM user WHERE id=?');
            $query->execute([$owner]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            return is_array($row) && in_array($row['agent'] ?? '', ['n', 'n2'], true)
                && strtolower((string) ($row['User_Status'] ?? '')) !== 'block'
                && ($row['expire'] === null || $row['expire'] === '' || (int) $row['expire'] > time());
        } catch (Throwable) {
            return false;
        }
    }

    private static function validateTokenFormat(string $token): string
    {
        $token = trim($token);
        if (!preg_match('/\A([1-9][0-9]{0,15}):[A-Za-z0-9_-]{10,128}\z/', $token, $match)
            || (int) $match[1] > 9007199254740991) {
            throw new DomainException('Bot token format is invalid.');
        }
        return $token;
    }

    private static function webhookUrl(string $channel, ?PDO $db = null): string
    {
        if ($db !== null) {
            try {
                $routed = Routes::webhookUrl($db, $channel);
                if (is_string($routed) && self::httpsUrl($routed)) return $routed;
            } catch (Throwable) {
            }
        }
        $template = getenv('FAOXIMA_SELLER_BOT_WEBHOOK_URL', true);
        if (is_string($template) && trim($template) !== '') {
            $url = str_replace('{channel}', rawurlencode($channel), trim($template));
            if (!self::httpsUrl($url)) throw new DomainException('Seller bot webhook URL is invalid.');
            return $url;
        }
        $origin = getenv('FAOXIMA_SELLER_BOT_WEBHOOK_ORIGIN', true) ?: getenv('FAOXIMA_STOREFRONT_WEB_ORIGIN', true);
        if (!is_string($origin) || !self::originOnly($origin)) {
            $store = getenv('FAOXIMA_SELLER_MINIAPP_URL', true) ?: '';
            $parts = parse_url((string) $store);
            if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || !isset($parts['host'])) {
                throw new DomainException('Seller bot webhook origin is not configured.');
            }
            $origin = 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        }
        return rtrim($origin, '/') . '/api/seller-bot.php?channel=' . rawurlencode($channel);
    }

    private static function storeUrl(string $channel): string
    {
        $url = getenv('FAOXIMA_SELLER_MINIAPP_URL', true);
        if (!is_string($url) || !self::httpsUrl($url) || str_contains($url, '?')) {
            throw new DomainException('Seller Mini App URL is not configured.');
        }
        return CheckoutConversation::miniAppLink($url, $channel);
    }

    private static function httpsUrl(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? null) === 'https' && !empty($parts['host'])
            && !array_intersect(['user', 'pass', 'fragment'], array_keys($parts));
    }

    private static function originOnly(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? null) === 'https' && !empty($parts['host'])
            && !array_intersect(['user', 'pass', 'path', 'query', 'fragment'], array_keys($parts));
    }

    public static function telegram(string $token, string $method, array $fields): mixed
    {
        $origin = getenv('FAOXIMA_SELLER_BOT_FIXTURE_API', true) ?: 'https://api.telegram.org';
        if ($origin !== 'https://api.telegram.org'
            && !preg_match('~\Ahttp://127\.0\.0\.1:[1-9][0-9]{0,4}\z~', (string) $origin)) {
            throw new DomainException('Telegram client endpoint is invalid.');
        }
        $client = new CurlRequest($origin . '/bot' . $token . '/' . $method);
        $client->redactUrl();
        $client->requireTlsVerification();
        $client->setTimeout(8);
        $client->setHeaders(['Content-Type: application/json']);
        try {
            $result = $client->post(json_encode((object) $fields, JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            throw new DomainException('Telegram bot request failed.');
        }
        $body = json_decode((string) ($result['body'] ?? ''), true);
        if (!is_array($body) || ($body['ok'] ?? null) !== true) {
            throw new DomainException('Telegram bot request failed.');
        }
        return $body['result'] ?? null;
    }
}
