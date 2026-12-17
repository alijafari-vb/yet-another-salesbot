<?php

declare(strict_types=1);

namespace Faoxima\Api\Endpoints;

use Faoxima\Api\Runtime\Auth;
use Faoxima\Api\Runtime\Response;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

final class CheckoutDraft
{
    private const PURCHASE_KEY = 'getconfigafterpay|';

    public static function run(string $channelConfig, callable $connect): void
    {
        if (!in_array($_SERVER['HTTPS'] ?? '', ['on', '1'], true)) {
            Response::forbidden();
        }
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if ($method !== 'GET' && $method !== 'POST') {
            header('Allow: GET, POST');
            Response::methodNotAllowed('GET or POST');
        }

        try {
            $channels = self::registeredChannels($channelConfig);
            $name = $_GET['channel'] ?? null;
            if (!is_string($name) || !isset($channels[$name])) {
                Response::notFound();
            }
            $channel = $channels[$name];
            $sellerId = $channel['sellerId'];
            $customerId = self::authenticateCustomer($channel['botToken']);

            if ($method === 'GET') {
                if (array_key_exists('invoiceId', $_GET)) {
                    $invoiceId = $_GET['invoiceId'];
                    if (count($_GET) !== 2 || !is_string($invoiceId) || !preg_match('/\A[0-9a-f]{32}\z/', $invoiceId)) {
                        Response::badRequest('An invoice ID is required');
                    }
                    self::sendInvoice(CheckoutInvoices::find($connect(), $sellerId, $customerId, $invoiceId));
                    return;
                }
                $id = filter_var($_GET['draftId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (count($_GET) !== 2 || $id === false) {
                    Response::badRequest('A draft ID is required');
                }
                $draft = CheckoutDrafts::find($connect(), $sellerId, $customerId, $id);
                if ($draft === null) {
                    Response::notFound();
                }
            } else {
                $payload = self::postPayload();
                if (array_key_exists('draftId', $payload)) {
                    $draftId = $payload['draftId'];
                    if (count($payload) !== 1 || (!is_string($draftId) && !is_int($draftId))
                        || ($id = filter_var($draftId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) === false) {
                        Response::badRequest('Only a draft ID is accepted');
                    }
                    self::sendInvoice(CheckoutInvoices::issue($connect(), $sellerId, $customerId, $id, time()));
                    return;
                }
                [$reference, $offerName] = self::quoteRequest($payload);
                $offer = $channel['offers'][$offerName] ?? null;
                if ($offer === null) {
                    Response::notFound();
                }
                $draft = CheckoutDrafts::open($connect(), $sellerId, $customerId, $reference,
                    self::PURCHASE_KEY . $offer['target'], $offer['finalPrice'], time());
                if ($draft === null) {
                    Response::fail(409, 'Request reference already belongs to a different quote');
                }
            }

            Response::ok(['draftId' => (string) $draft['id'], 'finalPrice' => (int) $draft['final_price'],
                'expiresAt' => (int) $draft['expires_at']]);
        } catch (Throwable $error) {
            error_log('[checkout-draft] ' . $error::class . ' ' . $error->getCode());
            Response::fail(503, 'Checkout drafts unavailable');
        }
    }

    private static function sendInvoice(?array $invoice): void
    {
        if ($invoice === null) {
            Response::notFound();
        }
        $status = $invoice['state'];
        if ($status === 'awaiting_payment' && ($invoice['expired_at'] !== null || (int) $invoice['expires_at'] <= time())) {
            $status = 'expired';
        }
        Response::ok(['invoiceId' => $invoice['invoice_id'], 'status' => $status,
            'finalPrice' => (int) $invoice['final_price'], 'expiresAt' => (int) $invoice['expires_at']]);
    }

    private static function authenticateCustomer(string $botToken): string
    {
        $proof = $_SERVER['HTTP_X_TELEGRAM_INIT_DATA'] ?? '';
        try {
            $id = Auth::validateInitData($proof, $botToken)['id'];
        } catch (InvalidArgumentException | RuntimeException) {
            Response::unauthorized('Invalid Telegram session');
        }
        if (!is_int($id) || $id <= 0) {
            Response::unauthorized('Invalid Telegram customer');
        }
        return (string) $id;
    }

    private static function postPayload(): array
    {
        if (count($_GET) !== 1) {
            Response::badRequest('Unexpected query fields');
        }
        $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
        if ($contentType !== 'application/json') {
            Response::fail(415, 'Use application/json');
        }
        $raw = file_get_contents('php://input', false, null, 0, 2049);
        if ($raw === false || strlen($raw) > 2048) {
            Response::fail(413, 'Quote request too large');
        }
        try {
            $payload = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            Response::badRequest('Invalid JSON');
        }
        if (!is_array($payload)) {
            Response::badRequest('An object is required');
        }
        return $payload;
    }

    private static function quoteRequest(array $payload): array
    {
        $reference = $payload['requestReference'] ?? null;
        $offer = $payload['offer'] ?? null;
        if (count($payload) !== 2 || !is_string($reference) || $reference === ''
            || strlen($reference) > 128 || !is_string($offer) || $offer === '') {
            Response::badRequest('Only a request reference and offer are accepted');
        }
        return [$reference, $offer];
    }

    private static function registeredChannels(string $config): array
    {
        $channels = json_decode($config, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($channels) || $channels === []) {
            throw new InvalidArgumentException('Checkout channels must be registered');
        }
        $botIds = [];
        foreach ($channels as $name => $channel) {
            $sellerId = $channel['sellerId'] ?? null;
            $token = $channel['botToken'] ?? null;
            $offers = $channel['offers'] ?? null;
            if (!is_string($name) || !preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $name)
                || !is_int($sellerId) || $sellerId <= 0 || !is_string($token)
                || !preg_match('/\A([1-9][0-9]*):[A-Za-z0-9_-]+\z/', $token, $bot)
                || isset($botIds[$bot[1]]) || !is_array($offers) || $offers === []) {
                throw new InvalidArgumentException('Invalid checkout channel registration');
            }
            $botIds[$bot[1]] = true;
            foreach ($offers as $offer) {
                $target = $offer['target'] ?? null;
                $price = $offer['finalPrice'] ?? null;
                if (!is_string($target) || $target === '' || strlen(self::PURCHASE_KEY . $target) > 500
                    || !is_int($price) || $price <= 0) {
                    throw new InvalidArgumentException('Invalid checkout offer registration');
                }
            }
        }
        return $channels;
    }
}
