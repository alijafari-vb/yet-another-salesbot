<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Support;

use Faoxima\Admin\Activity\ActivityActor;
use Faoxima\Admin\Security\WebAccess;
use Faoxima\Orders\Checkout\CheckoutChannels;
use PDO;

final class PanelAccess
{
    private const IDLE_SECONDS = 1800;
    private const SESSION_SECONDS = 28800;
    private const STAFF_PAGES = [
        'index.php', 'workspace.php', 'ad_api.php', 'logout.php', 'users.php', 'user.php', 'invoice.php',
        'product.php', 'service.php', 'tickets.php', 'operators.php',
    ];
    private const STAFF_POST = ['index.php', 'ad_api.php', 'logout.php', 'operators.php'];
    private const STAFF_ROLES = ['support', 'seller'];
    private const SENSITIVE_PAGES = [
        'providers.php', 'finance.php', 'payment.php', 'service_health.php', 'readiness.php', 'maintenance.php',
    ];
    private static ?array $admin = null;

    public static function allows(array $admin, string $page, string $method = 'GET', int|string|null $owner = null, mixed $action = null): bool
    {
        $read = in_array($method, ['GET', 'HEAD'], true);
        $write = $method === 'POST';
        if ($page === 'tickets.php' && WebAccess::allowsRole($admin, ['seller'])
            && !WebAccess::allowsRole($admin, ['administrator'], $owner) && self::hasSharedStorefronts($pdo ?? null)) {
            return false;
        }
        return ($read || $write) && (WebAccess::allowsRole($admin, ['administrator'], $owner)
            || (WebAccess::allowsRole($admin, self::STAFF_ROLES)
                && ($read ? in_array($page, self::STAFF_PAGES, true) : self::staffCanWrite($page, $action))));
    }

    private static function hasSharedStorefronts(?PDO $pdo = null): bool
    {
        $registration = \Faoxima\Orders\Checkout\CheckoutChannelStore::config($pdo);
        if ($registration === false || $registration === '') {
            return false;
        }
        try {
            return count(array_unique(array_column(CheckoutChannels::parse($registration), 'sellerId'))) > 1;
        } catch (\InvalidArgumentException | \JsonException) {
            return true;
        }
    }

    private static function staffCanWrite(string $page, mixed $action): bool
    {
        return match ($page) {
            'user.php' => $action === 'user_message',
            'tickets.php' => in_array($action, ['admin_create', 'reply', 'close', 'reopen', 'mark_ticket_seen', 'react'], true),
            default => in_array($page, self::STAFF_POST, true),
        };
    }

    public static function label(array $admin, int|string|null $owner): string
    {
        if (WebAccess::allowsRole($admin, ['administrator'], $owner)) {
            return 'مدیر کل';
        }
        return WebAccess::allowsRole($admin, ['seller']) ? 'فروشنده' : 'پشتیبانی';
    }

    public static function authenticate(array $admin): void
    {
        if (!session_regenerate_id(true)) {
            throw new \RuntimeException('Unable to establish an admin session');
        }
        $_SESSION = [
            'user' => (string) $admin['username'],
            'panel_identity' => self::identity($admin),
            'panel_started_at' => time(),
            'panel_last_seen' => time(),
        ];
    }

    public static function sessionValid(array $session, array $admin, int $now): bool
    {
        $started = $session['panel_started_at'] ?? 0;
        $lastSeen = $session['panel_last_seen'] ?? 0;
        $identity = $session['panel_identity'] ?? '';
        return is_int($started) && is_int($lastSeen) && is_string($identity)
            && $started > 0 && $lastSeen >= $started && $lastSeen <= $now
            && $now - $lastSeen < self::IDLE_SECONDS && $now - $started < self::SESSION_SECONDS
            && hash_equals(self::identity($admin), $identity);
    }

    public static function identity(array $admin): string
    {
        return hash('sha256', serialize([
            (string) ($admin['id_admin'] ?? ''), (string) ($admin['username'] ?? ''),
            (string) ($admin['password_hash'] ?? ''), (string) ($admin['rule'] ?? ''),
        ]));
    }

    public static function endSession(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $cookie = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 3600, 'path' => $cookie['path'], 'domain' => $cookie['domain'],
                'secure' => $cookie['secure'], 'httponly' => true, 'samesite' => 'Lax',
            ]);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public static function current(): ?array
    {
        return self::$admin;
    }

    public static function protect(?PDO $pdo, string $page, int|string|null $owner): void
    {
        header('Cache-Control: no-store');
        header('Referrer-Policy: same-origin');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: frame-ancestors 'none'; base-uri 'self'; object-src 'none'; form-action 'self'");
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
            header('Allow: GET, HEAD, POST');
            self::reject(405, 'method');
        }
        $publicOrigin = defined('APP_ORIGIN') && is_string(APP_ORIGIN) ? APP_ORIGIN : null;
        if ($method === 'POST' && !self::sameOriginPost($_SERVER, $publicOrigin)) {
            self::reject(403, 'origin');
        }
        if ($page === 'login.php') {
            if ($method === 'POST') {
                Csrf::fx_csrf_guard();
            }
            return;
        }
        if ($page === 'ad_api.php' && ($_GET['action'] ?? '') === 'banner' && $method === 'GET') {
            return;
        }
        if ($pdo === null) {
            self::reject(503, 'unavailable');
        }
        $username = $_SESSION['user'] ?? '';
        $admin = is_string($username) && $username !== '' ? WebAccess::findByUsername($pdo, $username) : false;
        if (!$admin || !self::sessionValid($_SESSION, $admin, time()) || !Csrf::fx_admin_ip_allowed($admin['iplogin'] ?? null)) {
            if ($username !== '') {
                self::endSession();
            }
            if (self::wantsJson($page)) {
                self::reject(401, 'auth');
            }
            $destination = $method === 'GET' ? self::destination($page, $_GET) : '';
            header('Location: login.php' . ($destination !== '' ? '?' . http_build_query(['next' => $destination]) : ''), true, 303);
            exit;
        }
        $action = $_POST['_action'] ?? null;
        if ($page === 'tickets.php') {
            $action = $_POST['action'] ?? $_POST['_action'] ?? $_GET['ajax'] ?? null;
        }
        if (!self::allows($admin, $page, $method, $owner, $action)) {
            self::reject(403, 'forbidden');
        }
        if (in_array($page, self::SENSITIVE_PAGES, true) && !PanelSensitive::valid($_SESSION, $admin, time())) {
            self::requireSensitive($page);
        }
        if ($method === 'POST') {
            Csrf::fx_csrf_guard();
            ActivityActor::identify($pdo, 'web', 'admin', (string) $admin['id_admin']);
        }
        if ($page !== 'tickets.php' || ($_GET['ajax'] ?? null) !== 'poll_state') {
            $_SESSION['panel_last_seen'] = time();
        }
        self::$admin = $admin;
    }

    private static function destination(string $page, array $query): string
    {
        if (!preg_match('/^[a-z][a-z0-9_]*\.php$/D', $page) || in_array($page, ['logout.php', 'login.php'], true)) return '';
        $keys = ['id', 'owner', 't', 'p', 'section', 'tab', 'type', 'status', 'area'];
        if ($page === 'user.php') $keys[] = 'profile_view';
        if ($page === 'manual_sales_people.php') {
            if (is_string($query['person'] ?? null) && preg_match('/\A[a-f0-9]{16}\z/', $query['person'])) {
                $keys[] = 'person';
            }
            if (in_array($query['assign'] ?? null, ['debtor', 'owner'], true)
                && is_string($query['id'] ?? null) && preg_match('/\A[a-f0-9]{16}\z/', $query['id'])) {
                $keys[] = 'assign';
            }
        }
        $safe = array_filter(array_intersect_key($query, array_flip($keys)),
            static fn ($value): bool => is_string($value) && strlen($value) <= 200 && !str_contains($value, '://'));
        $query = http_build_query($safe);
        return ($page === 'cancelservice.php' ? 'cancelService.php' : $page) . ($query === '' ? '' : '?' . $query);
    }

    public static function afterLogin(mixed $next, array $admin, int|string|null $owner): string
    {
        if (!is_string($next) || strlen($next) > 1600 || !preg_match('/^([a-z][a-z0-9_]*\.php)(?:\?([^#]*))?$/iD', $next, $parts)) return 'index.php';
        $page = strtolower($parts[1]);
        if ((!in_array($page, ['index.php', 'workspace.php'], true) && PanelNavigation::area($page) === null)
            || !self::allows($admin, $page, 'GET', $owner)) return 'index.php';
        parse_str($parts[2] ?? '', $query);
        return self::destination($page, $query) ?: 'index.php';
    }

    public static function sameOriginPost(array $server, ?string $publicOrigin = null): bool
    {
        $site = $server['HTTP_SEC_FETCH_SITE'] ?? '';
        if ($site !== '' && !in_array($site, ['same-origin', 'none'], true)) {
            return false;
        }
        $origin = $server['HTTP_ORIGIN'] ?? '';
        // A no-referrer policy can hide the browser's form origin. The session token is still required.
        if ($origin === '' || $origin === 'null') {
            return true;
        }
        $parts = is_string($origin) ? parse_url($origin) : false;
        if (!is_array($parts) || !isset($parts['host']) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            || array_intersect(['user', 'pass', 'path', 'query', 'fragment'], array_keys($parts)) !== []) {
            return false;
        }
        $https = (!empty($server['HTTPS']) && strtolower((string) $server['HTTPS']) !== 'off') || (int) ($server['SERVER_PORT'] ?? 0) === 443;
        if ($https && $parts['scheme'] !== 'https') {
            return false;
        }
        // This browser-controlled value describes the public URL even if a reverse proxy replaces Host.
        if ($site === 'same-origin' || ($publicOrigin !== null && strcasecmp(rtrim($publicOrigin, '/'), $origin) === 0)) {
            return true;
        }
        $host = strtolower($parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''));
        return $host === strtolower((string) ($server['HTTP_HOST'] ?? ''));
    }

    private static function wantsJson(string $page = ''): bool
    {
        return isset($_GET['ajax']) || str_ends_with($page, '_api.php')
            || str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
    }

    private static function requireSensitive(string $page): never
    {
        http_response_code(403);
        header('Cache-Control: no-store');
        header('Referrer-Policy: same-origin');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        if (self::wantsJson($page)) {
            header('Content-Type: application/json; charset=utf-8');
            exit(json_encode(['ok' => false, 'error' => 'sensitive']));
        }
        header('Content-Type: text/html; charset=utf-8');
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $next = $page;
        $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
        if ($query !== '') $next .= '?' . $query;
        echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><title>احراز دوباره</title>'
            . '<body style="font-family:sans-serif;padding:24px"><h1>احراز دوباره لازم است</h1>'
            . '<p>برای دسترسی به این بخش، رمز عبور حساب مدیر کل را دوباره وارد کنید.</p>'
            . '<form method="post" action="sensitive.php">'
            . '<input type="hidden" name="_csrf" value="' . $escape(Csrf::fx_csrf_token()) . '">'
            . '<input type="hidden" name="next" value="' . $escape($next) . '">'
            . '<label>رمز عبور <input type="password" name="password" required autocomplete="current-password"></label> '
            . '<button type="submit">تأیید هویت</button></form></body></html>';
        exit;
    }

    private static function reject(int $status, string $code): never
    {
        http_response_code($status);
        if (self::wantsJson(basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')))) {
            header('Content-Type: application/json; charset=utf-8');
            exit(json_encode(['ok' => false, 'error' => $code]));
        }
        header('Content-Type: text/plain; charset=utf-8');
        exit($status === 503 ? 'پنل موقتاً در دسترس نیست.' : 'دسترسی به این درخواست مجاز نیست.');
    }
}
