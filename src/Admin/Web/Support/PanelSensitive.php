<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Support;

use Faoxima\Admin\Security\WebAccess;
use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use PDO;

/** Independent short-lived administrator session and one-time proof for sensitive panel actions. */
final class PanelSensitive
{
    public const SESSION_TTL = 600;
    public const PROOF_TTL = 180;
    private const ACTIONS = ['suspend_bot', 'restore_bot'];

    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS admin_sensitive_proof (
            token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            admin_id VARCHAR(30) NOT NULL,
            session_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            action VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            target VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            issued_at INT UNSIGNED NOT NULL,
            expires_at INT UNSIGNED NOT NULL,
            consumed_at INT UNSIGNED NULL,
            cancelled_at INT UNSIGNED NULL,
            KEY idx_admin_sensitive_expiry (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }

    public static function grant(array &$session, array $admin, ?int $now = null): void
    {
        if (!WebAccess::allowsRole($admin, ['administrator'])) {
            throw new InvalidArgumentException('دسترسی این حساب اجازهٔ نشست حساس را ندارد.');
        }
        $now ??= time();
        $session['panel_sensitive'] = [
            'admin_id' => (string) ($admin['id_admin'] ?? ''),
            'identity' => PanelAccess::identity($admin),
            'expires_at' => $now + self::SESSION_TTL,
        ];
    }

    public static function valid(array $session, array $admin, ?int $now = null): bool
    {
        if (!WebAccess::allowsRole($admin, ['administrator'])) {
            return false;
        }
        $now ??= time();
        $granted = $session['panel_sensitive'] ?? null;
        return is_array($granted)
            && ($granted['admin_id'] ?? '') === (string) ($admin['id_admin'] ?? '')
            && is_string($granted['identity'] ?? null)
            && hash_equals(PanelAccess::identity($admin), $granted['identity'])
            && is_int($granted['expires_at'] ?? null)
            && $granted['expires_at'] > $now;
    }

    public static function revoke(array &$session): void
    {
        unset($session['panel_sensitive']);
    }

    public static function verifyPassword(PDO $pdo, array $admin, mixed $password): void
    {
        if (!WebAccess::allowsRole($admin, ['administrator'])) {
            throw new InvalidArgumentException('دسترسی این حساب اجازهٔ احراز دوباره ندارد.');
        }
        if (!is_string($password) || $password === '' || strlen($password) > 1024) {
            throw new InvalidArgumentException('رمز عبور را دوباره وارد کنید.');
        }
        $query = $pdo->prepare('SELECT id_admin, username, password_hash, rule, iplogin FROM admin WHERE id_admin = ?');
        $query->execute([(string) ($admin['id_admin'] ?? '')]);
        $current = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($current) || !WebAccess::allowsRole($current, ['administrator'])
            || !hash_equals(PanelAccess::identity($admin), PanelAccess::identity($current))
            || !Csrf::fx_admin_ip_allowed($current['iplogin'] ?? null)) {
            throw new InvalidArgumentException('دسترسی حساب تغییر کرده است. دوباره وارد پنل شوید.');
        }
        $hash = (string) ($current['password_hash'] ?? '');
        if ($hash === '' || !password_verify($password, $hash)) {
            throw new InvalidArgumentException('رمز عبور درست نیست.');
        }
    }

    public static function issue(PDO $pdo, array $admin, string $sessionId, string $action, string $target, ?int $now = null): string
    {
        self::assertRequest($admin, $sessionId, $action, $target);
        $now ??= time();
        $token = bin2hex(random_bytes(24));
        $pdo->prepare('DELETE FROM admin_sensitive_proof WHERE expires_at < ? LIMIT 500')
            ->execute([$now - 86400]);
        $pdo->prepare('INSERT INTO admin_sensitive_proof
            (token_hash,admin_id,session_hash,action,target,issued_at,expires_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([hash('sha256', $token), (string) $admin['id_admin'], hash('sha256', $sessionId),
                $action, $target, $now, $now + self::PROOF_TTL]);
        return $token;
    }

    public static function consume(PDO $pdo, array $admin, string $sessionId, string $action, string $target, mixed $proof, ?int $now = null): bool
    {
        if (!self::isRequest($admin, $sessionId, $action, $target)
            || !is_string($proof) || !preg_match('/\A[a-f0-9]{48}\z/', $proof)) {
            return false;
        }
        $now ??= time();
        return Store::tx($pdo, static function () use ($pdo, $admin, $sessionId, $action, $target, $proof, $now): bool {
            $hash = hash('sha256', $proof);
            $read = $pdo->prepare('SELECT token_hash,admin_id,session_hash,action,target,expires_at,consumed_at,cancelled_at
                FROM admin_sensitive_proof WHERE token_hash=? FOR UPDATE');
            $read->execute([$hash]);
            $row = $read->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || $row['admin_id'] !== (string) $admin['id_admin']
                || !hash_equals((string) $row['session_hash'], hash('sha256', $sessionId))
                || $row['action'] !== $action || $row['target'] !== $target
                || $row['consumed_at'] !== null || $row['cancelled_at'] !== null
                || (int) $row['expires_at'] <= $now) {
                return false;
            }
            $current = $pdo->prepare('SELECT id_admin, username, password_hash, rule, iplogin FROM admin WHERE id_admin=?');
            $current->execute([(string) $admin['id_admin']]);
            $rowAdmin = $current->fetch(PDO::FETCH_ASSOC);
            if (!is_array($rowAdmin) || !WebAccess::allowsRole($rowAdmin, ['administrator'])
                || !hash_equals(PanelAccess::identity($admin), PanelAccess::identity($rowAdmin))
                || !Csrf::fx_admin_ip_allowed($rowAdmin['iplogin'] ?? null)) {
                return false;
            }
            $update = $pdo->prepare('UPDATE admin_sensitive_proof SET consumed_at=? WHERE token_hash=?
                AND consumed_at IS NULL AND cancelled_at IS NULL');
            $update->execute([$now, $row['token_hash']]);
            return $update->rowCount() === 1;
        });
    }

    public static function cancel(PDO $pdo, array $admin, string $sessionId, string $action, string $target, mixed $proof, ?int $now = null): bool
    {
        if (!self::isRequest($admin, $sessionId, $action, $target)
            || !is_string($proof) || !preg_match('/\A[a-f0-9]{48}\z/', $proof)) {
            return false;
        }
        $now ??= time();
        $hash = hash('sha256', $proof);
        $update = $pdo->prepare('UPDATE admin_sensitive_proof SET cancelled_at=?
            WHERE token_hash=? AND admin_id=? AND session_hash=? AND action=? AND target=?
            AND consumed_at IS NULL AND cancelled_at IS NULL AND expires_at>?');
        $update->execute([$now, $hash, (string) $admin['id_admin'], hash('sha256', $sessionId),
            $action, $target, $now]);
        return $update->rowCount() === 1;
    }

    private static function assertRequest(array $admin, string $sessionId, string $action, string $target): void
    {
        if (!WebAccess::allowsRole($admin, ['administrator'])) {
            throw new InvalidArgumentException('دسترسی این حساب اجازهٔ عملیات حساس را ندارد.');
        }
        if ($sessionId === '') {
            throw new InvalidArgumentException('نشست برای عملیات حساس معتبر نیست.');
        }
        if (!self::actionAllowed($action) || !self::targetAllowed($target)) {
            throw new InvalidArgumentException('عملیات حساس درخواست‌شده معتبر نیست.');
        }
    }

    private static function isRequest(array $admin, string $sessionId, string $action, string $target): bool
    {
        return WebAccess::allowsRole($admin, ['administrator']) && $sessionId !== ''
            && self::actionAllowed($action) && self::targetAllowed($target);
    }

    private static function actionAllowed(string $action): bool
    {
        return in_array($action, self::ACTIONS, true);
    }

    private static function targetAllowed(string $target): bool
    {
        return preg_match('/\Abot:[A-Za-z0-9_-]{1,64}\z/', $target) === 1;
    }
}
