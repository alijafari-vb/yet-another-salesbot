<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use RuntimeException;

/** Local, seller-scoped browser sessions issued from a trusted web gateway. */
final class StorefrontSession
{
    private const COOKIE_PREFIX = '__Host-yasb_storefront_';
    private const COOKIE_ATTRIBUTES = ['path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict'];
    private const LIFETIME = 3600;

    public static function authorize(string $origin, string $issuer, string $channel, int $seller, callable $connect): string
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if ($method === 'POST' && ($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) {
            Response::forbidden();
        }
        $action = $_GET['session'] ?? null;
        if ($action !== null && ($method !== 'POST' || count($_GET) !== 2 || !in_array($action, ['start', 'end', 'method', 'send', 'verify'], true))) {
            Response::badRequest('A valid web session action is required');
        }

        $scope = [$origin, $issuer, $channel, $seller];
        $cookie = self::cookie($scope);
        $email = in_array($action, ['send', 'verify'], true);
        if ($email || $action === 'method') {
            $enabled = StorefrontLogin::enabled($connect, $channel, $seller);
            if ($action === 'method') {
                Response::ok(['email' => $enabled]);
            }
            if (!$enabled) {
                Response::notFound();
            }
        }
        if ($action === 'start' || $email) {
            // An authenticated gateway supplies FastCGI parameters. HTTP headers do not participate.
            $subject = $_SERVER['FAOXIMA_AUTHENTICATED_SUBJECT'] ?? null;
            if (!$email && (!is_string($subject) || $subject === '' || strlen($subject) > 255
                || ($_SERVER['FAOXIMA_AUTHENTICATED_SELLER'] ?? null) !== (string) $seller)) {
                Response::unauthorized('A verified web login is required for this seller');
            }
            self::open($cookie);
            if ($_SESSION !== [] && ($_SESSION['scope'] ?? null) !== $scope) {
                // Starting a login must never rotate a session belonging to another storefront.
                if (!session_abort()) {
                    throw new RuntimeException('Storefront session could not be released');
                }
                session_id('');
                unset($_COOKIE[$cookie]);
                self::open($cookie);
            }
            if ($email) {
                $subject = StorefrontLogin::authenticate($action, $scope);
            }
            if (!session_regenerate_id(true)) {
                throw new RuntimeException('Storefront session rotation failed');
            }
            $_SESSION = ['scope' => $scope, 'expires' => time() + self::LIFETIME,
                'customer' => 'web:' . hash('sha256', json_encode($email ? [$issuer, $seller, 'email', $subject] : [$issuer, $seller, $subject], JSON_THROW_ON_ERROR))];
            if (!session_write_close()) {
                throw new RuntimeException('Storefront session could not be saved');
            }
            Response::ok(['authenticated' => true]);
        }

        $customer = self::openVerified($scope, $cookie);
        if ($action === 'end') {
            $_SESSION = [];
            if (!session_destroy()) {
                throw new RuntimeException('Storefront session revocation failed');
            }
            setcookie($cookie, '', ['expires' => 1] + self::COOKIE_ATTRIBUTES);
            Response::ok(['authenticated' => false]);
        }
        session_write_close();
        return $customer;
    }

    public static function withLinkSession(string $origin, string $issuer, string $channel, int $seller, callable $visit): array
    {
        $scope = [$origin, $issuer, $channel, $seller];
        $customer = self::openVerified($scope, self::cookie($scope));
        try {
            return $visit($customer, hash('sha256', session_id()));
        } finally {
            session_write_close();
        }
    }

    private static function cookie(array $scope): string
    {
        return self::COOKIE_PREFIX . substr(hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR)), 0, 32);
    }

    private static function openVerified(array $scope, string $cookie): string
    {
        if (!isset($_COOKIE[$cookie])) {
            Response::unauthorized('A storefront browser session is required');
        }
        self::open($cookie);
        $session = $_SESSION;
        if (($session['scope'] ?? null) !== $scope || ($session['expires'] ?? 0) <= time()
            || !is_string($session['customer'] ?? null)) {
            session_write_close();
            Response::unauthorized('A storefront browser session is required');
        }
        // A tab rendering an earlier account must not act on a newly rotated cookie.
        $view = hash('sha256', 'storefront-view:' . session_id());
        if (isset($_SERVER['HTTP_X_STORE_VIEW']) && !hash_equals($view, $_SERVER['HTTP_X_STORE_VIEW'])) {
            session_write_close();
            Response::unauthorized('Storefront session changed');
        }
        header('X-Store-View: ' . $view);
        return $session['customer'];
    }

    private static function open(string $cookie): void
    {
        session_name($cookie);
        if (!session_start(['use_strict_mode' => 1, 'use_only_cookies' => 1, 'cookie_path' => '/',
            'cookie_domain' => '', 'cookie_httponly' => 1, 'cookie_secure' => 1, 'cookie_samesite' => 'Strict'])) {
            throw new RuntimeException('Storefront browser session unavailable');
        }
    }
}
