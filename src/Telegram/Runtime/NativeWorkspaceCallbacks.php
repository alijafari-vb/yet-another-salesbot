<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use DomainException;
use Faoxima\Api\Runtime\BankFundingWorkspace;
use Faoxima\Api\Runtime\SellerCreditWorkspace;
use Faoxima\Orders\Checkout\BankFunding;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Bootstrap\User;
use Faoxima\Telegram\Keyboard\NativeWorkspace;
use PDO;

/** Server-side tokens, role checks and real destination data for NativeWorkspace v3 buttons. */
final class NativeWorkspaceCallbacks
{
    private const ROUTES = [
        'mainBot/agencyFund', 'mainBot/fundStatus', 'ownerBot/agencyFund', 'ownerBot/fundStatus',
        'ownerBot/creditHub', 'ownerBot/chat', 'ownerBot/payg', 'sellerBot/chat',
    ];
    private const AGENCY_ROUTES = ['mainBot/agencyFund', 'ownerBot/agencyFund'];
    private const CHARGE_PRESETS = [50_000, 100_000, 500_000];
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
            action VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
            payload VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
            KEY idx_workspace_callback_expiry (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }

    public static function issue(PDO $db, string $channelName, array $channel, int $actor, string $route,
        ?string $action = null, array $payload = []): string
    {
        return 'v3:' . self::issueRaw($db, $channelName, $channel, $actor, $route, $action, $payload);
    }

    public static function issueRaw(PDO $db, string $channelName, array $channel, int $actor, string $route,
        ?string $action = null, array $payload = []): string
    {
        if (!in_array($route, self::ROUTES, true)) throw new DomainException('Unknown workspace destination');
        if (!self::allowed($channel, $actor, $route)) {
            throw new DomainException('Destination is not allowed for this actor');
        }
        if ($action !== null && !preg_match('/\A[a-z][A-Za-z0-9_.:-]{0,31}\z/', $action)) {
            throw new DomainException('Unknown workspace action');
        }
        $encoded = $payload === [] ? null : json_encode($payload, JSON_THROW_ON_ERROR);
        if ($encoded !== null && strlen($encoded) > 255) throw new DomainException('Workspace action payload is too large');
        $tenant = isset($channel['sellerId']) ? (int) $channel['sellerId'] : 0;
        if ($tenant <= 0) throw new DomainException('Unknown workspace shop');
        $token = bin2hex(random_bytes(16));
        $db->prepare('INSERT INTO workspace_callback_token
            (token_hash,route,actor_id,channel,tenant_id,expires_at,action,payload) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([hash('sha256', $token, true), $route, $actor, $channelName, $tenant, time() + self::TTL,
                $action, $encoded]);
        return $token;
    }

    /** @return array{route:string,action:?string,payload:array}|null */
    public static function consume(
        PDO $db,
        string $channelName,
        array $channel,
        int $actor,
        string $callbackData
    ): ?array {
        if (!preg_match('/\Av3:([a-f0-9]{32})\z/', $callbackData, $match)) return null;
        $hash = hash('sha256', $match[1], true);
        return Store::tx($db, static function () use ($db, $channelName, $channel, $actor, $hash): ?array {
            $now = time();
            $read = $db->prepare('SELECT route,actor_id,channel,tenant_id,expires_at,consumed_at,action,payload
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
            $payload = [];
            if ($row['payload'] !== null && $row['payload'] !== '') {
                $decoded = json_decode((string) $row['payload'], true);
                if (!is_array($decoded)) return null;
                $payload = $decoded;
            }
            $action = $row['action'] !== null ? (string) $row['action'] : null;
            $db->prepare('UPDATE workspace_callback_token SET consumed_at=? WHERE token_hash=?')
                ->execute([$now, $hash]);
            return ['route' => (string) $row['route'], 'action' => $action, 'payload' => $payload];
        });
    }

    /** Real destination payload: scoped workspace data plus freshly issued operational buttons. */
    public static function response(
        PDO $db,
        string $channelName,
        array $channels,
        array $channel,
        int $actor,
        string $route,
        ?string $action = null,
        array $payload = []
    ): array {
        if (!in_array($route, self::ROUTES, true)) throw new DomainException('Unknown workspace destination');
        if (!self::allowed($channel, $actor, $route)) throw new DomainException('Destination is not allowed for this actor');
        if ($route === 'ownerBot/chat' || $route === 'sellerBot/chat') {
            $link = (string) (getenv('FAOXIMA_SELLER_MINIAPP_URL') ?: '/app/seller.php?channel=' . rawurlencode($channelName));
            if (!str_contains($link, 'channel=')) $link .= (str_contains($link, '?') ? '&' : '?') . 'channel=' . rawurlencode($channelName);
            $brand = \Faoxima\Telegram\Runtime\AgentShop::brand($db, $channel, ['name' => 'فروشگاه']);
            [$text, $buttons] = SellerChatMenu::render($db, $channels, $channelName, $channel, $brand['name'], $link, $actor, 'menu');
            return ['text' => $text, 'parse_mode' => 'HTML',
                'link_preview_options' => ['is_disabled' => true],
                'reply_markup' => ['inline_keyboard' => $buttons]];
        }
        if (in_array($route, self::AGENCY_ROUTES, true) && is_string($action)
            && str_starts_with($action, 'charge.')) {
            return self::chargeResponse($db, $channelName, $channels, $channel, $actor, $route, $action, $payload);
        }
        return self::destinationPage($db, $channelName, $channels, $channel, $actor, $route);
    }

    /** Legacy main-bot webhook entry using the real environment and the same admin list as User::handle(). */
    public static function handleLegacyWebhook(PDO $db, array $update, ?callable $sender = null): bool
    {
        $raw = (string) \Faoxima\Orders\Checkout\CheckoutChannelStore::config($db);
        if ($raw === '') return false;
        $name = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
        $channels = CheckoutChannels::parse($raw);
        return self::handleLegacyUpdate($db, $channels, $name, $update, $sender);
    }

    /** Legacy main-bot callback entry: menu commands issue v3 tokens and callback queries consume them. */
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
        if ($ownerId === null || $ownerId <= 0) {
            foreach (User::adminIds() as $adminId) {
                if ((int) $adminId > 0) {
                    $ownerId = (int) $adminId;
                    break;
                }
            }
        }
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
            $native = self::consume($db, $channelName, $channel, $actor, $callback['data']);
            if ($native === null) {
                $payload = ['chat_id' => $chatId, 'text' => 'این دکمه معتبر یا مجاز نیست.',
                    'link_preview_options' => ['is_disabled' => true]];
            } else {
                $payload = self::response($db, $channelName, $channels, $channel, $actor,
                    $native['route'], $native['action'], $native['payload']);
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

    private static function destinationPage(
        PDO $db,
        string $channelName,
        array $channels,
        array $channel,
        int $actor,
        string $route,
        array $extraLines = []
    ): array {
        $definition = NativeWorkspace::definition($route);
        $lines = self::dataLines($db, $channelName, $channels, $channel, $actor, $route);
        foreach ($extraLines as $line) $lines[] = $line;
        $actions = [];
        foreach (array_keys($definition['actions']) as $key) {
            $target = self::targetFor($route, $key);
            [$tokenAction, $tokenPayload] = self::initialAction($route, $key);
            $raw = self::issueRaw($db, $channelName, $channel, $actor, $target, $tokenAction, $tokenPayload);
            $actions[$key] = $key === 'wcMethod' ? ['method' => 'manual', 'token' => $raw] : $raw;
        }
        return NativeWorkspace::message($route, ['facts' => [], 'lines' => $lines, 'actions' => $actions]);
    }

    /** @return array{0:?string,1:array} */
    private static function initialAction(string $route, string $key): array
    {
        if (in_array($route, self::AGENCY_ROUTES, true)) {
            if ($key === 'wcAmount') return ['charge.amount', []];
            if ($key === 'wcMethod') return ['charge.method', []];
            if ($key === 'wcCreate') return ['charge.review', []];
        }
        return [$key, []];
    }

    private static function chargeResponse(
        PDO $db,
        string $channelName,
        array $channels,
        array $channel,
        int $actor,
        string $route,
        string $action,
        array $payload
    ): array {
        $base = self::dataLines($db, $channelName, $channels, $channel, $actor, $route);
        $amount = isset($payload['amount']) && is_int($payload['amount']) && $payload['amount'] > 0
            ? $payload['amount'] : null;
        $method = ($payload['method'] ?? null) === 'manual' ? 'manual' : null;
        try {
            $destination = self::chargeDestination($channels);
            switch ($action) {
                case 'charge.amount':
                    return self::amountStep($db, $channelName, $channel, $actor, $route, $base, $destination, $method);
                case 'charge.setAmount':
                    if ($amount === null) {
                        return self::amountStep($db, $channelName, $channel, $actor, $route, $base, $destination, $method);
                    }
                    if ($method === null) {
                        return self::methodStep($db, $channelName, $channel, $actor, $route, $base, $destination, $amount, null);
                    }
                    return self::reviewReadyStep($db, $channelName, $channel, $actor, $route, $base, $destination, $amount, $method);
                case 'charge.method':
                    return self::methodStep($db, $channelName, $channel, $actor, $route, $base, $destination, $amount, $method);
                case 'charge.setMethod':
                    if ($method === null) {
                        return self::methodStep($db, $channelName, $channel, $actor, $route, $base, $destination, $amount, null);
                    }
                    if ($amount === null) {
                        return self::amountStep($db, $channelName, $channel, $actor, $route, $base, $destination, $method,
                            'روش پرداخت انتخاب شد؛ حالا مبلغ شارژ را انتخاب کنید.');
                    }
                    return self::reviewReadyStep($db, $channelName, $channel, $actor, $route, $base, $destination, $amount, $method);
                case 'charge.review':
                    if ($amount === null) {
                        return self::amountStep($db, $channelName, $channel, $actor, $route, $base, $destination, $method,
                            'برای بازبینی شارژ ابتدا مبلغ را انتخاب کنید.');
                    }
                    if ($method === null) {
                        return self::methodStep($db, $channelName, $channel, $actor, $route, $base, $destination, $amount, null,
                            'برای بازبینی شارژ ابتدا روش پرداخت را انتخاب کنید.');
                    }
                    return self::fundingReviewStep($db, $channelName, $channels, $channel, $actor, $route,
                        $base, $destination, $amount, $method);
                case 'charge.confirm':
                    return self::fundingCommitStep($db, $channelName, $channels, $channel, $actor, $route,
                        $base, $destination, $payload);
            }
        } catch (DomainException) {
            return self::destinationPage($db, $channelName, $channels, $channel, $actor, $route, [
                'شارژ در این مرحله ممکن نیست؛ درخواست فعال، مبلغ نامعتبر یا مهلت تمام‌شده است.',
            ]);
        }
        return self::destinationPage($db, $channelName, $channels, $channel, $actor, $route);
    }

    private static function amountStep(
        PDO $db,
        string $channelName,
        array $channel,
        int $actor,
        string $route,
        array $base,
        array $destination,
        ?string $method,
        ?string $notice = null
    ): array {
        $lines = $base;
        if ($notice !== null) $lines[] = $notice;
        $lines[] = 'مرحلهٔ انتخاب مبلغ شارژ · یکی از مبالغ پیشنهادی را انتخاب کنید.';
        $presets = array_values(array_filter(self::CHARGE_PRESETS,
            static fn (int $amount): bool => $amount <= (int) $destination['maxToman']));
        if ($presets === []) $presets = [(int) $destination['maxToman']];
        $choices = [];
        foreach ($presets as $amount) {
            $payload = ['amount' => $amount];
            if ($method === 'manual') $payload['method'] = 'manual';
            $choices[] = ['label' => self::amount($amount) . ' تومان',
                'token' => self::issueRaw($db, $channelName, $channel, $actor, $route, 'charge.setAmount', $payload)];
        }
        return NativeWorkspace::message($route, ['facts' => [], 'lines' => $lines,
            'actions' => ['wcAmount' => $choices]]);
    }

    private static function methodStep(
        PDO $db,
        string $channelName,
        array $channel,
        int $actor,
        string $route,
        array $base,
        array $destination,
        ?int $amount,
        ?string $method,
        ?string $notice = null
    ): array {
        $lines = $base;
        if ($notice !== null) $lines[] = $notice;
        $lines[] = 'مرحلهٔ انتخاب روش پرداخت · کارت‌به‌کارت با تأیید دستی مرکز.';
        if ($amount !== null) $lines[] = 'مبلغ انتخاب‌شده · ' . self::amount($amount) . ' تومان';
        $payload = ['method' => 'manual'];
        if ($amount !== null) $payload['amount'] = $amount;
        $actions = [
            'wcAmount' => self::issueRaw($db, $channelName, $channel, $actor, $route, 'charge.amount',
                $method === 'manual' ? ['method' => 'manual'] : []),
            'wcMethod' => ['method' => 'manual',
                'token' => self::issueRaw($db, $channelName, $channel, $actor, $route, 'charge.setMethod', $payload)],
        ];
        return NativeWorkspace::message($route, ['facts' => [], 'lines' => $lines, 'actions' => $actions]);
    }

    private static function reviewReadyStep(
        PDO $db,
        string $channelName,
        array $channel,
        int $actor,
        string $route,
        array $base,
        array $destination,
        int $amount,
        string $method
    ): array {
        $lines = $base;
        $lines[] = 'مرحلهٔ بازبینی شارژ · مبلغ و روش را بررسی و «بازبینی شارژ» را بزنید.';
        $lines[] = 'مبلغ · ' . self::amount($amount) . ' تومان';
        $lines[] = 'روش پرداخت · کارت‌به‌کارت (تأیید دستی)';
        $lines[] = 'مقصد مرکزی · ' . $destination['holder'] . ' · کارت منتهی به ' . substr((string) $destination['card'], -4);
        $actions = [
            'wcAmount' => self::issueRaw($db, $channelName, $channel, $actor, $route, 'charge.amount',
                ['method' => $method]),
            'wcCreate' => self::issueRaw($db, $channelName, $channel, $actor, $route, 'charge.review',
                ['amount' => $amount, 'method' => $method]),
        ];
        return NativeWorkspace::message($route, ['facts' => [], 'lines' => $lines, 'actions' => $actions]);
    }

    private static function fundingReviewStep(
        PDO $db,
        string $channelName,
        array $channels,
        array $channel,
        int $actor,
        string $route,
        array $base,
        array $destination,
        int $amount,
        string $method
    ): array {
        $reference = self::newReference();
        if ($route === 'ownerBot/agencyFund') {
            $review = BankFundingWorkspace::handle($db, $channelName, $channels, (string) $actor, null, $actor, [
                'route' => BankFunding::AGENCY, 'funding' => true, 'phase' => 'review', 'context' => [],
                'reference' => $reference, 'intent' => 'wcCreate', 'slot' => 'n57',
                'values' => ['wAmount' => $amount, 'method' => $method],
            ]);
        } else {
            $review = self::mainBotFunding($db, $channel, $actor, $route, $destination,
                ['phase' => 'review', 'reference' => str_replace('-', '', $reference), 'amount' => $amount]);
        }
        if (!is_array($review) || !is_string($review['token'] ?? null)) {
            throw new DomainException('Funding review unavailable');
        }
        $lines = $base;
        $lines[] = 'این شارژ فقط پس از تأیید وصول بانکی مرکز اعمال می‌شود.';
        foreach ($review['summary'] ?? [] as $row) {
            if (is_array($row) && isset($row['label'], $row['value'])) {
                $lines[] = (string) $row['label'] . ' · ' . (string) $row['value'];
            }
        }
        $facts = [
            'total' => self::amount($amount) . ' تومان',
            'destination' => $destination['holder'] . ' · کارت منتهی به ' . substr((string) $destination['card'], -4),
            'method' => $method,
            'reference' => $reference,
        ];
        $actions = [
            'confirm' => self::issueRaw($db, $channelName, $channel, $actor, $route, 'charge.confirm',
                ['reference' => $reference, 'token' => $review['token']]),
            'cancel' => self::issueRaw($db, $channelName, $channel, $actor, $route),
        ];
        return NativeWorkspace::message($route, ['state' => 'confirm', 'facts' => $facts,
            'lines' => $lines, 'actions' => $actions]);
    }

    private static function fundingCommitStep(
        PDO $db,
        string $channelName,
        array $channels,
        array $channel,
        int $actor,
        string $route,
        array $base,
        array $destination,
        array $payload
    ): array {
        $reference = $payload['reference'] ?? null;
        $token = $payload['token'] ?? null;
        if (!is_string($reference) || !preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $reference)
            || !is_string($token) || !preg_match('/\A[a-f0-9]{32}\z/', $token)) {
            throw new DomainException('Invalid funding review');
        }
        if ($route === 'ownerBot/agencyFund') {
            $model = BankFundingWorkspace::handle($db, $channelName, $channels, (string) $actor, null, $actor, [
                'route' => BankFunding::AGENCY, 'funding' => true, 'phase' => 'commit', 'context' => [],
                'reference' => $reference, 'token' => $token,
            ]);
        } else {
            $model = self::mainBotFunding($db, $channel, $actor, $route, $destination,
                ['phase' => 'commit', 'reference' => str_replace('-', '', $reference), 'token' => $token]);
        }
        $funding = $model['funding'] ?? null;
        if (!is_array($funding)) throw new DomainException('Funding request unavailable');
        $text = self::amount((int) $funding['amountToman']) . ' تومان';
        $lines = $base;
        $lines[] = 'درخواست شارژ ثبت شد و در انتظار تأیید وصول بانکی مرکز است.';
        $lines[] = 'مبلغ · ' . $text;
        $lines[] = 'روش پرداخت · کارت‌به‌کارت (تأیید دستی)';
        $lines[] = 'مقصد مرکزی · ' . $destination['holder'];
        $lines[] = 'شمارهٔ کارت مقصد · ' . $destination['card'];
        $paymentLink = self::paymentLink($destination);
        if ($paymentLink !== null) $lines[] = 'پیوند پرداخت · ' . $paymentLink;
        $lines[] = 'تا تأیید وصول بانکی، اعتباری به حساب اضافه نمی‌شود.';
        $statusRoute = $route === 'mainBot/agencyFund' ? 'mainBot/fundStatus' : 'ownerBot/fundStatus';
        $actions = ['refresh' => self::issueRaw($db, $channelName, $channel, $actor, $statusRoute, 'refresh')];
        $facts = [
            'total' => $text,
            'destination' => $destination['holder'],
            'reference' => (string) $funding['id'],
        ];
        $message = NativeWorkspace::message($route, ['state' => 'pending', 'facts' => $facts,
            'lines' => $lines, 'actions' => $actions]);
        if ($paymentLink !== null) {
            $message['reply_markup']['inline_keyboard'][] = [['text' => 'پرداخت آنلاین', 'url' => $paymentLink]];
        }
        return $message;
    }

    private static function mainBotFunding(
        PDO $db,
        array $channel,
        int $actor,
        string $route,
        array $destination,
        array $input
    ): array {
        $tenant = isset($channel['sellerId']) ? (int) $channel['sellerId'] : 0;
        if ($tenant <= 0) throw new DomainException('Unknown shop');
        $credit = SellerCredit::statement($db, $tenant);
        if (!$credit || !$credit['reconciled'] || $credit['suspended']) {
            throw new DomainException('Shop credit unavailable');
        }
        $balance = (int) $credit['purchaseCapacityToman'];
        $maximum = PHP_INT_MAX - $balance;
        $beneficiary = (string) $tenant;
        $requester = (string) $actor;
        return Store::tx($db, static function () use ($db, $tenant, $beneficiary, $requester,
            $destination, $input, $balance, $maximum, $route): array {
            return BankFunding::workspace($db, $tenant, 'agency', $beneficiary, $requester, $destination,
                $input, $balance, $maximum, time(), $route);
        });
    }

    private static function chargeDestination(array $channels): array
    {
        $primary = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
        $channel = $channels[$primary] ?? [];
        $destination = BankFunding::destination($primary, $channel);
        if (!$destination) throw new DomainException('Funding destination unavailable');
        return $destination;
    }

    private static function paymentLink(array $destination): ?string
    {
        foreach (['paymentLink', 'paymentUrl'] as $key) {
            $value = $destination[$key] ?? null;
            if (!is_string($value)) continue;
            $value = trim($value);
            if ($value === '' || strlen($value) > 500) continue;
            $scheme = strtolower((string) (parse_url($value, PHP_URL_SCHEME) ?? ''));
            $host = (string) (parse_url($value, PHP_URL_HOST) ?? '');
            if ($scheme === 'https' && $host !== '') return $value;
        }
        return null;
    }

    private static function newReference(): string
    {
        $hex = bin2hex(random_bytes(16));
        $hex[12] = '4';
        $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }

    private static function amount(int $number): string
    {
        return strtr(number_format($number, 0, '', '٬'), [
            '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
            '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
        ]);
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
            $history = BankFunding::agencyHistory($db, $tenant, (string) $tenant);
            $lines = ['پیگیری شارژ نمایندگی'];
            if ($history) {
                $now = time();
                foreach (array_slice($history, 0, 3) as $entry) {
                    $lines[] = substr($entry['id'], -8) . ' · ' . number_format($entry['amountToman'])
                        . ' تومان · ' . self::mainBotFundingStatus($entry, $now);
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

    private static function mainBotFundingStatus(array $entry, int $now): string
    {
        $state = (string) ($entry['state'] ?? '');
        if ($state === 'paid') return 'تأییدشده';
        if ($state === 'review') return 'در انتظار تأیید درخواست';
        $amount = (int) ($entry['amountToman'] ?? 0);
        $received = max(0, (int) ($entry['receivedToman'] ?? 0));
        if ($received > 0 && $amount > 0 && $received < $amount) {
            return 'دریافت جزئی · ' . number_format($received) . ' تومان دریافت‌شده · '
                . number_format($amount - $received) . ' تومان مانده';
        }
        if ($received > 0 && $received >= $amount) return 'وصول کامل · در صف تأیید مرکز';
        if (!empty($entry['held'])) return 'وصول کامل · در صف بررسی مرکز';
        if ((int) ($entry['expiresAt'] ?? 0) <= $now) return 'مهلت گذشته';
        return 'در انتظار وصول بانکی';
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
