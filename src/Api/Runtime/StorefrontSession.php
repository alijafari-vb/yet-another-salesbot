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

    public static function authorize(string $origin, string $issuer, string $channel, int $seller, callable $connect, array $config, ?array &$owner = null): string
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if ($method === 'POST' && ($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) {
            Response::forbidden();
        }
        $action = $_GET['session'] ?? null;
        if ($action !== null && ($method !== 'POST' || count($_GET) !== 2 || !in_array($action, ['start', 'end', 'method', 'login', 'register', 'migrate', 'tg-start', 'tg-poll', 'tg-reset', 'tg-cancel', 'change', 'end-all', 'seller', 'seller-agent', 'seller-apply', 'seller-save', 'seller-setup', 'seller-trial', 'seller-credit', 'seller-register-card', 'seller-inbox-card', 'seller-photo-card', 'seller-reject-card', 'seller-approve-card', 'seller-publish', 'seller-restore', 'seller-withdraw', 'send', 'verify'], true))) {
            Response::badRequest('A valid web session action is required');
        }

        $scope = [$origin, $issuer, $channel, $seller];
        $cookie = self::cookie($scope);
        $email = in_array($action, ['send', 'verify'], true);
        $local = in_array($action, ['login', 'register', 'migrate'], true);
        $telegram = is_string($action) && str_starts_with($action, 'tg-');
        if ($telegram && !isset($config['identityApp'])) {
            Response::notFound();
        }
        if (($local || $telegram) && !StorefrontAccounts::enabled($connect(), $channel, $seller)) {
            Response::notFound();
        }
        if ($action === 'start' && getenv('YASB_INDIVIDUAL_GATEWAY', true) !== '1'
            && StorefrontAccounts::enabled($connect(), $channel, $seller)) {
            Response::unauthorized('An individual login is required');
        }
        if ($email || $action === 'method') {
            $enabled = StorefrontLogin::enabled($connect, $channel, $seller);
            if ($action === 'method') {
                $password = StorefrontAccounts::enabled($connect(), $channel, $seller);
                $methods = ['gateway' => getenv('YASB_INDIVIDUAL_GATEWAY', true) === '1', 'password' => $password, 'email' => $enabled];
                if ($password && isset($config['identityApp'])
                    && (!isset($config['registrationOwner'])
                        || \Faoxima\Telegram\Runtime\SellerBotRegistry::active($connect(), $channel, $config))) {
                    $methods['telegram'] = true;
                    if (isset($_COOKIE[$cookie])) {
                        self::open($cookie);
                        $pending = $_SESSION['telegram'] ?? null;
                        if (($_SESSION['scope'] ?? null) === $scope && ($pending['until'] ?? 0) > time()
                            && $pending['bot'] === explode(':', $config['botToken'], 2)[0]) {
                            $methods['pendingTelegram'] = StorefrontTelegramAuth::describe($pending, $config);
                        }
                        session_write_close();
                    }
                }
                Response::ok($methods);
            }
            if (!$enabled) {
                Response::notFound();
            }
        }
        if ($action === 'start' || $local || $email || $telegram) {
            // An authenticated gateway supplies FastCGI parameters. HTTP headers do not participate.
            $subject = $_SERVER['FAOXIMA_AUTHENTICATED_SUBJECT'] ?? null;
            if (!$telegram && !$local && !$email && (!is_string($subject) || $subject === '' || strlen($subject) > 255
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
            $account = null;
            if ($telegram) {
                try {
                    $account = self::telegram($connect(), $scope, $config, $action);
                } catch (\DomainException) {
                    Response::fail(409, 'Invalid or expired request');
                }
                $customer = StorefrontAccounts::customer($connect(), $seller, $account['id']);
            } elseif ($local) {
                if ($action === 'migrate' && (($_SESSION['legacyUntil'] ?? 0) <= time()
                    || ($_SESSION['scope'] ?? null) !== $scope || !isset($_SESSION['customer'])
                    || !hash_equals(hash('sha256', 'storefront-view:' . session_id()), $_SERVER['HTTP_X_STORE_VIEW'] ?? ''))) {
                    Response::forbidden();
                }
                $account = StorefrontAccounts::authenticate($connect(), $action, $seller, $_SESSION['customer'] ?? null);
                $customer = StorefrontAccounts::customer($connect(), $seller, $account['id']);
            } elseif ($email) {
                $subject = StorefrontLogin::authenticate($action, $scope);
                $identity = [$issuer, $seller, 'email', $subject];
            } else {
                $identity = [$issuer, $seller, $subject];
            }
            if (!$local && !$telegram) {
                $customer = 'web:' . hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
                if (StorefrontAccounts::claimed($connect(), $seller, $customer)) {
                    Response::fail(409, 'Use the migrated login');
                }
            }
            if (!session_regenerate_id(true)) {
                throw new RuntimeException('Storefront session rotation failed');
            }
            $_SESSION = ['account' => $account, 'scope' => $scope, 'expires' => time() + self::LIFETIME,
                'customer' => $customer];
            if ($local) {
                $_SESSION['authenticatedAt'] = time();
            }
            // Shared staging gateways do not attest individual ownership.
            if (!$telegram && !$local && ($email || getenv('YASB_INDIVIDUAL_GATEWAY', true) === '1')) {
                $_SESSION['legacyUntil'] = time() + 300;
            }
            if (!session_write_close()) {
                throw new RuntimeException('Storefront session could not be saved');
            }
            Response::ok($telegram ? ['state' => 'authenticated', 'authenticated' => true] : ['authenticated' => true]);
        }

        $customer = self::openVerified($connect, $scope, $cookie);
        $policy = SellerEnrollment::policy($origin, $channel, $seller);
        if (isset($policy['agentScope']) && $policy['agentScope'][2] !== explode(':', $config['botToken'] ?? '', 2)[0]) {
            $policy = null;
        }
        if (isset($_SESSION['account']) && $policy !== null) {
            header('X-Store-Seller: enabled');
            if (isset($_GET['workspace']) && !isset($_SERVER['HTTP_X_STORE_VIEW'])) Response::forbidden();
            $owner = ['account'=>$_SESSION['account'], 'view'=>hash('sha256','storefront-view:' . session_id())];
        }
        if (in_array($action, ['seller', 'seller-agent', 'seller-apply', 'seller-save', 'seller-setup', 'seller-trial', 'seller-credit', 'seller-register-card', 'seller-inbox-card', 'seller-photo-card', 'seller-reject-card', 'seller-approve-card', 'seller-publish', 'seller-restore', 'seller-withdraw'], true)) {
            if (!isset($_SESSION['account']) || !$policy) {
                Response::notFound();
            }
            if (!isset($_SERVER['HTTP_X_STORE_VIEW'])) {
                Response::forbidden();
            }
            SellerEnrollment::handle($connect(), $_SESSION['account'], $policy, $action, $config['offers']);
        }
        if (in_array($action, ['change', 'end-all'], true)) {
            if (!isset($_SESSION['account'])) {
                Response::forbidden();
            }
            StorefrontAccounts::manage($connect(), $_SESSION['account'], $seller, $action);
        }
        if (in_array($action, ['end', 'change', 'end-all'], true)) {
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

    private static function telegram(\PDO $db, array $scope, array $config, string $action): array
    {
        $keys = $action === 'tg-start' ? ['purpose'] : ['purpose', 'challenge'];
        if ($action === 'tg-reset') {
            $keys[] = 'password';
        }
        $input = StorefrontAccounts::input($keys);
        if (!in_array($input['purpose'], ['login', 'reset'], true)
            || ($action === 'tg-reset' && $input['purpose'] !== 'reset')) {
            Response::badRequest();
        }
        if (isset($config['registrationOwner'])
            && !\Faoxima\Telegram\Runtime\SellerBotRegistry::active($db, $scope[2], $config)) {
            Response::notFound();
        }
        $auth = new StorefrontTelegramAuth($db, $scope[2], $config);
        if ($action === 'tg-start') {
            if (isset($_SESSION['customer']) && ($_SESSION['expires'] ?? 0) > time()
                && (!isset($_SESSION['account']) || StorefrontAccounts::current($db, $_SESSION['account']))) {
                throw new \DomainException('Sign out before switching accounts');
            }
            if (isset($_SESSION['telegram']) && $_SESSION['telegram']['until'] > time()
                && $_SESSION['telegram']['bot'] === explode(':', $config['botToken'], 2)[0]) {
                // Invalidate the previous browser request before rotating the PHP cookie.
                try {
                    $auth->finish('tg-cancel', $_SESSION['telegram']);
                } catch (\DomainException) {
                    // A request already consumed or expired cannot be used again.
                }
            }
            if (!session_regenerate_id(true)) {
                throw new RuntimeException('Session rotation failed');
            }
            $pending = $auth->begin($input['purpose']);
            $_SESSION = ['scope' => $scope, 'telegram' => $pending];
            session_write_close();
            Response::ok(StorefrontTelegramAuth::describe($pending, $config));
        }
        $pending = $_SESSION['telegram'] ?? null;
        if (!$pending || $pending['purpose'] !== $input['purpose'] || $pending['until'] <= time()
            || !hash_equals($pending['challenge'], $input['challenge'])) {
            throw new \DomainException('Wrong browser or request');
        }
        $result = $auth->finish($action, $input);
        if (!in_array($result['state'] ?? null, ['pending', 'approved'], true)) {
            unset($_SESSION['telegram']);
        }
        if (isset($result['account'])) {
            return $result['account'];
        }
        session_write_close();
        Response::ok($result);
        throw new RuntimeException('Response not sent');
    }

    public static function withLinkSession(callable $connect, string $origin, string $issuer, string $channel, int $seller, callable $visit): array
    {
        $scope = [$origin, $issuer, $channel, $seller];
        $customer = self::openVerified($connect, $scope, self::cookie($scope));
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

    private static function openVerified(callable $connect, array $scope, string $cookie): string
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
        if (isset($session['account'])) {
            if (!StorefrontAccounts::current($connect(), $session['account'])
                || !StorefrontAccounts::enabled($connect(), $scope[2], $scope[3])) {
                session_write_close();
                Response::unauthorized('Expired account session');
            }
            header('X-Store-Account: local');
        } elseif (!isset($session['legacyUntil']) && StorefrontAccounts::enabled($connect(), $scope[2], $scope[3])) {
            session_write_close();
            Response::unauthorized('An individual login is required');
        } elseif (StorefrontAccounts::claimed($connect(), $scope[3], $session['customer'])) {
            session_write_close();
            Response::unauthorized('Account migrated');
        } elseif (($session['legacyUntil'] ?? 0) > time() && StorefrontAccounts::enabled($connect(), $scope[2], $scope[3])) {
            header('X-Store-Account: legacy');
        }
        // A tab rendering an earlier account must not act on a newly rotated cookie.
        $view = hash('sha256', 'storefront-view:' . session_id());
        if (isset($_SERVER['HTTP_X_STORE_VIEW']) && !hash_equals($view, $_SERVER['HTTP_X_STORE_VIEW'])) {
            session_write_close();
            Response::unauthorized('Storefront session changed');
        }
        header('X-Store-View: ' . $view);
        // Only the verified, non-cacheable web bootstrap needs the local display name.
        if (($_GET['view'] ?? null) === 'brand' && isset($session['account']['username'])) {
            header('X-Store-Username: ' . $session['account']['username']);
        }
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
