<?php

declare(strict_types=1);

namespace Faoxima\Api\Endpoints;

use Faoxima\Api\Runtime\Response;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Telegram\Gateway\Notices;
use Faoxima\Telegram\Gateway\Protocol;
use JsonException;
use Throwable;

final class CheckoutGateway
{
    public static function run(string $peerConfig, string $channels, callable $connect): void
    {
        if (!in_array($_SERVER['HTTPS'] ?? '', ['1', 'on'], true) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $_GET !== []) {
            Response::forbidden();
        }
        $raw = file_get_contents('php://input', false, null, 0, 32769);
        if ($raw === false || strlen($raw) > 32768) {
            Response::fail(413, 'Gateway body is too large');
        }
        try {
            $envelope = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
            $packet = is_array($envelope) ? Protocol::open(Protocol::peers($peerConfig), $envelope) : null;
            if ($packet === null) {
                Response::unauthorized('Invalid gateway request');
            }
            $channel = $packet['channel'];
            $registration = CheckoutChannels::parse($channels)[$channel] ?? null;
            if ($registration === null) {
                Response::notFound();
            }
            $data = $packet['data'];
            if ($packet['kind'] === 'checkout') {
                self::checkout($channels, $connect, $channel, $data);
                return;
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
                return;
            }

            $id = $data['id'] ?? null;
            if (!is_string($id) || !preg_match('/\A(?:[0-9a-f]{32}|start:[1-9][0-9]{0,18})\z/', $id)) {
                Response::badRequest('Invalid notice reference');
            }
            if ($packet['kind'] === 'notice-claim' && count($data) === 1) {
                $notice = Notices::claim($connect(), $channel, $seller, $id);
                if ($notice === null) {
                    Response::fail(409, 'Notice cannot be claimed');
                }
                Response::ok($notice);
                return;
            }
            $grant = $data['claim'] ?? null;
            $outcome = $data['outcome'] ?? null;
            if ($packet['kind'] !== 'notice-ack' || count($data) !== 3 || !is_string($grant)
                || !preg_match('/\A[0-9a-f]{32}\z/', $grant) || !in_array($outcome, ['sent', 'review'], true)) {
                Response::badRequest('Invalid gateway operation');
            }
            if (!Notices::ack($connect(), $channel, $seller, $id, $grant, $outcome)) {
                Response::fail(409, 'Notice outcome cannot be recorded');
            }
            Response::ok();
        } catch (JsonException) {
            Response::badRequest('Invalid gateway JSON');
        } catch (Throwable $error) {
            error_log('[checkout-gateway] ' . $error::class);
            Response::fail(503, 'Gateway core unavailable');
        }
    }

    private static function checkout(string $channels, callable $connect, string $channel, array $data): void
    {
        $method = $data['method'] ?? null;
        $selector = $data['selector'] ?? null;
        $proof = $data['proof'] ?? null;
        if (!is_string($proof) || $proof === '' || strlen($proof) > 8192 || !is_array($selector)) {
            Response::badRequest('Invalid checkout envelope');
        }
        $body = null;
        if ($method === 'POST' && $selector === [] && count($data) === 4 && is_array($data['body'] ?? null)) {
            $body = json_encode($data['body'], JSON_THROW_ON_ERROR);
            if (strlen($body) > 2048) {
                Response::fail(413, 'Checkout body is too large');
            }
        } elseif ($method !== 'GET' || count($data) !== 3 || count($selector) !== 1
            || !(is_string($selector['invoiceId'] ?? null) || in_array($selector['view'] ?? null, ['brand', 'offers', 'loyalty'], true))) {
            Response::badRequest('Invalid checkout operation');
        }
        // Only this authenticated adapter may supply an internal body and a notification channel.
        $_GET = ['channel' => $channel] + $selector;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['HTTP_X_TELEGRAM_INIT_DATA'] = $proof;
        $_SERVER['HTTP_X_YASB_CHECKOUT_VERSION'] = '1';
        CheckoutDraft::run($channels, $connect, gatewayBody: $body, gatewayChannel: $channel);
    }
}
