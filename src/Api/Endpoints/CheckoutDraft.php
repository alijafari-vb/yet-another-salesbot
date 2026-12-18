<?php

declare(strict_types=1);

namespace Faoxima\Api\Endpoints;

use Faoxima\Api\Runtime\Auth;
use Faoxima\Api\Runtime\Response;
use Faoxima\Orders\Checkout\CheckoutDraftCache;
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
            if (($_GET['event'] ?? null) === 'payment') {
                self::acceptPayment($method, $name, $channel, $connect);
                return;
            }
            if (($_GET['export'] ?? null) === 'seller-invoices') {
                self::sendSellerExport($method, $connect, $channel);
                return;
            }
            $sellerId = $channel['sellerId'];
            $customerId = self::authenticateCustomer($channel['botToken']);

            if ($method === 'GET') {
                if (($_GET['view'] ?? null) === 'brand') {
                    if (count($_GET) !== 2) {
                        Response::badRequest('Unexpected query fields');
                    }
                    self::sendChannelBrand($channel);
                    return;
                }
                if (array_key_exists('export', $_GET)) {
                    self::sendInvoiceExport($connect, $sellerId, $customerId);
                    return;
                }
                if (array_key_exists('invoiceId', $_GET)) {
                    $invoiceId = $_GET['invoiceId'];
                    if (count($_GET) !== 2 || !is_string($invoiceId) || !preg_match('/\A[0-9a-f]{32}\z/', $invoiceId)) {
                        Response::badRequest('An invoice ID is required');
                    }
                    $pdo = $connect();
                    $invoice = CheckoutInvoices::find($pdo, $sellerId, $customerId, $invoiceId);
                    $link = ($invoice['state'] ?? null) === 'delivered'
                        ? CheckoutInvoices::subscriptionUrl($pdo, $sellerId, $customerId, $invoiceId) : null;
                    self::sendInvoice($invoice, $link);
                    return;
                }
                $id = filter_var($_GET['draftId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (count($_GET) !== 2 || $id === false) {
                    Response::badRequest('A draft ID is required');
                }
                $draft = CheckoutDraftCache::find($connect(), $sellerId, $customerId, $id);
                if ($draft === null) {
                    Response::notFound();
                }
            } else {
                if (count($_GET) !== 1) {
                    Response::badRequest('Unexpected query fields');
                }
                $payload = self::decodePayload(self::readPostBody());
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

    private static function acceptPayment(string $method, string $name, array $channel, callable $connect): void
    {
        $key = $channel['paymentSigningKey'] ?? null;
        if ($key === null) {
            Response::notFound();
        }
        if ($method !== 'POST') {
            header('Allow: POST');
            Response::methodNotAllowed('POST');
        }
        if (count($_GET) !== 2) {
            Response::badRequest('Unexpected query fields');
        }

        $raw = self::readPostBody();
        $signature = $_SERVER['HTTP_X_CHECKOUT_PAYMENT_SIGNATURE'] ?? '';
        $expected = hash_hmac('sha256', "yasb.checkout.payment.v1\n$name\n" . $raw, hex2bin($key));
        if (!hash_equals($expected, $signature)) {
            Response::unauthorized('Invalid payment signature');
        }

        $payload = self::decodePayload($raw);
        $invoiceId = $payload['invoiceId'] ?? null;
        $paymentId = $payload['paymentId'] ?? null;
        $amount = $payload['amountToman'] ?? null;
        if (count($payload) !== 3 || !is_string($invoiceId) || !preg_match('/\A[0-9a-f]{32}\z/', $invoiceId)
            || !is_string($paymentId) || !preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $paymentId)
            || !is_int($amount) || $amount <= 0) {
            Response::badRequest('An invoice, payment reference and exact amount in toman are required');
        }

        $result = CheckoutInvoices::acceptVerifiedPayment($connect(), $channel['sellerId'], $invoiceId, $paymentId, $amount);
        if ($result === 'not_found') {
            Response::notFound();
        }
        if ($result === 'conflict') {
            Response::fail(409, 'Payment does not match an active invoice or its recorded payment');
        }
        Response::ok(['invoiceId' => $invoiceId, 'status' => $result]);
    }

    private static function sendInvoice(?array $invoice, ?string $link = null): void
    {
        if ($invoice === null) {
            Response::notFound();
        }
        $body = self::invoiceSummary($invoice, time());
        if ($link !== null) {
            $body['subscriptionUrl'] = $link;
        }
        Response::ok($body);
    }

    private static function sendChannelBrand(array $channel): void
    {
        if (!array_key_exists('brand', $channel)) {
            Response::notFound();
        }
        $brand = $channel['brand'];
        $name = $brand['name'] ?? null;
        $mark = $brand['mark'] ?? null;
        $accent = $brand['accent'] ?? null;
        if (!is_string($name) || !preg_match('/\A[^\x00-\x1f\x7f<>]{1,40}\z/u', trim($name))
            || !is_string($mark) || !preg_match('/\A[^\x00-\x1f\x7f<>]{1,2}\z/u', trim($mark))
            || !is_string($accent) || !preg_match('/\A#[0-9a-f]{6}\z/i', $accent)) {
            throw new InvalidArgumentException('Invalid checkout channel brand');
        }
        Response::ok(['name' => trim($name), 'mark' => trim($mark), 'accent' => strtolower($accent)]);
    }

    private static function sendInvoiceExport(callable $connect, int $sellerId, string $customerId): void
    {
        $after = self::exportCursor('invoices');
        self::sendExportPage(CheckoutInvoices::exportPage($connect(), $sellerId, $customerId, $after), false);
    }

    private static function sendSellerExport(string $method, callable $connect, array $channel): void
    {
        $key = $channel['reportKey'] ?? null;
        if ($key === null) {
            Response::notFound();
        }
        if ($method !== 'GET') {
            header('Allow: GET');
            Response::methodNotAllowed('GET');
        }
        $proof = Auth::extractBearerToken();
        if ($proof === null || !hash_equals($key, $proof)) {
            Response::unauthorized('Invalid seller report credential');
        }
        $after = self::exportCursor('seller-invoices');
        self::sendExportPage(CheckoutInvoices::exportSellerPage($connect(), $channel['sellerId'], $after), true);
    }

    private static function exportCursor(string $type): ?string
    {
        $after = $_GET['after'] ?? null;
        if ($_GET['export'] !== $type || count($_GET) !== ($after === null ? 2 : 3)
            || ($after !== null && (!is_string($after) || !preg_match('/\A[0-9a-f]{32}\z/', $after)))) {
            Response::badRequest('An invoice export with an optional invoice cursor is required');
        }
        return $after;
    }

    private static function sendExportPage(?array $page, bool $includeCustomer): void
    {
        if ($page === null) {
            Response::notFound();
        }
        $now = time();
        $invoices = [];
        foreach ($page['invoices'] as $invoice) {
            $summary = self::invoiceSummary($invoice, $now) + ['issuedAt' => (int) $invoice['issued_at']];
            if ($includeCustomer) {
                $summary['customerId'] = $invoice['customer_id'];
            }
            $invoices[] = $summary;
        }
        Response::ok(['invoices' => $invoices, 'next' => $page['next']]);
    }

    private static function invoiceSummary(array $invoice, int $now): array
    {
        $status = $invoice['state'];
        if ($status === 'awaiting_payment' && ($invoice['expired_at'] !== null || (int) $invoice['expires_at'] <= $now)) {
            $status = 'expired';
        }
        return ['invoiceId' => $invoice['invoice_id'], 'status' => $status,
            'finalPrice' => (int) $invoice['final_price'], 'expiresAt' => (int) $invoice['expires_at']];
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

    private static function readPostBody(): string
    {
        $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
        if ($contentType !== 'application/json') {
            Response::fail(415, 'Use application/json');
        }
        $raw = file_get_contents('php://input', false, null, 0, 2049);
        if ($raw === false || strlen($raw) > 2048) {
            Response::fail(413, 'Checkout request too large');
        }
        return $raw;
    }

    private static function decodePayload(string $raw): array
    {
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
        $registeredKeys = [];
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
            foreach (['paymentSigningKey', 'reportKey'] as $keyName) {
                if (array_key_exists($keyName, $channel)) {
                    $key = $channel[$keyName];
                    if (!is_string($key) || !preg_match('/\A[0-9a-f]{64}\z/', $key) || isset($registeredKeys[$key])) {
                        throw new InvalidArgumentException('Invalid or shared checkout credential');
                    }
                    $registeredKeys[$key] = true;
                }
            }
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
