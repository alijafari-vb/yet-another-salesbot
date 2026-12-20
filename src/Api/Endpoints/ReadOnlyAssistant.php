<?php

declare(strict_types=1);

namespace Faoxima\Api\Endpoints;

use Faoxima\Api\Runtime\Auth;
use Faoxima\Api\Runtime\Response;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Support\CheckoutAssistant;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

final class ReadOnlyAssistant
{
    public static function run(string $config, callable $connect): void
    {
        if (!in_array($_SERVER['HTTPS'] ?? '', ['on', '1'], true)) {
            Response::forbidden();
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            Response::methodNotAllowed('POST');
        }

        try {
            $channels = CheckoutChannels::parse($config);
            $name = $_GET['channel'] ?? null;
            $actor = $_GET['actor'] ?? null;
            if (count($_GET) !== 2 || !is_string($name) || !isset($channels[$name])
                || !in_array($actor, ['customer', 'seller'], true)) {
                Response::notFound();
            }
            $channel = $channels[$name];
            $customer = null;
            if ($actor === 'seller') {
                $proof = Auth::extractBearerToken();
                if (!CheckoutChannels::acceptsReportKey($channel, $proof)) {
                    Response::unauthorized('Invalid seller report credential');
                }
            } else {
                if (!isset($channel['botToken'])) {
                    Response::notFound();
                }
                if (isset($channel['registrationOwner'])
                    && !\Faoxima\Telegram\Runtime\SellerBotRegistry::active($connect(), $name, $channel)) {
                    Response::notFound();
                }
                $customer = self::customer($channel['botToken']);
            }

            $question = self::question();
            Response::ok(CheckoutAssistant::answer($connect(), $channel['sellerId'], $customer, $question, time()));
        } catch (Throwable $error) {
            error_log('[read-only-assistant] ' . $error::class . ' ' . $error->getCode());
            Response::fail(503, 'دستیار موقتاً در دسترس نیست.');
        }
    }

    private static function customer(string $botToken): string
    {
        try {
            $id = Auth::validateInitData($_SERVER['HTTP_X_TELEGRAM_INIT_DATA'] ?? '', $botToken)['id'];
        } catch (InvalidArgumentException | RuntimeException) {
            Response::unauthorized('Invalid Telegram session');
        }
        if (!is_int($id) || $id <= 0) {
            Response::unauthorized('Invalid Telegram customer');
        }
        return (string) $id;
    }

    private static function question(): string
    {
        if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') {
            Response::fail(415, 'Use application/json');
        }
        $raw = file_get_contents('php://input', false, null, 0, 2049);
        if ($raw === false || strlen($raw) > 2048) {
            Response::fail(413, 'Assistant request too large');
        }
        try {
            $payload = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            Response::badRequest('Invalid JSON');
        }
        $question = $payload['question'] ?? null;
        if (!is_array($payload) || count($payload) !== 1 || !is_string($question)
            || strlen($question) > 1000 || preg_match('/[^\p{Z}\s\p{Cf}]/u', $question) !== 1) {
            Response::badRequest('Only a nonempty question is accepted');
        }
        return $question;
    }
}
