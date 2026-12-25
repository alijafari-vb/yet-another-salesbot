<?php

declare(strict_types=1);

namespace Faoxima\Api\Endpoints;

use Faoxima\Api\Runtime\Response;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Telegram\Gateway\AgentNotices;
use Faoxima\Telegram\Gateway\Notices;
use Faoxima\Telegram\Gateway\Protocol;
use Faoxima\Telegram\Gateway\Routes;
use Faoxima\Telegram\Gateway\TelegramUpdate;
use JsonException;
use Throwable;

final class CheckoutGateway
{
    public static function run(string $peerConfig, string $channels, callable $connect): ?array
    {
        if (!in_array($_SERVER['HTTPS'] ?? '', ['1', 'on'], true) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $_GET !== []) {
            Response::forbidden();
        }
        // The Telegram payload is a JSON string inside the packet and the envelope.
        $raw = file_get_contents('php://input', false, null, 0, 1500001);
        if ($raw === false || strlen($raw) > 1500000) {
            Response::fail(413, 'Gateway body is too large');
        }
        try {
            $envelope = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
            $peers = Protocol::peers($peerConfig);
            $channelAllowed = static function (string $name, string $channel, string $kind) use ($connect): bool {
                if (($kind === 'channel-registry' || $kind === 'route-status') && $channel === 'registry') return true;
                try {
                    return Routes::allowsChannel($connect(), $name, $channel);
                } catch (Throwable) {
                    return false;
                }
            };
            $packet = is_array($envelope) ? Protocol::open($peers, $envelope, $channelAllowed) : null;
            if ($packet === null) {
                Response::unauthorized('Invalid gateway request');
            }
            $peerName = (string) $envelope['peer'];
            $peerConfigValue = $peers[$peerName];
            $data = $packet['data'];
            if ($packet['kind'] === 'channel-registry') {
                $registry = Routes::channelRegistry($connect(), CheckoutChannels::parse($channels), $peerName,
                    $peerConfigValue, $data);
                if ($registry['mismatches'] !== []) {
                    Response::fail(409, 'Gateway capability mismatch', ['code' => 'capability_mismatch',
                        'mismatches' => $registry['mismatches']]);
                }
                Response::ok(['channels' => (object) $registry['channels']]);
                return null;
            }
            if ($packet['kind'] === 'route-status') {
                $capabilities = [];
                foreach (Routes::CAPABILITIES as $key) $capabilities[$key] = ($peerConfigValue[$key] ?? false) === true;
                Response::ok(['routes' => Routes::health($connect(), $peerName), 'peerCapabilities' => $capabilities]);
                return null;
            }
            $upload = $packet['kind'] === 'seller-receipt';
            if (!$upload && $packet['kind'] !== 'chat-receipt' && strlen($raw) > 270000) Response::fail(413, 'Gateway body is too large');
            $channel = $packet['channel'];
            $registration = CheckoutChannels::parse($channels)[$channel] ?? null;
            if (!isset($registration['botToken'])) {
                Response::notFound();
            }
            if (in_array($packet['kind'], ['receipt-check', 'chat-receipt'], true)) {
                $peer = $peers[$envelope['peer']];
                $allowed = self::testers($channel);
                $write = $packet['kind'] === 'chat-receipt';
                $directSeller = isset($registration['registrationOwner']) && CheckoutChannels::directSupport($registration);
                if (($channel !== 'seller' && !$directSeller)
                    || (($registration['chatReceipts'] ?? false) !== true && !$directSeller)
                    || ($peer['telegramUpdates'] ?? false) !== true || ($peer['sellerCards'] ?? false) !== true
                    || !in_array((string) ($registration['registrationOwner'] ?? ''), $allowed, true)
                    || !is_int($data['chatId'] ?? null) || !in_array((string) $data['chatId'], $allowed, true)
                    || ($data['botId'] ?? null) !== strstr($registration['botToken'], ':', true)) Response::notFound();
                if (count($data) !== ($write ? 5 : 4) || ($write && !is_string($data['photo'] ?? null))
                    || !is_int($data['updateId'] ?? null) || $data['updateId'] <= 0 || $data['updateId'] > 9007199254740991
                    || !is_string($data['invoice'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/', $data['invoice'])) {
                    Response::badRequest('Invalid receipt reference');
                }
                try {
                    $accepted = \Faoxima\Telegram\Runtime\ChatReceipt::accept($connect(), $registration, $data, $write, $channel);
                } catch (\DomainException) {
                    Response::fail(409, 'Receipt unavailable');
                }
                Response::ok([($write ? 'stored' : 'ready') => $accepted]);
            }
            if ($packet['kind'] === 'telegram-update') {
                $telegramChannel = in_array($channel, ['primary', 'seller'], true)
                    || (isset($registration['registrationOwner']) && CheckoutChannels::directSupport($registration));
                if (!$telegramChannel || ($peers[$envelope['peer']]['telegramUpdates'] ?? false) !== true
                    || !isset($registration['webhookSecret'])) {
                    Response::notFound();
                }
                $request = self::telegramUpdate($data, $channel, $registration['webhookSecret']);
                $sellerChannel = $channel === 'seller'
                    || (isset($registration['registrationOwner']) && CheckoutChannels::directSupport($registration));
                $request['sellerPlans'] = $sellerChannel && CheckoutChannels::directSupport($registration)
                    && ($peers[$envelope['peer']]['sellerPlans'] ?? false) === true
                    && in_array((string) $registration['registrationOwner'], self::testers($channel), true);
                $request['sellerCards'] = $sellerChannel && CheckoutChannels::directSupport($registration)
                    && ($peers[$envelope['peer']]['sellerCards'] ?? false) === true
                    && in_array((string) $registration['registrationOwner'], self::testers($channel), true);
                return $request;
            }
            if ($packet['kind'] === 'primary-miniapp') {
                if ($channel !== 'primary' || ($peers[$envelope['peer']]['primaryMiniApp'] ?? false) !== true) {
                    Response::notFound();
                }
                return self::primaryMiniApp($data);
            }
            if ($packet['kind'] === 'checkout' || $upload) {
                $peer = $peers[$envelope['peer']];
                $sellerChannel = $channel === 'seller'
                    || (isset($registration['registrationOwner']) && CheckoutChannels::directSupport($registration));
                $testers = $sellerChannel && CheckoutChannels::directSupport($registration)
                    ? self::testers($channel) : [];
                $assigned = $testers && in_array((string) $registration['registrationOwner'], $testers, true);
                $sellerSupport = $assigned && ($peer['sellerSupport'] ?? false) === true;
                $cardTesters = $assigned && ($peer['sellerCards'] ?? false) === true ? $testers : [];
                self::checkout($channels, $connect, $channel, $data, $sellerSupport, $cardTesters, $upload,
                    $assigned && ($peer['sellerPlans'] ?? false) === true);
                return null;
            }

            // A previously granted send can finish during disconnection. Its scoped
            // claim can record only the outcome, never authorize another send.
            if ($packet['kind'] !== 'notice-ack' && isset($registration['registrationOwner'])
                && !\Faoxima\Telegram\Runtime\SellerBotRegistry::active($connect(), $channel, $registration)) {
                Response::notFound();
            }
            $seller = $registration['sellerId'];
            if ($packet['kind'] === 'start') {
                $chatId = $data['chatId'] ?? null;
                $updateId = $data['updateId'] ?? null;
                if (!isset($registration['webhookSecret']) || !is_int($chatId) || $chatId <= 0 || $chatId > 9007199254740991
                    || !is_int($updateId) || $updateId <= 0 || count($data) !== 2) {
                    Response::badRequest('Invalid webhook update');
                }
                Notices::start($connect(), $channel, $seller, strstr($registration['botToken'], ':', true), $chatId, $updateId);
                Response::ok(['recorded' => true]);
                return null;
            }

            $id = $data['id'] ?? null;
            if (!is_string($id) || !preg_match('/\A(?:(?:(?:receipt|agent):)?[0-9a-f]{32}|start:[1-9][0-9]{0,18})\z/', $id)) {
                Response::badRequest('Invalid notice reference');
            }
            $agent = str_starts_with($id, 'agent:');
            if ($agent && !AgentNotices::enabled($channel, $peers[$envelope['peer']])) Response::notFound();
            if ($packet['kind'] === 'notice-claim' && count($data) === 1) {
                if ($agent) {
                    $notice = AgentNotices::claim($connect(), $id);
                } elseif (str_starts_with($id, 'receipt:')) {
                    $owner = $registration['registrationOwner'] ?? $registration['cardOwner'] ?? null;
                    if (!is_int($owner)) Response::notFound();
                    $notice = Notices::claimReceipt($connect(), $seller, $id, $owner);
                } else {
                    $notice = Notices::claim($connect(), $channel, $seller, $id);
                }
                if ($notice === null) {
                    Response::fail(409, 'Notice cannot be claimed');
                }
                Response::ok($notice);
                return null;
            }
            $grant = $data['claim'] ?? null;
            $outcome = $data['outcome'] ?? null;
            if ($packet['kind'] !== 'notice-ack' || count($data) !== 3 || !is_string($grant)
                || !preg_match('/\A[0-9a-f]{32}\z/', $grant) || !in_array($outcome, ['sent', 'review'], true)) {
                Response::badRequest('Invalid gateway operation');
            }
            $recorded = $agent ? AgentNotices::ack($connect(), $id, $grant, $outcome)
                : Notices::ack($connect(), $channel, $seller, $id, $grant, $outcome);
            if (!$recorded) {
                Response::fail(409, 'Notice outcome cannot be recorded');
            }
            Response::ok();
        } catch (JsonException) {
            Response::badRequest('Invalid gateway JSON');
        } catch (Throwable $error) {
            error_log('[checkout-gateway] ' . $error::class);
            Response::fail(503, 'Gateway core unavailable');
        }
        return null;
    }

    private static function testers(string $channel): array
    {
        $testers = json_decode(getenv('FAOXIMA_STAGING_TELEGRAM_TESTERS', true) ?: 'null', true);
        $allowed = is_array($testers)
            ? ($testers[$channel] ?? ($channel !== 'primary' ? ($testers['seller'] ?? null) : null))
            : null;
        if (!is_array($allowed) || !array_is_list($allowed) || $allowed === []
            || array_filter($allowed, static fn ($id) => !is_string($id) || !preg_match('/\A[1-9][0-9]{0,15}\z/', $id)) !== []) {
            return [];
        }
        return $allowed;
    }

    private static function telegramUpdate(array $data, string $channel, string $secret): array
    {
        $allowed = self::testers($channel);
        if (!$allowed) Response::notFound();
        $raw = $data['update'] ?? null;
        if (count($data) !== 1 || !is_string($raw) || strlen($raw) > 65536) {
            Response::badRequest('Invalid Telegram update');
        }
        $update = json_decode($raw, true, 24, JSON_THROW_ON_ERROR);
        if (!is_array($update) || !is_int($update['update_id'] ?? null) || $update['update_id'] <= 0
            || $update['update_id'] > 9007199254740991) {
            Response::badRequest('Invalid Telegram update ID');
        }
        $sender = TelegramUpdate::privateSender($update, $channel === 'primary');
        if ($sender === null || !in_array((string) $sender, $allowed, true)) {
            Response::forbidden();
        }
        return ['channel' => $channel, 'update' => $update, 'secret' => $secret];
    }

    private static function primaryMiniApp(array $data): array
    {
        $allowed = json_decode(getenv('FAOXIMA_STAGING_PRIMARY_MINIAPP_TESTERS', true) ?: 'null', true);
        if (!is_array($allowed) || !array_is_list($allowed) || $allowed === []
            || array_filter($allowed, static fn ($id) => !is_string($id) || !preg_match('/\A[1-9][0-9]{0,15}\z/', $id)) !== []) {
            Response::notFound();
        }

        $method = $data['method'] ?? null;
        $payload = $data['payload'] ?? null;
        $token = $data['token'] ?? null;
        if (count($data) !== 3 || !is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/', $token)
            || !is_array($payload) || strlen(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > 4096) {
            Response::badRequest('Invalid Mini App request');
        }
        $action = $payload['actions'] ?? null;
        $expected = match ($action) {
            'agent_status' => 'GET',
            'agent_apply', 'agent_services' => 'POST',
            'countries', 'categories', 'time_ranges', 'services', 'custom_price', 'service_renew_options' => 'GET',
            'service_renew_preview', 'purchase', 'service_renew_confirm' => 'POST',
            default => null,
        };
        if ($expected === null || $method !== $expected) {
            Response::notFound();
        }
        if ($method === 'GET' && array_filter($payload, static fn ($value) => !is_string($value)) !== []) {
            Response::badRequest('Invalid Mini App query');
        }
        $operation = $payload['operation_id'] ?? null;
        if (in_array($action, ['purchase', 'service_renew_confirm'], true)
            && (!is_string($operation) || !preg_match('/\A[A-Za-z0-9_-]{16,64}\z/', $operation))) {
            Response::badRequest('A checkout operation ID is required');
        }
        return ['method' => $method, 'payload' => $payload, 'token' => $token, 'allowed' => $allowed];
    }

    private static function checkout(string $channels, callable $connect, string $channel, array $data, bool $sellerSupport, array $cardTesters, bool $upload, bool $sellerPlans): void
    {
        $method = $data['method'] ?? null;
        $selector = $data['selector'] ?? null;
        $proof = $data['proof'] ?? null;
        if (!is_string($proof) || $proof === '' || strlen($proof) > 8192 || !is_array($selector)) {
            Response::badRequest('Invalid checkout envelope');
        }
        $body = null;
        $support = $selector === ['support' => 'direct'];
        if ($support && !$sellerSupport) Response::notFound();
        $workspace = $selector === ['workspace' => '1'];
        if ($workspace && !$cardTesters) Response::notFound();
        $card = count($selector) === 1 && isset($selector['card']);
        if ($upload !== ($selector === ['card' => 'upload'])) Response::badRequest('Invalid receipt route');
        if ($card) {
            if (!$cardTesters) Response::notFound();
            $keys = match ($selector['card']) {
                'register', 'rotate' => ['card', 'holder'], 'inbox' => [], 'upload' => ['invoice', 'photo'],
                'photo', 'reject' => ['receipt'], 'approve' => ['receipt', 'amount', 'tracking'],
                default => null,
            };
            $fields = $data['body'] ?? null;
            if ($keys === null || !is_array($fields) || count($fields) !== count($keys)
                || array_diff($keys, array_keys($fields)) || array_filter($fields, static fn ($value) => !is_string($value))) {
                Response::badRequest('Invalid receipt fields');
            }
        }
        if ($method === 'POST' && ($selector === [] || $support || $card || $workspace) && count($data) === 4 && is_array($data['body'] ?? null)) {
            $body = json_encode($data['body'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if (strlen($body) > ($upload ? 1450000 : 2048)) {
                Response::fail(413, 'Checkout body is too large');
            }
        } elseif ($method !== 'GET' || count($data) !== 3 || count($selector) !== 1
            || !(is_string($selector['invoiceId'] ?? null) || in_array($selector['view'] ?? null, ['brand', 'offers', 'loyalty', 'guide'], true))) {
            Response::badRequest('Invalid checkout operation');
        }
        // Only this authenticated adapter may supply an internal body and a notification channel.
        $_GET = ['channel' => $channel] + $selector;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['HTTP_X_TELEGRAM_INIT_DATA'] = $proof;
        $_SERVER['HTTP_X_YASB_CHECKOUT_VERSION'] = '1';
        CheckoutDraft::run($channels, $connect, gatewayBody: $body, gatewayChannel: $channel, gatewaySupport: $sellerSupport, gatewayPlans: $sellerPlans, gatewayCardTesters: $cardTesters);
    }
}
