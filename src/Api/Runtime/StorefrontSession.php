<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use RuntimeException;

/** Local, seller-scoped browser sessions issued from a trusted web gateway. */
final class StorefrontSession
{
    public const COOKIE = 'yasb_storefront_web';
    private const LIFETIME = 3600;

    public static function authorize(string $origin, string $issuer, string $channel, int $seller): string
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if ($method === 'POST' && ($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) {
            Response::forbidden();
        }
        $action = $_GET['session'] ?? null;
        if ($action !== null && ($method !== 'POST' || count($_GET) !== 2 || !in_array($action, ['start', 'end'], true))) {
            Response::badRequest('A valid web session action is required');
        }

        if ($action === 'start') {
            // An authenticated gateway supplies FastCGI parameters. HTTP headers do not participate.
            $subject = $_SERVER['FAOXIMA_AUTHENTICATED_SUBJECT'] ?? null;
            if (!is_string($subject) || $subject === '' || strlen($subject) > 255
                || ($_SERVER['FAOXIMA_AUTHENTICATED_SELLER'] ?? null) !== (string) $seller) {
                Response::unauthorized('A verified web login is required for this seller');
            }
            self::open();
            if (!session_regenerate_id(true)) {
                throw new RuntimeException('Storefront session rotation failed');
            }
            $_SESSION = ['seller' => $seller, 'channel' => $channel, 'issuer' => $issuer, 'expires' => time() + self::LIFETIME,
                'customer' => 'web:' . hash('sha256', json_encode([$issuer, $seller, $subject], JSON_THROW_ON_ERROR))];
            session_write_close();
            Response::ok(['authenticated' => true]);
        }

        if (!isset($_COOKIE[self::COOKIE])) {
            Response::unauthorized('A storefront browser session is required');
        }
        self::open();
        $session = $_SESSION;
        if (($session['seller'] ?? null) !== $seller || ($session['channel'] ?? null) !== $channel
            || ($session['issuer'] ?? null) !== $issuer || ($session['expires'] ?? 0) <= time() || !is_string($session['customer'] ?? null)) {
            session_write_close();
            Response::unauthorized('A storefront browser session is required');
        }
        if ($action === 'end') {
            $_SESSION = [];
            session_destroy();
            setcookie(self::COOKIE, '', ['expires' => 1, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
            Response::ok(['authenticated' => false]);
        }
        session_write_close();
        return $session['customer'];
    }

    private static function open(): void
    {
        session_name(self::COOKIE);
        if (!session_start(['use_strict_mode' => 1, 'use_only_cookies' => 1, 'cookie_path' => '/',
            'cookie_domain' => '', 'cookie_httponly' => 1, 'cookie_secure' => 1, 'cookie_samesite' => 'Strict'])) {
            throw new RuntimeException('Storefront browser session unavailable');
        }
    }
}
