<?php

declare(strict_types=1);

namespace Faoxima\Api\Endpoints;

use DomainException;
use Faoxima\Api\Runtime\CustomerIdentityLink;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

final class CustomerIdentity
{
    public static function run(CustomerIdentityLink $link, string $origin): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        try {
            if (!in_array($_SERVER['HTTPS'] ?? '', ['on', '1'], true)
                || !str_starts_with($origin, 'https://') || ($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) {
                self::respond(403);
                return;
            }
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                header('Allow: POST');
                self::respond(405);
                return;
            }
            if (trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]) !== 'application/json') {
                self::respond(415);
                return;
            }
            $raw = file_get_contents('php://input', false, null, 0, 8193);
            if ($raw === false || strlen($raw) > 8192) {
                self::respond(413);
                return;
            }
            $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            $action = $input['action'] ?? null;
            if (!is_string($action)) {
                throw new InvalidArgumentException('A customer identity action is required.');
            }
            if ($action === 'review') {
                if (!is_string($input['initData'] ?? null)) {
                    throw new InvalidArgumentException('Telegram confirmation data is required.');
                }
                self::respond(200, $link->reviewTelegramRequest($input['initData']));
                return;
            }
            if ($action === 'confirm') {
                if (($input['approved'] ?? null) !== true || !is_string($input['initData'] ?? null)) {
                    throw new InvalidArgumentException('Explicit approval is required.');
                }
                $link->confirmFromTelegram($input['initData']);
                self::respond(204);
                return;
            }
            self::browserAction($link, $action, $input);
        } catch (DomainException) {
            self::respond(403);
        } catch (InvalidArgumentException | JsonException) {
            self::respond(400);
        } catch (Throwable $e) {
            error_log('[customer-identity] ' . $e::class . ' ' . $e->getCode());
            self::respond(500);
        }
    }

    private static function browserAction(CustomerIdentityLink $link, string $action, array $input): void
    {
        // The gateway sets this FastCGI parameter only after authenticating the customer.
        $subject = $_SERVER['FAOXIMA_AUTHENTICATED_SUBJECT'] ?? null;
        if (!is_string($subject) || $subject === '' || strlen($subject) > 255) {
            self::respond(401);
            return;
        }

        session_name('yasb_customer_web');
        if (!session_start(['use_strict_mode' => 1, 'use_only_cookies' => 1, 'cookie_path' => '/',
            'cookie_domain' => '', 'cookie_httponly' => 1, 'cookie_secure' => 1, 'cookie_samesite' => 'Strict'])) {
            throw new RuntimeException('Customer browser session unavailable.');
        }
        if (($_SESSION['subject'] ?? null) !== $subject) {
            if (isset($_SESSION['subject'], $_SESSION['binding'])) {
                $link->logout($_SESSION['subject'], $_SESSION['binding']);
            }
            if (!session_regenerate_id(true)) {
                throw new RuntimeException('Customer browser session rotation failed.');
            }
            $_SESSION = ['subject' => $subject, 'binding' => bin2hex(random_bytes(32))];
        }
        $binding = $_SESSION['binding'];

        switch ($action) {
            case 'begin':
                if (!is_int($input['telegramId'] ?? null)) {
                    throw new InvalidArgumentException('A Telegram customer is required.');
                }
                $challenge = $link->begin($subject, $binding, $input['telegramId']);
                $_SESSION['identity_request'] = $challenge;
                self::respond(201, self::describeRequest($challenge) + ['state' => 'pending', 'telegramId' => (string) $input['telegramId']]);
                break;
            case 'browser-status':
                self::respond(200, self::browserStatus($link, $subject, $binding));
                break;
            case 'redeem':
                $challenge = self::challenge($input);
                $_SESSION['customer_token'] = $link->redeem($subject, $binding, $challenge);
                self::forgetRequest($challenge);
                self::respond(204);
                break;
            case 'cancel':
                $challenge = self::challenge($input);
                $link->cancelRequest($subject, $binding, $challenge);
                self::forgetRequest($challenge);
                self::respond(204);
                break;
            case 'issue':
                $_SESSION['customer_token'] = $link->issueSession($subject, $binding);
                self::respond(204);
                break;
            case 'customer':
                $token = $_SESSION['customer_token'] ?? null;
                $id = $token === null ? null : $link->customerForSession($subject, $binding, $token);
                self::respond($id === null ? 401 : 200, $id === null ? [] : ['id' => $id]);
                break;
            case 'logout':
                $link->logout($subject, $binding);
                unset($_SESSION['customer_token'], $_SESSION['identity_request']);
                $_SESSION['binding'] = bin2hex(random_bytes(32));
                self::respond(204);
                break;
            default:
                self::respond(404);
        }
    }

    private static function browserStatus(CustomerIdentityLink $link, string $subject, string $binding): array
    {
        $token = $_SESSION['customer_token'] ?? null;
        if ($token !== null && ($id = $link->customerForSession($subject, $binding, $token)) !== null) {
            return ['state' => 'connected', 'telegramId' => $id];
        }
        $challenge = $_SESSION['identity_request'] ?? null;
        if ($challenge !== null) {
            $request = $link->browserRequest($subject, $binding, $challenge);
            if ($request === null) {
                unset($_SESSION['identity_request']);
                return ['state' => 'expired'];
            }
            return self::describeRequest($challenge) + [
                'state' => (int) $request['confirmed'] === 1 ? 'confirmed' : 'pending',
                'telegramId' => $request['expected_user_id'],
            ];
        }
        return ['state' => $link->hasWebLink($subject) ? 'linked' : 'new'];
    }

    private static function describeRequest(string $challenge): array
    {
        return ['challenge' => $challenge, 'startParam' => CustomerIdentityLink::START_PREFIX . $challenge,
            'matchCode' => CustomerIdentityLink::matchCode($challenge)];
    }

    private static function challenge(array $input): string
    {
        $challenge = $input['challenge'] ?? null;
        if (!is_string($challenge) || preg_match('/\A[0-9a-f]{48}\z/', $challenge) !== 1) {
            throw new InvalidArgumentException('A valid link request is required.');
        }
        return $challenge;
    }

    private static function forgetRequest(string $challenge): void
    {
        if (($_SESSION['identity_request'] ?? null) === $challenge) {
            unset($_SESSION['identity_request']);
        }
    }

    private static function respond(int $status, array $payload = []): void
    {
        http_response_code($status);
        if ($status !== 204) {
            echo json_encode($payload, JSON_THROW_ON_ERROR);
        }
    }
}
